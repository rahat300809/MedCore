<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/views/media.php';
initSession();

if (isset($_SESSION['role'])) {
    $portals = [
        'PATIENT' => APP_URL . '/patient/dashboard.php',
        'DOCTOR' => APP_URL . '/doctor/dashboard.php',
        'HOSPITAL_ADMIN' => APP_URL . '/hospital/dashboard.php',
        'SYSTEM_ADMIN' => APP_URL . '/admin/dashboard.php',
        'LABORATORY' => APP_URL . '/lab/dashboard.php',
    ];
    if (isset($portals[$_SESSION['role']])) {
        $target = $portals[$_SESSION['role']];
        if (!empty($_GET['chat']) && $_SESSION['role'] === 'PATIENT') {
            $target .= '?chat=' . urlencode((string)$_GET['chat']);
        }
        header('Location: ' . $target);
        exit;
    }
}

$pageTitle = 'MedCore — One Record. Every Care. For Bangladesh.';
$pageDescription = 'Consent-protected national EHR for Bangladesh — Code Blue ACLS scribe, Sidekick patient advocate, OTP unlock.';
$includeChatbot = true;
$bodyClass = 'mc-public mc-intl';
require __DIR__ . '/../app/views/layout/head.php';
require __DIR__ . '/../app/views/layout/public_header.php';
?>

<section class="mc-stage" aria-label="MedCore">
  <div class="mc-stage-media" aria-hidden="true">
    <img src="<?= MC_IMG_HOME ?>" alt="">
  </div>
  <div class="mc-stage-veil" aria-hidden="true"></div>
  <div class="mc-wrap mc-stage-copy">
    <div class="mc-stage-split">
      <div>
        <p class="mc-brand-hero">Med<span>Core</span></p>
        <h1>One record. Every care.<br>For Bangladesh.</h1>
        <p class="mc-stage-lede">সব হাসপাতাল, চেম্বার ও ল্যাবের স্বাস্থ্য রেকর্ড এক নিরাপদ প্রোফাইলে — OTP সম্মতি, প্রেসক্রিপশন স্ক্যানার ও Code Blue ডকুমেন্টেশন।</p>
        <div class="mc-stage-cta">
          <a class="mc-btn mc-btn-primary mc-btn-lg" href="<?= APP_URL ?>/scan-prescription.php"><i class="bi bi-camera"></i> Scan prescription</a>
          <a class="mc-btn mc-btn-ghost-light mc-btn-lg" href="<?= APP_URL ?>/book-doctor.php"><i class="bi bi-calendar2-check"></i> Book doctor</a>
          <a class="mc-btn mc-btn-ghost-light mc-btn-lg" href="<?= APP_URL ?>/role-selection.php">Open portals</a>
        </div>
        <p class="mc-stage-lede" style="margin-top:1.1rem;font-size:.88rem;opacity:.88">
          Direct portals: <a href="<?= APP_URL ?>/patient" style="color:#99f6e4;font-weight:700">/patient</a>
          · <a href="<?= APP_URL ?>/doctor" style="color:#99f6e4;font-weight:700">/doctor</a>
          · <a href="<?= APP_URL ?>/hospital" style="color:#99f6e4;font-weight:700">/hospital</a>
          · <a href="<?= APP_URL ?>/lab" style="color:#99f6e4;font-weight:700">/lab</a>
          · <a href="<?= APP_URL ?>/admin" style="color:#99f6e4;font-weight:700">/admin</a>
        </p>
      </div>

      <!-- 3D Floating Clinical Passport Snapshot -->
      <div class="mc-hero-3d-wrap" aria-hidden="true">
        <div class="mc-hero-3d-card">
          <div style="display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid #e2e8f0;padding-bottom:.75rem">
            <div>
              <div style="font-size:.72rem;font-weight:700;color:#0f766e">Unified Citizen Health Record</div>
              <strong style="font-size:1.08rem;color:#0f172a">Rahat Mahamud</strong>
            </div>
            <span class="mc-mono" style="background:#f0fdfa;border:1px solid #99f6e4;color:#0f766e;padding:3px 9px;border-radius:8px;font-size:.78rem;font-weight:700">PT-000001</span>
          </div>
          <div class="mc-hero-card-row">
            <span><i class="bi bi-shield-check" style="color:#0f766e"></i> Consent Session</span>
            <strong style="color:#059669">30-min OTP Active</strong>
          </div>
          <div class="mc-hero-card-row" style="background:#fef2f2;border-color:#fecaca">
            <span style="color:#991b1b"><i class="bi bi-exclamation-triangle-fill"></i> Allergy Alert</span>
            <strong style="color:#b42318">Penicillin (Severe)</strong>
          </div>
          <div class="mc-hero-card-row">
            <span><i class="bi bi-eyedropper" style="color:#0284c7"></i> Lab Token</span>
            <strong class="mc-mono" style="color:#0284c7">LT-94A2K · Synced</strong>
          </div>
          <div class="mc-hero-card-row">
            <span><i class="bi bi-file-earmark-medical" style="color:#0f766e"></i> Rx Organizer</span>
            <strong>Soft PDF Ready</strong>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>

<section class="mc-section mc-paths">
  <div class="mc-wrap">
    <div class="mc-section-head mc-reveal">
      <h2>Care pathways</h2>
      <p>International-grade portals — role-separated, record-unified.</p>
    </div>
    <div class="mc-path-row mc-reveal">
      <a class="mc-path" href="<?= APP_URL ?>/patient">
        <span class="mc-path-label">Patients</span>
        <strong>Citizen EHR</strong>
        <span>Prescriptions · Sidekick · ICE</span>
      </a>
      <a class="mc-path" href="<?= APP_URL ?>/doctor">
        <span class="mc-path-label">Doctors</span>
        <strong>Clinical desk</strong>
        <span>OTP EMR · Queue · Code Blue</span>
      </a>
      <a class="mc-path" href="<?= APP_URL ?>/hospital">
        <span class="mc-path-label">Hospitals</span>
        <strong>OPD &amp; ER</strong>
        <span>Reception · ACLS scribe</span>
      </a>
      <a class="mc-path" href="<?= APP_URL ?>/lab">
        <span class="mc-path-label">Labs</span>
        <strong>Diagnostics</strong>
        <span>LT tokens · EMR sync</span>
      </a>
    </div>
  </div>
</section>

<section class="mc-section mc-feature-pro" id="scan-rx" style="background:#f8fafc;border-top:1px solid #e2e8f0;border-bottom:1px solid #e2e8f0">
  <div class="mc-wrap">
    <div class="mc-pro-grid mc-reveal">
      <div class="mc-pro-copy">
        <p class="mc-pro-tag">Prescription Organizer · Soft PDF</p>
        <h2>Scan any handwritten prescription into a clean Soft PDF</h2>
        <p class="mc-pro-problem">
          <strong>সমস্যা:</strong> ডাক্তারের হাতে লেখা প্রেসক্রিপশন পড়া ও সংরক্ষণ করা কঠিন, ওষুধের নিয়ম বুঝতে ভুল হয়।
        </p>
        <ul class="mc-pro-list">
          <li>ক্যামেরা বা ছবির মাধ্যমে প্রেসক্রিপশন স্ক্যান</li>
          <li>ওষুধের নাম, মাত্রা ও সময়সূচি (`1+0+1`) পরিষ্কারভাবে সাজানো</li>
          <li>এক ক্লিকে প্রিন্ট ও ডাউনলোডযোগ্য Soft PDF</li>
          <li>পেশেন্ট পোর্টালে ল্যাব রিপোর্ট ও ইতিহাসের সাথে তুলনা</li>
        </ul>
        <div class="mc-stage-cta">
          <a class="mc-btn mc-btn-primary" href="<?= APP_URL ?>/scan-prescription.php"><i class="bi bi-camera"></i> Scan Prescription Now</a>
          <a class="mc-btn mc-btn-secondary" href="<?= APP_URL ?>/patient">Audit in Patient Portal</a>
        </div>
      </div>
      <div class="mc-pro-visual" aria-hidden="true">
        <img src="<?= MC_IMG_PATIENT ?>" alt="">
      </div>
    </div>
  </div>
</section>

<section class="mc-section mc-feature-pro" id="code-blue">
  <div class="mc-wrap">
    <div class="mc-pro-grid mc-reveal">
      <div class="mc-pro-copy">
        <p class="mc-pro-tag danger">Code Blue · ACLS</p>
        <h2>Cardiac arrest documentation, hands-free</h2>
        <p class="mc-pro-problem">
          <strong>সমস্যা:</strong> Hospital-এ cardiac arrest-এ ৮–১৫ জনের টিম কাজ করে। কে কখন কোন ওষুধ দিল, কখন CPR/Shock হলো — সব রেকর্ড করা কঠিন।
        </p>
        <ul class="mc-pro-list">
          <li>Whisper AudioToText দিয়ে রুমের অডিও → টেক্সট</li>
          <li>Groq দিয়ে টেক্সট পরিষ্কার ও intervention সাজানো</li>
          <li>Epi / Pulse check টাইমার ও ACLS রিমাইন্ডার</li>
          <li>AHA ACLS guideline অনুযায়ী run sheet</li>
        </ul>
        <div class="mc-stage-cta">
          <a class="mc-btn mc-btn-danger" href="<?= APP_URL ?>/hospital">Hospital ER</a>
          <a class="mc-btn mc-btn-secondary" href="<?= APP_URL ?>/doctor">Doctor desk</a>
        </div>
      </div>
      <div class="mc-pro-visual" aria-hidden="true">
        <img src="<?= MC_IMG_HOSPITAL ?>" alt="">
      </div>
    </div>
  </div>
</section>

<section class="mc-section mc-feature-pro mc-feature-alt" id="sidekick">
  <div class="mc-wrap">
    <div class="mc-pro-grid mc-pro-grid-rev mc-reveal">
      <div class="mc-pro-copy">
        <p class="mc-pro-tag">Sidekick · Patient advocate</p>
        <h2>Never leave the chamber confused</h2>
        <p class="mc-pro-problem">
          <strong>সমস্যা:</strong> ডাক্তারের সঙ্গে অ্যাপয়েন্টমেন্টে রোগীরা গুরুত্বপূর্ণ তথ্য ভুলে যান।
        </p>
        <ul class="mc-pro-list">
          <li>কথোপকথন শোনে (Whisper + Groq)</li>
          <li>মেডিকেল টার্ম সহজ বাংলা/ইংরেজিতে</li>
          <li>ডাক্তারকে কী জিজ্ঞেস করবেন — সাজেশন</li>
          <li>শেষে সারাংশ, next steps ও ওষুধের উদ্দেশ্য</li>
        </ul>
        <div class="mc-stage-cta">
          <a class="mc-btn mc-btn-primary" href="<?= APP_URL ?>/patient">Open Patient Portal</a>
          <a class="mc-btn mc-btn-secondary" href="<?= APP_URL ?>/book-doctor.php?portal=patient">Book a doctor</a>
        </div>
      </div>
      <div class="mc-pro-visual" aria-hidden="true">
        <img src="<?= MC_IMG_PATIENT ?>" alt="">
      </div>
    </div>
  </div>
</section>

<section class="mc-band mc-band-photo">
  <div class="mc-band-media" aria-hidden="true">
    <img src="<?= MC_IMG_DOCTOR ?>" alt="">
  </div>
  <div class="mc-wrap mc-band-copy mc-reveal">
    <h2>Consent before care</h2>
    <p>রেকর্ড খুলতে OTP · সেশন সর্বোচ্চ ৩০ মিনিট · তারপর স্বয়ংক্রিয় বন্ধ।</p>
    <a class="mc-btn mc-btn-primary" href="<?= APP_URL ?>/patient">Patient portal</a>
  </div>
</section>

<section class="mc-section mc-spec-sec">
  <div class="mc-wrap">
    <div class="mc-section-head mc-reveal">
      <h2>Find a specialty</h2>
      <p>বিভাগ বেছে সিরিয়াল বুক করুন।</p>
    </div>
    <div class="mc-spec-flow mc-reveal">
      <?php
      $specs = [
        ['Cardiology', 'হৃদরোগ'],
        ['Medicine', 'মেডিসিন'],
        ['Pediatrics', 'শিশু'],
        ['Orthopedics', 'অর্থো'],
        ['Gynecology', 'স্ত্রী ও প্রসূতি'],
        ['Neurology', 'নিউরোলজি'],
      ];
      foreach ($specs as $s): ?>
        <a href="<?= APP_URL ?>/book-doctor.php?department=<?= urlencode($s[0]) ?>"><?= htmlspecialchars($s[0]) ?> <em><?= htmlspecialchars($s[1]) ?></em></a>
      <?php endforeach; ?>
      <a class="mc-spec-all" href="<?= APP_URL ?>/book-doctor.php">All departments →</a>
    </div>
  </div>
</section>

<section class="mc-ice-stage">
  <div class="mc-wrap mc-ice-inner mc-reveal">
    <div>
      <p class="mc-brand-hero mc-brand-hero-sm">ICE</p>
      <h2>Emergency profile — no login</h2>
      <p>রক্তের গ্রুপ, অ্যালার্জি, জরুরি যোগাযোগ। ER ও অ্যাম্বুলেন্সের জন্য।</p>
    </div>
    <div class="mc-stage-cta">
      <a class="mc-btn mc-btn-danger mc-btn-lg" href="<?= APP_URL ?>/emergency.php?uid=PT-000001">Open ICE demo</a>
      <a class="mc-btn mc-btn-ghost-light mc-btn-lg" href="tel:999">Call 999</a>
    </div>
  </div>
</section>

<?php require __DIR__ . '/../app/views/layout/public_footer.php'; ?>
