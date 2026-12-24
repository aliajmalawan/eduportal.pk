/* Scroll reveal — one implementation for the whole site.
 *
 * Replaces three separate observers (an inline one in index.php,
 * js/feature-detail.js and js/cs-reveal.js) that used different thresholds and
 * different easing, so the same scroll gesture felt different from page to
 * page. Six of ten pages had no reveal at all.
 *
 * Purpose, not decoration: content entering in reading order is easier to
 * follow than a whole section appearing at once. Everything here is additive —
 * the markup is fully readable before this runs, and .js gates the parked
 * state so no-JS visitors never see hidden content.
 */
(function () {
  var SEL = '.reveal, .reveal-fd, .reveal-cs';

  /* Auto-reveal for pages that were never marked up for it.
   *
   * The homepage and the feature pages tag every block by hand; the inner
   * pages (features, pricing, careers, contact, FAQs, blog, about...) carry
   * almost no .reveal at all, so they sat completely still beside them.
   * Rather than hand-edit fifteen templates, this tags them here: inside
   * each <section> after the first, the container's blocks -- or, when a
   * block is a grid, its cards one by one, so a row arrives as a sequence.
   *
   * Guard rails, in order of importance:
   *  - only on pages with fewer than five hand-placed reveals, so pages
   *    that already choreograph their own motion are left exactly alone;
   *  - never the first section (the hero carries the LCP element);
   *  - never anything already on screen at load, which would otherwise
   *    blink out and back in;
   *  - never dialogs, fixed or sticky elements: the reveal's transform
   *    would re-anchor a position:fixed popup to its parent.
   * It runs only when JS does, so a no-JS visitor still sees every block. */
  (function autoTag() {
    if (document.querySelectorAll(SEL).length >= 5) return;
    var main = document.querySelector('main');
    if (!main) return;
    var sections = main.querySelectorAll('section');
    var fold = window.innerHeight || document.documentElement.clientHeight;

    function eligible(el) {
      if (!(el instanceof HTMLElement)) return false;
      if (el.matches('[role="dialog"], script, style, template, [hidden]')) return false;
      if (el.closest(SEL) || el.querySelector(SEL)) return false;
      var cs = getComputedStyle(el);
      if (cs.position === 'fixed' || cs.position === 'sticky' || cs.display === 'none') return false;
      return el.getBoundingClientRect().top > fold;
    }

    for (var s = 1; s < sections.length; s++) {
      var box = sections[s].querySelector(':scope > .container') || sections[s];
      Array.prototype.forEach.call(box.children, function (block) {
        var cs = getComputedStyle(block);
        var isGrid = (cs.display === 'grid' || cs.display === 'inline-grid'
          || (cs.display === 'flex' && cs.flexWrap === 'wrap')) && block.children.length > 1;
        var targets = isGrid ? block.children : [block];
        Array.prototype.forEach.call(targets, function (el) {
          if (eligible(el)) el.classList.add('reveal');
        });
      });
    }
  })();

  var els = Array.prototype.slice.call(document.querySelectorAll(SEL));
  if (!els.length) return;

  function showAll() {
    els.forEach(function (el) { el.classList.add('visible'); });
  }

  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)');
  if ((reduce && reduce.matches) || !('IntersectionObserver' in window)) {
    showAll();
    return;
  }

  /* Stagger siblings that share a parent, so a row of cards arrives as one
   * movement read left to right rather than all at once. Capped at three
   * steps: beyond that the last item feels late rather than sequenced. */
  var order = new WeakMap();
  els.forEach(function (el) {
    var parent = el.parentNode;
    if (!parent) return;
    var n = order.get(parent) || 0;
    order.set(parent, n + 1);
    el.dataset.revealIndex = String(Math.min(n, 2));
  });

  var obs = new IntersectionObserver(function (entries) {
    entries.forEach(function (entry) {
      if (!entry.isIntersecting) return;
      var el = entry.target;
      var delay = parseInt(el.dataset.revealIndex || '0', 10) * 60;
      if (delay) {
        setTimeout(function () { el.classList.add('visible'); }, delay);
      } else {
        el.classList.add('visible');
      }
      // Reveal once. Leaving elements observed meant the callback kept firing
      // for the life of the page, and re-entering a section could re-trigger
      // work for no visible gain.
      obs.unobserve(el);
    });
  }, { threshold: 0.1, rootMargin: '0px 0px -40px 0px' });

  els.forEach(function (el) { obs.observe(el); });
})();
