/* Keeps the patient's serial and lab progress current while the page is open. */
(function () {
  const queue = document.querySelector('[data-live-queue]');
  const labs = document.querySelectorAll('[data-live-lab]');
  if (!queue && !labs.length) return;
  const url = (window.MEDCORE_APP_URL || '') + '/api/patient/live.php';
  const put = function (el, html) {
    if (typeof html !== 'string' || el.dataset.last === html) return;
    if (el.dataset.last !== undefined) el.innerHTML = html;
    el.dataset.last = html;
  };
  let busy = false;
  const check = async function () {
    if (busy || document.hidden) return;
    busy = true;
    try {
      const res = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });
      if (res.status === 401) { clearInterval(timer); return; }
      const data = await res.json();
      if (queue) put(queue, data.queue);
      labs.forEach(function (el) { put(el, data.labs[el.dataset.liveLab]); });
    } catch (e) { /* offline for a moment: try again next time */ } finally { busy = false; }
  };
  const timer = setInterval(check, 15000);
  document.addEventListener('visibilitychange', check);
  check();
})();
