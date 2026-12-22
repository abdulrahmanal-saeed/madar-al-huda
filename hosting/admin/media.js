// M5: the media center. Every form here also works without this script; the script only repeats a step until it is finished and
// shows how far it is.
(() => {
  'use strict';
  const en = document.documentElement.lang === 'en';
  const t = (ar, english) => (en ? english : ar);

  const post = async (form, extra = {}) => {
    const body = new FormData(form);
    for (const [name, value] of Object.entries(extra)) body.set(name, value);
    const response = await fetch(form.getAttribute('action'),   // not form.action: a field of that name hides it
      { method: 'POST', body, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
    const answer = await response.json().catch(() => null);
    if (!answer || answer.ok === false || !response.ok) throw new Error((answer && answer.message) || t('تعذّر الاتصال. حاول مرة أخرى.', 'The connection failed. Try again.'));
    return answer;
  };

  for (const form of document.querySelectorAll('form[data-media-steps]')) {
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const line = document.querySelector('[data-media-progress]');
      const buttons = document.querySelectorAll('form[data-media-steps] button');
      buttons.forEach((button) => { button.disabled = true; });
      try {
        for (;;) {
          const answer = await post(form);
          if (form.dataset.mediaSteps === 'scan') {
            line.textContent = t(`الفحص: ${answer.done} من ${answer.total}`, `Scan: ${answer.done} of ${answer.total}`) + (answer.next ? ` — ${answer.next}` : '');
            if (answer.status !== 'running') break;
          } else {
            line.textContent = t(`البصمات: الباقي ${answer.left}`, `Digests: ${answer.left} left`);
            if (answer.left === 0 || answer.checked === 0) break;
          }
        }
        window.location.reload();
      } catch (failure) {
        line.textContent = failure.message;
        buttons.forEach((button) => { button.disabled = false; });
      }
    });
  }
})();
