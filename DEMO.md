# MedCore — 3-minute judge demo

**Live:** https://medcore-main-2026.vercel.app  
**Password (all roles):** `Demo123!`  
**Universal OTP / consent:** `1234`

Keep these demo accounts — they are the competition fixtures:

| Role | Login | Notes |
|------|--------|--------|
| Patient | `rahat@example.com` | UID `PT-000001` |
| Doctor | `dr.rahman@medcore.local` | ABC Hospital → OTP `1234` |
| Hospital | `admin@abc-hospital.com` | Code Blue ER |
| Lab | `lab@apexdiagnostics.com` | Token `LT-DEMO1` (seeded for today) |
| Admin | `admin@medcore.local` | Audit logs |
| ICE | no login | `/emergency.php?uid=PT-000001` |

## Scripted path (≈180 seconds)

1. **ICE (15s)** — open `/emergency.php?uid=PT-000001` (blood group, allergy, call).  
2. **Sidekick (40s)** — `/patient/sidekick.php` → sim chip → Bangla/English terms + **RAG sources** chips.  
3. **Doctor consent (45s)** — `/doctor` → ABC Hospital → search `PT-000001` → OTP `1234` → AI bedside brief.  
4. **Rx AI (20s)** — open prescription pad / safety chips if available.  
5. **Code Blue (40s)** — hospital login → Code Blue → sim chips → ledger → Generate AHA Report.  
6. **Audit (20s)** — `/admin` → Audit logs (who accessed what).

## Talking points

- Bangladesh fragmented records → one consent-gated UID.  
- Hospital Code Blue: record → Whisper → structured ACLS ledger (session-local demo).  
- Sidekick + medicine “why”: chunked RAG, not a vector dump of PHI.  
- Demo OTP `1234` is intentional for judges (no SMS required).
