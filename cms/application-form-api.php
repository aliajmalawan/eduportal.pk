<?php
/**
 * Admin — Application Form builder, JSON endpoint.
 *
 * The small, frequent edits on cms/application-form.php are sent here with
 * fetch() so they save without reloading the page:
 *
 *   state    Required / Optional / Hidden from a field card
 *   text     a field's label and hint, typed on its card
 *   options  a dropdown / radio / checkbox field's option list
 *   reorder  the order of the fields, after a drag or a move
 *
 * Every response is {ok: bool, message: string, ...}. A refused change comes
 * back with ok false and the reason, and the page puts the control back as
 * it was, so what the admin sees is always what is stored.
 *
 * The same rules as the full-page handlers apply -- consent cannot be hidden
 * or made optional, and one contact field (Email or WhatsApp) always stays on
 * the form and required -- and every change is recorded in the version
 * history exactly like one made through the page.
 */
require_once __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

/** Send the JSON answer and stop. */
function af_api_reply(bool $ok, string $message, array $extra = [], int $status = 200): void
{
    http_response_code($ok ? 200 : $status);
    echo json_encode(['ok' => $ok, 'message' => $message] + $extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    af_api_reply(false, 'Use POST.', [], 405);
}
if (!cms_is_logged_in()) {
    af_api_reply(false, 'Your session has ended. Please sign in again.', [], 401);
}
if (!cms_can('applications.manage')) {
    af_api_reply(false, 'You do not have permission to change the application form.', [], 403);
}
if (!cms_verify_csrf($_POST['_csrf'] ?? null)) {
    // 403, not the non-standard 419: Apache turns a status it does not know
    // into a 500, which would read as a server fault rather than a stale page.
    af_api_reply(false, 'This page has expired. Reload it and try again.', ['expired' => true], 403);
}

$action = (string) ($_POST['action'] ?? '');
$key = trim((string) ($_POST['key'] ?? ''));
$defs = ep_application_field_defs();

// Record the change in the version history when the request ends, like the
// page does. Identical snapshots (a refused change) are not stored.
$afUser = cms_user();
if (!ep_application_versions()) {
    ep_application_record_version('Configuration before version history began', null);
}
$afVersionLabel = 'Saved changes';
register_shutdown_function(static function () use (&$afVersionLabel, $afUser): void {
    ep_application_record_version($afVersionLabel, $afUser);
});

if ($action !== 'reorder' && !isset($defs[$key])) {
    af_api_reply(false, 'That field could not be found. Reload the page to see the current form.', [], 404);
}
$label = $action !== 'reorder' ? (string) $defs[$key]['label'] : '';

switch ($action) {

    // --- Required / Optional / Hidden --------------------------------------
    case 'state': {
        $state = (string) ($_POST['state'] ?? '');
        if (!in_array($state, ['required', 'optional', 'hidden'], true)) {
            af_api_reply(false, 'Unknown status.', [], 422);
        }

        $active = ep_application_field_active_map();
        $fields = ep_application_fields();

        // What the form would look like after this change.
        $nextActive = $active;
        $nextReq = $fields;
        if ($state === 'hidden') {
            $nextActive[$key] = false;
        } else {
            $nextActive[$key] = true;
            $nextReq[$key] = $state;
        }

        if ($key === 'consent' && $state !== 'required') {
            af_api_reply(false, 'Consent is a legal record: it is always on the form and always required.', [], 422);
        }
        if (($defs[$key]['lock'] ?? null) === 'no-optional' && $state === 'optional') {
            af_api_reply(false, $label . ' cannot be optional.', [], 422);
        }
        $contactOk = static function (string $k) use ($nextActive, $nextReq): bool {
            return !empty($nextActive[$k]) && ($nextReq[$k] ?? '') === 'required';
        };
        if (in_array($key, ['email', 'whatsapp'], true) && !$contactOk('email') && !$contactOk('whatsapp')) {
            af_api_reply(false, 'HR must be able to contact every applicant, so Email or WhatsApp has to stay on the form and required.', [], 422);
        }

        if ($state === 'hidden') {
            // The requirement stays on file, so un-hiding restores it.
            ep_application_field_update($key, ['status' => 'Hidden']);
            $afVersionLabel = 'Hid "' . $label . '"';
            $message = 'Field disabled. "' . $label . '" is hidden from the public form.';
        } else {
            ep_application_field_update($key, [
                'status' => 'Active',
                'is_required' => $state === 'required' ? 1 : 0,
            ]);
            $wasHidden = empty($active[$key]);
            $afVersionLabel = ($wasHidden ? 'Showed "' : 'Made "') . $label . '" ' . $state;
            $message = $wasHidden
                ? 'Field enabled. "' . $label . '" is back on the form as ' . ucfirst($state) . '.'
                : '"' . $label . '" is now ' . $state . '.';
        }

        af_api_reply(true, $message, [
            'key' => $key,
            'state' => ep_application_field_active($key) ? ep_application_field_state($key) : 'hidden',
        ]);
    }

    // --- Label and hint, from the card --------------------------------------
    case 'text': {
        $newLabel = trim((string) ($_POST['label'] ?? ''));
        $newHint = trim((string) ($_POST['hint'] ?? ''));
        if (mb_strlen($newLabel) > 150 || mb_strlen($newHint) > 255) {
            af_api_reply(false, 'That is longer than a label (150) or hint (255) can be.', [], 422);
        }
        if ($newLabel === '') {
            if (empty($defs[$key]['core'])) {
                af_api_reply(false, 'A field needs a label.', ['label' => $label], 422);
            }
            // A cleared built-in label goes back to the original wording, the
            // same as the page's Save does.
            $seed = ep_application_core_seed()[$key];
            $newLabel = $seed['label'];
            if ($newHint === '') {
                $newHint = $seed['hint'];
            }
        }
        ep_application_field_update($key, ['field_label' => $newLabel, 'hint_text' => $newHint]);
        $afVersionLabel = 'Edited "' . $newLabel . '"';
        af_api_reply(true, 'Field updated successfully.', ['key' => $key, 'label' => $newLabel, 'hint' => $newHint]);
    }

    // --- Options -------------------------------------------------------------
    case 'options': {
        $type = (string) $defs[$key]['type'];
        if (!ep_application_field_type($type)['options']) {
            af_api_reply(false, $label . ' does not have options.', [], 422);
        }
        $clean = [];
        foreach ((array) ($_POST['options'] ?? []) as $o) {
            $o = mb_substr(trim((string) $o), 0, 150);
            if ($o !== '' && !in_array($o, $clean, true)) {
                $clean[] = $o;
            }
        }
        $before = $defs[$key]['options'] ?? [];
        if (count($clean) < 2) {
            af_api_reply(false, 'A field of this type needs at least two options. Nothing was changed.', ['options' => $before], 422);
        }

        ep_application_field_set_options($key, $clean);

        // Name what actually happened, not what the caller said it was doing.
        $added = array_values(array_diff($clean, $before));
        $removed = array_values(array_diff($before, $clean));
        if ($added && $removed && count($added) === 1 && count($removed) === 1) {
            $message = 'Option updated: "' . $removed[0] . '" is now "' . $added[0] . '".';
        } elseif ($added && !$removed) {
            $message = count($added) === 1 ? 'Option added: "' . $added[0] . '".' : count($added) . ' options added.';
        } elseif ($removed && !$added) {
            $message = count($removed) === 1 ? 'Option deleted: "' . $removed[0] . '".' : count($removed) . ' options deleted.';
        } elseif (!$added && !$removed) {
            $message = $clean === $before ? 'Options are already up to date.' : 'Option order saved.';
        } else {
            $message = 'Options updated.';
        }

        // A default that is no longer one of the options can never be
        // selected, so it goes, and the admin is told.
        $setting = ep_application_field_setting($key);
        if ($setting['default'] !== '') {
            $wanted = ep_application_field_type($type)['multiple']
                ? array_filter(array_map('trim', explode(',', $setting['default'])))
                : [$setting['default']];
            $kept = array_values(array_intersect($wanted, $clean));
            if ($kept !== array_values($wanted)) {
                $setting['default'] = implode(', ', $kept);
                ep_application_save_field_setting($key, $setting);
                $message .= $kept ? ' Part of the default was removed with it.' : ' The default value was cleared, as it was that option.';
            }
        }

        $afVersionLabel = 'Changed the options of "' . $label . '"';
        af_api_reply(true, $message, ['key' => $key, 'options' => $clean]);
    }

    // --- Field order -----------------------------------------------------------
    case 'reorder': {
        $posted = array_values(array_filter(array_map('trim', explode(',', (string) ($_POST['field_order'] ?? '')))));
        if (!$posted) {
            af_api_reply(false, 'No field order received.', [], 422);
        }
        ep_application_save_field_order($posted);
        $afVersionLabel = 'Reordered fields';
        af_api_reply(true, 'Field order saved.', ['order' => ep_application_field_order()]);
    }
}

af_api_reply(false, 'Unknown action.', [], 400);
