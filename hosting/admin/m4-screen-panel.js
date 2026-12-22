/* The panel of the private screen preview: shows what each open screen measured and says when it is ready to be accepted. */
(function () {
  'use strict';
  document.querySelectorAll('[data-reload]').forEach(function (button) {
    button.addEventListener('click', function () {
      var frame = document.getElementById('frame-' + button.dataset.reload);
      frame.src = frame.getAttribute('src');
    });
  });
  document.querySelectorAll('[data-state]').forEach(function (place) {
    var last = '';
    var tick = function () {
      fetch(place.dataset.state, { credentials: 'same-origin', cache: 'no-store' }).then(function (response) {
        if (!response.ok) {
          place.textContent = 'انتهت جلسة المعاينة. افتحها من جديد من لوحة الإدارة.';
          return;
        }
        return response.json().then(function (state) {
          var seen = JSON.stringify(state);
          if (seen !== last) {
            last = seen;
            place.textContent = '';
            var add = function (text) { var p = document.createElement('p'); p.textContent = text; place.append(p); };
            if (state.report === null) add(place.dataset.scenario ? 'تُفتح الشاشة…' : 'الشاشة مفتوحة للتصفح.');
            else {
              add('المقاس الفعلي ' + state.report.width + '×' + state.report.height + ' · الخط ' + state.report.scale + ' · الصور الظاهرة ' + state.report.images.length);
              if (place.dataset.scenario) {
                state.problems.slice(0, 8).forEach(add);
                if (state.problems.length === 0) add('القياسات سليمة. تصفّح ما تغيّر ثم حدّث الصفحة لاعتماد الشاشة.');
              } else state.report.overflow.slice(0, 8).forEach(function (where) { add('نص أو عنصر مقصوص: ' + where); });
            }
          }
          setTimeout(tick, 2500);
        });
      }).catch(function () { setTimeout(tick, 6000); });
    };
    setTimeout(tick, 1500);
  });
})();
