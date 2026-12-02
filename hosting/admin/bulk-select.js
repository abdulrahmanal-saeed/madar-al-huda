// Select-all and multi-select for the library lists. A bulk form (form[data-bulk]) owns the checkboxes that name it in their `form`
// attribute. Without this script the checkboxes and the action button still work; this adds «تحديد الكل», the live count, a disabled button
// while nothing is chosen, shift-click for a range, and keeps the selection equal to what is shown when a list is filtered.
'use strict';

for (const form of document.querySelectorAll('form[data-bulk]')) {
  const items = () => [...document.querySelectorAll('input[data-bulk-item][form="' + form.id + '"]')];
  const shown = () => items().filter((box) => !box.disabled && !box.closest('[hidden]'));
  const all = form.querySelector('[data-bulk-all]');
  const count = form.querySelector('[data-bulk-count]');
  const submits = form.querySelectorAll('[data-bulk-submit]');
  const numbers = new Intl.NumberFormat('ar-EG');
  let last = null;

  const update = () => {
    const boxes = items();
    const chosen = boxes.filter((box) => box.checked);
    const visible = shown();
    const visibleChosen = visible.filter((box) => box.checked);
    if (all) {
      all.checked = visible.length > 0 && visibleChosen.length === visible.length;
      all.indeterminate = visibleChosen.length > 0 && visibleChosen.length < visible.length;
    }
    if (count) {
      count.textContent = chosen.length
        ? 'تم تحديد ' + numbers.format(chosen.length) + ' من ' + numbers.format(boxes.length)
        : 'لم يُحدَّد شيء';
    }
    for (const submit of submits) submit.disabled = chosen.length === 0;
  };

  if (all) {
    all.closest('label').hidden = false;
    all.addEventListener('change', () => {
      for (const box of shown()) box.checked = all.checked;
      update();
    });
  }

  for (const box of items()) {
    box.addEventListener('click', (event) => {
      if (event.shiftKey && last && last !== box) {
        const list = shown();
        const from = list.indexOf(last);
        const to = list.indexOf(box);
        if (from !== -1 && to !== -1) {
          for (const between of list.slice(Math.min(from, to), Math.max(from, to) + 1)) between.checked = box.checked;
        }
      }
      last = box;
    });
    box.addEventListener('change', update);
  }

  // When a list is filtered, what is hidden is no longer selected: the selection is what the person can see.
  for (const filter of document.querySelectorAll('[data-entry-filter]')) {
    filter.addEventListener('input', () => {
      for (const box of items()) if (box.closest('[hidden]')) box.checked = false;
      update();
    });
  }
  update();
}
