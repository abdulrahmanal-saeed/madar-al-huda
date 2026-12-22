'use strict';
/* Uploads a lesson file (academy-admin-builder-view.php) or an original file of a mushaf (quran-m4-admin.php) in chunks, with its SHA-256 worked out first so the
   server can tell a damaged file from a good one. A chunk that fails is sent again from where the server stopped. */
(function () {
  const K = new Uint32Array(64);
  const start = new Uint32Array(8);
  (function () {   // the constants of SHA-256: fractions of the roots of the first primes
    const part = (x) => ((x - Math.floor(x)) * 4294967296) | 0;
    let n = 0;
    for (let p = 2; n < 64; p++) {
      let prime = true;
      for (let d = 2; d * d <= p; d++) if (p % d === 0) { prime = false; break; }
      if (!prime) continue;
      if (n < 8) start[n] = part(Math.sqrt(p));
      K[n++] = part(Math.cbrt(p));
    }
  })();
  const block = (h, w, bytes, at) => {
    for (let i = 0; i < 16; i++) w[i] = (bytes[at + 4 * i] << 24) | (bytes[at + 4 * i + 1] << 16) | (bytes[at + 4 * i + 2] << 8) | bytes[at + 4 * i + 3];
    for (let i = 16; i < 64; i++) {
      const x = w[i - 15], y = w[i - 2];
      w[i] = (w[i - 16] + w[i - 7] + (((x >>> 7) | (x << 25)) ^ ((x >>> 18) | (x << 14)) ^ (x >>> 3)) + (((y >>> 17) | (y << 15)) ^ ((y >>> 19) | (y << 13)) ^ (y >>> 10))) | 0;
    }
    let [a, b, c, d, e, f, g, z] = h;
    for (let i = 0; i < 64; i++) {
      const t = (z + (((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7))) + ((e & f) ^ (~e & g)) + K[i] + w[i]) | 0;
      const u = ((((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10))) + ((a & b) ^ (a & c) ^ (b & c))) | 0;
      z = g; g = f; f = e; e = (d + t) | 0; d = c; c = b; b = a; a = (t + u) | 0;
    }
    h[0] += a; h[1] += b; h[2] += c; h[3] += d; h[4] += e; h[5] += f; h[6] += g; h[7] += z;
  };
  const sha256 = async (file, tell) => {
    const h = Uint32Array.from(start), w = new Int32Array(64), size = 4 * 1024 * 1024;   // a multiple of 64
    for (let at = 0; at + 64 <= file.size; at += size) {
      const bytes = new Uint8Array(await file.slice(at, Math.min(at + size, file.size - (file.size % 64))).arrayBuffer());
      for (let i = 0; i < bytes.length; i += 64) block(h, w, bytes, i);
      tell(at / file.size);
    }
    const rest = new Uint8Array(await file.slice(file.size - (file.size % 64)).arrayBuffer());
    const tail = new Uint8Array(rest.length < 56 ? 64 : 128);
    tail.set(rest);
    tail[rest.length] = 0x80;
    const view = new DataView(tail.buffer);
    view.setUint32(tail.length - 8, Math.floor(file.size / 536870912));
    view.setUint32(tail.length - 4, (file.size * 8) >>> 0);
    for (let i = 0; i < tail.length; i += 64) block(h, w, tail, i);
    return Array.from(h, (x) => x.toString(16).padStart(8, '0')).join('');
  };
  window.madarBuilderSha256 = sha256;   // also used by media.js; checked by hosting/tests/academy_builder_js_test.php
  const form = document.querySelector('[data-builder-upload]');
  if (!form) return;
  form.hidden = false;
  const mushaf = form.dataset.start === 'qr_upload_start';
  const target = form.getAttribute('action');   // not form.action: the form has a field of that name, which hides it
  const status = form.querySelector('[role=status]');
  const bar = form.querySelector('progress');
  const post = async (fields, tries) => {
    const body = new FormData();
    body.append('csrf', form.elements.csrf.value);
    for (const [name, value] of Object.entries(fields)) body.append(name, value);
    try {
      const answer = await fetch(target, { method: 'POST', body, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
      const json = await answer.json();
      if (!answer.ok || json.ok === false) throw Object.assign(new Error(json.message || 'رفض الخادم الطلب.'), { final: true });
      return json;
    } catch (failure) {
      if (failure.final || tries <= 0) throw failure;
      await new Promise((go) => setTimeout(go, 1500));
      return post(fields, tries - 1);
    }
  };
  const seconds = (file) => new Promise((done) => {
    const media = document.createElement(file.type.startsWith('video') ? 'video' : 'audio');
    const url = URL.createObjectURL(file);
    const end = (value) => { URL.revokeObjectURL(url); done(value); };
    media.preload = 'metadata';
    media.onloadedmetadata = () => end(Number.isFinite(media.duration) ? String(Math.round(media.duration)) : '');
    media.onerror = () => end('');
    media.src = url;
  });
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const file = form.elements.file.files[0];
    if (!file) return;
    const button = form.querySelector('button');
    button.disabled = true;
    bar.hidden = false;
    try {
      status.textContent = 'حساب بصمة الملف…';
      const hash = await sha256(file, (part) => { bar.value = part * 100; });
      const open = await post(mushaf
        ? { action: form.dataset.start, key: form.elements.key.value, kind: form.elements.kind.value, bytes: file.size, sha256: hash }
        : { action: 'academy_cat_media_start', lesson: form.dataset.builderUpload, language: form.elements.language.value, type: form.elements.type.value, bytes: file.size, sha256: hash }, 2);
      status.textContent = 'رفع الملف…';
      for (let at = open.received; at < file.size;) {
        try {
          at = (await post({ action: mushaf ? form.dataset.chunk : 'academy_media_chunk', uploadId: open.uploadId, offset: at, chunk: file.slice(at, at + open.chunkBytes) }, 4)).received;
        } catch (failure) {
          // The chunk had arrived and only its answer was lost: go on from what the server holds.
          const held = Number((/المستلَم حتى الآن: (\d+)/.exec(failure.message) || [])[1]);
          if (!(held > at)) throw failure;
          at = held;
        }
        bar.value = (at / file.size) * 100;
      }
      await post(mushaf ? { action: form.dataset.finish, uploadId: open.uploadId } : { action: 'academy_cat_media_finish', uploadId: open.uploadId, duration: await seconds(file) }, 0);
      location.assign(target);
    } catch (failure) {
      status.textContent = 'لم يُرفع الملف: ' + failure.message;
      button.disabled = false;
      bar.hidden = true;
    }
  });
})();
