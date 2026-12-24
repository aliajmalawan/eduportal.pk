/* Mobile-apps section: the role chips choose what the phone shows.
 *
 * Each role either owns a slider of app screens or falls back to the default
 * picture. A slider lists the roles it serves in data-roles (Parents and
 * Students share one; Teachers have their own). The markup is complete
 * without this file -- the default picture is there and every slider stays
 * hidden -- so with JavaScript off nothing is broken, the chips are just inert.
 */
(function () {
  var roles = Array.prototype.slice.call(document.querySelectorAll('.mobile-role[data-role]'));
  var plain = document.getElementById('appShowcaseDefault');
  var els = Array.prototype.slice.call(document.querySelectorAll('.app-slider[data-roles]'));
  if (!roles.length || !plain || !els.length) return;

  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function build(slider) {
    var track = slider.querySelector('.app-slider-track');
    var slides = Array.prototype.slice.call(track.children);
    var dots = Array.prototype.slice.call(slider.querySelectorAll('.app-slider-dot'));
    var prev = slider.querySelector('.app-slider-prev');
    var next = slider.querySelector('.app-slider-next');
    var live = slider.querySelector('.app-slider-status');
    var served = slider.dataset.roles.split(' ');
    var index = 0, timer = 0, open = false, held = false, visible = true;

    function go(i) {
      index = (i + slides.length) % slides.length;
      track.style.transform = 'translateX(' + (-index * 100) + '%)';
      slides.forEach(function (s, n) { s.setAttribute('aria-hidden', n === index ? 'false' : 'true'); });
      dots.forEach(function (d, n) {
        d.classList.toggle('is-active', n === index);
        d.setAttribute('aria-current', n === index ? 'true' : 'false');
      });
      if (live) live.textContent = 'Screen ' + (index + 1) + ' of ' + slides.length;
    }

    function stop() { clearInterval(timer); timer = 0; }
    function play() {
      stop();
      if (reduce || !open || held || !visible) return;
      timer = setInterval(function () { go(index + 1); }, 3500);
    }

    prev.addEventListener('click', function () { go(index - 1); play(); });
    next.addEventListener('click', function () { go(index + 1); play(); });
    dots.forEach(function (d, n) { d.addEventListener('click', function () { go(n); play(); }); });

    slider.addEventListener('mouseenter', function () { held = true; stop(); });
    slider.addEventListener('mouseleave', function () { held = false; play(); });
    slider.addEventListener('focusin', function () { held = true; stop(); });
    slider.addEventListener('focusout', function () { held = false; play(); });
    slider.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowLeft') { go(index - 1); }
      else if (e.key === 'ArrowRight') { go(index + 1); }
    });

    // Swipe on touch screens.
    var startX = null;
    slider.addEventListener('touchstart', function (e) { startX = e.touches[0].clientX; }, { passive: true });
    slider.addEventListener('touchend', function (e) {
      if (startX === null) return;
      var dx = e.changedTouches[0].clientX - startX;
      startX = null;
      if (Math.abs(dx) > 40) { go(index + (dx < 0 ? 1 : -1)); play(); }
    }, { passive: true });

    if ('IntersectionObserver' in window) {
      new IntersectionObserver(function (entries) {
        visible = entries[0].isIntersecting;
        play();
      }).observe(slider.parentNode);
    }

    return {
      // Called on every chip click. Returns whether this slider is now showing.
      update: function (name) {
        var was = open;
        open = served.indexOf(name) !== -1;
        slider.hidden = !open;
        if (open && !was) {
          // Fetch every screen the moment the slider opens, so no slide is
          // ever still loading when it slides into view.
          slides.forEach(function (img) { img.loading = 'eager'; });
          go(0);
        }
        play();
        return open;
      }
    };
  }

  var sliders = els.map(build);

  function show(name) {
    roles.forEach(function (r) {
      var on = r.dataset.role === name;
      r.classList.toggle('mobile-role--accent', on);
      r.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    var any = false;
    sliders.forEach(function (s) { if (s.update(name)) any = true; });
    plain.hidden = any;
  }

  roles.forEach(function (r) {
    r.addEventListener('click', function () { show(r.dataset.role); });
  });
})();
