/* How far down a long page you are.
 *
 * This homepage is close to twenty thousand pixels. A thin line filling
 * across the top is the cheapest honest answer to "how much of this is
 * left", and unlike a scrollbar it is visible on a phone.
 *
 * Progressive enhancement: the element is created here rather than sitting in
 * the markup, so a visitor without JavaScript never gets an empty bar that
 * cannot fill. Nothing else on the page depends on it.
 *
 * The work per frame is one custom property write. Scroll events are
 * coalesced through requestAnimationFrame, so a fast flick costs one update
 * per painted frame rather than one per event.
 */
(function () {
  var doc = document.documentElement;
  if (!doc) return;

  /* An indicator, not decoration -- but someone who has asked for less motion
   * has asked for less of exactly this kind of thing, a bar that animates
   * continuously as they scroll. They keep the native scrollbar. */
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)');
  if (reduce && reduce.matches) return;

  var bar = document.createElement('div');
  bar.className = 'scroll-progress';
  // Decoration over information the browser already gives: the scrollbar says
  // the same thing, so this is hidden from assistive technology rather than
  // announced as a second, redundant progress reading.
  bar.setAttribute('aria-hidden', 'true');
  document.body.appendChild(bar);

  var queued = false;

  function update() {
    queued = false;
    var max = doc.scrollHeight - window.innerHeight;
    // A page shorter than the window has nothing to report.
    var pct = max > 0 ? Math.min(1, Math.max(0, window.scrollY / max)) : 0;
    bar.style.setProperty('--p', pct.toFixed(4));
  }

  function queue() {
    if (queued) return;
    queued = true;
    requestAnimationFrame(update);
  }

  window.addEventListener('scroll', queue, { passive: true });
  // The page gets taller as lazy images arrive, which moves the denominator.
  window.addEventListener('resize', queue, { passive: true });
  if ('ResizeObserver' in window) {
    new ResizeObserver(queue).observe(document.body);
  }
  update();
})();
