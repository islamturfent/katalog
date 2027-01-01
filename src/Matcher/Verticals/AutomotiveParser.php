<?php
declare(strict_types=1);

namespace CatalogMatch\Matcher\Verticals;

/**
 * Otomotiv Yedek Parça & Madeni Yağ ayrıştırıcısı (OEM kodları, filtreler, fren, motor yağları).
 */
class AutomotiveParser
{
    /**
     * Common OEM / aftermarket cross-reference equivalence table for demo & B2B auto catalogs.
     */
    private const CROSS_REF = [
        'HU7197X'    => 'OEM-06D115562',
        '06D115562'  => 'OEM-06D115562',
        'OX188D'     => 'OEM-06D115562',
        'W71295'     => 'OEM-04E115561H',
        '04E115561H' => 'OEM-04E115561H',
        'OC9771'     => 'OEM-04E115561H',
        'P85075'     => 'OEM-1K0698151',
        '1K0698151'  => 'OEM-1K0698151',
        'GDB1550'    => 'OEM-1K0698151',
        '0986494019' => 'OEM-1K0698151',
    ];

    public static function extract(string $norm, array $attrs): array
    {
        $isAuto = (bool)preg_match(
            '/\b(filtre|filtresi|balata|fren|disk|motor yagi|yag|sanziman|buji|triger|kayis|amortisor|rot|salincak|oem|mann|mahle|brembo|trw|valeo|castrol|mobil|motul|shell|total|ferodo)\b/',
            $norm
        );

        // 1. Oil viscosity (e.g., 5W-30, 5W30, 10W-40, 0W-20)
        if (preg_match('/\b(\d{1,2}w)[\-\s]?(\d{2})\b/', $norm, $m)) {
            $attrs['auto_viscosity'] = strtoupper($m[1]) . '-' . $m[2];
            $attrs['auto_part_type'] = 'motor_yagi';
            $isAuto = true;
        }

        // Oil standards (ACEA C3, C2, A3/B4, API SP/SN, VW 504/507)
        if (preg_match('/\bacea\s*(c[1-5]|a3\/b4|a5\/b5)\b/', $norm, $m)) {
            $attrs['auto_oil_spec'] = 'ACEA ' . strtoupper($m[1]);
        } elseif (preg_match('/\b(c3|c2|a3\/b4)\b/', $norm, $m) && isset($attrs['auto_viscosity'])) {
            $attrs['auto_oil_spec'] = 'ACEA ' . strtoupper($m[1]);
        }

        // Volume in Liters (1L, 4L, 5L, 20L, 4 litre)
        if ($isAuto && preg_match('/\b(\d+(?:\.\d+)?)\s*(?:lt|litre|l)\b/', $norm, $m)) {
            $attrs['volume_l'] = (float)$m[1];
        }

        // 2. OEM & Aftermarket Filter/Brake Codes (compact alphanumeric match)
        $compact = strtoupper(preg_replace('/[^a-z0-9]+/', '', $norm) ?? '');
        foreach (self::CROSS_REF as $code => $canonicalOem) {
            if (str_contains($compact, $code)) {
                $attrs['auto_oem_group'] = $canonicalOem;
                $attrs['auto_part_code'] = $code;
                $isAuto = true;
                break;
            }
        }

        // Generic OEM pattern if not in cross-ref table (e.g., 04E 115 561 H or 7700274177)
        if (!isset($attrs['auto_part_code']) && $isAuto) {
            if (preg_match('/\b([0-9][a-z0-9]{2}\s?\d{3}\s?\d{3}\s?[a-z]?)\b/', $norm, $m)) {
                $attrs['auto_part_code'] = strtoupper(str_replace(' ', '', $m[1]));
            } elseif (preg_match('/\b(hu\s?\d{3}\/?\d?\s?x?|w\s?\d{3}\/?\d{1,2}|oc\s?\d{3}\/?\d?|gdb\s?\d{4}|p\s?\d{5})\b/', $norm, $m)) {
                $attrs['auto_part_code'] = strtoupper(preg_replace('/[\s\/]+/', '', $m[1]) ?? $m[1]);
            }
        }

        // 3. Part subtype & Axle position
        if (!isset($attrs['auto_part_type']) && $isAuto) {
            if (preg_match('/\byag\s*filtre/', $norm)) {
                $attrs['auto_part_type'] = 'yag_filtresi';
            } elseif (preg_match('/\bhava\s*filtre/', $norm)) {
                $attrs['auto_part_type'] = 'hava_filtresi';
            } elseif (preg_match('/\b(polen|kabin)\s*filtre/', $norm)) {
                $attrs['auto_part_type'] = 'polen_filtresi';
            } elseif (preg_match('/\b(yakit|mazot|benzin)\s*filtre/', $norm)) {
                $attrs['auto_part_type'] = 'yakit_filtresi';
            } elseif (preg_match('/\bfren\s*balata|\bbalata\b/', $norm)) {
                $attrs['auto_part_type'] = 'fren_balatasi';
            } elseif (preg_match('/\bfren\s*disk|\bdisk\b/', $norm) && !preg_match('/\b(kesme|taslama|zimpara)\b/', $norm)) {
                $attrs['auto_part_type'] = 'fren_diski';
            }
        }

        if ($isAuto) {
            if (preg_match('/\b(on|front)\b/', $norm)) {
                $attrs['auto_position'] = 'ON';
            } elseif (preg_match('/\b(arka|rear)\b/', $norm)) {
                $attrs['auto_position'] = 'ARKA';
            }
        }

        // Automotive Brands
        if (preg_match('/\b(mann|mahle|bosch|brembo|trw|valeo|castrol|mobil|motul|shell|total|ferodo|filtron|sachs|luk|gates|skf)\b/', $norm, $m)) {
            $attrs['brand'] = strtoupper($m[1]);
        }

        if ($isAuto && ($attrs['category'] ?? null) === null) {
            $attrs['category'] = 'otomotiv_yedek';
        }

        return $attrs;
    }
}
