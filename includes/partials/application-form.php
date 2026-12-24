<?php

/**
 * Public job-application form — shared by career.php (a specific role) and
 * careers.php (general CV submission when no roles are open).
 *
 * Which fields are required, optional, or hidden is controlled from the admin
 * panel (Careers -> Application Form), not hard-coded here. Every field below
 * reads its state from ep_application_field_required() / _visible(), and
 * includes/careers.php validates against the exact same configuration — so
 * the form and the server-side check can never disagree about what is
 * mandatory. That mismatch is what used to let a "required" field through
 * unfilled, or reject a submission the form itself marked optional.
 *
 * Fully server-rendered and works with JavaScript disabled: it posts back to
 * the page it is on, which re-renders it with errors and the entered values.
 *
 * Element ids are prefixed "apply-" so they cannot clash with the Get-Started
 * demo modal rendered on the same page; the name attributes are the
 * ep_job_applications column names.
 *
 * @var array<string, mixed>|null $job          Role applied to, or null for a general CV
 * @var array<int, string>         $formErrors
 * @var array<string, string>      $formValues
 */

$job = $job ?? null;

$formErrors = $formErrors ?? [];

$formValues = $formValues ?? [];

// Set by the admin preview (cms/application-form-preview.php). The form
// renders exactly as applicants see it, but cannot be submitted: no action,
// no CSRF token and no "apply" flag, so even a forced POST is not an
// application.
$formPreview = !empty($formPreview);

// Set by career.php and careers.php: the form renders as a popup dialog
// opened by the links to #apply (js/apply-modal.js) instead of an inline section. It
// still works without JavaScript — the dialog opens via CSS :target on
// #apply — and re-opens itself when the server sends back errors.
$applyAsModal = !empty($applyAsModal) && !$formPreview;

$formHeading = $job ? 'Apply for this position' : 'Send us your CV';

$formIntro = $job
    ? 'Fill in the form below and attach your résumé. All applications are reviewed by our HR team.'
    : 'We keep general applications on file and get in touch as soon as a matching role opens.';

$siteName = ep_setting('site_name', 'EduPortal');

/*
 * The $fv/$req/$mark/$vis helpers that used to live here are gone. They served
 * the hand-written field list this file had before the render loop below, and
 * every one of them is now handled per field inside that loop. $fv in
 * particular was actively misleading: it closed over $formValues once, up here,
 * so anything the loop worked out about a field's value was invisible to it.
 */

?>

<?php if ($applyAsModal): ?>
<div
  class="apply-modal<?= $formErrors ? ' is-open' : '' ?>"
  id="apply"
  role="dialog"
  aria-modal="true"
  aria-labelledby="apply-title"
  aria-hidden="<?= $formErrors ? 'false' : 'true' ?>"
>

  <div class="apply-modal-dialog">

    <div class="apply-card">

      <a href="#" class="apply-modal-close" aria-label="Close application form">
        <i data-lucide="x" aria-hidden="true"></i>
      </a>
<?php else: ?>
<section class="apply-section" id="apply">

  <div class="container">

    <div class="apply-card">
<?php endif; ?>

      <h2 id="apply-title"><?= ep_h($formHeading) ?></h2>

      <p class="apply-intro"><?= ep_h($formIntro) ?></p>

      <?php if ($formErrors): ?>

      <div class="apply-alert apply-alert--error" role="alert">

        <strong>Your application was not submitted:</strong>

        <ul>

          <?php foreach ($formErrors as $error): ?>

          <li><?= ep_h($error) ?></li>

          <?php endforeach; ?>

        </ul>

      </div>

      <?php endif; ?>

      <form
        method="post"
        enctype="multipart/form-data"
        <?php if ($formPreview): ?>
        action="#"
        onsubmit="return false;"
        <?php else: ?>
        action="<?= ep_h(($job ? ep_job_url($job) : ep_careers_url()) . '#apply') ?>"
        <?php endif; ?>
        class="apply-form"
        novalidate
      >

        <?php if (!$formPreview): ?>
        <input
          type="hidden"
          name="_csrf"
          value="<?= ep_h(ep_careers_csrf_token()) ?>"
        >

        <input
          type="hidden"
          name="apply"
          value="1"
        >
        <?php endif; ?>

        <input
          type="hidden"
          name="form_started"
          value="<?= (int) time() ?>"
        >

        <input
          type="hidden"
          name="source_page"
          value="<?= ep_h(basename($_SERVER['SCRIPT_NAME'] ?? '')) ?>"
        >

        <!-- Honeypot: hidden from people, irresistible to bots. Never remove. -->

        <div class="apply-hp" aria-hidden="true">

          <label for="apply-website">Website</label>

          <input
            type="text"
            id="apply-website"
            name="website"
            value=""
            tabindex="-1"
            autocomplete="off"
          >

        </div>

        <div class="apply-grid">

          <?php
          /*
           * Fields render from ep_application_ordered_fields(), which merges the
           * admin's saved order, labels, hints and required/optional/hidden state.
           * Before this, each field was hand-written here in a fixed sequence with
           * its label as a literal -- so reordering was impossible and renaming a
           * field in the admin panel changed nothing on this page.
           *
           * No field is special-cased here. Which fields appear, in what order,
           * with what type, label, hint, placeholder, requirement and options is
           * all read from ep_application_form_fields and its options table --
           * the list itself is ep_application_public_field_keys(): the Active,
           * undeleted rows by sort_order. Consent is an ordinary checkbox whose
           * label is its sentence, and relevant_experience spans the grid
           * because its width setting says so.
           */
          foreach (ep_application_ordered_fields() as $f):
              $key   = $f['key'];
              $id    = 'apply-' . $key;
              // {site_name} and {role} in a label, hint or placeholder.
              $label = ep_application_text((string) $f['label'], $job);
              $hint  = ep_application_text((string) $f['hint'], $job);
              $attrs = '';
              foreach ($f['attrs'] as $a => $v) {
                  $v = $a === 'placeholder' ? ep_application_text((string) $v, $job) : (string) $v;
                  $attrs .= ' ' . $a . '="' . ep_h($v) . '"';
              }
              // Width and extra CSS class come from the field's Edit dialog.
              $wrapClass = 'apply-field';
              if (($f['width'] ?? 'half') === 'full') {
                  $wrapClass .= ' apply-field--full';
              }
              if (($f['css'] ?? '') !== '') {
                  $wrapClass .= ' ' . $f['css'];
              }
              $required = $f['required'] ? ' required' : '';

              // Built-in fields post under their own name because each one is a
              // column on ep_job_applications. Custom fields post under
              // custom[...] -- which is how ep_careers_handle_submission() reads
              // them, and where they are stored in extra_fields. Rendering a
              // custom field under its bare key means the server never sees the
              // answer at all.
              $inputName = !empty($f['core']) ? $key : 'custom[' . $key . ']';

              // What to show in the field. After a failed submit that is what
              // the applicant typed; otherwise the admin's default, if any.
              $current = !empty($f['core'])
                  ? (string) ($formValues[$key] ?? '')
                  : (string) ($formValues['custom'][$key] ?? '');
              if ($current === '' && ($f['default'] ?? '') !== '') {
                  $current = (string) $f['default'];
              }

              // How this field renders comes from the type registry, so a new
              // type is a registry entry rather than another branch below.
              $typeDef   = ep_application_field_type($f['type']);
              $widget    = (string) $typeDef['widget'];
              $inputType = (string) $typeDef['input'];
              $multiple  = (bool) $typeDef['multiple'];

              // No dropdown keeps a list here. Country and the other fixed-list
              // types bring their own; everything else -- including the
              // built-in "How soon can you join?" -- comes from the options
              // the admin manages, via ep_application_field_defs().
              $choices = ep_application_type_options($f['type'], $f['options']);

              // A multi-answer field repopulates from a list, not a string.
              $currentList = [];
              if ($multiple) {
                  $raw = !empty($f['core'])
                      ? ($formValues[$key] ?? [])
                      : ($formValues['custom'][$key] ?? []);
                  $currentList = is_array($raw) ? array_map('strval', $raw) : [];

                  // Nothing answered yet, so fall back to the admin's default.
                  // A checkbox group can start with several ticked, so the
                  // default is read as a comma-separated list. Anything that
                  // is not one of the current options is ignored rather than
                  // silently ticking a box the field does not offer.
                  if ($currentList === [] && ($f['default'] ?? '') !== '') {
                      foreach (explode(',', (string) $f['default']) as $one) {
                          $one = trim($one);
                          if ($one !== '' && in_array($one, $choices, true)) {
                              $currentList[] = $one;
                          }
                      }
                  }
              }

              $marker   = $f['required']
                  ? ' <span class="req">*</span>'
                  : ' <span class="apply-optional">(optional)</span>';
          ?>

          <?php if ($widget === 'hidden'): ?>
          <?php /* Not shown, and deliberately outside the grid so it does not
                   leave an empty cell. Its value is whatever the admin set as
                   the default -- useful for tagging where an application came
                   from. This is the Hidden *type*; the Hidden *status* is a
                   different thing and removes the field altogether. */ ?>
          <input type="hidden" name="<?= ep_h($inputName) ?>" value="<?= ep_h($current) ?>">

          <?php elseif ($widget === 'checkbox'): ?>
          <?php // A single yes/no box reads as a sentence: the box, then its
                // label beside it -- consent is one of these. ?>
          <div class="<?= ep_h($wrapClass) ?> apply-field--check">
            <input type="checkbox" id="<?= $id ?>" name="<?= ep_h($inputName) ?>" value="1"
              <?= $current === '1' ? ' checked' : '' ?><?= $required ?>>
            <span class="apply-check-text">
              <label for="<?= $id ?>"><?= ep_h($label) ?><?= $marker ?></label>
              <?php if ($hint !== ''): ?>
              <small class="apply-hint"><?= ep_h($hint) ?></small>
              <?php endif; ?>
            </span>
          </div>

          <?php else: ?>
          <div class="<?= ep_h($wrapClass) ?>">

            <?php // A group of radios or checkboxes is labelled by its legend,
                  // not by a <label for>, which can only point at one input. ?>
            <?php if ($widget === 'radio' || $widget === 'checkboxes'): ?>
            <span class="apply-group-label"><?= ep_h($label) ?><?= $marker ?></span>
            <?php else: ?>
            <label for="<?= $id ?>"><?= ep_h($label) ?><?= $marker ?></label>
            <?php endif; ?>

            <?php if ($widget === 'textarea'): ?>
            <textarea id="<?= $id ?>" name="<?= ep_h($inputName) ?>"<?= $attrs ?>
              <?= $required ?>><?= ep_h($current) ?></textarea>

            <?php elseif ($widget === 'select'): ?>
            <select id="<?= $id ?>" name="<?= ep_h($inputName) ?>"<?= $required ?>>
              <option value="">Please choose…</option>
              <?php foreach ($choices as $option): ?>
              <option value="<?= ep_h($option) ?>"<?= $current === $option ? ' selected' : '' ?>>
                <?= ep_h($option) ?>
              </option>
              <?php endforeach; ?>
            </select>

            <?php elseif ($widget === 'radio'): ?>
            <div class="apply-choices" role="radiogroup" aria-label="<?= ep_h($label) ?>">
              <?php foreach ($choices as $i => $option): ?>
              <label class="apply-choice">
                <input type="radio" name="<?= ep_h($inputName) ?>" value="<?= ep_h($option) ?>"
                  <?= $current === $option ? ' checked' : '' ?><?= $required ?>>
                <span><?= ep_h($option) ?></span>
              </label>
              <?php endforeach; ?>
            </div>

            <?php elseif ($widget === 'checkboxes'): ?>
            <div class="apply-choices">
              <?php foreach ($choices as $option): ?>
              <label class="apply-choice">
                <?php // [] so several answers arrive as a list. No required
                      // attribute: the browser would demand every box be
                      // ticked, so "at least one" is checked server-side. ?>
                <input type="checkbox" name="<?= ep_h($inputName) ?>[]" value="<?= ep_h($option) ?>"
                  <?= in_array($option, $currentList, true) ? ' checked' : '' ?>>
                <span><?= ep_h($option) ?></span>
              </label>
              <?php endforeach; ?>
            </div>

            <?php elseif ($widget === 'file'): ?>
            <input type="file" id="<?= $id ?>" name="<?= ep_h($inputName) ?><?= $multiple ? '[]' : '' ?>"
              <?= $multiple ? ' multiple' : '' ?><?= $attrs ?><?= $required ?>>

            <?php else: ?>
            <?php // Every remaining type is a single-line input. The HTML type
                  // comes from the registry, not the field type: "whatsapp"
                  // and "city" are our names for it, tel and text are the
                  // browser's. ?>
            <input type="<?= ep_h($inputType) ?>" id="<?= $id ?>" name="<?= ep_h($inputName) ?>"
              value="<?= ep_h($current) ?>"<?= $attrs ?><?= $required ?>>
            <?php endif; ?>

            <?php if ($hint !== ''): ?>
            <small class="apply-hint"><?= ep_h($hint) ?></small>
            <?php endif; ?>

          </div>
          <?php endif; ?>

          <?php endforeach; ?>

        </div><?php // .apply-grid -- this close was missing. Inside the old <section> wrapper
                  // the browser tidied it up silently; inside the popup's <div> it swallowed
                  // everything after the form, page content included, into the dialog. ?>

        <div class="apply-actions">

          <button
            type="submit"
            class="btn btn-primary"
            <?= $formPreview ? 'disabled title="Submitting is turned off in the preview"' : '' ?>
          >
            Submit application
          </button>

          <p class="apply-privacy">
            Your résumé is stored privately and is only visible to our HR team.
          </p>

        </div>

        <?php

        // Optional HR WhatsApp contact, set in Settings → Careers Page.

        $hrWhatsapp = (string) preg_replace(
            '/\D+/',
            '',
            (string) ep_setting('careers_hr_whatsapp', '')
        );

        if (strlen($hrWhatsapp) >= 9):

        ?>

        <p class="apply-hr-contact">

          Questions about <?= $job ? 'this role' : 'working with us' ?>?

          <a
            href="https://wa.me/<?= ep_h($hrWhatsapp) ?>"
            target="_blank"
            rel="noopener noreferrer"
          >
            Message our HR team on WhatsApp
          </a>.

        </p>

        <?php endif; ?>

      </form>

    </div>

  </div>

<?php if ($applyAsModal): ?>
</div>
<?php else: ?>
</section>
<?php endif; ?>
