<?php
declare(strict_types=1);

namespace CatalogMatch\Matcher;

use CatalogMatch\Database;
use PDO;

/**
 * Hybrid B2B Product Catalog Matching Engine.
 * Combines:
 *   1) Deterministic technical spec comparison + hard-conflict guards
 *   2) Domain-synonym lexical + trigram similarity
 *   3) Human-in-the-loop feedback memory
 *   4) Optional AI (Gemini / OpenAI) semantic re-ranking for ambiguous candidates
 */
class HybridMatcher
{
    private PDO $pdo;
    private array $settings;
    private EmbeddingService $embedder;
    private array $masterCache = [];
    private array $feedbackCache = [];

    public function __construct(?PDO $pdo = null, ?array $settings = null)
    {
        $this->pdo = $pdo ?? Database::pdo();
        $this->settings = $settings ?? Database::getSettings();
        $this->embedder = new EmbeddingService($this->pdo, $this->settings);
    }

    /**
     * Match a single supplier product line against the master catalog.
     */
    public function match(
        string $rawTitle,
        string $rawDescription = '',
        array $options = []
    ): array {
        $startTime = microtime(true);
        $topK = max(1, min(15, (int)($options['top_k'] ?? 5)));
        $requestedMode = (string)($options['mode'] ?? 'auto'); // local | hybrid | auto
        $vertical = !empty($options['vertical']) ? (string)$options['vertical'] : null;

        $queryNorm = Normalizer::normalizeText($rawTitle . ' ' . $rawDescription);
        $queryTokens = Normalizer::tokenize($rawTitle . ' ' . $rawDescription);
        $queryTrigrams = Normalizer::trigrams($rawTitle);
        $queryAttrs = AttributeExtractor::extract($rawTitle, $rawDescription, $vertical);

        // Compute or fetch query embedding from MySQL embedding_cache
        $queryEmbed = $this->embedder->embed($rawTitle . ' ' . $rawDescription, $queryAttrs);
        $queryVec = $queryEmbed['vector'];

        $masters = $this->loadMasterProducts();
        $feedback = $this->loadFeedback();

        $candidates = [];
        foreach ($masters as $m) {
            $mAttrs = $m['attributes'];
            $mTokens = $m['tokens'];
            $mTrigrams = $m['trigrams'];

            // 1. Technical Specification Comparison (Core + 4 Verticals)
            $specResult = $this->compareAttributes($queryAttrs, $mAttrs);

            // 2. Lexical & Trigram Similarity
            $tokenDice = Normalizer::dice($queryTokens, $mTokens);
            $tokenCoverage = Normalizer::queryCoverage($queryTokens, $mTokens);
            $triDice = Normalizer::dice($queryTrigrams, $mTrigrams);
            $lexicalScore = (0.45 * $tokenCoverage) + (0.35 * $tokenDice) + (0.20 * $triDice);

            // 2b. Vector Cosine Similarity (from Embedding Cache)
            $vectorScore = 0.0;
            if (!empty($m['embedding']) && count($m['embedding']) === count($queryVec)) {
                $vectorScore = EmbeddingService::cosineSimilarity($queryVec, $m['embedding']);
            }

            // 3. Combined Local + Vector Score
            // When both sides have rich technical specs, weight spec_score higher.
            if ($specResult['comparable_count'] >= 3) {
                $localScore = (0.68 * $specResult['score']) + (0.17 * $vectorScore) + (0.15 * $lexicalScore);
            } elseif ($specResult['comparable_count'] === 2) {
                $localScore = (0.60 * $specResult['score']) + (0.22 * $vectorScore) + (0.18 * $lexicalScore);
            } elseif ($specResult['comparable_count'] === 1) {
                $localScore = (0.45 * $specResult['score']) + (0.30 * $vectorScore) + (0.25 * $lexicalScore);
            } else {
                $localScore = (0.20 * $specResult['score']) + (0.45 * $vectorScore) + (0.35 * $lexicalScore);
            }

            // Bonus if exact SKU, OEM cross-ref group, or GTIN barcode matches
            if ($m['sku'] !== '' && str_contains($queryNorm, Normalizer::normalizeText($m['sku']))) {
                $localScore = max($localScore, 0.96);
                $specResult['matched'][] = 'SKU birebir eşleşti (' . $m['sku'] . ')';
            }
            if (isset($queryAttrs['auto_oem_group'], $mAttrs['auto_oem_group']) && $queryAttrs['auto_oem_group'] === $mAttrs['auto_oem_group'] && !$specResult['has_critical_conflict']) {
                $localScore = max($localScore, 0.95);
            }
            if (isset($queryAttrs['gtin_barcode'], $mAttrs['gtin_barcode']) && $queryAttrs['gtin_barcode'] === $mAttrs['gtin_barcode']) {
                $localScore = max($localScore, 0.98);
            }

            // 4. Hard-conflict safety cap (NEVER auto-match physical dimension/spec conflicts!)
            if ($specResult['has_critical_conflict']) {
                $localScore = min($localScore, 0.36);
            }

            // 5. Learned feedback boost/penalty
            $fbAdjust = $this->checkFeedback($queryNorm, (int)$m['id'], $feedback);
            $fbNote = null;
            if ($fbAdjust > 0 && !$specResult['has_critical_conflict']) {
                $localScore = min(0.99, $localScore + $fbAdjust);
                $fbNote = 'Geçmiş onaylı eşleştirme hafızası (+' . round($fbAdjust * 100) . '%)';
            } elseif ($fbAdjust < 0) {
                $localScore = max(0.05, $localScore + $fbAdjust);
                $fbNote = 'Geçmişte reddedilen eşleştirme (' . round($fbAdjust * 100) . '%)';
            }

            $candidates[] = [
                'master_id'             => (int)$m['id'],
                'sku'                   => $m['sku'],
                'title'                 => $m['title'],
                'category'              => $m['category'],
                'unit'                  => $m['unit'],
                'reference_price'       => $m['reference_price'] !== null ? (float)$m['reference_price'] : null,
                'currency'              => $m['currency'],
                'master_attributes'     => $mAttrs,
                'score'                 => round($localScore, 4),
                'local_score'           => round($localScore, 4),
                'spec_score'            => round($specResult['score'], 4),
                'vector_score'          => round($vectorScore, 4),
                'lexical_score'         => round($lexicalScore, 4),
                'ai_score'              => null,
                'ai_reason'             => null,
                'has_critical_conflict' => $specResult['has_critical_conflict'],
                'matched_specs'         => $specResult['matched'],
                'warnings'              => $specResult['warnings'],
                'conflicts'             => $specResult['conflicts'],
                'feedback_note'         => $fbNote,
            ];
        }

        usort($candidates, static fn(array $a, array $b) => $b['score'] <=> $a['score']);
        $topCandidates = array_slice($candidates, 0, $topK);

        // 6. Optional Hybrid AI Layer
        $aiProvider = new AiProvider($this->settings);
        $aiUsed = false;
        $aiStatus = 'disabled';
        $aiError = null;

        $topLocal = $topCandidates[0]['local_score'] ?? 0.0;
        $ambLow = (float)($this->settings['ai_ambiguity_low'] ?? 0.42);
        $ambHigh = (float)($this->settings['ai_ambiguity_high'] ?? 0.85);

        $shouldCallAi = false;
        if ($requestedMode === 'local') {
            $aiStatus = 'skipped_local_mode';
        } elseif (!$aiProvider->isConfigured()) {
            $aiStatus = 'not_configured';
        } elseif ($requestedMode === 'hybrid') {
            $shouldCallAi = true;
        } else {
            // Auto mode: call AI only when local score is in ambiguous zone to save cost!
            if ($topLocal >= $ambLow && $topLocal <= $ambHigh) {
                $shouldCallAi = true;
            } else {
                $aiStatus = 'skipped_high_or_low_confidence';
            }
        }

        if ($shouldCallAi && !empty($topCandidates)) {
            $aiResp = $aiProvider->rerank($rawTitle, $rawDescription, $queryAttrs, $topCandidates);
            if ($aiResp['used']) {
                $aiUsed = true;
                $aiStatus = 'applied_' . $aiProvider->getProviderName();
                foreach ($topCandidates as &$cand) {
                    $mid = $cand['master_id'];
                    if (isset($aiResp['scores'][$mid])) {
                        $cand['ai_score'] = round($aiResp['scores'][$mid]['score'], 4);
                        $cand['ai_reason'] = $aiResp['scores'][$mid]['reason'];
                        $blended = (0.55 * $cand['local_score']) + (0.45 * $cand['ai_score']);
                        if ($cand['has_critical_conflict']) {
                            $blended = min($blended, 0.38);
                        }
                        $cand['score'] = round($blended, 4);
                    }
                }
                unset($cand);
                usort($topCandidates, static fn(array $a, array $b) => $b['score'] <=> $a['score']);
            } else {
                $aiStatus = 'fallback_local';
                $aiError = $aiResp['error'] ?? 'AI katmani yanit vermedi.';
            }
        }

        // 7. Determine decision tier
        $autoThreshold = (float)($this->settings['auto_match_threshold'] ?? 0.82);
        $reviewThreshold = (float)($this->settings['review_threshold'] ?? 0.52);

        $best = $topCandidates[0] ?? null;
        $decision = 'no_match';
        $recommendation = null;

        if ($best !== null) {
            if (!$best['has_critical_conflict'] && $best['score'] >= $autoThreshold) {
                $decision = 'auto_matched';
                $recommendation = $best;
            } elseif (!$best['has_critical_conflict'] && $best['score'] >= $reviewThreshold) {
                $decision = 'needs_review';
                $recommendation = $best;
            } elseif ($best['has_critical_conflict'] && $best['score'] >= 0.30) {
                $decision = 'no_match';
            }
        }

        $elapsedMs = (int)round((microtime(true) - $startTime) * 1000);

        return [
            'query' => [
                'raw_title'       => $rawTitle,
                'raw_description' => $rawDescription,
                'normalized'      => $queryNorm,
                'extracted_specs' => $queryAttrs,
            ],
            'decision'       => $decision,
            'best_match'     => $recommendation,
            'candidates'     => $topCandidates,
            'engine' => [
                'mode_used'            => $aiUsed ? 'hybrid' : 'local',
                'ai_status'            => $aiStatus,
                'ai_error'             => $aiError,
                'embedding_provider'   => $queryEmbed['provider'],
                'embedding_model'      => $queryEmbed['model'],
                'embedding_cache_hit'  => $queryEmbed['cache_hit'],
                'embedding_dim'        => $queryEmbed['dimensions'],
                'auto_match_threshold' => $autoThreshold,
                'review_threshold'     => $reviewThreshold,
                'latency_ms'           => $elapsedMs,
            ],
        ];
    }

    /**
     * Core deterministic technical spec comparator with explainability & critical conflict guards.
     */
    private function compareAttributes(array $q, array $m): array
    {
        $earned = 0.0;
        $possible = 0.0;
        $comparableCount = 0;
        $hasCriticalConflict = false;
        $matched = [];
        $warnings = [];
        $conflicts = [];

        // 1. Category check
        if (isset($q['category'], $m['category'])) {
            $possible += 2.0;
            $comparableCount++;
            if ($q['category'] === $m['category']) {
                $earned += 2.0;
                $matched[] = 'Kategori: ' . $q['category'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Kategori uyuşmazlığı: {$q['category']} ≠ {$m['category']}";
            }
        }

        // 2. Material check
        if (isset($q['material'], $m['material'])) {
            $possible += 2.0;
            $comparableCount++;
            if ($q['material'] === $m['material']) {
                $earned += 2.0;
                $matched[] = 'Malzeme: ' . $q['material'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Malzeme uyuşmazlığı: {$q['material']} ≠ {$m['material']}";
            }
        }

        // 3. Thickness (CRITICAL for sheets & profiles!)
        if (isset($q['thickness_mm'], $m['thickness_mm'])) {
            $possible += 3.5;
            $comparableCount++;
            $qt = (float)$q['thickness_mm'];
            $mt = (float)$m['thickness_mm'];
            $diff = abs($qt - $mt);
            if ($diff <= 0.05) {
                $earned += 3.5;
                $matched[] = "Kalınlık: {$qt} mm";
            } elseif ($diff <= 0.15 && $qt >= 2.0) {
                $earned += 1.5;
                $warnings[] = "Kalınlık yakın ama birebir değil: {$qt} mm vs {$mt} mm";
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Kritik kalınlık uyuşmazlığı: {$qt} mm ≠ {$mt} mm";
            }
        } elseif (isset($q['thickness_mm']) xor isset($m['thickness_mm'])) {
            $warnings[] = 'Kalınlık bilgisi taraflardan birinde eksik';
        }

        // 4. Width & Length (e.g. 1000x2000 sheet or 40x40 profile)
        if (isset($q['width_mm'], $m['width_mm'])) {
            $possible += 1.5;
            $comparableCount++;
            if (abs((float)$q['width_mm'] - (float)$m['width_mm']) <= 1.0) {
                $earned += 1.5;
                $matched[] = "Genişlik: {$q['width_mm']} mm";
            } else {
                if (($q['category'] ?? '') === 'profil_demir') {
                    $hasCriticalConflict = true;
                    $conflicts[] = "Profil eni uyuşmazlığı: {$q['width_mm']} mm ≠ {$m['width_mm']} mm";
                } else {
                    $warnings[] = "Sac eni farklı: {$q['width_mm']} mm vs {$m['width_mm']} mm";
                }
            }
        }
        if (isset($q['length_mm'], $m['length_mm'])) {
            $possible += 1.5;
            $comparableCount++;
            if (abs((float)$q['length_mm'] - (float)$m['length_mm']) <= 1.0) {
                $earned += 1.5;
                $matched[] = "Uzunluk/Boy: {$q['length_mm']} mm";
            } else {
                if (($q['category'] ?? '') === 'profil_demir') {
                    $hasCriticalConflict = true;
                    $conflicts[] = "Profil boyu uyuşmazlığı: {$q['length_mm']} mm ≠ {$m['length_mm']} mm";
                } else {
                    $warnings[] = "Sac boyu farklı: {$q['length_mm']} mm vs {$m['length_mm']} mm";
                }
            }
        }

        // 5. Grade (DX51D, AISI 304, S235JR)
        if (isset($q['grade'], $m['grade'])) {
            $possible += 2.0;
            $comparableCount++;
            if ($q['grade'] === $m['grade']) {
                $earned += 2.0;
                $matched[] = 'Kalite/Çelik Sınıfı: ' . $q['grade'];
            } else {
                // AISI 304 vs 316 is critical; DX51D vs DX52D is warning
                if (str_contains($q['grade'], '304') !== str_contains($m['grade'], '304')) {
                    $hasCriticalConflict = true;
                    $conflicts[] = "Paslanmaz kalite uyuşmazlığı: {$q['grade']} ≠ {$m['grade']}";
                } else {
                    $earned += 0.6;
                    $warnings[] = "Kalite kodu farklı: {$q['grade']} vs {$m['grade']}";
                }
            }
        }

        // 6. Coating (Z100 vs Z275)
        if (isset($q['coating'], $m['coating'])) {
            $possible += 1.2;
            $comparableCount++;
            if ($q['coating'] === $m['coating']) {
                $earned += 1.2;
                $matched[] = 'Kaplama: ' . $q['coating'];
            } elseif (
                ($q['coating'] === 'GALVANIZ' && str_starts_with($m['coating'], 'Z'))
                || ($m['coating'] === 'GALVANIZ' && str_starts_with($q['coating'], 'Z'))
            ) {
                // Generic "galvaniz" is compatible with specific "Z100/Z275"
                $earned += 0.95;
                $matched[] = 'Kaplama uyumlu (Galvaniz / ' . ($q['coating'] === 'GALVANIZ' ? $m['coating'] : $q['coating']) . ')';
                $warnings[] = 'Çinko kaplama gramajı tedarikçi metninde belirtilmemiş (' . ($q['coating'] === 'GALVANIZ' ? $m['coating'] : $q['coating']) . ' varsayıldı)';
            } else {
                $warnings[] = "Kaplama sınıfı farklı: {$q['coating']} vs {$m['coating']}";
            }
        }

        // 7. Fasteners: Thread & Bolt Length & Standard & Strength
        if (isset($q['thread'], $m['thread'])) {
            $possible += 3.5;
            $comparableCount++;
            if ($q['thread'] === $m['thread']) {
                $earned += 3.5;
                $matched[] = 'Metrik Diş: ' . $q['thread'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Diş çapı uyuşmazlığı: {$q['thread']} ≠ {$m['thread']}";
            }
        }
        if (isset($q['bolt_length_mm'], $m['bolt_length_mm'])) {
            $possible += 3.0;
            $comparableCount++;
            if (abs((float)$q['bolt_length_mm'] - (float)$m['bolt_length_mm']) <= 0.1) {
                $earned += 3.0;
                $matched[] = "Cıvata Boyu: {$q['bolt_length_mm']} mm";
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Cıvata boyu uyuşmazlığı: {$q['bolt_length_mm']} mm ≠ {$m['bolt_length_mm']} mm";
            }
        }
        if (isset($q['standard'], $m['standard'])) {
            $possible += 1.5;
            $comparableCount++;
            if ($q['standard'] === $m['standard']) {
                $earned += 1.5;
                $matched[] = 'Standart: ' . $q['standard'];
            } else {
                $warnings[] = "Standart farklı: {$q['standard']} vs {$m['standard']}";
            }
        }
        if (isset($q['strength_class'], $m['strength_class'])) {
            $possible += 1.5;
            $comparableCount++;
            if ($q['strength_class'] === $m['strength_class']) {
                $earned += 1.5;
                $matched[] = 'Mukavemet: ' . $q['strength_class'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Mukavemet sınıfı uyuşmazlığı: {$q['strength_class']} ≠ {$m['strength_class']}";
            }
        }

        // 8. Cables: Type, Cores, Section
        if (isset($q['cable_type'], $m['cable_type'])) {
            $possible += 2.0;
            $comparableCount++;
            if ($q['cable_type'] === $m['cable_type']) {
                $earned += 2.0;
                $matched[] = 'Kablo Tipi: ' . $q['cable_type'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Kablo tipi uyuşmazlığı: {$q['cable_type']} ≠ {$m['cable_type']}";
            }
        }
        if (isset($q['cable_cores'], $m['cable_cores'])) {
            $possible += 2.5;
            $comparableCount++;
            if ((int)$q['cable_cores'] === (int)$m['cable_cores']) {
                $earned += 2.5;
                $matched[] = 'Damar Sayısı: ' . $q['cable_cores'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Damar sayısı uyuşmazlığı: {$q['cable_cores']} ≠ {$m['cable_cores']}";
            }
        }
        if (isset($q['cable_section_mm2'], $m['cable_section_mm2'])) {
            $possible += 3.0;
            $comparableCount++;
            if (abs((float)$q['cable_section_mm2'] - (float)$m['cable_section_mm2']) <= 0.01) {
                $earned += 3.0;
                $matched[] = "Kesit: {$q['cable_section_mm2']} mm²";
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Kablo kesiti uyuşmazlığı: {$q['cable_section_mm2']} mm² ≠ {$m['cable_section_mm2']} mm²";
            }
        }

        // 9. Bearings: Series & Seal
        if (isset($q['bearing_series'], $m['bearing_series'])) {
            $possible += 4.0;
            $comparableCount++;
            if ($q['bearing_series'] === $m['bearing_series']) {
                $earned += 4.0;
                $matched[] = 'Rulman Serisi: ' . $q['bearing_series'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Rulman numarası uyuşmazlığı: {$q['bearing_series']} ≠ {$m['bearing_series']}";
            }
        }
        if (isset($q['bearing_seal'], $m['bearing_seal'])) {
            $possible += 1.5;
            $comparableCount++;
            if ($q['bearing_seal'] === $m['bearing_seal']) {
                $earned += 1.5;
                $matched[] = 'Rulman Kapak: ' . $q['bearing_seal'];
            } else {
                $warnings[] = "Rulman kapak tipi farklı: {$q['bearing_seal']} vs {$m['bearing_seal']}";
            }
        }

        // 10. Pipes & Valves: DN, PN, OD
        if (isset($q['pipe_dn'], $m['pipe_dn'])) {
            $possible += 3.5;
            $comparableCount++;
            if ($q['pipe_dn'] === $m['pipe_dn']) {
                $earned += 3.5;
                $matched[] = 'Anma Çapı: ' . $q['pipe_dn'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Çap uyuşmazlığı: {$q['pipe_dn']} ≠ {$m['pipe_dn']}";
            }
        }
        if (isset($q['pipe_pn'], $m['pipe_pn'])) {
            $possible += 1.5;
            $comparableCount++;
            if ($q['pipe_pn'] === $m['pipe_pn']) {
                $earned += 1.5;
                $matched[] = 'Basınç Sınıfı: ' . $q['pipe_pn'];
            } else {
                $warnings[] = "Basınç sınıfı farklı: {$q['pipe_pn']} vs {$m['pipe_pn']}";
            }
        }
        if (isset($q['pipe_od_mm'], $m['pipe_od_mm'])) {
            $possible += 3.0;
            $comparableCount++;
            if (abs((float)$q['pipe_od_mm'] - (float)$m['pipe_od_mm']) <= 0.5) {
                $earned += 3.0;
                $matched[] = "Dış Çap: Ø{$q['pipe_od_mm']} mm";
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Boru dış çapı uyuşmazlığı: Ø{$q['pipe_od_mm']} ≠ Ø{$m['pipe_od_mm']}";
            }
        }

        // 11. Motors: kW & RPM
        if (isset($q['power_kw'], $m['power_kw'])) {
            $possible += 3.5;
            $comparableCount++;
            if (abs((float)$q['power_kw'] - (float)$m['power_kw']) <= 0.05) {
                $earned += 3.5;
                $matched[] = "Güç: {$q['power_kw']} kW";
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Motor gücü uyuşmazlığı: {$q['power_kw']} kW ≠ {$m['power_kw']} kW";
            }
        }
        if (isset($q['rpm'], $m['rpm'])) {
            $possible += 2.0;
            $comparableCount++;
            if ((int)$q['rpm'] === (int)$m['rpm']) {
                $earned += 2.0;
                $matched[] = "Devir: {$q['rpm']} d/dk";
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Motor devri uyuşmazlığı: {$q['rpm']} ≠ {$m['rpm']} d/dk";
            }
        }

        // 12. VERTICAL: Elektrik & Şalt
        if (isset($q['elec_device_type'], $m['elec_device_type'])) {
            $possible += 2.5;
            $comparableCount++;
            if ($q['elec_device_type'] === $m['elec_device_type']) {
                $earned += 2.5;
                $matched[] = 'Şalt Tipi: ' . $q['elec_device_type'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Şalt cihaz tipi uyuşmazlığı: {$q['elec_device_type']} ≠ {$m['elec_device_type']}";
            }
        }
        if (isset($q['elec_curve'], $m['elec_curve'])) {
            $possible += 2.0;
            $comparableCount++;
            if ($q['elec_curve'] === $m['elec_curve']) {
                $earned += 2.0;
                $matched[] = 'Açma Eğrisi: ' . $q['elec_curve'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Sigorta eğrisi uyuşmazlığı: {$q['elec_curve']} ≠ {$m['elec_curve']}";
            }
        }
        if (isset($q['elec_current_a'], $m['elec_current_a'])) {
            $possible += 3.5;
            $comparableCount++;
            if ((int)$q['elec_current_a'] === (int)$m['elec_current_a']) {
                $earned += 3.5;
                $matched[] = "Akım: {$q['elec_current_a']}A";
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Anma akımı uyuşmazlığı: {$q['elec_current_a']}A ≠ {$m['elec_current_a']}A";
            }
        }
        if (isset($q['elec_poles'], $m['elec_poles'])) {
            $possible += 3.0;
            $comparableCount++;
            if ($q['elec_poles'] === $m['elec_poles']) {
                $earned += 3.0;
                $matched[] = 'Kutup: ' . $q['elec_poles'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Kutup sayısı uyuşmazlığı: {$q['elec_poles']} ≠ {$m['elec_poles']}";
            }
        }
        if (isset($q['elec_sensitivity_ma'], $m['elec_sensitivity_ma'])) {
            $possible += 3.5;
            $comparableCount++;
            if ((int)$q['elec_sensitivity_ma'] === (int)$m['elec_sensitivity_ma']) {
                $earned += 3.5;
                $matched[] = "Hassasiyet: {$q['elec_sensitivity_ma']}mA";
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Kaçak akım eşiği uyuşmazlığı: {$q['elec_sensitivity_ma']}mA ≠ {$m['elec_sensitivity_ma']}mA";
            }
        }
        if (isset($q['elec_breaking_ka'], $m['elec_breaking_ka'])) {
            $possible += 1.5;
            $comparableCount++;
            if (abs((float)$q['elec_breaking_ka'] - (float)$m['elec_breaking_ka']) <= 0.1) {
                $earned += 1.5;
                $matched[] = "Kesme Kapasitesi: {$q['elec_breaking_ka']}kA";
            } else {
                $warnings[] = "Kesme kapasitesi farklı: {$q['elec_breaking_ka']}kA vs {$m['elec_breaking_ka']}kA";
            }
        }
        if (isset($q['elec_part_code'], $m['elec_part_code'])) {
            $possible += 4.0;
            $comparableCount++;
            if ($q['elec_part_code'] === $m['elec_part_code']) {
                $earned += 4.0;
                $matched[] = 'Parça Kodu: ' . $q['elec_part_code'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Kontaktör/şalt kodu uyuşmazlığı: {$q['elec_part_code']} ≠ {$m['elec_part_code']}";
            }
        }

        // 13. VERTICAL: Otomotiv Yedek Parça & Yağ
        if (isset($q['auto_oem_group'], $m['auto_oem_group'])) {
            $possible += 4.5;
            $comparableCount++;
            if ($q['auto_oem_group'] === $m['auto_oem_group']) {
                $earned += 4.5;
                $matched[] = 'OEM Çapraz Referans Eşleşti: ' . $q['auto_oem_group'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "OEM parça grubu uyuşmazlığı: {$q['auto_oem_group']} ≠ {$m['auto_oem_group']}";
            }
        }
        if (isset($q['auto_part_type'], $m['auto_part_type'])) {
            $possible += 2.5;
            $comparableCount++;
            if ($q['auto_part_type'] === $m['auto_part_type']) {
                $earned += 2.5;
                $matched[] = 'Parça Tipi: ' . $q['auto_part_type'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Otomotiv parça tipi uyuşmazlığı: {$q['auto_part_type']} ≠ {$m['auto_part_type']}";
            }
        }
        if (isset($q['auto_viscosity'], $m['auto_viscosity'])) {
            $possible += 3.5;
            $comparableCount++;
            if ($q['auto_viscosity'] === $m['auto_viscosity']) {
                $earned += 3.5;
                $matched[] = 'Viskozite: ' . $q['auto_viscosity'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Yağ viskozitesi uyuşmazlığı: {$q['auto_viscosity']} ≠ {$m['auto_viscosity']}";
            }
        }
        if (isset($q['volume_l'], $m['volume_l'])) {
            $possible += 2.5;
            $comparableCount++;
            if (abs((float)$q['volume_l'] - (float)$m['volume_l']) <= 0.1) {
                $earned += 2.5;
                $matched[] = "Hacim: {$q['volume_l']} L";
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Ambalaj hacmi uyuşmazlığı: {$q['volume_l']} L ≠ {$m['volume_l']} L";
            }
        }
        if (isset($q['auto_position'], $m['auto_position'])) {
            $possible += 2.0;
            $comparableCount++;
            if ($q['auto_position'] === $m['auto_position']) {
                $earned += 2.0;
                $matched[] = 'Aks Konumu: ' . $q['auto_position'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Aks konumu uyuşmazlığı: {$q['auto_position']} ≠ {$m['auto_position']}";
            }
        }

        // 14. VERTICAL: Medikal & Sarf Malzeme
        if (isset($q['med_type'], $m['med_type'])) {
            $possible += 2.5;
            $comparableCount++;
            if ($q['med_type'] === $m['med_type']) {
                $earned += 2.5;
                $matched[] = 'Medikal Tip: ' . $q['med_type'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Medikal ürün tipi uyuşmazlığı: {$q['med_type']} ≠ {$m['med_type']}";
            }
        }
        if (isset($q['med_gauge'], $m['med_gauge'])) {
            $possible += 4.0;
            $comparableCount++;
            if ($q['med_gauge'] === $m['med_gauge']) {
                $earned += 4.0;
                $matched[] = 'Gauge (Çap): ' . $q['med_gauge'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "İğne/Kanül Gauge uyuşmazlığı: {$q['med_gauge']} ≠ {$m['med_gauge']}";
            }
        }
        if (isset($q['med_volume_ml'], $m['med_volume_ml'])) {
            $possible += 3.5;
            $comparableCount++;
            if (abs((float)$q['med_volume_ml'] - (float)$m['med_volume_ml']) <= 0.1) {
                $earned += 3.5;
                $matched[] = "Hacim: {$q['med_volume_ml']} mL";
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Şırınga/Hacim uyuşmazlığı: {$q['med_volume_ml']} mL ≠ {$m['med_volume_ml']} mL";
            }
        }
        if (isset($q['med_size'], $m['med_size'])) {
            $possible += 3.5;
            $comparableCount++;
            if ($q['med_size'] === $m['med_size']) {
                $earned += 3.5;
                $matched[] = 'Beden: ' . $q['med_size'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Beden uyuşmazlığı: {$q['med_size']} ≠ {$m['med_size']}";
            }
        }
        if (isset($q['med_sterility'], $m['med_sterility'])) {
            $possible += 2.5;
            $comparableCount++;
            if ($q['med_sterility'] === $m['med_sterility']) {
                $earned += 2.5;
                $matched[] = 'Sterilite: ' . $q['med_sterility'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Sterilite uyuşmazlığı: {$q['med_sterility']} ≠ {$m['med_sterility']}";
            }
        }
        if (isset($q['med_powder'], $m['med_powder'])) {
            $possible += 1.5;
            $comparableCount++;
            if ($q['med_powder'] === $m['med_powder']) {
                $earned += 1.5;
                $matched[] = 'Pudra: ' . $q['med_powder'];
            } else {
                $warnings[] = "Pudra özelliği farklı: {$q['med_powder']} vs {$m['med_powder']}";
            }
        }
        if (isset($q['gtin_barcode'], $m['gtin_barcode'])) {
            $possible += 4.5;
            $comparableCount++;
            if ($q['gtin_barcode'] === $m['gtin_barcode']) {
                $earned += 4.5;
                $matched[] = 'UBB/GTIN Barkod: ' . $q['gtin_barcode'];
            } else {
                $warnings[] = "Barkod farklı: {$q['gtin_barcode']} vs {$m['gtin_barcode']}";
            }
        }

        // 15. VERTICAL: Hırdavat & Aşındırıcı
        if (isset($q['hw_type'], $m['hw_type'])) {
            $possible += 2.5;
            $comparableCount++;
            if ($q['hw_type'] === $m['hw_type']) {
                $earned += 2.5;
                $matched[] = 'Hırdavat Tipi: ' . $q['hw_type'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Hırdavat tipi uyuşmazlığı: {$q['hw_type']} ≠ {$m['hw_type']}";
            }
        }
        if (isset($q['hw_disc_dia_mm'], $m['hw_disc_dia_mm'])) {
            $possible += 3.5;
            $comparableCount++;
            if ((int)$q['hw_disc_dia_mm'] === (int)$m['hw_disc_dia_mm']) {
                $earned += 3.5;
                $matched[] = "Disk Çapı: Ø{$q['hw_disc_dia_mm']} mm";
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Disk çapı uyuşmazlığı: Ø{$q['hw_disc_dia_mm']} mm ≠ Ø{$m['hw_disc_dia_mm']} mm";
            }
        }
        if (isset($q['hw_grit'], $m['hw_grit'])) {
            $possible += 3.5;
            $comparableCount++;
            if ($q['hw_grit'] === $m['hw_grit']) {
                $earned += 3.5;
                $matched[] = 'Kum (Grit): ' . $q['hw_grit'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Zımpara kum uyuşmazlığı: {$q['hw_grit']} ≠ {$m['hw_grit']}";
            }
        }
        if (isset($q['hw_shank'], $m['hw_shank'])) {
            $possible += 3.0;
            $comparableCount++;
            if ($q['hw_shank'] === $m['hw_shank']) {
                $earned += 3.0;
                $matched[] = 'Bağlantı/Uç: ' . $q['hw_shank'];
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Matkap uç tipi uyuşmazlığı: {$q['hw_shank']} ≠ {$m['hw_shank']}";
            }
        }
        if (isset($q['hw_dia_mm'], $m['hw_dia_mm'])) {
            $possible += 3.0;
            $comparableCount++;
            if ((int)$q['hw_dia_mm'] === (int)$m['hw_dia_mm']) {
                $earned += 3.0;
                $matched[] = "Çap: Ø{$q['hw_dia_mm']} mm";
            } else {
                $hasCriticalConflict = true;
                $conflicts[] = "Çap uyuşmazlığı: Ø{$q['hw_dia_mm']} mm ≠ Ø{$m['hw_dia_mm']} mm";
            }
        }
        if (isset($q['hw_chem_type'], $m['hw_chem_type'])) {
            $possible += 2.0;
            $comparableCount++;
            if ($q['hw_chem_type'] === $m['hw_chem_type']) {
                $earned += 2.0;
                $matched[] = 'Kimyasal Tip: ' . $q['hw_chem_type'];
            } else {
                $warnings[] = "Silikon kimyasal tipi farklı: {$q['hw_chem_type']} vs {$m['hw_chem_type']}";
            }
        }
        if (isset($q['hw_color'], $m['hw_color'])) {
            $possible += 1.5;
            $comparableCount++;
            if ($q['hw_color'] === $m['hw_color']) {
                $earned += 1.5;
                $matched[] = 'Renk: ' . $q['hw_color'];
            } else {
                $warnings[] = "Renk farklı: {$q['hw_color']} vs {$m['hw_color']}";
            }
        }

        $score = $possible > 0 ? ($earned / $possible) : 0.0;

        // Slight confidence boost when 3+ distinct specs match cleanly without conflicts
        if (!$hasCriticalConflict && count($matched) >= 3 && $score >= 0.85) {
            $score = min(1.0, $score + 0.05);
        }

        return [
            'score'                 => $score,
            'comparable_count'      => $comparableCount,
            'has_critical_conflict' => $hasCriticalConflict,
            'matched'               => $matched,
            'warnings'              => $warnings,
            'conflicts'             => $conflicts,
        ];
    }

    private function loadMasterProducts(): array
    {
        if (!empty($this->masterCache)) {
            return $this->masterCache;
        }

        $rows = $this->pdo->query(
            'SELECT id, sku, title, description, category, brand, unit, reference_price, currency, attributes_json, tokens_json, embedding_json
             FROM master_products ORDER BY id ASC'
        )->fetchAll();

        foreach ($rows as $row) {
            $attrs = $row['attributes_json'] ? json_decode($row['attributes_json'], true) : null;
            if (!is_array($attrs)) {
                $attrs = AttributeExtractor::extract($row['title'], (string)$row['description']);
            }
            $tokens = $row['tokens_json'] ? json_decode($row['tokens_json'], true) : null;
            if (!is_array($tokens)) {
                $tokens = Normalizer::tokenize($row['title'] . ' ' . (string)$row['description']);
            }
            $embedding = $row['embedding_json'] ? json_decode($row['embedding_json'], true) : null;
            if (!is_array($embedding) || empty($embedding)) {
                $embedding = EmbeddingService::computeLocalHashVector($row['title'] . ' ' . (string)$row['description'], $attrs);
            }

            $this->masterCache[] = [
                'id'              => (int)$row['id'],
                'sku'             => $row['sku'],
                'title'           => $row['title'],
                'description'     => (string)$row['description'],
                'category'        => $row['category'],
                'brand'           => $row['brand'],
                'unit'            => $row['unit'],
                'reference_price' => $row['reference_price'],
                'currency'        => $row['currency'],
                'attributes'      => $attrs,
                'tokens'          => $tokens,
                'embedding'       => $embedding,
                'trigrams'        => Normalizer::trigrams($row['title']),
            ];
        }

        return $this->masterCache;
    }

    private function loadFeedback(): array
    {
        if (!empty($this->feedbackCache)) {
            return $this->feedbackCache;
        }
        $rows = $this->pdo->query(
            'SELECT normalized_text, master_product_id, decision FROM match_feedback ORDER BY id DESC LIMIT 1000'
        )->fetchAll();
        $this->feedbackCache = $rows;
        return $this->feedbackCache;
    }

    private function checkFeedback(string $queryNorm, int $masterId, array $feedbackRows): float
    {
        foreach ($feedbackRows as $fb) {
            if ((int)$fb['master_product_id'] !== $masterId) {
                continue;
            }
            if ($fb['normalized_text'] === $queryNorm) {
                return $fb['decision'] === 'confirmed' ? 0.22 : -0.35;
            }
        }
        return 0.0;
    }
}
