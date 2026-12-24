/* Counting numbers up when their card arrives.
 *
 * CSS can animate almost everything on the analytics cards -- a line drawing
 * itself, a donut sweeping round, a bar growing -- but it cannot count. This
 * does only that, for elements marked data-count-to, and nothing else.
 *
 * The markup already contains the final figure as text, so with this file
 * absent, blocked or broken the cards read exactly as they should. All this
 * changes is that the number arrives over a second and a half instead of
 * being there from the start.
 *
 * Attributes, all optional except the first:
 *   data-count-to        the number to finish on
 *   data-count-prefix    text before it, e.g. "Rs. "
 *   data-count-suffix    text after it, e.g. "%" or "K"
 *   data-count-decimals  places to keep, default 0
 *   data-count-group     "1" to group thousands with commas
 */
(function () {
  /* Scoped to the analytics section on purpose. The hero has counters of its
   * own with the same attribute, but js/hero-live.js owns those -- they keep
   * ticking up after they land, which is part of that section's "live" feel.
   * Two scripts writing the same element would fight over it. */
  var root = document.getElementById('analytics');
  if (!root) return;
  var els = Array.prototype.slice.call(root.querySelectorAll('[data-count-to]'));
  if (!els.length) return;

  // Nothing here is information the visitor would otherwise miss -- the
  // final number is already on the page -- so with reduced motion we simply
  // leave it alone.
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)');
  if ((reduce && reduce.matches) || !('IntersectionObserver' in window)) return;

  function format(el, value) {
    var decimals = parseInt(el.getAttribute('data-count-decimals') || '0', 10);
    var out = value.toFixed(decimals);
    if (el.getAttribute('data-count-group') === '1') {
      var parts = out.split('.');
      parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
      out = parts.join('.');
    }
    return (el.getAttribute('data-count-prefix') || '') + out +
           (el.getAttribute('data-count-suffix') || '');
  }

  function run(el) {
    var target = parseFloat(el.getAttribute('data-count-to'));
    if (isNaN(target)) return;

    var DUR = 1500;
    var start = 0;

    function step(now) {
      if (!start) start = now;
      var t = Math.min(1, (now - start) / DUR);
      // Ease out: quick off the mark, settling onto the final figure rather
      // than stopping dead on it.
      var eased = 1 - Math.pow(1 - t, 3);
      el.textContent = format(el, target * eased);
      if (t < 1) requestAnimationFrame(step);
      else el.textContent = format(el, target);   // land exactly, not at 99.97
    }

    el.textContent = format(el, 0);
    requestAnimationFrame(step);
  }

  /* Counted once, when it is actually looked at. A number that has already
   * finished counting before the visitor scrolls to it has done nothing, and
   * one that restarts every time it scrolls past is a distraction. */
  var obs = new IntersectionObserver(function (entries) {
    entries.forEach(function (entry) {
      if (!entry.isIntersecting) return;
      obs.unobserve(entry.target);
      run(entry.target);
    });
  }, { threshold: 0.4 });

  els.forEach(function (el) { obs.observe(el); });
})();
