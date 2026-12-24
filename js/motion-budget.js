/* Stop paying for animation nobody is watching.
 *
 * This page ends up with around eighty-five looping animations once every
 * section has been scrolled past: pulses travelling down the ecosystem's
 * sixteen spokes, the multi-campus connectors, the hero's float and glow, the
 * AI section's scanning dot field. Each one is cheap. Together, on a mid-range
 * Android, they are not -- and they keep running long after the section that
 * owns them has left the screen, because the .visible class that started them
 * is never taken away.
 *
 * So: pause a section's loops while it is off screen, and let them pick up
 * where they left off when it returns. Pausing rather than cancelling matters
 * -- an ambient loop that restarted from frame zero every time you scrolled
 * back would draw attention to itself, which is the opposite of ambient.
 *
 * ONLY infinite animations are touched, and that restriction is the whole
 * design. The first version of this did it in CSS, with animation-play-state
 * on the section and everything inside it, which also caught the one-shot
 * entrances -- and a card whose 460ms arrival is paused at frame zero is a
 * card stuck at opacity 0. Scrolling quickly past a grid left it permanently
 * blank. The Web Animations API can tell the two apart by iteration count,
 * which CSS cannot, so the filtering happens here instead.
 *
 * Nothing here changes what the page looks like at rest. With this file
 * absent, blocked or broken, every animation runs exactly as it did before.
 */
(function () {
  var main = document.getElementById('main');
  if (!main || !('IntersectionObserver' in window) || !document.getAnimations) return;

  // Under reduced motion there is nothing left looping to pause.
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)');
  if (reduce && reduce.matches) return;

  var sections = Array.prototype.slice.call(main.querySelectorAll('section'));
  if (!sections.length) return;

  function isLoop(animation) {
    try {
      return !!animation.effect && animation.effect.getTiming().iterations === Infinity;
    } catch (e) {
      return false;
    }
  }

  function elementOf(animation) {
    var target = animation.effect && animation.effect.target;
    if (!target) return null;
    // Pseudo-element animations report their owner element as the target.
    return target.nodeType === 1 ? target : (target.parentElement || null);
  }

  /* Re-queried on every change rather than cached: an animation only exists
   * once its rule applies, and most of these start when the scroll-reveal
   * adds .visible -- long after this file has run. */
  function setLoops(scope, paused) {
    document.getAnimations().forEach(function (animation) {
      if (!isLoop(animation)) return;
      var el = elementOf(animation);
      if (!el || !scope.contains(el)) return;
      if (paused) {
        if (animation.playState === 'running') animation.pause();
      } else if (animation.playState === 'paused') {
        animation.play();
      }
    });
  }

  /* A generous margin either side, so a section is already running by the
   * time it is looked at. Resuming exactly at the viewport edge is visible:
   * you catch the first frame of the loop instead of arriving mid-flow. */
  var obs = new IntersectionObserver(function (entries) {
    entries.forEach(function (entry) {
      setLoops(entry.target, !entry.isIntersecting);
    });
  }, { rootMargin: '300px 0px 300px 0px' });

  sections.forEach(function (section) { obs.observe(section); });

  /* A background tab should cost nothing. Browsers throttle timers there but
   * not compositor-driven animation, and a phone holding the page behind
   * something else is exactly where this matters most. */
  document.addEventListener('visibilitychange', function () {
    setLoops(main, document.hidden);
  });
})();
