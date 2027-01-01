<p align="center">
  <img src="docs/images/hero-ai-banner.jpg" alt="CatalogMatch B2B AI — Hibrit Yapay Zeka Ürün Katalog Eşleştirme Motoru" width="100%" />
</p>

<h1 align="center">CatalogMatch B2B AI</h1>
<p align="center">
  <strong>Yapay Zeka Destekli, Vektör Önbellekli ve Fiziksel Çakışma Korumalı B2B Ürün Katalog Eşleştirme API'si</strong>
</p>

<p align="center">
  <img src="https://img.shields.io/badge/PHP-8.2%2B-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.2+" />
  <img src="https://img.shields.io/badge/MySQL-8.0%20%2F%20MariaDB-4479A1?style=for-the-badge&logo=mysql&logoColor=white" alt="MySQL" />
  <img src="https://img.shields.io/badge/Hybrid%20AI-Gemini%20%26%20OpenAI-a855f7?style=for-the-badge" alt="Hybrid AI" />
  <img src="https://img.shields.io/badge/Vector%20Cache-128d%20%2F%20Cloud%20Embeddings-06b6d4?style=for-the-badge" alt="Vector Embeddings" />
  <img src="https://img.shields.io/badge/ERP-Logo%20%7C%20Mikro%20%7C%20Netsis-10b981?style=for-the-badge" alt="ERP" />
</p>

---

## Problem: B2B Katalog Kaosu

B2B ticarette, pazaryerlerinde, toptancılarda ve satın alma departmanlarında farklı tedarikçiler **aynı ürünü tamamen farklı teknik kodlar ve serbest metinlerle** tanımlar:

| Tedarikçi A | Tedarikçi B | Tedarikçi C | Gerçek Durum |
| :--- | :--- | :--- | :--- |
| `Galvaniz Sac 1000x2000x1` | `DX51D Z100 1 mm` | `10 mm galvanizli sac` | İlk ikisi **aynı 1 mm sac**, üçüncüsü ise **farklı (10 mm plaka)**! |
| `ISO 4017 M10x40 8.8 galv bolt` | `DIN 933 AKB Cıvata M10x40` | `DIN 933 M12x50 8.8` | İlk ikisi **birebir eşdeğer**, üçüncüsü **diş/boy çakışması**! |
| `Mahle OX 188 D Yağ Filtresi` | `Mann HU 719/7 x` | `OEM 06D 115 562` | Üçü de **aynı OEM çapraz referans grubu**! |

Klasik metin aramaları (LIKE / Levenshtein / saf fuzzy search) burada başarısız olur: `10 mm galvanizli sac` ile `1 mm galvanizli sac` metinsel olarak %95 benzer göründüğü için yanlış otomatik eşleşme yapar. Öte yandan her satırı doğrudan büyük dil modellerine (LLM) göndermek yüksek API maliyeti, gecikme ve halüsinasyon riski doğurur.

**CatalogMatch B2B AI**, bu sorunu **4 Katmanlı Hibrit Yapay Zeka Mimarisi** ile çözer.

---

## 4 Katmanlı Hibrit Yapay Zeka Mimarisi

<p align="center">
  <img src="docs/images/ai-pipeline-diagram.jpg" alt="CatalogMatch 4 Katmanlı Hibrit Yapay Zeka Eşleştirme Akışı" width="100%" />
</p>

```mermaid
flowchart LR
    A["Tedarikçi Ham Metni\n(CSV / REST API / ERP XML)"] --> B["1. Alan NLP & Özellik Ayrıştırıcı\n(5 B2B Sektör Paketi)"]
    B --> C["2. Vektör Embedding Önbelleği\n(MySQL SHA-256 + Kosinüs Benzerliği)"]
    C --> D["3. Fiziksel Çakışma Kalkanı\n(10mm ≠ 1mm | 18G ≠ 20G | 30mA ≠ 300mA)"]
    D --> E{"Güven Skoru\nBelirsiz Bölgede mi?\n(0.42 – 0.85)"}
    E -- "Hayır (Net Eşleşme / Net Ret)" --> G["Açıklanabilir Karar + Skor Kırılımı"]
    E -- "Evet (Belirsiz / Karmaşık)" --> F["4. Maliyet-Akıllı LLM Re-Ranker\n(Google Gemini / OpenAI)"]
    F --> G
    G --> H["ERP Geri Aktarım\n(Logo / Mikro / Netsis) + HMAC Webhook"]
    G --> I["İnsan Geri Bildirim Hafızası\n(Active Learning Loop)"]
    I -.-> D
```

### Yapay Zeka Katmanları Nasıl Çalışır?

1. **Alan Odaklı NLP & Teknik Özellik Ayrıştırıcı (`AttributeExtractor` + `VerticalRegistry`)**
   - Serbest Türkçe ve uluslararası endüstriyel metinlerden **yapısal teknik öznitelikler** çıkarır: kalınlık (`mm`), en/boy (`1000x2000x1`), çelik kalitesi (`DX51D`, `AISI 304`, `S235JR`), çinko kaplama (`Z100..Z275`), DIN/ISO standart eşdeğerleri (`ISO 4017 ↔ DIN 933`), kablo kesitleri (`H05VV-F ↔ TTR 3x1.5`), rulman kodları (`6205 2RS1 ↔ 2RS`), şalt/sigorta (`C16 3P 6kA`, `4x40A 30mA`), otomotiv OEM çapraz referansları (`OX 188 D ↔ HU 719/7 x ↔ 06D115562`), medikal Gauge/sterilite (`20G`, `10 mL`, `Luer Lock`, `UBB/GTIN`) ve hırdavat aşındırıcıları (`115x1.0mm`, `P120`, `SDS-Plus`).

2. **Vektör Embedding Önbelleği & Kosinüs Benzerliği (`EmbeddingService`)**
   - Her ürün kaydı, yapısal teknik etiketlerle zenginleştirilerek yüksek boyutlu vektöre dönüştürülür ve **MySQL `embedding_cache`** tablosunda SHA-256 anahtarıyla önbelleklenir.
   - **Varsayılan Lokal Mod (0 TL maliyet, <1 ms):** 128-boyutlu L2-normalize yoğun vektör projeksiyonu ile tamamen çevrimdışı çalışır.
   - **Bulut Embedding Modu:** İstenirse **Google Gemini (`text-embedding-004`)** veya **OpenAI (`text-embedding-3-small`)** vektör modelleri etkinleştirilebilir; önbellek sayesinde aynı metin için asla iki kez API ücreti ödenmez.

3. **AI Halüsinasyon Önleyici Fiziksel Çakışma Kalkanı (Hard-Conflict Guardrail)**
   - Vektör veya LLM skoru ne kadar yüksek olursa olsun; kalınlık (`10 mm ≠ 1 mm`), cıvata çapı (`M10 ≠ M12`), kaçak akım eşiği (`30mA ≠ 300mA`), kanül çapı (`18G ≠ 20G`), yağ viskozitesi (`5W-30 ≠ 10W-40`), eldiven bedeni (`M ≠ L`) veya disk çapı (`115mm ≠ 230mm`) uyuşmuyorsa skor tavanına takılır ve **açıklanabilir Türkçe çakışma uyarısı** ile otomatik eşleşme engellenir.

4. **Maliyet-Akıllı LLM Semantik Yeniden Sıralama (`AiProvider`) + Aktif Öğrenme (`match_feedback`)**
   - **Google Gemini (`gemini-2.5-flash`)** ve **OpenAI / OpenAI-uyumlu (`gpt-4o-mini`, Groq, OpenRouter, Ollama)** desteği sunar.
   - `auto` modunda LLM **yalnızca belirsiz skor aralığında (`0.42–0.85`)** devreye girer; böylece katalogların %85+ kısmı milisaniyeler içinde sıfır LLM maliyetiyle çözülürken zorlu/karmaşık satırlarda yapay zeka muhakemesi ve Türkçe teknik gerekçe üretilir.
   - Operatörün onayladığı/reddettiği eşleştirmeler `match_feedback` hafızasına işlenerek motorun doğruluğunu zamanla artırır.

---

## Doğrulanmış B2B Eşleştirme Performansı

| Sektör | Tedarikçi Ham Metni | Karar | Eşleşen Ana Katalog SKU | Güven Skoru |
| :--- | :--- | :--- | :--- | :---: |
| **Metal & Sac** | `10 mm galvanizli sac` | `auto_matched` | `SAC-GLV-1000-1530` (10.0 mm Galvanizli Plaka) | **%92** |
| **Metal & Sac** | `Galvaniz Sac 1000x2000x1` | `auto_matched` | `SAC-GLV-100-1020` (DX51D Z100 1.00 mm) | **%88** |
| **Metal & Sac** | `DX51D Z100 1 mm` | `auto_matched` | `SAC-GLV-100-1020` (DX51D Z100 1.00 mm) | **%92** |
| **Çakışma Testi** | `5 mm galvanizli sac` | `no_match` | *Engellendi: Kalınlık uyuşmazlığı (5 mm ≠ 1 mm)* | **%36** |
| **Elektrik & Şalt** | `Schneider C16 3P 6kA w-otomat` | `auto_matched` | `ELK-MCB-C16-3P-6KA` | **%95** |
| **Elektrik & Şalt** | `4x40A 30mA Kacak Akim Salteri` | `auto_matched` | `ELK-RCD-4X40-30MA` | **%95** |
| **Otomotiv (OEM)** | `Mahle OX 188 D Yag Filtresi` | `auto_matched` | `OTO-FLT-06D115562` *(OEM 06D115562)* | **%95** |
| **Otomotiv (OEM)** | `TRW GDB1550 On Fren Balatasi` | `auto_matched` | `OTO-FRN-1K0698151` *(OEM 1K0698151)* | **%95** |
| **Medikal & Sarf** | `20G Pembe Brannul Steril Kanul` | `auto_matched` | `MED-KNL-20G-PNK` | **%92** |
| **Çakışma Testi** | `18G Yesil Brannul Steril Kanul` | `no_match` | *Engellendi: Gauge uyuşmazlığı (18G ≠ 20G)* | **%36** |
| **Hırdavat** | `Bosch SDS-Plus 8x160 Beton Matkap Ucu` | `auto_matched` | `HRD-MTK-SDS-8X160` | **%95** |

---

## ERP Entegrasyonu & İmzalı Webhook Mimarisi

- **Logo Tiger / Go3 (`logo`):** `LG_xxx_ITEMS` XML/JSON verilerini alır, eşleştirir ve doğrudan içeri aktarılabilir `<ITEMS><ITEM DBOP="UPD"><SPECODE2>...</SPECODE2></ITEM></ITEMS>` XML çıktısı üretir.
- **Mikro Run / Jump / Fly (`mikro`):** `STOKLAR` (`sto_kod`, `sto_isim`) formatını işler ve `sto_uretici_kodu` hedefli JSON döner.
- **Netsis Enterprise (`netsis`):** `TBLSTSABIT` (`STOK_KODU`, `STOK_ADI`) formatını işler ve `KOD_2` hedefli JSON döner.
- **HMAC-SHA256 İmzalı Webhooks:** `erp.synced`, `batch.completed`, `feedback.confirmed` olaylarında `X-CatalogMatch-Signature: sha256=<hmac>` başlığı ile imzalı bildirim gönderir ve `webhook_deliveries` tablosuna kaydeder.

---

## REST API Uç Noktaları

Tüm korumalı uç noktalar `X-API-Key` veya `Authorization: Bearer <key>` başlığıyla doğrulanır. Aylık paket kotası (`Starter`, `Growth`, `Enterprise`) ve istek bazlı kredi ölçümü dahildir.

| Metot | Endpoint | Açıklama |
| :--- | :--- | :--- |
| `GET` | `/api/v1/health` | Sistem, veritabanı ve AI katmanı durumu |
| `POST` | `/api/v1/match` | Tekli ürün eşleştirme + vektör/özellik/AI skor kırılımı |
| `POST` | `/api/v1/match/batch` | 500 satıra kadar JSON veya CSV toplu eşleştirme |
| `POST` | `/api/v1/extract` | Serbest metinden yapısal teknik özellik JSON çıkarımı |
| `POST` | `/api/v1/feedback` | İnsan onayı/reddi ile aktif öğrenme hafızasını güncelleme |
| `GET/POST/DELETE` | `/api/v1/master-products` | Ana katalog (Golden Record) CRUD & otomatik vektör indeksleme |
| `GET/POST` | `/api/v1/embeddings/stats`, `/reindex`, `/clear-cache` | MySQL vektör embedding önbellek yönetimi |
| `GET/POST` | `/api/v1/erp/sample`, `/api/v1/erp/import` | Logo (XML/JSON), Mikro ve Netsis ERP senkronizasyonu |
| `GET/POST/DELETE` | `/api/v1/webhooks`, `/{id}/test`, `/sink` | İmzalı webhook yönetimi ve yerel HMAC doğrulama alıcısı |
| `GET/POST` | `/api/v1/usage`, `/api/v1/api-keys`, `/api/v1/settings` | SaaS kota ölçümü, anahtar üretimi ve hibrit AI ayarları |

### Örnek API İsteği

```bash
curl -X POST "http://localhost/katalog/api/v1/match" \
  -H "Content-Type: application/json" \
  -H "X-API-Key: km_live_demo_b2b_2027" \
  -d '{
    "title": "DX51D Z100 1 mm",
    "description": "Galvaniz sac levha",
    "mode": "auto",
    "top_k": 3
  }'
```

---

## Kurulum (XAMPP / PHP 8.2+ / MySQL)

1. Repoyu web sunucunuzun kök dizinine (ör. `c:\xampp\htdocs\katalog`) klonlayın:
   ```bash
   git clone https://github.com/islamturfent/katalog.git
   cd katalog
   ```
2. Gerekirse `config/config.php` dosyasından veya ortam değişkenlerinden (`KM_DB_HOST`, `KM_DB_NAME`, `KM_DB_USER`, `KM_DB_PASS`) MySQL bilgilerini ayarlayın.
3. Veritabanı şemasını, 40 örnek B2B ana katalog ürününü ve 128-boyutlu vektör indekslerini oluşturun:
   ```bash
   php database/seed.php
   ```
4. Tarayıcıdan interaktif 6 sekmeli konsolu açın:
   - **Web Konsolu:** `http://localhost/katalog/`
   - **Demo API Anahtarı:** `km_live_demo_b2b_2027`
5. *(Opsiyonel)* **Hibrit AI & Vektör Önbelleği** sekmesinden Google Gemini veya OpenAI API anahtarınızı girerek bulut LLM yeniden sıralama ve bulut vektör embedding katmanını anında aktif edebilirsiniz.

---

## Proje Yapısı

```text
katalog/
├── api/
│   ├── .htaccess                  # Temiz /api/v1/* yönlendirmesi
│   └── index.php                  # REST API giriş noktası
├── assets/
│   ├── app.js                     # 6 sekmeli interaktif konsol
│   └── style.css                  # Koyu tema B2B SaaS arayüzü
├── config/
│   └── config.php                 # Veritabanı ve varsayılan eşik ayarları
├── database/
│   ├── schema.sql                 # 9 tabloluk MySQL şeması (embedding_cache, webhooks dahil)
│   └── seed.php                   # 5 sektör, 40 ana ürün ve vektör indeksleme scripti
├── docs/images/
│   ├── hero-ai-banner.jpg         # Yapay zeka odaklı ürün tanıtım görseli
│   └── ai-pipeline-diagram.jpg    # 4 katmanlı hibrit AI mimari diyagramı
├── src/
│   ├── Api/                       # Auth, kota ölçümü ve REST Router
│   ├── Integrations/              # Logo/Mikro/Netsis ERP adaptörü & HMAC Webhook
│   └── Matcher/
│       ├── Verticals/             # Elektrik, Otomotiv, Medikal, Hırdavat ayrıştırıcıları
│       ├── Normalizer.php         # Türkçe & endüstriyel eş anlamlı normalizer
│       ├── AttributeExtractor.php # Teknik öznitelik çıkarıcı
│       ├── EmbeddingService.php   # MySQL önbellekli vektör embedding servisi
│       ├── AiProvider.php         # Google Gemini & OpenAI semantik re-ranker
│       └── HybridMatcher.php      # Hibrit skorlama & fiziksel çakışma kalkanı
└── index.php                      # Canlı test konsolu ve geliştirici portalı
```
