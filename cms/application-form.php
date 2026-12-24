<?php
/**
 * Admin — Application Form (Task 7 follow-up).
 *
 * Controls the public job-application form (includes/partials/application-form.php)
 * end to end: every field's label/hint, its order, whether it is Required,
 * Optional or Hidden, and lets the admin add brand-new custom fields or delete
 * ones they added earlier.
 *
 * Required / Optional / Hidden is one control over two stored values. Hidden is
 * a status (application_field_active), not a third kind of requirement, so
 * hiding a field takes it off the public form without overwriting whether it
 * was Required or Optional (application_form_fields). Put the field back and
 * it returns exactly as it was configured.
 *
 * This is the single source of truth for that form: both the rendered HTML
 * and the server-side validation in includes/careers.php read
 * ep_application_field_defs()/ep_application_fields(), so the form, the
 * validator and this screen can never disagree about what a field is called
 * or whether it is mandatory.
 *
 * The 12 built-in fields map to real columns on ep_job_applications, so their
 * key and type are fixed — only their label/hint/status can be edited here.
 * Custom fields have no dedicated column; their answers are stored together
 * as JSON in ep_job_applications.extra_fields (see ep_careers_extra_fields_display()).
 */
require_once __DIR__ . '/includes/layout.php';
global $m;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // --- Sent with fetch() ------------------------------------------------
    // Every form on this page can be submitted without reloading it. The
    // handlers below stay exactly as they are -- each ends by setting a
    // flash message and redirecting -- and for a fetch() request that ending
    // is turned into a JSON reply instead: the Location header is dropped
    // and the flash is returned as {ok, type, message}. So there is one
    // implementation of every action, whichever way it arrives, and the page
    // without JavaScript keeps working exactly as before.
    if (($_SERVER['HTTP_X_AF_AJAX'] ?? '') === '1') {
        register_shutdown_function(static function (): void {
            // A branch that already answered for itself is left alone.
            if (headers_sent()) {
                return;
            }
            $flash = $_SESSION['cms_flash'] ?? null;
            unset($_SESSION['cms_flash']);
            header_remove('Location');
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store');
            // Every handler flashes on success, so no flash means the request
            // was turned away before it did anything -- never report that as
            // saved.
            $message = (string) ($flash['message'] ?? 'That change could not be saved. Reload the page and try again.');
            $type = (string) ($flash['type'] ?? 'error');
            // "Saved, with adjustments: ..." is flashed as an error so it
            // stands out, but the save did happen.
            $saved = $type === 'success' || stripos($message, 'with adjustments') !== false;
            http_response_code($saved ? 200 : 422);
            echo json_encode([
                'ok'      => $saved,
                'type'    => $type === 'success' ? 'success' : ($saved ? 'warning' : 'error'),
                'message' => $message,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
    }

    cms_require_permission('applications.manage');
    if (!cms_verify_csrf($_POST['_csrf'] ?? null)) {
        cms_flash('error', 'Invalid request token.');
        header('Location: application-form.php');
        exit;
    }

    // --- Version history ------------------------------------------------------
    // Every change made on this page is recorded as a complete snapshot, so an
    // admin can always get back to how the form was before. The first time
    // anything is changed, the configuration as it stood is kept as the
    // starting point. After that, one version is recorded when the request
    // finishes -- from a shutdown handler, because every action here ends in
    // exit(), and a hook that ran only on some paths would let changes slip
    // through unrecorded. Identical snapshots are skipped.
    $afUser = cms_user();
    if (!ep_application_versions()) {
        ep_application_record_version('Configuration before version history began', null);
    }
    $afPostKey = static function (string $name): string {
        return trim((string) ($_POST[$name] ?? ''));
    };
    $afLabelOf = static function (string $key): string {
        $defs = ep_application_answer_defs();
        return (string) ($defs[$key]['label'] ?? $key);
    };
    $afAction = (string) ($_POST['action'] ?? 'save');
    if ($afPostKey('duplicate_key') !== '') {
        $afVersionLabel = 'Duplicated "' . $afLabelOf($afPostKey('duplicate_key')) . '"';
    } elseif ($afPostKey('delete_key') !== '') {
        $afVersionLabel = 'Deleted "' . $afLabelOf($afPostKey('delete_key')) . '"';
    } elseif ($afPostKey('restore_key') !== '') {
        $afVersionLabel = 'Restored field "' . $afLabelOf($afPostKey('restore_key')) . '"';
    } elseif ($afPostKey('purge_key') !== '') {
        $afVersionLabel = 'Permanently removed "' . $afLabelOf($afPostKey('purge_key')) . '"';
    } elseif ($afPostKey('move_up') !== '' || $afPostKey('move_down') !== '') {
        $afVersionLabel = 'Moved "' . $afLabelOf($afPostKey('move_up') ?: $afPostKey('move_down')) . '" and saved changes';
    } elseif ($afAction === 'reorder_ajax') {
        $afVersionLabel = 'Reordered fields';
    } elseif ($afAction === 'edit_field') {
        $afVersionLabel = $afPostKey('key') === ''
            ? 'Added field "' . $afPostKey('edit_label') . '"'
            : 'Edited "' . $afLabelOf($afPostKey('key')) . '"';
    } elseif ($afAction === 'reset') {
        $afVersionLabel = 'Reset requirements to their defaults';
    } elseif ($afAction === 'restore_version') {
        $afVersionLabel = 'Restored the version from ' . $afPostKey('version_label');
    } else {
        $afVersionLabel = 'Saved changes';
    }
    register_shutdown_function(static function () use ($afVersionLabel, $afUser): void {
        ep_application_record_version($afVersionLabel, $afUser);
    });

    // --- Restore a saved version ------------------------------------------
    // The current state was recorded as a version before this one was ever
    // made, and the restore itself is recorded as a new version afterwards --
    // so restoring is undoable like any other change.
    if ($afAction === 'restore_version') {
        $versionId = (int) ($_POST['version_id'] ?? 0);
        if ($versionId > 0 && ep_application_restore_version($versionId)) {
            cms_flash('success', 'The form was restored to the version from '
                . $afPostKey('version_label') . '. The previous state is kept in the history, so this can be undone.');
        } else {
            cms_flash('error', 'That version could not be restored.');
        }
        header('Location: application-form.php#history');
        exit;
    }

    // --- Drag-and-drop reorder over AJAX ----------------------------------
    // Answers with JSON and stops, so dropping a card saves without reloading
    // the page or disturbing labels and states the admin is still editing.
    // Permission and CSRF were already enforced above, so this is no weaker
    // than the normal form post.
    if (($_POST['action'] ?? '') === 'reorder_ajax') {
        header('Content-Type: application/json; charset=UTF-8');
        $posted = array_filter(array_map('trim', explode(',', (string) ($_POST['field_order'] ?? ''))));
        if (!$posted) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'No field order received.']);
            exit;
        }
        ep_application_save_field_order($posted);
        // Echo back what was actually stored after reconciliation, so the page
        // can correct itself if the server dropped or appended anything.
        echo json_encode(['ok' => true, 'order' => ep_application_field_order()]);
        exit;
    }

    $action = (string) ($_POST['action'] ?? 'save');
    // The per-row Delete and Duplicate buttons live inside the same <form> as
    // Save (a second nested <form> would be invalid HTML), so they identify
    // themselves by which submit button was clicked rather than by a distinct
    // action.
    if (!empty($_POST['delete_key'])) {
        $action = 'delete_field';
        $_POST['key'] = $_POST['delete_key'];
    }
    if (!empty($_POST['duplicate_key'])) {
        $action = 'duplicate_field';
    }
    if (!empty($_POST['restore_key'])) {
        $action = 'restore_field';
    }
    if (!empty($_POST['purge_key'])) {
        $action = 'purge_field';
    }

    // --- Saving the builder's own inputs -----------------------------------
    // Labels, hints, Required/Optional/Hidden and order, as typed on the cards.
    // A closure so it can run for Save and ALSO before Duplicate and Delete:
    // those buttons submit the same form, so the page's unsaved edits arrive
    // with them. They used to be thrown away -- the action ran and the
    // redirect discarded everything else typed on the page.
    $afSaveInline = static function (): array {
        $moveUp = trim((string) ($_POST['move_up'] ?? ''));
        $moveDown = trim((string) ($_POST['move_down'] ?? ''));

        // --- Required / Optional / Hidden ---------------------------------------
        // One control, two stored values. Hidden is not a third kind of
        // requirement -- it is the status flag -- so choosing it takes the field
        // off the public form WITHOUT overwriting whether it was Required or
        // Optional. Pick Required or Optional again and the field comes back
        // exactly as it was. That is why the requirement is kept in
        // application_form_fields and the status in application_field_active.
        $postedState = (array) ($_POST['field'] ?? []);
        $activeMap = [];
        $notesActive = [];
        foreach (ep_application_field_defs() as $key => $def) {
            $activeMap[$key] = (string) ($postedState[$key] ?? '') !== 'hidden';
        }
        if (empty($activeMap['consent'])) {
            $activeMap['consent'] = true;
            $notesActive[] = 'Consent is a legal record and cannot be hidden.';
        }
        if (empty($activeMap['email']) && empty($activeMap['whatsapp'])) {
            $activeMap['email'] = true;
            $notesActive[] = 'Email and WhatsApp cannot both be hidden, so Email was put back on the form.';
        }
        ep_application_save_field_active($activeMap);

        // --- Save labels, hints and requirements for every field ----------------
        $states = ep_application_field_states();
        $previousStates = ep_application_fields();
        $postedLabel = (array) ($_POST['label'] ?? []);
        $postedHint = (array) ($_POST['hint'] ?? []);
        $notes = $notesActive;
        $out = [];
        $labelOverrides = [];
        $customUpdated = ep_application_custom_fields();

        foreach (ep_application_field_defs() as $key => $def) {
            $posted = (string) ($postedState[$key] ?? '');
            if ($posted === 'hidden' || $posted === '') {
                // Hidden is a status, not a requirement. Keep what was on file so
                // un-hiding the field restores the admin's original choice instead
                // of silently resetting it to Optional.
                $state = $previousStates[$key] ?? 'optional';
                if ($state === 'hidden') {
                    $state = 'optional';   // legacy value, before status was split out
                }
            } else {
                $state = ep_careers_pick($posted, $states, 'optional');
            }

            // Locks are enforced here regardless of what was posted — this is
            // the actual gate, the disabled controls in the form are only a hint.
            if (($def['lock'] ?? null) === 'no-optional' && $state === 'optional') {
                $state = 'required';
                $notes[] = $def['label'] . ' cannot be optional, so it was set to Required.';
            }
            $out[$key] = $state;

            $newLabel = trim((string) ($postedLabel[$key] ?? ''));
            $newHint = trim((string) ($postedHint[$key] ?? ''));

            if (!empty($def['core'])) {
                if ($newLabel !== '') {
                    $labelOverrides[$key] = ['label' => $newLabel, 'hint' => $newHint];
                }
            } elseif (isset($customUpdated[$key])) {
                if ($newLabel !== '') {
                    $customUpdated[$key]['label'] = $newLabel;
                }
                $customUpdated[$key]['hint'] = $newHint;
            }
        }

        // HR must be able to reach every applicant somehow. Only fields that are
        // switched on count here: a disabled WhatsApp field cannot satisfy the
        // rule, so in that case Email is the one that has to be required.
        $emailOn = !empty($activeMap['email']);
        $waOn = !empty($activeMap['whatsapp']);
        $emailOk = $emailOn && $out['email'] === 'required';
        $waOk = $waOn && $out['whatsapp'] === 'required';
        if (!$emailOk && !$waOk) {
            $fix = $waOn ? 'whatsapp' : 'email';
            $out[$fix] = 'required';
            $notes[] = ($fix === 'email' ? 'Email' : 'WhatsApp')
                . ' was set to Required so HR can always contact an applicant.';
        }

        // Field order, posted as a hidden input the drag-and-drop keeps in sync
        // (and the Move up / Move down buttons rewrite when JavaScript is off).
        // ep_application_save_field_order() drops unknown keys and
        // ep_application_field_order() appends any it did not see, so a stale
        // POST can never remove a field from the public form.
        // Skipped when an arrow was used: that button already wrote the new order
        // above, while this hidden input still holds the order as the page was
        // rendered -- i.e. before the swap. Saving it here would undo the move,
        // which is exactly what made the no-JavaScript arrows appear to do nothing.
        $postedOrder = trim((string) ($_POST['field_order'] ?? ''));
        if ($postedOrder !== '' && $moveUp === '' && $moveDown === '') {
            ep_application_save_field_order(array_filter(explode(',', $postedOrder)));
        }

        // One row per field: its requirement, and its label and hint as typed.
        // A built-in field whose label box was cleared goes back to its
        // original label and hint -- the same as leaving no override did.
        $seed = ep_application_core_seed();
        foreach (ep_application_field_defs() as $key => $def) {
            $cols = ['is_required' => ($out[$key] ?? 'optional') === 'required' ? 1 : 0];
            $newLabel = trim((string) ($postedLabel[$key] ?? ''));
            $newHint = trim((string) ($postedHint[$key] ?? ''));
            if (!empty($def['core'])) {
                if ($newLabel !== '') {
                    $cols['field_label'] = $newLabel;
                    $cols['hint_text'] = $newHint;
                } else {
                    $cols['field_label'] = $seed[$key]['label'];
                    $cols['hint_text'] = $seed[$key]['hint'];
                }
            } elseif (isset($customUpdated[$key])) {
                $cols['field_label'] = $customUpdated[$key]['label'];
                $cols['hint_text'] = $customUpdated[$key]['hint'];
            }
            ep_application_field_update($key, $cols);
        }

        return $notes;
    };

    // --- Duplicate a field ---------------------------------------------------
    // The copy carries everything the original had configured: type, options,
    // hint, requirement, status, and every setting from the Edit dialog.
    //
    // A copy is always a custom field, even when the original is built in.
    // full_name, email and the rest are columns on ep_job_applications, and a
    // second one cannot share a column -- so the copy is a new field of the
    // same type whose answers are stored alongside the other custom ones.
    if ($action === 'duplicate_field') {
        if (isset($_POST['field'])) {
            $afSaveInline();
        }
        $key = trim((string) ($_POST['duplicate_key'] ?? ''));
        $defs = ep_application_field_defs();

        if (!isset($defs[$key])) {
            cms_flash('error', 'That field could not be found.');
            header('Location: application-form.php');
            exit;
        }

        $def = $defs[$key];
        $type = (string) $def['type'];

        // A built-in type the custom list does not offer (there are none
        // today, but the registry is meant to grow) falls back to short text
        // rather than producing a field nothing can render.
        if (!isset(ep_application_custom_field_types()[$type])) {
            $type = 'text';
        }

        // "Email" -> "Email Copy", then "Email Copy 2" rather than
        // "Email Copy Copy", which is what repeated duplication would give.
        $existingLabels = [];
        foreach ($defs as $d) {
            $existingLabels[] = mb_strtolower(trim((string) $d['label']));
        }
        $baseLabel = trim((string) $def['label']) . ' Copy';
        $label = $baseLabel;
        $n = 2;
        while (in_array(mb_strtolower($label), $existingLabels, true)) {
            $label = $baseLabel . ' ' . $n;
            $n++;
        }

        $baseKey = ep_application_normalize_field_key($label) ?: 'field';
        $newKey = $baseKey;
        $n = 2;
        while (ep_application_key_taken($newKey)) {
            $newKey = $baseKey . '_' . $n;
            $n++;
        }

        // One new row, directly under the original -- where an admin
        // duplicating a field expects to find it. A copy of a locked field
        // does not inherit the lock, so consent's "cannot be optional" does not
        // follow it; its current requirement and status do.
        $created = ep_application_field_create($newKey, [
            'field_label' => $label,
            'field_type'  => $type,
            'hint_text'   => (string) $def['hint'],
            'is_required' => ep_application_field_state($key) === 'required',
            'status'      => ep_application_field_active($key) ? 'Active' : 'Hidden',
        ], array_values($def['options'] ?? []), $key);
        if (!$created) {
            cms_flash('error', '"' . $def['label'] . '" could not be duplicated. Nothing was changed -- please try again.');
            header('Location: application-form.php');
            exit;
        }

        // Placeholder, default, width, CSS class and the validation settings.
        ep_application_save_field_setting($newKey, ep_application_field_setting($key));

        cms_flash(
            'success',
            '"' . $def['label'] . '" was duplicated as "' . $label . '".'
            . (!empty($def['core'])
                ? ' Built-in fields cannot share a database column, so the copy is a new field of the same type.'
                : '')
        );
        header('Location: application-form.php');
        exit;
    }

    // --- Delete a custom field --------------------------------------------
    //
    // Two outcomes, decided by whether anyone has answered the field:
    //
    //   nobody has   -- the configuration is removed outright. There is
    //                   nothing to protect, so leaving a tombstone behind
    //                   would just be clutter.
    //   someone has  -- a soft delete. The field comes off the form and out
    //                   of the builder, but its definition stays, because an
    //                   answer without its label and type is unreadable: a
    //                   checkbox answer is a list, a file answer is a stored
    //                   path, and the download endpoint refuses anything it
    //                   cannot see is a file field. It can be restored.
    //
    // Either way the answers themselves are never touched.
    if ($action === 'delete_field') {
        if (isset($_POST['field'])) {
            $afSaveInline();
        }
        $key = trim((string) ($_POST['key'] ?? ''));
        $custom = ep_application_custom_fields();

        if (!isset($custom[$key])) {
            cms_flash('error', 'That field could not be found (built-in fields cannot be deleted, only hidden).');
            header('Location: application-form.php');
            exit;
        }

        $label = $custom[$key]['label'];
        $answers = ep_careers_field_answer_count($key);

        if ($answers > 0) {
            // Soft delete: the row stays, so the answers keep their label and
            // type. Its requirement and dialog settings are cleared, so a
            // restore brings it back as Optional and Hidden -- the safe place
            // to restart from.
            ep_application_field_update($key, ['is_required' => 0]);
            ep_application_forget_field_settings($key);
            ep_application_field_soft_delete($key);
        } else {
            // Nobody answered it: the row and its options go completely.
            ep_application_field_purge($key);
        }

        cms_flash('success', $answers > 0
            ? '"' . $label . '" was removed from the form. '
              . $answers . ' ' . ($answers === 1 ? 'application has' : 'applications have')
              . ' an answer for it, so its settings are kept and it can be restored.'
            : '"' . $label . '" was deleted. No application had answered it.');
        header('Location: application-form.php');
        exit;
    }

    // --- Restore a soft-deleted field ---------------------------------------
    // It comes back Hidden and Optional rather than straight onto the form,
    // so restoring is never the thing that changes what applicants see.
    if ($action === 'restore_field') {
        // Pending card edits travel with this request (see data-carry-edits in
        // the page script); save them before acting so none are lost.
        if (isset($_POST['field'])) {
            $afSaveInline();
        }
        $key = trim((string) ($_POST['restore_key'] ?? ''));
        $deleted = ep_application_deleted_custom_fields();

        if (!isset($deleted[$key])) {
            cms_flash('error', 'That field could not be found.');
            header('Location: application-form.php');
            exit;
        }

        ep_application_field_undelete($key);

        cms_flash('success', '"' . $deleted[$key]['label']
            . '" was restored. It is Hidden for now, so put it back on the form when you are ready.');
        header('Location: application-form.php');
        exit;
    }

    // --- Permanently forget a soft-deleted field ----------------------------
    // The answers on file stay where they are; what goes is the definition
    // that gives them a label and a type. Offered because an admin may
    // genuinely want the record gone, but it is a separate, deliberate act
    // rather than something Delete does quietly.
    if ($action === 'purge_field') {
        // Pending card edits travel with this request (see data-carry-edits in
        // the page script); save them before acting so none are lost.
        if (isset($_POST['field'])) {
            $afSaveInline();
        }
        $key = trim((string) ($_POST['purge_key'] ?? ''));
        $deleted = ep_application_deleted_custom_fields();

        if (!isset($deleted[$key])) {
            cms_flash('error', 'That field could not be found.');
            header('Location: application-form.php');
            exit;
        }

        $label = $deleted[$key]['label'];
        ep_application_field_purge($key);

        cms_flash('success', '"' . $label . '" was removed for good. '
            . 'Answers already collected are still on file, but will now show under the field name rather than its label.');
        header('Location: application-form.php');
        exit;
    }

    // --- Edit one field (the Edit dialog) -----------------------------------
    // Everything about a single field in one submit: its label, key, type,
    // placeholder, hint, requirement, status and the validation settings.
    // Built-in fields are real columns on ep_job_applications, so their key
    // and type are fixed -- only a custom field can be renamed or retyped.
    if ($action === 'edit_field') {
        // Pending card edits travel with this request (see data-carry-edits in
        // the page script); save them before acting so none are lost.
        if (isset($_POST['field'])) {
            $afSaveInline();
        }
        $key = trim((string) ($_POST['key'] ?? ''));
        $defs = ep_application_field_defs();

        // An empty key means "create". The dialog is the same one used for
        // editing, so a new field is configured with every setting an
        // existing field has, rather than a cut-down version of it.
        $creating = ($key === '');

        if (!$creating && !isset($defs[$key])) {
            cms_flash('error', 'That field could not be found.');
            header('Location: application-form.php');
            exit;
        }

        $custom = ep_application_custom_fields();
        $notes = [];

        $label = trim((string) ($_POST['edit_label'] ?? ''));
        if ($label === '') {
            cms_flash('error', 'A field needs a label.');
            header('Location: application-form.php');
            exit;
        }
        $hint = trim((string) ($_POST['edit_hint'] ?? ''));

        if ($creating) {
            $newType = (string) ($_POST['edit_type'] ?? 'text');
            if (!isset(ep_application_custom_field_types()[$newType])) {
                $newType = 'text';
            }

            // The admin may type a name; otherwise it comes from the label.
            // Either way it is normalised and made unique, because the key is
            // an array index, an HTML input name and the stored answer's key.
            $wantedKey = ep_application_normalize_field_key(
                (string) ($_POST['edit_key'] ?? '')
            ) ?: ep_application_normalize_field_key($label);
            $base = $wantedKey !== '' ? $wantedKey : 'field';
            $key = $base;
            $suffix = 2;
            while (ep_application_key_taken($key)) {
                $key = $base . '_' . $suffix;
                $suffix++;
            }

            // A synthetic definition, so everything below can treat a new
            // field exactly like an existing one.
            $def = [
                'label'   => $label,
                'hint'    => $hint,
                'type'    => $newType,
                'core'    => false,
                'lock'    => null,
                'options' => [],
            ];
        } else {
            $def = $defs[$key];
        }

        $isCore = !empty($def['core']);

        // --- Key rename, custom fields only ---------------------------------
        $newKey = $key;
        if (!$isCore && !$creating) {
            $wanted = ep_application_normalize_field_key((string) ($_POST['edit_key'] ?? ''));
            if ($wanted !== '' && $wanted !== $key) {
                if (ep_application_key_taken($wanted)) {
                    $notes[] = 'The name "' . $wanted . '" is already used by another field, or by answers kept from a removed one, so the name was left unchanged.';
                } else {
                    $newKey = $wanted;
                }
            }
        }

        // --- Type change, custom fields only --------------------------------
        $types = ep_application_custom_field_types();
        $type = (string) $def['type'];
        if (!$isCore && !$creating) {
            $wantedType = (string) ($_POST['edit_type'] ?? $type);
            if (isset($types[$wantedType])) {
                $type = $wantedType;
            }
        }

        // --- Dropdown / radio / checkbox options -----------------------------
        // Posted as one input per option, so the order they arrive in IS the
        // order they are stored in. Adding, editing, deleting and reordering
        // are all the same operation from here: read the list as given.
        // Built-in dropdowns are included -- "How soon can you join?" is
        // managed here too, which is why the public form no longer holds a
        // list of its own.
        $options = $def['options'] ?? [];
        if (ep_application_field_type($type)['options']) {
            $parsed = [];
            foreach ((array) ($_POST['edit_options'] ?? []) as $line) {
                $line = trim((string) $line);
                // A blank row is how a delete arrives, and the spare rows at
                // the end stay blank until someone types in them.
                if ($line === '' || in_array($line, $parsed, true)) {
                    continue;
                }
                $parsed[] = mb_substr($line, 0, 150);
            }
            if (count($parsed) < 2) {
                cms_flash('error', 'A field of this type needs at least two options. Nothing was changed.');
                header('Location: application-form.php');
                exit;
            }
            $options = $parsed;
        }

        // --- Requirement and status -----------------------------------------
        $requirement = (string) ($_POST['edit_requirement'] ?? 'optional');
        $requirement = in_array($requirement, ['required', 'optional'], true) ? $requirement : 'optional';
        if (($def['lock'] ?? null) === 'no-optional' && $requirement === 'optional') {
            $requirement = 'required';
            $notes[] = $def['label'] . ' cannot be optional.';
        }
        $isActive = (string) ($_POST['edit_status'] ?? 'active') === 'active';

        $activeMap = ep_application_field_active_map();
        $activeMap[$key] = $isActive;
        if ($key === 'consent' && !$isActive) {
            $activeMap['consent'] = true;
            $notes[] = 'Consent is a legal record and cannot be hidden.';
        }
        if (empty($activeMap['email']) && empty($activeMap['whatsapp'])) {
            $activeMap[$key === 'email' ? 'email' : 'whatsapp'] = true;
            $notes[] = 'Email and WhatsApp cannot both be hidden, so this one stays on the form.';
        }

        // --- Validation settings ---------------------------------------------
        $ceiling = ep_application_field_max_ceiling($key, $type);
        $maxRaw = trim((string) ($_POST['edit_maxlength'] ?? ''));
        $minRaw = trim((string) ($_POST['edit_minlength'] ?? ''));
        $max = $maxRaw === '' ? 0 : max(0, (int) $maxRaw);
        $min = $minRaw === '' ? 0 : max(0, (int) $minRaw);

        if ($max > $ceiling) {
            $max = $ceiling;
            $notes[] = 'The maximum length was capped at ' . $ceiling . ', which is all this field can store.';
        }
        $effectiveMax = $max > 0 ? $max : $ceiling;
        if ($min > $effectiveMax) {
            $min = 0;
            $notes[] = 'The minimum length was cleared because it was longer than the maximum.';
        }

        $pattern = trim((string) ($_POST['edit_pattern'] ?? ''));
        if ($pattern !== '' && @preg_match('~^(?:' . str_replace('~', '\~', $pattern) . ')$~u', '') === false) {
            $pattern = '';
            $notes[] = 'That input format is not a valid expression, so it was not saved.';
        }

        $rule = (string) ($_POST['edit_rule'] ?? '');
        if (!array_key_exists($rule, ep_application_field_rules())) {
            $rule = '';
        }
        $width = (string) ($_POST['edit_width'] ?? 'half');
        if (!isset(ep_application_field_widths()[$width])) {
            $width = 'half';
        }
        // A class attribute, not markup: keep it to what a class can be.
        $css = trim((string) preg_replace('/[^A-Za-z0-9 _-]/', '', (string) ($_POST['edit_css'] ?? '')));

        // A default that is not one of the options can never be selected, so
        // it would sit in the dialog looking effective while doing nothing.
        // Say so rather than saving it.
        $default = trim((string) ($_POST['edit_default'] ?? ''));
        $typeMeta = ep_application_field_type($type);
        if ($default !== '' && ($typeMeta['options'] || $typeMeta['builtin'] !== '')) {
            $choices = ep_application_type_options($type, $options);
            $wanted = $typeMeta['multiple']
                ? array_filter(array_map('trim', explode(',', $default)))
                : [$default];
            $kept = [];
            foreach ($wanted as $one) {
                if (in_array($one, $choices, true)) {
                    $kept[] = $one;
                }
            }
            if ($kept !== $wanted) {
                $notes[] = $kept === []
                    ? 'The default value was cleared because it is not one of the options.'
                    : 'Part of the default value was dropped because it is not among the options.';
            }
            $default = implode(', ', $kept);
        }

        $settings = [
            'placeholder' => trim((string) ($_POST['edit_placeholder'] ?? '')),
            'default'     => $default,
            'css'         => $css,
            'width'       => $width,
            'minlength'   => $min > 0 ? (string) $min : '',
            'maxlength'   => $max > 0 ? (string) $max : '',
            'pattern'     => $pattern,
            'rule'        => $rule,
        ];

        // --- Write everything -------------------------------------------------
        // The field is one row, so this is a few column updates on that row.
        // A rename is a single UPDATE of field_key: requirement, status,
        // order, settings and options all live on (or hang off) the same row,
        // so they follow it -- there is nothing else to keep in step.
        $isRequired = $requirement === 'required' ? 1 : 0;
        if ($creating) {
            $created = ep_application_field_create($newKey, [
                'field_label' => $label,
                'field_type'  => $type,
                'hint_text'   => $hint,
                'is_required' => $isRequired,
                'status'      => !empty($activeMap[$key]) ? 'Active' : 'Hidden',
            ], ep_application_field_type($type)['options'] ? $options : []);
            if (!$created) {
                cms_flash('error', '"' . $label . '" could not be added. Nothing was changed -- please try again.');
                header('Location: application-form.php');
                exit;
            }
        } else {
            if ($newKey !== $key) {
                ep_application_field_rename($key, $newKey);
                // Answers already on file are stored under the old name.
                ep_careers_rename_extra_field($key, $newKey);
            }
            $cols = ['field_label' => $label, 'hint_text' => $hint, 'is_required' => $isRequired];
            if (!$isCore) {
                $cols['field_type'] = $type;
            }
            ep_application_field_update($newKey, $cols);
            if (ep_application_field_type($type)['options']) {
                ep_application_field_set_options($newKey, $options);
            }
        }

        // Status for this field -- and for any other the contact guard above
        // had to switch back on.
        if ($newKey !== $key && array_key_exists($key, $activeMap)) {
            $activeMap[$newKey] = $activeMap[$key];
            unset($activeMap[$key]);
        }
        foreach ($activeMap as $k => $on) {
            ep_application_field_update((string) $k, ['status' => $on ? 'Active' : 'Hidden']);
        }

        ep_application_save_field_setting($newKey, $settings);

        $what = $creating
            ? '"' . $label . '" was added to the application form.'
            : '"' . $label . '" was updated.';
        if ($notes) {
            cms_flash('error', rtrim($what, '.') . ', with adjustments: ' . implode(' ', $notes));
        } else {
            cms_flash('success', $what);
        }
        header('Location: application-form.php');
        exit;
    }

    // --- Reset every field's status back to default -------------------------
    if ($action === 'reset') {
        // Requirements back to their defaults, and every field back on the
        // form -- otherwise a reset would leave previously hidden fields off.
        ep_application_reset_requirements();
        cms_flash('success', 'Application form reset to its default required/optional fields.');
        header('Location: application-form.php');
        exit;
    }

    // --- Move a single field up or down (works without JavaScript) ---------
    // These buttons submit the whole form, so labels and states posted
    // alongside are saved by the block below as usual; only the order is
    // adjusted here first.
    $moveUp = trim((string) ($_POST['move_up'] ?? ''));
    $moveDown = trim((string) ($_POST['move_down'] ?? ''));
    if ($moveUp !== '' || $moveDown !== '') {
        $order = ep_application_field_order();
        $key = $moveUp !== '' ? $moveUp : $moveDown;
        $pos = array_search($key, $order, true);
        if ($pos !== false) {
            $swap = $moveUp !== '' ? $pos - 1 : $pos + 1;
            if (isset($order[$swap])) {
                [$order[$pos], $order[$swap]] = [$order[$swap], $order[$pos]];
                ep_application_save_field_order($order);
            }
        }
    }

    $notes = $afSaveInline();

    if ($notes) {
        cms_flash('error', 'Saved, with adjustments: ' . implode(' ', $notes));
    } else {
        cms_flash('success', 'All changes saved. The public form is using them now.');
    }
    header('Location: application-form.php');
    exit;
}

$current = ep_application_fields();
$defs = ep_application_field_defs();

// Show the cards in the order the public form renders them, so what the
// admin sees top-to-bottom is what an applicant sees.
$ordered = [];
foreach (ep_application_field_order() as $orderedKey) {
    if (isset($defs[$orderedKey])) {
        $ordered[$orderedKey] = $defs[$orderedKey];
    }
}
$defs = $ordered;
$types = ep_application_custom_field_types();

// Presentation only — which Bootstrap Icon glyph represents each field type
// in the redesigned field cards below.
// Presentation only: the glyph shown for each field type, on the cards and
// on the Add Field picker. Anything missing falls back to a question mark,
// so a new type in the registry still renders.
// Which step of Add Field the page should open on. Driven by the URL so the
// flow survives without JavaScript; the script below uses the same two
// dialogs without reloading.
$addOpen = isset($_GET['add']);
$addType = (string) ($_GET['type'] ?? '');
if ($addType !== '' && !isset(ep_application_custom_field_types()[$addType])) {
    $addType = '';
}

$typeIcons = [
    'text' => 'input-cursor-text', 'textarea' => 'text-paragraph',
    'email' => 'envelope', 'tel' => 'telephone', 'whatsapp' => 'whatsapp',
    'url' => 'link-45deg', 'number' => 'hash', 'date' => 'calendar-event',
    'select' => 'list-ul', 'radio' => 'record-circle',
    'checkboxes' => 'ui-checks', 'checkbox' => 'check-square',
    'file' => 'paperclip', 'files' => 'files', 'hidden' => 'eye-slash',
    'address' => 'geo-alt', 'country' => 'globe2', 'city' => 'building',
];

// Where "View Live Form" goes: an open, in-date role, because that is the only
// kind of job page that shows the form. This used to take the newest job of
// any status, so a closed or draft role would have sent the admin to a page
// with no form on it. With no open role, the general CV form on /careers.
// For the "Last saved" line and the history panel.
$afVersions = ep_application_versions(25);
$afLastVersion = null;
foreach ($afVersions as $v) {
    if ($v['action'] !== 'Configuration before version history began') {
        $afLastVersion = $v;
        break;
    }
}
if (!function_exists('cms_af_when')) {
    /** "just now", "5 minutes ago", "today at 14:02", "12 Sep at 09:30". */
    function cms_af_when(string $datetime): string
    {
        $t = strtotime($datetime);
        if (!$t) {
            return $datetime;
        }
        $ago = time() - $t;
        if ($ago < 60) {
            return 'just now';
        }
        if ($ago < 3600) {
            $mins = (int) floor($ago / 60);
            return $mins . ' minute' . ($mins === 1 ? '' : 's') . ' ago';
        }
        if (date('Y-m-d', $t) === date('Y-m-d')) {
            return 'today at ' . date('H:i', $t);
        }
        if (date('Y-m-d', $t) === date('Y-m-d', strtotime('-1 day'))) {
            return 'yesterday at ' . date('H:i', $t);
        }
        return date('j M', $t) . ' at ' . date('H:i', $t);
    }
}

$openJobs = ep_get_open_jobs();
$previewUrl = $openJobs
    ? ep_job_url($openJobs[0]) . '#apply'
    : ep_url('careers') . '?general=1#apply';

cms_page_start('Application Form', 'application-form', 'applications.manage', false, 'Edit, add or remove fields on the public job-application form');
?>

<style>
/* Application Form Builder — visual redesign only, scoped to this page's
   own delivered stylesheet so no other CMS page is affected. No selector
   here changes behaviour: every rule targets appearance (color, spacing,
   radius, shadow, typography) of the same controls that already existed. */
.ep-topbar-page-title{ font-size:1.4rem; letter-spacing:-.02em; }
.ep-topbar-page-sub{ font-size:.85rem; }

.af-wrap{ --af-orange:#f28c28; --af-orange-dark:#d97a1f; }

.af-info{
  background:linear-gradient(135deg,#fff8f0,#fffdfb);
  border:1px solid #fde3c4;
  border-left:4px solid var(--af-orange);
  border-radius:14px;
  padding:1rem 1.25rem;
  box-shadow:0 1px 2px rgba(15,23,42,.04),0 8px 24px rgba(15,23,42,.05);
}
.af-info i{ color:var(--af-orange); font-size:1.15rem; }
.af-info, .af-info p{ font-size:.875rem; line-height:1.65; color:#475569; margin:0; }
.af-info strong{ color:#1e293b; }

.af-wrap .card.ep-card{ border-radius:16px; box-shadow:0 1px 2px rgba(15,23,42,.04),0 10px 28px rgba(15,23,42,.05); }
.af-wrap .card-header{ padding:1.15rem 1.4rem; }
.af-wrap .card-header h5{ font-size:1.05rem; letter-spacing:-.01em; font-weight:700; }
.af-wrap .card-header small{ font-size:.8rem; }

.af-field-list{ display:flex; flex-direction:column; gap:.85rem; padding:1.25rem; min-width:0; }

.af-card{
  display:flex; gap:.9rem; align-items:flex-start; min-width:0;
  background:#fff; border:1px solid #e6e9ef; border-radius:12px;
  padding:1.1rem 1.25rem;
  transition:box-shadow .15s ease, border-color .15s ease, transform .15s ease;
}
.af-card:hover{ box-shadow:0 8px 22px rgba(15,23,42,.08); border-color:#e2c9a8; transform:translateY(-1px); }

.af-card-icon{
  flex:0 0 auto; width:38px; height:38px; border-radius:10px;
  background:#fff4e6; color:var(--af-orange); display:flex; align-items:center; justify-content:center;
  font-size:1.05rem;
}
.af-card.af-core .af-card-icon{ background:#f1f5f9; color:#64748b; }

.af-card-body{ flex:1 1 auto; min-width:0; display:flex; flex-direction:column; gap:.5rem; }

.af-card-row1{ display:flex; align-items:center; gap:.75rem; flex-wrap:wrap; }
.af-label-input{
  flex:1 1 220px; min-width:0; border:1px solid transparent; background:transparent;
  font-size:.98rem; font-weight:650; color:#0f172a; padding:.3rem .5rem; border-radius:8px;
  transition:border-color .15s, background .15s;
}
.af-label-input:hover{ background:#f8fafc; border-color:#e6e9ef; }
.af-label-input:focus{ background:#fff; border-color:#f6b477; box-shadow:0 0 0 3px rgba(242,140,40,.15); outline:none; }

.af-hint-input{
  border:1px solid transparent; background:transparent; width:100%;
  font-size:.8125rem; color:#64748b; padding:.25rem .5rem; border-radius:8px;
  transition:border-color .15s, background .15s;
}
.af-hint-input:hover{ background:#f8fafc; border-color:#e6e9ef; }
.af-hint-input:focus{ background:#fff; border-color:#f6b477; box-shadow:0 0 0 3px rgba(242,140,40,.12); outline:none; color:#334155; }

.af-note{ font-size:.75rem; padding:.05rem .5rem; }
.af-note.af-lock{ color:#b45309; }
.af-note.af-options{ color:#64748b; }

.af-card-footer{
  display:flex; align-items:center; justify-content:space-between; gap:.75rem; flex-wrap:wrap;
  padding-top:.5rem; margin-top:.15rem; border-top:1px dashed #eef1f5;
}
.af-card-footer-left{ display:flex; align-items:center; gap:.65rem; flex-wrap:wrap; min-width:0; }

.af-type-badge{
  display:inline-flex; align-items:center; gap:.35rem; font-size:.7rem; font-weight:700;
  text-transform:uppercase; letter-spacing:.04em; padding:.3rem .65rem; border-radius:999px;
  background:#f1f5f9; color:#475569; border:1px solid #e2e8f0; white-space:nowrap;
}
.af-type-badge.af-custom{ background:#fff4e6; color:#c2680f; border-color:#fde3c4; }
.af-custom-tag{ font-size:.7rem; color:#c2680f; font-weight:600; }

.af-status-group{ display:inline-flex; max-width:100%; min-width:0; border-radius:10px; overflow:hidden; border:1px solid #e6e9ef; }
.af-status-group .btn{
  border-radius:0 !important; border:none !important; font-size:.78rem; font-weight:600;
  padding:.4rem .85rem; color:#64748b !important; background:#fff !important; min-width:0; white-space:nowrap;
  box-shadow:none !important; transition:background .12s,color .12s;
}
.af-status-group .btn + .btn{ border-left:1px solid #e6e9ef !important; }

/* Unselected: quiet neutral hover. */
.af-status-group .btn:hover{ background:#f1f5f9 !important; color:#334155 !important; }

/* Selected: keep its own colour on hover too, only a touch darker — never
   falls back to the plain unselected hover above. */
.af-status-group .btn-check:checked + .btn-outline-danger{ background:var(--af-orange) !important; color:#fff !important; }
.af-status-group .btn-check:checked + .btn-outline-danger:hover{ background:var(--af-orange-dark) !important; color:#fff !important; }
.af-status-group .btn-check:checked + .btn-outline-primary,
.af-status-group .btn-check:checked + .btn-outline-secondary{ background:#e2e8f0 !important; color:#1e293b !important; }
.af-status-group .btn-check:checked + .btn-outline-primary:hover,
.af-status-group .btn-check:checked + .btn-outline-secondary:hover{ background:#cbd5e1 !important; color:#1e293b !important; }
.af-status-group .btn-check:disabled + .btn{ opacity:.45; cursor:not-allowed; }
.af-status-group .btn-check:disabled + .btn:hover{ background:#fff !important; color:#64748b !important; }

/* Remove — sits alongside Hidden for admin-added custom fields, since those can
   really be deleted (built-in fields only ever get hidden, never deleted). */
.af-status-group .af-remove-btn{ color:#b91c1c !important; }
.af-status-group .af-remove-btn:hover{ background:#fef2f2 !important; color:#dc2626 !important; }

.af-delete-btn{
  border-radius:8px !important; width:34px; height:34px; padding:0 !important;
  display:inline-flex; align-items:center; justify-content:center;
  border-color:#fecaca !important; color:#dc2626 !important; background:#fff !important;
}
.af-delete-btn:hover{ background:#fef2f2 !important; }

.af-actions{ display:flex; gap:.65rem; flex-wrap:wrap; align-items:center; }
.af-actions .btn-primary{ background:var(--af-orange) !important; border-color:var(--af-orange) !important; color:#fff !important; border-radius:10px; padding:.6rem 1.35rem; font-weight:600; box-shadow:0 4px 14px rgba(242,140,40,.28); }
.af-actions .btn-primary:hover{ background:var(--af-orange-dark) !important; border-color:var(--af-orange-dark) !important; }
.af-actions .btn-outline-secondary{
  background:#fff !important; color:#334155 !important; border:1px solid #cbd5e1 !important;
  border-radius:10px; padding:.6rem 1.25rem; font-weight:600;
}
.af-actions .btn-outline-secondary:hover{ background:#f8fafc !important; border-color:#94a3b8 !important; color:#1e293b !important; }

.af-reset-link{
  background:transparent !important; color:#64748b !important; border:none !important;
  padding:0 !important; font-size:.8125rem; font-weight:500; text-decoration:underline; text-underline-offset:2px;
  box-shadow:none !important;
}
.af-reset-link:hover{ background:transparent !important; color:var(--af-orange) !important; }

.af-add-card .form-label{ font-size:.8rem; font-weight:600; color:#334155; }
.af-add-card .form-control, .af-add-card .form-select{ border-radius:9px; border-color:#e2e8f0; }
.af-add-card .form-control:focus, .af-add-card .form-select:focus{ border-color:#f6b477; box-shadow:0 0 0 3px rgba(242,140,40,.12); }
.af-add-card .btn-primary{ background:var(--af-orange); border-color:var(--af-orange); border-radius:10px; font-weight:600; box-shadow:0 4px 14px rgba(242,140,40,.25); }
.af-add-card .btn-primary:hover{ background:var(--af-orange-dark); border-color:var(--af-orange-dark); }

@media (max-width:991.98px){
  .af-card-row1{ flex-direction:column; align-items:stretch; }
  .af-label-input{ flex:0 0 auto; width:100%; }
}

@media (max-width:767.98px){
  .af-field-list{ padding:1rem; gap:.7rem; }
  .af-card{ padding:1rem; }
  .af-card-footer{ flex-direction:column; align-items:stretch; }
  .af-card-footer-left{ justify-content:space-between; }
  .af-status-group{ width:100%; }
  .af-status-group .btn{ flex:1 1 0; padding-left:.5rem; padding-right:.5rem; font-size:.72rem; }
}

@media (max-width:479.98px){
  .af-card{ flex-direction:column; }
  .af-card-icon{ margin-bottom:.15rem; }
  .af-actions{ flex-direction:column; align-items:stretch; }
  .af-actions .btn{ width:100%; text-align:center; }
}

/* Reorder affordances. The grip shows on hover; the arrows are always there so
   the builder is usable with a keyboard and without JavaScript. */
.af-card-icon{ position:relative; }
.af-move{ display:flex; flex-direction:column; gap:2px; margin-top:.35rem; }
.af-move-btn{
  border:1px solid #e2e8f0; background:#fff; color:#475569;
  border-radius:5px; line-height:1; font-size:.6rem; padding:2px 5px; cursor:pointer;
}
.af-move-btn:hover{ background:#f1f5f9; color:#0f172a; }
.af-move-btn:focus-visible{ outline:2px solid var(--ep-primary,#2563eb); outline-offset:2px; }

/* Drag-and-drop sorting. The handle is always visible so the affordance does
   not depend on hovering, which is invisible on a touchscreen. */
.af-grip{ display:inline-block; cursor:grab; color:#94a3b8; font-size:1.05rem; }
.af-card:hover .af-grip{ color:#475569; }
.af-card.af-dragging{ opacity:.4; cursor:grabbing; }
.af-card.af-drop-above{ box-shadow:0 -3px 0 0 var(--ep-primary,#2563eb); }
.af-card.af-drop-below{ box-shadow:0 3px 0 0 var(--ep-primary,#2563eb); }

/* --- Hidden fields --------------------------------------------------------
   A hidden field is still fully editable here on purpose: the admin keeps its
   label, hint and requirement on file and puts it back on the form whenever
   they want. The card is muted rather than removed so it stays findable. */
.af-hidden-lock{ color:#94a3b8; font-size:.72rem; margin-left:auto; }

.af-off-badge{
  display:none; align-items:center; font-size:.68rem; font-weight:700;
  letter-spacing:.03em; text-transform:uppercase; padding:.15rem .45rem;
  border-radius:999px; background:#fee2e2; color:#b91c1c;
}
.af-off .af-off-badge{ display:inline-flex; }

/* Active status — the mirror of Hidden above, so a card always carries one
   clear status badge rather than only flagging the exception. */
.af-active-badge{
  display:inline-flex; align-items:center; gap:.3rem; font-size:.68rem; font-weight:700;
  letter-spacing:.03em; text-transform:uppercase; padding:.15rem .5rem;
  border-radius:999px; background:#dcfce7; color:#15803d;
}
.af-active-badge::before{ content:""; width:6px; height:6px; border-radius:50%; background:#22c55e; }
.af-off .af-active-badge{ display:none; }

.af-card.af-off{
  border-style:dashed; border-color:#cbd5e1; background:#f8fafc;
}
/* Mute the content, never the status buttons or the badge - those are how the
   field gets put back on the form and why it looks the way it does. */
.af-off .af-card-icon,
.af-off .af-label-input,
.af-off .af-hint-input,
.af-off .af-type-badge,
.af-off .af-note:not(.af-hidden-lock),
.af-off .af-custom-tag{ opacity:.55; }
.af-off:hover{ box-shadow:none; transform:none; border-color:#cbd5e1; }

@media (max-width: 640px){
  .af-hidden-lock{ margin-left:0; }
}

/* --- Edit dialog ---------------------------------------------------------- */
/* The CMS theme paints every .btn solid primary. Twelve solid buttons down
   the list would shout over the field settings themselves, so Edit is a quiet
   outline button -- specific enough to win against .ep-cms-body .btn. */
.ep-cms-body .af-card .af-edit-btn{
  margin-left:.5rem; flex:0 0 auto; font-size:.8rem; font-weight:600;
  border:1px solid #e2e8f0; background:#fff; color:#334155; border-radius:8px;
  padding:.3rem .7rem; transition:border-color .15s, color .15s, background .15s;
}
.ep-cms-body .af-card .af-edit-btn:hover{
  border-color:#c2680f; color:#c2680f; background:#fffaf4;
}
.af-hidden-lock + .af-edit-btn{ margin-left:.5rem; }
.af-card-footer .af-edit-btn:only-child,
.af-card-footer-left + .af-edit-btn{ margin-left:auto; }

.af-edit-sub{ font-size:.78rem; color:#94a3b8; }
.af-edit-section{
  font-size:.7rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase;
  color:#94a3b8; margin:1.5rem 0 .75rem; padding-bottom:.4rem;
  border-bottom:1px solid #eef2f7;
}
.af-edit-section:first-child{ margin-top:0; }
#afEditModal .form-text{ font-size:.75rem; }
#afEditModal .form-label{ font-size:.82rem; font-weight:600; color:#334155; margin-bottom:.3rem; }
/* A setting that does not apply to this field type: still visible, so it is
   clear the option exists, but plainly not in play. */
.af-edit-na{ opacity:.45; }

/* --- Saving ------------------------------------------------------------- */
/* A card whose change is on its way to the server. */
.af-card.af-saving{ opacity:.7; transition:opacity .15s; }
.af-toast-host .alert-warning{ background:#fffbeb; color:#92400e; }

.af-fields-title{ display:flex; flex-direction:column; gap:.2rem; flex:1 1 auto; min-width:0; }
.af-last-saved{ font-size:.75rem; color:#64748b; }
.af-last-saved i{ color:#16a34a; }
.af-last-saved a{ color:#64748b; text-decoration:underline; }

.af-unsaved-bar{
  position:fixed; left:50%; bottom:1.25rem; transform:translateX(-50%); z-index:1030;
  display:flex; align-items:center; gap:1.25rem; flex-wrap:wrap; justify-content:center;
  padding:.65rem .75rem .65rem 1.1rem; border-radius:12px;
  background:#0f172a; color:#f1f5f9; font-size:.85rem; font-weight:500;
  box-shadow:0 12px 32px rgba(15,23,42,.28);
}
.af-unsaved-actions{ display:flex; gap:.4rem; }
.ep-cms-body .af-unsaved-discard{ background:transparent; color:#cbd5e1; border:1px solid #334155; }
.ep-cms-body .af-unsaved-discard:hover{ color:#fff; border-color:#64748b; background:transparent; }
/* keep the page's last lines clear of the bar */
body.af-has-unsaved .af-wrap{ padding-bottom:5rem; }

.af-history{ list-style:none; margin:0; padding:0; }
.af-history-row{
  display:grid; grid-template-columns:150px 1fr auto; align-items:center; gap:1rem;
  padding:.7rem 1.5rem; border-bottom:1px solid #f1f5f9; font-size:.85rem;
}
.af-history-row:last-child{ border-bottom:0; }
.af-history-row.is-current{ background:#f8fbff; }
.af-history-more{ display:none; }
.af-history.show-all .af-history-more{ display:grid; }
.af-history-when{ color:#64748b; font-size:.8rem; }
.af-history-what{ color:#1e293b; min-width:0; }
.af-history-who{ color:#94a3b8; font-size:.78rem; margin-left:.25rem; }
.af-history-badge{
  font-size:.68rem; font-weight:700; text-transform:uppercase; letter-spacing:.04em;
  color:#1d4ed8; background:#dbeafe; padding:.2rem .5rem; border-radius:999px;
}
.ep-cms-body .af-history-toggle{
  display:block; width:100%; border:0; border-top:1px solid #f1f5f9; background:#fff;
  color:#475569; font-size:.8rem; font-weight:600; padding:.7rem; cursor:pointer;
}
.ep-cms-body .af-history-toggle:hover{ background:#f8fafc; }

@media (max-width: 640px){
  .af-history-row{ grid-template-columns:1fr auto; padding:.7rem 1rem; }
  .af-history-when{ grid-column:1 / -1; }
  .af-unsaved-bar{ left:1rem; right:1rem; transform:none; }
}

/* --- Preview -------------------------------------------------------------- */
.af-head-actions{ display:flex; align-items:center; gap:.5rem; flex-wrap:wrap; }
.ep-cms-body .af-head-btn{
  font-size:.85rem; padding:.45rem .9rem; background:#fff; color:#334155;
  border:1px solid #e2e8f0;
}
.ep-cms-body .af-head-btn:hover{ background:#f8fafc; color:#0f172a; border-color:#cbd5e1; }

.af-preview-dialog{ max-width:1180px; }
.af-preview-dialog .modal-header{ gap:1rem; }
.af-preview-sizes{ display:flex; gap:2px; margin-left:auto; background:#f1f5f9; padding:3px; border-radius:9px; }
.ep-cms-body .af-size-btn{
  border:0; background:transparent; color:#64748b; font-size:.75rem; font-weight:600;
  padding:.3rem .7rem; border-radius:7px; cursor:pointer;
}
.ep-cms-body .af-size-btn.is-on{ background:#fff; color:#0f172a; box-shadow:0 1px 2px rgba(15,23,42,.08); }
.af-preview-unsaved{
  padding:.6rem 1rem; background:#fffbeb; color:#92400e; font-size:.8rem;
  border-bottom:1px solid #fde68a;
}
.af-preview-body{ background:#e2e8f0; display:flex; justify-content:center; }
#afPreviewFrame{
  display:block; width:100%; max-width:100%; height:72vh; border:0; background:#fff;
  transition:max-width .2s ease;
}

@media (max-width: 640px){
  .af-head-actions{ width:100%; }
  .af-head-actions .btn{ flex:1 1 auto; }
  .af-preview-sizes{ display:none; }
}

/* --- Deleted fields -------------------------------------------------------- */
.af-deleted-card{ border-left:3px solid #e2e8f0 !important; }
.af-deleted-row{
  display:flex; align-items:center; gap:1rem; flex-wrap:wrap;
  padding:.75rem 0; border-bottom:1px dashed #eef2f7;
}
.af-deleted-row:last-child{ border-bottom:0; padding-bottom:0; }
.af-deleted-info{ flex:1 1 260px; min-width:0; display:flex; flex-direction:column; gap:.15rem; }
.af-deleted-label{ font-weight:600; color:#475569; }
.af-deleted-meta{ font-size:.75rem; color:#94a3b8; }
.af-deleted-meta code{ color:#64748b; background:#f8fafc; padding:.05rem .3rem; border-radius:4px; }
.af-deleted-actions{ display:flex; gap:.4rem; flex:0 0 auto; }
.ep-cms-body .af-restore-btn{
  border:1px solid #e2e8f0; background:#fff; color:#334155;
  font-size:.78rem; font-weight:600; padding:.3rem .7rem; border-radius:8px;
}
.ep-cms-body .af-restore-btn:hover{ border-color:#16a34a; color:#16a34a; background:#f6fdf9; }
.ep-cms-body .af-purge-btn{
  border:1px solid transparent; background:transparent; color:#94a3b8;
  font-size:.78rem; font-weight:600; padding:.3rem .7rem; border-radius:8px;
}
.ep-cms-body .af-purge-btn:hover{ color:#b91c1c; background:#fef2f2; }

@media (max-width: 640px){
  .af-deleted-actions{ width:100%; }
  .ep-cms-body .af-restore-btn,
  .ep-cms-body .af-purge-btn{ flex:1 1 0; }
}

/* --- Per-card actions ------------------------------------------------------ */
.af-card-actions{ display:flex; align-items:center; gap:.4rem; margin-left:.5rem; flex:0 0 auto; }
.ep-cms-body .af-card .af-dup-btn{
  font-size:.8rem; font-weight:600; border:1px solid #e2e8f0; background:#fff;
  color:#334155; border-radius:8px; padding:.3rem .7rem;
  transition:border-color .15s, color .15s, background .15s;
}
.ep-cms-body .af-card .af-dup-btn:hover{ border-color:#2563eb; color:#2563eb; background:#f5f8ff; }
.ep-cms-body .af-card .af-edit-btn{ margin-left:0; }

@media (max-width: 640px){
  .af-card-actions{ margin-left:0; width:100%; }
  .ep-cms-body .af-card .af-dup-btn,
  .ep-cms-body .af-card .af-edit-btn{ flex:1 1 0; margin-top:.5rem; width:auto; }
}

/* --- Add Field ------------------------------------------------------------ */
.af-fields-head{ display:flex; align-items:center; gap:1rem; flex-wrap:wrap; }
.af-fields-head h5{ flex:1 1 auto; }
.af-fields-head .af-head-actions{ flex:0 0 auto; }
.ep-cms-body .af-add-field{ flex:0 0 auto; font-size:.85rem; padding:.45rem 1rem; }

.af-type-grid{
  display:grid; gap:.6rem;
  grid-template-columns:repeat(auto-fill, minmax(150px, 1fr));
}
.ep-cms-body .af-type-tile{
  display:flex; flex-direction:column; align-items:center; justify-content:center;
  gap:.45rem; padding:1rem .6rem; min-height:92px; text-align:center;
  border:1px solid #e8eef6; border-radius:10px; background:#fff;
  color:#334155; font-size:.8rem; font-weight:600; line-height:1.25;
  text-decoration:none; transition:border-color .15s, color .15s, background .15s, transform .1s;
}
.ep-cms-body .af-type-tile:hover{
  border-color:#c2680f; color:#c2680f; background:#fffaf4; transform:translateY(-1px);
}
.af-type-tile i{ font-size:1.35rem; color:#94a3b8; }
.ep-cms-body .af-type-tile:hover i{ color:#c2680f; }

/* The CMS theme paints every .btn solid primary, which makes a Cancel next
   to a Save look like the action to take. */
.ep-cms-body .modal-footer .btn-light,
.ep-cms-body .modal-footer a.btn-light{
  background:#fff; color:#475569; border:1px solid #e2e8f0;
}
.ep-cms-body .modal-footer .btn-light:hover{ background:#f8fafc; color:#334155; }

/* A dialog the server rendered already open, for the no-JavaScript path. */
.af-modal-open{ display:block; }
.af-backdrop{ position:fixed; inset:0; background:#000; opacity:.5; z-index:1040; }

@media (max-width: 640px){
  .af-fields-head{ flex-direction:column; align-items:stretch; }
  .ep-cms-body .af-add-field{ width:100%; }
  .af-type-grid{ grid-template-columns:repeat(auto-fill, minmax(120px, 1fr)); }
}

/* --- Options editor ------------------------------------------------------- */
.af-opts{ display:flex; flex-direction:column; gap:.35rem; }
.af-opt{
  display:flex; align-items:center; gap:.4rem; padding:.2rem;
  border:1px solid transparent; border-radius:8px; background:#fff;
}
.af-opt:hover{ border-color:#e8eef6; background:#fbfcfe; }
.af-opt.af-opt-dragging{ opacity:.4; }
.af-opt-grip{ cursor:grab; color:#cbd5e1; font-size:1rem; line-height:1; padding:0 .1rem; }
.af-opt:hover .af-opt-grip{ color:#64748b; }
.af-opt input{ flex:1 1 auto; min-width:0; }
.af-opt-move{ display:flex; flex-direction:column; gap:1px; }
.ep-cms-body .af-opt-btn{
  border:0; background:transparent; color:#94a3b8; cursor:pointer; padding:0 .3rem;
  font-size:.6rem; line-height:1.05; border-radius:4px;
}
.ep-cms-body .af-opt-btn:hover{ color:#334155; background:#eef2f7; }
.ep-cms-body .af-opt-del{ font-size:.8rem; padding:.25rem .4rem; }
.ep-cms-body .af-opt-del:hover{ color:#b91c1c; background:#fef2f2; }

.af-opts-actions{ display:flex; align-items:center; gap:.75rem; margin-top:.5rem; }
.ep-cms-body .af-opt-add{
  border:1px dashed #cbd5e1; background:#fff; color:#334155;
  font-size:.78rem; font-weight:600; padding:.3rem .7rem; border-radius:8px;
}
.ep-cms-body .af-opt-add:hover{ border-color:#c2680f; color:#c2680f; background:#fffaf4; }
.af-opts-count{ font-size:.75rem; color:#94a3b8; }
.af-opts-count.af-opts-short{ color:#b91c1c; font-weight:600; }
.af-edit-na input{ cursor:not-allowed; }
#afEditModal input[readonly]{ background:#f8fafc; color:#64748b; cursor:not-allowed; }

@media (max-width: 640px){
  .ep-cms-body .af-card .af-edit-btn{ margin-left:0; width:100%; margin-top:.5rem; }
}
.af-order-status{
  margin:0; padding:.5rem 1rem; font-size:.8125rem; color:#64748b;
  border-bottom:1px solid #eef2f7; background:#fbfdff;
}
.af-order-status.is-saving{ color:#2563eb; }
.af-order-status.is-saved{ color:#15803d; }
.af-order-status.is-error{ color:#b91c1c; font-weight:600; }

/* Toast notification — the page-load flash message from cms_page_start()
   is repositioned into this corner toast by the script below rather than
   left as a full-width banner pushing the page content down. Scoped to
   this page only, same as the rest of this stylesheet; nothing about the
   shared flash mechanism itself changes. */
.af-toast-host{
  position:fixed; top:1.1rem; right:1.1rem; z-index:1080;
  width:min(360px, calc(100vw - 2.2rem));
  display:flex; flex-direction:column; gap:.6rem;
}
.af-toast-host .alert{
  margin:0; border-radius:12px !important; box-shadow:0 10px 30px rgba(15,23,42,.16) !important;
  animation:af-toast-in .25s ease both;
}
.af-toast-host .alert.af-toast-leaving{ animation:af-toast-out .2s ease both; }
@keyframes af-toast-in{ from{ opacity:0; transform:translateY(-8px) scale(.98); } to{ opacity:1; transform:none; } }
@keyframes af-toast-out{ from{ opacity:1; transform:none; } to{ opacity:0; transform:translateY(-8px) scale(.98); } }
@media (prefers-reduced-motion:reduce){
  .af-toast-host .alert, .af-toast-host .alert.af-toast-leaving{ animation:none; }
}
</style>

<div class="af-wrap">

<div class="alert alert-info af-info d-flex align-items-start gap-2 mb-4">
  <i class="bi bi-info-circle-fill mt-1"></i>
  <div>
    <strong>This is the only place the application form is configured.</strong>
    The public form at <code>/careers/&lt;job&gt;#apply</code> and the server that checks each
    submission both read this configuration, so a field marked Required here is enforced on both
    sides — an applicant can never slip through with a field the form itself says is mandatory.
  </div>
</div>

<form method="post" id="afBuilderForm">
  <input type="hidden" name="_csrf" id="afCsrf" value="<?= ep_h(cms_csrf()) ?>">
  <input type="hidden" name="action" value="save">

  <div class="card ep-card shadow-sm border-0 mb-4">
    <div class="card-header bg-white border-bottom py-3 px-4">
      <div class="af-fields-head">
        <div class="af-fields-title">
          <h5 class="mb-0 fw-semibold">Fields</h5>
          <?php if ($afLastVersion): ?>
          <span class="af-last-saved" title="<?= ep_h($afLastVersion['created_at']) ?>">
            <i class="bi bi-cloud-check me-1"></i>Last saved <?= ep_h(cms_af_when($afLastVersion['created_at'])) ?><?= $afLastVersion['admin_name'] !== '' ? ' by ' . ep_h($afLastVersion['admin_name']) : '' ?>
            &middot; <a href="#history">History</a>
          </span>
          <?php endif; ?>
        </div>
        <?php // A link, not a button, so it works without JavaScript: the page
              // reloads with the picker open. The script below intercepts it
              // and opens the same picker without a round trip. ?>
        <div class="af-head-actions">
          <?php // Opens the saved form in a dialog; without JavaScript the
                // link simply opens the preview page in a new tab. ?>
          <a class="btn af-head-btn" href="application-form-preview.php" target="_blank" rel="noopener" data-preview-form>
            <i class="bi bi-eye me-1"></i>Preview Form
          </a>
          <a class="btn af-head-btn" href="<?= ep_h($previewUrl) ?>" target="_blank" rel="noopener">
            <i class="bi bi-box-arrow-up-right me-1"></i>View Live Form
          </a>
          <a class="btn btn-primary af-add-field" href="application-form.php?add=1" data-add-field>
            <i class="bi bi-plus-lg me-1"></i>Add Field
          </a>
        </div>
      </div>
      <small class="text-muted">Edit a field's label or hint text directly below it. <strong>Required</strong> fields must be filled in to submit &mdash; this is enforced by the server, not just the browser. <strong>Optional</strong> fields may be left blank. <strong>Hidden</strong> fields are removed from the public form entirely but stay here, keeping their label, hint and Required/Optional setting, so you can put one back at any time.</small>
    </div>
    <div class="card-body p-0">
      <?php // Drag-and-drop keeps this in sync. The server reconciles it against
            // the live field list, so a stale value cannot drop a field from the
            // public form. ?>
      <input type="hidden" name="field_order" id="afFieldOrder" value="<?= ep_h(implode(',', array_keys($defs))) ?>">
      <p class="af-order-status" id="afOrderStatus" aria-live="polite"></p>
      <div class="af-field-list" id="afFieldList">
        <?php foreach ($defs as $key => $def):
          $state = $current[$key] ?? 'optional';
          $locked = $def['lock'] ?? null;
          $isCore = !empty($def['core']);
          $icon = $typeIcons[$def['type']] ?? 'question-circle';
          $isActive = ep_application_field_active($key);
          // The radio shows Hidden when the field is off, whatever requirement
          // is still on file for it -- that requirement is what comes back when
          // Required or Optional is picked again.
          $checked = $isActive ? $state : 'hidden';
          // consent is a legal record; email/whatsapp are the only two ways to
          // reach an applicant, so the last one standing cannot be hidden.
          $lockHidden = $key === 'consent'
            || ($key === 'email' && !ep_application_field_active('whatsapp'))
            || ($key === 'whatsapp' && !ep_application_field_active('email'));
        ?>
        <?php
          // Everything the Edit dialog needs for this field, so opening it is
          // instant and needs no round trip. Read by the script at the bottom.
          $fieldSetting = ep_application_field_setting($key);
          $editData = [
            'key'         => $key,
            'label'       => $def['label'],
            'hint'        => $def['hint'],
            'type'        => $def['type'],
            'core'        => $isCore,
            'options'     => array_values($def['options'] ?? []),
            'requirement' => $state === 'hidden' ? 'optional' : $state,
            'status'      => $isActive ? 'active' : 'hidden',
            'lockHidden'  => $lockHidden,
            'lockOptional'=> ($locked === 'no-optional'),
            'ceiling'     => ep_application_field_max_ceiling($key),
          ] + $fieldSetting;
        ?>
        <div class="af-card<?= $isCore ? ' af-core' : '' ?><?= $isActive ? '' : ' af-off' ?>"
             data-key="<?= ep_h($key) ?>"
             data-saved-state="<?= ep_h($checked) ?>"
             data-edit="<?= ep_h(json_encode($editData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>"
             draggable="true">
          <div class="af-card-icon" title="Drag to reorder">
            <i class="bi bi-grip-vertical af-grip" aria-hidden="true"></i>
            <i class="bi bi-<?= ep_h($icon) ?> af-type-icon"></i>
            <?php // The arrows are the no-JavaScript path: they submit the form
                  // and the order is swapped server-side. Drag-and-drop is an
                  // enhancement layered on top, not the only way to reorder. ?>
            <div class="af-move">
              <button type="submit" name="move_up" value="<?= ep_h($key) ?>" class="af-move-btn" aria-label="Move <?= ep_h($def['label']) ?> up">&#9650;</button>
              <button type="submit" name="move_down" value="<?= ep_h($key) ?>" class="af-move-btn" aria-label="Move <?= ep_h($def['label']) ?> down">&#9660;</button>
            </div>
          </div>
          <div class="af-card-body">
            <div class="af-card-row1">
              <input type="text" class="af-label-input" name="label[<?= ep_h($key) ?>]" value="<?= ep_h($def['label']) ?>" maxlength="150" placeholder="Label">
              <span class="af-type-badge<?= $isCore ? '' : ' af-custom' ?>">
                <?= ep_h($types[$def['type']] ?? ucfirst($def['type'])) ?>
              </span>
              <span class="af-active-badge">Active</span>
              <span class="af-off-badge"><i class="bi bi-eye-slash-fill me-1"></i>Hidden</span>
            </div>
            <input type="text" class="af-hint-input" name="hint[<?= ep_h($key) ?>]" value="<?= ep_h($def['hint']) ?>" maxlength="255" placeholder="Hint text shown under the field (optional)">
            <?php if ($locked === 'no-optional'): ?>
            <div class="af-note af-lock"><i class="bi bi-lock-fill me-1"></i>Cannot be set to Optional</div>
            <?php endif; ?>
            <?php if (!empty($def['options'])): ?>
            <div class="af-note af-options">Options: <?= ep_h(implode(', ', $def['options'])) ?></div>
            <?php endif; ?>

            <div class="af-card-footer">
              <div class="af-card-footer-left">
                <div class="btn-group af-status-group" role="group" aria-label="Status for <?= ep_h($def['label']) ?>">
                  <?php
                  // Required and Optional are about validation; Hidden is the
                  // status flag and leaves the requirement on file. Custom
                  // fields additionally get a Remove button, because those can
                  // really be deleted -- built-in fields cannot, since other
                  // code depends on their database columns.
                  $radioOptions = ['required', 'optional', 'hidden'];
                  foreach ($radioOptions as $option):
                    $disabled = ($locked === 'no-optional' && $option === 'optional')
                      || ($lockHidden && $option === 'hidden');
                    $inputId = 'field-' . $key . '-' . $option;
                  ?>
                  <input type="radio" class="btn-check" name="field[<?= ep_h($key) ?>]" id="<?= ep_h($inputId) ?>"
                         value="<?= ep_h($option) ?>" autocomplete="off"
                         <?= $checked === $option ? ' checked' : '' ?><?= $disabled ? ' disabled' : '' ?>>
                  <label class="btn btn-sm <?= $option === 'required' ? 'btn-outline-danger' : ($option === 'hidden' ? 'btn-outline-secondary' : 'btn-outline-primary') ?>" for="<?= ep_h($inputId) ?>">
                    <?= ep_h(ucfirst($option)) ?>
                  </label>
                  <?php endforeach; ?>
                  <?php if (!$isCore): ?>
                  <?php
                  // The confirmation says what will happen to this particular
                  // field, which depends on whether anyone has answered it --
                  // not a generic warning that is the same either way.
                  $answerCount = ep_careers_field_answer_count($key);
                  $confirmText = 'Are you sure you want to delete this field?'
                      . "

" . $def['label']
                      . ($answerCount > 0
                          ? "

" . $answerCount . ' '
                            . ($answerCount === 1 ? 'application has' : 'applications have')
                            . ' an answer for it. The field comes off the form, but its'
                            . ' settings are kept so those answers stay readable, and you'
                            . ' can restore it.'
                          : "

No application has answered it, so it will be removed completely.");
                  ?>
                  <button type="submit" name="delete_key" value="<?= ep_h($key) ?>" class="btn btn-sm af-remove-btn"
                          onclick="return confirm(<?= ep_h(json_encode($confirmText)) ?>);"
                          title="Delete this field" aria-label="Delete <?= ep_h($def['label']) ?>">
                    Delete
                  </button>
                  <?php endif; ?>
                </div>
                <?php if (!$isCore): ?>
                <span class="af-custom-tag">Custom field</span>
                <?php endif; ?>
              </div>
              <?php if ($lockHidden): ?>
              <span class="af-note af-lock af-hidden-lock"><i class="bi bi-lock-fill me-1"></i><?= $key === 'consent'
                  ? 'Always collected'
                  : 'One contact field must stay on the form' ?></span>
              <?php endif; ?>
              <div class="af-card-actions">
                <button type="button" class="btn btn-sm af-edit-btn" data-edit-field="<?= ep_h($key) ?>">
                  <i class="bi bi-sliders2 me-1"></i>Edit
                </button>
                <?php // Copies the field's type, options, hint, requirement,
                      // status and every validation setting. A copy is always
                      // a custom field -- see the handler for why. ?>
                <button type="submit" name="duplicate_key" value="<?= ep_h($key) ?>"
                        class="btn btn-sm af-dup-btn"
                        title="Make a copy of this field"
                        aria-label="Duplicate <?= ep_h($def['label']) ?>">
                  <i class="bi bi-copy me-1"></i>Duplicate
                </button>
              </div>
            </div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <div class="d-flex gap-2 af-actions">
    <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Save Changes</button>
    <a href="application-form-preview.php" target="_blank" rel="noopener" class="btn btn-outline-secondary" data-preview-form>
      <i class="bi bi-eye me-1"></i>Preview Form
    </a>
    <a href="<?= ep_h($previewUrl) ?>" target="_blank" rel="noopener" class="btn btn-outline-secondary">
      <i class="bi bi-box-arrow-up-right me-1"></i>View Live Form
    </a>
  </div>
</form>

<form method="post" class="mt-3" onsubmit="return confirm('Reset every field\'s status to its default Required/Optional state? This does not delete custom fields.');">
  <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
  <input type="hidden" name="action" value="reset">
  <button type="submit" class="btn btn-link text-muted p-0 af-reset-link"><i class="bi bi-arrow-counterclockwise me-1"></i>Reset field statuses to defaults</button>
</form>

<?php $deletedFields = ep_application_deleted_custom_fields(); ?>
<?php if ($deletedFields): ?>
<?php /* ---------------------------------------------------------------------
   Fields deleted while applications still held answers for them.

   They are off the form and out of the builder above, but their definition
   is kept so those answers keep their label and type -- without it a
   checkbox answer is an unlabelled list and an uploaded file cannot be
   downloaded at all.
   --------------------------------------------------------------------- */ ?>
<div class="card ep-card shadow-sm border-0 mt-4 af-deleted-card" id="afDeleted">
  <div class="card-header bg-white border-bottom py-3 px-4">
    <h5 class="mb-0 fw-semibold">Deleted fields</h5>
    <small class="text-muted">
      Removed from the form, but kept because applications already answered them.
      Their answers stay readable on each application, and you can put a field back at any time.
    </small>
  </div>
  <div class="card-body p-4">
    <form method="post" data-carry-edits>
      <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
    <?php foreach ($deletedFields as $dKey => $dDef): ?>
    <?php $dCount = ep_careers_field_answer_count($dKey); ?>
    <div class="af-deleted-row">
      <div class="af-deleted-info">
        <span class="af-deleted-label"><?= ep_h($dDef['label']) ?></span>
        <span class="af-deleted-meta">
          <code><?= ep_h($dKey) ?></code>
          &middot; <?= ep_h(ep_application_custom_field_types()[$dDef['type']] ?? $dDef['type']) ?>
          &middot; <?= (int) $dCount ?> <?= $dCount === 1 ? 'answer' : 'answers' ?> on file
        </span>
      </div>
      <div class="af-deleted-actions">
        <button type="submit" name="restore_key" value="<?= ep_h($dKey) ?>" class="btn btn-sm af-restore-btn">
          <i class="bi bi-arrow-counterclockwise me-1"></i>Restore
        </button>
        <button type="submit" name="purge_key" value="<?= ep_h($dKey) ?>" class="btn btn-sm af-purge-btn"
                onclick="return confirm(<?= ep_h(json_encode(
                    'Remove "' . $dDef['label'] . '" for good?'
                    . "\n\n" . 'The ' . $dCount . ' ' . ($dCount === 1 ? 'answer' : 'answers')
                    . ' already collected stay on file, but will show under the field name'
                    . ' instead of its label, and any uploaded files become unreachable.'
                )) ?>);">
          Forget
        </button>
      </div>
    </div>
    <?php endforeach; ?>
    </form>
  </div>
</div>
<?php endif; ?>

<?php /* ---------------------------------------------------------------------
   Version history. Every change on this page is recorded as a complete
   snapshot of the form's configuration; any of them can be put back. The
   restore is itself recorded, so it can be undone the same way.
   --------------------------------------------------------------------- */ ?>
<div class="card ep-card shadow-sm border-0 mt-4 af-history-card" id="history">
  <div class="card-header bg-white border-bottom py-3 px-4">
    <h5 class="mb-0 fw-semibold">Version history</h5>
    <small class="text-muted">
      Every change is saved as a version. Restoring one puts the whole form back as it was
      at that moment &mdash; fields, order, labels, requirements, options and settings.
    </small>
  </div>
  <div class="card-body p-0">
    <?php if (!$afVersions): ?>
    <p class="text-muted small m-4">No changes have been made since version history was turned on.</p>
    <?php else: ?>
    <ol class="af-history">
      <?php foreach ($afVersions as $i => $v): ?>
      <?php $isCurrent = ($i === 0); ?>
      <li class="af-history-row<?= $isCurrent ? ' is-current' : '' ?><?= $i >= 6 ? ' af-history-more' : '' ?>">
        <div class="af-history-when" title="<?= ep_h($v['created_at']) ?>">
          <?= ep_h(cms_af_when($v['created_at'])) ?>
        </div>
        <div class="af-history-what">
          <?= ep_h($v['action']) ?>
          <?php if ($v['admin_name'] !== ''): ?>
          <span class="af-history-who">by <?= ep_h($v['admin_name']) ?></span>
          <?php endif; ?>
        </div>
        <div class="af-history-act">
          <?php if ($isCurrent): ?>
          <span class="af-history-badge">Current</span>
          <?php else: ?>
          <?php $when = date('j M Y, H:i', strtotime($v['created_at']) ?: time()); ?>
          <form method="post" class="m-0"
                onsubmit="return confirm(<?= ep_h(json_encode(
                    'Restore the form to how it was on ' . $when . '?'
                    . "\n\n" . 'Fields, order, labels, requirements, options and settings all go back to that version.'
                    . ' The current state stays in the history, so you can undo this.'
                )) ?>);">
            <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
            <input type="hidden" name="action" value="restore_version">
            <input type="hidden" name="version_id" value="<?= (int) $v['id'] ?>">
            <input type="hidden" name="version_label" value="<?= ep_h($when) ?>">
            <button type="submit" class="btn btn-sm af-restore-btn">
              <i class="bi bi-arrow-counterclockwise me-1"></i>Restore
            </button>
          </form>
          <?php endif; ?>
        </div>
      </li>
      <?php endforeach; ?>
    </ol>
    <?php if (count($afVersions) > 6): ?>
    <button type="button" class="af-history-toggle" data-history-toggle>
      Show <?= count($afVersions) - 6 ?> older versions
    </button>
    <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<?php /* Shown only while the builder has unsaved edits. */ ?>
<div class="af-unsaved-bar" id="afUnsavedBar" hidden role="status" aria-live="polite">
  <span><i class="bi bi-pencil-square me-2"></i>You have unsaved changes.</span>
  <span class="af-unsaved-actions">
    <a class="btn btn-sm af-unsaved-discard" href="application-form.php" data-discard>Discard</a>
    <button type="submit" form="afBuilderForm" class="btn btn-sm btn-primary">
      <i class="bi bi-check-lg me-1"></i>Save Changes
    </button>
  </span>
</div>

</div><!-- /.af-wrap -->

<?php cms_page_end(); ?>

<?php /* ---------------------------------------------------------------------
   Preview dialog. Loads cms/application-form-preview.php in a frame: the real
   public partial with the site's own stylesheets, rendered from the saved
   configuration and unable to submit.
   --------------------------------------------------------------------- */ ?>
<div class="modal fade" id="afPreviewModal" tabindex="-1" aria-labelledby="afPreviewTitle" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable af-preview-dialog">
    <div class="modal-content">
      <div class="modal-header">
        <div>
          <h5 class="modal-title" id="afPreviewTitle">Preview Form</h5>
          <p class="af-edit-sub mb-0">The saved form, as applicants see it.</p>
        </div>
        <div class="af-preview-sizes" role="group" aria-label="Preview width">
          <button type="button" class="af-size-btn is-on" data-preview-width="100%">Desktop</button>
          <button type="button" class="af-size-btn" data-preview-width="768px">Tablet</button>
          <button type="button" class="af-size-btn" data-preview-width="390px">Mobile</button>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="af-preview-unsaved" id="afPreviewUnsaved" hidden>
        <i class="bi bi-exclamation-circle me-1"></i>
        You have unsaved changes on this page. The preview shows the last <strong>saved</strong> version &mdash; press Save to include them.
      </div>
      <div class="modal-body p-0 af-preview-body">
        <iframe id="afPreviewFrame" title="Application form preview" src="about:blank" loading="lazy"></iframe>
      </div>
      <div class="modal-footer">
        <a class="btn btn-light" href="application-form-preview.php" target="_blank" rel="noopener">Open in a new tab</a>
        <a class="btn btn-primary" href="<?= ep_h($previewUrl) ?>" target="_blank" rel="noopener">View Live Form</a>
      </div>
    </div>
  </div>
</div>

<?php /* ---------------------------------------------------------------------
   Add Field — step one, the type picker.

   Opened by the Add Field button. Each tile is a link, so the whole flow
   works without JavaScript: the page reloads with ?add=1&type=... and the
   configuration dialog is rendered already open. With JavaScript, the same
   click opens that dialog straight away, with no round trip.
   --------------------------------------------------------------------- */ ?>
<div class="modal<?= $addOpen && $addType === '' ? ' show af-modal-open' : ' fade' ?>"
     id="afTypeModal" tabindex="-1" aria-labelledby="afTypeTitle"
     <?= $addOpen && $addType === '' ? '' : 'aria-hidden="true"' ?>>
  <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <div>
          <h5 class="modal-title" id="afTypeTitle">Add a field</h5>
          <p class="af-edit-sub mb-0">Choose what kind of answer you want to collect.</p>
        </div>
        <a class="btn-close" href="application-form.php" aria-label="Close" data-bs-dismiss="modal"></a>
      </div>
      <div class="modal-body">
        <div class="af-type-grid">
          <?php foreach ($types as $typeKey => $typeLabel): ?>
          <a class="af-type-tile"
             href="application-form.php?add=1&amp;type=<?= ep_h(urlencode($typeKey)) ?>"
             data-pick-type="<?= ep_h($typeKey) ?>">
            <i class="bi bi-<?= ep_h($typeIcons[$typeKey] ?? 'question-circle') ?>"></i>
            <span><?= ep_h($typeLabel) ?></span>
          </a>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="modal-footer">
        <a class="btn btn-light" href="application-form.php" data-bs-dismiss="modal">Cancel</a>
      </div>
    </div>
  </div>
</div>
<?php if ($addOpen && $addType === ''): ?>
<div class="modal-backdrop fade show af-backdrop"></div>
<?php endif; ?>

<?php /* ---------------------------------------------------------------------
   Edit field dialog.

   One dialog for every field rather than one per card: it is filled from the
   clicked card's data-edit attribute. Twelve copies of this markup would be
   twelve times the page weight for a dialog only ever open once at a time.

   It posts like any other form on this page (action=edit_field), so it works
   the same whether or not the JavaScript that opens it ran.
   --------------------------------------------------------------------- */ ?>
<?php $afCreating = $addOpen && $addType !== ''; ?>
<div class="modal<?= $afCreating ? ' show af-modal-open' : ' fade' ?>" id="afEditModal"
     tabindex="-1" aria-labelledby="afEditTitle"<?= $afCreating ? '' : ' aria-hidden="true"' ?>>
  <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
    <form method="post" class="modal-content af-edit-form" data-carry-edits>
      <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
      <input type="hidden" name="action" value="edit_field">
      <?php // Blank means "create". Set by the script when an existing field
            // is opened for editing. ?>
      <input type="hidden" name="key" id="afEditKey" value="">

      <div class="modal-header">
        <div>
          <h5 class="modal-title" id="afEditTitle"><?= $afCreating ? 'Add field' : 'Edit field' ?></h5>
          <p class="af-edit-sub mb-0" id="afEditSub"><?= $afCreating
              ? ep_h((string) (ep_application_custom_field_types()[$addType] ?? '')) . ' &mdash; new field'
              : '&nbsp;' ?></p>
        </div>
        <?php // A link when the dialog was opened by URL, so Close works with
              // no JavaScript; the script turns it back into a dismiss. ?>
        <a class="btn-close" href="application-form.php" data-bs-dismiss="modal" aria-label="Close"></a>
      </div>

      <div class="modal-body">

        <div class="af-edit-section">Basics</div>
        <div class="row g-3">
          <div class="col-md-7">
            <label class="form-label" for="afEditLabel">Field label</label>
            <input type="text" class="form-control" id="afEditLabel" name="edit_label" maxlength="150" required>
            <div class="form-text">What the applicant sees above the field.</div>
          </div>
          <div class="col-md-5">
            <label class="form-label" for="afEditKeyInput">Field name</label>
            <input type="text" class="form-control font-monospace" id="afEditKeyInput" name="edit_key" maxlength="60"
                   placeholder="<?= $afCreating ? 'from the label' : '' ?>">
            <div class="form-text" id="afEditKeyHelp"><?= $afCreating
                ? 'Leave blank to build one from the label.'
                : 'Used in exports and in the saved answer.' ?></div>
          </div>

          <div class="col-md-5">
            <label class="form-label" for="afEditType">Field type</label>
            <select class="form-select" id="afEditType" name="edit_type">
              <?php foreach ($types as $typeKey => $typeLabel): ?>
              <option value="<?= ep_h($typeKey) ?>"<?= $afCreating && $addType === $typeKey ? ' selected' : '' ?>>
                <?= ep_h($typeLabel) ?>
              </option>
              <?php endforeach; ?>
            </select>
            <div class="form-text" id="afEditTypeHelp">&nbsp;</div>
          </div>
          <div class="col-md-7">
            <label class="form-label" for="afEditPlaceholder">Placeholder</label>
            <input type="text" class="form-control" id="afEditPlaceholder" name="edit_placeholder" maxlength="150">
            <div class="form-text">Greyed-out example text inside the empty field.</div>
          </div>

          <div class="col-12" id="afEditOptionsWrap"<?= $afCreating && ep_application_field_type($addType)['options'] ? '' : ' hidden' ?>>
            <label class="form-label">Options</label>
            <?php // One input per option. The order they post in is the order
                  // they are stored in, so dragging a row to a new place is
                  // the whole of "reorder" -- there is no separate index to
                  // keep in step. Clearing a row deletes that option. ?>
            <?php // Two blank rows for a new field, so there is something to
                  // type into before any script runs. The script replaces
                  // these with the field's real options when editing. ?>
            <div class="af-opts" id="afEditOptionsList">
              <?php if ($afCreating && ep_application_field_type($addType)['options']): ?>
              <?php for ($i = 0; $i < 2; $i++): ?>
              <div class="af-opt">
                <span class="af-opt-grip" aria-hidden="true"><i class="bi bi-grip-vertical"></i></span>
                <input type="text" class="form-control form-control-sm" name="edit_options[]" maxlength="150">
              </div>
              <?php endfor; ?>
              <?php endif; ?>
            </div>
            <div class="af-opts-actions">
              <button type="button" class="btn btn-sm af-opt-add" id="afEditOptionAdd">
                <i class="bi bi-plus-lg me-1"></i>Add option
              </button>
              <span class="af-opts-count" id="afEditOptionCount"></span>
            </div>
            <div class="form-text">
              Drag a row by its handle to reorder. Clear a row to delete that option. At least two are needed.
            </div>
          </div>

          <div class="col-12">
            <label class="form-label" for="afEditHint">Help text</label>
            <input type="text" class="form-control" id="afEditHint" name="edit_hint" maxlength="255">
            <div class="form-text">Shown underneath the field, for anything the label cannot say briefly.</div>
          </div>
        </div>

        <div class="af-edit-section">Status</div>
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label" for="afEditStatus">Status</label>
            <select class="form-select" id="afEditStatus" name="edit_status">
              <option value="active">Active &mdash; shown on the form</option>
              <option value="hidden">Hidden &mdash; kept, but not shown</option>
            </select>
            <div class="form-text" id="afEditStatusHelp">A hidden field keeps every setting below.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="afEditRequirement">Requirement</label>
            <?php // A new field starts Optional. Making something mandatory is
                  // a deliberate choice, not a default an admin inherits. ?>
            <select class="form-select" id="afEditRequirement" name="edit_requirement">
              <option value="required">Required &mdash; must be filled in</option>
              <option value="optional"<?= $afCreating ? ' selected' : '' ?>>Optional &mdash; may be left blank</option>
            </select>
            <div class="form-text" id="afEditReqHelp">Enforced by the server, not just the browser.</div>
          </div>
        </div>

        <div class="af-edit-section">Validation</div>
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label" for="afEditRule">Validation rule</label>
            <select class="form-select" id="afEditRule" name="edit_rule">
              <?php foreach (ep_application_field_rules() as $ruleKey => $ruleLabel): ?>
              <option value="<?= ep_h($ruleKey) ?>"><?= ep_h($ruleLabel) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-3">
            <label class="form-label" for="afEditMin">Minimum length</label>
            <input type="number" class="form-control" id="afEditMin" name="edit_minlength" min="0" step="1" placeholder="None">
          </div>
          <div class="col-md-3">
            <label class="form-label" for="afEditMax">Maximum length</label>
            <input type="number" class="form-control" id="afEditMax" name="edit_maxlength" min="0" step="1">
            <div class="form-text" id="afEditMaxHelp">&nbsp;</div>
          </div>
          <div class="col-12">
            <label class="form-label" for="afEditPattern">Input format</label>
            <input type="text" class="form-control font-monospace" id="afEditPattern" name="edit_pattern" maxlength="255"
                   placeholder="e.g. [0-9]{5}  for a five-digit code">
            <div class="form-text">
              A regular expression the whole answer must match. Leave blank for no format check.
            </div>
          </div>
        </div>

        <div class="af-edit-section">Appearance</div>
        <div class="row g-3">
          <div class="col-md-4">
            <label class="form-label" for="afEditWidth">Width</label>
            <select class="form-select" id="afEditWidth" name="edit_width">
              <?php foreach (ep_application_field_widths() as $wKey => $wLabel): ?>
              <option value="<?= ep_h($wKey) ?>"><?= ep_h($wLabel) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="afEditDefault">Default value</label>
            <input type="text" class="form-control" id="afEditDefault" name="edit_default" maxlength="255">
            <div class="form-text">Pre-filled, and still editable by the applicant.</div>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="afEditCss">CSS class</label>
            <input type="text" class="form-control font-monospace" id="afEditCss" name="edit_css" maxlength="100">
            <div class="form-text">Added to the field wrapper.</div>
          </div>
        </div>

      </div>

      <div class="modal-footer">
        <a class="btn btn-light" href="application-form.php" data-bs-dismiss="modal">Cancel</a>
        <button type="submit" class="btn btn-primary" id="afEditSubmit"><?= $afCreating ? 'Add field' : 'Save field' ?></button>
      </div>
    </form>
  </div>
</div>
<script>
/* The field-type registry, as the page script needs it: which types take an
   option list, and which take a placeholder, length and format. Emitted from
   ep_application_field_types() so adding a type stays a one-place change. */
window.AF_TYPES = <?= json_encode(array_map(static function (array $d): array {
    return ['options' => (bool) ($d['options'] || $d['builtin'] !== ''),
            'admin_options' => (bool) $d['options'],
            'multiple' => (bool) $d['multiple'],
            'text' => (bool) $d['text']];
}, ep_application_field_types()), JSON_UNESCAPED_SLASHES) ?>;

/* Toast notification.
 *
 * cms_page_start() already renders the flash message (if any) as a
 * dismissible alert at the top of .ep-content -- that markup, and the
 * server-side logic that sets it, is shared with every other CMS page and
 * stays untouched. This only relocates that one element into a fixed toast
 * host and auto-dismisses it, so a save confirmation reads as a toast
 * instead of a banner that pushes the page down until clicked away.
 */
(function () {
  var content = document.querySelector('.ep-content');
  var flash = content && content.querySelector(':scope > .alert.alert-dismissible');
  if (!flash) return;

  var host = document.createElement('div');
  host.className = 'af-toast-host';
  host.setAttribute('role', 'status');
  host.setAttribute('aria-live', 'polite');
  document.body.appendChild(host);
  host.appendChild(flash);

  // The close button's data-bs-dismiss="alert" already fades and removes it
  // via Bootstrap's own Alert component on click; this only adds the timeout
  // for a toast that is never clicked, through that same component so both
  // paths behave identically.
  setTimeout(function () {
    if (!document.body.contains(flash)) return;
    bootstrap.Alert.getOrCreateInstance(flash).close();
  }, 5000);
})();

/* Drag-and-drop field sorting.
 *
 * Saves over AJAX so dropping a card does not reload the page and does not
 * disturb labels or states the admin may still be editing. The Move up /
 * Move down buttons remain the no-JavaScript path and keep working; this is
 * layered on top.
 *
 * The server reconciles whatever is posted against the live field list and
 * returns the order it actually stored, so the UI is corrected rather than
 * trusted if the two ever disagree.
 */
(function () {
  var list = document.getElementById('afFieldList');
  var orderInput = document.getElementById('afFieldOrder');
  var status = document.getElementById('afOrderStatus');
  var csrf = document.getElementById('afCsrf');
  if (!list || !orderInput || !csrf) return;

  document.documentElement.classList.add('js');

  var dragged = null;
  var saveTimer = null;

  function keys() {
    return Array.prototype.map.call(
      list.querySelectorAll('.af-card[data-key]'),
      function (c) { return c.getAttribute('data-key'); }
    );
  }

  function setStatus(text, state) {
    if (!status) return;
    status.textContent = text;
    status.className = 'af-order-status' + (state ? ' is-' + state : '');
  }

  function clearMarkers() {
    Array.prototype.forEach.call(
      list.querySelectorAll('.af-drop-above, .af-drop-below'),
      function (c) { c.classList.remove('af-drop-above', 'af-drop-below'); }
    );
  }

  function save() {
    var order = keys();
    orderInput.value = order.join(',');
    setStatus('Saving order…', 'saving');

    (window.afApi ? window.afApi('reorder', { field_order: order.join(',') })
                  : Promise.resolve({ ok: false, message: 'Could not save the order.' }))
      .then(function (d) {
        if (!d || !d.ok) return Promise.reject(d && d.message);
        // Trust the server's answer over the DOM.
        if (d.order && d.order.join(',') !== order.join(',')) {
          d.order.forEach(function (k) {
            var card = list.querySelector('.af-card[data-key="' + k + '"]');
            if (card) list.appendChild(card);
          });
          orderInput.value = d.order.join(',');
        }
        setStatus('Order saved', 'saved');
        if (window.afToast) window.afToast(d.message || 'Field order saved.', 'success');
        setTimeout(function () { setStatus('Drag a field by its handle to reorder', ''); }, 2500);
      })
      .catch(function (msg) {
        // Never claim success we did not get. The hidden input still carries
        // the new order, so pressing Save will persist it the normal way.
        setStatus('Could not save the order — press Save to apply it', 'error');
        if (window.afToast) window.afToast(msg || 'Could not save the field order. Press Save Changes to apply it.', 'error');
      });
  }

  function queueSave() {
    clearTimeout(saveTimer);
    saveTimer = setTimeout(save, 250);
  }

  list.addEventListener('dragstart', function (e) {
    var card = e.target.closest('.af-card');
    if (!card) return;
    dragged = card;
    card.classList.add('af-dragging');
    e.dataTransfer.effectAllowed = 'move';
    try { e.dataTransfer.setData('text/plain', card.getAttribute('data-key')); } catch (_) {}
  });

  list.addEventListener('dragover', function (e) {
    if (!dragged) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';
    var over = e.target.closest('.af-card');
    if (!over || over === dragged) return;
    var box = over.getBoundingClientRect();
    var below = (e.clientY - box.top) > box.height / 2;
    clearMarkers();
    over.classList.add(below ? 'af-drop-below' : 'af-drop-above');
    list.insertBefore(dragged, below ? over.nextSibling : over);
  });

  list.addEventListener('drop', function (e) { e.preventDefault(); });

  list.addEventListener('dragend', function () {
    if (dragged) dragged.classList.remove('af-dragging');
    clearMarkers();
    dragged = null;
    queueSave();
  });

  setStatus('Drag a field by its handle to reorder', '');
})();

// --- Add-field form: show the options box only when the type needs one ----
(function () {
  var sel = document.querySelector('select[name="new_type"]');
  var wrap = document.getElementById('afNewOptionsWrap');
  if (!sel || !wrap) return;
  var TYPES = window.AF_TYPES || {};
  function sync() {
    var meta = TYPES[sel.value] || {};
    wrap.hidden = !meta.admin_options;
  }
  sel.addEventListener('change', sync);
  sync();
})();

// --- Hidden state feedback ----------------------------------------------
// Purely presentational: it mutes the card the moment Hidden is picked, so the
// admin sees the field leave the form before pressing Save. The value itself is
// posted with the form like every other setting on this page.
(function () {
  var list = document.getElementById('afFieldList');
  if (!list) return;
  list.addEventListener('change', function (e) {
    var radio = e.target;
    if (!radio.name || radio.name.indexOf('field[') !== 0) return;
    var card = radio.closest('.af-card');
    if (card) card.classList.toggle('af-off', radio.value === 'hidden');
  });
})();

// --- Edit field dialog ----------------------------------------------------
// Fills the single dialog from the clicked card's data-edit payload, and
// adapts it to the field: a built-in field cannot be renamed or retyped
// (its key is a real database column), a dropdown gets its options box, and
// a field that has to stay on the form cannot be set to Hidden.
(function () {
  var modalEl = document.getElementById('afEditModal');
  var list = document.getElementById('afFieldList');
  if (!modalEl || !list || !window.bootstrap) return;

  var modal = new bootstrap.Modal(modalEl);
  var el = function (id) { return document.getElementById(id); };
  var TYPES = window.AF_TYPES || {};

  function syncType() {
    var type = el('afEditType').value;
    var meta = TYPES[type] || { text: true, options: false, admin_options: false };
    var typed = !!meta.text;

    // Only types whose list the admin supplies get the options box. Country
    // brings its own list, so there is nothing to type in.
    el('afEditOptionsWrap').hidden = !meta.admin_options;

    // Length, format and placeholder mean nothing on a file upload,
    // a checkbox or a dropdown, so they are put out of reach rather than
    // silently ignored after saving.
    ['afEditPlaceholder', 'afEditMin', 'afEditMax', 'afEditPattern'].forEach(function (id) {
      var n = el(id);
      n.disabled = !typed;
      n.closest('.col-md-3, .col-md-7, .col-12').classList.toggle('af-edit-na', !typed);
    });
  }

  list.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-edit-field]');
    if (!btn) return;
    var card = btn.closest('.af-card');
    if (!card) return;

    var d;
    try { d = JSON.parse(card.getAttribute('data-edit') || '{}'); }
    catch (_) { return; }

    el('afEditKey').value = d.key || '';
    el('afEditLabel').value = d.label || '';
    el('afEditHint').value = d.hint || '';
    el('afEditKeyInput').value = d.key || '';
    // A built-in field can have a type the custom-field list does not offer
    // (a file upload, for one). Show it rather than leaving the box blank.
    var typeSel = el('afEditType');
    if (!typeSel.querySelector('option[value="' + (d.type || 'text') + '"]')) {
      var opt = document.createElement('option');
      opt.value = d.type;
      opt.textContent = d.type.charAt(0).toUpperCase() + d.type.slice(1);
      typeSel.appendChild(opt);
    }
    typeSel.value = d.type || 'text';
    if (window.afSetOptions) {
      window.afSetOptions(d.options || []);
    }
    el('afEditPlaceholder').value = d.placeholder || '';
    el('afEditDefault').value = d['default'] || '';
    el('afEditCss').value = d.css || '';
    el('afEditWidth').value = d.width || 'half';
    el('afEditRule').value = d.rule || '';
    el('afEditMin').value = d.minlength || '';
    el('afEditMax').value = d.maxlength || '';
    el('afEditPattern').value = d.pattern || '';
    el('afEditStatus').value = d.status || 'active';
    el('afEditRequirement').value = d.requirement || 'optional';

    el('afEditTitle').textContent = 'Edit ' + (d.label || 'field');
    el('afEditSub').textContent = d.core
      ? 'Built-in field'
      : 'Custom field';

    // A built-in field's key and type are the database column it writes to.
    el('afEditKeyInput').readOnly = !!d.core;
    el('afEditType').disabled = !!d.core;
    el('afEditKeyHelp').textContent = d.core
      ? 'Built-in fields cannot be renamed — this is a database column.'
      : 'Letters, numbers, dashes and underscores. Answers already collected move with it.';
    el('afEditTypeHelp').textContent = d.core
      ? 'Built-in fields keep their type.'
      : '';

    // Guards, shown rather than only enforced after the fact.
    var statusSel = el('afEditStatus');
    statusSel.querySelector('option[value="hidden"]').disabled = !!d.lockHidden;
    el('afEditStatusHelp').textContent = d.lockHidden
      ? 'This field has to stay on the form.'
      : 'A hidden field keeps every setting below.';

    var reqSel = el('afEditRequirement');
    reqSel.querySelector('option[value="optional"]').disabled = !!d.lockOptional;
    el('afEditReqHelp').textContent = d.lockOptional
      ? 'This field cannot be optional.'
      : 'Enforced by the server, not just the browser.';

    // What "default" means depends on the field: one of the options for a
    // dropdown or radio, possibly several for checkboxes.
    var meta = TYPES[d.type] || {};
    var defHelp = el('afEditDefault').parentNode.querySelector('.form-text');
    if (defHelp) {
      defHelp.textContent = meta && meta.options
        ? (meta.multiple
            ? 'Options to tick by default, separated by commas.'
            : 'Which option is selected to begin with.')
        : 'Pre-filled, and still editable by the applicant.';
    }

    el('afEditSubmit').textContent = 'Save field';
    el('afEditMax').max = d.ceiling || '';
    el('afEditMaxHelp').textContent = d.ceiling
      ? 'Up to ' + d.ceiling + ' — the most this field can store.'
      : '';

    syncType();
    modal.show();
  });

  el('afEditType').addEventListener('change', syncType);

  // Shared with the Add Field script, which opens this dialog for a field
  // that does not exist yet.
  window.afSyncType = syncType;

  // A disabled input posts nothing, which for a built-in field would read as
  // "clear the type". Re-enable it just long enough for the submit.
  modalEl.querySelector('.af-edit-form').addEventListener('submit', function () {
    el('afEditType').disabled = false;
  });
})();

// --- Dropdown / radio / checkbox options ---------------------------------
// One input per option. Add, edit, delete and reorder all work on the same
// list of rows, and the list posts in DOM order -- so the order shown here is
// the order the public form renders, with no separate index to keep in step.
(function () {
  var list = document.getElementById('afEditOptionsList');
  var addBtn = document.getElementById('afEditOptionAdd');
  var count = document.getElementById('afEditOptionCount');
  if (!list || !addBtn) return;

  var dragged = null;

  function row(value) {
    var el = document.createElement('div');
    el.className = 'af-opt';
    el.draggable = true;
    el.innerHTML =
      '<span class="af-opt-grip" title="Drag to reorder" aria-hidden="true">' +
        '<i class="bi bi-grip-vertical"></i></span>' +
      '<input type="text" class="form-control form-control-sm" name="edit_options[]" maxlength="150">' +
      '<span class="af-opt-move">' +
        '<button type="button" class="af-opt-btn" data-move="up" aria-label="Move option up">&#9650;</button>' +
        '<button type="button" class="af-opt-btn" data-move="down" aria-label="Move option down">&#9660;</button>' +
      '</span>' +
      '<button type="button" class="af-opt-btn af-opt-del" data-del aria-label="Delete this option">' +
        '<i class="bi bi-x-lg"></i></button>';
    el.querySelector('input').value = value || '';
    return el;
  }

  function refresh() {
    var filled = 0;
    list.querySelectorAll('input').forEach(function (i) {
      if (i.value.trim() !== '') filled++;
    });
    count.textContent = filled + (filled === 1 ? ' option' : ' options');
    count.classList.toggle('af-opts-short', filled < 2);
  }

  // Called when the dialog opens, with whatever the field already has.
  window.afSetOptions = function (values) {
    list.innerHTML = '';
    (values || []).forEach(function (v) { list.appendChild(row(v)); });
    // One spare row, so adding an option needs no extra click -- and so the
    // list is usable if the Add button's script never ran.
    list.appendChild(row(''));
    refresh();
  };

  addBtn.addEventListener('click', function () {
    var el = row('');
    list.appendChild(el);
    el.querySelector('input').focus();
    refresh();
  });

  list.addEventListener('click', function (e) {
    var del = e.target.closest('[data-del]');
    if (del) {
      var r = del.closest('.af-opt');
      // Never leave the list with nothing to type into.
      var hadText = r.querySelector('input').value.trim() !== '';
      if (list.querySelectorAll('.af-opt').length > 1) {
        r.remove();
      } else {
        r.querySelector('input').value = '';
      }
      refresh();
      if (hadText) changed();
      return;
    }

    var move = e.target.closest('[data-move]');
    if (move) {
      var cur = move.closest('.af-opt');
      if (move.dataset.move === 'up' && cur.previousElementSibling) {
        list.insertBefore(cur, cur.previousElementSibling);
      } else if (move.dataset.move === 'down' && cur.nextElementSibling) {
        list.insertBefore(cur.nextElementSibling, cur);
      }
      cur.querySelector('input').focus();
      changed();
    }
  });

  list.addEventListener('input', refresh);

  // Tell the page an option was added, edited, deleted or moved, so a field
  // that already exists saves it straight away (see afOptionsChanged). Also
  // keeps one empty row at the end, so the next option can just be typed.
  function values() {
    return Array.prototype.map.call(list.querySelectorAll('.af-opt input'), function (i) { return i.value; });
  }
  function changed() {
    var inputs = list.querySelectorAll('.af-opt input');
    if (!inputs.length || inputs[inputs.length - 1].value.trim() !== '') {
      list.appendChild(row(''));
      refresh();
    }
    if (window.afOptionsChanged) window.afOptionsChanged(values());
  }
  list.addEventListener('change', function (e) {
    if (e.target.matches('.af-opt input')) changed();
  });

  list.addEventListener('dragstart', function (e) {
    var r = e.target.closest('.af-opt');
    if (!r) return;
    dragged = r;
    r.classList.add('af-opt-dragging');
    e.dataTransfer.effectAllowed = 'move';
    try { e.dataTransfer.setData('text/plain', ''); } catch (_) {}
  });

  list.addEventListener('dragover', function (e) {
    if (!dragged) return;
    e.preventDefault();
    var over = e.target.closest('.af-opt');
    if (!over || over === dragged) return;
    var box = over.getBoundingClientRect();
    var below = (e.clientY - box.top) > box.height / 2;
    list.insertBefore(dragged, below ? over.nextSibling : over);
  });

  list.addEventListener('drop', function (e) { e.preventDefault(); });

  list.addEventListener('dragend', function () {
    if (!dragged) return;
    dragged.classList.remove('af-opt-dragging');
    dragged = null;
    changed();
  });
})();

// --- Add Field ------------------------------------------------------------
// Two steps sharing the dialogs the page already has: pick a type, then
// configure the field in the same dialog used for editing, so a new field is
// set up with every setting an existing one has.
//
// Both steps are plain links, so the flow works with no JavaScript: the page
// reloads with ?add=1 or ?add=1&type=... and the server renders the matching
// dialog already open. What follows just skips those round trips.
(function () {
  var typeEl = document.getElementById('afTypeModal');
  var editEl = document.getElementById('afEditModal');
  if (!typeEl || !editEl || !window.bootstrap) return;

  var el = function (id) { return document.getElementById(id); };

  // A dialog the server opened for the no-script path has no Bootstrap
  // instance and no working backdrop. Hand it over before doing anything
  // else, so Escape, the close button and the focus trap all behave.
  ['afTypeModal', 'afEditModal'].forEach(function (id) {
    var m = el(id);
    if (!m || !m.classList.contains('af-modal-open')) return;
    m.classList.remove('af-modal-open', 'show');
    m.classList.add('fade');
    m.style.display = '';
    bootstrap.Modal.getOrCreateInstance(m).show();
  });
  var stale = document.querySelector('.af-backdrop');
  if (stale) stale.remove();

  var typeModal = bootstrap.Modal.getOrCreateInstance(typeEl);
  var editModal = bootstrap.Modal.getOrCreateInstance(editEl);

  // Close should not navigate once the script is running -- the dialog is
  // dismissed in place, leaving the builder as it was.
  document.querySelectorAll('[data-bs-dismiss="modal"]').forEach(function (a) {
    if (a.tagName === 'A') {
      a.addEventListener('click', function (e) { e.preventDefault(); });
    }
  });

  document.querySelectorAll('[data-add-field]').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      e.preventDefault();
      typeModal.show();
    });
  });

  typeEl.addEventListener('click', function (e) {
    var tile = e.target.closest('[data-pick-type]');
    if (!tile) return;
    e.preventDefault();
    typeModal.hide();
    openForNewField(tile.getAttribute('data-pick-type'));
  });

  function openForNewField(type) {
    var TYPES = window.AF_TYPES || {};
    var meta = TYPES[type] || {};

    el('afEditKey').value = '';          // blank key = create
    el('afEditLabel').value = '';
    el('afEditHint').value = '';
    el('afEditKeyInput').value = '';
    el('afEditKeyInput').readOnly = false;
    el('afEditPlaceholder').value = '';
    el('afEditDefault').value = '';
    el('afEditCss').value = '';
    el('afEditWidth').value = 'half';
    el('afEditRule').value = '';
    el('afEditMin').value = '';
    el('afEditMax').value = '';
    el('afEditPattern').value = '';
    el('afEditStatus').value = 'active';
    el('afEditRequirement').value = 'optional';

    var typeSel = el('afEditType');
    typeSel.disabled = false;
    typeSel.value = type;

    // Nothing is locked on a field that does not exist yet.
    typeSel.querySelectorAll('option').forEach(function (o) { o.disabled = false; });
    el('afEditStatus').querySelector('option[value="hidden"]').disabled = false;
    el('afEditRequirement').querySelector('option[value="optional"]').disabled = false;

    el('afEditTitle').textContent = 'Add field';
    el('afEditSub').textContent = (meta.label || tileLabel(type)) + ' — new field';
    el('afEditKeyHelp').textContent = 'Leave blank to build one from the label.';
    el('afEditTypeHelp').textContent = '';
    el('afEditStatusHelp').textContent = 'A hidden field keeps every setting below.';
    el('afEditReqHelp').textContent = 'Enforced by the server, not just the browser.';
    el('afEditMaxHelp').textContent = '';
    el('afEditSubmit').textContent = 'Add field';

    if (window.afSetOptions) window.afSetOptions([]);

    if (window.afSyncType) window.afSyncType();
    editModal.show();
    setTimeout(function () { el('afEditLabel').focus(); }, 250);
  }

  function tileLabel(type) {
    var tile = typeEl.querySelector('[data-pick-type="' + type + '"] span');
    return tile ? tile.textContent.trim() : 'New field';
  }

  // Suggest a field name from the label, until the admin types their own.
  var keyInput = el('afEditKeyInput');
  var keyTouched = false;
  keyInput.addEventListener('input', function () { keyTouched = true; });
  el('afEditLabel').addEventListener('input', function () {
    if (keyTouched || el('afEditKey').value !== '' || keyInput.readOnly) return;
    keyInput.value = this.value.toLowerCase()
      .replace(/[^a-z0-9_-]+/g, '_')
      .replace(/_{2,}/g, '_')
      .replace(/^[_-]+|[_-]+$/g, '')
      .slice(0, 60);
  });
  editEl.addEventListener('show.bs.modal', function () { keyTouched = false; });
})();

// --- Preview Form ----------------------------------------------------------
// Opens the saved form in a dialog, in a frame, at desktop, tablet or phone
// width. The frame is loaded fresh every time it opens, so a save made a
// moment ago is always what shows. The preview reflects the SAVED
// configuration, so if this page has unsaved edits the dialog says so rather
// than letting the admin think they are looking at them.
(function () {
  var modalEl = document.getElementById('afPreviewModal');
  var frame = document.getElementById('afPreviewFrame');
  if (!modalEl || !frame || !window.bootstrap) return;

  var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
  var unsaved = document.getElementById('afPreviewUnsaved');
  var builder = document.getElementById('afFieldList');
  var builderForm = builder ? builder.closest('form') : null;
  var dirty = false;

  // Label, hint, requirement and order edits all live in the builder form
  // and only reach the database on Save. The dialogs (Edit, Add Field) save
  // on their own, so they are deliberately not counted here.
  if (builderForm) {
    builderForm.addEventListener('input', function () { dirty = true; });
    builderForm.addEventListener('change', function () { dirty = true; });
    builderForm.addEventListener('submit', function () { dirty = false; });
    document.addEventListener('af:saved', function () { dirty = false; });
  }

  document.querySelectorAll('[data-preview-form]').forEach(function (a) {
    a.addEventListener('click', function (e) {
      e.preventDefault();
      if (unsaved) unsaved.hidden = !dirty;
      frame.src = 'application-form-preview.php?embed=1&t=' + Date.now();
      modal.show();
    });
  });

  modalEl.querySelectorAll('[data-preview-width]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      modalEl.querySelectorAll('[data-preview-width]').forEach(function (b) {
        b.classList.toggle('is-on', b === btn);
      });
      frame.style.maxWidth = btn.getAttribute('data-preview-width');
    });
  });

  // Unload the frame on close, so it is not left running in the background.
  modalEl.addEventListener('hidden.bs.modal', function () {
    frame.src = 'about:blank';
  });
})();

// --- Unsaved changes ------------------------------------------------------
// Required/Optional/Hidden saves the moment it changes, and a label or hint
// saves when the admin leaves the box (see "Saving without reloading"). What
// is left to protect is typing that has not been saved yet. Three things stop
// it being lost:
//
//  1. a bar appears as soon as anything is edited, with Save Changes on it;
//  2. leaving the page with edits pending asks first;
//  3. every other action on the page that saves -- the Edit and Add Field
//     dialog, Restore and Forget on deleted fields -- carries the pending
//     edits with it, and the server saves them before acting. So opening a
//     field, changing it and saving never throws away what was typed on the
//     cards in the meantime.
//
// Restoring an old version is the exception: it replaces the whole form by
// design, so it says that pending edits will be discarded.
(function () {
  var form = document.getElementById('afBuilderForm');
  var bar = document.getElementById('afUnsavedBar');
  if (!form) return;

  var dirty = false;
  var submitting = false;

  function setDirty(on) {
    dirty = on;
    if (bar) bar.hidden = !on;
    document.body.classList.toggle('af-has-unsaved', on);
  }

  // Only the admin's own typing counts. The drag-and-drop order is saved
  // straight away and updates its hidden input from script, which does not
  // fire these events.
  form.addEventListener('input', function (e) {
    if (e.target.matches('.af-label-input, .af-hint-input')) setDirty(true);
  });
  // Saved -- by leaving a box, a dialog or any other action on the page. A
  // form sent with fetch() also never leaves the page, so the leave-page
  // warning has to come back on for whatever is typed next.
  document.addEventListener('af:saved', function () {
    submitting = false;
    if (!window.afHasPendingText || !window.afHasPendingText()) setDirty(false);
  });

  // Bubble phase: only once every onsubmit confirm has had its say. A
  // cancelled confirm leaves the page as it was, warning included.
  document.addEventListener('submit', function (e) {
    if (!e.defaultPrevented) submitting = true;
  });

  document.addEventListener('submit', function (e) {
    var target = e.target;
    if (target === form || !dirty || !target.hasAttribute('data-carry-edits')) return;

    // Copy the builder's current values into the form being sent. Checked
    // radios only; text and hidden inputs as they stand.
    target.querySelectorAll('[data-carried]').forEach(function (n) { n.remove(); });
    form.querySelectorAll('input[name]').forEach(function (src) {
      var name = src.name;
      if (name === '_csrf' || name === 'action' || name === 'duplicate_key' || name === 'delete_key') return;
      if ((src.type === 'radio' || src.type === 'checkbox') && !src.checked) return;
      if (src.type === 'submit' || src.type === 'button') return;
      var copy = document.createElement('input');
      copy.type = 'hidden';
      copy.name = name;
      copy.value = src.value;
      copy.setAttribute('data-carried', '');
      target.appendChild(copy);
    });
  }, true);

  window.addEventListener('beforeunload', function (e) {
    if (!dirty || submitting) return;
    e.preventDefault();
    e.returnValue = '';
  });

  document.querySelectorAll('[data-discard]').forEach(function (a) {
    a.addEventListener('click', function (e) {
      if (!confirm('Discard the changes you have not saved?')) {
        e.preventDefault();
        return;
      }
      submitting = true;   // no second "leave page?" prompt
    });
  });

  // Restoring a version replaces everything, so say what happens to edits
  // that are still pending.
  // Delegated rather than bound per form: the history is swapped in fresh
  // after every save, which would drop listeners attached to its old nodes.
  document.addEventListener('submit', function (e) {
    if (e.target.closest('.af-history') && dirty
        && !confirm('You also have unsaved changes on this page. Restoring a version discards them. Continue?')) {
      e.preventDefault();
    }
  });

  document.addEventListener('click', function (e) {
    var toggle = e.target.closest('[data-history-toggle]');
    if (!toggle) return;
    document.querySelector('.af-history').classList.add('show-all');
    toggle.remove();
  });
})();

/* --- Saving without reloading ---------------------------------------------
 *
 * Small edits go to application-form-api.php as they happen:
 *   Required / Optional / Hidden   the moment a card's status changes
 *   label and hint                 when the admin leaves the box
 *   options                        each add, edit, delete or reorder in the
 *                                  Edit dialog, for a field that exists
 *   order                          after a drag (see the sorting script)
 *
 * Everything else -- the Edit / Add Field dialog, Duplicate, Delete,
 * Restore, Forget, Reset and restoring a version -- is still the page's own
 * form, sent with fetch() instead of navigating. The server answers those
 * with the same message it would have flashed.
 *
 * After anything that changes more than one control, only the parts of the
 * page that show the configuration are fetched again and swapped in (the
 * field cards, the deleted-fields panel, the history and "Last saved"), so
 * each card's badges, locks and Edit data always match what is stored.
 *
 * Nothing here is required: without JavaScript every control still posts
 * the page and reloads it, exactly as before.
 */
(function () {
  var list = document.getElementById('afFieldList');
  var builder = document.getElementById('afBuilderForm');
  var csrfInput = document.getElementById('afCsrf');
  if (!list || !builder || !csrfInput || !window.fetch) return;

  // --- Toasts, sharing the host the page-load flash message uses ----------
  function host() {
    var h = document.querySelector('.af-toast-host');
    if (!h) {
      h = document.createElement('div');
      h.className = 'af-toast-host';
      h.setAttribute('role', 'status');
      h.setAttribute('aria-live', 'polite');
      document.body.appendChild(h);
    }
    return h;
  }
  var ICON = { success: 'check-circle', error: 'exclamation-triangle', warning: 'exclamation-circle', info: 'info-circle' };
  var CLS = { success: 'success', error: 'danger', warning: 'warning', info: 'info' };
  window.afToast = function (message, type) {
    type = CLS[type] ? type : 'info';
    var a = document.createElement('div');
    a.className = 'alert alert-' + CLS[type] + ' alert-dismissible fade show border-0 shadow-sm';
    a.setAttribute('role', type === 'error' ? 'alert' : 'status');
    var i = document.createElement('i');
    i.className = 'bi bi-' + ICON[type] + ' me-2';
    a.appendChild(i);
    a.appendChild(document.createTextNode(message));
    var x = document.createElement('button');
    x.type = 'button'; x.className = 'btn-close'; x.setAttribute('data-bs-dismiss', 'alert');
    x.setAttribute('aria-label', 'Close');
    a.appendChild(x);
    var h = host();
    h.appendChild(a);
    // Keep the corner tidy: at most three at a time.
    while (h.children.length > 3) h.removeChild(h.firstChild);
    // Errors stay until they are read; everything else fades on its own.
    if (type !== 'error') {
      setTimeout(function () {
        if (!document.body.contains(a)) return;
        if (window.bootstrap) bootstrap.Alert.getOrCreateInstance(a).close(); else a.remove();
      }, 4000);
    }
  };

  // --- The JSON endpoint --------------------------------------------------
  window.afApi = function (action, data) {
    var body = new URLSearchParams();
    body.set('_csrf', csrfInput.value);
    body.set('action', action);
    Object.keys(data || {}).forEach(function (k) {
      var v = data[k];
      if (Array.isArray(v)) v.forEach(function (x) { body.append(k + '[]', x); });
      else body.set(k, v);
    });
    return fetch('application-form-api.php', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString()
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, message: 'The server sent an unexpected reply (' + r.status + ').' }; });
    }).catch(function () {
      return { ok: false, message: 'Could not reach the server. Check your connection and try again.' };
    });
  };

  // --- Swap in the parts of the page that show the configuration ----------
  var refreshing = null;
  window.afRefresh = function () {
    if (refreshing) return refreshing;
    refreshing = fetch('application-form.php', { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.text(); })
      .then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var newList = doc.getElementById('afFieldList');
        if (!newList) return;
        list.innerHTML = newList.innerHTML;

        var order = doc.getElementById('afFieldOrder');
        if (order) document.getElementById('afFieldOrder').value = order.value;
        var nc = doc.getElementById('afCsrf');
        if (nc) csrfInput.value = nc.value;

        var title = document.querySelector('.af-fields-title');
        var newTitle = doc.querySelector('.af-fields-title');
        if (title && newTitle) title.innerHTML = newTitle.innerHTML;

        var hist = document.getElementById('history');
        var newHist = doc.getElementById('history');
        if (hist && newHist) hist.innerHTML = newHist.innerHTML;

        var del = document.getElementById('afDeleted');
        var newDel = doc.getElementById('afDeleted');
        if (del && newDel) del.innerHTML = newDel.innerHTML;
        else if (del && !newDel) del.remove();
        else if (!del && newDel && hist) hist.parentNode.insertBefore(document.importNode(newDel, true), hist);

        document.dispatchEvent(new CustomEvent('af:refreshed'));
      })
      .catch(function () {
        window.afToast('Saved, but the page could not refresh itself. Reload it to see the latest.', 'warning');
      })
      .finally(function () { refreshing = null; });
    return refreshing;
  };

  // --- Required / Optional / Hidden -----------------------------------------
  // Each card carries the state that is stored (data-saved-state, written by
  // the server), so a refused change can always be put back -- whether the
  // radio was clicked, reached by keyboard or changed any other way.

  list.addEventListener('change', function (e) {
    var radio = e.target.closest('input[type="radio"][name^="field["]');
    if (!radio) return;
    var card = radio.closest('.af-card');
    var key = card.getAttribute('data-key');
    var before = card.getAttribute('data-saved-state') || '';
    card.classList.add('af-saving');

    window.afApi('state', { key: key, state: radio.value }).then(function (d) {
      card.classList.remove('af-saving');
      if (d.ok) {
        card.setAttribute('data-saved-state', d.state || radio.value);
        window.afToast(d.message, 'success');
        window.afRefresh();   // badges, locks on the other contact field, Edit data
      } else {
        window.afToast(d.message, 'error');
        var back = before && card.querySelector('input[type="radio"][value="' + before + '"][name^="field["]');
        if (back) back.checked = true;
        card.classList.toggle('af-off', before === 'hidden');
      }
    });
  });

  // --- Label and hint, saved when the admin leaves the box ------------------
  var pending = {};
  list.addEventListener('focusin', function (e) {
    var input = e.target.closest('.af-label-input, .af-hint-input');
    if (input && !input.hasAttribute('data-saved')) input.setAttribute('data-saved', input.value);
  });
  list.addEventListener('change', function (e) {
    var input = e.target.closest('.af-label-input, .af-hint-input');
    if (!input) return;
    var card = input.closest('.af-card');
    var key = card.getAttribute('data-key');
    var labelIn = card.querySelector('.af-label-input');
    var hintIn = card.querySelector('.af-hint-input');
    pending[key] = true;
    card.classList.add('af-saving');

    window.afApi('text', { key: key, label: labelIn.value, hint: hintIn.value }).then(function (d) {
      card.classList.remove('af-saving');
      delete pending[key];
      if (d.ok) {
        labelIn.value = d.label; hintIn.value = d.hint;
        labelIn.setAttribute('data-saved', d.label);
        hintIn.setAttribute('data-saved', d.hint);
        window.afToast(d.message, 'success');
        document.dispatchEvent(new CustomEvent('af:saved'));
        window.afRefresh();
      } else {
        window.afToast(d.message, 'error');
        labelIn.value = labelIn.getAttribute('data-saved') || labelIn.value;
        hintIn.value = hintIn.getAttribute('data-saved') || '';
      }
    });
  });
  window.afHasPendingText = function () { return Object.keys(pending).length > 0; };

  // --- Options, in the Edit dialog, for a field that already exists --------
  // afOptionsChanged() is called by the options editor after each add, edit,
  // delete or reorder. A field being created has no row yet, so its options
  // are saved with it when the dialog is submitted.
  window.afOptionsChanged = function (values) {
    var key = (document.getElementById('afEditKey') || {}).value || '';
    if (!key) return;
    var clean = values.filter(function (v) { return v.trim() !== ''; });
    window.afApi('options', { key: key, options: clean }).then(function (d) {
      if (d.ok) {
        window.afToast(d.message, 'success');
        window.afRefresh();
      } else {
        window.afToast(d.message, 'error');
        if (d.options && window.afSetOptions) window.afSetOptions(d.options);
      }
    });
  };

  // --- Every other form on the page, sent with fetch() ----------------------
  // Bubble phase on document: inline confirms and the step that copies
  // pending card edits into the form have both run by now.
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (e.defaultPrevented || !form.matches('.af-wrap form, #afEditModal form, #afTypeModal form')) return;
    if ((form.getAttribute('method') || '').toLowerCase() !== 'post') return;
    e.preventDefault();

    var data = new FormData(form);
    var btn = e.submitter;
    if (btn && btn.name) data.append(btn.name, btn.value);
    if (btn) btn.disabled = true;

    fetch('application-form.php', {
      method: 'POST', credentials: 'same-origin', body: data,
      headers: { 'X-AF-Ajax': '1' }
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, type: 'error', message: 'The server sent an unexpected reply (' + r.status + ').' }; });
    }).catch(function () {
      return { ok: false, type: 'error', message: 'Could not reach the server. Check your connection and try again.' };
    }).then(function (d) {
      if (btn) btn.disabled = false;
      window.afToast(d.message, d.type || (d.ok ? 'success' : 'error'));
      if (!d.ok) return;

      // A dialog that saved closes; the page shows the result.
      ['afEditModal', 'afTypeModal'].forEach(function (id) {
        var m = document.getElementById(id);
        if (m && m.classList.contains('show') && window.bootstrap) bootstrap.Modal.getOrCreateInstance(m).hide();
      });
      document.dispatchEvent(new CustomEvent('af:saved'));
      window.afRefresh();
    });
  });
})();
</script>
