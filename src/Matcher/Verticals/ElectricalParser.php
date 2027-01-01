<?php
declare(strict_types=1);

namespace CatalogMatch\Matcher\Verticals;

/**
 * Elektrik & Otomasyon (Şalt, Sigorta, Kaçak Akım, Kontaktör, LED/Aydınlatma) ayrıştırıcısı.
 */
class ElectricalParser
{
    public static function extract(string $norm, array $attrs): array
    {
        $isSwitchgear = (bool)preg_match(
            '/\b(sigorta|otomat|mcb|w-otomat|kacak akim|rcd|rcbo|kontaktor|lc1d|salter|tmsh|tmas|termik|role|anahtar|priz|led|projekt[oö]r|panel)\b/',
            $norm
        );

        // MCB Curve + Rated Current (e.g., B16, C16, C25, D32, 16A)
        if (preg_match('/\b([bcd])\s*(\d{1,3})\s*a?\b/', $norm, $m)) {
            $val = (int)$m[2];
            if (in_array($val, [2, 4, 6, 10, 16, 20, 25, 32, 40, 50, 63, 80, 100, 125], true)) {
                $attrs['elec_curve'] = strtoupper($m[1]);
                $attrs['elec_current_a'] = $val;
                $isSwitchgear = true;
            }
        } elseif ($isSwitchgear && preg_match('/\b(\d{1,4})\s*a\b/', $norm, $m)) {
            $attrs['elec_current_a'] = (int)$m[1];
        }

        // Poles: 1P, 2P, 3P, 4P, 1P+N, 3P+N, 3x25A, 4x40A
        if (preg_match('/\b([1-4])\s*p(?:\+n)?\b/', $norm, $m)) {
            $attrs['elec_poles'] = (int)$m[1] . 'P';
            $isSwitchgear = true;
        } elseif (preg_match('/\b([24])\s*x\s*(\d{2,3})\s*a\b/', $norm, $m)) {
            $attrs['elec_poles'] = (int)$m[1] . 'P';
            $attrs['elec_current_a'] = (int)$m[2];
            $isSwitchgear = true;
        }

        // Breaking capacity: 4.5kA, 6kA, 10kA, 25kA
        if (preg_match('/\b(\d+(?:\.\d+)?)\s*ka\b/', $norm, $m)) {
            $attrs['elec_breaking_ka'] = (float)$m[1];
            $isSwitchgear = true;
        }

        // Residual current sensitivity: 30mA, 100mA, 300mA
        if (preg_match('/\b(10|30|100|300|500)\s*ma\b/', $norm, $m)) {
            $attrs['elec_sensitivity_ma'] = (int)$m[1];
            $attrs['elec_device_type'] = 'kacak_akim';
            $isSwitchgear = true;
        }

        // Voltage: 24V, 220V, 230V, 380V, 400V (AC/DC)
        if (preg_match('/\b(12|24|48|110|220|230|380|400)\s*v(?:\s*(ac|dc))?\b/', $norm, $m)) {
            $v = (int)$m[1];
            // Normalize 220V/230V -> 230V, 380V/400V -> 400V for B2B matching
            if ($v === 220) {
                $v = 230;
            } elseif ($v === 380) {
                $v = 400;
            }
            $attrs['elec_voltage_v'] = $v;
            if (!empty($m[2])) {
                $attrs['elec_current_type'] = strtoupper($m[2]);
            }
        }

        // Contactor code (e.g., LC1D09, LC1D25, 3RT2016)
        if (preg_match('/\b(lc1d\d{2,3}|3rt\d{4}|af\d{2})\b/', $norm, $m)) {
            $attrs['elec_part_code'] = strtoupper($m[1]);
            $attrs['elec_device_type'] = 'kontaktor';
            $isSwitchgear = true;
        }

        // Device subtype
        if (!isset($attrs['elec_device_type']) && $isSwitchgear) {
            if (preg_match('/\b(kacak akim|rcd|rcbo|kar)\b/', $norm)) {
                $attrs['elec_device_type'] = 'kacak_akim';
            } elseif (preg_match('/\b(kontaktor|lc1d)\b/', $norm)) {
                $attrs['elec_device_type'] = 'kontaktor';
            } elseif (preg_match('/\b(sigorta|otomat|mcb|w-otomat)\b/', $norm) || isset($attrs['elec_curve'])) {
                $attrs['elec_device_type'] = 'otomatik_sigorta';
            }
        }

        // Switchgear Brands
        if (preg_match('/\b(schneider|legrand|chint|sigma|eaton|moeller|entes|viko|federal|weidmuller|phoenix)\b/', $norm, $m)) {
            $attrs['brand'] = strtoupper($m[1]);
        }

        if ($isSwitchgear && ($attrs['category'] ?? null) !== 'elektrik_kablo' && ($attrs['category'] ?? null) !== 'elektrik_motor') {
            $attrs['category'] = 'elektrik_salt';
        }

        return $attrs;
    }
}
