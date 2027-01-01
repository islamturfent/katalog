<?php
declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

use CatalogMatch\Database;

// Ensure DB & seed exist seamlessly on first visit
try {
    $pdo = Database::pdo();
    $cnt = (int)$pdo->query('SELECT COUNT(*) FROM master_products')->fetchColumn();
    if ($cnt === 0) {
        require __DIR__ . '/database/seed.php';
    }
} catch (\Throwable $e) {
    require __DIR__ . '/database/seed.php';
}

$cfg = Database::config();
$demoApiKey = $cfg['defaults']['demo_api_key'];
?><!DOCTYPE html>
<html lang="tr">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>CatalogMatch B2B API — Otomatik Ürün Katalog Eşleştirme Konsolu</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet" />
  <link rel="stylesheet" href="assets/style.css" />
</head>
<body>
  <div class="app-shell">
    <!-- Top Header -->
    <header class="topbar">
      <div class="brand">
        <div class="brand-icon">CM</div>
        <div>
          <h1>CatalogMatch <span>B2B API</span></h1>
          <p class="subtitle">Teknik Özellik Ayrıştırmalı &amp; Hibrit AI Ürün Katalog Eşleştirme Motoru</p>
        </div>
      </div>

      <div class="topbar-right">
        <div id="aiStatusPill" class="pill pill-muted">Motor kontrol ediliyor...</div>
        <div class="quota-box" title="Aktif API Anahtarı Aylık Kredi Kullanımı">
          <div class="quota-label">
            <span id="activePlanBadge">GROWTH</span>
            <span id="quotaText">— / — kredi</span>
          </div>
          <div class="quota-bar"><div id="quotaFill" class="quota-fill" style="width:0%"></div></div>
        </div>
        <div class="key-selector">
          <label for="apiKeyInput">API Key</label>
          <input id="apiKeyInput" type="text" value="<?= htmlspecialchars($demoApiKey, ENT_QUOTES, 'UTF-8') ?>" />
        </div>
      </div>
    </header>

    <!-- Navigation Tabs -->
    <nav class="tabs" role="tablist">
      <button class="tab active" data-tab="playground">Canlı Eşleştirme</button>
      <button class="tab" data-tab="batch">Toplu CSV Eşleştirme</button>
      <button class="tab" data-tab="erp">ERP &amp; Webhook</button>
      <button class="tab" data-tab="catalog">Ana Katalog <span id="catalogCountBadge" class="badge-mini">0</span></button>
      <button class="tab" data-tab="docs">API Dokümantasyonu &amp; Kotalar</button>
      <button class="tab" data-tab="settings">Hibrit AI &amp; Vektör Önbelleği</button>
    </nav>

    <main class="main-content">
      <!-- TAB 1: LIVE PLAYGROUND -->
      <section id="tab-playground" class="tab-panel active">
        <div class="grid-2">
          <!-- Left: Input Form -->
          <div class="card">
            <div class="card-header">
              <h2>Tedarikçi Ürün Kaydı Testi</h2>
              <span class="endpoint-tag">POST /api/v1/match</span>
            </div>

            <div class="presets">
              <span class="presets-label">Metal &amp; Endüstri:</span>
              <button type="button" class="chip-btn" data-sample="10 mm galvanizli sac">10 mm galvanizli sac</button>
              <button type="button" class="chip-btn" data-sample="Galvaniz Sac 1000x2000x1">Galvaniz Sac 1000x2000x1</button>
              <button type="button" class="chip-btn" data-sample="DX51D Z100 1 mm">DX51D Z100 1 mm</button>
              <button type="button" class="chip-btn chip-warn" data-sample="5 mm galvanizli sac">5 mm sac (Çakışma)</button>
              <button type="button" class="chip-btn" data-sample="ISO 4017 M10x40 8.8 galv bolt">ISO 4017 M10x40</button>
            </div>
            <div class="presets">
              <span class="presets-label">Yeni Sektörler:</span>
              <button type="button" class="chip-btn chip-sector" data-sample="Schneider C16 3P 6kA w-otomat">⚡ C16 3P 6kA Sigorta</button>
              <button type="button" class="chip-btn chip-sector" data-sample="4x40A 30mA Kacak Akim Salteri">⚡ 4x40A 30mA RCD</button>
              <button type="button" class="chip-btn chip-sector" data-sample="Mahle OX 188 D Yag Filtresi">🚗 Mahle OX188D (OEM Çapraz)</button>
              <button type="button" class="chip-btn chip-sector" data-sample="Castrol 5W-30 C3 4L Motor Yagi">🚗 5W-30 C3 4L Yağ</button>
              <button type="button" class="chip-btn chip-sector" data-sample="20G Pembe Brannul Steril Kanul">🏥 20G Pembe Brannül</button>
              <button type="button" class="chip-btn chip-sector" data-sample="Nitril Muayene Eldiveni Powder-Free L 100lu">🏥 Nitril Eldiven L</button>
              <button type="button" class="chip-btn chip-sector" data-sample="Karbosan 115x1.0mm Inox Kesme Tasi">🔧 115x1.0 Kesme Taşı</button>
              <button type="button" class="chip-btn chip-sector" data-sample="Bosch SDS-Plus 8x160 Beton Matkap Ucu">🔧 SDS-Plus 8x160 Uç</button>
            </div>

            <form id="matchForm" class="form-stack">
              <div class="field">
                <label for="matchTitle">Tedarikçi Ürün Başlığı / Kodu *</label>
                <input id="matchTitle" type="text" placeholder="Örn: DX51D Z100 1 mm veya Galvaniz Sac 1000x2000x1" value="DX51D Z100 1 mm" required />
              </div>

              <div class="field">
                <label for="matchDesc">Ek Teknik Açıklama (Opsiyonel)</label>
                <textarea id="matchDesc" rows="2" placeholder="Örn: Sıcak daldırma galvanizli çelik sac levha, 1000x2000 ebat"></textarea>
              </div>

              <div class="form-row-3">
                <div class="field">
                  <label for="matchVertical">Sektör Kural Paketi</label>
                  <select id="matchVertical">
                    <option value="">Otomatik Algıla (Tümü)</option>
                    <option value="elektrik_salt">Elektrik &amp; Şalt</option>
                    <option value="otomotiv_yedek">Otomotiv Yedek Parça</option>
                    <option value="medikal_sarf">Medikal &amp; Sarf</option>
                    <option value="hirdavat_asindirici">Hırdavat &amp; Aşındırıcı</option>
                  </select>
                </div>
                <div class="field">
                  <label for="matchMode">Eşleştirme Modu</label>
                  <select id="matchMode">
                    <option value="auto" selected>Otomatik Hibrit</option>
                    <option value="local">Sadece Lokal + Vektör</option>
                    <option value="hybrid">Zorunlu Hibrit AI</option>
                  </select>
                </div>
                <div class="field">
                  <label for="matchTopK">Aday Sayısı</label>
                  <select id="matchTopK">
                    <option value="3">İlk 3 Aday</option>
                    <option value="5" selected>İlk 5 Aday</option>
                    <option value="8">İlk 8 Aday</option>
                  </select>
                </div>
              </div>

              <div class="actions-row">
                <button type="submit" id="matchBtn" class="btn btn-primary">Eşleştirmeyi Çalıştır</button>
                <button type="button" id="copyCurlBtn" class="btn btn-ghost">cURL Kopyala</button>
              </div>
            </form>

            <!-- Extracted Specs Box -->
            <div id="extractedBox" class="sub-box hidden">
              <h3>Ayrıştırılan Teknik Özellikler (Parser)</h3>
              <div id="extractedChips" class="spec-chips"></div>
            </div>

            <!-- Raw JSON -->
            <details class="raw-json-wrap">
              <summary>Ham API JSON Yanıtını Göster</summary>
              <pre id="rawJsonOutput" class="code-block">{}</pre>
            </details>
          </div>

          <!-- Right: Results -->
          <div class="card">
            <div class="card-header">
              <h2>Eşleştirme Sonuçları ve Güven Skoru</h2>
              <div id="resultMeta" class="result-meta"></div>
            </div>

            <div id="decisionBanner" class="decision-banner hidden"></div>
            <div id="candidatesList" class="candidates-list">
              <div class="empty-state">
                Soldaki alandan bir tedarikçi ürün metni girin veya hazır örneklerden birine tıklayın.
              </div>
            </div>
          </div>
        </div>
      </section>

      <!-- TAB 2: BATCH CSV -->
      <section id="tab-batch" class="tab-panel">
        <div class="card">
          <div class="card-header">
            <div>
              <h2>Toplu Tedarikçi Kataloğu Eşleştirme</h2>
              <p class="muted">Farklı tedarikçilerden gelen standart dışı Excel/CSV satırlarını tek API çağrısıyla ana kataloğunuza eşleştirin.</p>
            </div>
            <span class="endpoint-tag">POST /api/v1/match/batch</span>
          </div>

          <div class="actions-row mb-12">
            <button type="button" id="loadSampleCsvBtn" class="btn btn-secondary">Örnek Karmaşık B2B CSV Yükle (12 Satır)</button>
            <label class="btn btn-ghost file-btn">
              CSV Dosyası Seç
              <input type="file" id="csvFileInput" accept=".csv,.txt" hidden />
            </label>
            <label class="checkbox-inline">
              <input type="checkbox" id="batchSaveDb" />
              Eşleştirmeleri veritabanına kaydet
            </label>
            <button type="button" id="runBatchBtn" class="btn btn-primary">Toplu Eşleştirmeyi Başlat</button>
            <button type="button" id="exportBatchCsvBtn" class="btn btn-ghost hidden">Sonuçları CSV İndir</button>
          </div>

          <textarea id="batchCsvInput" rows="7" class="mono-textarea" placeholder="tedarikci;kod;urun_adi;fiyat&#10;Yildiz Metal;YM-01;10 mm galvanizli sac;40.50&#10;Anadolu Celik;AC-102;Galvaniz Sac 1000x2000x1;33.90&#10;Ege Sac;EG-99;DX51D Z100 1 mm;34.10"></textarea>

          <!-- Summary Stats -->
          <div id="batchSummary" class="kpi-grid hidden"></div>

          <!-- Filter pills -->
          <div id="batchFilters" class="filter-bar hidden">
            <button class="filter-pill active" data-filter="all">Tümü</button>
            <button class="filter-pill" data-filter="auto_matched">Otomatik Eşleşti</button>
            <button class="filter-pill" data-filter="needs_review">İnceleme Gerekli</button>
            <button class="filter-pill" data-filter="no_match">Eşleşmedi / Çakışma</button>
          </div>

          <div id="batchTableWrap" class="table-wrap hidden">
            <table class="data-table">
              <thead>
                <tr>
                  <th>Tedarikçi / Kod</th>
                  <th>Tedarikçi Ürün Tanımı</th>
                  <th>Ayrıştırılan Özellikler</th>
                  <th>Önerilen Ana Katalog SKU</th>
                  <th>Skor &amp; Durum</th>
                  <th>Aksiyon</th>
                </tr>
              </thead>
              <tbody id="batchTableBody"></tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- TAB 3: ERP & WEBHOOK INTEGRATION -->
      <section id="tab-erp" class="tab-panel">
        <div class="grid-2">
          <!-- Left: Logo / Mikro / Netsis ERP Adapter -->
          <div class="card">
            <div class="card-header">
              <div>
                <h2>ERP Katalog Senkronizasyonu</h2>
                <p class="muted">Logo Tiger/Go3 (XML/JSON), Mikro (STOKLAR) ve Netsis (TBLSTSABIT) stok kartlarını doğrudan eşleştirin.</p>
              </div>
              <span class="endpoint-tag">POST /api/v1/erp/import</span>
            </div>

            <div class="actions-row mb-12">
              <select id="erpTypeSelect">
                <option value="logo">Logo Tiger / Go3 (LG_xxx_ITEMS XML)</option>
                <option value="mikro">Mikro Run / Jump (STOKLAR JSON)</option>
                <option value="netsis">Netsis Enterprise (TBLSTSABIT JSON)</option>
              </select>
              <button type="button" id="loadErpSampleBtn" class="btn btn-secondary">Örnek ERP Verisi Yükle</button>
              <button type="button" id="runErpSyncBtn" class="btn btn-primary">ERP Eşleştirmeyi Çalıştır</button>
            </div>

            <textarea id="erpPayloadInput" rows="10" class="mono-textarea" placeholder="ERP XML veya JSON verisi burada görünür..."></textarea>

            <div id="erpSummaryBox" class="kpi-grid hidden"></div>

            <div id="erpResultsWrap" class="table-wrap hidden">
              <table class="data-table compact">
                <thead>
                  <tr>
                    <th>ERP Kodu</th>
                    <th>ERP Stok Adı</th>
                    <th>Eşleşen Ana SKU</th>
                    <th>Durum / Skor</th>
                  </tr>
                </thead>
                <tbody id="erpResultsBody"></tbody>
              </table>
            </div>

            <div id="erpExportWrap" class="sub-box hidden">
              <div class="card-header" style="margin-bottom:8px;">
                <h3 style="margin:0;">ERP Geri Aktarım Çıktısı (<span id="erpTargetField"></span>)</h3>
                <button type="button" id="copyErpExportBtn" class="btn btn-xs btn-secondary">Çıktıyı Kopyala</button>
              </div>
              <pre id="erpExportCode" class="code-block"></pre>
            </div>
          </div>

          <!-- Right: Signed Webhooks -->
          <div class="card">
            <div class="card-header">
              <div>
                <h2>İmzalı Webhook Yönetimi (HMAC-SHA256)</h2>
                <p class="muted">ERP senkronizasyonu, toplu eşleştirme veya onay olaylarında sisteminize anlık imzalı HTTP POST bildirimi gönderin.</p>
              </div>
              <span class="endpoint-tag">X-CatalogMatch-Signature</span>
            </div>

            <form id="webhookForm" class="form-stack mb-16">
              <div class="form-row">
                <div class="field">
                  <label>Webhook Adı *</label>
                  <input id="whName" type="text" placeholder="Örn: Logo ERP Dinleyici" required />
                </div>
                <div class="field">
                  <label>İmza Anahtarı (Secret — boşsa otomatik)</label>
                  <input id="whSecret" type="text" placeholder="whsec_..." />
                </div>
              </div>
              <div class="field">
                <label>Hedef URL *</label>
                <div class="inline-form">
                  <input id="whUrl" type="text" placeholder="https://erp.sirketiniz.com/webhooks/katalog" required />
                  <button type="button" id="fillLocalSinkBtn" class="btn btn-secondary">Yerel Test Alıcısı Doldur</button>
                </div>
              </div>
              <div class="actions-row">
                <label class="checkbox-inline"><input type="checkbox" name="whEvent" value="erp.synced" checked /> erp.synced</label>
                <label class="checkbox-inline"><input type="checkbox" name="whEvent" value="batch.completed" checked /> batch.completed</label>
                <label class="checkbox-inline"><input type="checkbox" name="whEvent" value="feedback.confirmed" checked /> feedback.confirmed</label>
                <button type="submit" class="btn btn-primary" style="margin-left:auto;">Webhook Kaydet</button>
              </div>
            </form>

            <h3 class="section-subtitle">Kayıtlı Webhook Uç Noktaları</h3>
            <div class="table-wrap mb-16">
              <table class="data-table compact">
                <thead>
                  <tr>
                    <th>Ad &amp; URL</th>
                    <th>Olaylar</th>
                    <th>Aksiyon</th>
                  </tr>
                </thead>
                <tbody id="webhooksTableBody"></tbody>
              </table>
            </div>

            <h3 class="section-subtitle">Son Webhook Teslimat Logları</h3>
            <div class="table-wrap">
              <table class="data-table compact">
                <thead>
                  <tr>
                    <th>Olay</th>
                    <th>HTTP</th>
                    <th>Süre</th>
                    <th>HMAC İmza / Yanıt</th>
                  </tr>
                </thead>
                <tbody id="webhookDeliveriesBody"></tbody>
              </table>
            </div>
          </div>
        </div>
      </section>

      <!-- TAB 4: MASTER CATALOG -->
      <section id="tab-catalog" class="tab-panel">
        <div class="grid-master">
          <div class="card">
            <div class="card-header">
              <h2>Ana Katalog Ürünleri (Golden Record)</h2>
              <div class="inline-search">
                <input id="masterSearch" type="text" placeholder="SKU veya ürün ara..." />
                <select id="masterCatFilter">
                  <option value="">Tüm Kategoriler</option>
                  <option value="sac_levha">Sac &amp; Levha</option>
                  <option value="profil_demir">Profil &amp; Demir</option>
                  <option value="baglanti_elemani">Bağlantı Elemanı</option>
                  <option value="elektrik_kablo">Elektrik Kablo</option>
                  <option value="elektrik_salt">Elektrik &amp; Şalt</option>
                  <option value="otomotiv_yedek">Otomotiv Yedek Parça</option>
                  <option value="medikal_sarf">Medikal &amp; Sarf</option>
                  <option value="hirdavat_asindirici">Hırdavat &amp; Aşındırıcı</option>
                  <option value="rulman">Rulman</option>
                  <option value="boru_tesisat">Boru &amp; Tesisat</option>
                  <option value="elektrik_motor">Elektrik Motoru</option>
                </select>
              </div>
            </div>
            <div class="table-wrap">
              <table class="data-table">
                <thead>
                  <tr>
                    <th>SKU</th>
                    <th>Standart Ürün Başlığı</th>
                    <th>Otomatik Ayrıştırılan Özellikler</th>
                    <th>Birim / Fiyat</th>
                    <th></th>
                  </tr>
                </thead>
                <tbody id="masterTableBody"></tbody>
              </table>
            </div>
          </div>

          <div class="card">
            <div class="card-header">
              <h2>Yeni Ana Ürün Ekle</h2>
            </div>
            <form id="addMasterForm" class="form-stack">
              <div class="field">
                <label>SKU Kodu *</label>
                <input name="sku" type="text" placeholder="Örn: SAC-GLV-080-1020" required />
              </div>
              <div class="field">
                <label>Standart Ürün Başlığı *</label>
                <input name="title" type="text" placeholder="Örn: DX51D Z100 Galvanizli Sac 0.80 mm (1000x2000 mm)" required />
              </div>
              <div class="field">
                <label>Teknik Açıklama</label>
                <textarea name="description" rows="2" placeholder="Standart, kalite, kaplama detayları..."></textarea>
              </div>
              <div class="form-row">
                <div class="field">
                  <label>Kategori</label>
                  <select name="category">
                    <option value="sac_levha">Sac &amp; Levha</option>
                    <option value="profil_demir">Profil &amp; Demir</option>
                    <option value="baglanti_elemani">Bağlantı Elemanı</option>
                    <option value="elektrik_kablo">Elektrik Kablo</option>
                    <option value="elektrik_salt">Elektrik &amp; Şalt</option>
                    <option value="otomotiv_yedek">Otomotiv Yedek Parça</option>
                    <option value="medikal_sarf">Medikal &amp; Sarf</option>
                    <option value="hirdavat_asindirici">Hırdavat &amp; Aşındırıcı</option>
                    <option value="rulman">Rulman</option>
                    <option value="boru_tesisat">Boru &amp; Tesisat</option>
                    <option value="elektrik_motor">Elektrik Motoru</option>
                    <option value="genel">Genel</option>
                  </select>
                </div>
                <div class="field">
                  <label>Marka</label>
                  <input name="brand" type="text" placeholder="Örn: BORCELIK" />
                </div>
              </div>
              <div class="form-row">
                <div class="field">
                  <label>Birim</label>
                  <input name="unit" type="text" value="KG" />
                </div>
                <div class="field">
                  <label>Ref. Fiyat (TRY)</label>
                  <input name="reference_price" type="number" step="0.01" placeholder="35.00" />
                </div>
              </div>
              <button type="submit" class="btn btn-primary">Ana Kataloğa Ekle</button>
            </form>
          </div>
        </div>
      </section>

      <!-- TAB 4: API DOCS & QUOTA -->
      <section id="tab-docs" class="tab-panel">
        <div id="usageStatsGrid" class="kpi-grid mb-16"></div>

        <div class="grid-2">
          <!-- Left: Endpoints & Examples -->
          <div class="card">
            <div class="card-header">
              <h2>REST API Dokümantasyonu (v1)</h2>
              <span class="endpoint-tag">Base: /katalog/api/v1</span>
            </div>
            <p class="muted mb-12">Tüm istekler (<code>/health</code> hariç) <code>X-API-Key</code> veya <code>Authorization: Bearer &lt;key&gt;</code> başlığı ile doğrulanır. Lokal eşleştirme <strong>1 kredi</strong>, hibrit AI çağrısı <strong>2 kredi</strong> tüketir.</p>

            <div class="endpoint-list">
              <div class="ep-item"><span class="method post">POST</span><code>/v1/match</code><span>Tek ürün eşleştirme + vektör &amp; skor kırılımı</span></div>
              <div class="ep-item"><span class="method post">POST</span><code>/v1/match/batch</code><span>Toplu JSON/CSV eşleştirme (500 satıra kadar)</span></div>
              <div class="ep-item"><span class="method post">POST</span><code>/v1/erp/import</code><span>Logo (XML/JSON), Mikro ve Netsis senkronizasyonu</span></div>
              <div class="ep-item"><span class="method post">POST</span><code>/v1/webhooks</code><span>HMAC-SHA256 imzalı webhook kaydı ve test ping</span></div>
              <div class="ep-item"><span class="method post">POST</span><code>/v1/embeddings/reindex</code><span>Vektör embedding önbelleğini yeniden indeksleme</span></div>
              <div class="ep-item"><span class="method post">POST</span><code>/v1/extract</code><span>Sektörel teknik özellik ayrıştırma (5 dikey)</span></div>
              <div class="ep-item"><span class="method post">POST</span><code>/v1/feedback</code><span>İnsan onayı/reddi ile eşleştirme hafızasını eğitme</span></div>
              <div class="ep-item"><span class="method get">GET</span><code>/v1/master-products</code><span>Ana katalog listeleme ve arama</span></div>
              <div class="ep-item"><span class="method get">GET</span><code>/v1/usage</code><span>API kota durumu ve kullanım logları</span></div>
            </div>

            <div class="code-tabs mt-16">
              <button class="code-tab active" data-lang="curl">cURL</button>
              <button class="code-tab" data-lang="php">PHP</button>
              <button class="code-tab" data-lang="python">Python</button>
            </div>
            <pre id="codeSampleBlock" class="code-block"></pre>
          </div>

          <!-- Right: API Keys & Usage Logs -->
          <div class="card">
            <div class="card-header">
              <h2>API Anahtarları &amp; SaaS Paketleri</h2>
            </div>

            <form id="createKeyForm" class="inline-form mb-16">
              <input name="name" type="text" placeholder="Müşteri / ERP Adı (Örn: Logo ERP)" required />
              <select name="plan">
                <option value="starter">Starter (2.500 kredi/ay)</option>
                <option value="growth" selected>Growth (25.000 kredi/ay)</option>
                <option value="enterprise">Enterprise (250.000 kredi/ay)</option>
              </select>
              <button type="submit" class="btn btn-primary">Anahtar Üret</button>
            </form>

            <div class="table-wrap mb-16">
              <table class="data-table">
                <thead>
                  <tr>
                    <th>Müşteri / Uygulama</th>
                    <th>API Anahtarı</th>
                    <th>Paket</th>
                    <th>Kullanım</th>
                  </tr>
                </thead>
                <tbody id="apiKeysTableBody"></tbody>
              </table>
            </div>

            <h3 class="section-subtitle">Son API İstek Logları</h3>
            <div class="table-wrap">
              <table class="data-table compact">
                <thead>
                  <tr>
                    <th>Endpoint</th>
                    <th>Mod</th>
                    <th>Satır</th>
                    <th>Kredi</th>
                    <th>Süre</th>
                  </tr>
                </thead>
                <tbody id="usageLogsBody"></tbody>
              </table>
            </div>
          </div>
        </div>
      </section>

      <!-- TAB 5: HYBRID AI SETTINGS -->
      <section id="tab-settings" class="tab-panel">
        <div class="grid-2">
          <div class="card">
            <div class="card-header">
              <h2>Hibrit AI Katmanı (Opsiyonel)</h2>
            </div>
            <p class="muted mb-16">
              Lokal motor teknik özellikleri (mm, M10, DX51D, Z100, DIN/ISO, 3x2.5, 6205-2RS) sıfır maliyetle ve &lt;10ms hızda ayrıştırır.
              Hibrit AI katmanını aktif ederseniz, yalnızca belirsiz skor aralığındaki (örn. 0.42–0.85) ürünlerde LLM devreye girerek semantik doğrulama yapar.
            </p>

            <form id="settingsForm" class="form-stack">
              <label class="toggle-row">
                <input type="checkbox" id="setAiEnabled" />
                <span><strong>Hibrit AI Semantik Doğrulamayı Aktif Et</strong></span>
              </label>

              <div class="form-row">
                <div class="field">
                  <label for="setAiProvider">AI Sağlayıcı</label>
                  <select id="setAiProvider">
                    <option value="gemini">Google Gemini API</option>
                    <option value="openai">OpenAI / OpenAI-Uyumlu (Groq, OpenRouter, Ollama)</option>
                  </select>
                </div>
                <div class="field">
                  <label for="setAiModel">Model Adı</label>
                  <input id="setAiModel" type="text" placeholder="gemini-2.5-flash veya gpt-4o-mini" />
                </div>
              </div>

              <div class="field">
                <label for="setAiKey">Sağlayıcı API Anahtarı <span id="maskedKeyHint" class="muted"></span></label>
                <input id="setAiKey" type="password" placeholder="Değiştirmek için yeni anahtar girin..." autocomplete="off" />
              </div>

              <div class="field" id="baseUrlField">
                <label for="setAiBaseUrl">Özel Base URL (Sadece OpenAI-Uyumlu için opsiyonel)</label>
                <input id="setAiBaseUrl" type="text" placeholder="https://api.openai.com/v1" />
              </div>

              <div class="field">
                <label for="setEmbeddingProvider">Vektör Embedding Sağlayıcısı (Önbellekli)</label>
                <select id="setEmbeddingProvider">
                  <option value="local_hash">Lokal 128-boyutlu Vektör (Ücretsiz, &lt;1ms, MySQL Önbellekli)</option>
                  <option value="gemini">Google Gemini Embedding (text-embedding-004)</option>
                  <option value="openai">OpenAI Embedding (text-embedding-3-small)</option>
                </select>
              </div>

              <hr class="divider" />
              <h3>Eşleştirme Eşik Değerleri</h3>

              <div class="form-row">
                <div class="field">
                  <label for="setAutoThresh">Otomatik Eşleştirme Eşiği (0.50 - 0.99)</label>
                  <input id="setAutoThresh" type="number" step="0.01" min="0.50" max="0.99" />
                </div>
                <div class="field">
                  <label for="setReviewThresh">İnceleme Gerekli Eşiği (0.30 - 0.85)</label>
                  <input id="setReviewThresh" type="number" step="0.01" min="0.30" max="0.85" />
                </div>
              </div>

              <div class="form-row">
                <div class="field">
                  <label for="setAmbLow">AI Belirsizlik Alt Sınırı</label>
                  <input id="setAmbLow" type="number" step="0.01" min="0.10" max="0.80" />
                </div>
                <div class="field">
                  <label for="setAmbHigh">AI Belirsizlik Üst Sınırı</label>
                  <input id="setAmbHigh" type="number" step="0.01" min="0.50" max="0.98" />
                </div>
              </div>

              <div class="actions-row">
                <button type="submit" class="btn btn-primary">Ayarları Kaydet</button>
                <button type="button" id="testAiBtn" class="btn btn-secondary">AI Bağlantısını Test Et</button>
              </div>
              <div id="settingsStatus" class="status-msg"></div>
            </form>
          </div>

          <div class="card">
            <div class="card-header">
              <h2>Vektör Embedding Önbelleği (MySQL)</h2>
              <span class="endpoint-tag">embedding_cache</span>
            </div>
            <p class="muted mb-12">
              Her normalize edilmiş ürün metni SHA-256 anahtarıyla önbelleğe alınır. Aynı tedarikçi satırı tekrar geldiğinde sıfır gecikmeyle önbellekten kosinüs benzerliği hesaplanır.
            </p>
            <div id="embedStatsGrid" class="kpi-grid mb-16"></div>
            <div class="actions-row mb-16">
              <button type="button" id="reindexEmbedBtn" class="btn btn-primary">Tüm Kataloğu Yeniden İndeksle</button>
              <button type="button" id="clearEmbedCacheBtn" class="btn btn-ghost">Önbelleği Temizle</button>
            </div>
            <div id="embedActionMsg" class="status-msg mb-16"></div>

            <hr class="divider mb-16" />
            <h3 class="section-subtitle">Hibrit Mimari Katmanları</h3>
            <div class="arch-steps">
              <div class="arch-step">
                <div class="step-num">1</div>
                <div>
                  <h4>Türkçe &amp; Endüstriyel Normalizasyon</h4>
                  <p>Virgül/nokta ayracı (<code>1,5</code> → <code>1.5</code>), eş anlamlı standart kodları (<code>ISO 4017</code> ↔ <code>DIN 933</code>, <code>TTR</code> ↔ <code>H05VV-F</code>, <code>2RS1</code> ↔ <code>2RS</code>) standartlaştırılır.</p>
                </div>
              </div>
              <div class="arch-step">
                <div class="step-num">2</div>
                <div>
                  <h4>Deterministik Özellik Ayrıştırıcı (Parser)</h4>
                  <p>Kalınlık (mm), sac ebatı (<code>1000x2000x1</code>), çelik kalitesi (<code>DX51D</code>, <code>AISI 304</code>), kaplama (<code>Z100</code>), diş (<code>M10x40</code>), kablo kesiti (<code>3x2.5</code>), rulman serisi (<code>6205</code>) çıkarılır.</p>
                </div>
              </div>
              <div class="arch-step">
                <div class="step-num">3</div>
                <div>
                  <h4>Fiziksel Çakışma Kalkanı (Hard-Conflict Guard)</h4>
                  <p>Metin ne kadar benzer olursa olsun, <code>10 mm</code> ile <code>1 mm</code> sac veya <code>M10</code> ile <code>M12</code> cıvata skor tavanına takılır; yanlış otomatik eşleşme engellenir.</p>
                </div>
              </div>
              <div class="arch-step">
                <div class="step-num">4</div>
                <div>
                  <h4>Akıllı Hibrit AI &amp; Geri Bildirim Hafızası</h4>
                  <p>Onaylanan eşleştirmeler öğrenme tablosuna eklenir; yalnızca belirsiz durumlarda devreye giren LLM sayesinde birim eşleştirme maliyeti minimumda tutulur.</p>
                </div>
              </div>
            </div>
          </div>
        </div>
      </section>
    </main>
  </div>

  <div id="toast" class="toast hidden"></div>
  <script src="assets/app.js"></script>
</body>
</html>
