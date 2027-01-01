<?php
declare(strict_types=1);

namespace CatalogMatch\Matcher\Verticals;

/**
 * Medikal & Sağlık Sarf Malzemesi ayrıştırıcısı (Gauge, mL, Sterilite, Eldiven, Sütür, UBB/GTIN).
 */
class MedicalParser
{
    public static function extract(string $norm, array $attrs): array
    {
        $isMedical = (bool)preg_match(
            '/\b(enjektor|siringa|kanul|brannul|intraket|kateter|eldiven|nitril|lateks|latex|steril|non-steril|gazli bez|spanc|sutur|vicryl|prolene|pga|maske|flaster|serum|luer|disposable|muayene|cerrahi|ubb|uts)\b/',
            $norm
        );

        // 1. Needle / Cannula Gauge (e.g., 18G, 20G, 21G, 22G, 24G)
        if (preg_match('/\b(14|16|18|20|21|22|23|24|25|26|27|30)\s*g\b/', $norm, $m)) {
            $attrs['med_gauge'] = $m[1] . 'G';
            $isMedical = true;
        }

        // 2. Syringe / Fluid Volume in mL (2ml, 5ml, 10ml, 20ml, 50ml, 10cc)
        if ($isMedical && preg_match('/\b(\d+(?:\.\d+)?)\s*(?:ml|cc)\b/', $norm, $m)) {
            $attrs['med_volume_ml'] = (float)$m[1];
        }

        // 3. Medical Glove Material & Powder & Size
        if (preg_match('/\b(nitril|nitrile)\b/', $norm)) {
            $attrs['material'] = 'nitril';
            $isMedical = true;
        } elseif (preg_match('/\b(lateks|latex)\b/', $norm)) {
            $attrs['material'] = 'lateks';
            $isMedical = true;
        } elseif (preg_match('/\b(vinil|vinyl)\b/', $norm)) {
            $attrs['material'] = 'vinil';
            $isMedical = true;
        }

        if (preg_match('/\b(pudrasiz|powder[\-\s]?free)\b/', $norm)) {
            $attrs['med_powder'] = 'PUDRASIZ';
            $isMedical = true;
        } elseif (preg_match('/\b(pudrali|powdered)\b/', $norm)) {
            $attrs['med_powder'] = 'PUDRALI';
            $isMedical = true;
        }

        if ($isMedical && preg_match('/\b(eldiven|onluk|bone|maske)\b/', $norm)) {
            if (preg_match('/\b(xs|small|medium|large|xl|xxl|s|m|l)\b/', $norm, $m)) {
                $sizeMap = [
                    'SMALL' => 'S', 'MEDIUM' => 'M', 'LARGE' => 'L',
                    'XS' => 'XS', 'S' => 'S', 'M' => 'M', 'L' => 'L', 'XL' => 'XL', 'XXL' => 'XXL',
                ];
                $attrs['med_size'] = $sizeMap[strtoupper($m[1])] ?? strtoupper($m[1]);
            }
        }

        // 4. Sterility
        if (preg_match('/\b(non[\-\s]?steril|steril degil)\b/', $norm)) {
            $attrs['med_sterility'] = 'NON_STERIL';
            $isMedical = true;
        } elseif (preg_match('/\bsteril\b/', $norm)) {
            $attrs['med_sterility'] = 'STERIL';
            $isMedical = true;
        }

        // 5. Luer tip
        if (preg_match('/\bluer[\-\s]?lock\b/', $norm)) {
            $attrs['med_connector'] = 'LUER_LOCK';
        } elseif (preg_match('/\bluer[\-\s]?slip\b/', $norm)) {
            $attrs['med_connector'] = 'LUER_SLIP';
        }

        // 6. Suture USP size (e.g., 2/0, 3/0, 4/0)
        if (preg_match('/\b(?:usp\s*)?([1-6]\/0)\b/', $norm, $m)) {
            $attrs['med_suture_usp'] = 'USP ' . $m[1];
            $isMedical = true;
        }

        // 7. Pack count (100'lü, 100 adet, 50li)
        if ($isMedical && preg_match('/\b(25|50|100|200)\s*(?:lu|li|adet|lik|pcs)\b/', $norm, $m)) {
            $attrs['pack_qty'] = (int)$m[1];
        }

        // 8. GTIN / UBB Barcode (13 digits)
        if (preg_match('/\b(869\d{10}|\d{13})\b/', $norm, $m)) {
            $attrs['gtin_barcode'] = $m[1];
        }

        // Product subtype
        if ($isMedical) {
            if (preg_match('/\b(enjektor|siringa)\b/', $norm)) {
                $attrs['med_type'] = 'enjektor';
            } elseif (preg_match('/\b(kanul|brannul|intraket|kateter)\b/', $norm)) {
                $attrs['med_type'] = 'iv_kanul';
            } elseif (preg_match('/\beldiven\b/', $norm)) {
                $attrs['med_type'] = 'muayene_eldiveni';
            } elseif (preg_match('/\b(gazli bez|spanc)\b/', $norm)) {
                $attrs['med_type'] = 'spanc';
            } elseif (preg_match('/\b(sutur|vicryl|prolene|pga)\b/', $norm)) {
                $attrs['med_type'] = 'sutur';
            }
        }

        if ($isMedical) {
            $attrs['category'] = 'medikal_sarf';
        }

        return $attrs;
    }
}
