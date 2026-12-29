// Uploads several recordings one after another, and imports Google Drive
// links, showing the progress of each. Without this script the forms still
// post normally.
'use strict';

const menu = document.querySelector('.menu-toggle');
const sidebar = document.querySelector('#admin-sidebar');
if (menu && sidebar) {
  const setMenuOpen = (open) => {
    sidebar.toggleAttribute('data-collapsed', !open);
    menu.setAttribute('aria-expanded', String(open));
  };
  setMenuOpen(false);
  menu.hidden = false;
  menu.addEventListener('click', () => setMenuOpen(menu.getAttribute('aria-expanded') !== 'true'));
  sidebar.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && menu.getAttribute('aria-expanded') === 'true' && menu.getClientRects().length) {
      setMenuOpen(false);
      menu.focus();
    }
  });
}

// Colour mode: light, dark or the system's. Kept in a cookie so the server draws the page in it.
const themeSwitch = document.querySelector('[data-theme-switch]');
if (themeSwitch) {
  const root = document.documentElement;
  const buttons = [...themeSwitch.querySelectorAll('[data-theme-choice]')];
  const mark = () => {
    const chosen = root.dataset.theme ?? '';
    for (const button of buttons) button.setAttribute('aria-pressed', String(button.dataset.themeChoice === chosen));
  };
  for (const button of buttons) {
    button.addEventListener('click', () => {
      const choice = button.dataset.themeChoice;
      if (choice) root.dataset.theme = choice; else delete root.dataset.theme;
      try {
        document.cookie = 'madar_admin_theme=' + choice + '; path=/admin/; max-age=' + (choice ? 31536000 : 0) + '; samesite=lax; secure';
      } catch {
        // Without cookies the choice lasts until the page is left.
      }
      mark();
    });
  }
  mark();
  themeSwitch.hidden = false;
}

// Search every page of the dashboard by name (Ctrl K). Without this script the form opens the results on the home page.
const searchForm = document.querySelector('[data-admin-search]');
const searchInput = searchForm?.querySelector('input[type="search"]');
const searchList = document.querySelector('#admin-search-results');
if (searchForm && searchInput && searchList) {
  const fold = (value) => value.toLowerCase()
    .replace(/[ؐ-ؚـً-ٰٟ]/g, '')
    .replace(/[أإآٱ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي')
    .replace(/\s+/g, ' ').trim();
  const pages = [...document.querySelectorAll('#admin-search-index a')].map((link) => ({
    href: link.getAttribute('href'),
    label: link.textContent.trim(),
    where: link.dataset.place,
    name: fold(link.textContent),
    page: fold(link.dataset.page),
    text: fold(link.textContent + ' ' + link.dataset.words),
  }));
  // As the server ranks them: a name that begins with the word, then a name that holds it, then the rest.
  const rank = (page, word) => (page.name.startsWith(word) || page.page.startsWith(word) ? 0 : (page.name.includes(word) || page.page.includes(word) ? 1 : 2));
  let shown = [];
  let active = -1;
  const close = () => {
    searchList.hidden = true;
    searchInput.setAttribute('aria-expanded', 'false');
    searchInput.removeAttribute('aria-activedescendant');
    active = -1;
  };
  const select = (index) => {
    const options = [...searchList.querySelectorAll('[role="option"]')];
    active = options.length ? (index + options.length) % options.length : -1;
    options.forEach((option, i) => option.setAttribute('aria-selected', String(i === active)));
    if (active >= 0) {
      searchInput.setAttribute('aria-activedescendant', options[active].id);
      options[active].scrollIntoView({ block: 'nearest' });
    }
  };
  const render = () => {
    const words = fold(searchInput.value).split(' ').filter(Boolean);
    searchList.replaceChildren();
    if (!words.length) { close(); return; }
    const seen = new Set();
    shown = pages
      .filter((page) => words.every((word) => page.text.includes(word)) && !seen.has(page.href) && seen.add(page.href))
      .sort((a, b) => rank(a, words[0]) - rank(b, words[0]))
      .slice(0, 10);
    if (!shown.length) {
      const empty = document.createElement('li');
      empty.className = 'empty';
      empty.textContent = document.documentElement.lang === 'en' ? 'No section has this name.' : 'لا يوجد قسم بهذا الاسم.';
      searchList.append(empty);
    }
    shown.forEach((page, i) => {
      const option = document.createElement('li');
      option.id = 'admin-search-option-' + i;
      option.setAttribute('role', 'option');
      option.setAttribute('aria-selected', 'false');
      const title = document.createElement('strong');
      title.textContent = page.label;
      const where = document.createElement('span');
      where.textContent = page.where;
      option.append(title, where);
      option.addEventListener('mousedown', (event) => event.preventDefault());
      option.addEventListener('click', () => { window.location.assign(page.href); });
      searchList.append(option);
    });
    searchList.hidden = false;
    searchInput.setAttribute('aria-expanded', 'true');
    select(0);
  };
  searchInput.addEventListener('input', render);
  searchInput.addEventListener('focus', () => { if (searchInput.value.trim()) render(); });
  searchInput.addEventListener('blur', close);
  searchInput.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      if (searchList.hidden) render();
      select(active + (event.key === 'ArrowDown' ? 1 : -1));
      event.preventDefault();
    } else if (event.key === 'Escape') {
      if (!searchList.hidden) { close(); event.preventDefault(); } else searchInput.blur();
    } else if (event.key === 'Enter' && !searchList.hidden && active >= 0 && shown[active]) {
      event.preventDefault();
      window.location.assign(shown[active].href);
    }
  });
  document.addEventListener('keydown', (event) => {
    if ((event.ctrlKey || event.metaKey) && !event.altKey && (event.code === 'KeyK' || event.key.toLowerCase() === 'k')) {
      event.preventDefault();
      searchInput.focus();
      searchInput.select();
    }
  });
}

// Keyboard commands for the admin shell (M2): / focuses search, Alt+M toggles the menu,
// Alt+T cycles light/dark/auto and Alt+L switches Arabic/English when the language control is present.
document.addEventListener('keydown', (event) => {
  const target = event.target;
  const typing = target instanceof Element && (target.closest('input, textarea, select, [contenteditable="true"]') !== null);
  if (event.key === '/' && !typing && !event.ctrlKey && !event.metaKey && !event.altKey && searchInput) {
    event.preventDefault();
    searchInput.focus();
    return;
  }
  if (!event.altKey || event.ctrlKey || event.metaKey) return;
  const key = event.key.toLowerCase();
  if (key === 'm' && menu) {
    event.preventDefault();
    menu.click();
  } else if (key === 't' && themeSwitch) {
    event.preventDefault();
    const order = ['light', 'dark', ''];
    const choices = [...themeSwitch.querySelectorAll('[data-theme-choice]')];
    const active = choices.find((button) => button.getAttribute('aria-pressed') === 'true');
    const next = order[(order.indexOf(active?.dataset.themeChoice ?? '') + 1) % order.length];
    const button = choices.find((item) => item.dataset.themeChoice === next);
    if (button) button.click();
  } else if (key === 'l') {
    const switcher = document.querySelector('.m2-lang-switch');
    if (switcher) {
      const links = [...switcher.querySelectorAll('a')];
      const next = links.find((link) => link.getAttribute('aria-current') !== 'true');
      if (next) { event.preventDefault(); window.location.assign(next.href); }
    }
  }
});

const contentItems = document.querySelector('[data-content-items]');
const entryFilter = contentItems?.querySelector('[data-entry-filter]');
if (entryFilter) {
  const normalizeTitle = (value) => value.toLowerCase()
    .replace(/[\u0610-\u061a\u0640\u064b-\u065f\u0670]/g, '')
    .replace(/[أإآٱ]/g, 'ا').trim();
  // The whole row (checkbox and link) is hidden, not just the link, so a hidden entry never keeps a visible checkbox.
  const entries = [...contentItems.querySelectorAll('.entry')]
    .map((link) => ({ link: link.closest('[data-entry-row]') ?? link, title: normalizeTitle(link.textContent) }));
  const empty = contentItems.querySelector('[data-entry-empty]');
  entryFilter.closest('label').hidden = false;
  entryFilter.addEventListener('input', () => {
    const query = normalizeTitle(entryFilter.value);
    let found = false;
    for (const { link, title } of entries) {
      link.hidden = !title.includes(query);
      found ||= !link.hidden;
    }
    empty.hidden = found;
  });
}

for (const form of document.querySelectorAll('[data-dua-drive]')) {
  form.addEventListener('submit', () => {
    form.querySelector('[data-dua-drive-button]').disabled = true;
    const status = form.querySelector('[data-dua-drive-status]');
    status.hidden = false;
    status.textContent = 'جارٍ تنزيل التسجيل وحفظه في المسودة…';
  });
}

for (const editor of document.querySelectorAll('[data-repeat-editor]')) {
  const rows = editor.querySelector('[data-repeat-rows]');
  const add = editor.querySelector('[data-repeat-add]');
  const template = editor.querySelector('template');
  const update = () => {
    add.disabled = rows.children.length >= 25;
    for (const button of rows.querySelectorAll('[data-repeat-remove]')) button.hidden = false;
    for (const button of rows.querySelectorAll('[data-repeat-move]')) {
      const row = button.closest('.repeat-step');
      const sibling = button.dataset.repeatMove === 'up' ? row.previousElementSibling : row.nextElementSibling;
      button.disabled = !sibling;
      button.hidden = false;
    }
  };
  add.hidden = false;
  add.addEventListener('click', () => {
    if (rows.children.length >= 25) return;
    rows.append(template.content.cloneNode(true));
    rows.lastElementChild.querySelector('input').focus();
    update();
  });
  rows.addEventListener('click', (event) => {
    const move = event.target.closest('[data-repeat-move]');
    if (move) {
      const row = move.closest('.repeat-step');
      if (move.dataset.repeatMove === 'up' && row.previousElementSibling) {
        rows.insertBefore(row, row.previousElementSibling);
      } else if (move.dataset.repeatMove === 'down' && row.nextElementSibling) {
        rows.insertBefore(row.nextElementSibling, row);
      }
      update();
      (move.disabled ? row.querySelector('[data-repeat-move]:enabled') : move)?.focus();
      return;
    }
    const remove = event.target.closest('[data-repeat-remove]');
    if (!remove) return;
    remove.closest('.repeat-step').remove();
    add.focus();
    update();
  });
  update();
}

(() => {
  const sizeLabel = (bytes) => {
    if (!bytes) return '';
    const mb = bytes / 1048576;
    return mb >= 1 ? `${mb.toFixed(1)} م.ب` : `${Math.max(1, Math.round(bytes / 1024))} ك.ب`;
  };

  /** One row: name, a progress bar and a status line. */
  const row = (box, name) => {
    const item = document.createElement('div');
    item.className = 'upload';
    const title = document.createElement('bdi');
    title.textContent = name;
    const bar = document.createElement('progress');
    bar.max = 1;
    bar.value = 0;
    const status = document.createElement('span');
    status.className = 'upload-status';
    status.textContent = 'في الانتظار';
    item.append(title, bar, status);
    box.append(item);
    return {
      progress(done, total, text) {
        if (total > 0) bar.value = done / total;
        else bar.removeAttribute('value');
        status.textContent = text;
      },
      finish(ok, text) {
        bar.value = ok ? 1 : bar.value;
        item.classList.add(ok ? 'ok' : 'failed');
        status.textContent = text;
      },
    };
  };

  const overall = (box, count) => {
    const item = document.createElement('div');
    item.className = 'upload overall';
    const label = document.createElement('strong');
    const bar = document.createElement('progress');
    bar.max = count;
    bar.value = 0;
    item.append(label, bar);
    box.prepend(item);
    return (done, failed) => {
      bar.value = done;
      label.textContent = `اكتمل ${done} من ${count}` + (failed ? ` · تعذّر ${failed}` : '');
    };
  };

  const send = (form, fields, file, onProgress) =>
    new Promise((resolve) => {
      const data = new FormData();
      for (const [key, value] of Object.entries(fields)) data.append(key, value);
      if (file) data.append('recording', file);
      const request = new XMLHttpRequest();
      // Not form.action: the form has a field named "action", which the
      // browser returns in place of the form's address.
      request.open('POST', form.getAttribute('action') || window.location.href);
      request.setRequestHeader('Accept', 'application/json');
      if (file) {
        request.upload.onprogress = (event) =>
          onProgress(event.loaded, event.lengthComputable ? event.total : 0);
      }
      request.onload = () => {
        let body = {};
        try {
          body = JSON.parse(request.responseText);
        } catch (_) {
          body = { ok: false, message: 'استجابة غير متوقعة من الموقع.' };
        }
        resolve({ ok: request.status < 400 && body.ok === true, message: body.message || '', revision: body.revision });
      };
      request.onerror = () => resolve({ ok: false, message: 'انقطع الاتصال أثناء الرفع.' });
      request.send(data);
    });

  const hidden = (form) => ({
    csrf: form.querySelector('[name=csrf]').value,
    action: form.querySelector('[name=action]').value,
  });

  const lock = (form, locked) => {
    for (const control of form.querySelectorAll('input, textarea, button')) control.disabled = locked;
  };

  // Each successful item advances the exact draft revision, not a fresh
  // revision fetched from elsewhere. Stop on failure or a concurrent edit.
  for (const form of document.querySelectorAll('[data-season-batch]')) {
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const drive = form.dataset.seasonBatch === 'drive';
      const items = drive
        ? form.querySelector('textarea').value.split(/\r?\n/).map((line) => line.trim()).filter(Boolean).map((line) => {
            const [link, ...name] = line.split(/\s+/);
            return { link, name: name.join(' ') };
          })
        : [...form.querySelector('input[type=file]').files];
      const box = form.querySelector('[data-batch-progress]');
      box.hidden = false;
      box.replaceChildren();
      if (!items.length || items.length > 50) {
        box.textContent = 'اختر من ملف واحد إلى ٥٠ ملفًا في كل دفعة.';
        return;
      }
      const fields = Object.fromEntries(new FormData(form));
      delete fields.recording;
      delete fields.links;
      const update = overall(box, items.length);
      const rows = items.map((item) => row(box, drive ? item.name || item.link : item.name));
      const pageForms = [...document.querySelectorAll('[data-season-batch]')];
      for (const other of pageForms) lock(other, true);
      let done = 0;
      let failed = 0;
      update(0, 0);
      for (const [index, item] of items.entries()) {
        const job = [...crypto.getRandomValues(new Uint8Array(16))]
          .map((byte) => byte.toString(16).padStart(2, '0')).join('');
        let polling = drive;
        const watch = async () => {
          while (polling) {
            await new Promise((wait) => setTimeout(wait, 1000));
            if (!polling) break;
            try {
              const response = await fetch('./?job=' + job, { headers: { Accept: 'application/json' } });
              const state = await response.json();
              if (state.state === 'downloading') {
                rows[index].progress(state.received, state.total, sizeLabel(state.received) + (state.total ? ' / ' + sizeLabel(state.total) : ''));
              } else if (state.state === 'checking') {
                rows[index].progress(1, 1, 'جارٍ التحقق من الملف');
              }
            } catch (_) { /* retry next poll */ }
          }
        };
        const watching = watch();
        const result = await send(form, drive ? { ...fields, ...item, job } : fields, drive ? null : item,
          (sent, total) => rows[index].progress(sent, total, total ? Math.round(sent / total * 100) + '٪' : 'جارٍ الرفع'));
        polling = false;
        await watching;
        const ok = result.ok && Number.isSafeInteger(result.revision) && result.revision === Number(fields.revision) + 1;
        rows[index].finish(ok, ok ? 'تم الحفظ في المسودة ✓' : result.message || 'تعذّر تأكيد الحفظ');
        if (!ok) {
          failed++;
          for (const pending of rows.slice(index + 1)) pending.finish(false, 'لم يُرسل — حدّث الصفحة ثم أعد المحاولة');
          update(done, failed);
          break;
        }
        fields.revision = String(result.revision);
        done++;
        update(done, failed);
      }
      // Require reload so no stale revision or outdated episode list is reused.
      const reload = document.createElement('a');
      reload.className = 'button';
      reload.href = window.location.href;
      reload.textContent = 'تحديث قائمة الحلقات';
      box.append(reload);
    });
  }

  const uploadForm = document.getElementById('upload-form');
  const uploadBox = document.getElementById('upload-progress');
  if (uploadForm && uploadBox) {
    uploadForm.addEventListener('submit', async (event) => {
      const input = uploadForm.querySelector('input[type=file]');
      if (!input.files.length) return;
      event.preventDefault();
      const files = [...input.files];
      const fields = hidden(uploadForm);
      uploadBox.hidden = false;
      uploadBox.replaceChildren();
      const update = overall(uploadBox, files.length);
      const rows = files.map((file) => row(uploadBox, `${file.name} · ${sizeLabel(file.size)}`));
      lock(uploadForm, true);
      let done = 0;
      let failed = 0;
      update(0, 0);
      for (const [index, file] of files.entries()) {
        const result = await send(uploadForm, fields, file, (sent, total) =>
          rows[index].progress(sent, total, total ? `${Math.round((sent / total) * 100)}٪` : 'جارٍ الرفع'),
        );
        rows[index].finish(result.ok, result.ok ? 'تم ✓' : result.message);
        if (result.ok) done++;
        else failed++;
        update(done, failed);
      }
      lock(uploadForm, false);
      if (done > 0) {
        const reload = document.createElement('a');
        reload.className = 'button';
        reload.href = window.location.href;
        reload.textContent = 'تحديث قائمة التسجيلات';
        uploadBox.append(reload);
      }
    });
  }

  const driveForm = document.getElementById('drive-form');
  const driveBox = document.getElementById('drive-progress');
  if (driveForm && driveBox) {
    driveForm.addEventListener('submit', async (event) => {
      const lines = driveForm
        .querySelector('textarea')
        .value.split(/\r?\n/)
        .map((line) => line.trim())
        .filter(Boolean);
      if (!lines.length) return;
      event.preventDefault();
      const fields = hidden(driveForm);
      driveBox.hidden = false;
      driveBox.replaceChildren();
      const update = overall(driveBox, lines.length);
      const items = lines.map((line) => {
        const [link, ...rest] = line.split(/\s+/);
        return { link, name: rest.join(' ') };
      });
      const rows = items.map((item) => row(driveBox, item.name || item.link));
      lock(driveForm, true);
      let done = 0;
      let failed = 0;
      update(0, 0);
      for (const [index, item] of items.entries()) {
        const job = [...crypto.getRandomValues(new Uint8Array(16))]
          .map((byte) => byte.toString(16).padStart(2, '0'))
          .join('');
        rows[index].progress(0, 0, 'جارٍ التنزيل على الموقع');
        let polling = true;
        const poll = async () => {
          while (polling) {
            await new Promise((wait) => setTimeout(wait, 1000));
            if (!polling) break;
            try {
              const response = await fetch(`./?job=${job}`, { headers: { Accept: 'application/json' } });
              const state = await response.json();
              if (state.state === 'downloading') {
                rows[index].progress(
                  state.received,
                  state.total,
                  state.total
                    ? `${sizeLabel(state.received)} من ${sizeLabel(state.total)}`
                    : sizeLabel(state.received) || 'جارٍ التنزيل',
                );
              } else if (state.state === 'checking') {
                rows[index].progress(1, 1, 'جارٍ التحقق من الملف');
              }
            } catch (_) {
              // The next poll tries again.
            }
          }
        };
        const watching = poll();
        const result = await send(driveForm, { ...fields, link: item.link, name: item.name, job }, null, () => {});
        polling = false;
        await watching;
        rows[index].finish(result.ok, result.ok ? result.message || 'تم ✓' : result.message);
        if (result.ok) done++;
        else failed++;
        update(done, failed);
      }
      lock(driveForm, false);
      if (done > 0) {
        const reload = document.createElement('a');
        reload.className = 'button';
        reload.href = window.location.href;
        reload.textContent = 'تحديث قائمة التسجيلات';
        driveBox.append(reload);
      }
    });
  }
})();

// Searching long lists: a box with data-filter-select="id" narrows that
// select's options; data-complete-only="id" keeps complete reciters only;
// data-filter-list="selector" hides list items that do not match.
(() => {
  const fold = (text) =>
    text
      .toLowerCase()
      .normalize('NFKD')
      .replace(/[ً-ْٰـ]/g, '')
      .replace(/[أإآٱ]/g, 'ا')
      .replace(/ة/g, 'ه')
      .replace(/ى/g, 'ي');

  const refresh = (select) => {
    const query = fold(document.querySelector(`[data-filter-select="${select.id}"]`)?.value || '');
    const completeOnly = document.querySelector(`[data-complete-only="${select.id}"]`)?.checked;
    for (const option of select.options) {
      option.hidden =
        (query && !fold(option.textContent).includes(query)) ||
        (completeOnly && option.dataset.complete !== '1');
    }
  };
  for (const input of document.querySelectorAll('[data-filter-select], [data-complete-only]')) {
    const select = document.getElementById(input.dataset.filterSelect || input.dataset.completeOnly);
    if (select) input.addEventListener('input', () => refresh(select));
  }
  for (const input of document.querySelectorAll('[data-filter-list]')) {
    input.addEventListener('input', () => {
      const query = fold(input.value);
      for (const item of document.querySelectorAll(input.dataset.filterList)) {
        item.hidden = query !== '' && !fold(item.textContent).includes(query);
      }
    });
  }
})();

for (const fields of document.querySelectorAll('.content-news-fields')) {
  const title = fields.querySelector('[name="news_title"]');
  const body = fields.querySelector('[name="news_body"]');
  const target = fields.querySelector('[name="news_route"]');
  const update = () => {
    fields.querySelector('[data-news-preview-title]').textContent = title.value || 'عنوان الإشعار';
    fields.querySelector('[data-news-preview-body]').textContent = body.value || 'نص الإشعار';
    fields.querySelector('[data-news-preview-action]').textContent = 'افتح · ' + target.selectedOptions[0].textContent;
  };
  fields.addEventListener('input', update);
  update();
}


// Fiqh staging: unsaved-edit guard and explicit citation insertion.
// No network requests, automatic citations, or publication calls.
(() => {
  const form = document.querySelector('[data-fiqh-editor]');
  if (!form) return;
  let dirty = false;
  const status = form.querySelector('[data-fiqh-dirty]');
  const markDirty = () => { dirty = true; status.hidden = false; };
  form.addEventListener('input', markDirty);
  form.addEventListener('change', markDirty);
  form.addEventListener('submit', () => { dirty = false; });
  window.addEventListener('beforeunload', (event) => {
    if (!dirty) return;
    event.preventDefault();
    event.returnValue = '';
  });
  const picker = form.querySelector('[data-fiqh-source-picker]');
  if (!picker) return;
  picker.hidden = false;
  const search = picker.querySelector('[data-fiqh-source-search]');
  const source = picker.querySelector('[data-fiqh-source]');
  const message = picker.querySelector('[data-fiqh-source-status]');
  const normalize = (value) => value.toLowerCase()
    .replace(/[\u0610-\u061a\u0640\u064b-\u065f\u0670]/g, '')
    .replace(/[أإآٱ]/g, 'ا').trim();
  search.addEventListener('input', () => {
    const query = normalize(search.value);
    for (const option of source.options) {
      option.hidden = !!option.value && !normalize(option.textContent).includes(query);
    }
    if (source.selectedOptions[0]?.hidden) source.value = '';
  });
  picker.querySelector('[data-fiqh-add-source]').addEventListener('click', () => {
    const school = picker.querySelector('[data-fiqh-school]').value;
    const ar = picker.querySelector('[data-fiqh-locator-ar]').value.trim();
    const en = picker.querySelector('[data-fiqh-locator-en]').value.trim();
    if (!source.value || !ar || !en) {
      message.textContent = 'اختر المصدر واكتب موضع الاستشهاد باللغتين.';
      return;
    }
    const target = form.elements.namedItem(school + '_details');
    try {
      let details = JSON.parse(target.value || '{}');
      if (Array.isArray(details) && details.length === 0) details = {};
      if (!details || typeof details !== 'object' || Array.isArray(details)) throw new Error('shape');
      const refs = details.sourceReferences ?? [];
      if (!Array.isArray(refs)) throw new Error('shape');
      if (refs.some((ref) => ref?.sourceId === source.value && ref?.locator?.ar === ar && ref?.locator?.en === en)) {
        message.textContent = 'هذا الاستشهاد موجود بالفعل.';
        return;
      }
      details.sourceReferences = [...refs, { sourceId: source.value, locator: { ar, en } }];
      target.value = JSON.stringify(details, null, 2);
      target.dispatchEvent(new Event('structured:refresh'));
      markDirty();
      message.textContent = 'أُضيف المرجع إلى النموذج فقط. احفظ المسودة لتسجيل التغيير.';
    } catch {
      message.textContent = 'راجع JSON الخاص بالمذهب أولًا. لم تتغير البيانات.';
    }
  });
})();


// Draft-only, opt-in autosave. Never retry an ambiguous write or advance a
// publication form's revision; a reload is required before publishing.
(() => {
  const form = document.querySelector('[data-fiqh-editor]');
  const toggle = form?.querySelector('[data-fiqh-autosave]');
  if (!toggle) return;
  const status = form.querySelector('[data-fiqh-autosave-status]');
  const revision = form.elements.namedItem('fiqh_revision');
  const buttons = [...form.querySelectorAll('button[type="submit"], button:not([type])')];
  const reviews = [...document.querySelectorAll('#fiqh-review form')];
  let timer, saving = false, stopped = false, changed = false;
  const snapshot = () => JSON.stringify([...new FormData(form)].filter(([key]) => key !== 'fiqh_revision'));
  let saved = snapshot();
  toggle.closest('[data-fiqh-autosave-option]').hidden = false;
  const blockReview = () => {
    for (const review of reviews) for (const button of review.querySelectorAll('button')) button.disabled = true;
  };
  const schedule = () => {
    clearTimeout(timer);
    if (!toggle.checked || stopped || saving || snapshot() === saved) return;
    timer = setTimeout(save, 1800);
  };
  const stop = (message) => {
    stopped = true;
    toggle.checked = false;
    toggle.disabled = true;
    blockReview();
    status.textContent = message;
  };
  async function save() {
    if (!toggle.checked || stopped || saving || !form.checkValidity() || snapshot() === saved) return;
    const before = snapshot();
    const lease = Number(revision.value);
    const body = new FormData(form);
    body.set('action', 'fiqh_autosave');
    body.set('autosave_enabled', 'yes');
    saving = true;
    buttons.forEach(button => { button.disabled = true; });
    blockReview();
    status.textContent = 'جارٍ حفظ المسودة…';
    try {
      const response = await fetch(form.getAttribute('action'), {method:'POST', body, credentials:'same-origin', headers:{Accept:'application/json'}});
      const result = await response.json();
      if (!response.ok || result.ok !== true || result.id !== form.elements.namedItem('id').value
          || !Number.isSafeInteger(result.revision) || ![lease,lease+1].includes(result.revision)) {
        throw new Error('unconfirmed write');
      }
      revision.value = String(result.revision);
      saved = before;
      changed = changed || result.changed === true;
      status.textContent = 'حُفظت المسودة v' + result.revision + '؛ أعد فتح الصفحة قبل النشر.';
      // Existing unsaved guard stays conservative; clearing it without
      // refreshing the server-rendered review/preview could mislead editors.
    } catch {
      stop('توقف الحفظ التلقائي: تعارض أو تعذّر تأكيد الحفظ. احتفظ بنسخة من مدخلاتك وافتح أحدث إصدار للمقارنة.');
    } finally {
      saving = false;
      buttons.forEach(button => { button.disabled = stopped; });
      if (changed || stopped) blockReview();
      schedule();
    }
  }
  toggle.addEventListener('change', schedule);
  form.addEventListener('input', schedule);
  form.addEventListener('change', schedule);
  form.addEventListener('submit', event => {
    clearTimeout(timer);
    if (saving || stopped) { event.preventDefault(); return; }
    toggle.checked = false;
  });
  // Source and evidence builders update named JSON fields programmatically.
  form.addEventListener('click', event => {
    if (event.target.closest('[data-fiqh-add-source], [data-evidence-add]')) schedule();
  });
})();

// Guided evidence entry; server-side canonical validation remains authoritative.
(() => {
  const form = document.querySelector('[data-fiqh-editor]');
  const builder = form?.querySelector('[data-fiqh-evidence-builder]');
  if (!builder) return;
  const get = key => builder.querySelector('[data-evidence-' + key + ']');
  const text = key => ({
    ar: builder.querySelector('[data-evidence-field="' + key + '_ar"]').value.trim(),
    en: builder.querySelector('[data-evidence-field="' + key + '_en"]').value.trim()
  });
  const type = get('type');
  const sync = () => {
    get('quran').hidden = type.value !== 'quran';
    get('hadith').hidden = type.value !== 'hadith';
  };
  builder.hidden = false;
  type.addEventListener('change', sync);
  sync();
  get('add').addEventListener('click', () => {
    const id = get('id').value.trim(), source = get('source').value;
    const status = get('status');
    if (!/^[a-z0-9][a-z0-9_-]{0,95}$/.test(id)) {
      status.textContent = 'أدخل معرّفًا صحيحًا للدليل.'; return;
    }
    try {
      const target = form.elements.namedItem('evidence');
      const list = JSON.parse(target.value || '[]');
      if (!Array.isArray(list) || list.some(item => item?.id === id)) throw new Error('duplicate or shape');
      const entry = {id, type:type.value, text:text('text'), reference:text('reference'), explanation:text('explanation'), sourceIds:source?[source]:[]};
      if (type.value === 'quran') {
        const [surah,firstAyah,lastAyah] = ['surah','first','last'].map(key => Number(get(key).value));
        if (![surah,firstAyah,lastAyah].every(Number.isSafeInteger) || surah<1 || surah>114 || firstAyah<1 || lastAyah<firstAyah) throw new Error('range');
        entry.quranLocator = {surah,firstAyah,lastAyah};
      }
      if (type.value === 'hadith') {
        entry.grading = text('grading');
        entry.gradingAttribution = text('gradingAttribution');
        entry.hadithLocator = {number:text('number'), book:text('book'), chapter:text('chapter'), editionLocator:text('editionLocator')};
        if (source) entry.hadithLocator.collectionSourceId=source;
      }
      target.value = JSON.stringify([...list,entry],null,2);
      target.dispatchEvent(new Event('structured:refresh'));
      target.dispatchEvent(new Event('input',{bubbles:true}));
      status.textContent = 'أُضيف إلى النموذج. راجع النص والمصدر قبل الحفظ.';
    } catch {
      status.textContent = 'راجع معرّف الدليل أو حدود الآيات أو JSON. لم يُضف شيء.';
    }
  });
})();

// Navigate a validation path to the corresponding editor field or JSON section.
document.addEventListener('click', event => {
  const link = event.target.closest('[data-fiqh-error]');
  const form = document.querySelector('[data-fiqh-editor]');
  if (!link || !form) return;
  const parts = link.dataset.fiqhError.split('.');
  let name = parts[0];
  if (name === 'positions' && parts[1]) {
    name = ['ruling','explanation','reasoning'].includes(parts[2])
      ? parts[1] + '_' + parts[2] + '_ar' : parts[1] + '_details';
  } else if (['title','summary','introduction','scope','scholarlySummary'].includes(name)) {
    name += '_ar';
  }
  const field = form.elements.namedItem(name);
  if (!(field instanceof HTMLElement)) return;
  event.preventDefault();
  for (let parent = field.parentElement; parent; parent = parent.parentElement) {
    if (parent.tagName === 'DETAILS') parent.open = true;
  }
  field.scrollIntoView({block:'center'});
  field.focus();
});

// Fiqh bulk publishing: a «select all ready» toggle for the issue list.
for (const form of document.querySelectorAll('form.fiqh-bulk')) {
  const boxes = [...form.querySelectorAll('input[name="issues[]"]:not(:disabled)')];
  const submit = form.querySelector('button.primary');
  if (!boxes.length || !submit) continue;
  const toggle = document.createElement('button');
  toggle.type = 'button';
  const label = () => {
    const all = boxes.every((box) => box.checked);
    toggle.textContent = all ? 'إلغاء التحديد' : `تحديد كل الجاهز (${boxes.length})`;
  };
  toggle.addEventListener('click', () => {
    const all = boxes.every((box) => box.checked);
    for (const box of boxes) box.checked = !all;
    label();
  });
  for (const box of boxes) box.addEventListener('change', label);
  label();
  form.insertBefore(toggle, form.querySelector('.row'));
}

// Library cards: ▲/▼ reorder the kinds and renumber their hidden order fields.
for (const list of document.querySelectorAll('[data-promo-list]')) {
  const renumber = () => {
    list.querySelectorAll('[data-promo-item]').forEach((item, index) => {
      item.querySelector('[data-promo-order]').value = String(index + 1);
    });
  };
  list.addEventListener('click', (event) => {
    const button = event.target.closest('[data-promo-move]');
    if (!button) return;
    const item = button.closest('[data-promo-item]');
    if (button.dataset.promoMove === '-1' && item.previousElementSibling) {
      list.insertBefore(item, item.previousElementSibling);
    } else if (button.dataset.promoMove === '1' && item.nextElementSibling) {
      list.insertBefore(item.nextElementSibling, item);
    }
    renumber();
    button.focus();
  });
}


// Structured editors: a JSON field marked data-structured is shown as a form of labelled fields.
// The JSON stays one press away, and the form only rewrites the field after an edit, so an
// untouched record is sent exactly as the server gave it. Nothing here saves or sends anything.
(() => {
  const LABELS = {
    ar: 'العربية', en: 'English', id: 'المعرّف', title: 'العنوان', name: 'الاسم', text: 'النص', description: 'الوصف',
    summary: 'الملخص', note: 'ملاحظة', notes: 'ملاحظات', explanation: 'الشرح', meaning: 'المعنى', word: 'الكلمة',
    words: 'معاني الكلمات', benefits: 'الفوائد', topics: 'الموضوعات', topic: 'الموضوع', gradings: 'أحكام العلماء',
    grading: 'الحكم', grade: 'الحكم', grader: 'صاحب الحكم', gradingAttribution: 'صاحب الحكم', references: 'المراجع',
    reference: 'المرجع', sourceReferences: 'مراجع المصادر', source: 'المصدر', sources: 'المصادر', sourceId: 'معرّف المصدر',
    locator: 'الموضع', page: 'الصفحة', volume: 'الجزء', number: 'الرقم', book: 'الكتاب', bookId: 'معرّف الكتاب',
    chapter: 'الباب', chapterId: 'معرّف الباب', edition: 'الطبعة', editionLocator: 'الطبعة والموضع', url: 'الرابط',
    type: 'النوع', kind: 'النوع', order: 'الترتيب', displayOrder: 'الترتيب', language: 'اللغة', narrator: 'الراوي',
    narrators: 'الرواة', entries: 'المواضع', isnad: 'الإسناد', takhrij: 'التخريج', intro: 'مقدمة', editorNote: 'ملاحظة تحريرية',
    conditions: 'الشروط', exceptions: 'الاستثناءات', otherOpinions: 'الأقوال الأخرى', opinions: 'الأقوال', evidence: 'الأدلة',
    ruling: 'القول', reasoning: 'التعليل', keywords: 'الكلمات المفتاحية', relatedIssueIds: 'مسائل ذات صلة',
    relatedCategoryIds: 'تصنيفات ذات صلة', targetType: 'نوع الهدف', targetId: 'معرّف الهدف', sourceHadithId: 'الحديث',
    sourceType: 'نوع المصدر', relationType: 'نوع العلاقة', relation: 'العلاقة', status: 'الحالة', slug: 'الرابط المختصر',
    author: 'المؤلف', publisher: 'الناشر', year: 'السنة', license: 'الترخيص', licence: 'الترخيص', rights: 'الحقوق',
    surah: 'السورة', ayah: 'الآية', firstAyah: 'أول آية', lastAyah: 'آخر آية', parentId: 'الأب', aliases: 'أسماء أخرى',
    warning: 'التنبيه', warnings: 'التنبيهات', category: 'التصنيف', categoryId: 'التصنيف', tags: 'الوسوم',
    operation: 'العملية', record: 'السجل', body: 'المحتوى', icon: 'الأيقونة', visible: 'ظاهر', visibility: 'الظهور',
    sortOrder: 'الترتيب', coverUrl: 'رابط الغلاف', plannedIssueCount: 'عدد المسائل المخطط', difficulty: 'المستوى',
  };
  const RTL_KEYS = new Set(['ar']);
  const LTR_KEYS = new Set(['en', 'id', 'url', 'slug', 'sourceId', 'targetId', 'bookId', 'chapterId', 'parentId', 'sourceHadithId']);
  // Integers past what a browser can hold exactly would change on the first edit: such fields stay JSON only.
  const unsafeNumbers = (raw) => /\d{16,}/.test(raw.replace(/"(?:[^"\\]|\\.)*"/g, '""'));
  const blank = (value) => {
    if (Array.isArray(value)) return [];
    if (value && typeof value === 'object') return Object.fromEntries(Object.entries(value).map(([k, v]) => [k, blank(v)]));
    if (typeof value === 'number') return null;
    if (typeof value === 'boolean') return false;
    return typeof value === 'string' ? '' : null;
  };
  const el = (tag, props = {}, ...children) => {
    const node = document.createElement(tag);
    for (const [key, value] of Object.entries(props)) {
      if (key === 'class') node.className = value;
      else if (key === 'text') node.textContent = value;
      else if (value !== undefined && value !== null && value !== false) node.setAttribute(key, value === true ? '' : value);
    }
    node.append(...children);
    return node;
  };
  const caption = (key, index) => {
    if (index !== undefined) return el('span', { class: 'sj-key', text: '#' + (index + 1) });
    const label = LABELS[key];
    return label
      ? el('span', { class: 'sj-key' }, label, ' ', el('bdi', { class: 'sj-tech', dir: 'ltr', text: key }))
      : el('span', { class: 'sj-key' }, el('bdi', { dir: 'ltr', text: key }));
  };

  for (const area of document.querySelectorAll('textarea[data-structured]')) {
    const raw = area.value.trim();
    let model;
    try { model = JSON.parse(raw === '' ? (area.dataset.structuredEmpty || 'null') : raw); } catch { continue; }
    if (model === null || typeof model !== 'object' || unsafeNumbers(raw)) continue;
    let itemTemplate;
    try { itemTemplate = area.dataset.structuredItem ? JSON.parse(area.dataset.structuredItem) : undefined; } catch { itemTemplate = undefined; }

    const host = area.closest('label') ?? area;
    const box = el('div', { class: 'sj', role: 'group' });
    const status = el('p', { class: 'sj-status', role: 'status' });
    const toggle = el('button', { type: 'button', class: 'quiet sj-toggle', 'aria-expanded': 'false', text: 'عرض JSON' });
    const sync = () => {
      area.value = JSON.stringify(model, null, 2);
      area.dispatchEvent(new Event('input', { bubbles: true }));
    };

    const field = (parent, key, value, index) => {
      const set = (next) => { parent[key] = next; sync(); };
      if (Array.isArray(value)) return list(value, key, index);
      if (value !== null && typeof value === 'object') {
        const group = el('fieldset', { class: 'sj-obj' }, el('legend', {}, caption(key, index)));
        for (const [childKey, childValue] of Object.entries(value)) group.append(field(value, childKey, childValue));
        if (Object.keys(value).length === 0) group.append(el('p', { class: 'sj-empty', text: 'فارغ. أضف حقوله من JSON.' }));
        return group;
      }
      const label = el('label', { class: 'sj-field' }, caption(key, index));
      if (typeof value === 'boolean') {
        const input = el('input', { type: 'checkbox' });
        input.checked = value;
        input.addEventListener('change', () => set(input.checked));
        label.classList.add('sj-check');
        label.prepend(input);
        return label;
      }
      if (typeof value === 'number' || (value === null && /order|number|year|page|volume|ayah|surah/i.test(String(key)))) {
        const input = el('input', { type: 'number', step: 'any', dir: 'ltr', value: value ?? '' });
        input.addEventListener('input', () => set(input.value === '' ? null : Number(input.value)));
        label.append(input);
        return label;
      }
      const text = value ?? '';
      const dir = RTL_KEYS.has(key) ? 'rtl' : (LTR_KEYS.has(key) ? 'ltr' : 'auto');
      const long = text.length > 70 || text.includes('\n') || /text|explanation|description|summary|note|meaning|reasoning|ruling/i.test(String(key));
      const input = long ? el('textarea', { rows: Math.min(8, Math.max(2, Math.ceil(text.length / 70))), dir }) : el('input', { dir });
      input.value = text;
      if (value === null) input.placeholder = 'فارغ';
      // A saved identifier never changes from the form; a different record needs a new one.
      if (key === 'id' && text !== '') { input.readOnly = true; input.title = 'المعرّف ثابت ولا يتغير'; }
      input.addEventListener('input', () => set(value === null && input.value === '' ? null : input.value));
      label.append(input);
      return label;
    };

    const list = (items, key, index) => {
      const group = el('fieldset', { class: 'sj-arr' }, el('legend', {}, caption(key, index), ' ', el('span', { class: 'sj-count', text: '(' + items.length + ')' })));
      const body = el('div', { class: 'sj-items' });
      const draw = () => {
        body.replaceChildren();
        group.querySelector('.sj-count').textContent = '(' + items.length + ')';
        items.forEach((item, i) => {
          const row = el('div', { class: 'sj-item' }, field(items, i, item, i));
          const up = el('button', { type: 'button', class: 'quiet', 'aria-label': 'نقل العنصر ' + (i + 1) + ' لأعلى', text: '↑' });
          up.disabled = i === 0;
          up.addEventListener('click', () => { [items[i - 1], items[i]] = [items[i], items[i - 1]]; sync(); draw(); });
          const remove = el('button', { type: 'button', class: 'quiet danger-text', text: 'حذف' });
          remove.setAttribute('aria-label', 'حذف العنصر ' + (i + 1));
          remove.addEventListener('click', () => { items.splice(i, 1); sync(); draw(); });
          row.append(el('div', { class: 'sj-actions' }, up, remove));
          body.append(row);
        });
      };
      draw();
      group.append(body);
      // A new item takes the shape of the first one, emptied; an empty top-level list uses the page's template.
      const template = items.length > 0 ? blank(items[0]) : (key === undefined ? itemTemplate : undefined);
      if (template !== undefined) {
        const add = el('button', { type: 'button', class: 'quiet', text: '+ إضافة عنصر' });
        add.addEventListener('click', () => { items.push(structuredClone(template)); sync(); draw(); body.lastElementChild?.querySelector('input, textarea')?.focus(); });
        group.append(add);
      } else if (items.length === 0) {
        group.append(el('p', { class: 'sj-empty', text: 'لا عناصر. أضف أول عنصر من JSON.' }));
      }
      return group;
    };

    const render = () => {
      box.replaceChildren(Array.isArray(model) ? list(model) : field({ root: model }, 'root', model));
      if (!Array.isArray(model)) box.firstElementChild.querySelector('legend')?.remove();
    };
    render();
    area.hidden = true;
    host.after(box, el('div', { class: 'sj-bar' }, toggle, status));
    area.addEventListener('structured:refresh', () => {
      try { model = JSON.parse(area.value); render(); } catch { /* the JSON view shows the text as it is */ }
    });
    toggle.addEventListener('click', () => {
      const showJson = area.hidden;
      if (!showJson) {
        try { model = JSON.parse(area.value); } catch {
          status.textContent = 'JSON غير صالح. صحّحه أولًا، أو احفظ كما هو ليرفضه الخادم برسالة واضحة.';
          return;
        }
        if (model === null || typeof model !== 'object') { status.textContent = 'هذا الحقل يحتاج قائمة أو سجلًا.'; return; }
        render();
      }
      status.textContent = '';
      area.hidden = !showJson;
      box.hidden = showJson;
      toggle.setAttribute('aria-expanded', String(showJson));
      toggle.textContent = showJson ? 'عرض النموذج' : 'عرض JSON';
      (showJson ? area : box.querySelector('input, textarea'))?.focus();
    });
  }
})();

// On a phone, tables read as cards: each cell takes its column's name, and the CSS lays the rows out
// one under the other. Tables whose cells span columns keep their scrolling layout.
for (const table of document.querySelectorAll('main table')) {
  const heads = [...table.querySelectorAll(':scope > thead > tr:first-child > th')].map((th) => th.textContent.trim());
  const rows = [...table.querySelectorAll(':scope > tbody > tr, :scope > tr')];
  if (heads.length < 2) continue;
  // A row of one cell across the whole table (an empty-list note) stays as it is.
  const whole = (row) => row.cells.length === 1 && row.cells[0].colSpan >= heads.length;
  const plain = rows.filter((row) => !whole(row));
  if (plain.some((row) => [...row.cells].some((cell) => cell.colSpan > 1 || cell.rowSpan > 1) || row.cells.length !== heads.length)) continue;
  for (const row of plain) [...row.cells].forEach((cell, index) => { if (heads[index]) cell.dataset.label = heads[index]; });
  table.dataset.cards = '';
}

// The account menu closes with Escape or a click outside it.
const topMenu = document.querySelector('.top-menu');
if (topMenu) {
  document.addEventListener('click', (event) => { if (topMenu.open && !topMenu.contains(event.target)) topMenu.open = false; });
  topMenu.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape' || !topMenu.open) return;
    topMenu.open = false;
    topMenu.querySelector('summary').focus();
  });
}

// On a phone the areas sit in a bar at the bottom of the screen; keep the current one in view.
const currentArea = document.querySelector('.rail a[aria-current="true"]');
if (currentArea && window.matchMedia('(max-width: 43rem)').matches) {
  const rail = currentArea.closest('.rail');
  const railBox = rail.getBoundingClientRect();
  const areaBox = currentArea.getBoundingClientRect();
  if (areaBox.left < railBox.left || areaBox.right > railBox.right) {
    rail.scrollLeft += areaBox.left - railBox.left - (railBox.width - areaBox.width) / 2;
  }
}
