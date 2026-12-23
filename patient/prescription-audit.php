<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/views/portal/navs.php';

requireAuth('PATIENT');

$db = getDB();
$patientId = (int)$_SESSION['patient_id'];
$preselectRxId = (int)($_GET['rx_id'] ?? 0);

// Fetch patient's prescriptions
$stmtRx = $db->prepare("
    SELECT rx.id, rx.prescription_uid, rx.diagnosis, rx.created_at,
           d.full_name AS doctor_name, h.name AS hospital_name,
           (SELECT COUNT(*) FROM prescription_medicines pm WHERE pm.prescription_id = rx.id) AS med_count
    FROM prescriptions rx
    JOIN doctors d ON d.id = rx.doctor_id
    JOIN hospitals h ON h.id = rx.hospital_id
    WHERE rx.patient_id = ?
    ORDER BY rx.created_at DESC
    LIMIT 15
");
$stmtRx->execute([$patientId]);
$myPrescriptions = $stmtRx->fetchAll(PDO::FETCH_ASSOC);

// Fetch recent lab reports & conditions count for context summary
$stmtLabs = $db->prepare("SELECT report_name, test_date, result_summary FROM lab_reports WHERE patient_id = ? ORDER BY test_date DESC LIMIT 5");
$stmtLabs->execute([$patientId]);
$myLabs = $stmtLabs->fetchAll(PDO::FETCH_ASSOC);

$stmtConds = $db->prepare("SELECT condition_name, status FROM medical_histories WHERE patient_id = ? ORDER BY id DESC LIMIT 8");
$stmtConds->execute([$patientId]);
$myConds = $stmtConds->fetchAll(PDO::FETCH_ASSOC);

$portalRole = 'Patient';
$portalRoleBn = 'Patient portal';
$portalAccent = '#0f766e';
$portalUser = $_SESSION['name'] ?? 'Patient';
$portalMeta = ($_SESSION['patient_uid'] ?? '') . ' · Rx Audit';
$portalTitle = 'Prescription vs Report Analysis';
$portalSubtitle = 'প্রেসক্রিপশনের ওষুধ আপনার রিপোর্ট ও ইতিহাসের সাথে কতটা সামঞ্জস্যপূর্ণ তা যাচাই করুন';
$portalNav = mc_patient_nav('rx_audit');
$portalTopAction = '<a class="mc-btn mc-btn-secondary mc-btn-sm" href="' . APP_URL . '/patient/prescriptions.php">My prescriptions</a>';
require __DIR__ . '/../app/views/layout/portal_shell_start.php';
?>
<script src="https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js" defer></script>

<style>
  .audit-grid { display: grid; grid-template-columns: 1fr; gap: 1.25rem; }
  @media (min-width: 960px) { .audit-grid { grid-template-columns: 380px 1fr; align-items: start; } }
  .lang-toggle { display: inline-flex; background: #f1f5f9; border: 1px solid #e2e8f0; border-radius: 10px; padding: 3px; gap: 3px; }
  .lang-toggle button {
    border: 0; background: transparent; padding: 5px 12px; border-radius: 7px;
    font-size: 0.82rem; font-weight: 700; color: #475569; cursor: pointer;
  }
  .lang-toggle button.active { background: #ffffff; color: #0f766e; box-shadow: 0 1px 3px rgba(15, 23, 42, 0.08); }
  .out-chip {
    display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px;
    border-radius: 999px; background: #fef2f2; border: 1px solid #fecaca;
    color: #b42318; font-size: 0.84rem; font-weight: 700; margin: 3px 4px 3px 0;
  }
</style>

<!-- Patient Record Context Strip -->
<div class="mc-panel">
  <div class="mc-panel-h">
    <h2>Your health record used for comparison</h2>
    <span class="lab-status info"><?= count($myLabs) ?> lab reports · <?= count($myConds) ?> conditions</span>
  </div>
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:.85rem;font-size:.88rem">
    <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:.85rem 1rem">
      <strong style="display:block;color:#0f172a;margin-bottom:4px">Recent Lab Reports</strong>
      <?php if (empty($myLabs)): ?>
        <span style="color:#64748b">No lab reports uploaded yet.</span>
      <?php else: ?>
        <?php foreach (array_slice($myLabs, 0, 3) as $l): ?>
          <div style="color:#334155;margin-top:2px">• <strong><?= htmlspecialchars($l['report_name']) ?></strong>: <?= htmlspecialchars(mb_strimwidth($l['result_summary'] ?? '', 0, 65, '...')) ?></div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
    <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:.85rem 1rem">
      <strong style="display:block;color:#0f172a;margin-bottom:4px">Medical History</strong>
      <?php if (empty($myConds)): ?>
        <span style="color:#64748b">No chronic conditions recorded.</span>
      <?php else: ?>
        <div style="color:#334155"><?= htmlspecialchars(implode(', ', array_map(fn($c) => $c['condition_name'] . ' (' . $c['status'] . ')', $myConds))) ?></div>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="audit-grid">
  <!-- Left: Choose or Scan Prescription -->
  <div class="mc-panel">
    <div class="mc-panel-h"><h2>Select or scan prescription</h2></div>

    <?php if (!empty($myPrescriptions)): ?>
      <label class="mc-field" style="margin-top:0">
        <span>From your MedCore prescriptions</span>
        <select id="audit-rx-select" style="width:100%;padding:.7rem;border:1px solid #cbd5e1;border-radius:10px;background:#fff">
          <option value="0">— Select a saved prescription —</option>
          <?php foreach ($myPrescriptions as $rx): ?>
            <option value="<?= (int)$rx['id'] ?>" <?= $preselectRxId === (int)$rx['id'] ? 'selected' : '' ?>>
              <?= htmlspecialchars($rx['prescription_uid']) ?> · <?= htmlspecialchars(mc_dr($rx['doctor_name'])) ?> (<?= (int)$rx['med_count'] ?> meds)
            </option>
          <?php endforeach; ?>
        </select>
      </label>
      <button type="button" class="mc-btn mc-btn-primary mc-btn-block" style="margin-top:.75rem" onclick="auditSavedRx()">
        <i class="bi bi-clipboard2-check"></i> Analyze Selected Prescription
      </button>
      <div style="text-align:center;margin:1rem 0;font-size:.82rem;color:#64748b;font-weight:700">OR SCAN / ENTER EXTERNAL RX</div>
    <?php endif; ?>

    <label class="mc-btn mc-btn-secondary mc-btn-sm mc-btn-block" style="cursor:pointer;margin-bottom:.65rem">
      <i class="bi bi-camera"></i> Upload Prescription Photo (OCR)
      <input type="file" accept="image/*" style="display:none" onchange="ocrExternalRx(event)">
    </label>
    <div id="audit-ocr-status" style="font-size:.8rem;color:#0f766e;margin-bottom:.5rem"></div>

    <label class="mc-field" style="margin-top:0">
      <span>Diagnosis</span>
      <input type="text" id="ext-diagnosis" placeholder="e.g. Viral Fever" value="Acute Viral Fever">
    </label>
    <label class="mc-field">
      <span>Medicines (one per line: Name Strength)</span>
      <textarea id="ext-meds" rows="4" style="width:100%;padding:.7rem;border:1px solid #cbd5e1;border-radius:10px;font-family:inherit" placeholder="Paracetamol 500mg&#10;Atorvastatin 20mg&#10;Prednisolone 10mg"></textarea>
    </label>

    <div style="display:flex;gap:.5rem;margin-top:.75rem;flex-wrap:wrap">
      <button type="button" class="mc-btn mc-btn-soft mc-btn-sm" onclick="fillMismatchExample()">Sample Test</button>
      <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" style="flex:1" onclick="auditExternalRx()">
        <i class="bi bi-search"></i> Compare with Reports
      </button>
    </div>
  </div>

  <!-- Right: Audit Results -->
  <div>
    <div id="audit-empty" class="mc-panel" style="text-align:center;padding:3rem 1.5rem;color:#64748b">
      <i class="bi bi-shield-check" style="font-size:2.4rem;color:#94a3b8"></i>
      <h3 style="margin:10px 0 6px;color:#0f172a">Ready to compare</h3>
      <p style="margin:0 auto;max-width:440px;font-size:.92rem">Select one of your prescriptions or scan/enter medicines on the left. We will compare every medicine's task against your lab reports and history.</p>
    </div>

    <div id="audit-loading" class="mc-panel" style="display:none;text-align:center;padding:2.5rem">
      <div class="spinner-border text-primary" role="status"></div>
      <p style="margin-top:.75rem;font-weight:700;color:var(--accent)">Comparing medicines against your lab reports and medical history...</p>
    </div>

    <div id="audit-result-wrap" style="display:none">
      <!-- Warning / Aligned Banner -->
      <div id="audit-banner" class="mc-alert" style="margin-bottom:1.1rem"></div>

      <!-- Comparison Table -->
      <div class="mc-panel">
        <div class="mc-panel-h">
          <h2>Medicine vs Report &amp; History Comparison</h2>
          <div class="lang-toggle" role="group" aria-label="Language toggle">
            <button type="button" class="active" data-lang="both" onclick="setAuditLang('both', this)">Both</button>
            <button type="button" data-lang="bn" onclick="setAuditLang('bn', this)">বাংলা</button>
            <button type="button" data-lang="en" onclick="setAuditLang('en', this)">English</button>
          </div>
        </div>
        <div style="overflow-x:auto">
          <table class="lab-table">
            <thead>
              <tr>
                <th>Medicine</th>
                <th>Medicine Task</th>
                <th>Your Report / History</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody id="audit-table-body"></tbody>
          </table>
        </div>
      </div>

      <!-- Bottom Out-of-Need Bilingual Auto-Convert Card -->
      <div class="mc-panel" id="audit-bilingual-card" style="border-left:4px solid #0f766e">
        <div class="mc-panel-h">
          <h2>Out-of-Need Medicines &amp; Summary</h2>
          <span class="lab-status info" id="audit-lang-badge">Auto-converted: বাংলা + English</span>
        </div>

        <div id="out-of-need-chips" style="margin-bottom:.85rem"></div>

        <div id="exp-bn-box" style="padding:1rem;background:#f0fdfa;border:1px solid #ccfbf1;border-radius:12px;margin-bottom:.85rem">
          <strong style="display:block;color:#0f766e;margin-bottom:4px">বাংলা ব্যাখ্যা</strong>
          <div id="exp-bn-text" style="font-size:.94rem;line-height:1.65;color:#0f172a"></div>
        </div>

        <div id="exp-en-box" style="padding:1rem;background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px">
          <strong style="display:block;color:#0f172a;margin-bottom:4px">English Explanation</strong>
          <div id="exp-en-text" style="font-size:.92rem;line-height:1.6;color:#334155"></div>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
let currentAuditData = null;
let currentLang = 'both';

function setAuditLang(lang, btn) {
  currentLang = lang;
  document.querySelectorAll('.lang-toggle button').forEach(b => b.classList.remove('active'));
  if (btn) btn.classList.add('active');

  const bnBox = document.getElementById('exp-bn-box');
  const enBox = document.getElementById('exp-en-box');
  const badge = document.getElementById('audit-lang-badge');

  if (lang === 'bn') {
    bnBox.style.display = 'block';
    enBox.style.display = 'none';
    badge.textContent = 'বাংলা';
  } else if (lang === 'en') {
    bnBox.style.display = 'none';
    enBox.style.display = 'block';
    badge.textContent = 'English';
  } else {
    bnBox.style.display = 'block';
    enBox.style.display = 'block';
    badge.textContent = 'বাংলা + English';
  }
  if (currentAuditData) renderComparisonRows(currentAuditData.comparisons || []);
}

function fillMismatchExample() {
  document.getElementById('ext-diagnosis').value = 'Acute Viral Fever';
  document.getElementById('ext-meds').value =
    'Paracetamol 500mg\nAtorvastatin 20mg\nAmoxicillin 500mg\nPrednisolone 10mg';
}

async function ocrExternalRx(e) {
  const file = e.target.files && e.target.files[0];
  if (!file) return;
  const statusEl = document.getElementById('audit-ocr-status');
  statusEl.textContent = 'Reading handwritten prescription...';

  try {
    const dataUrl = await new Promise((resolve, reject) => {
      const r = new FileReader();
      r.onload = () => resolve(r.result);
      r.onerror = reject;
      r.readAsDataURL(file);
    });

    // Resize image for fast Vision upload
    const compressed = await new Promise((resolve) => {
      const img = new Image();
      img.onload = () => {
        let w = img.width, h = img.height;
        if (w > 1400) { h = Math.round((h * 1400) / w); w = 1400; }
        const c = document.createElement('canvas');
        c.width = w; c.height = h;
        c.getContext('2d').drawImage(img, 0, 0, w, h);
        resolve(c.toDataURL('image/jpeg', 0.86));
      };
      img.onerror = () => resolve(dataUrl);
      img.src = dataUrl;
    });

    const vRes = await fetch('<?= APP_URL ?>/api/scan-prescription.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ image_base64: compressed })
    });
    const vData = vRes.ok ? await vRes.json().catch(() => null) : null;
    if (vData && vData.success && vData.prescription && Array.isArray(vData.prescription.medicines) && vData.prescription.medicines.length > 0) {
      const rx = vData.prescription;
      document.getElementById('ext-diagnosis').value = rx.diagnosis || '';
      document.getElementById('ext-meds').value = rx.medicines.map(m => `${m.name} ${m.strength || ''}`.trim()).join('\n');
      statusEl.textContent = 'Prescription scanned! Click "Compare with Reports" below.';
      return;
    }

    // Fallback to Tesseract OCR
    const res = await Tesseract.recognize(compressed, 'eng');
    const txt = (res && res.data && res.data.text) ? res.data.text.trim() : '';
    if (!txt) {
      statusEl.textContent = 'Could not read text clearly. Please enter medicines below.';
      return;
    }
    const sRes = await fetch('<?= APP_URL ?>/api/scan-prescription.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ ocr_text: txt })
    });
    const sData = await sRes.json();
    if (sData.success && sData.prescription) {
      const rx = sData.prescription;
      document.getElementById('ext-diagnosis').value = rx.diagnosis || '';
      document.getElementById('ext-meds').value = (rx.medicines || []).map(m => `${m.name} ${m.strength || ''}`.trim()).join('\n');
      statusEl.textContent = 'Prescription scanned! Click "Compare with Reports" below.';
    }
  } catch (err) {
    statusEl.textContent = 'Scan error: ' + err.message;
  }
}

async function auditSavedRx() {
  const rxId = parseInt(document.getElementById('audit-rx-select').value || '0', 10);
  if (!rxId) {
    alert('Please select a prescription first.');
    return;
  }
  await runAudit({ prescription_id: rxId });
}

async function auditExternalRx() {
  const diag = document.getElementById('ext-diagnosis').value.trim();
  const lines = document.getElementById('ext-meds').value.split(/\r?\n/).map(l => l.trim()).filter(Boolean);
  if (lines.length === 0) {
    alert('Please enter or scan at least one medicine.');
    return;
  }
  const medicines = lines.map(l => ({ name: l }));
  await runAudit({ diagnosis: diag, medicines });
}

async function runAudit(payload) {
  document.getElementById('audit-empty').style.display = 'none';
  document.getElementById('audit-result-wrap').style.display = 'none';
  document.getElementById('audit-loading').style.display = 'block';

  try {
    const res = await fetch('<?= APP_URL ?>/api/patient/audit-prescription.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify(payload)
    });
    const data = await res.json();
    document.getElementById('audit-loading').style.display = 'none';

    if (!data.success) {
      alert(data.message || 'Analysis failed.');
      document.getElementById('audit-empty').style.display = 'block';
      return;
    }

    currentAuditData = data;
    renderAuditResult(data);
  } catch (err) {
    document.getElementById('audit-loading').style.display = 'none';
    document.getElementById('audit-empty').style.display = 'block';
    alert('Network error: ' + err.message);
  }
}

function renderAuditResult(data) {
  document.getElementById('audit-result-wrap').style.display = 'block';

  const banner = document.getElementById('audit-banner');
  if (data.has_warning) {
    banner.className = 'mc-alert mc-alert-danger';
    banner.innerHTML = `<i class="bi bi-exclamation-triangle-fill"></i> <div><strong>${esc(data.warning_headline_en || 'Warning: Mismatch detected')}</strong><div style="font-size:.88rem;margin-top:2px">${esc(data.warning_headline_bn || '')}</div></div>`;
  } else if (data.overall_verdict === 'NOT_CHECKED') {
    banner.className = 'mc-alert mc-alert-warn';
    banner.innerHTML = `<i class="bi bi-info-circle-fill"></i> <div><strong>${esc(data.warning_headline_en)}</strong><div style="font-size:.88rem;margin-top:2px">${esc(data.warning_headline_bn || '')}</div></div>`;
  } else {
    banner.className = 'mc-alert mc-alert-ok';
    banner.innerHTML = `<i class="bi bi-check-circle-fill"></i> <div><strong>${esc(data.warning_headline_en || 'Prescription matches your reports')}</strong><div style="font-size:.88rem;margin-top:2px">${esc(data.warning_headline_bn || '')}</div></div>`;
  }

  renderComparisonRows(data.comparisons || []);

  const outWrap = document.getElementById('out-of-need-chips');
  const outList = Array.isArray(data.out_of_need_medicines) ? data.out_of_need_medicines : [];
  if (data.overall_verdict === 'NOT_CHECKED' && outList.length === 0) {
    outWrap.innerHTML = '';
  } else if (outList.length > 0) {
    outWrap.innerHTML = `<div style="font-size:.82rem;font-weight:700;color:#b42318;margin-bottom:4px">Medicines flagged as potentially out of need:</div>` +
      outList.map(m => `<span class="out-chip"><i class="bi bi-exclamation-circle-fill"></i> ${esc(m)}</span>`).join('');
  } else {
    outWrap.innerHTML = `<span class="lab-status ok"><i class="bi bi-check-lg"></i> No out-of-need medicines detected</span>`;
  }

  document.getElementById('exp-bn-text').textContent = data.explanation_bn || '';
  document.getElementById('exp-en-text').textContent = data.explanation_en || '';
}

function renderComparisonRows(rows) {
  const tbody = document.getElementById('audit-table-body');
  tbody.innerHTML = rows.map(r => {
    const st = (r.match_status || 'MATCHED').toUpperCase();
    const cls = st === 'WARNING' ? 'danger' : (st === 'MATCHED' ? 'ok' : 'warn');
    const lbl = st === 'OUT_OF_NEED' ? 'Out of need' : (st === 'WARNING' ? 'Warning' : (st === 'MATCHED' ? 'Matched' : 'Not compared'));

    let taskHtml = '';
    if (currentLang === 'bn') taskHtml = esc(r.medicine_task_bn || r.medicine_task_en);
    else if (currentLang === 'en') taskHtml = esc(r.medicine_task_en || r.medicine_task_bn);
    else taskHtml = `<div>${esc(r.medicine_task_en)}</div><div style="font-size:.8rem;color:#0f766e">${esc(r.medicine_task_bn)}</div>`;

    let noteHtml = '';
    if (currentLang === 'bn') noteHtml = esc(r.note_bn || r.note_en);
    else if (currentLang === 'en') noteHtml = esc(r.note_en || r.note_bn);
    else noteHtml = `${esc(r.note_bn)} <span style="color:#64748b">(${esc(r.note_en)})</span>`;

    return `
      <tr>
        <td><strong>${esc(r.medicine)}</strong></td>
        <td>${taskHtml}</td>
        <td>
          <div style="font-weight:600;color:#0f172a">${esc(r.report_history_evidence || '—')}</div>
          <div style="font-size:.8rem;color:#64748b;margin-top:2px">${noteHtml}</div>
        </td>
        <td><span class="lab-status ${cls}">${lbl}</span></td>
      </tr>
    `;
  }).join('');
}

function esc(s) {
  return String(s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
}

document.addEventListener('DOMContentLoaded', () => {
  <?php if ($preselectRxId > 0): ?>
    auditSavedRx();
  <?php else: ?>
    try {
      const saved = sessionStorage.getItem('medcore_last_scanned_rx');
      if (saved) {
        const rx = JSON.parse(saved);
        if (rx && Array.isArray(rx.medicines) && rx.medicines.length > 0) {
          document.getElementById('ext-diagnosis').value = rx.diagnosis || '';
          document.getElementById('ext-meds').value = rx.medicines.map(m => `${m.name} ${m.strength || ''}`.trim()).join('\n');
        }
      }
    } catch (e) {}
  <?php endif; ?>
});
</script>

<?php require __DIR__ . '/../app/views/layout/portal_shell_end.php'; ?>
