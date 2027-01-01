<?php
declare(strict_types=1);

namespace CatalogMatch\Matcher\Verticals;

/**
 * Hırdavat, Aşındırıcı, Yapıştırıcı & El Aletleri ayrıştırıcısı.
 */
class HardwareParser
{
    public static function extract(string $norm, array $attrs): array
    {
        $isHw = (bool)preg_match(
            '/\b(kesme tasi|kesme diski|taslama|flap|zimpara|matkap ucu|sds|hss|dubel|silikon|mastik|kopuk|poliuretan|lokma|anahtar takimi|karbosan|izeltas|sista|soudal|makita|dewalt|klinger|zimb|percin)\b/',
            $norm
        );

        // 1. Abrasive Disc Diameter (115mm, 125mm, 180mm, 230mm) & Thickness (1.0mm, 1.6mm, 3.0mm)
        if (preg_match('/\b(115|125|150|180|230)\s*x\s*(\d+(?:\.\d+)?)\s*(?:x\s*(\d+(?:\.\d+)?))?\b/', $norm, $m)) {
            $attrs['hw_disc_dia_mm'] = (int)$m[1];
            $attrs['thickness_mm'] = (float)$m[2];
            $isHw = true;
        } elseif ($isHw && preg_match('/\b(115|125|150|180|230)\s*mm\b/', $norm, $m)) {
            $attrs['hw_disc_dia_mm'] = (int)$m[1];
        }

        // 2. Sandpaper / Flap Grit (P40, P60, P80, P120, P180, P240, 80 kum)
        if (preg_match('/\bp(40|60|80|100|120|150|180|220|240|320|400|600)\b/', $norm, $m)) {
            $attrs['hw_grit'] = 'P' . $m[1];
            $isHw = true;
        } elseif (preg_match('/\b(40|60|80|100|120|150|180|220|240|320|400)\s*kum\b/', $norm, $m)) {
            $attrs['hw_grit'] = 'P' . $m[1];
            $isHw = true;
        }

        // 3. Drill Bit Shank & Size (SDS-Plus, SDS-Max, HSS, 8x160)
        if (preg_match('/\bsds[\-\s]?(plus|max)\b/', $norm, $m)) {
            $attrs['hw_shank'] = 'SDS-' . strtoupper($m[1]);
            $isHw = true;
        } elseif (preg_match('/\bhss(?:\-?(?:co|g|r|tin))?\b/', $norm, $m)) {
            $attrs['hw_shank'] = strtoupper($m[0]);
            $isHw = true;
        }
        if ($isHw && preg_match('/\b(matkap|dubel)\b/', $norm) && preg_match('/\b(\d{1,2})\s*x\s*(\d{2,3})\b/', $norm, $m)) {
            $attrs['hw_dia_mm'] = (int)$m[1];
            $attrs['length_mm'] = (float)$m[2];
        }

        // 4. Silicone / Sealant cartridge volume & type (280ml, 310ml, 600ml, notr, asetik)
        if (preg_match('/\b(silikon|mastik|kopuk|yapistirici)\b/', $norm)) {
            $isHw = true;
            if (preg_match('/\b(280|300|310|600|750|850)\s*ml\b/', $norm, $m)) {
                $attrs['hw_volume_ml'] = (int)$m[1];
            }
            if (preg_match('/\b(notr|neutral)\b/', $norm)) {
                $attrs['hw_chem_type'] = 'NOTR';
            } elseif (preg_match('/\b(asetik|acetic|universel|genel amacli)\b/', $norm)) {
                $attrs['hw_chem_type'] = 'ASETIK';
            }
            if (preg_match('/\b(seffaf|transparan|clear)\b/', $norm)) {
                $attrs['hw_color'] = 'SEFFAF';
            } elseif (preg_match('/\b(beyaz|white)\b/', $norm)) {
                $attrs['hw_color'] = 'BEYAZ';
            } elseif (preg_match('/\b(siyah|black)\b/', $norm)) {
                $attrs['hw_color'] = 'SIYAH';
            } elseif (preg_match('/\b(gri|grey)\b/', $norm)) {
                $attrs['hw_color'] = 'GRI';
            }
        }

        // Subtype
        if ($isHw) {
            if (preg_match('/\b(kesme tasi|kesme diski|inox kesme)\b/', $norm)) {
                $attrs['hw_type'] = 'kesme_diski';
            } elseif (preg_match('/\b(flap|zimpara)\b/', $norm)) {
                $attrs['hw_type'] = 'zimpara';
            } elseif (preg_match('/\bmatkap\b/', $norm)) {
                $attrs['hw_type'] = 'matkap_ucu';
            } elseif (preg_match('/\bdubel\b/', $norm)) {
                $attrs['hw_type'] = 'dubel';
            } elseif (preg_match('/\b(silikon|mastik)\b/', $norm)) {
                $attrs['hw_type'] = 'silikon_mastik';
            }
        }

        // Brands
        if (preg_match('/\b(karbosan|norton|klingspor|sista|soudal|henkel|makita|dewalt|izeltas|ceta form|fischer|hilti|bosch)\b/', $norm, $m)) {
            $attrs['brand'] = strtoupper($m[1]);
        }

        if ($isHw && !in_array($attrs['category'] ?? null, ['medikal_sarf', 'otomotiv_yedek', 'elektrik_salt'], true)) {
            $attrs['category'] = 'hirdavat_asindirici';
        }

        return $attrs;
    }
}
