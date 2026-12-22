/*
 * Runs before the app inside the private screen preview (m4-screen-view.php). It changes nothing the app draws: it gives the app an
 * empty device of its own (storage in memory, a chosen date, platform and text size), sends the app's requests to the private copy,
 * refuses every other address, and passes on what the app measured. The server does not believe it: it compares and the owner decides.
 */
(function () {
  'use strict';
  var config = JSON.parse(document.getElementById('madar-screen').textContent);
  var origin = window.location.origin;
  var set = function (target, name, value) { Object.defineProperty(target, name, { configurable: true, get: function () { return value; } }); };

  // --- A device of its own ---
  function Store() {}
  Object.defineProperties(Store.prototype, {
    getItem: { value: function (k) { return Object.prototype.hasOwnProperty.call(this, k) ? this[k] : null; } },
    setItem: { value: function (k, v) { this[k] = String(v); } },
    removeItem: { value: function (k) { delete this[k]; } },
    clear: { value: function () { Object.keys(this).forEach(function (k) { delete this[k]; }, this); } },
    key: { value: function (i) { var keys = Object.keys(this); return i < keys.length ? keys[i] : null; } },
    length: { get: function () { return Object.keys(this).length; } }
  });
  var local = new Store();
  Object.keys(config.preferences).forEach(function (key) { local.setItem(key, JSON.stringify(config.preferences[key])); });
  set(window, 'localStorage', local);
  set(window, 'sessionStorage', new Store());
  set(window, 'indexedDB', undefined);
  set(window, 'Notification', undefined);
  set(window, 'BroadcastChannel', undefined);
  set(navigator, 'serviceWorker', undefined);
  set(navigator, 'geolocation', undefined);
  set(navigator, 'share', undefined);
  window.open = function () { return null; };

  var boxes = {};
  var address = function (r) { return new URL(typeof r === 'string' ? r : r.url, origin).href; };
  var box = function (name) {
    var kept = boxes[name] = boxes[name] || new Map();
    return {
      match: function (r) { var hit = kept.get(address(r)); return Promise.resolve(hit ? hit.clone() : undefined); },
      put: function (r, response) { kept.set(address(r), response); return Promise.resolve(); },
      delete: function (r) { return Promise.resolve(kept.delete(address(r))); },
      keys: function () { return Promise.resolve(Array.from(kept.keys()).map(function (url) { return new Request(url); })); }
    };
  };
  set(window, 'caches', {
    open: function (name) { return Promise.resolve(box(name)); },
    has: function (name) { return Promise.resolve(name in boxes); },
    delete: function (name) { var had = name in boxes; delete boxes[name]; return Promise.resolve(had); },
    keys: function () { return Promise.resolve(Object.keys(boxes)); },
    match: function () { return Promise.resolve(undefined); }
  });

  var agents = {
    android: ['Mozilla/5.0 (Linux; Android 15; Preview) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36', 'Linux armv8l'],
    ios: ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1', 'iPhone']
  };
  if (agents[config.platform]) {
    set(navigator, 'platform', agents[config.platform][1]);
    // The engine picks its drawing code from the real browser; only the parts of the app that ask for the platform see this.
    set(navigator, 'userAgent', agents[config.platform][0]);
    set(navigator, 'maxTouchPoints', 5);
  }
  document.documentElement.style.fontSize = (16 * config.scale) + 'px';
  // A phone reports its sizes again just after the first frame, and versions up to v5 need that to draw their first screen
  // (startup_splash.dart, fixed after it). A browser frame never does, so for them the text size is touched once and put back.
  if (config.settle) window.addEventListener('flutter-first-frame', function () {
    var size = function (by) { document.documentElement.style.fontSize = (16 * config.scale + by) + 'px'; };
    setTimeout(function () { size(0.1); setTimeout(function () { size(0); }, 300); }, 300);
  }, { once: true });

  if (config.date) {
    var Real = Date;
    var noon = new Real(config.date + 'T10:00:00');
    var shift = noon.getTime() - Real.now();
    window.Date = new Proxy(Real, {
      construct: function (target, args, made) { return args.length ? Reflect.construct(target, args, made) : new target(target.now() + shift); },
      apply: function (target) { return new target(target.now() + shift).toString(); },
      get: function (target, name) { return name === 'now' ? function () { return target.now() + shift; } : Reflect.get(target, name); }
    });
  }

  // --- Its requests ---
  /** Where a request of the app really goes, or null when the preview does not allow it. */
  var route = function (input) {
    var url = new URL(input, document.baseURI);
    if (url.protocol === 'data:' || url.protocol === 'blob:') return url.href;
    if (url.origin === origin) return url.pathname.indexOf(config.files) === 0 ? url.href : null;
    if (url.hostname === config.host && url.protocol === 'https:') {
      if ((url.pathname === '/admin/' || url.pathname === '/admin/index.php') && (url.searchParams.has('feed') || url.searchParams.has('library_media'))) return origin + config.feed + url.search;
      if (url.pathname.indexOf('/journey-media/') === 0) return origin + url.pathname;
      return null;
    }
    return config.covers.indexOf(input) !== -1 || config.covers.indexOf(url.href) !== -1 ? url.href : null;
  };
  var received = [];
  var isFeed = function (url) { return url.indexOf(origin + config.feed) === 0; };
  var remember = function (bytes) {
    if (!window.crypto || !crypto.subtle) return;
    crypto.subtle.digest('SHA-256', bytes).then(function (hash) {
      received.push(Array.from(new Uint8Array(hash)).map(function (b) { return b.toString(16).padStart(2, '0'); }).join(''));
      later();
    });
  };
  var realFetch = window.fetch.bind(window);
  window.fetch = function (input, init) {
    var asked = typeof input === 'string' ? input : (input.url || String(input));
    var url = route(asked);
    if (url === null) return Promise.reject(new TypeError('Not available in the preview'));
    var options = Object.assign({}, init);
    if (typeof input === 'object' && input.method) {
      options.method = options.method || input.method;
      options.headers = options.headers || input.headers;
    }
    var own = url.indexOf(origin) === 0;
    options.credentials = own ? 'same-origin' : 'omit';
    options.mode = own ? 'same-origin' : 'cors';
    options.referrerPolicy = 'no-referrer';
    delete options.integrity;
    return realFetch(url, options).then(function (response) {
      if (isFeed(url) && response.status === 200) response.clone().arrayBuffer().then(remember, function () {});
      return response;
    });
  };
  var open = XMLHttpRequest.prototype.open;
  XMLHttpRequest.prototype.open = function (method, input) {
    var url = route(String(input));
    if (url === null) throw new DOMException('Not available in the preview', 'NetworkError');
    var rest = Array.prototype.slice.call(arguments, 2);
    if (isFeed(url)) this.addEventListener('load', function () {
      if (this.status === 200 && this.response instanceof ArrayBuffer) remember(this.response.slice(0));
    });
    return open.apply(this, [method, url].concat(rest));
  };

  // --- What it measured ---
  var measured = null;
  var timer = 0;
  var send = function () {
    timer = 0;
    if (!measured) return;
    var body = JSON.stringify(Object.assign({}, measured, { received: received }));
    realFetch(config.report, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-Madar-Screen': config.key }, body: body }).catch(function () {});
  };
  var later = function () { if (measured && !timer) timer = setTimeout(send, 400); };
  window.madarScreen = {
    learner: JSON.stringify(config.learner),
    report: function (json) { measured = JSON.parse(json); later(); }
  };
})();
