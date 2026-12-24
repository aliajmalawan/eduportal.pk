/* Product showcase — ten modules, ten real screens.
 *
 * The markup is complete without this file: all ten tabs are real buttons,
 * all ten panels of copy render stacked and readable, and the first
 * screenshot is there at full size. This adds the cross-fade, the toast and
 * the walkthrough that advances by itself.
 *
 * It used to do rather more. When every tab pointed at a different corner of
 * one composite dashboard, this file worked out a zoom scale that still fit
 * the highlighted panel, solved the transform-origin that kept that panel
 * inside the frame, and walked a cursor down to the module's row in the
 * product's own sidebar. Each tab now has a screenshot of its own module, so
 * there is no region to point at -- the whole image is the answer -- and all
 * of that geometry is gone rather than left running against pictures it no
 * longer describes.
 *
 * One code path. Autoplay calls select() with the next index; a click, a tap
 * and an arrow key call the same function with the index the visitor chose.
 * There is no separate "auto" mode that can drift out of step with the real
 * one.
 */
(function () {
  var root = document.getElementById('showcaseRoot');
  if (!root) return;

  var tabs = Array.prototype.slice.call(root.querySelectorAll('.showcase-tab'));
  var panels = Array.prototype.slice.call(root.querySelectorAll('.showcase-panel'));
  var shots = Array.prototype.slice.call(root.querySelectorAll('.showcase-img'));
  var layer = root.querySelector('.showcase-shots');
  var spot = document.getElementById('showcaseSpot');
  var stage = root.querySelector('.showcase-stage');
  var strip = root.querySelector('.showcase-tabs');
  var toast = document.getElementById('showcaseToast');
  if (!tabs.length || tabs.length !== panels.length || tabs.length !== shots.length) return;
  if (!stage || !toast || !layer || !spot) return;

  var toastTitle = toast.querySelector('.showcase-toast-body b');
  var toastMeta = toast.querySelector('.showcase-toast-body span');

  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)');
  var still = !!(reduce && reduce.matches);

  var DWELL = 4000;   // how long one panel holds before the next
  var current = -1;
  var playing = false;

  /* A tab is a screen plus a list of panels to point out on it.
   *
   * Nine of the ten have a single step, and behave exactly as one box per
   * tab did. The dashboard has two -- the six figures along the top, then
   * the five cards underneath -- because one box cannot describe a screen
   * whose whole point is that it holds both. Each step gets its own dwell,
   * its own countdown and its own toast; the tab only gives way once it has
   * run out of steps. */
  var stepsOf = tabs.map(function (t) {
    try {
      var list = JSON.parse(t.dataset.steps || '[]');
      return list.length ? list : [];
    } catch (e) {
      return [];   // the screenshot still shows, it just stops pointing
    }
  });
  var step = 0;

  /* Two independent clocks, and keeping them apart matters.
   *
   * seqTimers run the walkthrough for the module now on screen -- which is
   * now just the toast, once the picture has settled. advanceTimer is the
   * separate one that moves to the next module. Stopping the autoplay must
   * cancel only the second. When they shared one list, stopping also
   * cancelled the toast that was still on its way, so picking a tab showed
   * the previous tab's notification and then nothing. */
  var seqTimers = [];
  var advanceTimer = 0;
  var inView = false;

  function clearSeq() {
    seqTimers.forEach(clearTimeout);
    seqTimers = [];
  }
  function later(fn, ms) {
    seqTimers.push(setTimeout(fn, ms));
  }

  /* Lucide has already replaced every <i data-lucide> with an <svg> by the
   * time this runs, so swapping the attribute achieves nothing on its own --
   * the library has to be asked to redraw. If it is not there, the toast
   * simply keeps the icon it was rendered with, which is still a real icon
   * rather than a gap. */
  function setToastIcon(name) {
    var holder = toast.querySelector('.showcase-toast-icon');
    if (!holder) return;
    holder.innerHTML = '<i data-lucide="' + name + '"></i>';
    if (window.lucide && typeof window.lucide.createIcons === 'function') {
      try { window.lucide.createIcons(); } catch (e) { /* icon only */ }
    }
  }

  /* The next screen should be decoded before it is faded up, not during.
   *
   * All ten images are in the markup and nine of them are lazy, so the one
   * the autoplay is about to reach may not have arrived yet -- and a
   * cross-fade to an image that is still loading is a fade to blank. Asking
   * for it a dwell early means it is nearly always ready by the time its
   * turn comes. Nothing depends on the result: if it fails, the fade still
   * runs, it just may catch the image mid-load.
   */
  function warm(i) {
    var img = shots[i];
    if (!img || img.dataset.warm) return;
    img.dataset.warm = '1';
    img.loading = 'eager';
    if (typeof img.decode === 'function') {
      img.decode().catch(function () { /* fade anyway */ });
    }
  }

  /* The screenshot's box, in the frame's coordinates.
   *
   * Every spot in index.php is a percentage of its OWN image, which is the
   * only way to write it down that survives a change of frame. But the
   * spotlight is positioned against the frame, and with object-fit: contain
   * the two images that are not 16:9 do not fill it -- fee-collection is 3:2
   * and ai-parent-assistant is 2.08, so each sits inside the frame with a
   * margin at two of its edges. Drawing their boxes straight from the
   * percentages would land them off the panel by that margin.
   *
   * So: work out where contain actually put the picture, then re-express the
   * box against the frame. For the eight that match the frame it comes back
   * unchanged.
   */
  function frameBox(img, x, y, w, h) {
    var fw = stage.clientWidth, fh = stage.clientHeight;
    // The authored width/height, not naturalWidth -- this can run before the
    // image has loaded, and then naturalWidth is 0.
    var nw = parseFloat(img.getAttribute('width')) || img.naturalWidth;
    var nh = parseFloat(img.getAttribute('height')) || img.naturalHeight;
    if (!fw || !fh || !nw || !nh) return [x, y, w, h];

    var dw = fw, dh = fh;
    if (nw / nh > fw / fh) dh = fw * nh / nw;   // letterboxed: bars top and bottom
    else dw = fh * nw / nh;                     // pillarboxed: bars left and right
    var ox = (fw - dw) / 2, oy = (fh - dh) / 2;

    return [
      (ox + x / 100 * dw) / fw * 100,
      (oy + y / 100 * dh) / fh * 100,
      (w / 100 * dw) / fw * 100,
      (h / 100 * dh) / fh * 100
    ];
  }

  /* How far to zoom, given what has to stay visible.
   *
   * The tab asks for a zoom and the stylesheet's --sf pushes it further on
   * narrow screens. But neither of them knows how big the panel is: the
   * attendance tab highlights a strip 52% of the image wide, and on a phone
   * the combined zoom would leave a window narrower than that -- the
   * spotlight would run off both sides at once. So the panel gets the last
   * word, with a little room so its border is not flush against the edge. */
  function scaleFor(base, w, h) {
    var sf = parseFloat(getComputedStyle(layer).getPropertyValue('--sf')) || 1;
    return Math.max(1, Math.min(base * sf, 100 / (w + 3), 100 / (h + 3)));
  }

  /* Where to anchor that zoom.
   *
   * Scaling by s around an origin o leaves the image showing the slice
   * [o(1 - 1/s), o + (1 - o)/s]. Anchoring straight on the panel's centre is
   * what you want until the panel is near an edge -- the dashboard's
   * attendance card sits at 87% across, and at 2.4x that would push a third
   * of it past the right-hand side of the frame, spotlight and all.
   *
   * So: centre a window of width 1/s on the panel, slide that window back
   * inside the frame, and solve for the origin that produces it.
   */
  function originFor(pos, size, s) {
    if (s <= 1) return 50;
    var win = 100 / s;
    var left = pos + size / 2 - win / 2;
    left = Math.max(0, Math.min(100 - win, left));
    return left / (1 - 1 / s);
  }

  /* Keep the chosen tab in the rail.
   *
   * Below the split layout the tab list is a horizontal scroller -- far more
   * tabs than fit a phone -- and it never moved. The walkthrough advanced on
   * time, but from the third module onwards the active tab and its countdown
   * were off screen entirely, so the picture changed while the tabs sat
   * frozen with nothing visibly selected.
   *
   * Scrolls the strip only. scrollTo on the element cannot move the page, so
   * the section does not jump under the visitor while they are reading it.
   */
  function revealTab(tab) {
    if (!strip) return;
    var slack = strip.scrollWidth - strip.clientWidth;
    if (slack <= 0) return;   // the wide layout shows all ten at once

    // Centre it where there is room, and sit flush at either end rather than
    // leaving a half-tab of empty rail.
    var target = tab.offsetLeft - (strip.clientWidth - tab.offsetWidth) / 2;
    target = Math.max(0, Math.min(slack, target));
    if (Math.abs(target - strip.scrollLeft) < 2) return;

    try {
      strip.scrollTo({ left: target, behavior: still ? 'auto' : 'smooth' });
    } catch (e) {
      strip.scrollLeft = target;   // older engines without the options form
    }
  }

  function select(next, fromUser) {
    if (next === current) return;
    clearSeq();
    clearTimeout(advanceTimer);

    var tab = tabs[next];

    // --- tabs ---------------------------------------------------------
    tabs.forEach(function (t, i) {
      var on = i === next;
      t.classList.toggle('is-active', on);
      t.classList.remove('is-timing');
      t.setAttribute('aria-selected', on ? 'true' : 'false');
      t.tabIndex = on ? 0 : -1;
    });

    revealTab(tab);

    // --- copy, sliding out the way the new one slides in ---------------
    panels.forEach(function (p, i) {
      p.classList.toggle('is-leaving', i === current);
      p.classList.toggle('is-active', i === next);
    });

    // --- the screen ----------------------------------------------------
    // A cross-fade: the outgoing image keeps its place underneath while the
    // incoming one comes up over it, so the frame never shows its own
    // background between two screenshots.
    warm(next);
    shots.forEach(function (img, i) {
      img.classList.toggle('is-active', i === next);
    });
    // Ask for the one after this while there is a whole dwell to get it.
    warm((next + 1) % shots.length);

    current = next;
    runStep(0);
  }

  /* Point out one panel of the screen that is already up.
   *
   * Called by select() for a tab's first panel, and by the clock for each
   * one after it. Nothing here touches the tab, the copy or the image --
   * within a tab those stay put, and only the zoom, the box and the toast
   * move. */
  function runStep(which) {
    clearSeq();
    clearTimeout(advanceTimer);

    var tab = tabs[current];
    var steps = stepsOf[current];
    step = which;

    var it = steps[which];
    var box = it && it.spot;
    var hasSpot = !!(box && box.length === 4);
    var x, y, w, h;
    if (hasSpot) {
      var f = frameBox(shots[current], box[0], box[1], box[2], box[3]);
      x = f[0]; y = f[1]; w = f[2]; h = f[3];
      spot.style.setProperty('--sx', x + '%');
      spot.style.setProperty('--sy', y + '%');
      spot.style.setProperty('--sw', w + '%');
      spot.style.setProperty('--sh', h + '%');
    }

    function zoomIn() {
      if (!hasSpot) return;
      var s = scaleFor(parseFloat(it.zoom) || 1, w, h);
      // One number, settled here: the stylesheet scales by it and the
      // spotlight divides by it, so the border is 2px at any zoom.
      layer.style.setProperty('--s', s);
      layer.style.setProperty('--ox', originFor(x, w, s) + '%');
      layer.style.setProperty('--oy', originFor(y, h, s) + '%');
    }
    function zoomOut() {
      layer.style.setProperty('--s', '1');
      layer.style.setProperty('--ox', '50%');
      layer.style.setProperty('--oy', '50%');
    }

    stage.classList.remove('is-toasting', 'is-lit');

    if (still) {
      // No walkthrough: the end of the sequence, straight away.
      zoomIn();
      stage.classList.add('is-lit', 'is-toasting');
      fillToast(it);
      return;
    }

    /* The sequence. Pull back so the whole screen is there to be taken in,
     * let the cross-fade finish, then push in on the panel being described
     * and light it. The product only speaks once you can see what it is
     * talking about. Roughly 1.5s of a 4s dwell, so the panel itself is on
     * screen for most of the time rather than the animation.
     *
     * Pulling back between two panels of the SAME screen is deliberate: it
     * is what says "and now this other part", instead of the box appearing
     * to teleport across a picture that never moved. */
    zoomOut();
    later(function () {
      zoomIn();
      stage.classList.add('is-lit');
    }, 900);
    later(function () {
      fillToast(it);
      stage.classList.add('is-toasting');
    }, 1500);

    /* Whether the move came from the visitor or from the clock, the next one
     * is scheduled the same way. Picking a tab restarts its four seconds
     * rather than ending the walkthrough: the section is meant to keep
     * going, and a visitor who wants to stay on a module can simply pick it
     * again. */
    if (playing) scheduleNext(tab);
  }

  function scheduleNext(tab) {
    tab.style.setProperty('--sc-dwell', DWELL + 'ms');
    // Restart the countdown bar: re-adding a class in the same frame does not
    // replay a CSS animation, so the layout has to be read in between.
    tab.classList.remove('is-timing');
    void tab.offsetWidth;
    tab.classList.add('is-timing');
    clearTimeout(advanceTimer);
    advanceTimer = setTimeout(function () {
      // Another panel on this same screen first, if the tab has one.
      if (step + 1 < stepsOf[current].length) runStep(step + 1);
      else select((current + 1) % tabs.length);
    }, DWELL);
  }

  function fillToast(it) {
    var parts = it && it.toast;
    if (!parts || parts.length < 3) return;
    setToastIcon(parts[0]);
    toastTitle.textContent = parts[1];
    toastMeta.textContent = parts[2];
  }

  /* playing is set BEFORE the first select(), so that select() schedules the
   * advance itself and the opening module gets its full dwell. Setting it
   * afterwards would skip straight past the first tab. */
  function play() {
    if (playing || still) return;
    playing = true;
    if (current < 0) select(0);
    else scheduleNext(tabs[current]);
  }

  /* Pauses the advance. The only reasons left are the two the visitor cannot
   * see: the section is off screen, or the tab is in the background. Nothing
   * a visitor does to the section itself stops it any more.
   *
   * The sequence already under way is left to finish, so the module on screen
   * still gets its notification. */
  function stop() {
    playing = false;
    clearTimeout(advanceTimer);
    tabs.forEach(function (t) { t.classList.remove('is-timing'); });
  }

  // --- input ------------------------------------------------------------
  tabs.forEach(function (tab, i) {
    tab.addEventListener('click', function () { select(i, true); });
  });

  // Standard tablist keys, so the section is usable without a mouse.
  strip.addEventListener('keydown', function (e) {
    var map = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 };
    var next = null;
    if (map[e.key]) next = (current + map[e.key] + tabs.length) % tabs.length;
    else if (e.key === 'Home') next = 0;
    else if (e.key === 'End') next = tabs.length - 1;
    if (next === null) return;
    e.preventDefault();
    select(next, true);
    tabs[next].focus();
  });

  /* Hovering used to pause it and tabbing in used to pause it, and neither
   * ever started again on its own -- so resting the pointer over the section
   * while reading killed the walkthrough for as long as you stayed there.
   * Both are gone: the section keeps running whatever the pointer is doing. */

  /* Only runs while it is on screen. A walkthrough advancing in a section
   * nobody is looking at is work for nothing, and it means the visitor
   * arrives mid-sequence instead of at the first module. */
  if ('IntersectionObserver' in window) {
    var obs = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        inView = entry.isIntersecting;
        if (inView) {
          if (current < 0) select(0);
          play();
        } else {
          stop();
        }
      });
    }, { threshold: 0.35 });
    obs.observe(root);
  } else {
    select(0);
  }

  /* A background tab should not burn through modules nobody is watching --
   * but it has to start again on return. This only stopped before, which
   * meant switching to another tab and coming back left the walkthrough dead
   * with no way to restart it short of scrolling the section out of view and
   * back. */
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) {
      stop();
    } else if (inView) {
      play();
    }
  });

  /* The frame's size is in both answers -- frameBox() converts against it and
   * crossing a breakpoint changes the stylesheet's zoom multiplier -- and
   * both were solved for the old one. Re-running the current tab puts it
   * right; debounced, because a drag fires this continuously. */
  var resizeTimer = 0;
  window.addEventListener('resize', function () {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(function () {
      if (current < 0) return;
      runStep(step);
    }, 200);
  }, { passive: true });
})();
