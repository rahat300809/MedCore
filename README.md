<div align="center">

# MedCore

### One record. Every care.

**An AI health record platform for Bangladesh. The patient controls it, and hospitals and labs use it only with consent.**

[![Live demo](https://img.shields.io/badge/Live_demo-open-0B6E6E?style=for-the-badge&logo=vercel&logoColor=white)](https://medcore-main-2026.vercel.app/)
[![Pitch slides](https://img.shields.io/badge/Pitch_slides-PDF-B23A24?style=for-the-badge)](docs/MedCore-Pitch-Slides.pdf)
[![System overview](https://img.shields.io/badge/System_overview-PDF-12212E?style=for-the-badge)](docs/MedCore-System-Poster.pdf)
[![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://php.net)
[![License](https://img.shields.io/badge/License-MIT-blue?style=for-the-badge)](LICENSE)

[Slides](#pitch-slides) · [Problem](#the-problem) · [Solution](#our-solution) · [Who gains](#who-gains) · [How it works](#how-the-system-works) · [Sequence diagrams](#sequence-diagrams) · [Portals](#what-each-portal-does) · [Security](#security) · [Demo accounts](#demo-accounts) · [Run it](#run-it-yourself)

</div>

---

## Pitch slides

Open all slides, with clickable sources: **[MedCore-Pitch-Slides.pdf](docs/MedCore-Pitch-Slides.pdf)**

| | |
|---|---|
| ![MedCore: one record, every care](docs/slides/1-cover.jpg) | ![The biggest risk: a doctor who cannot see the past](docs/slides/2-history.jpg) |
| ![Five more problems and their fixes](docs/slides/3-problem.jpg) | ![Our solution: AI that knows the patient](docs/slides/4-solution.jpg) |
| ![Demo: one code, full history](docs/slides/5-demo.jpg) | ![Who gains: patient, hospital, MedCore](docs/slides/6-impact.jpg) |
| ![Next: Bangladesh's own medical AI](docs/slides/7-closing.jpg) | |

## System overview

The whole backend on one page: **[MedCore-System-Poster.pdf](docs/MedCore-System-Poster.pdf)**

<details>
<summary><b>Show the overview poster</b></summary>

![How MedCore works: portals, security gate, backend, data and AI](docs/MedCore-System-Poster.png)

</details>

---

## The problem

**The main problem: the doctor cannot see the patient's past.** A patient says "I have diabetes" and does not mention an old heart problem. The doctor has no history to check and gives a diabetes medicine that is wrong for a weak heart. The heart gets worse, and one look at the history could have prevented it.

Scattered records cause five more problems:

| Problem | What MedCore does |
|---|---|
| Lost reports | Keeps every result in one record |
| Repeated tests | Shows earlier results first |
| Brokers (dalal) | Lets patients book doctors directly |
| Fake doctors | An admin checks the BMDC number before a doctor can work |
| Unchecked test fees | Shows test prices side by side |

The figures and their sources are in the [slides](docs/MedCore-Pitch-Slides.pdf).

## Our solution

- **One lifetime record.** Visits, prescriptions, lab reports, allergies and past illness stay together.
- **Consent first.** A doctor opens the record with the patient's approval or code, for a limited time.
- **A warning before the wrong medicine.** Each medicine is checked against allergies, current medicines and past illness.
- **Search in your own words.** Write "bacchar tin din dhore jor" or "chokhe kom dekhi" in Bangla, Banglish or English, or speak, and get the right specialist.
- **A chat assistant that books.** It suggests a doctor with fee and rating, and the patient confirms the serial inside the chat.
- **A live serial.** The patient sees which number is with the doctor and when to come.
- **Lab progress at home.** Ordered, at the lab, testing, report ready.

## Who gains

| Who | Benefit |
|---|---|
| **Patient** | Free. Safer medicines, less waiting, a record for life, no second bill for a lost report |
| **Doctor** | Full history before prescribing, patients arriving in turn |
| **Hospital** | Smaller crowds, live waiting times, online booking without its own website, free publicity. Pays 5% of a consultation charge, which is Tk 25 on Tk 500 |
| **Lab** | Orders arrive by token, and results go straight to the record |
| **Country** | *Planned:* a national dataset, with consent and names removed, to train medical AI on Bangladeshi data |

---

## How the system works

```mermaid
flowchart TB
    subgraph portals["Five portals"]
        P[Patient]
        D[Doctor]
        H[Hospital]
        L[Laboratory]
        A[Admin]
    end
    portals --> G["Security gate<br/>sign-in, role, approved link, patient consent"]
    G --> B["PHP 8 backend<br/>booking, consent, consultation, lab orders, audit"]
    B --> DB[("Database<br/>MySQL, or SQLite for the demo")]
    B --> F["Private files<br/>reports and scans"]
    B --> AI["AI gateway"]
    AI --> GM["Gemini<br/>text and images"]
    AI --> GQ["Groq<br/>backup text model, Whisper speech"]
    AI -. "no model answers" .-> R["Fixed safety rules"]
```

## Sequence diagrams

### 1. One visit, from booking to prescription

```mermaid
sequenceDiagram
    actor P as Patient
    participant M as MedCore
    actor H as Hospital desk
    actor D as Doctor
    participant AI as AI gateway
    P->>M: Book a doctor
    M-->>P: Serial number
    H->>M: Check in the patient
    D->>M: Call the patient
    D->>M: Ask to open the record
    M-->>P: Consent request
    P->>D: Approve, or tell the code
    D->>M: Enter the code
    M->>M: Open a timed session and write the audit log
    M->>AI: Record and matching medical notes
    AI-->>D: Short brief
    D->>M: Write the prescription
    M-->>D: Safety warnings
    D->>M: Sign and finish the visit
    M-->>P: Prescription and lab token
```

### 2. Medicine safety check

```mermaid
sequenceDiagram
    actor D as Doctor
    participant S as Prescription check
    participant DB as Patient record
    participant AI as AI gateway
    D->>S: Draft medicines
    S->>DB: Allergies, current medicines, past illness
    DB-->>S: Patient history
    S->>AI: Draft, history and drug notes
    alt AI answers
        AI-->>S: Review
        S->>S: Add any fixed-rule warning the AI missed
    else AI is busy
        S->>S: Use the fixed rules only and say the check is not complete
    end
    S-->>D: Safe, warning or critical, with reasons
    Note over D: The doctor always decides
```

### 3. Live serial

```mermaid
sequenceDiagram
    actor P as Patient at home
    participant M as MedCore
    actor D as Doctor
    loop Every 15 seconds while the page is open
        P->>M: Where is my serial?
        M-->>P: Number now, people ahead, time to come
    end
    D->>M: Finish one patient and call the next
    M->>M: Measure visit time and update the pace
    M-->>P: Notice in the portal when the turn is near
```

### 4. Lab test

```mermaid
sequenceDiagram
    actor D as Doctor
    participant M as MedCore
    actor P as Patient
    actor L as Laboratory
    D->>M: Order tests
    M-->>P: Lab token and prices to compare
    P->>L: Show the token
    L->>M: Open the order by token
    M-->>P: Status: at the lab
    L->>M: Upload results
    M-->>P: Status: report ready
    M-->>D: Result in the record, with consent
```

### 5. Search or chat in Banglish, then book

```mermaid
sequenceDiagram
    actor P as Patient
    participant C as Search or chat
    participant K as Medical notes and doctor list
    participant AI as AI gateway
    P->>C: "heart er doctor er serial chai"
    C->>K: Find matching notes and doctors
    K-->>C: Best matches
    C->>AI: Question with the matches
    AI-->>C: Specialty, urgency and doctor
    C-->>P: Doctor card with fee and rating
    P->>C: Pick a date and confirm
    C-->>P: Serial number
```

---

## What each portal does

| Portal | Main work |
|---|---|
| **Patient** `/patient/` | Record, prescriptions, reports, live serial, lab progress, medicine check, consent and access history |
| **Doctor** `/doctor/` | Several hospitals in one account, live queue, patient search, AI brief, voice notes, prescription pad, emergency access with a written reason |
| **Hospital** `/hospital/` | Doctors, departments, labs, reception desk, today's waiting and visit times, test prices |
| **Laboratory** `/lab/` | Find an order by token, enter values, upload reports, average report time |
| **Admin** `/admin/` | Verify doctors, hospitals and labs, view audit logs, revenue and documents |
| **Emergency card** `/emergency.php` | Blood group, serious allergies and emergency contacts without sign-in |

## How AI is used

| Feature | What it does |
|---|---|
| Clinical brief | Turns the record into a short summary for the doctor |
| Prescription check | Finds allergy, drug and illness conflicts |
| Medicine and report match | Tells the patient which medicines fit their record |
| Prescription scan | Reads a photo into a medicine list |
| Lab report reading | Points out abnormal values |
| Voice notes | Turns speech into text and a summary |
| Symptom search and chat | Finds a specialist and books |
| Code Blue log | Records an emergency as it happens |

Gemini answers first when its keys are set. If a limit is reached, the next key or model is tried, then Groq. The fixed allergy, interaction and illness rules run even when no model answers. They cover common medicines only. **AI drafts and warns; it does not replace a doctor.**

## Security

- **Consent:** no open session, no medical record. Access ends by itself, and the patient can stop it early.
- **Roles:** each portal opens only for its own users, and a hospital must approve its doctors and labs.
- **Sign-in:** passwords are stored as bcrypt hashes.
- **Forms and queries:** CSRF tokens and prepared statements.
- **Files:** reports open only after an ownership check.
- **Audit log:** sign-ins, record views, downloads and refused attempts are saved.

## Database

35 linked tables. The full structure is in [`database/schema.sql`](database/schema.sql).

| Area | Tables |
|---|---|
| Access | `users`, `otp_verifications`, `access_requests`, `access_sessions`, `audit_logs`, `notifications` |
| People and places | `patients`, `doctors`, `hospitals`, `departments`, `doctor_hospitals`, `doctor_documents`, `hospital_documents` |
| Visits | `appointments`, `consultations`, `diagnoses`, `prescriptions`, `prescription_medicines` |
| Health record | `medical_histories`, `allergies`, `patient_allergies`, `medications`, `patient_medications`, `lab_reports`, `patient_diagnostics` |
| Labs | `laboratories`, `hospital_laboratories`, `prescription_lab_orders`, `lab_order_tests`, `lab_test_results`, `lab_result_files`, `lab_test_catalog`, `hospital_lab_tests` |
| Income | `platform_revenue_rates`, `platform_revenue_ledger` |

---

## Demo accounts

These accounts hold made-up data. The password is **`Demo123!`** and every code is **`1234`**.

| Role | Sign in | Account |
|---|---|---|
| Patient | [/patient/login.php](https://medcore-main-2026.vercel.app/patient/login.php) | `rahat@example.com` |
| Doctor | [/doctor/select-hospital.php](https://medcore-main-2026.vercel.app/doctor/select-hospital.php) | `dr.rahman@medcore.local`, BMDC `BMDC-A-12345`, ABC General Hospital |
| Hospital | [/hospital/login.php](https://medcore-main-2026.vercel.app/hospital/login.php) | `admin@abc-hospital.com` |
| Laboratory | [/lab/login.php](https://medcore-main-2026.vercel.app/lab/login.php) | `lab@apexdiagnostics.com` |
| Admin | [/admin/login.php](https://medcore-main-2026.vercel.app/admin/login.php) | `admin@medcore.local` |
| No sign-in | [Book a doctor](https://medcore-main-2026.vercel.app/book-doctor.php) · [Emergency card](https://medcore-main-2026.vercel.app/emergency.php?uid=PT-000001) | |

A three-minute walkthrough is in [DEMO.md](DEMO.md). The project idea is in [PROJECT.md](PROJECT.md).

## Run it yourself

You need PHP 8.2 or newer with `pdo_sqlite` or `pdo_mysql`, `mbstring`, `curl` and `fileinfo`.

```bash
git clone https://github.com/rahat300809/MedCore.git
cd MedCore
php -S localhost:8000 api/index.php
```

Open `http://localhost:8000`. The built-in SQLite demo database needs no setup.

**With MySQL:** create a `medcore` database, import `database/schema.sql` and then `database/seed.sql`, and set the variables below.

| Variable | Use |
|---|---|
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` | MySQL connection |
| `GEMINI_API_KEYS` | Gemini keys, separated by commas |
| `GROQ_API_KEY` | Groq key for backup text and speech |

Keep keys in `.env` or the host's settings, never in the code.

**On Vercel:** import the repository. `vercel.json` sets the PHP runtime, and each push to `main` goes live. Without a MySQL connection the site uses a temporary database, so new data can disappear and two devices may see different data.

## Before real patients

This is a working prototype. These parts are still planned:

- Codes by SMS. The demo uses one fixed code.
- One permanent live database.
- Automatic BMDC checking. An admin does it by hand today.
- Online billing.
- Removing names before text goes to an AI service.
- A national dataset, with separate consent.

## Built with

PHP 8 without a framework, MySQL or SQLite, HTML, CSS and JavaScript, Gemini and Groq, hosted on Vercel.

## License

[MIT](LICENSE)
