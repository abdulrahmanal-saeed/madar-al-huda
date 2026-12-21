/* M2 Design Studio local live preview, unsaved indicator, contrast warnings and reset UX (M2-R03-04). */
(() => {
  const root = document.querySelector('[data-m2-design-root]');
  if (!root) return;
  const lang = root.dataset.m2AdminLang === 'en' ? 'en' : 'ar';
  const t = (ar, en) => lang === 'en' ? en : ar;
  const phone = root.querySelector('[data-m2-phone]');
  const form = root.querySelector('[data-m2-design-editor]');
  const dirtyBadge = root.querySelector('[data-m2-design-dirty]');
  const savedBadge = root.querySelector('[data-m2-design-saved]');
  const unsavedPreview = root.querySelector('[data-m2-preview-unsaved]');
  const contrastStatus = form ? form.querySelector('[data-m2-contrast-status]') : null;
  const localProfileSelect = root.querySelector('[data-m2-preview-local-profile]');
  const hexFull = /^#[0-9a-fA-F]{6}$/;
  const hexAny = /^#[0-9a-fA-F]{6}([0-9a-fA-F]{2})?$/;
  const phoneMap = {
    primary:'primary', onPrimary:'on-primary', secondary:'secondary', onSecondary:'on-secondary',
    secondaryContainer:'secondary-container', onSecondaryContainer:'on-secondary-container',
    tertiary:'tertiary', onTertiary:'on-tertiary', primaryContainer:'primary-container', onPrimaryContainer:'on-primary-container',
    surface:'surface', surfaceDim:'surface-dim', onSurface:'on-surface', onSurfaceVariant:'on-surface-variant',
    surfaceContainerLow:'card', surfaceContainerHigh:'card-high', outline:'border',
    heroStart:'hero-start', heroEnd:'hero-end', heroInk:'hero-ink', error:'error', onError:'on-error', splash:'splash',
  };
  let submitting = false;
  let dirty = false;
  let phoneProfile = phone ? (phone.dataset.m2PhoneProfile || 'regular-light') : 'regular-light';
  let storedPalettes = {};
  let storedPapers = {};
  try { storedPalettes = JSON.parse(phone?.dataset.m2PhonePalettes || '{}') || {}; } catch { storedPalettes = {}; }
  try { storedPapers = JSON.parse(phone?.dataset.m2PhonePapers || '{}') || {}; } catch { storedPapers = {}; }
  const isHex = (value, alphaAllowed) => typeof value === 'string' && (alphaAllowed ? hexAny : hexFull).test(value);
  const luminance = (hex) => {
    const channels = [1,3,5].map(i => parseInt(hex.slice(i, i + 2), 16) / 255).map(v => v <= 0.04045 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4));
    return 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
  };
  const contrast = (a, b) => {
    const la = luminance(a), lb = luminance(b);
    return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
  };
  const formValue = (name) => form ? (form.elements.namedItem(name)?.value ?? '') : '';
  const applyPhone = () => {
    if (!phone) return;
    const baseProfile = formValue('base_profile') || phone.dataset.m2PhoneProfile || 'regular-light';
    const palettes = {};
    for (const [profile, colors] of Object.entries(storedPalettes)) palettes[profile] = Object.assign({}, colors || {});
    if (form && palettes[baseProfile]) {
      for (const [role, varName] of Object.entries(phoneMap)) {
        const input = form.elements.namedItem('palette[' + role + ']');
        if (!input) continue;
        const value = String(input.value || '');
        const alpha = role === 'outlineVariant' || role === 'surfaceTint';
        if (isHex(value, alpha)) {
          palettes[baseProfile][role] = value.toUpperCase();
          if (profileAllows(palettes[baseProfile])) phone.style.setProperty('--m2p-' + varName, value);
        }
      }
    }
    // Reset variables to the chosen preview profile's authoritative palette, then apply live base-profile edits if it is the same profile.
    const liveProfile = phoneProfile === baseProfile && form ? palettes[baseProfile] : (storedPalettes[phoneProfile] || storedPalettes['regular-light'] || {});
    phone.dataset.profile = phoneProfile;
    phone.dataset.m2PhoneProfile = phoneProfile;
    for (const [role, varName] of Object.entries(phoneMap)) {
      const value = liveProfile[role];
      if (isHex(value, role === 'outlineVariant' || role === 'surfaceTint')) phone.style.setProperty('--m2p-' + varName, value);
    }
    const radiusRaw = Number(formValue('radius') || phone.dataset.m2PhoneRadius || 16);
    const scaleRaw = Number(formValue('text_scale') || phone.dataset.m2PhoneScale || 100);
    const radius = Math.max(4, Math.min(32, Number.isFinite(radiusRaw) ? radiusRaw : 16));
    const scale = Math.max(90, Math.min(125, Number.isFinite(scaleRaw) ? scaleRaw : 100));
    phone.style.setProperty('--m2p-radius', radius + 'px');
    phone.style.setProperty('--m2p-radius-sm', Math.max(6, radius - 6) + 'px');
    phone.style.setProperty('--m2p-scale', String(scale / 100));
    const paperKey = /-dark$/.test(phoneProfile) ? 'night' : 'light';
    const paper = (storedPapers[paperKey] || {});
    for (const [role, varName] of Object.entries({paper:'paper', ink:'paper-ink', border:'paper-border', banner:'paper-banner'})) {
      if (isHex(paper[role], false)) phone.style.setProperty('--m2p-' + varName, paper[role]);
    }
    const phoneLang = phone.dataset.m2PhoneLang || 'ar';
    const name = phone.dataset[phoneLang === 'en' ? 'm2PhoneNameEn' : 'm2PhoneNameAr'] || '';
    const tagline = phone.dataset[phoneLang === 'en' ? 'm2PhoneTaglineEn' : 'm2PhoneTaglineAr'] || '';
    const brandEl = phone.querySelector('[data-m2-phone-brand-text]');
    const taglineEl = phone.querySelector('[data-m2-phone-tagline]');
    if (brandEl) brandEl.textContent = name;
    if (taglineEl) taglineEl.textContent = tagline;
    const iconSource = formValue('icon_source');
    const allowedIcons = ['icon-master.svg', 'icon-monochrome.svg'];
    const logo = phone.querySelector('[data-m2-phone-logo]');
    const iconBase = phone.dataset.m2PhoneIconBase || './?section=design_studio&m2_asset=';
    if (logo && allowedIcons.includes(iconSource)) {
      const nextSrc = iconBase + encodeURIComponent(iconSource);
      if (logo.getAttribute('src') !== nextSrc) logo.setAttribute('src', nextSrc);
    }
  };
  const profileAllows = (palette) => !!(palette && typeof palette === 'object' && hexFull.test(String(palette.primary || '')));
  const contrastCheck = () => {
    if (!form || !contrastStatus) return;
    let pairs = [];
    try { pairs = JSON.parse(form.dataset.m2ContrastPairs || '[]') || []; } catch { pairs = []; }
    const base = formValue('base_profile') || 'regular-light';
    let checked = 0; const failures = [];
    for (const pair of pairs) {
      if (!Array.isArray(pair) || pair.length < 2) continue;
      const aInput = form.elements.namedItem('palette[' + pair[0] + ']');
      const bInput = form.elements.namedItem('palette[' + pair[1] + ']');
      if (!aInput || !bInput) continue;
      const a = String(aInput.value || '').slice(0, 7), b = String(bInput.value || '').slice(0, 7);
      if (!hexFull.test(a) || !hexFull.test(b)) continue;
      checked++;
      const ratio = contrast(a, b);
      if (ratio < 4.5) failures.push(pair[0] + '/' + pair[1] + ' ' + ratio.toFixed(2));
    }
    if (checked === 0) {
      contrastStatus.textContent = t('فحص التباين الحي غير متاح لهذه القيم.', 'Live contrast check is unavailable for these values.');
      contrastStatus.classList.add('warn');
      return;
    }
    if (failures.length === 0) {
      contrastStatus.textContent = t('فحص التباين الحي: ', 'Live contrast check: ') + checked + '/' + checked + t(' ناجح (≥ 4.5:1).', ' pass (≥ 4.5:1).');
      contrastStatus.classList.remove('warn');
    } else {
      contrastStatus.textContent = t('تحذير تباين محلي (', 'Local contrast warning (') + failures.length + t(' من ', ' of ') + checked + '): ' + failures.slice(0, 4).join(' · ') + t(' — الحفظ يرفض القيم غير المطابقة.', ' — saving rejects non-compliant values.');
      contrastStatus.classList.add('warn');
    }
  };
  const setDirty = (value) => {
    dirty = !!value;
    if (dirtyBadge) dirtyBadge.hidden = !dirty;
    if (savedBadge) savedBadge.hidden = dirty;
    if (unsavedPreview) unsavedPreview.hidden = !dirty;
    applyPhone();
    contrastCheck();
  };
  if (form) {
    const baseline = () => {
      const values = [];
      for (const el of form.querySelectorAll('input[name], textarea[name], select[name]')) {
        if (['csrf','action','theme_id','revision','reason'].includes(el.name) || el.disabled) continue;
        values.push([el.name, el.type === 'checkbox' ? (el.checked ? '1' : '0') : el.value]);
      }
      return JSON.stringify(values);
    };
    const initial = baseline();
    const onChange = () => setDirty(baseline() !== initial);
    form.addEventListener('input', onChange);
    form.addEventListener('change', onChange);
    form.addEventListener('submit', () => { submitting = true; });
    form.addEventListener('invalid', (event) => {
      const group = event.target.closest('details');
      if (group) group.open = true;
    }, true);
    applyPhone();
    contrastCheck();
  }
  if (localProfileSelect) {
    localProfileSelect.addEventListener('change', () => {
      const allowed = ['regular-light','regular-dark','ramadan-light','ramadan-dark','eid-light','eid-dark'];
      if (!allowed.includes(localProfileSelect.value)) return;
      phoneProfile = localProfileSelect.value;
      setDirty(dirty);
    });
  }
  window.addEventListener('beforeunload', (event) => {
    if (!dirty || submitting) return;
    event.preventDefault();
    event.returnValue = '';
  });
  // Expand the first invalid field's group when native validation fails.
  root.querySelectorAll('.m2-design-editor details').forEach(details => {
    details.addEventListener('toggle', () => { if (details.open) applyPhone(); });
  });
})();
