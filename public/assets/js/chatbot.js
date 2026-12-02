/**
 * MedCore RAG AI Health & Booking Assistant Widget
 * Features:
 *  - Hybrid RAG (Patient EHR + Clinical Pharmacology/Lab/ACLS KB + Verified Doctor Directory)
 *  - Clean per-tab session isolation (new links/tabs start fresh; login handoff preserved in active tab)
 *  - Cross-Lambda reliable auth sync + Instant In-Chat Quick Login + 1-Click Direct Serial Booking
 *  - Voice-to-text Bangla/English symptom input
 */

(function () {
  if (window.__MEDCORE_CHATBOT_INITIALIZED__) return;
  window.__MEDCORE_CHATBOT_INITIALIZED__ = true;

  const APP_URL = (typeof window.MEDCORE_APP_URL === 'string')
    ? window.MEDCORE_APP_URL.replace(/\/$/, '')
    : '';
  const API_ENDPOINT = APP_URL + '/api/chat.php';
  const STORAGE_PREFIX = 'medcore_chat_v3_';
  const SESSION_WELCOMED_KEY = 'medcore_login_welcomed_v3';

  // Clean up legacy global localStorage history so old chats never haunt new links/tabs
  try {
    localStorage.removeItem('medcore_ai_chat_history_v2');
    localStorage.removeItem('medcore_ai_chat_history');
  } catch (e) {}

  const urlParams = new URLSearchParams(window.location.search);
  if (urlParams.get('logged_out') === '1' || urlParams.get('new_chat') === '1') {
    try {
      Object.keys(sessionStorage).forEach(k => {
        if (k.startsWith(STORAGE_PREFIX) || k === SESSION_WELCOMED_KEY) {
          sessionStorage.removeItem(k);
        }
      });
    } catch (e) {}
  }

  // Clear active chat when clicking Sign Out
  document.addEventListener('click', (e) => {
    const link = e.target.closest('a[href*="logout.php"]');
    if (link) {
      try {
        Object.keys(sessionStorage).forEach(k => {
          if (k.startsWith(STORAGE_PREFIX) || k === SESSION_WELCOMED_KEY) {
            sessionStorage.removeItem(k);
          }
        });
      } catch (err) {}
    }
  });

  const widgetHtml = `
    <button class="medcore-chat-btn" id="mc-chat-launch-btn" aria-label="Open MedCore AI Assistant">
      <span class="chat-btn-pulse"></span>
      <i class="bi bi-robot"></i>
      <span>MedCore RAG AI</span>
    </button>

    <div class="medcore-chat-window" id="mc-chat-window" role="dialog" aria-modal="true" aria-label="MedCore AI Chat">
      <div class="medcore-chat-header">
        <div class="medcore-chat-header-left">
          <div class="chat-bot-avatar">
            <i class="bi bi-heart-pulse-fill"></i>
          </div>
          <div class="chat-bot-titles">
            <h4>MedCore RAG সহকারী <span id="mc-chat-pulse-indicator" style="background:#10B981; width:7px; height:7px; border-radius:50%; display:inline-block;"></span></h4>
            <p id="mc-chat-status-text">RAG ক্লিনিক্যাল তথ্য · ডাক্তার ও সিরিয়াল</p>
          </div>
        </div>
        <div class="chat-header-actions">
          <button class="chat-action-btn" id="mc-chat-refresh" title="নতুন চ্যাট শুরু করুন">
            <i class="bi bi-arrow-counterclockwise"></i>
          </button>
          <button class="chat-action-btn" id="mc-chat-close" title="বন্ধ করুন">
            <i class="bi bi-x-lg"></i>
          </button>
        </div>
      </div>

      <div class="medcore-chat-messages" id="mc-chat-messages">
        <div class="chat-bubble bot" id="mc-welcome-bubble">
          আসসালামু আলাইকুম! আমি <strong>মেডকোর RAG স্বাস্থ্য ও বুকিং সহকারী</strong>।<br><br>
          আপনার লক্ষণ, টেস্ট রিপোর্ট, অথবা কোন ডাক্তার দেখাবেন তা বাংলা বা ইংরেজিতে লিখুন/বলুন। আমি সরাসরি চ্যাটের ভেতর থেকেই <strong>ডাক্তারের সিরিয়াল বুক</strong> করে দিতে পারব।

          <div class="chat-quick-suggestions" id="mc-quick-prompts">
            <button class="chat-prompt-pill" data-query="আমার ২ দিন ধরে বুকে ব্যথা এবং শ্বাসকষ্ট হচ্ছে। কোন বিশেষজ্ঞ ডাক্তার দেখাব এবং ফি কত?">
              <span>🩺 বুকে ব্যথা ও শ্বাসকষ্ট — ডাক্তার খুঁজুন</span>
              <i class="bi bi-chevron-right"></i>
            </button>
            <button class="chat-prompt-pill" data-query="আমার সবশেষ ল্যাব রিপোর্ট, অ্যালার্জি ও চলমান ওষুধ সম্পর্কে সংক্ষেপে বলুন।">
              <span>📋 আমার হেলথ রেকর্ড ও অ্যালার্জি দেখুন (RAG)</span>
              <i class="bi bi-chevron-right"></i>
            </button>
            <button class="chat-prompt-pill" data-query="বাচ্চার জ্বর ও কাশি। ভালো শিশু বিশেষজ্ঞ ডাক্তারের সিরিয়াল বুক করতে চাই।">
              <span>👶 বাচ্চার জ্বর — শিশু ডাক্তার বুকিং</span>
              <i class="bi bi-chevron-right"></i>
            </button>
            <button class="chat-prompt-pill" data-query="মেডকোর অ্যাপে ওটিপি নিরাপত্তা, ল্যাব টোকেন ও ডাক্তার বুকিং কীভাবে কাজ করে?">
              <span>🛡️ MedCore অ্যাপ ব্যবহারের সহজ গাইড</span>
              <i class="bi bi-chevron-right"></i>
            </button>
          </div>
        </div>

        <div class="chat-typing-indicator" id="mc-typing-indicator">
          <span class="chat-typing-dot"></span>
          <span class="chat-typing-dot"></span>
          <span class="chat-typing-dot"></span>
        </div>
      </div>

      <div class="medcore-chat-footer">
        <form id="mc-chat-form" class="chat-input-row" onsubmit="return false;">
          <button type="button" id="mc-chat-mic" class="chat-mic-btn" title="মুখে কথা বলে লিখুন (Voice Input)">
            <i class="bi bi-mic-fill"></i>
          </button>
          <input type="text" id="mc-chat-input" class="chat-input-field" placeholder="লক্ষণ বা প্রশ্ন বাংলা/ইংরেজিতে লিখুন..." autocomplete="off">
          <button type="submit" id="mc-chat-send" class="chat-send-btn" aria-label="Send">
            <i class="bi bi-send-fill"></i>
          </button>
        </form>
        <div class="chat-disclaimer">
          🔒 RAG Verified Healthcare Data · কোনো ওষুধ প্রেসক্রাইব করা হয় না
        </div>
      </div>
    </div>
  `;

  document.body.insertAdjacentHTML('beforeend', widgetHtml);

  const launchBtn       = document.getElementById('mc-chat-launch-btn');
  const chatWindow      = document.getElementById('mc-chat-window');
  const closeBtn        = document.getElementById('mc-chat-close');
  const refreshBtn      = document.getElementById('mc-chat-refresh');
  const messagesBox     = document.getElementById('mc-chat-messages');
  const chatForm        = document.getElementById('mc-chat-form');
  const chatInput       = document.getElementById('mc-chat-input');
  const micBtn          = document.getElementById('mc-chat-mic');
  const typingIndicator = document.getElementById('mc-typing-indicator');
  const statusText      = document.getElementById('mc-chat-status-text');

  let conversationHistory = [];
  let currentUser = {
    is_logged_in: false,
    role: null,
    patient_name: null,
    patient_uid: null,
    patient_id: null
  };

  function getActiveStorageKey() {
    const scope = currentUser.is_logged_in && currentUser.patient_uid
      ? currentUser.patient_uid
      : (currentUser.role || 'guest');
    return STORAGE_PREFIX + scope;
  }

  function scrollToBottom() {
    setTimeout(() => {
      messagesBox.scrollTop = messagesBox.scrollHeight;
    }, 60);
  }

  function escapeHtml(str) {
    return String(str || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function formatMarkdown(text) {
    if (!text) return '';
    let esc = escapeHtml(text);
    esc = esc.replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>');
    esc = esc.replace(/^\s*[-*]\s+(.*)$/gm, '• $1');
    esc = esc.replace(/\n/g, '<br>');
    return esc;
  }

  function saveHistoryToStorage() {
    try {
      sessionStorage.setItem(getActiveStorageKey(), JSON.stringify(conversationHistory));
    } catch (e) {}
  }

  function buildLoginUrl() {
    const currentUrl = window.location.pathname + window.location.search;
    const sep = window.location.search ? '&' : '?';
    const returnUrl = currentUrl.includes('chat=open') ? currentUrl : (currentUrl + sep + 'chat=open');
    return `${APP_URL}/patient/login.php?redirect=${encodeURIComponent(returnUrl)}`;
  }

  function createRagBadges(ragSources) {
    if (!Array.isArray(ragSources) || ragSources.length === 0) return null;
    const wrap = document.createElement('div');
    wrap.className = 'chat-rag-sources';
    wrap.innerHTML = '<span class="chat-rag-label"><i class="bi bi-database-check"></i> RAG:</span>';
    ragSources.slice(0, 4).forEach(src => {
      const pill = document.createElement('span');
      pill.className = 'chat-rag-pill' + (src.type === 'patient_ehr' ? ' ehr' : '');
      pill.title = src.title || src.id || '';
      pill.textContent = src.title || src.id || 'Verified KB';
      wrap.appendChild(pill);
    });
    return wrap;
  }

  // Render Confirmed Serial Slip inside Chat
  function renderTicketSlip(cardEl, apt) {
    const ticket = document.createElement('div');
    ticket.className = 'chat-ticket-confirmed';
    ticket.innerHTML = `
      <div style="display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid #A7F3D0;padding-bottom:6px;margin-bottom:8px;">
        <div>
          <span style="font-size:10px;font-weight:800;color:#059669;text-transform:uppercase;">✅ সিরিয়াল নিশ্চিত হয়েছে</span>
          <div style="font-family:monospace;font-size:12px;font-weight:800;color:#0F172A;">${escapeHtml(apt.uid)}</div>
        </div>
        <div style="text-align:right;">
          <div style="font-size:10px;color:#64748B;font-weight:700;">Serial</div>
          <div style="font-size:1.35rem;font-weight:900;color:#0F766E;line-height:1;">#${String(apt.serial_number).padStart(2, '0')}</div>
        </div>
      </div>
      <div style="font-size:11.5px;color:#1E293B;line-height:1.55;">
        <div><strong>ডাক্তার:</strong> ${escapeHtml(apt.doctor_name)}</div>
        <div><strong>হাসপাতাল:</strong> ${escapeHtml(apt.hospital_name)}</div>
        <div><strong>সময়:</strong> ${escapeHtml(apt.date)} · ${escapeHtml(apt.time_slot)}</div>
        <div><strong>ফি:</strong> ৳${escapeHtml(apt.fee)} (হাসপাতালে প্রদেয়)</div>
      </div>
      <div style="display:flex;gap:6px;margin-top:9px;">
        <a href="${escapeHtml(apt.appointments_url || (APP_URL + '/patient/appointments.php'))}" class="chat-booking-btn" style="background:#0F766E;flex:1;">
          <i class="bi bi-calendar2-check"></i> আমার সব অ্যাপয়েন্টমেন্ট
        </a>
      </div>
    `;
    cardEl.replaceWith(ticket);
    scrollToBottom();
  }

  // Render Action Card HTML (Direct Booking if logged in, Quick Inline Login if guest)
  function createActionCardElement(card) {
    const cardEl = document.createElement('div');
    cardEl.className = 'chat-doctor-card';
    cardEl.setAttribute('data-doc-id', card.doctor_id);
    cardEl.setAttribute('data-hosp-id', card.hospital_id || 1);
    cardEl.setAttribute('data-doc-name', card.doctor_name || 'Specialist Doctor');
    cardEl.setAttribute('data-doc-spec', card.specialization || 'Specialist');
    cardEl.setAttribute('data-hosp-name', card.hospital_name || 'Accredited Hospital');
    cardEl.setAttribute('data-fee', card.fee || 800);

    const isPatientAuth = currentUser.is_logged_in === true;
    const today = new Date().toISOString().split('T')[0];

    if (isPatientAuth) {
      const displayName = currentUser.patient_name ? `জনাব ${escapeHtml(currentUser.patient_name)}` : 'ভেরিফাইড নাগরিক';
      cardEl.innerHTML = `
        <div class="chat-doctor-header">
          <div>
            <h5 class="chat-doctor-name">${escapeHtml(card.doctor_name)}</h5>
            <div class="chat-doctor-spec">${escapeHtml(card.specialization || 'Specialist')} · ${escapeHtml(card.hospital_name || '')}</div>
          </div>
          <span class="chat-doctor-rating" style="background:#ECFDF5; color:#059669; border:1px solid #A7F3D0;">
            ৳${escapeHtml(card.fee || 800)}
          </span>
        </div>
        <div class="chat-doctor-meta" style="color:#065F46; font-size:11.5px; margin-bottom:6px;">
          <i class="bi bi-check-circle-fill"></i> <strong>${displayName}</strong> — তারিখ ও সময় বেছে নিয়ে সরাসরি সিরিয়াল কনফার্ম করুন:
        </div>
        <div class="chat-inline-form">
          <div class="chat-inline-row">
            <input type="date" class="chat-mini-input js-apt-date" value="${today}" min="${today}">
            <select class="chat-mini-input js-apt-slot">
              <option value="Evening (05:00 PM - 08:30 PM)">Evening (5–8:30 PM)</option>
              <option value="Morning (10:00 AM - 01:00 PM)">Morning (10–1 PM)</option>
              <option value="Afternoon (02:00 PM - 04:30 PM)">Afternoon (2–4:30 PM)</option>
            </select>
          </div>
          <button type="button" class="chat-booking-btn js-confirm-serial-btn" style="background:linear-gradient(135deg,#059669,#0F766E);border:none;cursor:pointer;">
            <i class="bi bi-ticket-perforated-fill"></i> ✅ ১-ক্লিকে সিরিয়াল নিশ্চিত করুন
          </button>
          <a href="${APP_URL}/book-doctor.php?doctor_id=${card.doctor_id}&hospital=${card.hospital_id || 1}" style="font-size:11px;text-align:center;color:#0284C7;text-decoration:none;font-weight:700;">
            অথবা পূর্ণাঙ্গ বুকিং ফর্মে যান →
          </a>
        </div>
      `;

      const bookBtn = cardEl.querySelector('.js-confirm-serial-btn');
      bookBtn.addEventListener('click', async () => {
        const aptDate = cardEl.querySelector('.js-apt-date').value || today;
        const aptSlot = cardEl.querySelector('.js-apt-slot').value;
        bookBtn.disabled = true;
        bookBtn.innerHTML = '⏳ সিরিয়াল নিশ্চিত হচ্ছে...';

        try {
          const res = await fetch(API_ENDPOINT, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({
              action: 'confirm_booking',
              doctor_id: parseInt(card.doctor_id, 10),
              hospital_id: parseInt(card.hospital_id || 1, 10),
              appointment_date: aptDate,
              time_slot: aptSlot
            })
          });
          const data = await res.json();
          if (data.success && data.appointment) {
            renderTicketSlip(cardEl, data.appointment);
          } else if (data.requires_login) {
            currentUser.is_logged_in = false;
            refreshActionCardsAuth();
          } else {
            bookBtn.disabled = false;
            bookBtn.innerHTML = '✅ ১-ক্লিকে সিরিয়াল নিশ্চিত করুন';
            alert(data.message || 'বুকিং সম্পন্ন করা যায়নি।');
          }
        } catch (err) {
          bookBtn.disabled = false;
          bookBtn.innerHTML = '✅ ১-ক্লিকে সিরিয়াল নিশ্চিত করুন';
          alert('নেটওয়ার্ক সমস্যা। অনুগ্রহ করে আবার চেষ্টা করুন।');
        }
      });
    } else if (currentUser.role && currentUser.role !== 'PATIENT') {
      cardEl.innerHTML = `
        <div class="chat-doctor-header">
          <div>
            <h5 class="chat-doctor-name">${escapeHtml(card.doctor_name)}</h5>
            <div class="chat-doctor-spec">${escapeHtml(card.specialization || 'Specialist')}</div>
          </div>
          <span class="chat-doctor-rating">৳${escapeHtml(card.fee || 800)}</span>
        </div>
        <div class="chat-login-notice">
          <i class="bi bi-info-circle-fill"></i> আপনি বর্তমানে <strong>${escapeHtml(currentUser.role)}</strong> পোর্টালে আছেন। রোগীর সিরিয়াল বুক করতে নিচে Patient পোর্টাল বা বুকিং পেজ ব্যবহার করুন।
        </div>
        <a href="${APP_URL}/book-doctor.php?doctor_id=${card.doctor_id}&hospital=${card.hospital_id || 1}" class="chat-booking-btn">
          <i class="bi bi-calendar-plus"></i> বুকিং পেজে যান
        </a>
      `;
    } else {
      const loginUrl = buildLoginUrl();
      cardEl.innerHTML = `
        <div class="chat-doctor-header">
          <div>
            <h5 class="chat-doctor-name">${escapeHtml(card.doctor_name)}</h5>
            <div class="chat-doctor-spec">${escapeHtml(card.specialization || 'Specialist')} · ${escapeHtml(card.hospital_name || '')}</div>
          </div>
          <span class="chat-doctor-rating" style="background:#FFFBEB; color:#B45309; border:1px solid #FDE68A;">
            <i class="bi bi-lock-fill"></i> লগইন
          </span>
        </div>
        <div class="chat-login-notice">
          <i class="bi bi-lightning-charge-fill"></i> পেজ রিলোড না করেই নিচে <strong>Quick Login</strong> করুন অথবা ডেমো বাটনে ক্লিক করে ১-ক্লিকে সিরিয়াল বুক করুন:
        </div>
        <div class="chat-inline-form">
          <div class="chat-inline-row">
            <input type="text" class="chat-mini-input js-ql-email" placeholder="Email / PT-000001">
            <input type="password" class="chat-mini-input js-ql-pass" placeholder="Password">
          </div>
          <div class="chat-inline-row">
            <button type="button" class="chat-booking-btn js-ql-demo" style="background:#ECFEFF;color:#0F766E !important;border:1px solid #99F6E4;cursor:pointer;">
              ⚡ Demo Rahat
            </button>
            <button type="button" class="chat-booking-btn js-ql-submit" style="border:none;cursor:pointer;">
              🔓 Login &amp; Book
            </button>
          </div>
          <div class="js-ql-err" style="display:none;color:#DC2626;font-size:11px;font-weight:700;"></div>
        </div>
        <div style="display:flex; gap:6px; margin-top:4px; font-size:11px; justify-content:space-between;">
          <a href="${loginUrl}" style="color:#0284C7;font-weight:700;text-decoration:none;">মূল লগইন পেজ →</a>
          <a href="${APP_URL}/patient/register.php" style="color:#0F766E;font-weight:700;text-decoration:none;">নতুন অ্যাকাউন্ট খুলুন</a>
        </div>
      `;

      const emailEl = cardEl.querySelector('.js-ql-email');
      const passEl  = cardEl.querySelector('.js-ql-pass');
      const demoBtn = cardEl.querySelector('.js-ql-demo');
      const subBtn  = cardEl.querySelector('.js-ql-submit');
      const errEl   = cardEl.querySelector('.js-ql-err');

      demoBtn.addEventListener('click', () => {
        emailEl.value = 'rahat@example.com';
        passEl.value = 'Demo123!';
        subBtn.click();
      });

      subBtn.addEventListener('click', async () => {
        errEl.style.display = 'none';
        const idVal = emailEl.value.trim();
        const pwVal = passEl.value;
        if (!idVal || !pwVal) {
          errEl.textContent = 'ইমেইল/UID ও পাসওয়ার্ড দিন (বা ⚡ Demo Rahat ক্লিক করুন)।';
          errEl.style.display = 'block';
          return;
        }
        subBtn.disabled = true;
        subBtn.textContent = 'যাচাই হচ্ছে...';
        try {
          const res = await fetch(API_ENDPOINT, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({
              action: 'quick_login',
              login_identifier: idVal,
              password: pwVal
            })
          });
          const data = await res.json();
          if (data.success && data.is_logged_in) {
            const oldKey = getActiveStorageKey();
            currentUser.is_logged_in = true;
            currentUser.role = 'PATIENT';
            currentUser.patient_name = data.patient_name;
            currentUser.patient_uid = data.patient_uid;
            currentUser.patient_id = data.patient_id;
            try { sessionStorage.removeItem(oldKey); } catch (e) {}
            saveHistoryToStorage();
            statusText.innerHTML = `<span style="color:#34D399; font-weight:700;">● ${escapeHtml(currentUser.patient_name)} (ভেরিফাইড)</span>`;
            refreshActionCardsAuth();
          } else {
            subBtn.disabled = false;
            subBtn.textContent = '🔓 Login & Book';
            errEl.textContent = data.message || 'লগইন ব্যর্থ হয়েছে।';
            errEl.style.display = 'block';
          }
        } catch (err) {
          subBtn.disabled = false;
          subBtn.textContent = '🔓 Login & Book';
          errEl.textContent = 'নেটওয়ার্ক ত্রুটি।';
          errEl.style.display = 'block';
        }
      });
    }
    return cardEl;
  }

  function appendBubbleToDOM(role, content, actionCards = [], ragSources = []) {
    const bubble = document.createElement('div');
    bubble.className = `chat-bubble ${role === 'user' ? 'user' : 'bot'}`;

    if (role === 'user') {
      bubble.textContent = content;
    } else {
      bubble.innerHTML = formatMarkdown(content);
      const ragEl = createRagBadges(ragSources);
      if (ragEl) bubble.appendChild(ragEl);
      if (Array.isArray(actionCards) && actionCards.length > 0) {
        actionCards.forEach(card => {
          bubble.appendChild(createActionCardElement(card));
        });
      }
    }

    messagesBox.insertBefore(bubble, typingIndicator);
    scrollToBottom();
  }

  function restoreHistory() {
    try {
      const saved = sessionStorage.getItem(getActiveStorageKey());
      if (saved) {
        const parsed = JSON.parse(saved);
        if (Array.isArray(parsed) && parsed.length > 0) {
          conversationHistory = parsed;
          const welcome = document.getElementById('mc-welcome-bubble');
          if (welcome) welcome.style.display = 'none';
          parsed.forEach(item => {
            appendBubbleToDOM(item.role, item.content, item.action_cards || [], item.rag_sources || []);
          });
          scrollToBottom();
        }
      }
    } catch (e) {}
  }

  function refreshActionCardsAuth() {
    const cards = messagesBox.querySelectorAll('.chat-doctor-card');
    cards.forEach(cardEl => {
      const newCard = createActionCardElement({
        doctor_id: cardEl.getAttribute('data-doc-id'),
        hospital_id: cardEl.getAttribute('data-hosp-id') || 1,
        doctor_name: cardEl.getAttribute('data-doc-name') || 'Specialist Doctor',
        specialization: cardEl.getAttribute('data-doc-spec') || 'Specialist',
        hospital_name: cardEl.getAttribute('data-hosp-name') || 'Accredited Hospital',
        fee: cardEl.getAttribute('data-fee') || 800,
        is_logged_in: currentUser.is_logged_in
      });
      cardEl.replaceWith(newCard);
    });
  }

  async function syncAuthStatus() {
    try {
      const res = await fetch(API_ENDPOINT, { method: 'GET', credentials: 'same-origin' });
      const data = await res.json();
      if (data && data.success) {
        currentUser.is_logged_in = !!data.is_logged_in;
        currentUser.role = data.role || null;
        currentUser.patient_name = data.patient_name || null;
        currentUser.patient_uid = data.patient_uid || null;
        currentUser.patient_id = data.patient_id || null;

        if (currentUser.is_logged_in && currentUser.patient_name) {
          statusText.innerHTML = `<span style="color:#34D399; font-weight:700;">● ${escapeHtml(currentUser.patient_name)} (ভেরিফাইড)</span>`;

          // If returning from login redirect in the same tab, transfer guest chat only for this login handoff
          if (urlParams.get('chat') === 'open' || urlParams.get('chat_open') === '1') {
            try {
              const guestRaw = sessionStorage.getItem(STORAGE_PREFIX + 'guest');
              if (guestRaw && conversationHistory.length === 0) {
                const guestParsed = JSON.parse(guestRaw);
                if (Array.isArray(guestParsed) && guestParsed.length > 0) {
                  conversationHistory = guestParsed;
                  const welcome = document.getElementById('mc-welcome-bubble');
                  if (welcome) welcome.style.display = 'none';
                  guestParsed.forEach(item => {
                    appendBubbleToDOM(item.role, item.content, item.action_cards || [], item.rag_sources || []);
                  });
                }
                sessionStorage.removeItem(STORAGE_PREFIX + 'guest');
                saveHistoryToStorage();
              }
            } catch (e) {}

            if (!sessionStorage.getItem(SESSION_WELCOMED_KEY)) {
              sessionStorage.setItem(SESSION_WELCOMED_KEY, 'true');
              const welcomeBackMsg = `স্বাগতম **জনাব ${currentUser.patient_name}**! আপনার নাগরিক অ্যাকাউন্ট এখন কানেক্টেড। নিচের কার্ডে তারিখ ও সময় দিয়ে সরাসরি সিরিয়াল নিশ্চিত করুন।`;
              appendBubbleToDOM('bot', welcomeBackMsg);
              conversationHistory.push({
                role: 'assistant',
                content: welcomeBackMsg,
                action_cards: [],
                timestamp: Date.now()
              });
              saveHistoryToStorage();
            }
          } else {
            restoreHistory();
          }
          refreshActionCardsAuth();
        } else {
          if (currentUser.role) {
            statusText.textContent = `${currentUser.role} Session Active · RAG AI`;
          } else {
            statusText.textContent = 'RAG ক্লিনিক্যাল তথ্য · ডাক্তার ও সিরিয়াল';
          }
          restoreHistory();
        }
      }
    } catch (e) {
      restoreHistory();
    }
  }

  async function sendMessage(userText) {
    const welcome = document.getElementById('mc-welcome-bubble');
    if (welcome) welcome.style.display = 'none';

    appendBubbleToDOM('user', userText);
    conversationHistory.push({
      role: 'user',
      content: userText,
      timestamp: Date.now()
    });
    saveHistoryToStorage();

    typingIndicator.classList.add('active');
    scrollToBottom();

    try {
      const apiMessages = conversationHistory.map(m => ({
        role: m.role,
        content: m.content
      }));

      const res = await fetch(API_ENDPOINT, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify({ action: 'chat', messages: apiMessages })
      });

      const data = await res.json();
      typingIndicator.classList.remove('active');

      if (data.success && data.reply) {
        if (typeof data.is_logged_in !== 'undefined') {
          currentUser.is_logged_in = !!data.is_logged_in;
          if (data.patient_name) currentUser.patient_name = data.patient_name;
          if (data.patient_uid) currentUser.patient_uid = data.patient_uid;
          if (currentUser.is_logged_in && currentUser.patient_name) {
            statusText.innerHTML = `<span style="color:#34D399; font-weight:700;">● ${escapeHtml(currentUser.patient_name)} (ভেরিফাইড)</span>`;
          }
        }

        const actionCards = data.action_cards || [];
        const ragSources = data.rag_sources || [];
        appendBubbleToDOM('bot', data.reply, actionCards, ragSources);

        conversationHistory.push({
          role: 'assistant',
          content: data.reply,
          action_cards: actionCards,
          rag_sources: ragSources,
          timestamp: Date.now()
        });
        saveHistoryToStorage();
      } else {
        const errorBubble = document.createElement('div');
        errorBubble.className = 'chat-bubble bot';
        errorBubble.style.borderColor = '#FECACA';
        errorBubble.style.color = '#991B1B';
        errorBubble.textContent = data.message || 'দুঃখিত, সংযোগে সাময়িক সমস্যা হয়েছে। আবার চেষ্টা করুন।';
        messagesBox.insertBefore(errorBubble, typingIndicator);
      }
    } catch (err) {
      typingIndicator.classList.remove('active');
      const errorBubble = document.createElement('div');
      errorBubble.className = 'chat-bubble bot';
      errorBubble.style.color = '#991B1B';
      errorBubble.textContent = 'নেটওয়ার্ক সংযোগ বিঘ্নিত হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।';
      messagesBox.insertBefore(errorBubble, typingIndicator);
    }

    scrollToBottom();
  }

  // Expose helper so Dashboard / other buttons can launch chatbot with a prompt
  window.MedCoreChatbot = {
    openWithPrompt: function (promptText) {
      chatWindow.classList.add('active');
      if (promptText) {
        sendMessage(promptText);
      } else {
        chatInput.focus();
      }
    }
  };

  launchBtn.addEventListener('click', () => {
    chatWindow.classList.toggle('active');
    if (chatWindow.classList.contains('active')) {
      chatInput.focus();
      scrollToBottom();
    }
  });

  closeBtn.addEventListener('click', () => {
    chatWindow.classList.remove('active');
  });

  refreshBtn.addEventListener('click', () => {
    if (confirm('নতুন চ্যাট শুরু করতে পূর্বের মেসেজ মুছে ফেলবেন?')) {
      conversationHistory = [];
      try {
        sessionStorage.removeItem(getActiveStorageKey());
        sessionStorage.removeItem(STORAGE_PREFIX + 'guest');
        sessionStorage.removeItem(SESSION_WELCOMED_KEY);
      } catch (e) {}

      messagesBox.querySelectorAll('.chat-bubble').forEach(b => {
        if (b.id !== 'mc-welcome-bubble') b.remove();
      });
      const welcome = document.getElementById('mc-welcome-bubble');
      if (welcome) welcome.style.display = 'block';
      scrollToBottom();
    }
  });

  messagesBox.addEventListener('click', (e) => {
    const pill = e.target.closest('.chat-prompt-pill');
    if (pill) {
      const query = pill.getAttribute('data-query');
      if (query) sendMessage(query);
    }
  });

  chatForm.addEventListener('submit', (e) => {
    e.preventDefault();
    const text = chatInput.value.trim();
    if (text) {
      sendMessage(text);
      chatInput.value = '';
    }
  });

  // Voice input inside chatbot
  let chatVoiceRec = null;
  micBtn.addEventListener('click', () => {
    const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
    if (!SR) {
      alert('ভয়েস ইনপুটের জন্য Chrome বা Edge ব্রাউজার ব্যবহার করুন।');
      return;
    }
    if (chatVoiceRec) {
      chatVoiceRec.stop();
      return;
    }
    chatVoiceRec = new SR();
    chatVoiceRec.lang = 'bn-BD,en-US';
    chatVoiceRec.continuous = false;
    chatVoiceRec.interimResults = true;
    chatVoiceRec.onstart = () => micBtn.classList.add('listening');
    chatVoiceRec.onresult = (ev) => {
      let txt = '';
      for (let i = 0; i < ev.results.length; i++) {
        txt += ev.results[i][0].transcript;
      }
      chatInput.value = txt.trim();
    };
    chatVoiceRec.onend = chatVoiceRec.onerror = () => {
      micBtn.classList.remove('listening');
      chatVoiceRec = null;
    };
    chatVoiceRec.start();
  });

  if (urlParams.get('chat') === 'open' || urlParams.get('chat_open') === '1') {
    chatWindow.classList.add('active');
    chatInput.focus();
  }

  syncAuthStatus();
})();
