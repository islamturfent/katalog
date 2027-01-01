<?php
declare(strict_types=1);

namespace CatalogMatch\Integrations;

/**
 * ERP Payload Adapter for Turkish B2B ERP systems:
 * - Logo Tiger / Go3 (LG_xxx_ITEMS XML & JSON)
 * - Mikro Run / Jump / Fly (STOKLAR JSON)
 * - Netsis (TBLSTSABIT JSON)
 */
class ErpAdapter
{
    public const SUPPORTED = ['logo', 'mikro', 'netsis'];

    /**
     * Normalize incoming ERP payload (JSON array, object, or Logo XML string) into canonical matching items.
     *
     * @param string $erpType logo | mikro | netsis
     * @param mixed  $payload
     * @return array<int, array<string, mixed>>
     */
    public static function parseInput(string $erpType, mixed $payload): array
    {
        $erpType = strtolower(trim($erpType));

        if ($erpType === 'logo') {
            return self::parseLogo($payload);
        }
        if ($erpType === 'mikro') {
            return self::parseMikro($payload);
        }
        if ($erpType === 'netsis') {
            return self::parseNetsis($payload);
        }

        throw new \InvalidArgumentException("Desteklenmeyen ERP tipi: {$erpType}. Desteklenenler: logo, mikro, netsis.");
    }

    /**
     * Format matched catalog results back into ERP-ready import schema.
     */
    public static function formatOutput(string $erpType, array $matchedRows): array
    {
        $erpType = strtolower(trim($erpType));

        if ($erpType === 'logo') {
            $items = [];
            $xmlLines = ['<?xml version="1.0" encoding="UTF-8"?>', '<ITEMS>'];
            foreach ($matchedRows as $r) {
                $best = $r['best_match'] ?? null;
                $masterSku = $best ? (string)$best['sku'] : '';
                $scorePct = $best ? round(((float)$best['score']) * 100, 1) : 0;
                $items[] = [
                    'CODE'          => $r['erp_code'],
                    'NAME'          => $r['raw_title'],
                    'SPECODE2'      => $masterSku,
                    'SPECODE3'      => strtoupper((string)$r['decision']),
                    'MASTER_TITLE'  => $best['title'] ?? null,
                    'MATCH_SCORE'   => $scorePct,
                ];
                $xmlLines[] = '  <ITEM DBOP="UPD">';
                $xmlLines[] = '    <CODE>' . self::xmlEsc((string)$r['erp_code']) . '</CODE>';
                $xmlLines[] = '    <SPECODE2>' . self::xmlEsc($masterSku) . '</SPECODE2>';
                $xmlLines[] = '    <SPECODE3>' . self::xmlEsc(strtoupper((string)$r['decision'])) . '</SPECODE3>';
                $xmlLines[] = '  </ITEM>';
            }
            $xmlLines[] = '</ITEMS>';
            return [
                'erp'         => 'Logo Tiger / Go3 (ITEMS)',
                'sync_target' => 'LG_xxx_ITEMS.SPECODE2 (Ana Katalog SKU)',
                'records'     => $items,
                'xml_export'  => implode("\n", $xmlLines),
            ];
        }

        if ($erpType === 'mikro') {
            $records = [];
            foreach ($matchedRows as $r) {
                $best = $r['best_match'] ?? null;
                $records[] = [
                    'sto_kod'            => $r['erp_code'],
                    'sto_isim'           => $r['raw_title'],
                    'sto_uretici_kodu'   => $best['sku'] ?? '',
                    'sto_altgrup_kod'    => $best['category'] ?? '',
                    'sto_eslesme_durumu' => $r['decision'],
                    'sto_guven_skoru'    => $best ? round(((float)$best['score']) * 100, 1) : 0,
                ];
            }
            return [
                'erp'         => 'Mikro Run / Jump / Fly (STOKLAR)',
                'sync_target' => 'STOKLAR.sto_uretici_kodu',
                'records'     => $records,
            ];
        }

        // Netsis TBLSTSABIT
        $records = [];
        foreach ($matchedRows as $r) {
            $best = $r['best_match'] ?? null;
            $records[] = [
                'STOK_KODU'   => $r['erp_code'],
                'STOK_ADI'    => $r['raw_title'],
                'KOD_2'       => $best['sku'] ?? '',
                'KOD_3'       => strtoupper((string)$r['decision']),
                'GRUP_KODU'   => $best['category'] ?? '',
                'MATCH_SCORE' => $best ? round(((float)$best['score']) * 100, 1) : 0,
            ];
        }
        return [
            'erp'         => 'Netsis Enterprise (TBLSTSABIT)',
            'sync_target' => 'TBLSTSABIT.KOD_2',
            'records'     => $records,
        ];
    }

    public static function samplePayload(string $erpType): array
    {
        $erpType = strtolower(trim($erpType));

        if ($erpType === 'logo') {
            $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<ITEMS>
  <ITEM>
    <CODE>150.01.001</CODE>
    <NAME>DX51D Z100 1 mm Galvaniz Sac</NAME>
    <STGRPCODE>SAC</STGRPCODE>
    <PRODUCERCODE>BORCELIK</PRODUCERCODE>
    <UNITSETREF>KG</UNITSETREF>
  </ITEM>
  <ITEM>
    <CODE>150.02.044</CODE>
    <NAME>Schneider C16 3P 6kA Otomat Sigorta</NAME>
    <STGRPCODE>ELEKTRIK</STGRPCODE>
    <PRODUCERCODE>SCHNEIDER</PRODUCERCODE>
    <UNITSETREF>ADET</UNITSETREF>
  </ITEM>
  <ITEM>
    <CODE>150.03.112</CODE>
    <NAME>Mann HU 719/7 x Yag Filtresi</NAME>
    <STGRPCODE>OTOMOTIV</STGRPCODE>
    <PRODUCERCODE>MANN</PRODUCERCODE>
    <UNITSETREF>ADET</UNITSETREF>
  </ITEM>
  <ITEM>
    <CODE>150.04.019</CODE>
    <NAME>20G Pembe Brannul IV Kanul Steril</NAME>
    <STGRPCODE>MEDIKAL</STGRPCODE>
    <PRODUCERCODE>BICAKCILAR</PRODUCERCODE>
    <UNITSETREF>ADET</UNITSETREF>
  </ITEM>
  <ITEM>
    <CODE>150.05.088</CODE>
    <NAME>Karbosan 115x1.0mm Inox Kesme Tasi</NAME>
    <STGRPCODE>HIRDAVAT</STGRPCODE>
    <PRODUCERCODE>KARBOSAN</PRODUCERCODE>
    <UNITSETREF>ADET</UNITSETREF>
  </ITEM>
</ITEMS>
XML;
            return [
                'erp_type' => 'logo',
                'format'   => 'xml',
                'payload'  => $xml,
            ];
        }

        if ($erpType === 'mikro') {
            return [
                'erp_type' => 'mikro',
                'format'   => 'json',
                'payload'  => [
                    'STOKLAR' => [
                        ['sto_kod' => 'STK-0010', 'sto_isim' => 'Galvaniz Sac 1000x2000x1', 'sto_birim1_ad' => 'KG', 'sto_anagrup_kod' => 'METAL'],
                        ['sto_kod' => 'STK-0024', 'sto_isim' => '4x40A 30mA Kacak Akim Rolesi', 'sto_birim1_ad' => 'ADET', 'sto_anagrup_kod' => 'SALT'],
                        ['sto_kod' => 'STK-0039', 'sto_isim' => 'Castrol Edge 5W-30 C3 4L Motor Yagi', 'sto_birim1_ad' => 'ADET', 'sto_anagrup_kod' => 'OTO'],
                        ['sto_kod' => 'STK-0051', 'sto_isim' => 'Nitril Muayene Eldiveni Pudrasiz Large 100lu', 'sto_birim1_ad' => 'KUTU', 'sto_anagrup_kod' => 'MED'],
                        ['sto_kod' => 'STK-0077', 'sto_isim' => 'Bosch SDS-Plus 8x160 Beton Matkap Ucu', 'sto_birim1_ad' => 'ADET', 'sto_anagrup_kod' => 'HRD'],
                    ],
                ],
            ];
        }

        return [
            'erp_type' => 'netsis',
            'format'   => 'json',
            'payload'  => [
                'TBLSTSABIT' => [
                    ['STOK_KODU' => 'NET-1001', 'STOK_ADI' => '10 mm galvanizli sac', 'OLCU_BR1' => 'KG', 'GRUP_KODU' => 'SAC'],
                    ['STOK_KODU' => 'NET-2040', 'STOK_ADI' => 'LC1D25 220V AC Kontaktor 25A', 'OLCU_BR1' => 'AD', 'GRUP_KODU' => 'ELK'],
                    ['STOK_KODU' => 'NET-3085', 'STOK_ADI' => 'Brembo P85075 On Fren Balatasi', 'OLCU_BR1' => 'TKM', 'GRUP_KODU' => 'OTO'],
                    ['STOK_KODU' => 'NET-4010', 'STOK_ADI' => '10ml Steril Luer Lock Siringa 21G', 'OLCU_BR1' => 'AD', 'GRUP_KODU' => 'MED'],
                    ['STOK_KODU' => 'NET-5090', 'STOK_ADI' => 'Sista 280ml Seffaf Asetik Silikon', 'OLCU_BR1' => 'AD', 'GRUP_KODU' => 'HRD'],
                ],
            ],
        ];
    }

    private static function parseLogo(mixed $payload): array
    {
        $rows = [];
        if (is_string($payload) && str_contains(ltrim($payload), '<')) {
            $prev = libxml_use_internal_errors(true);
            $xml = simplexml_load_string($payload);
            libxml_use_internal_errors($prev);
            if ($xml === false) {
                throw new \InvalidArgumentException('Gecersiz Logo XML formati.');
            }
            $nodes = isset($xml->ITEM) ? $xml->ITEM : [$xml];
            foreach ($nodes as $item) {
                $code = trim((string)($item->CODE ?? ''));
                $name = trim((string)($item->NAME ?? ''));
                $name3 = trim((string)($item->NAME3 ?? ''));
                $producer = trim((string)($item->PRODUCERCODE ?? ''));
                $unit = trim((string)($item->UNITSETREF ?? 'ADET'));
                if ($name === '') {
                    continue;
                }
                $rows[] = [
                    'erp_code'      => $code,
                    'supplier_name' => 'Logo ERP',
                    'supplier_sku'  => $code,
                    'title'         => $name,
                    'description'   => trim($name3 . ' ' . $producer),
                    'unit'          => $unit,
                ];
            }
            return $rows;
        }

        if (is_string($payload)) {
            $payload = json_decode($payload, true);
        }
        $list = is_array($payload) ? ($payload['ITEMS'] ?? $payload) : [];
        foreach ($list as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = trim((string)($item['NAME'] ?? $item['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $code = trim((string)($item['CODE'] ?? $item['code'] ?? ''));
            $rows[] = [
                'erp_code'      => $code,
                'supplier_name' => 'Logo ERP',
                'supplier_sku'  => $code,
                'title'         => $name,
                'description'   => trim((string)($item['NAME3'] ?? '') . ' ' . (string)($item['PRODUCERCODE'] ?? '')),
                'unit'          => (string)($item['UNITSETREF'] ?? 'ADET'),
            ];
        }
        return $rows;
    }

    private static function parseMikro(mixed $payload): array
    {
        if (is_string($payload)) {
            $payload = json_decode($payload, true);
        }
        $list = is_array($payload) ? ($payload['STOKLAR'] ?? $payload) : [];
        $rows = [];
        foreach ($list as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = trim((string)($item['sto_isim'] ?? $item['STO_ISIM'] ?? ''));
            if ($name === '') {
                continue;
            }
            $code = trim((string)($item['sto_kod'] ?? $item['STO_KOD'] ?? ''));
            $rows[] = [
                'erp_code'      => $code,
                'supplier_name' => 'Mikro ERP',
                'supplier_sku'  => $code,
                'title'         => $name,
                'description'   => trim((string)($item['sto_kisa_ismi'] ?? '') . ' ' . (string)($item['sto_uretici_kodu'] ?? '')),
                'unit'          => (string)($item['sto_birim1_ad'] ?? 'ADET'),
            ];
        }
        return $rows;
    }

    private static function parseNetsis(mixed $payload): array
    {
        if (is_string($payload)) {
            $payload = json_decode($payload, true);
        }
        $list = is_array($payload) ? ($payload['TBLSTSABIT'] ?? $payload) : [];
        $rows = [];
        foreach ($list as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = trim((string)($item['STOK_ADI'] ?? $item['stok_adi'] ?? ''));
            if ($name === '') {
                continue;
            }
            $code = trim((string)($item['STOK_KODU'] ?? $item['stok_kodu'] ?? ''));
            $rows[] = [
                'erp_code'      => $code,
                'supplier_name' => 'Netsis ERP',
                'supplier_sku'  => $code,
                'title'         => $name,
                'description'   => trim((string)($item['URETICI_KODU'] ?? '') . ' ' . (string)($item['GRUP_KODU'] ?? '')),
                'unit'          => (string)($item['OLCU_BR1'] ?? 'ADET'),
            ];
        }
        return $rows;
    }

    private static function xmlEsc(string $v): string
    {
        return htmlspecialchars($v, ENT_XML1 | ENT_COMPAT, 'UTF-8');
    }
}
