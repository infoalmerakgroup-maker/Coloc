/* Remote Team Support: pin the left column (sticky) + stack the right-side cards.
   The site uses GSAP ScrollSmoother (it transforms the content and disables native
   position:sticky), so we pin everything ourselves each frame with a transform.
   Natural positions come from live parent rects + measured layout offsets
   (feedback-free); a MutationObserver on #smooth-content keeps us in sync with the
   smooth-scroll, and a rAF loop drives idle/fallback updates. */
(function () {
  var TARGETS = [104, 160, 216, 272, 300]; // card stack tops
  var ASIDE_TARGET = 110;
  var MQ = '(min-width: 992px)';
  var base = null, asideBase = null, mW = 0;

  function measure(cards, list, aside) {
    for (var i = 0; i < cards.length; i++) cards[i].style.transform = '';
    if (aside) aside.style.transform = '';
    var lt = list.getBoundingClientRect().top;
    base = [];
    for (var j = 0; j < cards.length; j++) base.push(cards[j].getBoundingClientRect().top - lt);
    if (aside) asideBase = aside.getBoundingClientRect().top - aside.parentElement.getBoundingClientRect().top;
    mW = window.innerWidth;
  }

  function pin() {
    var cards = document.querySelectorAll('.sv-remote__card');
    if (!cards.length) return;
    var aside = document.querySelector('.sv-remote__aside');
    if (!window.matchMedia(MQ).matches) {
      for (var k = 0; k < cards.length; k++) { cards[k].style.transform = ''; cards[k].style.zIndex = ''; }
      if (aside) aside.style.transform = '';
      base = null; return;
    }
    var list = cards[0].parentElement;
    if (base === null || base.length !== cards.length || window.innerWidth !== mW) measure(cards, list, aside);
    var listRect = list.getBoundingClientRect();
    var listBottom = listRect.top + list.offsetHeight;
    for (var i = 0; i < cards.length; i++) {
      var c = cards[i];
      var naturalTop = listRect.top + base[i];
      var target = TARGETS[Math.min(i, TARGETS.length - 1)];
      var ty = naturalTop < target ? (target - naturalTop) : 0;
      var maxPinnedTop = listBottom - c.offsetHeight;
      if (naturalTop + ty > maxPinnedTop) ty = Math.max(0, maxPinnedTop - naturalTop);
      c.style.transform = ty ? ('translateY(' + ty.toFixed(1) + 'px)') : '';
      c.style.zIndex = String(10 + i);
    }
    // pin the left column ("Remote Team Support") while the section scrolls past
    if (aside && asideBase !== null) {
      var row = aside.parentElement;
      var rowRect = row.getBoundingClientRect();
      var aNat = rowRect.top + asideBase;
      var aTy = aNat < ASIDE_TARGET ? (ASIDE_TARGET - aNat) : 0;
      var aMax = (rowRect.top + row.offsetHeight) - aside.offsetHeight;
      if (aNat + aTy > aMax) aTy = Math.max(0, aMax - aNat);
      aside.style.transform = aTy ? ('translateY(' + aTy.toFixed(1) + 'px)') : '';
    }
  }

  var observing = false;
  function driver() {
    var sc = document.querySelector('#smooth-content');
    if (sc && !observing) {
      observing = true;
      new MutationObserver(function () { pin(); }).observe(sc, { attributes: true, attributeFilter: ['style'] });
      window.addEventListener('resize', pin, { passive: true });
    }
    try { pin(); } catch (e) {}
    requestAnimationFrame(driver);
  }

  if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    requestAnimationFrame(driver);
  }
})();
