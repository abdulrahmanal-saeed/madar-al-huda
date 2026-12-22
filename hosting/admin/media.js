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

  // Links: the same «again until finished».
  for (const form of document.querySelectorAll('form[data-media-links]')) {
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const line = form.querySelector('[role=status]');
      form.querySelector('button').disabled = true;
      try {
        for (;;) {
          const answer = await post(form);
          line.textContent = t(`الباقي ${answer.left}`, `${answer.left} left`);
          if (answer.left === 0 || answer.checked === 0) break;
        }
        window.location.reload();
      } catch (failure) {
        line.textContent = failure.message;
        form.querySelector('button').disabled = false;
      }
    });
  }

  // ---- Upload queue: one file after another, in parts. A file that fails does not stop the others and is tried again alone.
  const upload = document.querySelector('form[data-media-upload]');
  if (upload && window.madarBuilderSha256) {
    upload.hidden = false;
    const list = upload.querySelector('[data-media-queue]');
    const tools = upload.querySelector('[data-media-queue-tools]');
    const pause = upload.querySelector('[data-media-pause]');
    const retry = upload.querySelector('[data-media-retry]');
    const reload = upload.querySelector('[data-media-reload]');
    const queue = [];
    let paused = false;
    let running = false;
    let wake = null;

    const say = (item, state, text) => {
      item.state = state;
      item.row.dataset.state = state;
      item.line.textContent = text;
    };
    const waitWhilePaused = async (item) => {
      while (paused && !item.stopped) {
        const was = item.line.textContent;
        item.line.textContent = t('متوقف مؤقتًا', 'Paused');
        await new Promise((go) => { wake = go; });
        item.line.textContent = was;
      }
      if (item.stopped) throw new Error(t('أُلغي', 'Cancelled'));
    };
    // A part whose sending failed is sent again a few times; a refusal by the server is final.
    const send = async (item, fields) => {
      for (let left = 4; ; left--) {
        await waitWhilePaused(item);
        try {
          return await post(upload, { ...fields, files: '' });
        } catch (failure) {
          if (left === 0 || !(failure instanceof TypeError)) throw failure;
          say(item, 'sending', t('انقطع الاتصال، إعادة المحاولة…', 'Connection lost, trying again…'));
          await new Promise((go) => { setTimeout(go, 1500); });
        }
      }
    };
    const one = async (item) => {
      const { file, bar } = item;
      if (!item.hash) {
        say(item, 'hashing', t('حساب البصمة…', 'Working out the digest…'));
        item.hash = await window.madarBuilderSha256(file, (part) => { bar.value = part * 100; });
      }
      const start = () => send(item, { action: 'media_upload_start', name: file.name, bytes: file.size, sha256: item.hash });
      let open = await start();
      if (!open.duplicate) {
        item.uploadId = open.uploadId;
        for (let at = open.received; at < file.size;) {
          say(item, 'sending', `${Math.floor((at / file.size) * 100)}%`);
          bar.value = (at / file.size) * 100;
          at = (await send(item, { action: 'media_upload_chunk', uploadId: open.uploadId, offset: at, chunk: file.slice(at, at + open.chunkBytes) })).received;
        }
        bar.value = 100;
        say(item, 'checking', t('مطابقة البصمة…', 'Matching the digest…'));
        try {
          open = await send(item, { action: 'media_upload_finish', uploadId: open.uploadId });
        } catch (failure) {
          if (!(failure instanceof TypeError)) throw failure;
          open = await start();   // the file may have been stored and only the answer lost
          if (!open.duplicate) throw failure;
          open = { asset: open.duplicate };
        }
      }
      item.uploadId = null;
      say(item, 'done', '');
      const link = document.createElement('a');
      link.href = `./?section=media_center&id=${encodeURIComponent(open.duplicate || open.asset)}`;
      link.textContent = open.duplicate ? t('موجود من قبل، افتحه', 'Already here, open it') : t('تم، افتحه', 'Done, open it');
      item.line.append(link);
      item.stop.remove();
    };
    const run = async () => {
      if (running) return;
      running = true;
      for (;;) {
        const item = queue.find((entry) => entry.state === 'waiting');
        if (!item) break;
        try {
          await one(item);
        } catch (failure) {
          say(item, item.stopped ? 'cancelled' : 'failed', failure instanceof TypeError ? t('تعذّر الاتصال', 'The connection failed') : failure.message);
        }
        retry.hidden = !queue.some((entry) => entry.state === 'failed');
      }
      running = false;
      reload.hidden = !queue.some((entry) => entry.state === 'done');
    };
    const add = (file) => {
      const row = document.createElement('li');
      const name = document.createElement('bdi');
      const bar = document.createElement('progress');
      const line = document.createElement('span');
      const stop = document.createElement('button');
      name.textContent = file.name;
      bar.max = 100;
      bar.value = 0;
      bar.setAttribute('aria-label', file.name);
      stop.type = 'button';
      stop.className = 'quiet';
      stop.textContent = t('إلغاء', 'Cancel');
      const item = { file, row, bar, line, stop, state: 'waiting', hash: '', uploadId: null, stopped: false };
      stop.addEventListener('click', async () => {
        item.stopped = true;
        if (item.state === 'waiting' || item.state === 'failed') say(item, 'cancelled', t('أُلغي', 'Cancelled'));
        stop.remove();
        if (wake) wake();
        if (item.uploadId) await post(upload, { action: 'media_upload_cancel', uploadId: item.uploadId, files: '' }).catch(() => {});
      });
      row.append(name, bar, line, stop);
      say(item, 'waiting', t('في الانتظار', 'Waiting'));
      list.append(row);
      queue.push(item);
    };
    const take = (files) => {
      for (const file of files) add(file);
      tools.hidden = queue.length === 0;
      run();
    };
    upload.elements.files.addEventListener('change', () => { const files = [...upload.elements.files.files]; upload.elements.files.value = ''; take(files); });
    upload.addEventListener('submit', (event) => event.preventDefault());
    upload.addEventListener('dragover', (event) => event.preventDefault());
    upload.addEventListener('drop', (event) => { event.preventDefault(); take([...event.dataTransfer.files]); });
    pause.addEventListener('click', () => {
      paused = !paused;
      pause.textContent = paused ? t('أكمل', 'Continue') : t('إيقاف مؤقت', 'Pause');
      if (!paused && wake) wake();
    });
    retry.addEventListener('click', () => {
      for (const item of queue) if (item.state === 'failed') say(item, 'waiting', t('في الانتظار', 'Waiting'));
      retry.hidden = true;
      run();
    });
    window.addEventListener('beforeunload', (event) => { if (running) event.preventDefault(); });
  }

  // ---- Downloading several files: each is its own download, so one that fails does not lose the others.
  const bulk = document.querySelector('form[data-media-bulk]');
  const download = bulk && bulk.querySelector('[data-media-download]');
  if (download) {
    download.hidden = false;
    const line = bulk.querySelector('[data-media-bulk-line]');
    download.addEventListener('click', async () => {
      const chosen = [...bulk.querySelectorAll('input[data-url]:checked')];
      if (chosen.length === 0) { line.textContent = t('حدّد ملفًا أولًا.', 'Select a file first.'); return; }
      download.disabled = true;
      const failed = [];
      for (const [n, box] of chosen.entries()) {
        line.textContent = `${n + 1} / ${chosen.length}`;
        // Asked first without the body, so a missing file is reported by name instead of saving an error page.
        const there = await fetch(box.dataset.url, { method: 'HEAD', credentials: 'same-origin' }).then((r) => r.ok, () => false);
        if (!there) { failed.push(box.dataset.name); continue; }
        const link = document.createElement('a');
        link.href = box.dataset.url;
        link.download = '';
        document.body.append(link);
        link.click();
        link.remove();
        box.checked = false;
        await new Promise((go) => { setTimeout(go, 700); });
      }
      line.textContent = t(`بدأ تنزيل ${chosen.length - failed.length} ملف.`, `${chosen.length - failed.length} downloads started.`)
        + (failed.length ? t(' تعذّر: ', ' Failed: ') + failed.join('، ') : '');
      download.disabled = false;
    });
  }
})();
