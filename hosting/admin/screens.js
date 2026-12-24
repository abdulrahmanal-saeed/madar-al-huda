// M5-06: dragging a section to another place. The page works with its buttons without this; a drop only fills and sends the same form.
(() => {
  'use strict';
  const form = document.getElementById('scr-move');
  const root = document.querySelector('#scr-canvas > .scr-list');
  if (!form || !root) return;
  document.body.classList.add('scr-drags');
  const mark = document.createElement('li');
  mark.className = 'scr-mark';
  mark.setAttribute('aria-hidden', 'true');
  let held = null;

  const blocks = (list) => [...list.children].filter((item) => item.classList.contains('scr-block') && item !== held);
  // The innermost list under the pointer that takes this kind of block and is not inside the held block itself.
  const listAt = (x, y) => {
    for (let at = document.elementFromPoint(x, y); at; at = at.parentElement) {
      const list = at.classList.contains('scr-list') ? at : at.classList.contains('scr-block') ? at.querySelector(':scope > .scr-list') : null;
      if (list && !held.contains(list) && list.dataset.accepts.split(' ').includes(held.dataset.type)) return list;
    }
    return null;
  };
  const place = (x, y) => {
    const list = listAt(x, y);
    if (!list) { mark.remove(); return; }
    const next = blocks(list).find((item) => { const box = item.getBoundingClientRect(); return y < box.top + box.height / 2; });
    list.insertBefore(mark, next || null);
  };
  const stop = () => { if (held) held.classList.remove('is-held'); held = null; mark.remove(); };

  root.addEventListener('pointerdown', (event) => {
    const grip = event.target.closest('.scr-grip');
    if (!grip || event.button !== 0) return;
    event.preventDefault();
    held = grip.closest('.scr-block');
    held.classList.add('is-held');
    grip.setPointerCapture(event.pointerId);
  });
  root.addEventListener('pointermove', (event) => {
    if (!held) return;
    if (event.clientY < 80) window.scrollBy(0, -16);
    else if (event.clientY > window.innerHeight - 80) window.scrollBy(0, 16);
    place(event.clientX, event.clientY);
  });
  root.addEventListener('pointerup', () => {
    if (!held) return;
    const list = mark.parentElement;
    if (list) {
      const at = [...list.children].filter((item) => item === mark || (item.classList.contains('scr-block') && item !== held)).indexOf(mark);
      const same = held.parentElement === list && [...list.children].filter((item) => item.classList.contains('scr-block')).indexOf(held) === at;
      if (!same) {
        form.elements.block.value = held.dataset.id;
        form.elements.parent.value = list.dataset.parent;
        form.elements.at.value = String(at);
        form.submit();
      }
    }
    stop();
  });
  root.addEventListener('pointercancel', stop);
  document.addEventListener('keydown', (event) => { if (event.key === 'Escape') stop(); });
})();

// M7-05: quicker ways to what the page already does. Every key presses a button that is there; with M7 off none of these buttons exist.
(() => {
  'use strict';
  const canvas = document.getElementById('scr-canvas');
  const send = (value) => { const field = document.querySelector(`input[name="action"][value="${value}"]`); if (!field) return false; field.form.requestSubmit(); return true; };
  const tree = document.getElementById('scr-tree');
  if (!tree && !document.querySelector('input[name="action"][value$="_redo"]')) return;

  document.addEventListener('keydown', (event) => {
    if (event.target.closest('input, textarea, select, [contenteditable]')) return;
    const key = event.key.toLowerCase();
    if ((event.ctrlKey || event.metaKey) && !event.altKey && (key === 'z' || key === 'y')) {
      const again = key === 'y' || event.shiftKey;
      if (['scr', 'dsg'].some((page) => send(page + (again ? '_redo' : '_undo')))) event.preventDefault();
      return;
    }
    const block = event.altKey && canvas && event.target.closest('.scr-block');
    if (!block || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown')) return;
    event.preventDefault();
    const down = event.key === 'ArrowDown';
    const button = block.querySelector(`:scope > .scr-row button[value^="${event.shiftKey ? (down ? 'into' : 'out') : (down ? 'down' : 'up')}:"]`);
    if (button && !button.disabled) button.click();
  });
  // The page comes back at the block that moved: the keyboard goes on from there.
  const moved = /^#b-/.test(location.hash) && document.getElementById(decodeURIComponent(location.hash.slice(1)));
  if (moved) moved.querySelector(':scope > .scr-row a')?.focus({ preventScroll: true });
  if (!tree) return;

  const flat = (text) => text.toLowerCase().replace(/[\u064B-\u0652\u0640]/g, '').replace(/[أإآ]/g, 'ا').replace(/ى/g, 'ي').replace(/ة/g, 'ه');
  const show = (item, words) => {
    const inside = [...item.querySelectorAll(':scope > details > ul > li')].map((child) => show(child, words)).includes(true);
    const own = flat(item.dataset.find).includes(words);
    if (own) item.querySelectorAll('li').forEach((child) => { child.hidden = false; });
    item.hidden = !own && !inside;
    return own || inside;
  };
  tree.querySelector('input[type="search"]').addEventListener('input', (event) => tree.querySelectorAll(':scope > details > ul > li').forEach((item) => show(item, flat(event.target.value.trim()))));
  tree.addEventListener('click', (event) => { if (event.target.closest('.scr-goto')) document.querySelector('.scr-screen')?.scrollIntoView({ block: 'start' }); });
})();
