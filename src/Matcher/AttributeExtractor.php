<?php
declare(strict_types=1);

namespace CatalogMatch\Matcher;

use CatalogMatch\Matcher\Verticals\VerticalRegistry;

/**
 * Extracts structured technical attributes from unstructured B2B product titles/descriptions.
 */
class AttributeExtractor
{
    public static function extract(string $title, string $description = '', ?string $vertical = null): array
    {
        $combined = trim($title . ' ' . $description);
        $norm = Normalizer::normalizeText($combined);

        $attrs = [
            'category'          => null,
            'material'          => null,
            'grade'             => null,
            'coating'           => null,
            'standard'          => null,
            'thickness_mm'      => null,
            'width_mm'          => null,
            'length_mm'         => null,
            'thread'            => null,
            'bolt_length_mm'    => null,
            'strength_class'    => null,
            'cable_type'        => null,
            'cable_cores'       => null,
            'cable_section_mm2' => null,
            'bearing_series'    => null,
            'bearing_seal'      => null,
            'pipe_dn'           => null,
            'pipe_pn'           => null,
            'pipe_od_mm'        => null,
            'power_kw'          => null,
            'rpm'               => null,
            'ip_rating'         => null,
            'brand'             => null,
        ];

        // 1. Standards (DIN, ISO, EN)
        if (preg_match('/\b(din|iso)(\d{3,5})\b/', $norm, $m)) {
            $std = strtoupper($m[1]) . ' ' . $m[2];
            // Normalize ISO equivalents to DIN canonical
            $isoToDin = [
                'ISO 4017' => 'DIN 933',
                'ISO 4014' => 'DIN 931',
                'ISO 4032' => 'DIN 934',
                'ISO 4762' => 'DIN 912',
                'ISO 7089' => 'DIN 125',
            ];
            $attrs['standard'] = $isoToDin[$std] ?? $std;
        } elseif (preg_match('/\ben\s?(\d{4,5})\b/', $norm, $m)) {
            $attrs['standard'] = 'EN ' . $m[1];
        }

        // 2. Grades & Material codes
        if (preg_match('/\b(dx51d|dx52d|dx53d|dx54d)\b/', $norm, $m)) {
            $attrs['grade'] = strtoupper($m[1]);
            $attrs['material'] = 'galvaniz';
        } elseif (preg_match('/\b(dc01|dc03|dc04)\b/', $norm, $m)) {
            $attrs['grade'] = strtoupper($m[1]);
            $attrs['material'] = 'dkp_celik';
        } elseif (preg_match('/\b(s235jr|s235|st37|st-37)\b/', $norm)) {
            $attrs['grade'] = 'S235JR';
            $attrs['material'] = 'karbon_celik';
        } elseif (preg_match('/\b(s355jr|s355|st52|st-52)\b/', $norm)) {
            $attrs['grade'] = 'S355JR';
            $attrs['material'] = 'karbon_celik';
        } elseif (preg_match('/\b(?:aisi)?316l?\b/', $norm, $m)) {
            $attrs['grade'] = str_ends_with($m[0], 'l') ? 'AISI 316L' : 'AISI 316';
            $attrs['material'] = 'paslanmaz';
        } elseif (preg_match('/\b(?:aisi)?304l?\b/', $norm, $m)) {
            $attrs['grade'] = str_ends_with($m[0], 'l') ? 'AISI 304L' : 'AISI 304';
            $attrs['material'] = 'paslanmaz';
        } elseif (preg_match('/\b(a2-70|a2|a4-80|a4)\b/', $norm, $m)) {
            $attrs['grade'] = strtoupper($m[1]);
            $attrs['material'] = 'paslanmaz';
        } elseif (preg_match('/\b(pprc|pp-r)\b/', $norm)) {
            $attrs['material'] = 'pprc';
        } elseif (preg_match('/\b(pe100|hdpe)\b/', $norm)) {
            $attrs['material'] = 'pe100';
        } elseif (preg_match('/\bpvc\b/', $norm)) {
            $attrs['material'] = 'pvc';
        } elseif (preg_match('/\b(pirinc|brass)\b/', $norm)) {
            $attrs['material'] = 'pirinc';
        } elseif (preg_match('/\b(bakir|cu)\b/', $norm)) {
            $attrs['material'] = 'bakir';
        } elseif (preg_match('/\b(aluminyum|alu|6063|6061|1050)\b/', $norm)) {
            $attrs['material'] = 'aluminyum';
        }

        // 3. Coatings
        if (preg_match('/\b(z100|z140|z180|z200|z275)\b/', $norm, $m)) {
            $attrs['coating'] = strtoupper($m[1]);
            if ($attrs['material'] === null || $attrs['material'] === 'karbon_celik') {
                $attrs['material'] = 'galvaniz';
            }
        } elseif (preg_match('/\b(galvanizli|galvaniz|galvanize|galv|hdg|sicak daldirma)\b/', $norm)) {
            $attrs['coating'] = 'GALVANIZ';
            if ($attrs['material'] === null || $attrs['material'] === 'karbon_celik') {
                $attrs['material'] = 'galvaniz';
            }
        } elseif (preg_match('/\b(dkp|soguk hadde)\b/', $norm)) {
            $attrs['coating'] = 'DKP';
            if ($attrs['material'] === null) {
                $attrs['material'] = 'dkp_celik';
            }
        } elseif (preg_match('/\b(siyah|hrp|sicak hadde)\b/', $norm)) {
            $attrs['coating'] = 'SIYAH';
            if ($attrs['material'] === null) {
                $attrs['material'] = 'karbon_celik';
            }
        } elseif (preg_match('/\b(paslanmaz|inox|krom)\b/', $norm)) {
            if ($attrs['material'] === null) {
                $attrs['material'] = 'paslanmaz';
            }
        }

        // 4. Category detection
        $attrs['category'] = self::detectCategory($norm, $attrs);

        // 5. Category-specific & universal numeric extractors

        // 5a. Fasteners: thread (M10, M12x40) & strength class (8.8, 10.9, 12.9)
        if (preg_match('/\bm(\d{1,2}(?:\.\d+)?)\s*x\s*(\d{1,3}(?:\.\d+)?)\b/', $norm, $m)) {
            $attrs['thread'] = 'M' . $m[1];
            $attrs['bolt_length_mm'] = (float)$m[2];
            $attrs['category'] = $attrs['category'] ?? 'baglanti_elemani';
        } elseif (preg_match('/\bm(\d{1,2})\b/', $norm, $m)) {
            $attrs['thread'] = 'M' . $m[1];
            $attrs['category'] = $attrs['category'] ?? 'baglanti_elemani';
        }

        if (preg_match('/\b(4\.8|5\.6|8\.8|10\.9|12\.9)\b/', $norm, $m)) {
            $attrs['strength_class'] = $m[1];
        }

        // 5b. Cables: type & cores x section (e.g. 3x2.5, 5x6, 3g2.5)
        if (preg_match('/\b(nyy|nym|ttr|h05vv-f|h05vvf|h07v-u|h07vu|nya|nhxmh|liyy|yvv|n2xh)\b/', $norm, $m)) {
            $ctype = strtoupper($m[1]);
            $cableMap = [
                'H05VV-F' => 'TTR',
                'H05VVF'  => 'TTR',
                'H07V-U'  => 'NYA',
                'H07VU'   => 'NYA',
                'YVV'     => 'NYY',
            ];
            $attrs['cable_type'] = $cableMap[$ctype] ?? $ctype;
            $attrs['category'] = 'elektrik_kablo';
        }
        if ($attrs['category'] === 'elektrik_kablo' && preg_match('/\b(\d{1,2})\s*[xg]\s*(\d+(?:\.\d+)?)\b/', $norm, $m)) {
            $attrs['cable_cores'] = (int)$m[1];
            $attrs['cable_section_mm2'] = (float)$m[2];
        }

        // 5c. Bearings: 4-5 digit series + seal (6205-2RS, 6304 ZZ, 22210)
        if ($attrs['category'] === 'rulman' || preg_match('/\b(6[023]\d{2}|222\d{2}|302\d{2}|322\d{2})[\-\s]?(2rs1|2rsh|2rs|rs|zz|2z|ddu|llu|c3)?\b/', $norm)) {
            if (preg_match('/\b(6[023]\d{2}|222\d{2}|302\d{2}|322\d{2})\b/', $norm, $m)) {
                $attrs['bearing_series'] = $m[1];
                $attrs['category'] = 'rulman';
            }
            if (preg_match('/\b(2rs1|2rsh|2rs|ddu|llu)\b/', $norm)) {
                $attrs['bearing_seal'] = '2RS';
            } elseif (preg_match('/\b(zz|2z)\b/', $norm)) {
                $attrs['bearing_seal'] = 'ZZ';
            } elseif (preg_match('/\brs\b/', $norm)) {
                $attrs['bearing_seal'] = 'RS';
            }
        }

        // 5d. Pipes & Valves: DN, PN, outer diameter
        if (preg_match('/\bdn(\d{2,4})\b/', $norm, $m)) {
            $attrs['pipe_dn'] = 'DN' . $m[1];
            $attrs['category'] = $attrs['category'] ?? 'boru_tesisat';
        }
        if (preg_match('/\bpn(\d{1,3})\b/', $norm, $m)) {
            $attrs['pipe_pn'] = 'PN' . $m[1];
        }
        if ($attrs['category'] === 'boru_tesisat') {
            if (preg_match('/\b(?:q|o|cap)?\s*(\d{2,3})\s*mm\b/', $norm, $m)) {
                $attrs['pipe_od_mm'] = (float)$m[1];
            } elseif (preg_match('/\b(\d{2,3})\s*x\s*(\d+(?:\.\d+)?)\b/', $norm, $m)) {
                $attrs['pipe_od_mm'] = (float)$m[1];
                $attrs['thickness_mm'] = (float)$m[2];
            }
        }

        // 5e. Motors: kW, RPM, IP
        if (preg_match('/\b(\d+(?:\.\d+)?)\s*kw\b/', $norm, $m)) {
            $attrs['power_kw'] = (float)$m[1];
            $attrs['category'] = $attrs['category'] ?? 'elektrik_motor';
        }
        if (preg_match('/\b(750|1000|1500|3000)\s*(?:rpm|d\/dk|dd|devir)\b/', $norm, $m)) {
            $attrs['rpm'] = (int)$m[1];
        }
        if (preg_match('/\b(ip\d{2})\b/', $norm, $m)) {
            $attrs['ip_rating'] = strtoupper($m[1]);
        }

        // 5f. Sheets & Profiles 3D / 2D dimensions (e.g., 1000x2000x1, 1.5x1250x2500, 40x40x2)
        if (in_array($attrs['category'], ['sac_levha', 'profil_demir', null], true)) {
            if (preg_match('/\b(\d+(?:\.\d+)?)x(\d+(?:\.\d+)?)x(\d+(?:\.\d+)?)\b/', $norm, $m)) {
                $nums = [(float)$m[1], (float)$m[2], (float)$m[3]];
                $sorted = $nums;
                sort($sorted);

                // Sheet pattern: 1 small thickness (<= 50) + 2 large sheet dims (>= 400)
                if ($sorted[0] <= 50.0 && $sorted[1] >= 400.0 && $sorted[2] >= 400.0) {
                    $attrs['thickness_mm'] = $sorted[0];
                    $attrs['width_mm'] = $sorted[1];
                    $attrs['length_mm'] = $sorted[2];
                    $attrs['category'] = $attrs['category'] ?? 'sac_levha';
                } elseif ($sorted[0] <= 20.0 && $sorted[1] >= 10.0 && $sorted[2] < 400.0) {
                    // Box profile / angle bar pattern: e.g. 40x40x2, 60x40x3
                    $attrs['thickness_mm'] = $sorted[0];
                    $attrs['width_mm'] = $sorted[1];
                    $attrs['length_mm'] = $sorted[2];
                    $attrs['category'] = $attrs['category'] ?? 'profil_demir';
                }
            } elseif (preg_match('/\b(\d{3,4})x(\d{3,4})\b/', $norm, $m)) {
                $d1 = (float)$m[1];
                $d2 = (float)$m[2];
                $attrs['width_mm'] = min($d1, $d2);
                $attrs['length_mm'] = max($d1, $d2);
                $attrs['category'] = $attrs['category'] ?? 'sac_levha';
            }
        }

        // 5g. Standalone thickness in mm (e.g. "10 mm", "1 mm", "1.5mm", "2,0 mm")
        if ($attrs['thickness_mm'] === null && in_array($attrs['category'], ['sac_levha', 'profil_demir', null], true)) {
            if (preg_match('/\b(\d+(?:\.\d+)?)\s*mm\b/', $norm, $m)) {
                $val = (float)$m[1];
                // Avoid confusing huge widths like 1000mm with thickness
                if ($val > 0 && $val <= 100.0) {
                    $attrs['thickness_mm'] = $val;
                }
            } elseif (preg_match('/\b(\d+(?:\.\d+)?)\s*cm\b/', $norm, $m)) {
                $valMm = (float)$m[1] * 10.0;
                if ($valMm > 0 && $valMm <= 100.0) {
                    $attrs['thickness_mm'] = $valMm;
                }
            }
        }

        // 6. Known industrial brands
        if (preg_match('/\b(skf|fag|nsk|ors|hes|oznur|prysmian|nexans|gamak|volt|abb|siemens|schneider|fischer|hilti|erdemir|borcelik|tatmetal|kalde|firat|duygu|duyar)\b/', $norm, $m)) {
            $attrs['brand'] = strtoupper($m[1]);
        }

        // 7. Apply modular domain-specific vertical parsers (Elektrik, Otomotiv, Medikal, Hırdavat)
        $attrs = VerticalRegistry::applyAll($norm, $attrs, $vertical);

        // Strip nulls for clean JSON representation
        return array_filter($attrs, static fn($v) => $v !== null);
    }

    private static function detectCategory(string $norm, array $attrs): ?string
    {
        if (preg_match('/\b(kablo|nyy|nym|ttr|h05vv|h07v|nya|nhxmh|liyy|yvv|n2xh)\b/', $norm)) {
            return 'elektrik_kablo';
        }
        if (preg_match('/\b(rulman|bilyali|bilyeli|bearing|620\d|630\d|600\d)\b/', $norm)) {
            return 'rulman';
        }
        if (preg_match('/\b(civata|somun|pul|rondela|saplama|gijon|bolt|nut|washer|din933|din934|din931|din912|din125|din975)\b/', $norm)) {
            return 'baglanti_elemani';
        }
        if (preg_match('/\b(boru|vana|valf|valve|dirsek|manson|flans|pprc|pe100|dn\d{2,3}|pn\d{1,2})\b/', $norm)) {
            return 'boru_tesisat';
        }
        if (preg_match('/\b(profil|kutu|kosebent|lama|ipe\d+|npu\d+|hea\d+|heb\d+)\b/', $norm)) {
            return 'profil_demir';
        }
        if (preg_match('/\b(motor|asenkron|reduktor|kw|ie2|ie3)\b/', $norm)) {
            return 'elektrik_motor';
        }
        if (preg_match('/\b(sac|levha|plaka|rulo|sheet|plate|dx51d|dx52d|dc01|dkp|hrp|z100|z140|z200|z275)\b/', $norm)) {
            return 'sac_levha';
        }
        if (isset($attrs['material']) && in_array($attrs['material'], ['galvaniz', 'dkp_celik'], true)) {
            return 'sac_levha';
        }
        return null;
    }
}
