/* Coloc.Work visitor counter for the admin dashboard (Visitors tab).
   Sends each page view, and WhatsApp / call clicks, to /track.php after the page has loaded.
   No cookies: a random id in localStorage counts unique visitors, and sessionStorage keeps
   where this visit came from (referrer, utm_*, gclid, fbclid) so a lead can be credited to it.
   Browsers where someone has signed in to /admin/ are not counted. */
(function () {
  try {
    if (navigator.webdriver) return;
    var ls = window.localStorage, ss = window.sessionStorage;
    if (ls.getItem('coloc_notrack')) return;
    var rid = function () { return Math.random().toString(36).slice(2, 12) + Date.now().toString(36); };
    var vid = ls.getItem('coloc_vid');
    if (!vid) { vid = rid(); ls.setItem('coloc_vid', vid); }
    var sid = ss.getItem('coloc_sid'), src;
    if (!sid) {
      sid = rid(); ss.setItem('coloc_sid', sid);
      var q = new URLSearchParams(location.search);
      src = { r: document.referrer || '', u: q.get('utm_source') || '', m: q.get('utm_medium') || '',
              c: q.get('utm_campaign') || '', g: q.has('gclid') ? 1 : 0, f: q.has('fbclid') ? 1 : 0 };
      ss.setItem('coloc_src', JSON.stringify(src));
    } else {
      src = JSON.parse(ss.getItem('coloc_src') || '{}');
    }

    var send = function (e) {
      var d = { e: e, p: location.pathname, v: vid, s: sid }, k;
      for (k in src) d[k] = src[k];
      var body = JSON.stringify(d);
      if (navigator.sendBeacon) navigator.sendBeacon('/track.php', new Blob([body], { type: 'text/plain' }));
      else fetch('/track.php', { method: 'POST', body: body, keepalive: true });
    };

    // page views, including the app's in-page navigation
    var last = '';
    var view = function () { if (location.pathname !== last) { last = location.pathname; send('view'); } };
    ['pushState', 'replaceState'].forEach(function (m) {
      var orig = history[m];
      history[m] = function () { var r = orig.apply(this, arguments); setTimeout(view, 0); return r; };
    });
    addEventListener('popstate', function () { setTimeout(view, 0); });

    // WhatsApp and phone clicks
    document.addEventListener('click', function (ev) {
      var a = ev.target && ev.target.closest && ev.target.closest('a[href]');
      if (!a) return;
      var h = a.getAttribute('href') || '';
      if (/wa\.me|whatsapp\.com/i.test(h)) send('whatsapp');
      else if (/^tel:/i.test(h)) send('call');
    }, true);

    // used by the contact form: credits the lead to this visit's source
    window.colocTrack = { src: function () { return src; }, lead: function () { send('lead'); } };

    if (document.readyState === 'complete') view(); else addEventListener('load', view);
  } catch (e) { /* counting must never break the site */ }
})();
