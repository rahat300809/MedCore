<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';

initSession();
$portalParam = strtolower(trim((string)($_GET['portal'] ?? '')));
$isPatient = isset($_SESSION['role']) && $_SESSION['role'] === 'PATIENT';
$isolatedPortal = ($portalParam === 'patient' || $isPatient) ? 'patient' : null;

$pageTitle = 'Scan Prescription & Export Soft PDF — MedCore';
$pageDescription = 'Scan any handwritten or printed doctor prescription, organize medicines and schedules clearly, and download a clean soft PDF.';
$bodyClass = 'mc-public';
require __DIR__ . '/../app/views/layout/head.php';
require __DIR__ . '/../app/views/layout/public_header.php';
?>
<script src="https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js" defer></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js" defer></script>

<style>
  .rx-scan-hero {
    background: linear-gradient(135deg, #ffffff 0%, #f0fdfa 55%, #eff6ff 100%);
    border-bottom: 1px solid #e2e8f0;
    padding: 44px 0 38px;
  }
  .rx-scan-hero h1 {
    font-family: 'Plus Jakarta Sans', 'Hind Siliguri', sans-serif;
    font-size: clamp(1.75rem, 3.4vw, 2.55rem);
    font-weight: 800;
    letter-spacing: -0.025em;
    color: #0f172a;
    margin: 0 0 10px;
  }
  .rx-scan-hero p {
    color: #475569;
    font-size: 1.02rem;
    max-width: 660px;
    margin: 0;
    line-height: 1.6;
  }
  .rx-scan-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 24px;
    margin-top: 28px;
  }
  @media (min-width: 960px) {
    .rx-scan-grid { grid-template-columns: 420px 1fr; align-items: start; }
  }
  .rx-dropzone {
    display: block;
    width: 100%;
    box-sizing: border-box;
    border: 2px dashed #cbd5e1;
    border-radius: 16px;
    background: #f8fafc;
    padding: 24px 18px;
    text-align: center;
    cursor: pointer;
    transition: border-color 0.2s ease, background-color 0.2s ease;
  }
  .rx-dropzone:hover { border-color: #0f766e; background: #f0fdfa; }
  .rx-preview-img {
    max-width: 100%;
    max-height: 260px;
    border-radius: 12px;
    border: 1px solid #e2e8f0;
    margin-top: 12px;
    display: none;
    object-fit: contain;
  }
  .rx-progress-wrap {
    display: none;
    margin-top: 12px;
    background: #f1f5f9;
    border-radius: 999px;
    height: 8px;
    overflow: hidden;
  }
  .rx-progress-bar {
    height: 100%;
    width: 0%;
    background: #0f766e;
    transition: width 0.2s ease;
  }
  /* Soft PDF Sheet */
  .soft-rx-sheet {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 16px;
    padding: 28px;
    box-shadow: 0 12px 32px -12px rgba(15, 23, 42, 0.1);
  }
  .soft-rx-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 16px;
    flex-wrap: wrap;
    padding-bottom: 16px;
    border-bottom: 2px solid #0f766e;
    margin-bottom: 18px;
  }
  .soft-rx-meta {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
    gap: 10px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    padding: 12px 14px;
    margin-bottom: 18px;
    font-size: 0.88rem;
  }
  .soft-rx-meta strong { display: block; color: #0f172a; margin-top: 2px; }
  .soft-rx-meta span { font-size: 0.75rem; color: #64748b; font-weight: 600; }
  @media print {
    .mc-nav, .mc-footer, .rx-scan-hero, .rx-left-col, .no-print { display: none !important; }
    .rx-scan-grid { grid-template-columns: 1fr; margin: 0; }
    .soft-rx-sheet { border: 0; box-shadow: none; padding: 0; }
  }
</style>

<section class="rx-scan-hero">
  <div class="mc-wrap">
    <h1>Scan Prescription &amp; Export Soft PDF</h1>
    <p>হাতে লেখা বা প্রিন্টেড প্রেসক্রিপশনের ছবি আপলোড বা ক্যামেরায় স্ক্যান করুন। অস্পষ্ট লেখা পরিষ্কার করে সাজানো ডিজিটাল প্রেসক্রিপশন ও ডাউনলোডযোগ্য Soft PDF তৈরি হবে।</p>
  </div>
</section>

<section class="mc-section" style="padding-top:16px">
  <div class="mc-wrap">
    <div class="rx-scan-grid">

      <!-- Left: Upload / Camera / Text Input -->
      <div class="mc-panel rx-left-col">
        <div class="mc-panel-h">
          <h2>1. Upload or capture</h2>
          <button type="button" class="mc-btn mc-btn-soft mc-btn-sm" onclick="loadSampleRx()">Sample Rx</button>
        </div>

        <label class="rx-dropzone" for="rx-file-input">
          <i class="bi bi-file-earmark-medical" style="font-size:2rem;color:#0f766e"></i>
          <div style="font-weight:700;color:#0f172a;margin-top:8px">Choose prescription photo</div>
          <div style="font-size:0.82rem;color:#64748b;margin-top:2px">JPG, PNG, or WebP from phone or desktop</div>
          <input type="file" id="rx-file-input" accept="image/*" style="display:none" onchange="handleRxImage(event)">
        </label>

        <div style="display:flex;gap:8px;margin-top:10px;flex-wrap:wrap">
          <button type="button" class="mc-btn mc-btn-secondary mc-btn-sm" style="flex:1" onclick="toggleCamera()">
            <i class="bi bi-camera-fill"></i> <span id="cam-btn-lbl">Open camera</span>
          </button>
          <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" style="flex:1;display:none" id="btn-snap" onclick="captureFromCamera()">
            <i class="bi bi-aperture"></i> Capture photo
          </button>
        </div>

        <video id="rx-camera-video" autoplay playsinline style="display:none;width:100%;border-radius:12px;margin-top:10px;border:1px solid #cbd5e1"></video>
        <img id="rx-preview" class="rx-preview-img" alt="Prescription preview">

        <div class="rx-progress-wrap" id="ocr-progress-wrap">
          <div class="rx-progress-bar" id="ocr-progress-bar"></div>
        </div>
        <div id="ocr-status-text" style="font-size:0.82rem;color:#0f766e;font-weight:600;margin-top:6px"></div>

        <label class="mc-field" style="margin-top:14px">
          <span>Extracted or pasted prescription text</span>
          <textarea id="rx-raw-text" rows="6" style="width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:10px;font-family:inherit;font-size:0.88rem" placeholder="Upload a photo above, or paste prescription lines here (e.g. Tab Napa Extra 500mg 1+0+1 5 days)..."></textarea>
        </label>

        <button type="button" class="mc-btn mc-btn-primary mc-btn-block" id="btn-organize" style="margin-top:12px" onclick="organizePrescription()">
          <i class="bi bi-list-check"></i> Organize Prescription
        </button>
      </div>

      <!-- Right: Organized Digital Prescription & Soft PDF -->
      <div>
        <div class="no-print" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
          <div style="font-weight:700;color:#0f172a;font-size:1.05rem">2. Organized Digital Prescription</div>
          <div style="display:flex;gap:8px;flex-wrap:wrap">
            <button type="button" class="mc-btn mc-btn-secondary mc-btn-sm" onclick="window.print()">
              <i class="bi bi-printer"></i> Print
            </button>
            <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" id="btn-download-pdf" onclick="downloadSoftPdf()" disabled>
              <i class="bi bi-file-earmark-pdf-fill"></i> Download Soft PDF
            </button>
            <a href="<?= APP_URL ?>/patient/prescription-audit.php" class="mc-btn mc-btn-soft mc-btn-sm">
              <i class="bi bi-shield-check"></i> Audit vs Reports
            </a>
          </div>
        </div>

        <div id="soft-rx-empty" class="mc-panel" style="text-align:center;padding:3rem 1.5rem;color:#64748b">
          <i class="bi bi-file-earmark-text" style="font-size:2.5rem;color:#94a3b8"></i>
          <h3 style="margin:10px 0 6px;color:#0f172a">Ready to organize</h3>
          <p style="margin:0 auto;max-width:420px;font-size:0.92rem">Upload a prescription image or click <strong>Sample Rx</strong> on the left to generate a clean, printable Soft PDF.</p>
        </div>

        <div id="soft-rx-sheet" class="soft-rx-sheet" style="display:none">
          <div class="soft-rx-head">
            <div>
              <div style="font-family:'Plus Jakarta Sans',sans-serif;font-weight:800;font-size:1.25rem;color:#0f766e" id="pdf-clinic">Medical Consultation Chamber</div>
              <div style="font-size:0.95rem;font-weight:700;color:#0f172a;margin-top:2px" id="pdf-doctor">Registered Physician</div>
            </div>
            <div style="text-align:right;font-size:0.85rem;color:#64748b">
              <div>Date: <strong style="color:#0f172a" id="pdf-date"></strong></div>
              <div>Ref: <span class="mc-mono" id="pdf-ref"></span></div>
            </div>
          </div>

          <div class="soft-rx-meta">
            <div><span>Patient</span><strong id="pdf-patient">Patient</strong></div>
            <div><span>Age / Gender</span><strong id="pdf-age-gender">Not specified</strong></div>
            <div><span>Vitals</span><strong id="pdf-vitals">Not recorded</strong></div>
            <div><span>Diagnosis</span><strong id="pdf-diagnosis">General Evaluation</strong></div>
          </div>

          <div style="margin-bottom:16px">
            <h3 style="font-size:0.95rem;font-weight:800;color:#0f172a;margin:0 0 8px">Prescribed Medicines (Rx)</h3>
            <div style="overflow-x:auto">
              <table class="lab-table" id="pdf-meds-table">
                <thead>
                  <tr>
                    <th>#</th>
                    <th>Medicine</th>
                    <th>Form &amp; Strength</th>
                    <th>Schedule</th>
                    <th>Duration</th>
                    <th>Instructions</th>
                  </tr>
                </thead>
                <tbody id="pdf-meds-body"></tbody>
              </table>
            </div>
          </div>

          <div id="pdf-tests-wrap" style="display:none;margin-bottom:14px;padding:10px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px">
            <strong style="font-size:0.85rem;color:#0f172a;display:block;margin-bottom:4px">Ordered Lab Tests</strong>
            <div id="pdf-tests-list" style="font-size:0.88rem;color:#334155"></div>
          </div>

          <div style="padding:12px 14px;background:#f0fdfa;border:1px solid #ccfbf1;border-radius:10px;font-size:0.88rem;color:#115e59">
            <strong style="display:block;margin-bottom:3px">Clinical Advice &amp; Follow-up</strong>
            <div id="pdf-advice"></div>
            <div style="margin-top:4px;font-weight:700" id="pdf-followup"></div>
          </div>

          <div style="margin-top:16px;padding-top:10px;border-top:1px solid #f1f5f9;font-size:0.76rem;color:#64748b;display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px">
            <span>Digitized via MedCore Prescription Organizer</span>
            <span>Verify dosages against original physician copy</span>
          </div>
        </div>
      </div>

    </div>
  </div>
</section>

<script>
let camStream = null;
let lastStructuredRx = null;

function loadSampleRx() {
  document.getElementById('rx-raw-text').value =
`Dr. Farhana Rahman (MBBS, FCPS Medicine)
ABC General Hospital, Dhaka
Date: <?= date('Y-m-d') ?>
Patient: Rahat Mahamud | 34 yrs / Male
BP: 138/88 mmHg | Pulse: 84 bpm
Dx: Acute Upper Respiratory Infection & Mild Dyslipidemia

Rx:
1. Tab Napa Extra 500mg - 1+0+1 for 5 days (After meal for fever)
2. Cap Sergel 20mg - 1+0+0 for 14 days (Before breakfast)
3. Tab Fexo 120mg - 0+0+1 for 7 days (At night)
4. Tab Atova 10mg - 0+0+1 for 30 days (At night)

Tests: CBC, Lipid Profile
Advice: Drink warm water, avoid cold drinks. Follow up after 7 days.`;
  organizePrescription();
}

async function toggleCamera() {
  const video = document.getElementById('rx-camera-video');
  const snapBtn = document.getElementById('btn-snap');
  const lbl = document.getElementById('cam-btn-lbl');

  if (camStream) {
    camStream.getTracks().forEach(t => t.stop());
    camStream = null;
    video.style.display = 'none';
    snapBtn.style.display = 'none';
    lbl.textContent = 'Open camera';
    return;
  }
  if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
    alert('Camera access requires HTTPS or a modern browser.');
    return;
  }
  try {
    camStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
    video.srcObject = camStream;
    video.style.display = 'block';
    snapBtn.style.display = 'inline-flex';
    lbl.textContent = 'Close camera';
  } catch (err) {
    alert('Could not open camera: ' + err.message);
  }
}

function captureFromCamera() {
  const video = document.getElementById('rx-camera-video');
  const canvas = document.createElement('canvas');
  canvas.width = video.videoWidth || 1024;
  canvas.height = video.videoHeight || 768;
  canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
  const dataUrl = canvas.toDataURL('image/png');
  toggleCamera();
  runOcrOnSource(dataUrl);
}

function handleRxImage(e) {
  const file = e.target.files && e.target.files[0];
  if (!file) return;
  const reader = new FileReader();
  reader.onload = () => runOcrOnSource(reader.result);
  reader.readAsDataURL(file);
}

function compressImageDataUrl(src, maxWidth = 1400) {
  return new Promise((resolve) => {
    const img = new Image();
    img.onload = () => {
      let w = img.width, h = img.height;
      if (w > maxWidth) {
        h = Math.round((h * maxWidth) / w);
        w = maxWidth;
      }
      const canvas = document.createElement('canvas');
      canvas.width = w;
      canvas.height = h;
      canvas.getContext('2d').drawImage(img, 0, 0, w, h);
      resolve(canvas.toDataURL('image/jpeg', 0.86));
    };
    img.onerror = () => resolve(src);
    img.src = src;
  });
}

async function runOcrOnSource(imgSrc) {
  const preview = document.getElementById('rx-preview');
  const progWrap = document.getElementById('ocr-progress-wrap');
  const progBar = document.getElementById('ocr-progress-bar');
  const statusEl = document.getElementById('ocr-status-text');

  preview.src = imgSrc;
  preview.style.display = 'block';
  progWrap.style.display = 'block';
  progBar.style.width = '25%';
  statusEl.textContent = 'Reading handwritten & printed prescription...';

  try {
    const compressed = await compressImageDataUrl(imgSrc);
    progBar.style.width = '55%';

    // 1. Try Vision AI first (handles doctor handwriting accurately)
    const vRes = await fetch('<?= APP_URL ?>/api/scan-prescription.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ image_base64: compressed })
    });
    const vData = vRes.ok ? await vRes.json().catch(() => null) : null;

    if (vData && vData.success && vData.prescription && Array.isArray(vData.prescription.medicines) && vData.prescription.medicines.length > 0) {
      progBar.style.width = '100%';
      if (vData.extracted_text || vData.prescription.extracted_text) {
        document.getElementById('rx-raw-text').value = vData.extracted_text || vData.prescription.extracted_text;
      }
      renderSoftRx(vData.prescription);
      statusEl.textContent = 'Handwriting & medicines scanned. Soft PDF is ready.';
      return;
    }

    // 2. Fallback to browser Tesseract OCR if Vision was unavailable
    if (!window.Tesseract) {
      throw new Error((vData && vData.message) || 'Could not read image.');
    }
    statusEl.textContent = 'Running fallback OCR scan...';
    const result = await Tesseract.recognize(compressed, 'eng', {
      logger: m => {
        if (m.status === 'recognizing text' && typeof m.progress === 'number') {
          const pct = Math.max(60, Math.round(60 + m.progress * 35));
          progBar.style.width = pct + '%';
          statusEl.textContent = `Scanning text (${pct}%)...`;
        }
      }
    });
    const text = (result && result.data && result.data.text) ? result.data.text.trim() : '';
    progBar.style.width = '100%';
    if (!text) {
      statusEl.textContent = 'Could not detect clear text. You can type or edit manually below.';
      return;
    }
    document.getElementById('rx-raw-text').value = text;
    statusEl.textContent = 'Text extracted. Organizing prescription...';
    await organizePrescription();
  } catch (err) {
    statusEl.textContent = 'Scan note: ' + err.message;
  }
}

async function organizePrescription() {
  const raw = document.getElementById('rx-raw-text').value.trim();
  const btn = document.getElementById('btn-organize');
  const statusEl = document.getElementById('ocr-status-text');
  if (!raw) {
    alert('Please upload a prescription photo, paste text, or click Sample Rx.');
    return;
  }

  btn.disabled = true;
  btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Organizing...';

  try {
    const res = await fetch('<?= APP_URL ?>/api/scan-prescription.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ ocr_text: raw })
    });
    const data = await res.json();
    if (!data.success || !data.prescription) {
      throw new Error(data.message || 'Could not organize prescription.');
    }
    renderSoftRx(data.prescription);
    statusEl.textContent = 'Digital prescription ready for Soft PDF download.';
  } catch (err) {
    alert(err.message);
  } finally {
    btn.disabled = false;
    btn.innerHTML = '<i class="bi bi-list-check"></i> Organize Prescription';
  }
}

function renderSoftRx(rx) {
  lastStructuredRx = rx;
  try {
    sessionStorage.setItem('medcore_last_scanned_rx', JSON.stringify(rx));
  } catch (e) {}

  document.getElementById('soft-rx-empty').style.display = 'none';
  document.getElementById('soft-rx-sheet').style.display = 'block';
  document.getElementById('btn-download-pdf').disabled = false;

  document.getElementById('pdf-clinic').textContent = rx.clinic_name || 'Medical Consultation Chamber';
  document.getElementById('pdf-doctor').textContent = rx.doctor_name || 'Registered Physician';
  document.getElementById('pdf-date').textContent = rx.visit_date || '<?= date('Y-m-d') ?>';
  document.getElementById('pdf-ref').textContent = 'RX-' + Math.floor(100000 + Math.random() * 900000);
  document.getElementById('pdf-patient').textContent = rx.patient_name || 'Patient';
  document.getElementById('pdf-age-gender').textContent = rx.patient_age_gender || 'Not specified';
  document.getElementById('pdf-vitals').textContent = rx.vitals || 'Not recorded';
  document.getElementById('pdf-diagnosis').textContent = rx.diagnosis || 'General Evaluation';

  const tbody = document.getElementById('pdf-meds-body');
  const meds = Array.isArray(rx.medicines) ? rx.medicines : [];
  tbody.innerHTML = meds.map((m, idx) => `
    <tr>
      <td>${idx + 1}</td>
      <td><strong>${esc(m.name)}</strong></td>
      <td>${esc(m.form || 'Tablet')} ${esc(m.strength || '')}</td>
      <td class="mc-mono">${esc(m.frequency || '1+0+1')}</td>
      <td>${esc(m.duration || '7 days')}</td>
      <td>${esc(m.instructions || 'As advised')}</td>
    </tr>
  `).join('');

  const testsWrap = document.getElementById('pdf-tests-wrap');
  const testsList = document.getElementById('pdf-tests-list');
  if (Array.isArray(rx.lab_tests) && rx.lab_tests.length > 0) {
    testsWrap.style.display = 'block';
    testsList.textContent = rx.lab_tests.join(' · ');
  } else {
    testsWrap.style.display = 'none';
  }

  document.getElementById('pdf-advice').textContent = rx.advice || 'Follow prescribed schedule.';
  document.getElementById('pdf-followup').textContent = rx.follow_up ? ('Follow-up: ' + rx.follow_up) : '';
}

function downloadSoftPdf() {
  const el = document.getElementById('soft-rx-sheet');
  if (!el || el.style.display === 'none') return;
  if (window.html2pdf) {
    const filename = 'MedCore_Prescription_' + new Date().toISOString().slice(0, 10) + '.pdf';
    html2pdf().set({
      margin: 10,
      filename: filename,
      image: { type: 'jpeg', quality: 0.98 },
      html2canvas: { scale: 2, useCORS: true },
      jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' }
    }).from(el).save();
  } else {
    window.print();
  }
}

function esc(s) {
  return String(s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
}
</script>

<?php require __DIR__ . '/../app/views/layout/public_footer.php'; ?>
