/* Job application popup — career.php and careers.php (general CV).
 *
 * Every "Apply Now" link points at #apply, so the page still works without
 * JavaScript (CSS :target opens the dialog). This script adds what :target
 * cannot: Escape and backdrop-click to close, a scroll lock on the page
 * behind, focus moved into the form and back to the button afterwards, and
 * a close that does not jump the page to the top.
 *
 * The server re-renders the dialog with .is-open when a submission has
 * errors, so the applicant sees them without clicking Apply Now again.
 */
(function () {
  var modal = document.getElementById('apply');
  if (!modal || !modal.classList.contains('apply-modal')) return;

  var lastFocus = null;

  function clearHash() {
    if (location.hash === '#apply' && window.history && history.replaceState) {
      history.replaceState(null, '', location.pathname + location.search);
    }
  }

  function focusFirstField() {
    var field = modal.querySelector('.apply-alert--error')
      ? modal.querySelector('.apply-alert--error')
      : modal.querySelector('.apply-form input:not([type=hidden]):not([tabindex="-1"]), .apply-form select, .apply-form textarea');
    if (!field) return;
    if (!field.hasAttribute('tabindex') && field.classList.contains('apply-alert')) {
      field.setAttribute('tabindex', '-1');
    }
    field.focus({ preventScroll: true });
  }

  function openModal(e) {
    if (e && e.preventDefault) e.preventDefault();
    lastFocus = document.activeElement;
    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');
    modal.scrollTop = 0;
    document.body.classList.add('apply-modal-open');
    if (window.lucide) window.lucide.createIcons();
    requestAnimationFrame(focusFirstField);
  }

  function closeModal(e) {
    if (e && e.preventDefault) e.preventDefault();
    modal.classList.remove('is-open');
    modal.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('apply-modal-open');
    // Without this, :target would keep the dialog visible after closing.
    clearHash();
    if (lastFocus && document.contains(lastFocus)) lastFocus.focus();
  }

  document.querySelectorAll('a[href="#apply"]').forEach(function (link) {
    link.addEventListener('click', openModal);
  });

  modal.querySelectorAll('.apply-modal-close').forEach(function (btn) {
    btn.addEventListener('click', closeModal);
  });

  // The overlay and the empty space around the card both count as backdrop.
  modal.addEventListener('click', function (e) {
    if (e.target === modal || e.target.classList.contains('apply-modal-dialog')) closeModal();
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && modal.classList.contains('is-open')) closeModal();
  });

  // Keep Tab inside the dialog while it is open.
  modal.addEventListener('keydown', function (e) {
    if (e.key !== 'Tab') return;
    var items = Array.prototype.filter.call(
      modal.querySelectorAll('a[href], button:not([disabled]), input:not([type=hidden]):not([tabindex="-1"]), select, textarea'),
      function (el) { return el.offsetParent !== null; }
    );
    if (!items.length) return;
    var first = items[0];
    var last = items[items.length - 1];
    if (e.shiftKey && document.activeElement === first) {
      e.preventDefault();
      last.focus();
    } else if (!e.shiftKey && document.activeElement === last) {
      e.preventDefault();
      first.focus();
    }
  });

  // Opened by the server (errors) or by a shared link ending in #apply.
  if (modal.classList.contains('is-open') || location.hash === '#apply') {
    openModal();
  }
})();
