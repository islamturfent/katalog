<?php
declare(strict_types=1);

namespace CatalogMatch\Matcher;

class Normalizer
{
    private const TR_MAP = [
        'İ' => 'i', 'I' => 'i', 'ı' => 'i',
        'Ş' => 's', 'ş' => 's',
        'Ğ' => 'g', 'ğ' => 'g',
        'Ü' => 'u', 'ü' => 'u',
        'Ö' => 'o', 'ö' => 'o',
        'Ç' => 'c', 'ç' => 'c',
        '×' => 'x', 'Ø' => 'dn', 'ø' => 'dn',
    ];

    /**
     * Domain synonyms mapped to canonical tokens for B2B industrial catalogs.
     */
    private const SYNONYMS = [
        // Sheets & steel
        'galvanizli' => 'galvaniz',
        'galvanize'  => 'galvaniz',
        'galv'       => 'galvaniz',
        'galvanized' => 'galvaniz',
        'hdg'        => 'galvaniz',
        'dx51d'      => 'galvaniz',
        'dx52d'      => 'galvaniz',
        'z100'       => 'galvaniz',
        'z140'       => 'galvaniz',
        'z200'       => 'galvaniz',
        'z275'       => 'galvaniz',
        'levha'      => 'sac',
        'plaka'      => 'sac',
        'sheet'      => 'sac',
        'plate'      => 'sac',
        'rulo'       => 'sac',
        'st37'       => 's235jr',
        'st52'       => 's355jr',
        'hrp'        => 'siyah',
        'dc01'       => 'dkp',
        'inox'       => 'paslanmaz',
        'krom'       => 'paslanmaz',
        'stainless'  => 'paslanmaz',
        'aisi304'    => '304',
        'aisi316'    => '316',

        // Fasteners
        'bolt'       => 'civata',
        'vida'       => 'civata',
        'altikose'   => 'civata',
        'akb'        => 'civata',
        'imbus'      => 'civata',
        'iso4017'    => 'din933',
        'iso4014'    => 'din931',
        'iso4032'    => 'din934',
        'iso4762'    => 'din912',
        'nut'        => 'somun',
        'rondela'    => 'pul',
        'washer'     => 'pul',
        'gijon'      => 'saplama',

        // Cables
        'cable'      => 'kablo',
        'h05vv-f'    => 'ttr',
        'h05vvf'     => 'ttr',
        'h07v-u'     => 'nya',
        'h07vu'      => 'nya',
        'yvv'        => 'nyy',
        'cu'         => 'bakir',

        // Bearings
        'bearing'    => 'rulman',
        'bilyali'    => 'rulman',
        'bilyeli'    => 'rulman',
        '2rs1'       => '2rs',
        '2rsh'       => '2rs',
        'ddu'        => '2rs',
        'llu'        => '2rs',
        '2z'         => 'zz',

        // Pipes & valves
        'pipe'       => 'boru',
        'valf'       => 'vana',
        'valve'      => 'vana',
        'kuresel'    => 'kuresel',

        // Profiles
        'kosebent'   => 'profil',
        'kutu'       => 'profil',

        // Electrical switchgear
        'otomat'     => 'sigorta',
        'w-otomat'   => 'sigorta',
        'mcb'        => 'sigorta',
        'rcd'        => 'kacak',
        'rcbo'       => 'kacak',
        'kar'        => 'kacak',

        // Medical
        'siringa'    => 'enjektor',
        'brannul'    => 'kanul',
        'intraket'   => 'kanul',
        'spanc'      => 'gazli',
        'nitrile'    => 'nitril',
        'latex'      => 'lateks',
        'powder-free'=> 'pudrasiz',

        // Hardware
        'kesme'      => 'disk',
        'tasi'       => 'disk',
        'diski'      => 'disk',
        'flap'       => 'zimpara',

        // Units & noise
        'adet'       => '',
        'ad'         => '',
        'pcs'        => '',
        'mt'         => 'm',
        'metre'      => 'm',
        'kalite'     => '',
        'kalinlik'   => '',
        'ebat'       => '',
        'olcu'       => '',
        'tip'        => '',
        'seri'       => '',
        'standart'   => '',
    ];

    public static function toAsciiLower(string $text): string
    {
        $replaced = strtr($text, self::TR_MAP);
        return strtolower($replaced);
    }

    public static function normalizeText(string $text): string
    {
        $s = self::toAsciiLower($text);
        // Convert decimal commas between digits: 1,5 -> 1.5
        $s = preg_replace('/(\d),(\d)/', '$1.$2', $s) ?? $s;
        // Normalize dimension multipliers: "1000 * 2000 x 1" -> "1000x2000x1"
        $s = preg_replace('/(\d)\s*[x\*]\s*(\d)/', '$1x$2', $s) ?? $s;
        $s = preg_replace('/(\d)\s*[x\*]\s*(\d)/', '$1x$2', $s) ?? $s;
        // Normalize DIN / ISO / AISI / DN / PN spaces: "din 933" -> "din933"
        $s = preg_replace('/\b(din|iso|en|aisi|dn|pn)\s+(\d+)/', '$1$2', $s) ?? $s;
        // Normalize "10 mm" -> "10mm" only in separate copy if needed; keep clean spaces here
        $s = preg_replace('/[^a-z0-9\.\-\/\" ]+/', ' ', $s) ?? $s;
        $s = preg_replace('/\s+/', ' ', trim($s)) ?? trim($s);
        return $s;
    }

    /**
     * Tokenize and expand with domain canonical synonyms.
     *
     * @return string[]
     */
    public static function tokenize(string $text): array
    {
        $norm = self::normalizeText($text);
        if ($norm === '') {
            return [];
        }

        $rawTokens = preg_split('/[\s\/]+/', $norm, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $tokens = [];

        foreach ($rawTokens as $tok) {
            $tok = trim($tok, '.-');
            if ($tok === '' || $tok === 'mm' || $tok === 'cm' || $tok === 'kg') {
                continue;
            }
            // Strip trailing mm on pure numbers for token matching: 10mm -> 10
            if (preg_match('/^(\d+(?:\.\d+)?)mm$/', $tok, $m)) {
                $tok = (string)(float)$m[1];
            }

            if (array_key_exists($tok, self::SYNONYMS)) {
                $mapped = self::SYNONYMS[$tok];
                if ($mapped !== '') {
                    $tokens[$mapped] = true;
                    // Also keep original technical code if it looks alphanumeric (e.g. dx51d, z100)
                    if (preg_match('/[a-z]/', $tok) && preg_match('/\d/', $tok)) {
                        $tokens[$tok] = true;
                    }
                }
            } else {
                $tokens[$tok] = true;
            }
        }

        return array_keys($tokens);
    }

    /**
     * Character trigrams for fuzzy resilience against typos & abbreviations.
     *
     * @return string[]
     */
    public static function trigrams(string $text): array
    {
        $clean = preg_replace('/[^a-z0-9]+/', '', self::normalizeText($text)) ?? '';
        $len = strlen($clean);
        if ($len < 3) {
            return $clean === '' ? [] : [$clean];
        }
        $grams = [];
        for ($i = 0; $i <= $len - 3; $i++) {
            $grams[substr($clean, $i, 3)] = true;
        }
        return array_keys($grams);
    }

    public static function jaccard(array $a, array $b): float
    {
        if (empty($a) || empty($b)) {
            return 0.0;
        }
        $setA = array_flip($a);
        $setB = array_flip($b);
        $inter = count(array_intersect_key($setA, $setB));
        $union = count($setA) + count($setB) - $inter;
        return $union > 0 ? $inter / $union : 0.0;
    }

    public static function dice(array $a, array $b): float
    {
        if (empty($a) || empty($b)) {
            return 0.0;
        }
        $setA = array_flip($a);
        $setB = array_flip($b);
        $inter = count(array_intersect_key($setA, $setB));
        return (2.0 * $inter) / (count($setA) + count($setB));
    }

    /**
     * Query coverage: fraction of query tokens present in target.
     * Crucial for B2B where supplier names are terse ("DX51D Z100 1 mm") vs rich master descriptions.
     */
    public static function queryCoverage(array $queryTokens, array $targetTokens): float
    {
        if (empty($queryTokens) || empty($targetTokens)) {
            return 0.0;
        }
        $setQ = array_flip($queryTokens);
        $setT = array_flip($targetTokens);
        $inter = count(array_intersect_key($setQ, $setT));
        return $inter / count($setQ);
    }
}
