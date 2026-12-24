/* Hero product screen — parallax, counter and chart.
 *
 * Everything here is decoration on markup that is already finished: the
 * screenshot, the video link and the three cards all render, read and work
 * with this file absent. The CSS owns the float, the zoom, the glow and the
 * notification cycle; this adds only the three things CSS cannot do —
 * following the pointer, counting a number up, and giving the chart new
 * values.
 *
 * The cards are aria-hidden decoration, so none of this reaches assistive
 * technology and nothing here changes what the page means.
 */
(function () {
  var hero = document.getElementById('heroDashboard');
  if (!hero) return;

  // Honour the visitor's motion preference. The numbers stay at their final
  // values and the chart keeps the heights in the markup — the cards are
  // still complete, just still.
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)');
  if (reduce && reduce.matches) return;

  /* ---------------------------------------------------------------
     Parallax — pointer only, desktop only.

     The offset is written to a CSS custom property rather than to
     style.transform, so the stylesheet keeps control of how far each
     layer moves: the screen uses --hero-px directly, the cards
     multiply it. Touch is excluded because there is no hovering
     pointer to follow, and below the split layout the screen is the
     full width of the column with nowhere to lean.
     --------------------------------------------------------------- */
  var fine = window.matchMedia('(min-width: 992px) and (pointer: fine)');
  if (fine.matches) {
    var tx = 0, ty = 0, cx = 0, cy = 0, frame = 0;
    var MAX = 9; // px at the screen layer; the cards travel 1.9x this.

    function follow() {
      frame = 0;
      // Ease toward the target instead of jumping to it, so a fast flick of
      // the mouse becomes a glide rather than a snap.
      cx += (tx - cx) * 0.08;
      cy += (ty - cy) * 0.08;
      hero.style.setProperty('--hero-px', cx.toFixed(2));
      hero.style.setProperty('--hero-py', cy.toFixed(2));
      if (Math.abs(tx - cx) > 0.05 || Math.abs(ty - cy) > 0.05) {
        frame = requestAnimationFrame(follow);
      }
    }
    function queue() {
      if (!frame) frame = requestAnimationFrame(follow);
    }

    // Listen on the hero section, not the window: outside it the screen has
    // no reason to react, and this keeps the handler off every other scroll
    // and move on the page.
    var scene = hero.closest('.hero') || hero;
    scene.addEventListener('mousemove', function (e) {
      var r = scene.getBoundingClientRect();
      if (!r.width || !r.height) return;
      // -1..1 from the centre of the hero, inverted: the screen leans toward
      // the pointer the way a held object tips toward a light.
      tx = -((e.clientX - r.left) / r.width - 0.5) * 2 * MAX;
      ty = -((e.clientY - r.top) / r.height - 0.5) * 2 * MAX;
      queue();
    }, { passive: true });
    scene.addEventListener('mouseleave', function () {
      tx = 0; ty = 0;
      queue();
    }, { passive: true });
  }

  /* ---------------------------------------------------------------
     The fee counter.

     Counts once to the value already in the markup, then adds a small
     amount every few seconds. The point is to show that the figure is
     live, so the increments are the size of a single fee voucher, not
     a jackpot.
     --------------------------------------------------------------- */
  var value = hero.querySelector('[data-count-to]');
  if (value) {
    var target = parseInt(value.getAttribute('data-count-to'), 10) || 0;
    var prefix = value.getAttribute('data-count-prefix') || '';
    var shown = 0;

    // Pakistani digit grouping (6,43,250), matching the figure the markup
    // ships with and the format inside the product.
    function money(n) {
      var s = String(Math.round(n));
      if (s.length <= 3) return s;
      var last3 = s.slice(-3);
      var rest = s.slice(0, -3).replace(/\B(?=(\d{2})+(?!\d))/g, ',');
      return rest + ',' + last3;
    }
    function paint(n) {
      value.textContent = prefix + money(n);
    }

    var start = 0, from = 0, to = target, DUR = 1600, raf = 0;
    function step(now) {
      if (!start) start = now;
      var t = Math.min(1, (now - start) / DUR);
      // Ease out: fast at first, settling into the final figure.
      var e = 1 - Math.pow(1 - t, 3);
      shown = from + (to - from) * e;
      paint(shown);
      if (t < 1) raf = requestAnimationFrame(step);
      else raf = 0;
    }
    function countTo(next) {
      from = shown; to = next; start = 0;
      if (!raf) raf = requestAnimationFrame(step);
    }

    paint(0);
    countTo(target);

    // A hidden tab should not be running animations; the interval is cheap
    // but the repaint it causes is not, and browsers throttle it unevenly.
    setInterval(function () {
      if (document.hidden) return;
      countTo(to + 900 + Math.floor(Math.random() * 3600));
    }, 6500);
  }

  /* ---------------------------------------------------------------
     The chart.

     New heights every few seconds, transitioned by the stylesheet.
     Kept inside a plausible attendance band — a bar that drops to 20%
     would be telling a story about the school that isn't true.
     --------------------------------------------------------------- */
  var bars = document.getElementById('heroBars');
  if (bars) {
    var cols = Array.prototype.slice.call(bars.children);
    setInterval(function () {
      if (document.hidden) return;
      cols.forEach(function (col) {
        col.style.setProperty('--h', (62 + Math.floor(Math.random() * 36)) + '%');
      });
    }, 5200);
  }
})();
