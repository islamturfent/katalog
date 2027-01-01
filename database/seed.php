<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use CatalogMatch\Database;
use CatalogMatch\Matcher\AttributeExtractor;
use CatalogMatch\Matcher\EmbeddingService;
use CatalogMatch\Matcher\Normalizer;

Database::bootstrapSchema();
$pdo = Database::pdo();
$cfg = Database::config();

// Safe schema upgrades for existing installations
$cols = $pdo->query("SHOW COLUMNS FROM master_products")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('embedding_provider', $cols, true)) {
    $pdo->exec("ALTER TABLE master_products ADD COLUMN `embedding_provider` VARCHAR(40) NULL DEFAULT NULL AFTER `embedding_json`");
}
if (!in_array('embedding_model', $cols, true)) {
    $pdo->exec("ALTER TABLE master_products ADD COLUMN `embedding_model` VARCHAR(80) NULL DEFAULT NULL AFTER `embedding_provider`");
}

// 1. Seed default API keys
$demoKey = $cfg['defaults']['demo_api_key'];
$keys = [
    ['Demo B2B ERP Entegrasyonu', $demoKey, 'growth', 25000],
    ['Pazaryeri Katalog Sync (Starter)', 'km_live_starter_market_01', 'starter', 2500],
    ['Holding Satinalma API (Enterprise)', 'km_live_ent_holding_99', 'enterprise', 250000],
];

$keyStmt = $pdo->prepare(
    'INSERT IGNORE INTO api_keys (name, api_key, plan, monthly_quota, used_credits, is_active)
     VALUES (:name, :key, :plan, :quota, 0, 1)'
);
foreach ($keys as [$name, $key, $plan, $quota]) {
    $keyStmt->execute([':name' => $name, ':key' => $key, ':plan' => $plan, ':quota' => $quota]);
}

// 2. Seed rich B2B Master Products across ALL verticals (Metal, Elektrik, Otomotiv, Medikal, Hırdavat)
$masterProducts = [
    // === METAL & SAC ===
    ['SAC-GLV-100-1020', 'DX51D Z100 Galvanizli Sac 1.00 mm (1000x2000 mm)', 'EN 10346 sıcak daldırma galvanizli çelik levha, Z100 çinko kaplama, 1 mm kalınlık', 'sac_levha', 'BORCELIK', 'KG', 34.50, 'TRY'],
    ['SAC-GLV-150-1225', 'DX51D Z140 Galvanizli Sac 1.50 mm (1250x2500 mm)', 'Galvaniz sac levha, 1.5 mm kalınlık, Z140 kaplama', 'sac_levha', 'BORCELIK', 'KG', 35.20, 'TRY'],
    ['SAC-GLV-200-1225', 'DX51D Z275 Galvanizli Sac 2.00 mm (1250x2500 mm)', 'Yüksek korozyon dayanımlı Z275 galvanizli çelik sac, 2 mm', 'sac_levha', 'TATMETAL', 'KG', 36.80, 'TRY'],
    ['SAC-GLV-1000-1530', 'S235JR Sıcak Daldırma Galvanizli Plaka Sac 10.0 mm (1500x3000 mm)', '10 mm kalınlık ağır hizmet sıcak daldırma galvanizli çelik plaka levha', 'sac_levha', 'ERDEMIR', 'KG', 41.90, 'TRY'],
    ['SAC-DKP-100-1020', 'DC01 DKP Soğuk Haddelenmiş Sac 1.00 mm (1000x2000 mm)', 'DC01 kalite soğuk hadde DKP çelik sac, 1 mm', 'sac_levha', 'ERDEMIR', 'KG', 31.40, 'TRY'],
    ['SAC-HRP-300-1225', 'S235JR (ST37) Siyah HRP Sac 3.00 mm (1250x2500 mm)', 'Sıcak haddelenmiş siyah sac levha, ST37 / S235JR, 3 mm', 'sac_levha', 'ERDEMIR', 'KG', 29.90, 'TRY'],
    ['SAC-INOX304-150-1020', 'AISI 304 Paslanmaz Çelik Sac 1.50 mm (1000x2000 mm)', '304 kalite mat yüzey inox paslanmaz levha, 1.5 mm', 'sac_levha', 'POSCO', 'KG', 128.00, 'TRY'],
    ['SAC-INOX316-200-1225', 'AISI 316L Paslanmaz Çelik Sac 2.00 mm (1250x2500 mm)', '316L asit dayanımlı marin inox paslanmaz sac, 2 mm', 'sac_levha', 'POSCO', 'KG', 174.50, 'TRY'],

    // === PROFIL & BAGLANTI ===
    ['PRF-KT-4040-20', 'S235JR Kutu Profil 40x40x2 mm (6 Metre)', 'ST37 siyah boyalı kare kutu profil 40x40 et kalınlığı 2 mm', 'profil_demir', 'TOSYALI', 'MT', 74.00, 'TRY'],
    ['PRF-KT-6040-30', 'S235JR Kutu Profil 60x40x3 mm (6 Metre)', 'Dikdörtgen çelik kutu profil 60x40 mm, 3 mm kalınlık', 'profil_demir', 'TOSYALI', 'MT', 132.50, 'TRY'],
    ['BLT-933-M10X40-88', 'DIN 933 Altıköşe Başlı Tam Diş Cıvata M10x40 8.8 Galvaniz', 'ISO 4017 eşdeğeri 8.8 kalite elektro galvaniz kaplı M10x40 cıvata', 'baglanti_elemani', 'NORM', 'ADET', 2.85, 'TRY'],
    ['BLT-933-M12X50-88', 'DIN 933 Altıköşe Başlı Tam Diş Cıvata M12x50 8.8 Galvaniz', 'ISO 4017 8.8 kalite M12x50 galvanizli cıvata', 'baglanti_elemani', 'NORM', 'ADET', 4.60, 'TRY'],
    ['BLT-912-M8X30-109', 'DIN 912 İmbus Silindir Başlı Cıvata M8x30 10.9 Siyah', 'ISO 4762 yüksek mukavemetli 10.9 kalite M8x30 imbus cıvata', 'baglanti_elemani', 'NORM', 'ADET', 2.15, 'TRY'],
    ['SMN-934-M10-88', 'DIN 934 Altıköşe Somun M10 8.8 Galvaniz', 'ISO 4032 M10 galvanizli standart somun', 'baglanti_elemani', 'NORM', 'ADET', 0.95, 'TRY'],

    // === KABLO, RULMAN, BORU, MOTOR ===
    ['KBL-NYY-3X25', 'NYY (YVV) Yeraltı Enerji Kablosu 3x2.5 mm² Bakır', '0.6/1 kV PVC izoleli bakır iletkenli 3x2.5 NYY güç kablosu', 'elektrik_kablo', 'HES', 'MT', 42.50, 'TRY'],
    ['KBL-NYY-4X16', 'NYY (YVV) Yeraltı Enerji Kablosu 4x16 mm² Bakır', '0.6/1 kV 4x16 mm² bakır iletkenli NYY enerji kablosu', 'elektrik_kablo', 'OZNUR', 'MT', 318.00, 'TRY'],
    ['KBL-TTR-3X15', 'TTR (H05VV-F) Çok Telli Esnek Kablo 3x1.5 mm²', '300/500V PVC kılıflı esnek 3x1.5 mm² TTR / H05VV-F kablo', 'elektrik_kablo', 'OZNUR', 'MT', 24.75, 'TRY'],
    ['RLM-6205-2RS', '6205-2RS Sabit Bilyalı Rulman (25x52x15 mm)', 'Çift taraflı kauçuk kapaklı 6205 2RS / 2RS1 / DDU bilyalı rulman', 'rulman', 'SKF', 'ADET', 185.00, 'TRY'],
    ['RLM-6304-ZZ', '6304-ZZ Sabit Bilyalı Rulman (20x52x15 mm)', 'Çift taraflı metal kapaklı 6304 ZZ / 2Z bilyalı rulman', 'rulman', 'FAG', 'ADET', 162.00, 'TRY'],
    ['BRU-PPRC-32-PN20', 'PPRC Kompozit Boru Ø32 mm PN20 (4 Metre)', '32mm dış çap, PN20 basınç sınıfı sıcak/soğuk su PPRC tesisat borusu', 'boru_tesisat', 'FIRAT', 'MT', 48.00, 'TRY'],
    ['VNA-KRS-DN50-PN16', 'Flanşlı Küresel Vana DN50 PN16 Sfero Döküm', 'DN50 anma çapı, PN16 basınç sınıfı endüstriyel küresel vana', 'boru_tesisat', 'DUYAR', 'ADET', 1890.00, 'TRY'],
    ['MTR-IE3-55KW-1500', 'IE3 Asenkron Elektrik Motoru 5.5 kW 1500 d/dk 380V IP55', '3 fazlı 5.5 kW 4 kutuplu 1500 rpm B3 ayaklı IE3 sanayi motoru', 'elektrik_motor', 'GAMAK', 'ADET', 14250.00, 'TRY'],

    // === VERTICAL 1: ELEKTRIK & SALT ===
    ['ELK-MCB-C16-3P-6KA', 'Schneider Acti9 Otomatik Sigorta C16 3P 6kA MCB', '3 kutuplu C eğrisi 16A 6kA kesme kapasiteli w-otomat sigorta', 'elektrik_salt', 'SCHNEIDER', 'ADET', 465.00, 'TRY'],
    ['ELK-MCB-C25-1P-6KA', 'Schneider Acti9 Otomatik Sigorta C25 1P 6kA MCB', '1 kutuplu C eğrisi 25A 6kA otomatik sigorta', 'elektrik_salt', 'SCHNEIDER', 'ADET', 158.00, 'TRY'],
    ['ELK-RCD-4X40-30MA', 'Kaçak Akım Koruma Rölesi 4P 40A 30mA AC Tip (4x40A)', '4 kutuplu 40A 30mA hayat koruma kaçak akım şalteri RCD', 'elektrik_salt', 'SIEMENS', 'ADET', 1240.00, 'TRY'],
    ['ELK-RCD-4X40-300MA', 'Kaçak Akım Koruma Rölesi 4P 40A 300mA Yangın Koruma', '4 kutuplu 40A 300mA yangın koruma kaçak akım rölesi RCD', 'elektrik_salt', 'SIEMENS', 'ADET', 1290.00, 'TRY'],
    ['ELK-KNT-LC1D25-230', 'Schneider TeSys LC1D25 25A 230V AC 3P Güç Kontaktörü', 'LC1D25M7 220V/230V AC bobinli 25A 3 kutuplu kontaktör', 'elektrik_salt', 'SCHNEIDER', 'ADET', 980.00, 'TRY'],

    // === VERTICAL 2: OTOMOTIV YEDEK PARCA & YAG ===
    ['OTO-FLT-06D115562', 'Yağ Filtresi VW/Audi 2.0 TFSI (OEM 06D115562 / Mann HU 719/7 x)', 'OEM 06D 115 562 eşdeğeri Mann HU 719/7 x / Mahle OX 188 D kartuş yağ filtresi', 'otomotiv_yedek', 'MANN', 'ADET', 345.00, 'TRY'],
    ['OTO-FLT-04E115561H', 'Yağ Filtresi VW 1.4 TSI (OEM 04E115561H / Mann W 712/95)', 'OEM 04E 115 561 H / Mann W 712/95 / Mahle OC 977/1 spin-on yağ filtresi', 'otomotiv_yedek', 'MANN', 'ADET', 310.00, 'TRY'],
    ['OTO-FRN-1K0698151', 'Ön Fren Balata Takımı VW Golf/Passat (OEM 1K0698151 / Brembo P85075)', 'Ön aks fren balatası, Brembo P 85 075 / TRW GDB1550 / Bosch 0986494019', 'otomotiv_yedek', 'BREMBO', 'TAKIM', 1420.00, 'TRY'],
    ['OTO-YAG-5W30-C3-4L', 'Castrol EDGE 5W-30 LL Tam Sentetik Motor Yağı ACEA C3 4 Litre', '5W-30 viskozite, ACEA C3, VW 504/507 onaylı 4L motor yağı', 'otomotiv_yedek', 'CASTROL', 'ADET', 1350.00, 'TRY'],
    ['OTO-YAG-10W40-4L', 'Castrol GTX 10W-40 Yarı Sentetik Motor Yağı A3/B4 4 Litre', '10W-40 viskozite, ACEA A3/B4 4L benzin/dizel motor yağı', 'otomotiv_yedek', 'CASTROL', 'ADET', 890.00, 'TRY'],

    // === VERTICAL 3: MEDIKAL & SARF ===
    ['MED-KNL-20G-PNK', 'IV Kanül (Brannül / İntraket) 20G Pembe Steril Portlu', '20G çap, 1.1x32mm steril tek kullanımlık damar yolu kanülü, UBB 8691234567890', 'medikal_sarf', 'BICAKCILAR', 'ADET', 12.50, 'TRY'],
    ['MED-ENJ-10ML-21G', 'Steril 3 Parçalı Enjektör (Şırınga) 10 mL Luer Lock 21G Yeşil İğneli', '10cc / 10 mL steril luer lock tek kullanımlık şırınga, 21G uç', 'medikal_sarf', 'SETMED', 'ADET', 3.40, 'TRY'],
    ['MED-ELD-NTR-L-100', 'Nitril Muayene Eldiveni Pudrasız Large (L) Mavi 100lü Kutu', 'Non-steril pudrasız (powder-free) L beden nitril muayene eldiveni 100 adet', 'medikal_sarf', 'BEYBI', 'KUTU', 165.00, 'TRY'],
    ['MED-ELD-NTR-M-100', 'Nitril Muayene Eldiveni Pudrasız Medium (M) Mavi 100lü Kutu', 'Non-steril pudrasız (powder-free) M beden nitril muayene eldiveni 100 adet', 'medikal_sarf', 'BEYBI', 'KUTU', 165.00, 'TRY'],

    // === VERTICAL 4: HIRDAVAT & ASINDIRICI ===
    ['HRD-DSK-115-10-INX', 'Karbosan İnox Metal Kesme Diski (Taşı) 115x1.0x22.23 mm', 'Ø115 mm 1.0 mm ince paslanmaz ve çelik kesme taşı diski', 'hirdavat_asindirici', 'KARBOSAN', 'ADET', 24.00, 'TRY'],
    ['HRD-ZMP-115-P120', 'Flap Zımpara Diski 115 mm P120 Kum (Zirkonyum)', '115mm çap, P120 kum (120 kum) metal ve ahşap taşlama flap zımpara', 'hirdavat_asindirici', 'KARBOSAN', 'ADET', 36.50, 'TRY'],
    ['HRD-MTK-SDS-8X160', 'Bosch SDS-Plus-5X Beton Delme Matkap Ucu 8x160 mm', 'SDS-Plus şaftlı Ø8 mm, 160 mm boy elmas uçlu beton matkap ucu', 'hirdavat_asindirici', 'BOSCH', 'ADET', 148.00, 'TRY'],
    ['HRD-SLK-280-AST-SEF', 'Sista Genel Amaçlı Asetik Silikon 280 mL Şeffaf Kartuş', '280ml şeffaf (transparan) asetik üniversel cam ve yapı silikonu', 'hirdavat_asindirici', 'SISTA', 'ADET', 135.00, 'TRY'],
];

$prodStmt = $pdo->prepare(
    'INSERT INTO master_products
      (sku, title, description, category, brand, unit, reference_price, currency, attributes_json, tokens_json)
     VALUES
      (:sku, :title, :desc, :cat, :brand, :unit, :price, :curr, :attrs, :tokens)
     ON DUPLICATE KEY UPDATE
      title = VALUES(title),
      description = VALUES(description),
      category = VALUES(category),
      brand = VALUES(brand),
      unit = VALUES(unit),
      reference_price = VALUES(reference_price),
      attributes_json = VALUES(attributes_json),
      tokens_json = VALUES(tokens_json)'
);

foreach ($masterProducts as [$sku, $title, $desc, $cat, $brand, $unit, $price, $curr]) {
    $attrs = AttributeExtractor::extract($title, $desc);
    $attrs['category'] = $attrs['category'] ?? $cat;
    $tokens = Normalizer::tokenize($title . ' ' . $desc);

    $prodStmt->execute([
        ':sku'    => $sku,
        ':title'  => $title,
        ':desc'   => $desc,
        ':cat'    => $cat,
        ':brand'  => $brand,
        ':unit'   => $unit,
        ':price'  => $price,
        ':curr'   => $curr,
        ':attrs'  => json_encode($attrs, JSON_UNESCAPED_UNICODE),
        ':tokens' => json_encode($tokens, JSON_UNESCAPED_UNICODE),
    ]);
}

// 3. Seed default settings if missing
$defaultSettings = [
    'ai_enabled'           => '0',
    'ai_provider'          => 'gemini',
    'ai_model'             => 'gemini-2.5-flash',
    'ai_base_url'          => '',
    'embedding_provider'   => 'local_hash',
    'auto_match_threshold' => '0.82',
    'review_threshold'     => '0.52',
    'ai_ambiguity_low'     => '0.42',
    'ai_ambiguity_high'    => '0.85',
];
$setStmt = $pdo->prepare('INSERT IGNORE INTO settings (setting_key, setting_value) VALUES (:k, :v)');
foreach ($defaultSettings as $k => $v) {
    $setStmt->execute([':k' => $k, ':v' => $v]);
}

// 4. Index vector embeddings for all master products
$embedder = new EmbeddingService($pdo);
$embReport = $embedder->reindexAllMasterProducts();

if (PHP_SAPI === 'cli') {
    echo "SEED_OK: " . count($masterProducts) . " ana katalog urunu, " . count($keys) . " API anahtari ve {$embReport['indexed_products']} vektor embedding ({$embReport['dimensions']}d, {$embReport['provider']}) hazirlandi.\n";
}
