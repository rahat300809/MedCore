<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/views/media.php';
initSession();

$pageTitle = 'Security & Consent — MedCore';
$pageDescription = 'Consent-first access: OTP unlock, 30-minute sessions, RBAC, CSRF, and append-only audit logging.';
require __DIR__ . '/../app/views/layout/head.php';
require __DIR__ . '/../app/views/layout/public_header.php';
?>

<section class="mc-hero-intl">
  <div class="mc-wrap">
    <div class="mc-hero-content" style="max-width:820px">
      <div class="mc-hero-badge">
        <span class="status-dot"></span>
        <span>CONSENT-FIRST · ROLE GATES · AUDITABLE ACCESS</span>
      </div>
      <h1 class="mc-hero-title">
        Privacy that matches<br>
        <span>how care actually works.</span>
      </h1>
      <p class="mc-hero-sub">
        MedCore does not claim magic crypto theatre. What we demo — and ship — is practical clinical privacy:
        patient OTP consent, 30-minute sessions, role separation, CSRF-protected forms, and an admin-visible audit trail.
        Designed for Bangladesh digital-health workflows (DGHS-aligned product model).
      </p>
      <div class="mc-hero-actions-intl">
        <a class="mc-btn mc-btn-primary mc-btn-lg" href="<?= APP_URL ?>/role-selection.php">
          <i class="bi bi-shield-lock-fill"></i> Try secure portals
        </a>
        <a class="mc-btn mc-btn-ghost-light mc-btn-lg" href="<?= APP_URL ?>/emergency.php?uid=PT-000001">
          <i class="bi bi-lightning-charge-fill"></i> ICE (public subset)
        </a>
      </div>
    </div>
  </div>
</section>

<div class="mc-trust-strip">
  <div class="mc-wrap">
    <div class="mc-trust-grid">
      <div class="mc-trust-item">
        <div class="mc-trust-icon teal"><i class="bi bi-key-fill"></i></div>
        <div class="mc-trust-label">
          <strong>OTP Consent</strong>
          <span>Patient must approve unlock</span>
        </div>
      </div>
      <div class="mc-trust-item">
        <div class="mc-trust-icon blue"><i class="bi bi-clock-history"></i></div>
        <div class="mc-trust-label">
          <strong>30-Min Time-Lock</strong>
          <span>Auto-expiring clinical sessions</span>
        </div>
      </div>
      <div class="mc-trust-item">
        <div class="mc-trust-icon emerald"><i class="bi bi-shield-check"></i></div>
        <div class="mc-trust-label">
          <strong>RBAC + CSRF</strong>
          <span>Role portals &amp; form tokens</span>
        </div>
      </div>
      <div class="mc-trust-item">
        <div class="mc-trust-icon amber"><i class="bi bi-journal-text"></i></div>
        <div class="mc-trust-label">
          <strong>Append-only Audit</strong>
          <span>Who accessed what, when</span>
        </div>
      </div>
    </div>
  </div>
</div>

<section class="mc-section">
  <div class="mc-wrap">
    <div class="mc-section-head">
      <p class="mc-kicker"><i class="bi bi-shield-shaded"></i> What we actually enforce</p>
      <h2>চারটি ব্যবহারযোগ্য নিরাপত্তা স্তম্ভ</h2>
      <p>Competition prototype honesty — judges can verify each control in the live demo.</p>
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:1.5rem;margin-top:1.5rem">
      <div class="mc-pillar-card" style="padding:1.75rem">
        <h3 style="font-size:1.2rem;margin:0 0 0.5rem">Time-bounded OTP sessions</h3>
        <p style="font-size:0.88rem;line-height:1.6;color:#64748b;margin:0">
          Doctors cannot keep permanent EMR access. Patient OTP (demo <code>1234</code>) opens a ~30-minute session, then expires.
        </p>
      </div>
      <div class="mc-pillar-card" style="padding:1.75rem">
        <h3 style="font-size:1.2rem;margin:0 0 0.5rem">Revocation &amp; portal isolation</h3>
        <p style="font-size:0.88rem;line-height:1.6;color:#64748b;margin:0">
          Patients can deny/revoke requests. Section URLs (<code>/patient</code>, <code>/doctor</code>, …) keep roles from browsing each other’s portals.
        </p>
      </div>
      <div class="mc-pillar-card" style="padding:1.75rem">
        <h3 style="font-size:1.2rem;margin:0 0 0.5rem">Least-privilege AI context</h3>
        <p style="font-size:0.88rem;line-height:1.6;color:#64748b;margin:0">
          LLM prompts only receive consented, trimmed SQL/RAG chunks — not a free vector dump of clinical notes. Human stays in the loop.
        </p>
      </div>
      <div class="mc-pillar-card" style="padding:1.75rem">
        <h3 style="font-size:1.2rem;margin:0 0 0.5rem">Audit log (admin-visible)</h3>
        <p style="font-size:0.88rem;line-height:1.6;color:#64748b;margin:0">
          Access and key actions append to <code>audit_logs</code> for governance review. Append-style trail — not a marketed “immutable blockchain.”
        </p>
      </div>
    </div>
  </div>
</section>

<section class="mc-section" style="background:#fff;border-top:1px solid var(--line)">
  <div class="mc-wrap">
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:1.5rem">
      <div style="max-width:580px">
        <h3 style="font-size:1.25rem;margin:0 0 0.35rem">Regulatory posture (honest)</h3>
        <p style="font-size:0.88rem;color:#64748b;margin:0;line-height:1.6">
          Product model is <strong>DGHS-aligned</strong> and BMDC-style verification for providers — a competition prototype, not a certified ISO 27001 deployment claim.
        </p>
      </div>
      <div style="display:flex;gap:0.75rem;flex-wrap:wrap">
        <span class="mc-pill" style="background:#f1f5f9;color:#334155;border:1px solid #cbd5e1;padding:0.4rem 0.8rem">DGHS-aligned design</span>
        <span class="mc-pill" style="background:#f1f5f9;color:#334155;border:1px solid #cbd5e1;padding:0.4rem 0.8rem">BMDC-style verification</span>
        <span class="mc-pill" style="background:#f1f5f9;color:#334155;border:1px solid #cbd5e1;padding:0.4rem 0.8rem">Prototype — not certified</span>
      </div>
    </div>
  </div>
</section>

<?php require __DIR__ . '/../app/views/layout/public_footer.php'; ?>
