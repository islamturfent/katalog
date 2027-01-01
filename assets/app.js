(() => {
  const API_BASE = 'api/v1';
  let lastBatchResults = [];
  let activeBatchFilter = 'all';

  const $ = (sel) => document.querySelector(sel);
  const $$ = (sel) => Array.from(document.querySelectorAll(sel));

  function getApiKey() {
    return ($('#apiKeyInput')?.value || '').trim();
  }

  function showToast(msg) {
    const t = $('#toast');
    t.textContent = msg;
    t.classList.remove('hidden');
    clearTimeout(t._timer);
    t._timer = setTimeout(() => t.classList.add('hidden'), 3200);
  }

  function esc(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  async function apiFetch(path, options = {}) {
    const headers = {
      'Content-Type': 'application/json',
      'X-API-Key': getApiKey(),
      ...(options.headers || {}),
    };
    const resp = await fetch(`${API_BASE}${path}`, { ...options, headers });
    const data = await resp.json().catch(() => ({ ok: false, error: 'Gecersiz JSON yaniti' }));
    if (!resp.ok || data.ok === false) {
      throw new Error(data.error || `HTTP ${resp.status}`);
    }
    return data;
  }

  // ---------- TABS ----------
  $$('.tab').forEach((btn) => {
    btn.addEventListener('click', () => {
      $$('.tab').forEach((b) => b.classList.remove('active'));
      $$('.tab-panel').forEach((p) => p.classList.remove('active'));
      btn.classList.add('active');
      $(`#tab-${btn.dataset.tab}`).classList.add('active');

      if (btn.dataset.tab === 'catalog') loadMasters();
      if (btn.dataset.tab === 'docs') loadUsageAndKeys();
      if (btn.dataset.tab === 'settings') { loadSettings(); loadEmbedStats(); }
      if (btn.dataset.tab === 'erp') { loadWebhooks(); if (!$('#erpPayloadInput').value.trim()) loadErpSample(); }
    });
  });

  // ---------- HEALTH & QUOTA ----------
  async function refreshHeaderStatus() {
    try {
      const h = await fetch(`${API_BASE}/health`).then((r) => r.json());
      const pill = $('#aiStatusPill');
      if (h.ai_layer_enabled) {
        pill.textContent = `Hibrit AI Aktif (${(h.ai_provider || '').toUpperCase()})`;
        pill.className = 'pill pill-blue';
      } else {
        pill.textContent = 'Lokal Motor Aktif (Sıfır API Maliyeti)';
        pill.className = 'pill pill-green';
      }
      $('#catalogCountBadge').textContent = h.master_products ?? 0;
    } catch {
      $('#aiStatusPill').textContent = 'API Bağlantı Hatası';
    }

    try {
      const u = await apiFetch('/usage');
      const k = u.current_key;
      $('#activePlanBadge').textContent = k.plan.toUpperCase();
      $('#quotaText').textContent = `${k.used_credits.toLocaleString('tr-TR')} / ${k.monthly_quota.toLocaleString('tr-TR')} kredi`;
      const pct = Math.min(100, (k.used_credits / Math.max(1, k.monthly_quota)) * 100);
      $('#quotaFill').style.width = `${pct}%`;
    } catch {
      // ignore if key invalid
    }
  }

  // ---------- TAB 1: LIVE PLAYGROUND ----------
  $$('.chip-btn').forEach((chip) => {
    chip.addEventListener('click', () => {
      $('#matchTitle').value = chip.dataset.sample;
      $('#matchDesc').value = '';
      runSingleMatch();
    });
  });

  $('#matchForm').addEventListener('submit', (e) => {
    e.preventDefault();
    runSingleMatch();
  });

  $('#copyCurlBtn').addEventListener('click', () => {
    const title = $('#matchTitle').value.trim();
    const desc = $('#matchDesc').value.trim();
    const mode = $('#matchMode').value;
    const url = `${window.location.origin}${window.location.pathname.replace(/\/[^/]*$/, '')}/api/v1/match`;
    const payload = JSON.stringify({ title, description: desc, mode, top_k: Number($('#matchTopK').value) });
    const cmd = `curl -X POST "${url}" \\\n  -H "Content-Type: application/json" \\\n  -H "X-API-Key: ${getApiKey()}" \\\n  -d '${payload}'`;
    navigator.clipboard.writeText(cmd).then(() => showToast('cURL komutu panoya kopyalandı.'));
  });

  async function runSingleMatch() {
    const title = $('#matchTitle').value.trim();
    const description = $('#matchDesc').value.trim();
    const mode = $('#matchMode').value;
    const vertical = $('#matchVertical')?.value || '';
    const top_k = Number($('#matchTopK').value);
    if (!title && !description) return;

    const btn = $('#matchBtn');
    btn.disabled = true;
    btn.textContent = 'Analiz Ediliyor...';

    try {
      const res = await apiFetch('/match', {
        method: 'POST',
        body: JSON.stringify({ title, description, mode, vertical: vertical || undefined, top_k }),
      });

      renderSingleMatch(res);
      refreshHeaderStatus();
    } catch (err) {
      showToast('Hata: ' + err.message);
    } finally {
      btn.disabled = false;
      btn.textContent = 'Eşleştirmeyi Çalıştır';
    }
  }

  function renderSpecChips(specs) {
    const entries = Object.entries(specs || {});
    if (!entries.length) return '<span class="muted">Yapısal teknik özellik bulunamadı</span>';
    const labels = {
      category: 'kategori',
      material: 'malzeme',
      grade: 'kalite',
      coating: 'kaplama',
      standard: 'standart',
      thickness_mm: 'kalınlık_mm',
      width_mm: 'en_mm',
      length_mm: 'boy_mm',
      thread: 'diş',
      bolt_length_mm: 'cıvata_boy_mm',
      strength_class: 'mukavemet',
      cable_type: 'kablo_tipi',
      cable_cores: 'damar',
      cable_section_mm2: 'kesit_mm2',
      bearing_series: 'rulman_no',
      bearing_seal: 'kapak',
      pipe_dn: 'çap',
      pipe_pn: 'basınç',
      pipe_od_mm: 'dış_çap_mm',
      power_kw: 'güç_kw',
      rpm: 'devir',
      ip_rating: 'ip',
      brand: 'marka',
      elec_device_type: 'şalt_tipi',
      elec_curve: 'eğri',
      elec_current_a: 'akım_A',
      elec_poles: 'kutup',
      elec_breaking_ka: 'kesme_kA',
      elec_sensitivity_ma: 'hassasiyet_mA',
      elec_voltage_v: 'gerilim_V',
      elec_part_code: 'şalt_kodu',
      auto_oem_group: 'oem_grubu',
      auto_part_code: 'parça_kodu',
      auto_part_type: 'oto_tip',
      auto_viscosity: 'viskozite',
      auto_oil_spec: 'yağ_std',
      volume_l: 'hacim_L',
      auto_position: 'aks',
      med_type: 'medikal_tip',
      med_gauge: 'gauge',
      med_volume_ml: 'hacim_mL',
      med_size: 'beden',
      med_sterility: 'sterilite',
      med_powder: 'pudra',
      med_connector: 'bağlantı',
      gtin_barcode: 'ubb_gtin',
      hw_type: 'hırdavat_tip',
      hw_disc_dia_mm: 'disk_çap_mm',
      hw_grit: 'kum',
      hw_shank: 'uç_tipi',
      hw_dia_mm: 'çap_mm',
      hw_chem_type: 'kimyasal',
      hw_color: 'renk',
    };
    return entries
      .map(([k, v]) => `<span class="spec-chip"><span class="k">${esc(labels[k] || k)}:</span><span class="v">${esc(v)}</span></span>`)
      .join('');
  }

  function decisionLabel(dec) {
    if (dec === 'auto_matched') return 'OTOMATİK EŞLEŞTİ';
    if (dec === 'needs_review') return 'İNCELEME GEREKLİ';
    return 'EŞLEŞMEDİ / ÇAKIŞMA';
  }

  function renderSingleMatch(res) {
    const d = res.data;
    $('#rawJsonOutput').textContent = JSON.stringify(res, null, 2);

    // Extracted specs
    $('#extractedBox').classList.remove('hidden');
    $('#extractedChips').innerHTML = renderSpecChips(d.query.extracted_specs);

    // Meta
    const cacheTag = d.engine.embedding_cache_hit ? 'Cache HIT' : 'Cache MISS';
    $('#resultMeta').textContent = `Mod: ${d.engine.mode_used.toUpperCase()} · Vektör: ${d.engine.embedding_dim || 128}d (${cacheTag}) · ${d.engine.latency_ms} ms · ${res.credits_consumed} kredi`;

    // Decision banner
    const banner = $('#decisionBanner');
    banner.className = `decision-banner decision-${d.decision}`;
    const bestText = d.best_match
      ? `${d.best_match.sku} — ${d.best_match.title} (${Math.round(d.best_match.score * 100)}%)`
      : 'Güvenilir eşleşme bulunamadı (fiziksel ölçü çakışması veya eşik altı skor)';
    banner.innerHTML = `<span>${decisionLabel(d.decision)}</span><span style="font-size:12.5px;font-weight:500;">${esc(bestText)}</span>`;
    banner.classList.remove('hidden');

    // Candidates
    const list = $('#candidatesList');
    if (!d.candidates || !d.candidates.length) {
      list.innerHTML = '<div class="empty-state">Ana katalogda aday ürün bulunamadı.</div>';
      return;
    }

    list.innerHTML = d.candidates
      .map((c, idx) => {
        const pct = Math.round(c.score * 100);
        const specPct = Math.round(c.spec_score * 100);
        const vecPct = Math.round((c.vector_score ?? 0) * 100);
        const lexPct = Math.round(c.lexical_score * 100);
        const aiPct = c.ai_score !== null ? Math.round(c.ai_score * 100) : null;
        const scoreCls = pct >= 82 ? 'score-high' : pct >= 52 ? 'score-mid' : 'score-low';
        const cardCls = c.has_critical_conflict
          ? 'cand-card has-conflict'
          : idx === 0 && d.decision === 'auto_matched'
          ? 'cand-card top-winner'
          : 'cand-card';

        const tags = [
          ...(c.matched_specs || []).map((t) => `<span class="tag tag-ok">✓ ${esc(t)}</span>`),
          ...(c.warnings || []).map((t) => `<span class="tag tag-warn">⚠ ${esc(t)}</span>`),
          ...(c.conflicts || []).map((t) => `<span class="tag tag-err">✕ ${esc(t)}</span>`),
          ...(c.feedback_note ? [`<span class="tag tag-ok">★ ${esc(c.feedback_note)}</span>`] : []),
          ...(c.ai_reason ? [`<span class="tag tag-ai">AI: ${esc(c.ai_reason)}</span>`] : []),
        ].join('');

        return `
          <div class="${cardCls}">
            <div class="cand-top">
              <div>
                <div class="cand-sku">${esc(c.sku)} · ${esc(c.category)}</div>
                <div class="cand-title">${esc(c.title)}</div>
              </div>
              <div class="cand-score-badge ${scoreCls}">%${pct}</div>
            </div>

            <div class="score-bars">
              <div class="sbar-item">
                <label><span>Teknik Özellik</span><span>%${specPct}</span></label>
                <div class="sbar-track"><div class="sbar-fill spec" style="width:${specPct}%"></div></div>
              </div>
              <div class="sbar-item">
                <label><span>Vektör (Emb)</span><span>%${vecPct}</span></label>
                <div class="sbar-track"><div class="sbar-fill vec" style="width:${vecPct}%"></div></div>
              </div>
              <div class="sbar-item">
                <label><span>Metin &amp; Eşanlam</span><span>%${lexPct}</span></label>
                <div class="sbar-track"><div class="sbar-fill" style="width:${lexPct}%"></div></div>
              </div>
              <div class="sbar-item">
                <label><span>AI Semantik</span><span>${aiPct !== null ? '%' + aiPct : 'Pasif'}</span></label>
                <div class="sbar-track"><div class="sbar-fill ai" style="width:${aiPct ?? 0}%"></div></div>
              </div>
            </div>

            <div class="tag-row">${tags || '<span class="muted">Ayrıntı yok</span>'}</div>

            <div class="cand-footer">
              <span>Ref. Fiyat: <strong>${c.reference_price !== null ? c.reference_price.toLocaleString('tr-TR') + ' ' + esc(c.currency) + '/' + esc(c.unit) : '—'}</strong></span>
              <div class="actions-row">
                <button class="btn btn-xs btn-ok" data-fb="confirmed" data-mid="${c.master_id}" data-raw="${esc(d.query.raw_title)}">Onayla (Öğret)</button>
                <button class="btn btn-xs btn-no" data-fb="rejected" data-mid="${c.master_id}" data-raw="${esc(d.query.raw_title)}">Reddet</button>
              </div>
            </div>
          </div>
        `;
      })
      .join('');

    list.querySelectorAll('[data-fb]').forEach((b) => {
      b.addEventListener('click', async () => {
        try {
          const r = await apiFetch('/feedback', {
            method: 'POST',
            body: JSON.stringify({
              raw_text: b.dataset.raw,
              master_product_id: Number(b.dataset.mid),
              decision: b.dataset.fb,
            }),
          });
          showToast(r.message);
          runSingleMatch();
        } catch (err) {
          showToast('Hata: ' + err.message);
        }
      });
    });
  }

  // ---------- TAB 2: BATCH CSV ----------
  const SAMPLE_CSV = [
    'tedarikci;kod;urun_adi;fiyat',
    'Yildiz Metal;YM-100;10 mm galvanizli sac;41.20',
    'Anadolu Celik;AC-102;Galvaniz Sac 1000x2000x1;33.90',
    'Ege Sac A.S.;EG-99;DX51D Z100 1 mm;34.40',
    'Bursa Sac;BS-505;5 mm galvanizli sac;38.00',
    'Marmara Celik;MC-202;Inox 304 levha 1,5mm 1000x2000;126.50',
    'Demircioglu;DM-40;ST37 40x40x2 kutu profil;72.00',
    'Celik Civata;CC-933;ISO 4017 M10x40 8.8 galv bolt;2.75',
    'Civata Dunyasi;CD-12;DIN 912 M8x30 10.9 imbus vida;2.10',
    'KabloMarket;KM-315;H05VV-F 3x1,5 esnek kablo;23.90',
    'ElektrikPlus;EP-416;YVV 4x16 bakir yeralti kablosu;312.00',
    'RulmanSan;RS-6205;SKF 6205 2RS1 bilyali rulman;182.00',
    'TesisatPro;TP-50;DN50 PN16 Flansli Kuresel Valf;1850.00',
  ].join('\n');

  $('#loadSampleCsvBtn').addEventListener('click', () => {
    $('#batchCsvInput').value = SAMPLE_CSV;
    showToast('12 satırlık karmaşık B2B tedarikçi CSV yüklendi.');
  });

  $('#csvFileInput').addEventListener('change', (e) => {
    const file = e.target.files?.[0];
    if (!file) return;
    const reader = new FileReader();
    reader.onload = () => {
      $('#batchCsvInput').value = reader.result;
      showToast(`${file.name} yüklendi.`);
    };
    reader.readAsText(file, 'utf-8');
  });

  $('#runBatchBtn').addEventListener('click', async () => {
    const csv = $('#batchCsvInput').value.trim();
    if (!csv) {
      showToast('Lütfen CSV metni yapıştırın veya örnek CSV yükleyin.');
      return;
    }

    const btn = $('#runBatchBtn');
    btn.disabled = true;
    btn.textContent = 'Eşleştiriliyor...';

    try {
      const res = await apiFetch('/match/batch', {
        method: 'POST',
        body: JSON.stringify({
          csv,
          mode: 'auto',
          top_k: 2,
          save: $('#batchSaveDb').checked,
        }),
      });

      lastBatchResults = res.results || [];
      renderBatchResults(res);
      refreshHeaderStatus();
      showToast(`${res.summary.total} satır ${res.latency_ms} ms içinde eşleştirildi.`);
    } catch (err) {
      showToast('Hata: ' + err.message);
    } finally {
      btn.disabled = false;
      btn.textContent = 'Toplu Eşleştirmeyi Başlat';
    }
  });

  $$('.filter-pill').forEach((p) => {
    p.addEventListener('click', () => {
      $$('.filter-pill').forEach((x) => x.classList.remove('active'));
      p.classList.add('active');
      activeBatchFilter = p.dataset.filter;
      renderBatchRows();
    });
  });

  function renderBatchResults(res) {
    const s = res.summary;
    const autoRate = s.total > 0 ? Math.round((s.auto_matched / s.total) * 100) : 0;
    $('#batchSummary').innerHTML = `
      <div class="kpi-card"><div class="kpi-label">Toplam Satır</div><div class="kpi-val">${s.total}</div></div>
      <div class="kpi-card"><div class="kpi-label">Otomatik Eşleşti</div><div class="kpi-val" style="color:#34d399">${s.auto_matched} (%${autoRate})</div></div>
      <div class="kpi-card"><div class="kpi-label">İnceleme Gerekli</div><div class="kpi-val" style="color:#fbbf24">${s.needs_review}</div></div>
      <div class="kpi-card"><div class="kpi-label">Eşleşmedi / Çakışma</div><div class="kpi-val" style="color:#f87171">${s.no_match}</div></div>
      <div class="kpi-card"><div class="kpi-label">Harcanan Kredi</div><div class="kpi-val">${res.credits_consumed}</div></div>
      <div class="kpi-card"><div class="kpi-label">Toplam Süre</div><div class="kpi-val">${res.latency_ms} ms</div></div>
    `;
    $('#batchSummary').classList.remove('hidden');
    $('#batchFilters').classList.remove('hidden');
    $('#batchTableWrap').classList.remove('hidden');
    $('#exportBatchCsvBtn').classList.remove('hidden');
    renderBatchRows();
  }

  function renderBatchRows() {
    const filtered = activeBatchFilter === 'all'
      ? lastBatchResults
      : lastBatchResults.filter((r) => r.decision === activeBatchFilter);

    $('#batchTableBody').innerHTML = filtered
      .map((r) => {
        const best = r.best_match || r.top_candidates?.[0] || null;
        const pct = best ? Math.round(best.score * 100) : 0;
        const badgeCls = r.decision === 'auto_matched' ? 'tag-ok' : r.decision === 'needs_review' ? 'tag-warn' : 'tag-err';
        const conflictHtml = (best?.conflicts || []).map((c) => `<div class="tag tag-err" style="margin-top:4px">${esc(c)}</div>`).join('');

        return `
          <tr>
            <td><strong>${esc(r.supplier_name || '—')}</strong><br><span class="muted">${esc(r.supplier_sku || '')}</span></td>
            <td><strong>${esc(r.raw_title)}</strong>${r.price ? `<br><span class="muted">${r.price} TRY</span>` : ''}</td>
            <td><div class="spec-chips">${renderSpecChips(r.extracted_specs)}</div></td>
            <td>
              ${r.best_match
                ? `<div class="cand-sku">${esc(r.best_match.sku)}</div><div>${esc(r.best_match.title)}</div>`
                : `<span class="muted">Eşleşme yok</span>${conflictHtml}`}
            </td>
            <td>
              <span class="tag ${badgeCls}">${decisionLabel(r.decision)} (%${pct})</span>
            </td>
            <td>
              ${best
                ? `<button class="btn btn-xs btn-ok batch-fb" data-dec="confirmed" data-mid="${best.master_id}" data-raw="${esc(r.raw_title)}" data-sid="${r.supplier_item_id || ''}">Onayla</button>`
                : '—'}
            </td>
          </tr>
        `;
      })
      .join('');

    $$('.batch-fb').forEach((b) => {
      b.addEventListener('click', async () => {
        try {
          await apiFetch('/feedback', {
            method: 'POST',
            body: JSON.stringify({
              raw_text: b.dataset.raw,
              master_product_id: Number(b.dataset.mid),
              supplier_item_id: b.dataset.sid ? Number(b.dataset.sid) : undefined,
              decision: b.dataset.dec,
            }),
          });
          b.textContent = 'Onaylandı ✓';
          b.disabled = true;
          showToast('Eşleştirme onaylandı ve hafızaya eklendi.');
        } catch (err) {
          showToast('Hata: ' + err.message);
        }
      });
    });
  }

  $('#exportBatchCsvBtn').addEventListener('click', () => {
    if (!lastBatchResults.length) return;
    const header = ['tedarikci', 'tedarikci_kod', 'tedarikci_urun', 'durum', 'ana_sku', 'ana_urun', 'guven_skoru'];
    const lines = [header.join(';')];
    lastBatchResults.forEach((r) => {
      lines.push([
        r.supplier_name || '',
        r.supplier_sku || '',
        `"${(r.raw_title || '').replace(/"/g, '""')}"`,
        r.decision,
        r.best_match?.sku || '',
        `"${(r.best_match?.title || '').replace(/"/g, '""')}"`,
        r.best_match ? r.best_match.score : 0,
      ].join(';'));
    });
    const blob = new Blob(['\ufeff' + lines.join('\n')], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'eslestirilmis_b2b_katalog.csv';
    a.click();
  });

  // ---------- TAB 3: MASTER CATALOG ----------
  async function loadMasters() {
    const q = encodeURIComponent($('#masterSearch').value.trim());
    const cat = encodeURIComponent($('#masterCatFilter').value);
    try {
      const res = await apiFetch(`/master-products?q=${q}&category=${cat}`);
      $('#catalogCountBadge').textContent = res.count;
      $('#masterTableBody').innerHTML = res.data
        .map(
          (m) => `
          <tr>
            <td><span class="cand-sku">${esc(m.sku)}</span><br><span class="muted">${esc(m.brand || '')}</span></td>
            <td><strong>${esc(m.title)}</strong><br><span class="muted">${esc(m.description || '')}</span></td>
            <td><div class="spec-chips">${renderSpecChips(m.attributes)}</div></td>
            <td>${m.reference_price !== null ? `${m.reference_price} ${esc(m.currency)}` : '—'}<br><span class="muted">${esc(m.unit)}</span></td>
            <td><button class="btn btn-xs btn-no del-master" data-id="${m.id}">Sil</button></td>
          </tr>
        `
        )
        .join('');

      $$('.del-master').forEach((b) => {
        b.addEventListener('click', async () => {
          if (!confirm('Bu ana ürünü silmek istiyor musunuz?')) return;
          try {
            await apiFetch(`/master-products/${b.dataset.id}`, { method: 'DELETE' });
            showToast('Ana ürün silindi.');
            loadMasters();
          } catch (err) {
            showToast('Hata: ' + err.message);
          }
        });
      });
    } catch (err) {
      showToast('Katalog yüklenemedi: ' + err.message);
    }
  }

  $('#masterSearch').addEventListener('input', loadMasters);
  $('#masterCatFilter').addEventListener('change', loadMasters);

  $('#addMasterForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const payload = Object.fromEntries(fd.entries());
    try {
      await apiFetch('/master-products', { method: 'POST', body: JSON.stringify(payload) });
      e.target.reset();
      showToast('Yeni ana ürün eklendi ve özellikleri otomatik ayrıştırıldı.');
      loadMasters();
    } catch (err) {
      showToast('Hata: ' + err.message);
    }
  });

  // ---------- TAB 4: DOCS & KEYS ----------
  const CODE_SAMPLES = {
    curl: () => `curl -X POST "${window.location.origin}/katalog/api/v1/match" \\
  -H "Content-Type: application/json" \\
  -H "X-API-Key: ${getApiKey()}" \\
  -d '{
    "title": "DX51D Z100 1 mm",
    "description": "Galvaniz sac levha",
    "mode": "auto",
    "top_k": 3
  }'`,
    php: () => `<?php
$ch = curl_init('${window.location.origin}/katalog/api/v1/match');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'X-API-Key: ${getApiKey()}'
    ],
    CURLOPT_POSTFIELDS => json_encode([
        'title' => 'Galvaniz Sac 1000x2000x1',
        'mode'  => 'auto',
        'top_k' => 3,
    ]),
]);
$response = json_decode(curl_exec($ch), true);
print_r($response['data']['best_match']);`,
    python: () => `import requests

resp = requests.post(
    "${window.location.origin}/katalog/api/v1/match",
    headers={"X-API-Key": "${getApiKey()}"},
    json={
        "title": "10 mm galvanizli sac",
        "mode": "auto",
        "top_k": 3
    }
)
data = resp.json()["data"]
print(data["decision"], data["best_match"])`,
  };

  function renderCodeSample(lang = 'curl') {
    $('#codeSampleBlock').textContent = CODE_SAMPLES[lang]();
  }

  $$('.code-tab').forEach((t) => {
    t.addEventListener('click', () => {
      $$('.code-tab').forEach((x) => x.classList.remove('active'));
      t.classList.add('active');
      renderCodeSample(t.dataset.lang);
    });
  });

  async function loadUsageAndKeys() {
    renderCodeSample('curl');
    try {
      const [usage, keys] = await Promise.all([apiFetch('/usage'), apiFetch('/api-keys')]);
      const st = usage.stats;
      $('#usageStatsGrid').innerHTML = `
        <div class="kpi-card"><div class="kpi-label">Toplam API İsteği</div><div class="kpi-val">${st.total_requests}</div></div>
        <div class="kpi-card"><div class="kpi-label">İşlenen Ürün Satırı</div><div class="kpi-val">${st.total_items}</div></div>
        <div class="kpi-card"><div class="kpi-label">Harcanan Kredi</div><div class="kpi-val">${st.total_credits}</div></div>
        <div class="kpi-card"><div class="kpi-label">Ort. Yanıt Süresi</div><div class="kpi-val">${st.avg_latency_ms} ms</div></div>
        <div class="kpi-card"><div class="kpi-label">Ana Katalog SKU</div><div class="kpi-val">${st.master_products}</div></div>
        <div class="kpi-card"><div class="kpi-label">Öğrenilen Eşleştirme</div><div class="kpi-val" style="color:#34d399">${st.learned_aliases}</div></div>
      `;

      $('#apiKeysTableBody').innerHTML = keys.data
        .map(
          (k) => `
          <tr>
            <td><strong>${esc(k.name)}</strong></td>
            <td><code style="font-size:11.5px;color:#93c5fd">${esc(k.api_key)}</code></td>
            <td><span class="tag tag-ok">${esc(k.plan).toUpperCase()}</span></td>
            <td>${Number(k.used_credits).toLocaleString('tr-TR')} / ${Number(k.monthly_quota).toLocaleString('tr-TR')}</td>
          </tr>
        `
        )
        .join('');

      $('#usageLogsBody').innerHTML = (usage.recent_logs || [])
        .slice(0, 15)
        .map(
          (l) => `
          <tr>
            <td><code>${esc(l.method)} ${esc(l.endpoint)}</code></td>
            <td>${esc(l.mode)}</td>
            <td>${l.items_count}</td>
            <td>${l.credits_used}</td>
            <td>${l.latency_ms} ms</td>
          </tr>
        `
        )
        .join('');
    } catch (err) {
      showToast('Kullanım verisi alınamadı: ' + err.message);
    }
  }

  $('#createKeyForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    try {
      const r = await apiFetch('/api-keys', {
        method: 'POST',
        body: JSON.stringify(Object.fromEntries(fd.entries())),
      });
      e.target.reset();
      showToast(`Yeni API anahtarı oluşturuldu: ${r.data.api_key}`);
      loadUsageAndKeys();
    } catch (err) {
      showToast('Hata: ' + err.message);
    }
  });

  // ---------- TAB 5: SETTINGS ----------
  async function loadSettings() {
    try {
      const res = await apiFetch('/settings');
      const s = res.data;
      $('#setAiEnabled').checked = s.ai_enabled === '1';
      $('#setAiProvider').value = s.ai_provider || 'gemini';
      $('#setAiModel').value = s.ai_model || 'gemini-2.5-flash';
      $('#setAiBaseUrl').value = s.ai_base_url || '';
      $('#setEmbeddingProvider').value = s.embedding_provider || 'local_hash';
      $('#setAutoThresh').value = s.auto_match_threshold || '0.82';
      $('#setReviewThresh').value = s.review_threshold || '0.52';
      $('#setAmbLow').value = s.ai_ambiguity_low || '0.42';
      $('#setAmbHigh').value = s.ai_ambiguity_high || '0.85';
      $('#maskedKeyHint').textContent = s.ai_api_key_configured ? `(Kayıtlı: ${s.ai_api_key_masked})` : '(Henüz tanımlı değil)';
    } catch (err) {
      showToast('Ayarlar yüklenemedi: ' + err.message);
    }
  }

  $('#settingsForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const payload = {
      ai_enabled: $('#setAiEnabled').checked ? '1' : '0',
      ai_provider: $('#setAiProvider').value,
      ai_model: $('#setAiModel').value.trim(),
      ai_api_key: $('#setAiKey').value.trim(),
      ai_base_url: $('#setAiBaseUrl').value.trim(),
      embedding_provider: $('#setEmbeddingProvider').value,
      auto_match_threshold: $('#setAutoThresh').value,
      review_threshold: $('#setReviewThresh').value,
      ai_ambiguity_low: $('#setAmbLow').value,
      ai_ambiguity_high: $('#setAmbHigh').value,
    };
    try {
      const r = await apiFetch('/settings', { method: 'POST', body: JSON.stringify(payload) });
      $('#setAiKey').value = '';
      $('#settingsStatus').textContent = r.message;
      $('#settingsStatus').style.color = '#34d399';
      refreshHeaderStatus();
      loadSettings();
    } catch (err) {
      $('#settingsStatus').textContent = 'Hata: ' + err.message;
      $('#settingsStatus').style.color = '#f87171';
    }
  });

  $('#testAiBtn').addEventListener('click', async () => {
    $('#settingsStatus').textContent = 'AI bağlantısı test ediliyor...';
    $('#settingsStatus').style.color = '#93c5fd';
    try {
      const r = await apiFetch('/settings/test-ai', {
        method: 'POST',
        body: JSON.stringify({
          ai_provider: $('#setAiProvider').value,
          ai_model: $('#setAiModel').value.trim(),
          ai_api_key: $('#setAiKey').value.trim(),
          ai_base_url: $('#setAiBaseUrl').value.trim(),
        }),
      });
      $('#settingsStatus').textContent = r.data.message;
      $('#settingsStatus').style.color = '#34d399';
    } catch (err) {
      $('#settingsStatus').textContent = err.message;
      $('#settingsStatus').style.color = '#f87171';
    }
  });

  // ---------- VECTOR EMBEDDING CACHE ----------
  async function loadEmbedStats() {
    try {
      const res = await apiFetch('/embeddings/stats');
      const d = res.data;
      $('#embedStatsGrid').innerHTML = `
        <div class="kpi-card"><div class="kpi-label">Aktif Sağlayıcı</div><div class="kpi-val" style="font-size:15px">${esc(d.active_provider)}</div></div>
        <div class="kpi-card"><div class="kpi-label">Vektör Boyutu</div><div class="kpi-val">${d.dimensions}d</div></div>
        <div class="kpi-card"><div class="kpi-label">Önbellek Kaydı</div><div class="kpi-val">${d.cache_entries}</div></div>
        <div class="kpi-card"><div class="kpi-label">Toplam Cache Hit</div><div class="kpi-val" style="color:#34d399">${d.total_cache_hits}</div></div>
        <div class="kpi-card"><div class="kpi-label">İndeksli Ana Ürün</div><div class="kpi-val">${d.indexed_masters}/${d.total_masters}</div></div>
      `;
    } catch (err) {
      showToast('Embedding istatistikleri alınamadı: ' + err.message);
    }
  }

  $('#reindexEmbedBtn').addEventListener('click', async () => {
    $('#embedActionMsg').textContent = 'Tüm ana katalog vektörleri yeniden hesaplanıyor...';
    $('#embedActionMsg').style.color = '#93c5fd';
    try {
      const r = await apiFetch('/embeddings/reindex', { method: 'POST', body: '{}' });
      const d = r.data;
      $('#embedActionMsg').textContent = `${d.indexed_products} ana ürün ${d.latency_ms} ms içinde indekslendi (${d.provider} / ${d.dimensions}d, ${d.cache_hits} cache hit).`;
      $('#embedActionMsg').style.color = '#34d399';
      loadEmbedStats();
    } catch (err) {
      $('#embedActionMsg').textContent = 'Hata: ' + err.message;
      $('#embedActionMsg').style.color = '#f87171';
    }
  });

  $('#clearEmbedCacheBtn').addEventListener('click', async () => {
    try {
      const r = await apiFetch('/embeddings/clear-cache', { method: 'POST', body: '{}' });
      $('#embedActionMsg').textContent = `${r.cleared_entries} önbellek kaydı temizlendi.`;
      $('#embedActionMsg').style.color = '#fbbf24';
      loadEmbedStats();
    } catch (err) {
      showToast('Hata: ' + err.message);
    }
  });

  // ---------- TAB: ERP & WEBHOOKS ----------
  async function loadErpSample() {
    const erpType = $('#erpTypeSelect').value;
    try {
      const r = await apiFetch(`/erp/sample?erp_type=${encodeURIComponent(erpType)}`);
      const p = r.data.payload;
      $('#erpPayloadInput').value = typeof p === 'string' ? p : JSON.stringify(p, null, 2);
      showToast(`${erpType.toUpperCase()} örnek stok verisi yüklendi.`);
    } catch (err) {
      showToast('Hata: ' + err.message);
    }
  }

  $('#erpTypeSelect').addEventListener('change', loadErpSample);
  $('#loadErpSampleBtn').addEventListener('click', loadErpSample);

  $('#runErpSyncBtn').addEventListener('click', async () => {
    const erpType = $('#erpTypeSelect').value;
    const raw = $('#erpPayloadInput').value.trim();
    if (!raw) return showToast('ERP XML veya JSON verisi girin.');

    let payload = raw;
    if (erpType !== 'logo' || !raw.startsWith('<')) {
      try {
        payload = JSON.parse(raw);
      } catch {
        // leave as string for Logo XML
      }
    }

    const btn = $('#runErpSyncBtn');
    btn.disabled = true;
    btn.textContent = 'Senkronize Ediliyor...';

    try {
      const res = await apiFetch('/erp/import', {
        method: 'POST',
        body: JSON.stringify({ erp_type: erpType, payload, trigger_webhooks: true }),
      });

      const s = res.summary;
      $('#erpSummaryBox').innerHTML = `
        <div class="kpi-card"><div class="kpi-label">ERP Kaydı</div><div class="kpi-val">${s.total}</div></div>
        <div class="kpi-card"><div class="kpi-label">Otomatik Eşleşti</div><div class="kpi-val" style="color:#34d399">${s.auto_matched}</div></div>
        <div class="kpi-card"><div class="kpi-label">İnceleme</div><div class="kpi-val" style="color:#fbbf24">${s.needs_review}</div></div>
        <div class="kpi-card"><div class="kpi-label">Tetiklenen Webhook</div><div class="kpi-val" style="color:#93c5fd">${res.webhooks_fired}</div></div>
      `;
      $('#erpSummaryBox').classList.remove('hidden');

      $('#erpResultsBody').innerHTML = res.results
        .map((r) => {
          const b = r.best_match;
          const pct = b ? Math.round(b.score * 100) : 0;
          const cls = r.decision === 'auto_matched' ? 'tag-ok' : r.decision === 'needs_review' ? 'tag-warn' : 'tag-err';
          return `
            <tr>
              <td><code>${esc(r.erp_code)}</code></td>
              <td>${esc(r.raw_title)}</td>
              <td>${b ? `<span class="cand-sku">${esc(b.sku)}</span><br><span class="muted">${esc(b.title)}</span>` : '<span class="muted">Eşleşmedi</span>'}</td>
              <td><span class="tag ${cls}">${decisionLabel(r.decision)} (%${pct})</span></td>
            </tr>
          `;
        })
        .join('');
      $('#erpResultsWrap').classList.remove('hidden');

      const exp = res.erp_export;
      $('#erpTargetField').textContent = exp.sync_target || exp.erp;
      $('#erpExportCode').textContent = exp.xml_export ? exp.xml_export : JSON.stringify(exp.records, null, 2);
      $('#erpExportWrap').classList.remove('hidden');

      refreshHeaderStatus();
      loadWebhooks();
      showToast(`${erpType.toUpperCase()} senkronizasyonu tamamlandı (${res.latency_ms} ms).`);
    } catch (err) {
      showToast('ERP Hatası: ' + err.message);
    } finally {
      btn.disabled = false;
      btn.textContent = 'ERP Eşleştirmeyi Çalıştır';
    }
  });

  $('#copyErpExportBtn').addEventListener('click', () => {
    navigator.clipboard.writeText($('#erpExportCode').textContent).then(() => showToast('ERP çıktısı panoya kopyalandı.'));
  });

  $('#fillLocalSinkBtn').addEventListener('click', () => {
    const base = `${window.location.origin}${window.location.pathname.replace(/\/[^/]*$/, '')}`;
    $('#whUrl').value = `${base}/api/v1/webhooks/sink`;
    if (!$('#whName').value.trim()) $('#whName').value = 'Yerel HMAC Test Alıcısı';
  });

  async function loadWebhooks() {
    try {
      const res = await apiFetch('/webhooks');
      const hooks = res.webhooks || [];
      $('#webhooksTableBody').innerHTML = hooks.length
        ? hooks
            .map(
              (h) => `
              <tr>
                <td><strong>${esc(h.name)}</strong><br><code style="font-size:11px;color:#93c5fd">${esc(h.url)}</code></td>
                <td>${(h.events || []).map((ev) => `<span class="tag tag-ok">${esc(ev)}</span>`).join(' ')}</td>
                <td>
                  <div class="actions-row">
                    <button class="btn btn-xs btn-secondary test-wh" data-id="${h.id}">Test Ping</button>
                    <button class="btn btn-xs btn-no del-wh" data-id="${h.id}">Sil</button>
                  </div>
                </td>
              </tr>
            `
            )
            .join('')
        : '<tr><td colspan="3" class="muted">Henüz kayıtlı webhook yok. "Yerel Test Alıcısı Doldur" ile hemen deneyebilirsiniz.</td></tr>';

      $$('.test-wh').forEach((b) => {
        b.addEventListener('click', async () => {
          try {
            const r = await apiFetch(`/webhooks/${b.dataset.id}/test`, { method: 'POST', body: '{}' });
            showToast(`Test ping gönderildi: HTTP ${r.data.http_status} (${r.data.latency_ms} ms)`);
            loadWebhooks();
          } catch (err) {
            showToast('Ping hatası: ' + err.message);
          }
        });
      });

      $$('.del-wh').forEach((b) => {
        b.addEventListener('click', async () => {
          try {
            await apiFetch(`/webhooks/${b.dataset.id}`, { method: 'DELETE' });
            showToast('Webhook silindi.');
            loadWebhooks();
          } catch (err) {
            showToast('Hata: ' + err.message);
          }
        });
      });

      const delivs = res.deliveries || [];
      $('#webhookDeliveriesBody').innerHTML = delivs.length
        ? delivs
            .slice(0, 12)
            .map(
              (d) => `
              <tr>
                <td><code>${esc(d.event_name)}</code><br><span class="muted">${esc(d.webhook_name)}</span></td>
                <td><span class="tag ${Number(d.success) === 1 ? 'tag-ok' : 'tag-err'}">HTTP ${d.http_status || 'ERR'}</span></td>
                <td>${d.latency_ms} ms</td>
                <td><code style="font-size:10.5px">${esc((d.signature || '').slice(0, 24))}…</code><br><span class="muted" style="font-size:11px">${esc((d.response_body || '').slice(0, 75))}</span></td>
              </tr>
            `
            )
            .join('')
        : '<tr><td colspan="4" class="muted">Henüz webhook teslimatı yapılmadı.</td></tr>';
    } catch (err) {
      showToast('Webhook listesi alınamadı: ' + err.message);
    }
  }

  $('#webhookForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const events = $$('input[name="whEvent"]:checked').map((i) => i.value);
    try {
      const r = await apiFetch('/webhooks', {
        method: 'POST',
        body: JSON.stringify({
          name: $('#whName').value.trim(),
          url: $('#whUrl').value.trim(),
          secret: $('#whSecret').value.trim() || undefined,
          events,
        }),
      });
      $('#whName').value = '';
      $('#whSecret').value = '';
      showToast(`Webhook kaydedildi (Secret: ${r.data.secret.slice(0, 14)}...)`);
      loadWebhooks();
    } catch (err) {
      showToast('Hata: ' + err.message);
    }
  });

  // Init
  refreshHeaderStatus();
  runSingleMatch();
})();
