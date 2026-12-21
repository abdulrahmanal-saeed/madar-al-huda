/* M2 workspace autosave, per-tab recovery and unsaved warning (M2-R03-01, bilingual M2-R04-03).
 * Generation-aware: an older autosave response never clears newer edits.
 * Each editing tab/page has its own random draft_id; local and server recovery
 * copies are separate, never auto-deleted by another tab or by opening a newer
 * revision. Local draft privacy: only editable draft fields for this user and
 * record are stored; hidden, security or review fields are never restored.
 * No remote code, no HTML injection. */
(() => {
  const form = document.querySelector('form[data-m2-autosave]');
  if (!form) return;
  const lang = form.dataset.m2Lang === 'en' ? 'en' : 'ar';
  const t = (ar, en) => lang === 'en' ? en : ar;
  const locale = lang === 'en' ? 'en-US' : 'ar-EG';
  const record = form.dataset.m2Record || '';
  const user = form.dataset.m2User || 'anonymous';
  const baseRevision = form.dataset.m2Revision || form.querySelector('[name="revision"]')?.value || '';
  const baseHash = form.dataset.m2Hash || form.querySelector('[name="base_hash"]')?.value || '';
  const draftInput = form.querySelector('input[name="draft_id"]');
  const recoveryBox = form.querySelector('[data-m2-local-recovery]');
  const status = form.querySelector('[data-m2-autosave-status]');
  const toggle = form.querySelector('[data-m2-autosave-toggle]');
  const savedDraftMarker = form.dataset.m2SavedDraft || '';
  const draftId = (() => {
    try {
      const bytes = new Uint8Array(12);
      crypto.getRandomValues(bytes);
      return 'd-' + Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
    } catch {
      return 'd-' + Math.random().toString(16).slice(2).padEnd(20, '0').slice(0, 20);
    }
  })();
  if (draftInput) draftInput.value = draftId;
  const key = 'madar_m2_autosave_' + encodeURIComponent(user) + '_' + encodeURIComponent(record) + '_' + encodeURIComponent(baseRevision) + '_' + draftId;
  const keyPrefix = 'madar_m2_autosave_' + encodeURIComponent(user) + '_' + encodeURIComponent(record) + '_';
  // Explicit allowlist: hidden CSRF/action/id/revision/review/security/approval fields can never be stored or restored.
  const EDITABLE_FIELDS = [
    'categoryId',
    'title[ar]', 'title[en]',
    'description[ar]', 'description[en]',
    'body[ar]', 'body[en]',
    'references[ar]', 'references[en]',
    'tags_ar', 'tags_en', 'related_ids',
    'source', 'coverImage', 'order', 'featured',
  ];
  const editableSet = new Set(EDITABLE_FIELDS);
  // Monotonic per edit; the initial value also protects a later page/session from older server writes.
  let generation = Date.now() * 1000;
  let savedGeneration = generation;
  let timer = null;
  let inFlight = false;
  let pending = false;
  let conflict = false;
  let submitting = false;
  let storageOk = true;

  const dirty = () => generation > savedGeneration;
  const setStatus = (text, warn = false) => {
    if (!status) return;
    status.textContent = text;
    status.classList.toggle('warn', warn);
  };
  const field = (name) => {
    if (!editableSet.has(name)) return null;
    const el = form.elements.namedItem(name);
    if (!el || el.disabled) return null;
    return el;
  };
  const serializeFields = () => {
    const data = {};
    for (const name of EDITABLE_FIELDS) {
      const el = field(name);
      if (!el) continue;
      if (el.type === 'checkbox') data[name] = el.checked ? (el.value || '1') : '';
      else data[name] = el.value == null ? '' : String(el.value);
    }
    return data;
  };
  const setField = (name, value) => {
    if (!editableSet.has(name)) return;
    const el = field(name);
    if (!el) return;
    if (el.type === 'checkbox') el.checked = value === '1' || value === 'on' || value === true;
    else el.value = value == null ? '' : String(value);
  };
  const readSaved = (storageKey) => {
    let saved = null;
    try { saved = JSON.parse(localStorage.getItem(storageKey) || 'null'); } catch { saved = null; }
    if (!saved || typeof saved !== 'object' || !saved.fields || typeof saved.fields !== 'object' || Array.isArray(saved.fields)) return null;
    if (saved.user !== user || saved.record !== record) return null;
    return saved;
  };
  const removeKey = (storageKey) => {
    try { localStorage.removeItem(storageKey); } catch { /* storage may be unavailable */ }
  };
  const showStorageFailure = () => {
    storageOk = false;
    if (!status) return;
    status.textContent = t(
      'تخزين المتصفح غير متاح؛ الحفظ المحلي معطّل ولن تُدّعى نسخة محلية. الحفظ التلقائي على الخادم فقط عند توفر الاتصال.',
      'Browser storage is unavailable; local saving is disabled and no local copy will be claimed. Server autosave remains available while online.'
    );
    status.classList.add('warn');
  };
  const listLocalKeys = () => {
    const keys = [];
    try {
      for (let i = 0; i < localStorage.length; i++) {
        const k = localStorage.key(i);
        if (k && k.startsWith(keyPrefix)) keys.push(k);
      }
    } catch { showStorageFailure(); }
    return keys;
  };
  const localSave = () => {
    if (!storageOk) { showStorageFailure(); return false; }
    try {
      localStorage.setItem(key, JSON.stringify({
        v: 3, user, record, revision: baseRevision, hash: baseHash, draftId,
        generation, at: Date.now(), fields: serializeFields(),
      }));
      return true;
    } catch { showStorageFailure(); return false; }
  };
  const applyRecoveredFields = (saved, sourceLabel) => {
    let restored = 0;
    for (const [name, value] of Object.entries(saved.fields)) {
      if (!editableSet.has(name)) continue; // never restore hidden/security/review fields
      if (!field(name)) continue;
      setField(name, value);
      restored++;
    }
    if (restored === 0) {
      setStatus(t('لا توجد حقول مسودة قابلة للاستعادة في النسخة المحددة.', 'No recoverable draft fields exist in the selected copy.'), true);
      return;
    }
    generation = Math.max(generation + 1, Date.now() * 1000, Number(saved.generation) || 0, 1);
    savedGeneration = Math.min(savedGeneration, generation - 1); // restored text is still unsaved
    conflict = false;
    localSave();
    renderLocalCopies();
    setStatus(t(
      'استُعيدت حقول المسودة من ' + sourceLabel + '؛ راجع الحقول ثم احفظ في المسودة. تعديلات هذه الصفحة السابقة بقيت في نسختها.',
      'Draft fields restored from ' + sourceLabel + '; review the fields then save to the draft. Earlier edits from this page remain in their own copy.'
    ), true);
  };
  const renderLocalCopies = () => {
    if (!recoveryBox) return;
    while (recoveryBox.firstChild) recoveryBox.removeChild(recoveryBox.firstChild);
    recoveryBox.hidden = false;
    if (!storageOk) {
      const note = document.createElement('p');
      note.className = 'alert warn';
      note.setAttribute('role', 'status');
      note.textContent = t(
        'تخزين المتصفح غير متاح؛ لا توجد نسخة محلية قابلة للاستعادة من هذا المتصفح. الحفظ التلقائي على الخادم فقط.',
        'Browser storage is unavailable; no local copy can be recovered from this browser. Server autosave only.'
      );
      recoveryBox.appendChild(note);
      return;
    }
    const entries = [];
    for (const storageKey of listLocalKeys()) {
      const saved = readSaved(storageKey);
      if (!saved) continue;
      entries.push({ storageKey, saved });
    }
    entries.sort((a, b) => (Number(b.saved.at) || 0) - (Number(a.saved.at) || 0));
    if (entries.length === 0) { recoveryBox.hidden = true; return; }
    const title = document.createElement('h3');
    title.textContent = t('نسخ محلية غير محفوظة على هذا المتصفح (', 'Unsaved local copies in this browser (') + entries.length + ')';
    recoveryBox.appendChild(title);
    for (const entry of entries) {
      const saved = entry.saved;
      const card = document.createElement('article');
      card.className = 'm2-recovery-card';
      const header = document.createElement('header');
      const strong = document.createElement('strong');
      strong.textContent = (saved.draftId === draftId ? t('نسخة هذا التبويب', 'This tab copy') : t('نسخة تبويب/جلسة أخرى', 'Another tab/session copy')) +
        ' · ' + t('مراجعة ', 'revision ') + (saved.revision || '?');
      header.appendChild(strong);
      const badge = document.createElement('span');
      badge.className = 'badge';
      badge.textContent = saved.revision === baseRevision ? t('نفس المراجعة الحالية', 'Same current revision') : t('مراجعة مختلفة (قديمة)', 'Different (older) revision');
      header.appendChild(badge);
      const small = document.createElement('small');
      small.textContent = new Date(Number(saved.at) || Date.now()).toLocaleString(locale);
      header.appendChild(small);
      card.appendChild(header);
      const diff = document.createElement('details');
      const summary = document.createElement('summary');
      const currentValues = serializeFields();
      const changed = EDITABLE_FIELDS.filter(name => Object.prototype.hasOwnProperty.call(saved.fields, name) && String(saved.fields[name] ?? '') !== String(currentValues[name] ?? ''));
      summary.textContent = t('مقارنة مع الحقول الحالية (', 'Compare with current fields (') + changed.length + t(' فرق)', ' differences)');
      diff.appendChild(summary);
      const p = document.createElement('p');
      p.textContent = changed.length
        ? (t('الحقول المختلفة: ', 'Changed fields: ') + changed.join(t('، ', ', ')))
        : t('القيم المحلية مطابقة للحقول الحالية.', 'Local values match the current fields.');
      diff.appendChild(p);
      card.appendChild(diff);
      const actions = document.createElement('div');
      actions.className = 'm2-recovery-actions';
      const use = document.createElement('button');
      use.type = 'button';
      use.className = 'quiet';
      use.textContent = t('استعادة هذه النسخة المحلية', 'Restore this local copy');
      use.addEventListener('click', () => applyRecoveredFields(saved, t('النسخة المحلية', 'the local copy')));
      actions.appendChild(use);
      const drop = document.createElement('button');
      drop.type = 'button';
      drop.className = 'quiet danger';
      drop.textContent = t('تجاهل النسخة المحلية', 'Discard local copy');
      drop.addEventListener('click', () => {
        removeKey(entry.storageKey);
        if (entry.storageKey === key) { savedGeneration = generation; }
        renderLocalCopies();
        setStatus(t('حُذفت النسخة المحلية المحددة فقط.', 'Only the selected local copy was removed.'), false);
      });
      actions.appendChild(drop);
      card.appendChild(actions);
      recoveryBox.appendChild(card);
    }
  };
  const arm = (delay) => {
    clearTimeout(timer);
    timer = setTimeout(runAutosave, delay);
  };
  const schedule = () => {
    generation++;
    conflict = false;
    localSave();
    renderLocalCopies();
    if (toggle && !toggle.checked) return;
    if (typeof navigator !== 'undefined' && navigator.onLine === false) {
      setStatus(storageOk
        ? t('لا يوجد اتصال؛ حُفظت نسخة محلية لهذا التبويب وستُرسل عند عودة الاتصال.', 'Offline; a local copy for this tab was saved and will be sent when the connection returns.')
        : t('لا يوجد اتصال وتخزين المتصفح غير متاح؛ لا يمكن حفظ نسخة محلية الآن.', 'Offline and browser storage is unavailable; no local copy can be saved now.'), true);
      return;
    }
    arm(1200);
  };
  const runAutosave = async () => {
    if (!toggle || !toggle.checked) return;
    if (!baseRevision || !baseHash || conflict) return;
    if (inFlight) { pending = true; return; }
    if (!dirty()) return;
    inFlight = true;
    pending = false;
    const generationAtStart = generation;
    const fieldsAtStart = serializeFields();
    setStatus(t('جارٍ الحفظ التلقائي…', 'Autosaving…'));
    const body = new URLSearchParams();
    for (const [name, value] of Object.entries(fieldsAtStart)) body.append(name, value);
    body.set('action', 'm2_workspace_autosave');
    body.set('csrf', form.querySelector('[name="csrf"]')?.value || '');
    body.set('id', record);
    body.set('revision', baseRevision);
    body.set('base_hash', baseHash);
    body.set('draft_id', draftId);
    body.set('client_generation', String(generationAtStart));
    try {
      const response = await fetch(window.location.pathname + window.location.search, {
        method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json' }, body,
      });
      const result = await response.json();
      if (!response.ok || !result.ok) throw new Error('autosave failed');
      if (result.superseded) {
        conflict = true;
        localSave();
        renderLocalCopies();
        setStatus(t(
          'هذا التبويب أرسل نسخة أقدم من نسخة محفوظة على الخادم؛ لم تُستبدل النسخة الأحدث. النسخة المحلية محفوظة للمراجعة.',
          'This tab submitted an older copy than one already saved on the server; the newer copy was not replaced. The local copy remains for review.'
        ), true);
        return;
      }
      if (result.stale) {
        conflict = true;
        localSave();
        renderLocalCopies();
        setStatus(t(
          'تعارض: المسودة تغيّرت منذ بدء الحفظ التلقائي؛ نسخة هذا التبويب محفوظة محليًا ولن تُكتب تلقائيًا فوق الأحدث.',
          'Conflict: the draft changed after autosave started; this tab copy is kept locally and will not overwrite the newer state automatically.'
        ), true);
        return;
      }
      savedGeneration = Math.max(savedGeneration, generationAtStart);
      if (generation === generationAtStart) {
        const saved = readSaved(key);
        if (!saved || Number(saved.generation) <= generationAtStart) removeKey(key);
        renderLocalCopies();
        setStatus(storageOk
          ? t('حُفظ تلقائيًا في مسودة الخادم ', 'Autosaved to the server draft at ') + new Date().toLocaleTimeString(locale) + '.'
          : t('حُفظ تلقائيًا على الخادم، لكن تخزين المتصفح غير متاح فلا توجد نسخة محلية.', 'Autosaved on the server, but browser storage is unavailable so no local copy exists.'), !storageOk);
      } else {
        localSave();
        renderLocalCopies();
        pending = true;
        setStatus(t('حُفظ إصدار سابق تلقائيًا؛ توجد تعديلات أحدث لم تُحفظ بعد.', 'An earlier version was autosaved; newer edits are not saved yet.'), true);
      }
    } catch {
      localSave();
      renderLocalCopies();
      setStatus(storageOk
        ? t('انقطع الحفظ التلقائي؛ حُفظت نسخة محلية لهذا التبويب. ستتم إعادة المحاولة تلقائيًا عند توفر الاتصال.', 'Autosave failed; a local copy for this tab was saved. It will retry automatically when the connection is available.')
        : t('انقطع الحفظ التلقائي وتخزين المتصفح غير متاح؛ لم تُحفظ نسخة محلية.', 'Autosave failed and browser storage is unavailable; no local copy was saved.'), true);
    } finally {
      inFlight = false;
      if (dirty() && !conflict && toggle && toggle.checked && !(typeof navigator !== 'undefined' && navigator.onLine === false)) {
        arm(pending ? 0 : 1200);
      }
      pending = false;
    }
  };
  form.addEventListener('input', schedule);
  form.addEventListener('change', (event) => {
    if (event.target === toggle) {
      if (toggle.checked && dirty() && !conflict) arm(0);
      return;
    }
    schedule();
  });
  form.addEventListener('submit', () => {
    // An explicit save posts the latest fields; keep the local copy until a
    // successful server save redirects and the saved-draft marker clears it.
    submitting = true;
    clearTimeout(timer);
    if (draftInput) draftInput.value = draftId;
  });
  window.addEventListener('online', () => {
    if (!dirty() || conflict || !toggle || !toggle.checked) return;
    setStatus(t('عاد الاتصال؛ جاري إرسال الحفظ التلقائي لهذا التبويب…', 'Connection restored; sending this tab autosave…'));
    arm(0);
  });
  window.addEventListener('offline', () => {
    if (dirty()) {
      localSave(); renderLocalCopies();
      setStatus(t('انقطع الاتصال؛ نسخة هذا التبويب المحلية محفوظة.', 'Connection lost; this tab local copy is saved.'), true);
    }
  });
  window.addEventListener('storage', (event) => {
    if (event.key === key && event.newValue === null) {
      if (!dirty()) setStatus(t('حُفظت نسخة الخادم في تبويب آخر.', 'The server copy was saved in another tab.'), false);
      else setStatus(t('تبويب آخر أنهى حفظه؛ تعديلاتك الحالية ما زالت غير محفوظة هنا.', 'Another tab completed a save; your current edits are still unsaved here.'), true);
      return;
    }
    // Other tab copies are preserved and shown explicitly; never silently discarded.
    renderLocalCopies();
  });
  window.addEventListener('beforeunload', (event) => {
    // Keep warning until the latest edit generation is acknowledged as saved.
    if (!dirty() || submitting) return;
    event.preventDefault();
    event.returnValue = '';
  });

  // Probe browser storage honestly (private mode/quota failures are shown, not hidden).
  try {
    const probe = 'madar_m2_storage_probe';
    localStorage.setItem(probe, '1');
    localStorage.removeItem(probe);
  } catch { storageOk = false; }
  // A successful full save from this exact tab removes only its own local copy.
  if (savedDraftMarker) {
    let removed = false;
    for (const storageKey of listLocalKeys()) {
      const saved = readSaved(storageKey);
      if (saved && saved.draftId === savedDraftMarker) { removeKey(storageKey); removed = true; }
    }
    if (removed) setStatus(t('حُفظت التغييرات في مسودة المكتبة وأُزيلت نسخة هذا التبويب المحلية فقط.', 'Changes were saved to the library draft and only this tab local copy was removed.'), false);
  }
  renderLocalCopies();
  if (!storageOk) {
    showStorageFailure();
  } else if (status && !status.textContent) {
    const hasCurrent = listLocalKeys().length > 0;
    setStatus(hasCurrent
      ? t('توجد نسخة محلية غير محفوظة على هذا المتصفح؛ استخدم قائمة النسخ المحلية للمقارنة والاستعادة أو التجاهل.', 'An unsaved local copy exists in this browser; use the local copies list to compare, recover or discard.')
      : t('الحفظ التلقائي جاهز.', 'Autosave ready.'), hasCurrent);
  }
})();
