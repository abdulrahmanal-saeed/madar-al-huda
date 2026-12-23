'use strict';
const form = document.getElementById('privacy-request');
const button = form.querySelector('button');
const status = document.getElementById('request-status');
button.disabled = false;
form.addEventListener('submit', async (event) => {
  event.preventDefault();
  if (button.disabled) return;
  button.disabled = true;
  status.textContent = 'جارٍ الإرسال… / Sending…';
  try {
    const kind = document.getElementById('request-kind').value;
    const contact = document.getElementById('request-email').value.trim();
    const detail = document.getElementById('request-message').value.trim();
    const response = await fetch('/admin/?report=1', {
      method: 'POST',
      credentials: 'omit',
      headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({
        kind: 'problem',
        message: '[Privacy request: ' + kind + ']\n' + detail,
        contact,
        app: 'Privacy website'
      })
    });
    const receipt = await response.json();
    if (!response.ok || receipt.ok !== true) throw new Error('request failed');
    form.reset();
    status.textContent = 'تم استلام طلبك للمراجعة. / Your request has been received for review.';
    // The number and code are shown once: they are how the request is followed and how the account's owner is confirmed.
    if (typeof receipt.ref === 'string' && typeof receipt.code === 'string') {
      const line = (text) => { const p = document.createElement('p'); p.textContent = text; status.append(p); return p; };
      line('رقم المتابعة / Follow-up number: ' + receipt.ref);
      line('الرمز السري / Secret code: ' + receipt.code);
      line('احفظهما الآن، فلن يظهرا مرة أخرى. / Keep both now; they are not shown again.');
      const link = document.createElement('a');
      link.href = '/admin/?support=1#' + encodeURIComponent(receipt.ref);
      link.textContent = 'تابع طلبك / Follow your request';
      line('').append(link);
    }
  } catch (_) {
    status.textContent = 'تعذّر إرسال الطلب. حاول مرة أخرى لاحقًا. / Could not send the request. Please try again later.';
  } finally {
    button.disabled = false;
  }
});
