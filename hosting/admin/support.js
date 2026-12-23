'use strict';
const en = document.documentElement.lang === 'en';
const t = (ar, english) => (en ? english : ar);
const byId = (id) => document.getElementById(id);
const states = {
  new: t('وصلنا ولم نبدأ فيه بعد', 'Received, not started yet'),
  checking: t('نفحصه الآن', 'We are looking at it'),
  waiting: t('ننتظر إجابتك', 'We are waiting for your answer'),
  solved: t('تم الحل', 'Solved'),
  closed: t('انتهى', 'Closed'),
};
const errors = {
  not_found: t('الرقم أو الرمز غير صحيح.', 'The number or the code is not right.'),
  later: t('محاولات كثيرة. انتظر ساعة ثم أعد المحاولة.', 'Too many tries. Wait an hour, then try again.'),
  code: t('الرمز غير صحيح أو انتهى وقته.', 'The code is not right or has expired.'),
  not_waiting: t('هذا الطلب لا ينتظر إجابة الآن.', 'This request is not waiting for an answer now.'),
  long: t('النص أطول من المسموح.', 'The text is too long.'),
};
const status = byId('follow-status');
const when = (at) => new Intl.DateTimeFormat(en ? 'en' : 'ar-EG', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(at * 1000));
const words = (line) => ({
  opened: t('وصلنا طلبك.', 'We received your message.'),
  finished: t('انتهى طلب الخصوصية. قد تبقى نسخة احتياطية قديمة حتى تُستبدل.', 'Your privacy request is finished. An older backup copy may remain until it is replaced.'),
  status: states[line.status] || '',
  reply: t('رد مدار الهدى: ', 'Reply from Madar Al-Huda: ') + (line.text || ''),
  answer: t('كتبتَ: ', 'You wrote: ') + (line.text || ''),
}[line.kind] || '');

function draw(ticket) {
  byId('ticket-ref').textContent = ticket.ref;
  byId('ticket-state').textContent = states[ticket.status] || '';
  byId('ticket-lines').replaceChildren(...ticket.lines.map((line) => {
    const item = document.createElement('li');
    const time = document.createElement('small');
    time.textContent = when(line.at);
    const text = document.createElement('div');
    text.className = 'line';
    text.dir = 'auto';
    text.textContent = words(line);
    item.append(time, text);
    return item;
  }));
  byId('ticket-verify').hidden = !ticket.verify;
  byId('ticket-answer').hidden = !ticket.answer;
  byId('ticket').hidden = false;
}

async function ask(form, extra, done) {
  const button = form.querySelector('button');
  if (button.disabled) return;
  button.disabled = true;
  status.textContent = t('لحظة…', 'One moment…');
  try {
    const response = await fetch('/admin/?ticket=1', {
      method: 'POST',
      credentials: 'omit',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ ref: byId('follow-ref').value, code: byId('follow-code').value, ...extra }),
    });
    const body = await response.json();
    if (body.ok !== true) {
      status.textContent = errors[body.error] || t('تعذّر الطلب. حاول لاحقًا.', 'The request failed. Try again later.');
      if (body.error === 'not_found') byId('ticket').hidden = true;
      return;
    }
    draw(body.ticket);
    status.textContent = done;
    if (extra.verify === undefined && extra.answer === undefined) byId('ticket').focus();
    else form.reset();
  } catch (_) {
    status.textContent = t('لا يوجد اتصال. حاول مرة أخرى.', 'No connection. Try again.');
  } finally {
    button.disabled = false;
  }
}

// The number may come after the #, which the browser does not send. The code never does.
const given = decodeURIComponent(location.hash.slice(1));
if (/^[A-Za-z0-9-]{6,20}$/.test(given)) {
  byId('follow-ref').value = given;
  byId('other-language').href += '#' + given;
}
byId('follow').addEventListener('submit', (event) => { event.preventDefault(); ask(event.target, {}, ''); });
byId('ticket-verify').addEventListener('submit', (event) => {
  event.preventDefault();
  ask(event.target, { verify: byId('verify-code').value }, t('تأكدنا أن البريد لك. سنكمل طلبك.', 'We confirmed that the address is yours. We will continue with your request.'));
});
byId('ticket-answer').addEventListener('submit', (event) => {
  event.preventDefault();
  ask(event.target, { answer: byId('answer-text').value }, t('وصلت إجابتك.', 'Your answer arrived.'));
});
