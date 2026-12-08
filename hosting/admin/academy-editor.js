'use strict';
/* Visual lesson editor (academy-admin-editor-view.php): warns before leaving with unsaved changes, and adds, removes
   and moves rows. The page works without it: positions are plain numbers and removal is a checkbox. */
(function () {
  const form = document.querySelector('[data-editor-form]');
  if (!form) return;
  let dirty = false;
  const flag = form.querySelector('[data-editor-dirty]');
  const markDirty = () => { dirty = true; if (flag) flag.hidden = false; };
  form.addEventListener('input', markDirty);
  form.addEventListener('change', markDirty);
  form.addEventListener('submit', () => { dirty = false; });
  window.addEventListener('beforeunload', (event) => { if (dirty) { event.preventDefault(); event.returnValue = ''; } });

  const renumber = (list) => {
    list.querySelectorAll(':scope > [data-editor-row]').forEach((row, i) => {
      const position = row.querySelector('.editor-position');
      if (position) position.value = String(i + 1);
    });
  };
  const button = (label, onClick) => {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'quiet';
    b.textContent = label;
    b.addEventListener('click', onClick);
    return b;
  };
  const decorate = (row, list) => {
    const controls = row.querySelector('.editor-row-controls');
    if (!controls || controls.querySelector('[data-editor-move]')) return;
    const up = button('↑ أعلى', () => { const prev = row.previousElementSibling; if (prev && prev.matches('[data-editor-row]')) { list.insertBefore(row, prev); renumber(list); markDirty(); up.focus(); } });
    const down = button('↓ أسفل', () => { const next = row.nextElementSibling; if (next && next.matches('[data-editor-row]')) { list.insertBefore(next, row); renumber(list); markDirty(); down.focus(); } });
    up.dataset.editorMove = 'up';
    down.dataset.editorMove = 'down';
    up.setAttribute('aria-label', 'نقل لأعلى');
    down.setAttribute('aria-label', 'نقل لأسفل');
    controls.append(up, down);
  };
  form.querySelectorAll('[data-editor-rows]').forEach((list) => {
    list.querySelectorAll(':scope > [data-editor-row]').forEach((row) => decorate(row, list));
    const name = list.dataset.editorRows;
    const template = form.querySelector('template[data-editor-template="' + name + '"]');
    const add = form.querySelector('[data-editor-add="' + name + '"]');
    if (!template || !add) return;
    let next = 0;
    add.hidden = false;
    add.addEventListener('click', () => {
      const html = template.innerHTML.replaceAll('__N__', 'new' + (next++));
      const holder = document.createElement('div');
      holder.innerHTML = html;
      const row = holder.firstElementChild;
      list.appendChild(row);
      decorate(row, list);
      renumber(list);
      markDirty();
      const first = row.querySelector('textarea, input:not([type=hidden]), select');
      if (first) first.focus();
    });
  });
})();
