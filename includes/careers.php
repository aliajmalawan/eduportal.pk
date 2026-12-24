<?php
/**
 * Careers, job listings & applications (Task 7).
 *
 * Shared between the public pages (careers.php, career.php) and the admin
 * panel (cms/careers.php, cms/job-applications.php). Uses the existing
 * database connection ($m), the existing ep_site_settings helpers, and the
 * existing ep_h()/ep_url()/ep_format_date() helpers from includes/cms.php.
 *
 * Schema: ep_jobs and ep_job_applications — project-standard ep_ prefix,
 * Task 7 column names. See scripts/add-careers.sql.
 */

require_once __DIR__ . '/cms.php';

/* ---------------------------------------------------------------------
 * Schema
 * ------------------------------------------------------------------ */

/**
 * Creates the careers tables if they are missing. Mirrors the existing
 * cms_ensure_*_tables() pattern and is invoked from cms/includes/bootstrap.php,
 * so an admin login is enough to migrate a site where scripts/add-careers.sql
 * has not been run yet. Public pages never call this — they degrade to an
 * empty list instead (see ep_careers_tables_ready()).
 */
function ep_ensure_careers_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    global $m;
    $db = $m->mysqli();

    // A pre-spec build of this feature shipped different column names. It was
    // never live and never held real data, so an out-of-date table is simply
    // rebuilt rather than migrated column by column.
    ep_careers_drop_prespec_tables($db);

    $db->query("CREATE TABLE IF NOT EXISTS ep_jobs (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT,
      title VARCHAR(150) NOT NULL,
      slug VARCHAR(180) NOT NULL,
      department VARCHAR(100) NOT NULL DEFAULT '',
      job_type VARCHAR(20) NOT NULL DEFAULT 'Full Time',
      work_mode VARCHAR(20) NOT NULL DEFAULT 'Onsite',
      location VARCHAR(150) NOT NULL DEFAULT '',
      salary_min INT UNSIGNED NULL DEFAULT NULL,
      salary_max INT UNSIGNED NULL DEFAULT NULL,
      experience VARCHAR(50) NOT NULL DEFAULT '',
      description TEXT NULL,
      requirements TEXT NULL,
      responsibilities TEXT NULL,
      benefits TEXT NULL,
      vacancies INT NOT NULL DEFAULT 1,
      deadline DATE NULL DEFAULT NULL,
      status VARCHAR(20) NOT NULL DEFAULT 'Draft',
      posted_at DATETIME NULL DEFAULT NULL,
      summary VARCHAR(500) NOT NULL DEFAULT '',
      skills VARCHAR(500) NOT NULL DEFAULT '',
      is_featured TINYINT(1) NOT NULL DEFAULT 0,
      sort_order INT NOT NULL DEFAULT 0,
      meta_title VARCHAR(190) NOT NULL DEFAULT '',
      meta_description VARCHAR(320) NOT NULL DEFAULT '',
      apply_email VARCHAR(190) NOT NULL DEFAULT '',
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      UNIQUE KEY slug_uq (slug),
      KEY status_idx (status),
      KEY listing_idx (status, is_featured, sort_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->query("CREATE TABLE IF NOT EXISTS ep_job_applications (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT,
      job_id INT UNSIGNED NULL DEFAULT NULL,
      full_name VARCHAR(150) NOT NULL,
      email VARCHAR(150) NOT NULL,
      whatsapp VARCHAR(20) NOT NULL DEFAULT '',
      city VARCHAR(100) NOT NULL DEFAULT '',
      photo VARCHAR(300) NOT NULL DEFAULT '',
      resume VARCHAR(300) NOT NULL DEFAULT '',
      years_experience VARCHAR(20) NOT NULL DEFAULT '',
      relevant_experience TEXT NULL,
      expected_salary INT UNSIGNED NULL DEFAULT NULL,
      joining_time VARCHAR(50) NOT NULL DEFAULT '',
      linkedin VARCHAR(300) NOT NULL DEFAULT '',
      status VARCHAR(20) NOT NULL DEFAULT 'New',
      admin_notes TEXT NULL,
      applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      consent_at DATETIME NULL DEFAULT NULL,
      job_title_snapshot VARCHAR(190) NOT NULL DEFAULT '',
      resume_original_name VARCHAR(190) NOT NULL DEFAULT '',
      resume_mime VARCHAR(100) NOT NULL DEFAULT '',
      resume_size INT UNSIGNED NOT NULL DEFAULT 0,
      cover_letter TEXT NULL,
      source_page VARCHAR(190) NOT NULL DEFAULT '',
      ip_address VARCHAR(45) NOT NULL DEFAULT '',
      user_agent VARCHAR(255) NOT NULL DEFAULT '',
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      KEY job_idx (job_id),
      KEY status_idx (status),
      KEY applied_idx (applied_at),
      KEY rate_limit_idx (ip_address, applied_at),
      KEY dedupe_idx (email, job_id),
      CONSTRAINT fk_ep_job_applications_job FOREIGN KEY (job_id) REFERENCES ep_jobs(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Careers copy lives in the existing ep_site_settings table, so it is
    // edited on the normal Settings page rather than through a second
    // settings mechanism. Seeded once; existing values are never overwritten.
    foreach ([
        'careers_intro_heading' => 'Build the future of school management',
        'careers_intro_text' => 'We are a product team building EduPortal, the school ERP trusted by hundreds of institutes. If you care about clean software and real-world impact in education, we would like to hear from you.',
        'careers_no_jobs_text' => 'We do not have any open positions right now. Send us your CV anyway — we review every general application and get in touch when a matching role opens.',
        'careers_notify_email' => '',
        'careers_hr_whatsapp' => '',
    ] as $key => $default) {
        $stmt = $db->prepare(
            'INSERT INTO ep_site_settings (setting_key, setting_value, setting_group)
             VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_key = setting_key'
        );
        if ($stmt) {
            $group = 'careers';
            $stmt->bind_param('sss', $key, $default, $group);
            $stmt->execute();
            $stmt->close();
        }
    }

    // Added in 7.4: existing installs get the column without a manual ALTER.
    $res = @$db->query("SHOW COLUMNS FROM ep_job_applications LIKE 'consent_at'");
    if ($res && $res->num_rows === 0) {
        $db->query('ALTER TABLE ep_job_applications ADD COLUMN consent_at DATETIME NULL DEFAULT NULL AFTER applied_at');
    }

    // Holds a JSON object of admin-added custom field values (see "Application
    // form field configuration" below) — the fixed columns above only cover
    // the built-in fields.
    $res = @$db->query("SHOW COLUMNS FROM ep_job_applications LIKE 'extra_fields'");
    if ($res && $res->num_rows === 0) {
        $db->query('ALTER TABLE ep_job_applications ADD COLUMN extra_fields MEDIUMTEXT NULL DEFAULT NULL AFTER cover_letter');
    } elseif ($res && ($col = $res->fetch_assoc()) && strtolower((string) $col['Type']) === 'text') {
        // TEXT holds 64 KB, and this server's sql_mode is not strict: a set of
        // custom answers larger than that would be silently cut off into
        // invalid JSON, losing every custom answer on that application.
        // Widening to MEDIUMTEXT (16 MB) keeps every existing value as it is.
        $db->query('ALTER TABLE ep_job_applications MODIFY extra_fields MEDIUMTEXT NULL DEFAULT NULL');
    }

    ep_careers_ensure_upload_dirs();
}

/**
 * Drops careers tables left over from the pre-specification build, identified
 * by a column that only existed there. Guarded by a row count so it can never
 * discard real data: if anything has been received, the tables are left alone
 * and the mismatch is logged for a manual migration instead.
 */
function ep_careers_drop_prespec_tables(mysqli $db): void
{
    $res = @$db->query("SHOW COLUMNS FROM ep_jobs LIKE 'employment_type'");
    if (!$res || $res->num_rows === 0) {
        return;
    }

    $rows = 0;
    foreach (['ep_jobs', 'ep_job_applications'] as $table) {
        $count = @$db->query("SELECT COUNT(*) FROM `{$table}`");
        if ($count && ($row = $count->fetch_row())) {
            $rows += (int) $row[0];
        }
    }
    if ($rows > 0) {
        error_log('[EduPortal] Careers tables use the pre-specification schema and hold ' . $rows . ' row(s); leaving them untouched. Migrate manually, then reload.');
        return;
    }

    $db->query('DROP TABLE IF EXISTS ep_job_applications');
    $db->query('DROP TABLE IF EXISTS ep_jobs');
}

/** True when the careers tables exist, so public pages never fatal pre-migration. */
function ep_careers_tables_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    global $m;
    try {
        $res = $m->mysqli()->query("SHOW TABLES LIKE 'ep_jobs'");
        $ready = $res && $res->num_rows > 0;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/* ---------------------------------------------------------------------
 * Vocabularies
 *
 * job_type, work_mode and the two status columns store their display text
 * verbatim ("Full Time", "Onsite", "Active"), as specified. Every write is
 * validated against these lists, so the columns stay a closed set.
 * ------------------------------------------------------------------ */

/** @return array<int, string> */
function ep_job_types(): array
{
    return ['Full Time', 'Part Time', 'Contract', 'Internship'];
}

/** @return array<int, string> */
function ep_job_work_modes(): array
{
    return ['Onsite', 'Remote', 'Hybrid'];
}

/** @return array<int, string> */
function ep_job_statuses(): array
{
    return ['Draft', 'Active', 'Closed'];
}

/** @return array<int, string> */
function ep_application_statuses(): array
{
    return ['New', 'Shortlisted', 'Interviewed', 'Rejected', 'Hired'];
}

/**
 * The only accepted answers to "How soon can you join?" (spec 7.4 field 10).
 *
 * @return array<int, string>
 */
/**
 * The starting choices for "How soon can you join?".
 *
 * This is a seed, not the live list: once an admin edits the options they
 * are read from the database. Use ep_application_field_defs()['joining_time']
 * ['options'] for what the form actually offers.
 */
function ep_careers_joining_times(): array
{
    return ['Immediately', 'Within 15 days', '1 month', '2 months', '3 months'];
}

/** Common departments offered in the admin form; free text is still accepted. */
function ep_job_departments(): array
{
    return ['Engineering', 'Sales', 'Support', 'Marketing'];
}

/** Normalises a posted value to one of $allowed, falling back to $default. */
function ep_careers_pick(string $value, array $allowed, string $default): string
{
    $value = trim($value);
    foreach ($allowed as $candidate) {
        if (strcasecmp($value, $candidate) === 0) {
            return $candidate;
        }
    }
    return $default;
}

/** schema.org employmentType value for a stored job_type. */
function ep_job_schema_employment_type(string $jobType): string
{
    static $map = [
        'Full Time' => 'FULL_TIME',
        'Part Time' => 'PART_TIME',
        'Contract' => 'CONTRACTOR',
        'Internship' => 'INTERN',
    ];
    return $map[$jobType] ?? 'OTHER';
}

/* ---------------------------------------------------------------------
 * Application form field configuration
 *
 * Which fields appear on the apply form, and which are compulsory, is set in
 * the admin panel (Careers -> Application Form) rather than hard-coded here.
 *
 * The important part is that ONE definition drives both the rendered form and
 * the server-side validation. Before this existed the two had drifted: the
 * form had stopped marking name, city, years of experience, expected salary
 * and consent as required, while the validator still rejected a submission
 * without them, so applicants were told to fill in fields the form had told
 * them were optional.
 *
 * Two kinds of field live side by side here:
 *  - "core" fields map to a real column on ep_job_applications. Their key and
 *    type are fixed in code — only their label/hint and required/optional/
 *    hidden state can be changed from the admin panel.
 *  - custom fields are entirely admin-defined (Careers -> Application Form ->
 *    Add a field) and have no dedicated column; their submitted values are
 *    stored together as JSON in ep_job_applications.extra_fields.
 * ------------------------------------------------------------------ */

/** @return array<string,string> machine type => label shown in the admin panel */
/* ---------------------------------------------------------------------
 * Field types
 *
 * One registry describes every type the application form understands. The
 * renderer, the validator, the storage layer and the admin dialog all read
 * it, so adding a type is a single entry here rather than a new branch in
 * four switch statements.
 *
 * Each entry:
 *   label        what the admin sees in the Field type dropdown
 *   widget       how it renders: input | textarea | select | radio
 *                | checkboxes | checkbox | file | hidden
 *   input        the HTML input type, when widget is "input"
 *   options      true when the admin supplies the list of choices
 *   builtin      a function name returning the choices, for fixed lists
 *   multiple     the answer is a list, not a single value
 *   upload       the answer arrives in $_FILES, not $_POST
 *   accept       upload allow-list, as the accept attribute
 *   rule         validation applied on top of the length settings
 *   text         placeholder / min / max / pattern apply to this type
 *   autocomplete what a browser should offer to fill in
 *   custom       offered for admin-added fields (false = built-in only)
 * ------------------------------------------------------------------ */
function ep_application_field_types(): array
{
    static $types = null;
    if ($types !== null) {
        return $types;
    }

    $doc = '.pdf,.doc,.docx,.jpg,.jpeg,.png';

    $types = [
        'text' => [
            'label' => 'Short text', 'widget' => 'input', 'input' => 'text',
            'text' => true,
        ],
        'textarea' => [
            'label' => 'Long text', 'widget' => 'textarea',
            'text' => true, 'rows' => '5',
        ],
        'email' => [
            'label' => 'Email address', 'widget' => 'input', 'input' => 'email',
            'text' => true, 'rule' => 'email', 'autocomplete' => 'email',
        ],
        'tel' => [
            'label' => 'Phone number', 'widget' => 'input', 'input' => 'tel',
            'text' => true, 'rule' => 'tel', 'autocomplete' => 'tel',
        ],
        'whatsapp' => [
            'label' => 'WhatsApp number', 'widget' => 'input', 'input' => 'tel',
            'text' => true, 'rule' => 'tel', 'autocomplete' => 'tel',
            'digits' => true,
            'placeholder' => '923001234567',
        ],
        'number' => [
            'label' => 'Number', 'widget' => 'input', 'input' => 'number',
            'text' => true, 'rule' => 'numeric', 'inputmode' => 'numeric',
        ],
        'date' => [
            'label' => 'Date', 'widget' => 'input', 'input' => 'date',
            'rule' => 'date',
        ],
        'url' => [
            'label' => 'Web link (URL)', 'widget' => 'input', 'input' => 'url',
            'text' => true, 'rule' => 'url', 'autocomplete' => 'url',
        ],
        'select' => [
            'label' => 'Dropdown', 'widget' => 'select', 'options' => true,
        ],
        'radio' => [
            'label' => 'Radio buttons', 'widget' => 'radio', 'options' => true,
        ],
        'checkboxes' => [
            'label' => 'Checkboxes (choose several)', 'widget' => 'checkboxes',
            'options' => true, 'multiple' => true,
        ],
        'checkbox' => [
            'label' => 'Checkbox (yes/no)', 'widget' => 'checkbox',
        ],
        'file' => [
            'label' => 'File upload', 'widget' => 'file',
            'upload' => true, 'accept' => $doc,
        ],
        'files' => [
            'label' => 'File upload (several)', 'widget' => 'file',
            'upload' => true, 'multiple' => true, 'accept' => $doc,
        ],
        'hidden' => [
            'label' => 'Hidden field (not shown to the applicant)',
            'widget' => 'hidden',
        ],
        'address' => [
            'label' => 'Address', 'widget' => 'textarea',
            'text' => true, 'rows' => '3', 'autocomplete' => 'street-address',
        ],
        'country' => [
            'label' => 'Country', 'widget' => 'select',
            'builtin' => 'ep_application_countries', 'autocomplete' => 'country-name',
        ],
        'city' => [
            'label' => 'City', 'widget' => 'input', 'input' => 'text',
            'text' => true, 'autocomplete' => 'address-level2',
        ],
    ];

    // Fill in the defaults once, so every reader can index any key without
    // checking whether that type happened to declare it.
    $blank = [
        'label' => '', 'widget' => 'input', 'input' => 'text',
        'options' => false, 'builtin' => '', 'multiple' => false,
        'upload' => false, 'accept' => '', 'rule' => '', 'text' => false,
        'autocomplete' => '', 'inputmode' => '', 'rows' => '',
        'digits' => false, 'placeholder' => '', 'custom' => true,
    ];
    foreach ($types as $key => $def) {
        $types[$key] = $def + $blank;
    }

    return $types;
}

/** One type's definition, falling back to plain text for anything unknown. */
function ep_application_field_type(string $type): array
{
    $types = ep_application_field_types();
    return $types[$type] ?? $types['text'];
}

/**
 * Types offered when adding or editing a custom field.
 *
 * @return array<string, string> type key => admin label
 */
function ep_application_custom_field_types(): array
{
    $out = [];
    foreach (ep_application_field_types() as $key => $def) {
        if ($def['custom']) {
            $out[$key] = $def['label'];
        }
    }
    return $out;
}

/** Does this type store a list rather than a single value? */
function ep_application_type_is_multiple(string $type): bool
{
    return (bool) ep_application_field_type($type)['multiple'];
}

/** Does this type's answer arrive as an upload? */
function ep_application_type_is_upload(string $type): bool
{
    return (bool) ep_application_field_type($type)['upload'];
}

/**
 * The choices for a field: the admin's list, or a built-in one for types
 * like Country that ship their own.
 *
 * @param array<int, string> $adminOptions
 * @return array<int, string>
 */
function ep_application_type_options(string $type, array $adminOptions = []): array
{
    $def = ep_application_field_type($type);
    if ($def['builtin'] !== '' && function_exists($def['builtin'])) {
        return ($def['builtin'])();
    }
    return $adminOptions;
}

/**
 * Country names for the Country field type.
 *
 * Kept as one string rather than a 200-line array purely for readability of
 * this file; it is exploded once and cached by the static above it.
 *
 * @return array<int, string>
 */
function ep_application_countries(): array
{
    static $list = null;
    if ($list !== null) {
        return $list;
    }

    $raw = 'Afghanistan|Albania|Algeria|Andorra|Angola|Antigua and Barbuda|Argentina|Armenia|Australia|'
        . 'Austria|Azerbaijan|Bahamas|Bahrain|Bangladesh|Barbados|Belarus|Belgium|Belize|Benin|Bhutan|'
        . 'Bolivia|Bosnia and Herzegovina|Botswana|Brazil|Brunei|Bulgaria|Burkina Faso|Burundi|Cambodia|'
        . 'Cameroon|Canada|Cape Verde|Central African Republic|Chad|Chile|China|Colombia|Comoros|Congo|'
        . 'Costa Rica|Croatia|Cuba|Cyprus|Czechia|Denmark|Djibouti|Dominica|Dominican Republic|Ecuador|'
        . 'Egypt|El Salvador|Equatorial Guinea|Eritrea|Estonia|Eswatini|Ethiopia|Fiji|Finland|France|'
        . 'Gabon|Gambia|Georgia|Germany|Ghana|Greece|Grenada|Guatemala|Guinea|Guinea-Bissau|Guyana|Haiti|'
        . 'Honduras|Hungary|Iceland|India|Indonesia|Iran|Iraq|Ireland|Israel|Italy|Ivory Coast|Jamaica|'
        . 'Japan|Jordan|Kazakhstan|Kenya|Kiribati|Kosovo|Kuwait|Kyrgyzstan|Laos|Latvia|Lebanon|Lesotho|'
        . 'Liberia|Libya|Liechtenstein|Lithuania|Luxembourg|Madagascar|Malawi|Malaysia|Maldives|Mali|'
        . 'Malta|Marshall Islands|Mauritania|Mauritius|Mexico|Micronesia|Moldova|Monaco|Mongolia|'
        . 'Montenegro|Morocco|Mozambique|Myanmar|Namibia|Nauru|Nepal|Netherlands|New Zealand|Nicaragua|'
        . 'Niger|Nigeria|North Korea|North Macedonia|Norway|Oman|Pakistan|Palau|Palestine|Panama|'
        . 'Papua New Guinea|Paraguay|Peru|Philippines|Poland|Portugal|Qatar|Romania|Russia|Rwanda|'
        . 'Saint Kitts and Nevis|Saint Lucia|Saint Vincent and the Grenadines|Samoa|San Marino|'
        . 'Sao Tome and Principe|Saudi Arabia|Senegal|Serbia|Seychelles|Sierra Leone|Singapore|Slovakia|'
        . 'Slovenia|Solomon Islands|Somalia|South Africa|South Korea|South Sudan|Spain|Sri Lanka|Sudan|'
        . 'Suriname|Sweden|Switzerland|Syria|Taiwan|Tajikistan|Tanzania|Thailand|Timor-Leste|Togo|Tonga|'
        . 'Trinidad and Tobago|Tunisia|Turkey|Turkmenistan|Tuvalu|Uganda|Ukraine|United Arab Emirates|'
        . 'United Kingdom|United States|Uruguay|Uzbekistan|Vanuatu|Vatican City|Venezuela|Vietnam|Yemen|'
        . 'Zambia|Zimbabwe';

    $list = explode('|', $raw);
    return $list;
}

/**
 * Admin-added custom fields, keyed by field key.
 *
 * @return array<string, array{label: string, hint: string, type: string, options: array<int,string>}>
 */
function ep_application_custom_fields(): array
{
    // A global rather than a static so ep_careers_save_setting() can clear it.
    // With a static, adding a custom field left this list stale for the rest of
    // the request and the new field was missing from anything derived from it.
    if (isset($GLOBALS['_ep_app_custom_cache'])) {
        return $GLOBALS['_ep_app_custom_cache'];
    }

    $out = [];
    foreach (ep_application_all_custom_fields() as $key => $def) {
        if (empty($def['deleted'])) {
            $out[$key] = $def;
        }
    }

    $GLOBALS['_ep_app_custom_cache'] = $out;
    return $out;
}

/**
 * Custom fields that were deleted while applications still held answers for
 * them.
 *
 * @return array<string, array<string, mixed>>
 */
function ep_application_deleted_custom_fields(): array
{
    $out = [];
    foreach (ep_application_all_custom_fields() as $key => $def) {
        if (!empty($def['deleted'])) {
            $out[$key] = $def;
        }
    }
    return $out;
}

/**
 * Every custom field ever defined, deleted ones included.
 *
 * Deleting a field that applicants have already answered is a soft delete:
 * the definition stays so the answers keep their label and type, which is
 * what makes them readable at all. A checkbox answer is a list and a file
 * answer is a path -- without the type they are an unreadable blob, and an
 * uploaded file becomes unreachable, because the download endpoint refuses
 * anything that is not a file field.
 *
 * @return array<string, array{label: string, hint: string, type: string, options: array<int,string>, deleted: bool}>
 */
function ep_application_all_custom_fields(): array
{
    if (isset($GLOBALS['_ep_app_allcustom_cache'])) {
        return $GLOBALS['_ep_app_allcustom_cache'];
    }

    $allowedTypes = ep_application_custom_field_types();
    $out = [];
    foreach (ep_application_field_rows() as $key => $row) {
        if ((int) $row['is_core'] === 1) {
            continue;
        }
        $type = (string) $row['field_type'];
        $label = trim((string) $row['field_label']);
        if ($label === '' || !isset($allowedTypes[$type])) {
            continue;
        }
        $out[$key] = [
            'label'   => $label,
            'hint'    => trim((string) $row['hint_text']),
            'type'    => $type,
            // Any type whose choices the admin supplies keeps them, not just
            // Dropdown -- radios and checkboxes carry a list too.
            'options' => ep_application_field_type($type)['options'] ? ep_application_row_option_values($row) : [],
            'deleted' => $row['deleted_at'] !== null,
        ];
    }

    $GLOBALS['_ep_app_allcustom_cache'] = $out;
    return $out;
}

/**
 * The saved choice lists for built-in option fields.
 *
 * Only joining_time has one today. It is kept in the database rather than in
 * code so the public form never carries a list of its own -- the admin owns
 * every dropdown's options, built-in or added.
 *
 * @return array<string, array<int, string>>
 */
function ep_application_core_field_options(): array
{
    if (isset($GLOBALS['_ep_app_coreopts_cache'])) {
        return $GLOBALS['_ep_app_coreopts_cache'];
    }

    $out = ['joining_time' => ep_careers_joining_times()];
    $rows = ep_application_field_rows();
    foreach (array_keys($out) as $key) {
        $values = isset($rows[$key]) ? ep_application_row_option_values($rows[$key]) : [];
        // An empty list would leave the applicant nothing to choose, so the
        // seed stands until there is at least one real option.
        if ($values !== []) {
            $out[$key] = $values;
        }
    }

    $GLOBALS['_ep_app_coreopts_cache'] = $out;
    return $out;
}

/**
 * Every configurable field on the application form: the fixed core fields,
 * with any admin label/hint edits applied, plus every admin-added custom
 * field.
 *
 * 'lock' pins a field to a state the admin cannot change, where letting them
 * change it would break the form or the record it produces.
 *
 * @return array<string, array{label: string, hint: string, lock: ?string, type: string, core: bool, options: array<int,string>}>
 */
function ep_application_field_defs(): array
{
    $rows = ep_application_field_rows();
    $coreOptions = ep_application_core_field_options();

    // Built-in fields: key, type and lock are fixed in code; the label and
    // hint the admin set come from the table.
    $defs = [];
    foreach (ep_application_core_seed() as $key => $seed) {
        $row = $rows[$key] ?? null;
        $label = $row !== null ? trim((string) $row['field_label']) : '';
        $defs[$key] = [
            'label'   => $label !== '' ? $label : $seed['label'],
            'hint'    => $row !== null ? trim((string) $row['hint_text']) : $seed['hint'],
            'lock'    => $seed['lock'],
            'type'    => $seed['type'],
            'core'    => true,
            'options' => $coreOptions[$key] ?? [],
        ];
    }
    foreach (ep_application_custom_fields() as $key => $custom) {
        $defs[$key] = [
            'label'   => $custom['label'],
            'hint'    => $custom['hint'],
            'lock'    => null,
            'type'    => $custom['type'],
            'core'    => false,
            'options' => $custom['options'],
        ];
    }

    return $defs;
}

/** @return array<int, string> */
function ep_application_field_states(): array
{
    return ['required', 'optional', 'hidden'];
}

/**
 * The configured state of every field, falling back to sensible defaults for
 * anything not yet saved.
 *
 * @return array<string, string>
 */
function ep_application_fields(): array
{
    if (isset($GLOBALS['_ep_app_states_cache'])) {
        return $GLOBALS['_ep_app_states_cache'];
    }

    $rows = ep_application_field_rows();
    $seed = ep_application_core_seed();
    $out = [];
    foreach (array_keys(ep_application_field_defs()) as $key) {
        $required = isset($rows[$key])
            ? (int) $rows[$key]['is_required'] === 1
            : (bool) ($seed[$key]['required'] ?? false);
        $out[$key] = $required ? 'required' : 'optional';
    }

    // Consent is never merely optional -- see ep_application_core_seed().
    if (($out['consent'] ?? '') === 'optional') {
        $out['consent'] = 'required';
    }

    // HR has to be able to reply. If neither email nor WhatsApp is compulsory
    // the form can produce an application nobody can respond to, so WhatsApp
    // is forced back on rather than silently allowing that.
    if (($out['email'] ?? '') !== 'required' && ($out['whatsapp'] ?? '') !== 'required') {
        $out['whatsapp'] = 'required';
    }

    $GLOBALS['_ep_app_states_cache'] = $out;
    return $out;
}

/** 'required' | 'optional' | 'hidden' for one field. */
function ep_application_field_state(string $field): string
{
    return ep_application_fields()[$field] ?? 'hidden';
}

function ep_application_field_visible(string $field): bool
{
    // Visibility is the Active switch now, not a third value of the
    // requirement setting. Legacy configs where the state is 'hidden' are
    // migrated by ep_application_field_active_map(), so both answer the
    // same way and nothing changes for an existing install.
    return ep_application_field_active($field);
}

function ep_application_field_required(string $field): bool
{
    // A disabled field is not on the form, so it can never be required --
    // otherwise the validator would reject every submission for a value
    // the applicant was never shown. The stored requirement is left
    // untouched so it returns as-was when the field is switched back on.
    if (!ep_application_field_active($field)) {
        return false;
    }
    return ep_application_field_state($field) === 'required';
}

/**
 * One saved application's custom-field answers as label => display-value
 * pairs, for the admin detail view. A field deleted from the admin panel
 * after applications were already received still shows, under its raw key,
 * rather than silently disappearing from a submitted applicant's record.
 *
 * @return array<string, string>
 */
function ep_careers_extra_fields_display(array $application): array
{
    $raw = json_decode((string) ($application['extra_fields'] ?? ''), true);
    if (!is_array($raw) || !$raw) {
        return [];
    }

    $defs = ep_application_answer_defs();
    $out = [];
    foreach ($raw as $key => $value) {
        if ($value === '' || $value === null || $value === []) {
            continue;
        }
        $label = $defs[$key]['label'] ?? ucwords(str_replace(['_', '-'], ' ', (string) $key));
        $type = (string) ($defs[$key]['type'] ?? 'text');
        $out[$label] = ep_careers_extra_field_text($type, $value);
    }
    return $out;
}

/**
 * Insert-or-update one ep_site_settings row. Shared by every admin action
 * that writes application-form configuration (states, label overrides,
 * custom field definitions), so they do not each repeat the same
 * select-then-insert/update dance.
 */
function ep_careers_save_setting(string $key, string $value): void
{
    global $m;
    $m->where('setting_key', $key);
    if ($m->getOne('ep_site_settings')) {
        $m->where('setting_key', $key);
        $m->update('ep_site_settings', ['setting_value' => $value]);
    } else {
        $m->insert('ep_site_settings', [
            'setting_key' => $key,
            'setting_value' => $value,
            'setting_group' => 'careers',
        ]);
    }

    // ep_settings() caches for the whole request, so without this a read that
    // follows a write in the same request returns the OLD value. That bit the
    // AJAX reorder endpoint: it saved correctly, then echoed back the stale
    // order, which would have snapped the admin's cards back after a drop.
    $GLOBALS['_ep_settings_cache'] = null;

    // Everything below is derived from those settings, so it has to go too --
    // otherwise a read after a write in the same request answers from a cache
    // built before the write.
    unset(
        $GLOBALS['_ep_app_custom_cache'],
        $GLOBALS['_ep_app_allcustom_cache'],
        $GLOBALS['_ep_app_answerdefs_cache'],
        $GLOBALS['_ep_app_states_cache'],
        $GLOBALS['_ep_app_active_cache'],
        $GLOBALS['_ep_app_fieldset_cache'],
        $GLOBALS['_ep_app_coreopts_cache']
    );
}

/* ---------------------------------------------------------------------
 * URLs
 * ------------------------------------------------------------------ */

function ep_careers_url(): string
{
    return ep_url('careers');
}

function ep_job_url(array $job): string
{
    return ep_url('careers/' . rawurlencode((string) ($job['slug'] ?? '')));
}

/* ---------------------------------------------------------------------
 * Bullet lists (requirements / responsibilities / benefits)
 * ------------------------------------------------------------------ */

/**
 * Decodes a JSON bullet array from the database.
 *
 * Falls back to newline splitting if the column ever holds plain text, so a
 * hand-edited row renders instead of blanking the section.
 *
 * @return array<int, string>
 */
function ep_job_bullets(?string $stored): array
{
    $stored = trim((string) $stored);
    if ($stored === '') {
        return [];
    }

    $decoded = json_decode($stored, true);
    if (is_array($decoded)) {
        $out = [];
        foreach ($decoded as $item) {
            if (is_scalar($item)) {
                $item = trim((string) $item);
                if ($item !== '') {
                    $out[] = $item;
                }
            }
        }
        return $out;
    }

    return ep_job_bullets_from_lines($stored);
}

/**
 * Splits a one-per-line textarea value into clean bullets.
 *
 * @return array<int, string>
 */
function ep_job_bullets_from_lines(string $text): array
{
    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
        $line = trim(ltrim($line, "-*• \t"));
        if ($line !== '') {
            $out[] = $line;
        }
    }
    return $out;
}

/**
 * Encodes the rows collected by the admin bullet builder into the JSON array
 * the column stores. Blank rows are dropped and each row is length-capped, so
 * a hand-crafted POST cannot bloat the column.
 *
 * @param mixed $rows Normally the posted array of bullet strings
 */
function ep_job_bullets_encode($rows): string
{
    if (!is_array($rows)) {
        // Tolerate a newline-separated string, e.g. from an older saved form.
        $rows = ep_job_bullets_from_lines((string) $rows);
    }

    $bullets = [];
    foreach ($rows as $row) {
        if (!is_scalar($row)) {
            continue;
        }
        $row = trim((string) $row);
        if ($row !== '') {
            $bullets[] = mb_substr($row, 0, 300);
        }
        if (count($bullets) >= 50) {
            break;
        }
    }

    return $bullets ? (string) json_encode($bullets, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
}

/* ---------------------------------------------------------------------
 * Reads
 * ------------------------------------------------------------------ */

/**
 * Active jobs, most-featured first, optionally filtered.
 * A job is public only while status='Active' AND its deadline has not passed.
 *
 * @param array<string, string> $filters department|location|job_type|work_mode|q
 * @return array<int, array<string, mixed>>
 */
function ep_get_open_jobs(array $filters = []): array
{
    if (!ep_careers_tables_ready()) {
        return [];
    }
    global $m;

    $m->where('status', 'Active');
    $m->where('(deadline IS NULL OR deadline >= CURDATE())');

    foreach (['department', 'location', 'job_type', 'work_mode'] as $field) {
        $value = trim((string) ($filters[$field] ?? ''));
        if ($value !== '') {
            $m->where($field, $value);
        }
    }

    $search = trim((string) ($filters['q'] ?? ''));
    if ($search !== '') {
        $like = '%' . $search . '%';
        $m->where('(title LIKE ? OR summary LIKE ? OR skills LIKE ? OR department LIKE ?)', [$like, $like, $like, $like]);
    }

    $m->orderBy('is_featured', 'DESC');
    $m->orderBy('sort_order', 'ASC');
    $m->orderBy('posted_at', 'DESC');
    $m->orderBy('id', 'DESC');

    return $m->get('ep_jobs') ?: [];
}

/** Number of jobs currently open, ignoring any active filter. */
function ep_count_open_jobs(): int
{
    if (!ep_careers_tables_ready()) {
        return 0;
    }
    global $m;
    $row = $m->rawQueryOne(
        "SELECT COUNT(*) AS c FROM ep_jobs WHERE status = 'Active' AND (deadline IS NULL OR deadline >= CURDATE())"
    );
    return (int) ($row['c'] ?? 0);
}

/** A single active, in-date job by slug. */
function ep_get_job_by_slug(string $slug): ?array
{
    if (!ep_careers_tables_ready() || $slug === '') {
        return null;
    }
    global $m;
    $m->where('slug', $slug);
    $m->where('status', 'Active');
    $m->where('(deadline IS NULL OR deadline >= CURDATE())');
    $job = $m->getOne('ep_jobs');
    return $job ?: null;
}

/**
 * Distinct filter values across the currently open jobs, so the filter
 * dropdowns never offer a value that would return nothing.
 *
 * @return array<string, array<int, string>>
 */
function ep_careers_filter_options(): array
{
    $empty = ['department' => [], 'location' => [], 'job_type' => [], 'work_mode' => []];
    if (!ep_careers_tables_ready()) {
        return $empty;
    }
    global $m;
    $rows = $m->rawQuery(
        "SELECT DISTINCT department, location, job_type, work_mode
         FROM ep_jobs
         WHERE status = 'Active' AND (deadline IS NULL OR deadline >= CURDATE())"
    ) ?: [];

    $out = $empty;
    foreach ($rows as $row) {
        foreach (array_keys($out) as $field) {
            $value = trim((string) ($row[$field] ?? ''));
            if ($value !== '' && !in_array($value, $out[$field], true)) {
                $out[$field][] = $value;
            }
        }
    }
    foreach (array_keys($out) as $field) {
        sort($out[$field], SORT_NATURAL | SORT_FLAG_CASE);
    }
    return $out;
}

/** @return array<int, string> */
function ep_job_skills(array $job): array
{
    $parts = array_map('trim', explode(',', (string) ($job['skills'] ?? '')));
    return array_values(array_filter($parts, static fn(string $s): bool => $s !== ''));
}

/**
 * Human-readable salary range, or '' when no salary was entered.
 * Salaries are stored as plain monthly PKR figures per the specification.
 */
function ep_job_salary_display(array $job): string
{
    $min = (int) ($job['salary_min'] ?? 0);
    $max = (int) ($job['salary_max'] ?? 0);
    if ($min <= 0 && $max <= 0) {
        return '';
    }
    $amount = $min > 0 && $max > 0 && $max !== $min
        ? number_format($min) . ' – ' . number_format($max)
        : number_format($min > 0 ? $min : $max);
    return ep_careers_salary_currency() . ' ' . $amount . ' / month';
}

/** Currency for job salaries, derived from the existing office_country setting. */
function ep_careers_salary_currency(): string
{
    static $map = ['PK' => 'PKR', 'AE' => 'AED', 'SA' => 'SAR', 'GB' => 'GBP', 'US' => 'USD'];
    $country = (string) ep_setting('office_country', 'PK');
    return $map[$country] ?? 'PKR';
}

/** Meta description for a job page, falling back to its summary/description. */
function ep_job_meta_description(array $job): string
{
    $explicit = trim((string) ($job['meta_description'] ?? ''));
    if ($explicit !== '') {
        return $explicit;
    }
    $summary = trim((string) ($job['summary'] ?? ''));
    if ($summary === '') {
        $summary = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) ($job['description'] ?? ''))));
    }
    if ($summary === '') {
        $summary = 'Apply for the ' . (string) ($job['title'] ?? '') . ' role at EduPortal.';
    }
    return mb_substr($summary, 0, 300);
}

/* ---------------------------------------------------------------------
 * JobPosting structured data
 * ------------------------------------------------------------------ */

/**
 * Google JobPosting JSON-LD for one job. Only fields we actually hold are
 * emitted — no invented salaries, locations, or dates (the same rule the
 * existing ep_organization_schema() follows).
 *
 * @return array<string, mixed>
 */
function ep_job_posting_schema(array $job): array
{
    $base = 'https://eduportal.pk/';
    $siteName = ep_setting('site_name', 'EduPortal');
    $schemaLogo = trim((string) ep_setting('favicon_path', ''));
    if ($schemaLogo === '' || !is_file(dirname(__DIR__) . '/' . ltrim($schemaLogo, '/'))) {
        $schemaLogo = 'assets/logo_icon.jpg';
    }

    $descriptionParts = [];
    $description = trim((string) ($job['description'] ?? ''));
    if ($description !== '') {
        $descriptionParts[] = '<p>' . nl2br(ep_h($description)) . '</p>';
    }
    foreach ([
        'Responsibilities' => ep_job_bullets($job['responsibilities'] ?? ''),
        'Requirements' => ep_job_bullets($job['requirements'] ?? ''),
        'Benefits' => ep_job_bullets($job['benefits'] ?? ''),
    ] as $heading => $bullets) {
        if (!$bullets) {
            continue;
        }
        $descriptionParts[] = '<h3>' . $heading . '</h3><ul><li>'
            . implode('</li><li>', array_map('ep_h', $bullets)) . '</li></ul>';
    }
    if (!$descriptionParts) {
        $descriptionParts[] = '<p>' . ep_h((string) ($job['summary'] ?? $job['title'] ?? '')) . '</p>';
    }

    $posted = $job['posted_at'] ?? $job['created_at'] ?? null;

    $schema = [
        '@context' => 'https://schema.org',
        '@type' => 'JobPosting',
        'title' => (string) $job['title'],
        'description' => implode('', $descriptionParts),
        'identifier' => [
            '@type' => 'PropertyValue',
            'name' => $siteName,
            'value' => (string) $job['slug'],
        ],
        'hiringOrganization' => [
            '@type' => 'Organization',
            '@id' => $base . '#organization',
            'name' => $siteName,
            'sameAs' => rtrim($base, '/'),
            'logo' => $base . $schemaLogo,
        ],
        'employmentType' => ep_job_schema_employment_type((string) $job['job_type']),
        'url' => ep_job_url($job),
        'directApply' => true,
    ];

    if ($posted) {
        $schema['datePosted'] = date('Y-m-d', strtotime((string) $posted));
    }
    if (!empty($job['deadline'])) {
        $schema['validThrough'] = date('Y-m-d\TH:i:s', strtotime((string) $job['deadline'] . ' 23:59:59'));
    }
    if (!empty($job['department'])) {
        $schema['occupationalCategory'] = (string) $job['department'];
    }
    if ((int) ($job['vacancies'] ?? 0) > 0) {
        $schema['totalJobOpenings'] = (int) $job['vacancies'];
    }
    // "experience" is free text ("2-4 years"); publish the leading number of
    // years when there is one, and never guess when there is not.
    if (!empty($job['experience']) && preg_match('/(\d+)/', (string) $job['experience'], $match)) {
        $schema['experienceRequirements'] = [
            '@type' => 'OccupationalExperienceRequirements',
            'monthsOfExperience' => (int) $match[1] * 12,
        ];
    }
    $skills = ep_job_skills($job);
    if ($skills) {
        $schema['skills'] = implode(', ', $skills);
    }

    $workMode = (string) ($job['work_mode'] ?? 'Onsite');
    $location = trim((string) ($job['location'] ?? ''));
    $country = (string) ep_setting('office_country', 'PK');

    if ($workMode === 'Remote') {
        $schema['jobLocationType'] = 'TELECOMMUTE';
        if ($country !== '') {
            $schema['applicantLocationRequirements'] = ['@type' => 'Country', 'name' => $country];
        }
    }
    if ($workMode !== 'Remote' && $location !== '') {
        $address = ['@type' => 'PostalAddress', 'addressLocality' => $location];
        $region = (string) ep_setting('office_region', '');
        if ($region !== '') {
            $address['addressRegion'] = $region;
        }
        if ($country !== '') {
            $address['addressCountry'] = $country;
        }
        $schema['jobLocation'] = ['@type' => 'Place', 'address' => $address];
    }

    $min = (int) ($job['salary_min'] ?? 0);
    $max = (int) ($job['salary_max'] ?? 0);
    if ($min > 0 || $max > 0) {
        $value = ['@type' => 'QuantitativeValue', 'unitText' => 'MONTH'];
        if ($min > 0 && $max > 0 && $max !== $min) {
            $value['minValue'] = $min;
            $value['maxValue'] = $max;
        } else {
            $value['value'] = $min > 0 ? $min : $max;
        }
        $schema['baseSalary'] = [
            '@type' => 'MonetaryAmount',
            'currency' => ep_careers_salary_currency(),
            'value' => $value,
        ];
    }

    return $schema;
}

/* ---------------------------------------------------------------------
 * Secure upload storage
 * ------------------------------------------------------------------ */

function ep_careers_upload_root(): string
{
    return dirname(__DIR__) . '/uploads/careers';
}

function ep_careers_cv_dir(): string
{
    return ep_careers_upload_root() . '/cv';
}

function ep_careers_photo_dir(): string
{
    return ep_careers_upload_root() . '/photos';
}

/**
 * Hardened .htaccess dropped into uploads/careers: denies direct HTTP
 * access outright and, independently, strips every script handler so an
 * uploaded file can never be executed even if the deny rule is bypassed
 * or AllowOverride is loosened. Résumés and photos are only ever reachable
 * through cms/application-file.php, which requires an admin session.
 */
function ep_careers_upload_htaccess(): string
{
    return <<<HTACCESS
    # Applicant résumés and photos: private data, never web-servable.
    # Served only via cms/application-file.php, which requires an admin session.
    <IfModule mod_authz_core.c>
      Require all denied
    </IfModule>
    <IfModule !mod_authz_core.c>
      Order allow,deny
      Deny from all
    </IfModule>

    # Independent second layer: never execute anything in this directory,
    # whatever the file is named or however it got here.
    <IfModule mod_php.c>
      php_flag engine off
    </IfModule>
    <IfModule mod_php7.c>
      php_flag engine off
    </IfModule>
    <IfModule mod_php8.c>
      php_flag engine off
    </IfModule>
    RemoveHandler .php .phtml .php3 .php4 .php5 .php6 .php7 .php8 .phps .pht .phar .cgi .pl .py .sh .shtml
    RemoveType .php .phtml .php3 .php4 .php5 .php6 .php7 .php8 .phps .pht .phar
    AddType text/plain .php .phtml .php3 .php4 .php5 .php6 .php7 .php8 .phps .pht .phar
    Options -ExecCGI -Indexes
    HTACCESS;
}

function ep_careers_ensure_upload_dirs(): void
{
    foreach ([ep_careers_upload_root(), ep_careers_cv_dir(), ep_careers_photo_dir(), ep_careers_files_dir()] as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
    }
    $htaccess = ep_careers_upload_root() . '/.htaccess';
    $expected = ep_careers_upload_htaccess();
    if (!is_file($htaccess) || @file_get_contents($htaccess) !== $expected) {
        @file_put_contents($htaccess, $expected);
    }
    // Empty index.html stubs, so a mis-configured server still lists nothing.
    foreach ([ep_careers_cv_dir(), ep_careers_photo_dir(), ep_careers_files_dir()] as $dir) {
        $index = $dir . '/index.html';
        if (!is_file($index)) {
            @file_put_contents($index, '');
        }
    }
}

/**
 * Absolute path for a stored relative upload path, or '' when the path is
 * not really inside the careers upload root — this is what keeps the file
 * streamer safe against traversal from a tampered database value.
 */
function ep_careers_file_abs_path(string $relPath): string
{
    $relPath = trim(str_replace('\\', '/', $relPath));
    if ($relPath === '' || str_contains($relPath, '..')) {
        return '';
    }
    if (!str_starts_with($relPath, 'uploads/careers/')) {
        return '';
    }
    $real = realpath(dirname(__DIR__) . '/' . $relPath);
    $root = realpath(ep_careers_upload_root());
    if ($real === false || $root === false) {
        return '';
    }
    $real = str_replace('\\', '/', $real);
    $root = str_replace('\\', '/', $root);
    return str_starts_with($real, $root . '/') ? $real : '';
}

function ep_careers_delete_file(string $relPath): void
{
    $abs = ep_careers_file_abs_path($relPath);
    if ($abs !== '' && is_file($abs)) {
        @unlink($abs);
    }
}

/**
 * Detects the real MIME type by inspecting the file's contents with
 * finfo_file(). The browser-supplied type and the filename extension are
 * never trusted on their own — that is exactly how a PHP script gets
 * uploaded wearing a .jpg extension.
 */
function ep_careers_detect_mime(string $tmpPath): string
{
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $mime = finfo_file($finfo, $tmpPath);
            finfo_close($finfo);
            if (is_string($mime) && $mime !== '') {
                return strtolower($mime);
            }
        }
    }
    if (function_exists('mime_content_type')) {
        $mime = @mime_content_type($tmpPath);
        if (is_string($mime) && $mime !== '') {
            return strtolower($mime);
        }
    }
    return '';
}

/** Random, non-guessable storage filename — the original name is never used on disk. */
function ep_careers_random_filename(string $ext): string
{
    return date('Ymd') . '-' . bin2hex(random_bytes(16)) . '.' . $ext;
}

/** Safe display/download filename derived from the applicant's original name. */
function ep_careers_safe_display_name(string $original, string $ext): string
{
    $base = (string) preg_replace('/[^A-Za-z0-9 _.-]+/', '', pathinfo($original, PATHINFO_FILENAME));
    $base = trim((string) preg_replace('/\s+/', ' ', $base));
    if ($base === '') {
        $base = 'resume';
    }
    return mb_substr($base, 0, 80) . '.' . $ext;
}

/**
 * Validates and stores an uploaded résumé. The declared extension, the MIME
 * type detected from the file's contents, and its magic bytes must all agree —
 * no single one of them is trusted on its own.
 *
 * @param array<string, mixed>|null $file
 * @return array{ok: bool, error: string, path?: string, name?: string, mime?: string, size?: int}
 */
function ep_careers_store_resume(?array $file): array
{
    $maxBytes = 5 * 1024 * 1024;

    if (!$file || !is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'error' => 'Please attach your résumé (PDF, DOC or DOCX).'];
    }
    $err = (int) ($file['error'] ?? UPLOAD_ERR_OK);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return ['ok' => false, 'error' => 'Your résumé is too large. The maximum size is 5 MB.'];
    }
    if ($err !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Your résumé could not be uploaded. Please try again.'];
    }

    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['ok' => false, 'error' => 'Your résumé could not be uploaded. Please try again.'];
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size < 1) {
        return ['ok' => false, 'error' => 'Your résumé file appears to be empty.'];
    }
    if ($size > $maxBytes) {
        return ['ok' => false, 'error' => 'Your résumé is too large. The maximum size is 5 MB.'];
    }

    $originalName = (string) ($file['name'] ?? '');
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if (!in_array($ext, ['pdf', 'doc', 'docx'], true)) {
        return ['ok' => false, 'error' => 'Résumés must be a PDF, DOC or DOCX file.'];
    }

    // Server-side MIME check against the real contents. Each extension has an
    // explicit allow-list of the types servers actually report for it.
    $mime = ep_careers_detect_mime($tmp);
    $allowedByExt = [
        'pdf' => ['application/pdf'],
        'doc' => ['application/msword', 'application/vnd.ms-office', 'application/x-ole-storage', 'application/octet-stream'],
        'docx' => [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/zip',
        ],
    ];
    if (!in_array($mime, $allowedByExt[$ext], true)) {
        return ['ok' => false, 'error' => 'That file does not look like a valid ' . strtoupper($ext) . ' document.'];
    }

    // Magic-byte check on top of finfo — this is what actually rules out a
    // script or image renamed to .pdf/.docx.
    $head = (string) @file_get_contents($tmp, false, null, 0, 8);
    $magicOk = ($ext === 'pdf' && str_starts_with($head, '%PDF-'))
        || ($ext === 'docx' && str_starts_with($head, "PK\x03\x04"))
        || ($ext === 'doc' && str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"));
    if (!$magicOk) {
        return ['ok' => false, 'error' => 'That file does not look like a valid ' . strtoupper($ext) . ' document.'];
    }

    ep_careers_ensure_upload_dirs();
    $storedName = ep_careers_random_filename($ext);
    $absPath = ep_careers_cv_dir() . '/' . $storedName;
    if (!move_uploaded_file($tmp, $absPath)) {
        return ['ok' => false, 'error' => 'Your résumé could not be saved. Please try again.'];
    }
    @chmod($absPath, 0644);

    static $canonicalMime = [
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    return [
        'ok' => true,
        'error' => '',
        'path' => 'uploads/careers/cv/' . $storedName,
        'name' => ep_careers_safe_display_name($originalName, $ext),
        'mime' => $canonicalMime[$ext],
        'size' => $size,
    ];
}

/**
 * Validates and stores the applicant's profile photo (required, spec 7.4).
 *
 * JPG or PNG only, 2 MB maximum. The image is re-encoded through GD to a
 * 400x400 JPEG, so anything the original file carried besides pixels — an
 * appended script, a polyglot header, EXIF payload — is discarded rather
 * than merely rejected.
 *
 * @param array<string, mixed>|null $file
 * @return array{ok: bool, error: string, path?: string}
 */
function ep_careers_store_photo(?array $file): array
{
    $maxBytes = 2 * 1024 * 1024;

    if (!$file || !is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'error' => 'Please attach a profile photo (JPG or PNG).'];
    }
    $err = (int) ($file['error'] ?? UPLOAD_ERR_OK);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return ['ok' => false, 'error' => 'Your photo is too large. The maximum size is 2 MB.'];
    }
    if ($err !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Your photo could not be uploaded. Please try again.'];
    }

    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['ok' => false, 'error' => 'Your photo could not be uploaded. Please try again.'];
    }
    $size = (int) ($file['size'] ?? 0);
    if ($size < 1) {
        return ['ok' => false, 'error' => 'Your photo file appears to be empty.'];
    }
    if ($size > $maxBytes) {
        return ['ok' => false, 'error' => 'Your photo is too large. The maximum size is 2 MB.'];
    }

    $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
        return ['ok' => false, 'error' => 'Photos must be a JPG or PNG image.'];
    }

    // The type detected from the contents must agree with the extension.
    $mime = ep_careers_detect_mime($tmp);
    $allowedByExt = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
    ];
    if (!in_array($mime, $allowedByExt[$ext], true)) {
        return ['ok' => false, 'error' => 'That file is not a valid JPG or PNG image.'];
    }
    $info = @getimagesize($tmp);
    if ($info === false || (int) $info[0] < 1 || (int) $info[1] < 1) {
        return ['ok' => false, 'error' => 'That file is not a valid image.'];
    }
    if (!in_array((int) $info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
        return ['ok' => false, 'error' => 'That file is not a valid JPG or PNG image.'];
    }

    ep_careers_ensure_upload_dirs();
    $storedName = ep_careers_random_filename('jpg');
    $absPath = ep_careers_photo_dir() . '/' . $storedName;
    if (!ep_careers_reencode_photo($tmp, $absPath)) {
        return ['ok' => false, 'error' => 'Your photo could not be processed. Please try a different image.'];
    }
    @chmod($absPath, 0644);

    return ['ok' => true, 'error' => '', 'path' => 'uploads/careers/photos/' . $storedName];
}

/**
 * Re-encodes an uploaded image to exactly 400x400 JPEG, centre-cropping the
 * longer side first so faces stay centred and no photo is stretched.
 */
function ep_careers_reencode_photo(string $sourceTmp, string $destAbs): bool
{
    if (!extension_loaded('gd')) {
        // Without GD the piggy-backed-payload risk cannot be removed by
        // re-encoding, so the photo is rejected rather than stored unverified.
        return false;
    }
    $raw = @file_get_contents($sourceTmp);
    if ($raw === false) {
        return false;
    }
    $src = @imagecreatefromstring($raw);
    if ($src === false) {
        return false;
    }
    $srcW = imagesx($src);
    $srcH = imagesy($src);
    if ($srcW < 1 || $srcH < 1) {
        imagedestroy($src);
        return false;
    }

    // Largest centred square available in the source.
    $side = min($srcW, $srcH);
    $srcX = (int) round(($srcW - $side) / 2);
    $srcY = (int) round(($srcH - $side) / 2);

    $work = imagecreatetruecolor(400, 400);
    imagefill($work, 0, 0, imagecolorallocate($work, 255, 255, 255));
    imagecopyresampled($work, $src, 0, 0, $srcX, $srcY, 400, 400, $side, $side);
    imagedestroy($src);

    ob_start();
    imagejpeg($work, null, 85);
    $blob = ob_get_clean();
    imagedestroy($work);

    return is_string($blob) && $blob !== '' && file_put_contents($destAbs, $blob) !== false;
}

/* ---------------------------------------------------------------------
 * Public form protection: CSRF, honeypot, rate limiting
 * ------------------------------------------------------------------ */

function ep_careers_csrf_token(): string
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['ep_careers_csrf'])) {
        $_SESSION['ep_careers_csrf'] = bin2hex(random_bytes(24));
    }
    return (string) $_SESSION['ep_careers_csrf'];
}

function ep_careers_verify_csrf(?string $token): bool
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $expected = (string) ($_SESSION['ep_careers_csrf'] ?? '');
    return $expected !== '' && is_string($token) && $token !== '' && hash_equals($expected, $token);
}


function ep_careers_client_ip(): string
{
    return mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/**
 * Rate limits by client IP using the applications already stored — no
 * separate counter table to keep in sync. Returns the message to show when
 * the caller should be blocked, or '' when the submission may proceed.
 */
function ep_careers_rate_limited(string $email, ?int $jobId): string
{
    global $m;
    $ip = ep_careers_client_ip();
    if ($ip === '') {
        return '';
    }

    $row = $m->rawQueryOne(
        'SELECT COUNT(*) AS c FROM ep_job_applications WHERE ip_address = ? AND applied_at >= (NOW() - INTERVAL 1 HOUR)',
        [$ip]
    );
    if ((int) ($row['c'] ?? 0) >= 3) {
        return 'You have already submitted three applications in the past hour. Please try again later.';
    }

    $row = $m->rawQueryOne(
        'SELECT COUNT(*) AS c FROM ep_job_applications WHERE ip_address = ? AND applied_at >= (NOW() - INTERVAL 1 DAY)',
        [$ip]
    );
    if ((int) ($row['c'] ?? 0) >= 15) {
        return 'The daily application limit has been reached from this connection. Please try again tomorrow.';
    }

    if ($email !== '') {
        $sql = 'SELECT COUNT(*) AS c FROM ep_job_applications WHERE email = ? AND applied_at >= (NOW() - INTERVAL 1 DAY) AND '
            . ($jobId ? 'job_id = ?' : 'job_id IS NULL');
        $row = $m->rawQueryOne($sql, $jobId ? [$email, $jobId] : [$email]);
        if ((int) ($row['c'] ?? 0) >= 1) {
            return 'We already have an application from this email address for this role. Our team will be in touch.';
        }
    }

    return '';
}

/* ---------------------------------------------------------------------
 * Submission
 * ------------------------------------------------------------------ */

/**
 * Validates and saves a public application (job-specific, or a general CV
 * when $job is null).
 *
 * @param array<string, mixed> $post   Raw $_POST
 * @param array<string, mixed> $files  Raw $_FILES
 * @param array<string, mixed>|null $job
 * @return array{ok: bool, errors: array<int, string>, values: array<string, string>, id?: int}
 */
function ep_careers_handle_submission(array $post, array $files, ?array $job): array
{
    global $m;

    $values = [];
    foreach ([
        'full_name', 'email', 'whatsapp', 'city', 'years_experience',
        'relevant_experience', 'expected_salary', 'joining_time', 'linkedin',
    ] as $field) {
        $values[$field] = trim((string) ($post[$field] ?? ''));
    }
    // Checkbox state has to survive a failed submission too.
    $values['consent'] = isset($post['consent']) ? '1' : '';

    // Admin-added custom fields — collected the same way as the fixed ones,
    // keyed separately so they can never collide with a real column name.
    $customDefs = ep_application_custom_fields();
    $values['custom'] = [];
    foreach ($customDefs as $key => $def) {
        $typeDef = ep_application_field_type($def['type']);

        if ($typeDef['upload']) {
            // Uploads arrive in $files, and there is nothing useful to keep
            // for a repopulated form -- a browser will not let us refill a
            // file input, so the applicant has to pick the file again.
            $values['custom'][$key] = $typeDef['multiple'] ? [] : '';
            continue;
        }
        if ($typeDef['multiple']) {
            $raw = $post['custom'][$key] ?? [];
            $values['custom'][$key] = is_array($raw)
                ? array_values(array_filter(array_map(
                    static function ($v): string { return trim((string) $v); },
                    $raw
                ), static function (string $v): bool { return $v !== ''; }))
                : [];
            continue;
        }
        if ($typeDef['widget'] === 'checkbox') {
            $values['custom'][$key] = isset($post['custom'][$key]) ? '1' : '';
            continue;
        }
        $values['custom'][$key] = trim((string) ($post['custom'][$key] ?? ''));
    }

    $errors = [];

    // --- Abuse checks first: never touch uploads on behalf of an obvious bot.
    if (!ep_careers_verify_csrf($post['_csrf'] ?? null)) {
        return ['ok' => false, 'errors' => ['Your session expired. Please reload the page and try again.'], 'values' => $values];
    }
    // Honeypot — a hidden field real applicants never see, let alone fill in.
    if (trim((string) ($post['website'] ?? '')) !== '') {
        return ['ok' => false, 'errors' => ['Your application could not be submitted.'], 'values' => $values];
    }
    
    // A form completed in under three seconds was not filled in by a person.
    $startedAt = (int) ($post['form_started'] ?? 0);
    if ($startedAt > 0 && (time() - $startedAt) < 3) {
        $errors[] = 'Your application was submitted too quickly. Please try again.';
    }

    // --- Field validation
    //
    // Length limits are NOT repeated here: every field's minimum, maximum,
    // input format and extra rule are enforced in one place further down,
    // from the settings the admin edits. What stays here is the per-field
    // meaning -- what counts as a valid WhatsApp number, that joining_time
    // has to be one of the offered options, and so on.
    if ($values['full_name'] === '') {
        if (ep_application_field_required('full_name')) {
            $errors[] = 'Please enter your full name.';
        }
    }

    if ($values['email'] === '') {
        if (ep_application_field_required('email')) {
            $errors[] = 'Please enter your email address.';
        }
    } elseif (!filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }
    // Stored as digits only, so wa.me links work without further cleaning.
    $whatsappDigits = (string) preg_replace('/\D+/', '', $values['whatsapp']);
    if ($whatsappDigits === '') {
        if (ep_application_field_required('whatsapp')) {
            $errors[] = 'Please enter your WhatsApp number including the country code.';
        }
    } elseif (strlen($whatsappDigits) < 9 || strlen($whatsappDigits) > 20) {
        $errors[] = 'Please enter a valid WhatsApp number including the country code.';
    }

    if ($values['linkedin'] === '') {
        if (ep_application_field_required('linkedin')) {
            $errors[] = 'Please enter your LinkedIn profile URL.';
        }
    } elseif (!filter_var($values['linkedin'], FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $values['linkedin'])) {
        $errors[] = 'Please enter a valid LinkedIn URL (starting with http:// or https://).';
    }

    if ($values['city'] === '') {
        if (ep_application_field_required('city')) {
            $errors[] = 'Please enter your city.';
        }
    }

    if ($values['years_experience'] === '') {
        if (ep_application_field_required('years_experience')) {
            $errors[] = 'Please enter your years of experience.';
        }
    }

    if ($values['relevant_experience'] === '') {
        if (ep_application_field_required('relevant_experience')) {
            $errors[] = 'Please describe your relevant experience.';
        }
    }

    $expectedSalary = null;
    if ($values['expected_salary'] === '') {
        if (ep_application_field_required('expected_salary')) {
            $errors[] = 'Please enter your expected salary.';
        }
    } else {
        $digits = (string) preg_replace('/\D+/', '', $values['expected_salary']);
        if ($digits === '' || (int) $digits < 1) {
            $errors[] = 'Please enter your expected salary as a number.';
        } elseif ((int) $digits > 100000000) {
            $errors[] = 'Please enter a realistic expected salary.';
        } else {
            $expectedSalary = (int) $digits;
        }
    }

    // Joining time is a fixed dropdown — anything else is rejected.
    if ($values['joining_time'] === '') {
        if (ep_application_field_required('joining_time')) {
            $errors[] = 'Please choose how soon you can join.';
        }
    } elseif (!in_array($values['joining_time'], ep_application_field_defs()['joining_time']['options'], true)) {
        $errors[] = 'Please choose a valid option for how soon you can join.';
        $values['joining_time'] = '';
    }

    if (ep_application_field_required('consent') && $values['consent'] !== '1') {
        $errors[] = 'Please agree to EduPortal storing your information for recruitment purposes.';
    }

    // Custom fields, in definition order. What a type means -- whether it
    // holds one answer or several, whether it comes from a fixed list, what
    // it is checked against -- all comes from the type registry, so a new
    // type does not need a new branch here.
    //
    // Uploads are the exception: they are handled with the résumé and photo
    // further down, once everything else is known good, so a later failure
    // does not leave orphaned files on disk.
    $customClean = [];
    foreach ($customDefs as $key => $def) {
        $typeDef = ep_application_field_type($def['type']);
        $label = (string) $def['label'];

        if ($typeDef['upload']) {
            continue;
        }

        $val = $values['custom'][$key];
        $isRequired = ep_application_field_required($key);

        // --- Several answers (checkboxes) ----------------------------------
        if ($typeDef['multiple']) {
            if ($val === []) {
                if ($isRequired) {
                    $errors[] = 'Please choose at least one option for "' . $label . '".';
                }
                continue;
            }
            $choices = ep_application_type_options($def['type'], $def['options']);
            foreach ($val as $one) {
                if (!in_array($one, $choices, true)) {
                    $errors[] = 'Please choose valid options for "' . $label . '".';
                    continue 2;
                }
            }
            $customClean[$key] = array_values($val);
            continue;
        }

        // --- One answer ------------------------------------------------------
        if ($val === '') {
            if ($isRequired) {
                $errors[] = 'Please fill in "' . $label . '".';
            }
            continue;
        }

        // A value from a fixed list has to be on that list. Without this an
        // applicant could post anything at all for a dropdown.
        if ($typeDef['options'] || $typeDef['builtin'] !== '') {
            $choices = ep_application_type_options($def['type'], $def['options']);
            if (!in_array($val, $choices, true)) {
                $errors[] = 'Please choose a valid option for "' . $label . '".';
                continue;
            }
        }

        // A WhatsApp number is stored as digits, the same as the core one, so
        // a wa.me link works without further cleaning.
        if ($typeDef['digits']) {
            $digits = (string) preg_replace('/\D+/', '', $val);
            if (strlen($digits) < 9 || strlen($digits) > 20) {
                $errors[] = 'Please enter a valid number for "' . $label . '", including the country code.';
                continue;
            }
            $val = $digits;
        }

        // Format, length and rule checks are shared with the core fields and
        // run in the block below, from the settings the admin edits.
        $customClean[$key] = $val;
    }

    // --- Per-field rules from the Edit dialog -------------------------------
    // Minimum/maximum length, input format and the extra validation rule, for
    // core and custom fields alike. The browser is given the matching
    // attributes as a convenience, but this is what actually enforces them:
    // a direct POST skips the browser entirely.
    //
    // Only fields that are actually on the form are checked. A hidden field
    // cannot be filled in by an applicant, so holding them to its rules would
    // reject submissions over a value they were never shown.
    $fieldDefs = ep_application_field_defs();
    foreach ($fieldDefs as $key => $def) {
        if (!ep_application_field_active($key)) {
            continue;
        }
        $typeDef = ep_application_field_type((string) $def['type']);

        // A list of answers and an upload are both checked where they are
        // collected -- against the option list, or against the upload rules.
        // There is no single string here to hold to a length or a format.
        if ($typeDef['multiple'] || $typeDef['upload']) {
            continue;
        }

        // Prefer the cleaned value where the loop above produced one (a
        // WhatsApp number is digits by this point), so the length that gets
        // checked is the length that gets stored.
        if (array_key_exists($key, $customClean)) {
            $val = (string) $customClean[$key];
        } elseif (array_key_exists($key, $values)) {
            $val = (string) $values[$key];
        } else {
            $val = (string) ($values['custom'][$key] ?? '');
        }

        foreach (ep_application_validate_value($key, (string) $def['label'], $val) as $error) {
            $errors[] = $error;
        }
    }

    $jobId = $job ? (int) $job['id'] : null;

    if (!$errors) {
        $limitError = ep_careers_rate_limited(mb_strtolower($values['email']), $jobId);
        if ($limitError !== '') {
            $errors[] = $limitError;
        }
    }

    if ($errors) {
        return ['ok' => false, 'errors' => $errors, 'values' => $values];
    }

    // --- Files last, once everything else is known good.
    //
    // A file that was actually sent is always validated for real content
    // (a genuine PDF, a genuine image) whatever the config says — "optional"
    // means the applicant may skip it, never that a bad file is let through.
    $resumeSent = !empty($files['resume'])
        && (int) ($files['resume']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    $photoSent = !empty($files['photo'])
        && (int) ($files['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

    $resume = null;
    if ($resumeSent) {
        $resume = ep_careers_store_resume($files['resume']);
        if (!$resume['ok']) {
            return ['ok' => false, 'errors' => [$resume['error']], 'values' => $values];
        }
    } elseif (ep_application_field_required('resume')) {
        return ['ok' => false, 'errors' => ['Please attach your résumé (PDF, DOC or DOCX).'], 'values' => $values];
    }

    $photo = null;
    if ($photoSent) {
        $photo = ep_careers_store_photo($files['photo']);
        if (!$photo['ok']) {
            ep_careers_delete_file((string) ($resume['path'] ?? ''));
            return ['ok' => false, 'errors' => [$photo['error']], 'values' => $values];
        }
    } elseif (ep_application_field_required('photo')) {
        ep_careers_delete_file((string) ($resume['path'] ?? ''));
        return ['ok' => false, 'errors' => ['Please attach a profile photo (JPG or PNG).'], 'values' => $values];
    }

    // Uploads from admin-added file fields, same ordering rule as above: they
    // are stored last, and anything already written is removed if one fails,
    // so a rejected application never leaves files behind.
    $customFiles = [];
    foreach ($customDefs as $key => $def) {
        $typeDef = ep_application_field_type($def['type']);
        if (!$typeDef['upload']) {
            continue;
        }
        $label = (string) $def['label'];
        $sent = ep_careers_extract_uploads($files, $key, (bool) $typeDef['multiple']);

        if ($sent === []) {
            if (ep_application_field_required($key)) {
                ep_careers_cleanup_uploads($resume, $photo, $customFiles);
                return ['ok' => false, 'errors' => ['Please attach a file for "' . $label . '".'], 'values' => $values];
            }
            continue;
        }

        $stored = [];
        foreach ($sent as $one) {
            $result = ep_careers_store_custom_file($one, $label);
            if (!$result['ok']) {
                foreach ($stored as $s) {
                    ep_careers_delete_file((string) $s['path']);
                }
                ep_careers_cleanup_uploads($resume, $photo, $customFiles);
                return ['ok' => false, 'errors' => [$result['error']], 'values' => $values];
            }
            $stored[] = ['path' => $result['path'], 'name' => $result['name'], 'size' => $result['size']];
        }

        $customFiles[$key] = $stored;
        // Stored alongside the typed answers, so one extra_fields record holds
        // everything an admin-added field collected.
        $customClean[$key] = $typeDef['multiple'] ? $stored : $stored[0];
    }

    $data = [
        'job_id' => $jobId,
        'job_title_snapshot' => $job ? (string) $job['title'] : 'General Application',
        'full_name' => $values['full_name'],
        'email' => mb_strtolower($values['email']),
        'whatsapp' => $whatsappDigits,
        'city' => $values['city'],
        'photo' => (string) ($photo['path'] ?? ''),
        'resume' => (string) ($resume['path'] ?? ''),
        'years_experience' => $values['years_experience'],
        'relevant_experience' => $values['relevant_experience'],
        'expected_salary' => $expectedSalary,
        'joining_time' => $values['joining_time'],
        'linkedin' => $values['linkedin'],
        'extra_fields' => $customClean ? json_encode($customClean, JSON_UNESCAPED_UNICODE) : null,
        'status' => 'New',
        // When they ticked the consent box — a consent record with no
        // timestamp is not worth much if it is ever questioned.
        // The database's clock, the same one that fills applied_at. PHP and
        // MySQL are configured with different time zones here, so a PHP date()
        // put every consent record hours away from the application it belongs
        // to -- and a consent record's time is the one that has to hold up.
        'consent_at' => $m->now(),
        'resume_original_name' => (string) ($resume['name'] ?? ''),
        'resume_mime' => (string) ($resume['mime'] ?? ''),
        'resume_size' => (int) ($resume['size'] ?? 0),
        'source_page' => mb_substr((string) ($post['source_page'] ?? ''), 0, 190),
        'ip_address' => ep_careers_client_ip(),
        'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
    ];

    $id = $m->insert('ep_job_applications', $data);
    if (!$id) {
        ep_careers_cleanup_uploads($resume, $photo, $customFiles);
        return ['ok' => false, 'errors' => ['We could not save your application. Please try again.'], 'values' => $values];
    }

    // Invalidate the challenge and the token so neither can be replayed.
    unset($_SESSION['ep_careers_csrf']);

    ep_webhook_emit('job_application.created', (int) $id);
    ep_careers_notify_hr((int) $id, $data, $job);
    ep_careers_confirm_to_applicant($data, $job);

    return ['ok' => true, 'errors' => [], 'values' => [], 'id' => (int) $id];
}

/**
 * Confirms receipt to the applicant, using the same MysqliDb::htmlmail helper
 * as the HR notification. Silent on failure — a mail problem must never make
 * an already-saved application look like it failed.
 *
 * @param array<string, mixed> $data
 * @param array<string, mixed>|null $job
 */
function ep_careers_confirm_to_applicant(array $data, ?array $job): void
{
    global $m;

    $to = trim((string) ($data['email'] ?? ''));
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return;
    }

    $siteName = ep_setting('site_name', 'EduPortal');
    $role = (string) $data['job_title_snapshot'];
    $isGeneral = $job === null;
    $firstName = trim((string) $data['full_name']);
    $firstName = $firstName !== '' ? explode(' ', $firstName)[0] : 'there';

    $intro = $isGeneral
        ? 'Thank you for sending us your CV. We have received it and it is now on file with our HR team.'
        : 'Thank you for applying for the <strong>' . ep_h($role) . '</strong> role. We have received your application.';

    $html = '<div style="font-family:Arial,sans-serif;font-size:14px;color:#1a1a1a">'
        . '<h2 style="margin:0 0 12px">We have received your application</h2>'
        . '<p>Hello ' . ep_h($firstName) . ',</p>'
        . '<p>' . $intro . '</p>'
        . '<p>Our HR team reviews every application. If your profile matches what we are looking for, '
        . 'we will contact you on the email address or WhatsApp number you provided.</p>'
        . '<p style="color:#666;font-size:13px">Please do not reply to this message — it was sent automatically.</p>'
        . '<p style="margin-top:20px">— ' . ep_h($siteName) . ' HR</p>'
        . '</div>';

    // Reply-To points at whichever careers address is configured, so a reply
    // still reaches a person even though this is an automated send.
    $headers = '';
    foreach ([
        (string) ($job['apply_email'] ?? ''),
        (string) ep_setting('careers_notify_email', ''),
        (string) ep_setting('support_email', ''),
    ] as $candidate) {
        $candidate = trim($candidate);
        if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
            $headers = 'From: ' . $candidate . "\r\nReply-To: " . $candidate;
            break;
        }
    }

    try {
        $m->htmlmail($to, $siteName . ' — we have received your application', $html, $headers);
    } catch (Throwable $e) {
        error_log('[EduPortal] Careers applicant confirmation email failed: ' . $e->getMessage());
    }
}

/**
 * Notifies HR of a new application using the project's existing mail helper
 * (MysqliDb::htmlmail). Silent on failure — a mail problem must never lose
 * an application that has already been saved.
 *
 * @param array<string, mixed> $data
 * @param array<string, mixed>|null $job
 */
function ep_careers_notify_hr(int $applicationId, array $data, ?array $job): void
{
    global $m;

    $to = '';
    foreach ([
        (string) ($job['apply_email'] ?? ''),
        (string) ep_setting('careers_notify_email', ''),
        (string) ep_setting('support_email', ''),
    ] as $candidate) {
        $candidate = trim($candidate);
        if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
            $to = $candidate;
            break;
        }
    }
    if ($to === '') {
        return;
    }

    $role = (string) $data['job_title_snapshot'];
    $rows = [
        'Role' => $role,
        'Name' => $data['full_name'],
        'Email' => $data['email'],
        'WhatsApp' => $data['whatsapp'],
        'City' => $data['city'],
        'Experience' => $data['years_experience'],
        'Expected salary' => $data['expected_salary'] !== null ? number_format((int) $data['expected_salary']) : '',
        'Can join' => $data['joining_time'],
    ];
    // Answers to admin-added fields, read through the same display the
    // application page uses, so HR sees them without having to log in.
    foreach (ep_careers_extra_fields_display(['extra_fields' => $data['extra_fields'] ?? null]) as $label => $value) {
        if (!isset($rows[$label])) {
            $rows[$label] = $value;
        }
    }

    $html = '<h2 style="font-family:Arial,sans-serif">New job application</h2>'
        . '<table cellpadding="6" style="font-family:Arial,sans-serif;font-size:14px">';
    foreach ($rows as $label => $value) {
        if (trim((string) $value) === '') {
            continue;
        }
        $html .= '<tr><td style="color:#666">' . ep_h($label) . '</td><td><strong>' . ep_h((string) $value) . '</strong></td></tr>';
    }
    $html .= '</table><p style="font-family:Arial,sans-serif;font-size:14px">Résumé and photo are available in the admin panel: '
        . '<a href="' . ep_h(rtrim((string) (defined('ADMIN') ? ADMIN : ''), '/') . '/job-applications.php?view=' . $applicationId) . '">Application #' . $applicationId . '</a></p>';

    try {
        $m->htmlmail($to, 'New application: ' . $role . ' — ' . $data['full_name'], $html, 'From: ' . $to);
    } catch (Throwable $e) {
        error_log('[EduPortal] Careers notification email failed: ' . $e->getMessage());
    }
}

/**
 * Technical input attributes per core field.
 *
 * These stay in code on purpose: maxlength, autocomplete tokens and accept
 * lists are engineering detail tied to the database columns and the upload
 * validation, not something an admin should be able to break from a form. The
 * admin owns label, hint, state and order; this owns how the input behaves.
 *
 * @return array<string, array<string, string>>
 */
function ep_application_field_attrs(): array
{
    // The fixed part: things the admin has no reason to edit, like which file
    // types an upload accepts or what a browser should autofill. These come
    // from the type first, so a custom field gets them too, then from the
    // per-field defaults where a built-in field wants something different.
    $fixed = [];
    foreach (ep_application_field_defs() as $key => $def) {
        $typeDef = ep_application_field_type((string) $def['type']);
        foreach (['autocomplete', 'accept', 'inputmode', 'rows'] as $k) {
            if ((string) $typeDef[$k] !== '') {
                $fixed[$key][$k] = (string) $typeDef[$k];
            }
        }
    }
    foreach (ep_application_field_attr_defaults() as $key => $attrs) {
        foreach (['autocomplete', 'accept', 'inputmode', 'rows'] as $k) {
            if (isset($attrs[$k])) {
                $fixed[$key][$k] = (string) $attrs[$k];
            }
        }
    }

    // The editable part, from the Edit dialog. These mirror the server-side
    // checks in ep_application_validate_value() -- they are here so the browser
    // can help the applicant, NOT as the enforcement.
    // Length and format attributes only make sense on a typed-in value. A
    // file, checkbox or dropdown takes none of them, and maxlength on an
    // <input type="file"> is meaningless markup. The registry says which is
    // which.
    $defs = ep_application_field_defs();

    $out = [];
    foreach (ep_application_field_settings() as $key => $s) {
        $row = $fixed[$key] ?? [];
        $isTyped = (bool) ep_application_field_type((string) ($defs[$key]['type'] ?? 'text'))['text'];

        $typeDef = ep_application_field_type((string) ($defs[$key]['type'] ?? 'text'));
        if ($isTyped && $s['placeholder'] !== '') {
            $row['placeholder'] = $s['placeholder'];
        } elseif ($isTyped && (string) $typeDef['placeholder'] !== '') {
            $row['placeholder'] = (string) $typeDef['placeholder'];
        }
        if ($isTyped) {
            $ceiling = ep_application_field_max_ceiling($key);
            $max = $s['maxlength'] !== '' ? min((int) $s['maxlength'], $ceiling) : $ceiling;
            if ($max > 0) {
                $row['maxlength'] = (string) $max;
            }
            if ($s['minlength'] !== '') {
                $row['minlength'] = $s['minlength'];
            }
            if ($s['pattern'] !== '') {
                $row['pattern'] = $s['pattern'];
            }
        }
        $out[$key] = $row;
    }
    return $out;
}

/**
 * Field keys in the order the public form should render them.
 *
 * Order is stored as a plain JSON list under application_field_order. It is
 * reconciled against the live field list every time rather than trusted
 * blindly: a key that no longer exists is dropped, and a field added since the
 * order was saved (a new custom field, or a new core field in a later release)
 * is appended rather than silently vanishing from the form.
 *
 * @return array<int, string>
 */
function ep_application_field_order(): array
{
    $rows = ep_application_field_rows();
    $keys = array_keys(ep_application_field_defs());
    $pos = array_flip($keys);

    usort($keys, static function ($a, $b) use ($rows, $pos) {
        $sa = isset($rows[$a]) ? (int) $rows[$a]['sort_order'] : PHP_INT_MAX;
        $sb = isset($rows[$b]) ? (int) $rows[$b]['sort_order'] : PHP_INT_MAX;
        return $sa !== $sb ? $sa <=> $sb : $pos[$a] <=> $pos[$b];
    });
    return $keys;
}

/**
 * Everything the public form needs to render one field, in admin order.
 *
 * Merging here is what makes the admin panel authoritative: label and hint come
 * from the saved overrides via ep_application_field_defs(), state from
 * ep_application_fields(), order from ep_application_field_order(). The public
 * template renders this list and nothing else, so it cannot drift from what the
 * admin screen shows.
 *
 * @return array<int, array<string, mixed>>
 */
function ep_application_ordered_fields(bool $visibleOnly = true): array
{
    $defs     = ep_application_field_defs();
    $states   = ep_application_fields();
    $attrs    = ep_application_field_attrs();
    $settings = ep_application_field_settings();

    // The public form is built from the active, undeleted rows in their
    // saved order -- ep_application_public_field_keys() is that query. The
    // builder asks for every field, hidden ones included.
    $keys = $visibleOnly ? ep_application_public_field_keys() : ep_application_field_order();

    $out = [];
    foreach ($keys as $key) {
        if (!isset($defs[$key])) {
            continue;   // a row of a type this version cannot render
        }
        $state  = $states[$key] ?? 'hidden';
        $active = ep_application_field_active($key);
        if ($visibleOnly && !$active) {
            continue;
        }
        $def = $defs[$key];
        $out[] = [
            'key'      => $key,
            'label'    => (string) $def['label'],
            'hint'     => (string) $def['hint'],
            'type'     => (string) $def['type'],
            'core'     => (bool) ($def['core'] ?? true),
            'lock'     => $def['lock'] ?? null,
            'options'  => $def['options'] ?? [],
            'state'    => $state,
            'active'   => $active,
            'required' => $active && $state === 'required',
            'attrs'    => $attrs[$key] ?? [],
            'width'    => $settings[$key]['width'] ?? 'half',
            'css'      => $settings[$key]['css'] ?? '',
            'default'  => $settings[$key]['default'] ?? '',
        ];
    }
    return $out;
}

/**
 * Persist a new field order. Unknown keys are ignored and missing ones are
 * appended by ep_application_field_order(), so a stale POST cannot drop a
 * field off the form.
 */
function ep_application_save_field_order(array $keys): void
{
    $defs = ep_application_field_defs();
    $clean = [];
    foreach ($keys as $key) {
        $key = (string) $key;
        if (isset($defs[$key]) && !in_array($key, $clean, true)) {
            $clean[] = $key;
        }
    }
    // Anything not in the list keeps its place after the listed fields,
    // rather than vanishing from the form.
    foreach (array_keys($defs) as $key) {
        if (!in_array($key, $clean, true)) {
            $clean[] = $key;
        }
    }

    $db = $GLOBALS['db'];
    $stmt = $db->prepare('UPDATE ep_application_form_fields SET sort_order = ? WHERE field_key = ?');
    $db->begin_transaction();
    foreach ($clean as $i => $key) {
        $stmt->bind_param('is', $i, $key);
        ep_application_exec($stmt);
    }
    $db->commit();
    $stmt->close();
    ep_application_form_changed();
}

/**
 * Active / disabled state for every field.
 *
 * This is a separate axis from required/optional on purpose. The original
 * model had one three-way state (required | optional | hidden), which meant
 * hiding a field ERASED whether it had been required -- re-enabling it later
 * lost the choice. Status and requirement are now independent, so a disabled
 * field keeps its requirement setting in the database and comes back exactly
 * as it was left.
 *
 * Stored as application_field_active: {"field_key": true|false}.
 *
 * Migration is automatic and needs no SQL: any field not present in that
 * setting falls back to its legacy state, where 'hidden' means disabled.
 *
 * @return array<string, bool>
 */
function ep_application_field_active_map(): array
{
    if (isset($GLOBALS['_ep_app_active_cache'])) {
        return $GLOBALS['_ep_app_active_cache'];
    }

    $rows = ep_application_field_rows();
    $out = [];
    foreach (array_keys(ep_application_field_defs()) as $key) {
        $out[$key] = !isset($rows[$key]) || (string) $rows[$key]['status'] !== 'Hidden';
    }

    // Consent is a legal record, not a preference -- it cannot be switched off.
    $out['consent'] = true;

    // HR has to be able to reach an applicant. If neither contact field is
    // active the form can produce an application nobody can answer, so email
    // is forced back on rather than silently allowing that.
    if (empty($out['email']) && empty($out['whatsapp'])) {
        $out['email'] = true;
    }

    $GLOBALS['_ep_app_active_cache'] = $out;
    return $out;
}

/** Is this field switched on for the public form? */
function ep_application_field_active(string $field): bool
{
    return ep_application_field_active_map()[$field] ?? false;
}

/**
 * Persist the active/disabled map. Keys that are not real fields are ignored,
 * and the guards in ep_application_field_active_map() still apply on read, so
 * a bad POST cannot switch off consent or every means of contact.
 *
 * @param array<string, bool> $map
 */
function ep_application_save_field_active(array $map): void
{
    foreach (array_keys(ep_application_field_defs()) as $key) {
        ep_application_field_update($key, ['status' => !empty($map[$key]) ? 'Active' : 'Hidden']);
    }
}

/* ---------------------------------------------------------------------
 * Per-field settings (the Edit dialog)
 *
 * Everything an admin can change about one field beyond its label, hint,
 * requirement and status: placeholder, default value, width, CSS class,
 * length limits, an input format and a validation rule.
 *
 * Stored as application_field_settings:
 *   {"field_key": {"placeholder": "...", "maxlength": "150", ...}}
 *
 * Anything absent falls back to ep_application_field_attr_defaults(), which
 * is what the form used before this screen existed -- so an install that
 * never opens the Edit dialog behaves exactly as it did.
 * ------------------------------------------------------------------ */

/** Width choices for a field, as grid classes on the public form. */
function ep_application_field_widths(): array
{
    return [
        'half' => 'Half width',
        'full' => 'Full width',
    ];
}

/**
 * Validation rules that can be applied on top of the field's type.
 * The key is stored; the value is what the admin sees.
 */
function ep_application_field_rules(): array
{
    return [
        ''        => 'No extra rule',
        'email'   => 'Must be an email address',
        'url'     => 'Must be a URL (http:// or https://)',
        'tel'     => 'Must be a phone number',
        'numeric' => 'Must be a number',
        'integer' => 'Must be a whole number',
        'alpha'   => 'Letters and spaces only',
        'alnum'   => 'Letters, numbers and spaces only',
    ];
}

/**
 * The longest value each field can actually store, from the database column
 * it is written to. The Edit dialog cannot raise a maximum past this and
 * validation enforces it regardless of what is configured -- otherwise MySQL
 * would silently truncate an applicant's answer, or reject the insert.
 *
 * Custom fields share the extra_fields column, so they get a sane cap
 * rather than the column's full 64 KB.
 */
function ep_application_field_max_ceiling(string $field, string $typeHint = ''): int
{
    $columns = [
        'full_name'           => 150,
        'email'               => 150,
        'whatsapp'            => 20,
        'city'                => 100,
        'years_experience'    => 20,
        'joining_time'        => 50,
        'linkedin'            => 300,
        'expected_salary'     => 20,
        'relevant_experience' => 5000,
    ];
    if (isset($columns[$field])) {
        return $columns[$field];
    }

    // A custom field. These share extra_fields, and keep the limits they
    // have always been held to: a paragraph for a textarea, one line
    // otherwise. $typeHint covers a field being created, which is not in the
    // stored list yet and so cannot be looked up.
    $custom = ep_application_custom_fields();
    $type = $typeHint !== '' ? $typeHint : (string) ($custom[$field]['type'] ?? '');
    $widget = (string) ep_application_field_type($type)['widget'];
    return $widget === 'textarea' ? 3000 : 190;
}

/** The settings keys an admin can edit, and their empty value. */
function ep_application_field_setting_keys(): array
{
    return [
        'placeholder' => '',
        'default'     => '',
        'css'         => '',
        'width'       => '',
        'minlength'   => '',
        'maxlength'   => '',
        'pattern'     => '',
        'rule'        => '',
    ];
}

/**
 * The built-in attributes each field started life with. These are the
 * fallbacks behind the Edit dialog, not a second source of truth: anything
 * the admin saves wins.
 */
function ep_application_field_attr_defaults(): array
{
    return [
        'full_name'           => ['maxlength' => '150', 'autocomplete' => 'name'],
        'email'               => ['maxlength' => '150', 'autocomplete' => 'email'],
        'whatsapp'            => ['maxlength' => '20',  'autocomplete' => 'tel', 'placeholder' => '923001234567'],
        'city'                => ['maxlength' => '100', 'autocomplete' => 'address-level2'],
        'photo'               => ['accept' => '.jpg,.jpeg,.png,image/jpeg,image/png'],
        'resume'              => ['accept' => '.pdf,.doc,.docx,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'years_experience'    => ['maxlength' => '20',  'placeholder' => 'e.g. 3 years'],
        'relevant_experience' => ['maxlength' => '5000', 'rows' => '5', 'placeholder' => 'Briefly describe the experience most relevant to {role}.'],
        'expected_salary'     => ['maxlength' => '20',  'placeholder' => 'e.g. 150000', 'inputmode' => 'numeric'],
        'linkedin'            => ['maxlength' => '300', 'placeholder' => 'https://linkedin.com/in/…'],
    ];
}

/**
 * Every field's saved settings, merged over its defaults.
 *
 * @return array<string, array<string, string>>
 */
function ep_application_field_settings(): array
{
    if (isset($GLOBALS['_ep_app_fieldset_cache'])) {
        return $GLOBALS['_ep_app_fieldset_cache'];
    }

    $rows = ep_application_field_rows();
    $defaultAttrs = ep_application_field_attr_defaults();
    $blank = ep_application_field_setting_keys();
    $widths = ep_application_field_widths();
    $rules = ep_application_field_rules();

    // Setting name => column. NULL in a column means "never set", so the
    // field's built-in default applies -- the same as a missing key did.
    $columns = [
        'placeholder' => 'placeholder', 'default' => 'default_value', 'css' => 'css_class',
        'width' => 'field_width', 'minlength' => 'min_length', 'maxlength' => 'max_length',
        'pattern' => 'input_pattern', 'rule' => 'validation_rule',
    ];

    $out = [];
    foreach (ep_application_field_defs() as $key => $def) {
        $row = $blank;

        // Seed from the attributes this field has always had.
        $attrs = $defaultAttrs[$key] ?? [];
        foreach (['placeholder', 'maxlength'] as $k) {
            if (isset($attrs[$k])) {
                $row[$k] = (string) $attrs[$k];
            }
        }
        // relevant_experience was the one field hard-coded to span the grid.
        $row['width'] = $key === 'relevant_experience' ? 'full' : 'half';
        // Consent's boxed look is a default class, so it is set -- and can be
        // changed -- like any other field's, instead of being special markup.
        if ($key === 'consent') {
            $row['css'] = 'apply-consent';
        }

        if (isset($rows[$key])) {
            foreach ($columns as $k => $col) {
                $v = $rows[$key][$col];
                if ($v === null) {
                    continue;
                }
                // A stored 0 is "no limit", which the settings spell ''.
                if ($k === 'minlength' || $k === 'maxlength') {
                    $v = (int) $v === 0 ? '' : (string) (int) $v;
                }
                $row[$k] = (string) $v;
            }
        }
        if (!isset($widths[$row['width']])) {
            $row['width'] = 'half';
        }
        if (!array_key_exists($row['rule'], $rules)) {
            $row['rule'] = '';
        }
        $out[$key] = $row;
    }

    $GLOBALS['_ep_app_fieldset_cache'] = $out;
    return $out;
}

/** One field's settings, merged over its defaults. */
function ep_application_field_setting(string $field): array
{
    return ep_application_field_settings()[$field] ?? ep_application_field_setting_keys();
}

/**
 * Persist one field's settings.
 *
 * @param array<string, string> $values
 */
function ep_application_save_field_setting(string $field, array $values): void
{
    $str = static function (string $k) use ($values): string {
        return (string) ($values[$k] ?? '');
    };
    $len = static function (string $k) use ($values): int {
        $v = trim((string) ($values[$k] ?? ''));
        return $v === '' ? 0 : max(0, min(65535, (int) $v));
    };
    ep_application_field_update($field, [
        'placeholder'     => $str('placeholder'),
        'default_value'   => $str('default'),
        'css_class'       => $str('css'),
        'field_width'     => $str('width'),
        'min_length'      => $len('minlength'),
        'max_length'      => $len('maxlength'),
        'input_pattern'   => $str('pattern'),
        'validation_rule' => $str('rule'),
    ]);
}

/** Forget a field's settings, used when a custom field is deleted or renamed. */
function ep_application_forget_field_settings(string $field): void
{
    ep_application_field_update($field, [
        'placeholder' => null, 'default_value' => null, 'css_class' => null,
        'field_width' => null, 'min_length' => null, 'max_length' => null,
        'input_pattern' => null, 'validation_rule' => null,
    ]);
}

/**
 * Server-side enforcement of the length, format and rule settings.
 *
 * This runs in addition to the per-field checks that already exist, and is
 * the only thing that enforces them -- the matching minlength/maxlength/
 * pattern attributes on the public form are a convenience for the browser
 * and are trivially bypassed.
 *
 * @return array<int, string> error messages, empty when the value is fine
 */
function ep_application_validate_value(string $field, string $label, string $value): array
{
    if ($value === '') {
        return [];   // emptiness is the requirement check's business, not ours
    }

    $s = ep_application_field_setting($field);
    $errors = [];
    $len = mb_strlen($value);

    // The type carries its own rule -- an Email field is checked as an email
    // whether or not the admin also picked a rule. An explicit rule wins, so
    // the dialog can still tighten (or deliberately loosen) a type.
    $defs = ep_application_field_defs();
    $typeDef = ep_application_field_type((string) ($defs[$field]['type'] ?? 'text'));
    $rule = $s['rule'] !== '' ? $s['rule'] : (string) $typeDef['rule'];

    $ceiling = ep_application_field_max_ceiling($field);

    if ($typeDef['text']) {
        // Length and format settings only mean something for a typed-in
        // value. A date, a dropdown choice or a checkbox has a shape of its
        // own, and holding it to a character count would reject perfectly
        // valid answers.
        if ($s['minlength'] !== '' && $len < (int) $s['minlength']) {
            $errors[] = '"' . $label . '" must be at least ' . (int) $s['minlength'] . ' characters.';
        }

        // The configured maximum, never above what the column can hold. A
        // blank setting still gets the ceiling -- "no maximum" is not an
        // option when the value has to fit in a varchar.
        $max = $s['maxlength'] !== '' ? min((int) $s['maxlength'], $ceiling) : $ceiling;
        if ($max > 0 && $len > $max) {
            $errors[] = '"' . $label . '" must be ' . $max . ' characters or fewer.';
        }
    } elseif ($len > $ceiling) {
        // Not a typed-in value, but it still has to fit in the column. This
        // is the storage guard, not a setting the admin chose.
        $errors[] = 'That answer for "' . $label . '" is too long to store.';
    }

    switch ($rule) {
        case 'email':
            if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Please enter a valid email address for "' . $label . '".';
            }
            break;
        case 'url':
            if (!filter_var($value, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $value)) {
                $errors[] = 'Please enter a valid link for "' . $label . '" (starting with http:// or https://).';
            }
            break;
        case 'tel':
            if (!preg_match('/^\+?[0-9][0-9\s\-().]{6,}$/', $value)) {
                $errors[] = 'Please enter a valid phone number for "' . $label . '".';
            }
            break;
        case 'numeric':
            if (!preg_match('/^-?\d+(\.\d+)?$/', $value)) {
                $errors[] = '"' . $label . '" must be a number.';
            }
            break;
        case 'integer':
            if (!preg_match('/^-?\d+$/', $value)) {
                $errors[] = '"' . $label . '" must be a whole number.';
            }
            break;
        case 'alpha':
            if (!preg_match('/^[\p{L}\s\x27-]+$/u', $value)) {
                $errors[] = '"' . $label . '" may only contain letters.';
            }
            break;
        case 'alnum':
            if (!preg_match('/^[\p{L}\p{N}\s\x27-]+$/u', $value)) {
                $errors[] = '"' . $label . '" may only contain letters and numbers.';
            }
            break;
        case 'date':
            // What <input type="date"> posts, and what MySQL would accept.
            $d = DateTime::createFromFormat('Y-m-d', $value);
            if (!$d || $d->format('Y-m-d') !== $value) {
                $errors[] = 'Please enter a valid date for "' . $label . '".';
            }
            break;
    }

    // The same expression the browser was given, applied properly. Anchored
    // like the HTML pattern attribute is, and delimited with ~ plus an escaped
    // pattern so an admin cannot break out of it and add modifiers.
    if ($s['pattern'] !== '' && $typeDef['text'] && $errors === []) {
        $re = '~^(?:' . str_replace('~', '\~', $s['pattern']) . ')$~u';
        $ok = @preg_match($re, $value);
        if ($ok === false) {
            // A malformed expression must never silently accept everything.
            error_log('EduPortal: invalid pattern configured for application field "' . $field . '"');
            $errors[] = 'That value could not be checked. Please contact us so we can fix this form.';
        } elseif ($ok === 0) {
            $errors[] = 'Please enter "' . $label . '" in the format we expect.';
        }
    }

    return $errors;
}

/**
 * Move every stored answer for a custom field from one key to another.
 *
 * Answers live in ep_job_applications.extra_fields as JSON keyed by field
 * name, so renaming a field without this would orphan every answer already
 * collected: the admin would see the field, and nothing under it.
 *
 * Rows are rewritten one at a time rather than with a JSON function so this
 * works on the older MySQL/MariaDB builds XAMPP still ships.
 */
function ep_careers_rename_extra_field(string $oldKey, string $newKey): int
{
    global $m;

    if ($oldKey === '' || $newKey === '' || $oldKey === $newKey) {
        return 0;
    }

    $db = $GLOBALS['db'] ?? null;
    if (!$db) {
        return 0;
    }

    $res = $db->query("SELECT id, extra_fields FROM ep_job_applications WHERE extra_fields IS NOT NULL AND extra_fields <> ''");
    if (!$res) {
        return 0;
    }

    $rows = [];
    while ($row = $res->fetch_assoc()) {
        $rows[] = $row;
    }

    $moved = 0;
    foreach ($rows as $row) {
        $data = json_decode((string) $row['extra_fields'], true);
        if (!is_array($data) || !array_key_exists($oldKey, $data)) {
            continue;
        }

        // Rebuild in place so the answer keeps its position in the record.
        $rebuilt = [];
        foreach ($data as $k => $v) {
            $rebuilt[$k === $oldKey ? $newKey : $k] = $v;
        }

        $m->where('id', (int) $row['id']);
        $m->update('ep_job_applications', [
            'extra_fields' => json_encode($rebuilt, JSON_UNESCAPED_UNICODE),
        ]);
        $moved++;
    }
    unset($GLOBALS['_ep_answer_counts']);

    return $moved;
}

/**
 * Normalise a field name typed by an admin.
 *
 * Deliberately not cms_slugify(): that is for URLs, and turns every
 * underscore into a dash, so typing "interview_notes" silently produced
 * "interview-notes". A field name is an identifier -- it appears in exports
 * and in the stored answer -- so underscores are kept as typed.
 */
function ep_application_normalize_field_key(string $raw): string
{
    $key = strtolower(trim($raw));
    $key = preg_replace('/[^a-z0-9_-]+/', '_', $key);
    $key = preg_replace('/_{2,}/', '_', (string) $key);
    $key = trim((string) $key, '_-');
    return substr($key, 0, 60);
}

/**
 * Remove everything a failed submission had already written to disk.
 *
 * @param array<string, mixed>|null $resume
 * @param array<string, mixed>|null $photo
 * @param array<string, array<int, array<string, mixed>>> $customFiles
 */
function ep_careers_cleanup_uploads(?array $resume, ?array $photo, array $customFiles): void
{
    ep_careers_delete_file((string) ($resume['path'] ?? ''));
    ep_careers_delete_file((string) ($photo['path'] ?? ''));
    foreach ($customFiles as $stored) {
        foreach ($stored as $one) {
            ep_careers_delete_file((string) ($one['path'] ?? ''));
        }
    }
}

/** Where uploads from admin-added file fields are stored. */
function ep_careers_files_dir(): string
{
    return ep_careers_upload_root() . '/files';
}

/**
 * What an admin-added file field is allowed to receive.
 *
 * Deliberately the same discipline as the résumé and photo uploads: an
 * extension allow-list, the real MIME read from the file's contents, and a
 * magic-byte check. An admin can choose which field collects a file, but not
 * loosen what counts as one -- otherwise adding a field would be a way to
 * accept executables.
 *
 * @return array<string, array{mimes: array<int,string>, magic: array<int,string>}>
 */
function ep_careers_custom_upload_rules(): array
{
    return [
        'pdf'  => ['mimes' => ['application/pdf'], 'magic' => ['%PDF-']],
        'doc'  => ['mimes' => ['application/msword', 'application/vnd.ms-office',
                               'application/x-ole-storage', 'application/octet-stream'],
                   'magic' => ["\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"]],
        'docx' => ['mimes' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                               'application/zip'],
                   'magic' => ["PK\x03\x04"]],
        'jpg'  => ['mimes' => ['image/jpeg'], 'magic' => ["\xFF\xD8\xFF"]],
        'jpeg' => ['mimes' => ['image/jpeg'], 'magic' => ["\xFF\xD8\xFF"]],
        'png'  => ['mimes' => ['image/png'],  'magic' => ["\x89PNG\r\n\x1A\n"]],
    ];
}

/**
 * Validate and store one upload from an admin-added file field.
 *
 * @param array<string, mixed> $file one entry from $_FILES, already un-nested
 * @return array{ok: bool, error: string, path?: string, name?: string, size?: int}
 */
function ep_careers_store_custom_file(array $file, string $label): array
{
    $maxBytes = 5 * 1024 * 1024;

    $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return ['ok' => false, 'error' => 'The file for "' . $label . '" is too large. The maximum size is 5 MB.'];
    }
    if ($err !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'The file for "' . $label . '" could not be uploaded. Please try again.'];
    }

    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['ok' => false, 'error' => 'The file for "' . $label . '" could not be uploaded. Please try again.'];
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size < 1) {
        return ['ok' => false, 'error' => 'The file for "' . $label . '" appears to be empty.'];
    }
    if ($size > $maxBytes) {
        return ['ok' => false, 'error' => 'The file for "' . $label . '" is too large. The maximum size is 5 MB.'];
    }

    $originalName = (string) ($file['name'] ?? '');
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $rules = ep_careers_custom_upload_rules();
    if (!isset($rules[$ext])) {
        return ['ok' => false, 'error' => '"' . $label . '" accepts PDF, DOC, DOCX, JPG or PNG files only.'];
    }

    $mime = ep_careers_detect_mime($tmp);
    if (!in_array($mime, $rules[$ext]['mimes'], true)) {
        return ['ok' => false, 'error' => 'That file does not look like a valid ' . strtoupper($ext) . ' file.'];
    }

    $head = (string) @file_get_contents($tmp, false, null, 0, 8);
    $magicOk = false;
    foreach ($rules[$ext]['magic'] as $magic) {
        if (str_starts_with($head, $magic)) {
            $magicOk = true;
            break;
        }
    }
    if (!$magicOk) {
        return ['ok' => false, 'error' => 'That file does not look like a valid ' . strtoupper($ext) . ' file.'];
    }

    ep_careers_ensure_upload_dirs();
    $dir = ep_careers_files_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $storedName = ep_careers_random_filename($ext);
    $absPath = $dir . '/' . $storedName;
    if (!move_uploaded_file($tmp, $absPath)) {
        return ['ok' => false, 'error' => 'The file for "' . $label . '" could not be saved. Please try again.'];
    }
    @chmod($absPath, 0644);

    return [
        'ok'    => true,
        'error' => '',
        'path'  => 'uploads/careers/files/' . $storedName,
        'name'  => ep_careers_safe_display_name($originalName, $ext),
        'size'  => $size,
    ];
}

/**
 * Flatten one field's entry in $_FILES into a list of single-file arrays.
 *
 * PHP presents a multiple upload as arrays-of-columns
 * ($files['custom']['name'][$key][0], ['tmp_name'][$key][0], ...), which is
 * awkward to hand to a per-file validator. This turns either shape into a
 * plain list of the usual name/type/tmp_name/error/size arrays.
 *
 * @return array<int, array<string, mixed>>
 */
function ep_careers_extract_uploads(array $files, string $key, bool $multiple): array
{
    if (!isset($files['custom']) || !is_array($files['custom'])) {
        return [];
    }
    $c = $files['custom'];
    if (!isset($c['name'][$key])) {
        return [];
    }

    $cols = ['name', 'type', 'tmp_name', 'error', 'size'];
    $out = [];

    if ($multiple && is_array($c['name'][$key])) {
        foreach (array_keys($c['name'][$key]) as $i) {
            $one = [];
            foreach ($cols as $col) {
                $one[$col] = $c[$col][$key][$i] ?? null;
            }
            if ((int) ($one['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $out[] = $one;
        }
        return $out;
    }

    $one = [];
    foreach ($cols as $col) {
        $one[$col] = $c[$col][$key] ?? null;
    }
    if (is_array($one['name'])) {
        return [];   // a list arrived for a single-file field; ignore it
    }
    if ((int) ($one['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [];
    }
    return [$one];
}

/**
 * One stored answer as readable text.
 *
 * Answers are no longer all strings: checkboxes store a list, and a file
 * field stores {path, name, size} (or a list of them). Casting either to a
 * string would print "Array", which is what the admin list and the CSV
 * export used to do.
 *
 * @param mixed $value
 */
function ep_careers_extra_field_text(string $type, $value): string
{
    $typeDef = ep_application_field_type($type);

    if ($typeDef['upload']) {
        $files = $typeDef['multiple'] ? (is_array($value) ? $value : []) : [$value];
        $names = [];
        foreach ($files as $one) {
            if (is_array($one) && ($one['name'] ?? '') !== '') {
                $names[] = (string) $one['name'];
            }
        }
        return implode(', ', $names);
    }

    if (is_array($value)) {
        // A stored upload, from a field whose definition is gone -- so the
        // type no longer says it was a file. Recognise the shape instead of
        // printing the path, the name and the byte count run together.
        if (isset($value['path'], $value['name'])) {
            return (string) $value['name'];
        }
        $parts = [];
        foreach ($value as $one) {
            $parts[] = is_array($one) && isset($one['name'])
                ? (string) $one['name']
                : (string) $one;
        }
        return implode(', ', $parts);
    }

    if ($typeDef['widget'] === 'checkbox') {
        return ((string) $value === '1') ? 'Yes' : 'No';
    }

    return (string) $value;
}

/**
 * The files stored against one application by admin-added file fields.
 *
 * Returned as a flat list so the admin screen can offer a download link per
 * file without knowing which field it came from.
 *
 * @return array<int, array{field: string, label: string, index: int, name: string, size: int}>
 */
function ep_careers_extra_field_files(array $application): array
{
    $raw = json_decode((string) ($application['extra_fields'] ?? ''), true);
    if (!is_array($raw)) {
        return [];
    }

    $defs = ep_application_answer_defs();
    $out = [];
    foreach ($raw as $key => $value) {
        $type = (string) ($defs[$key]['type'] ?? 'text');
        $typeDef = ep_application_field_type($type);
        if (!$typeDef['upload']) {
            continue;
        }
        $label = (string) ($defs[$key]['label'] ?? $key);
        $files = $typeDef['multiple'] ? (is_array($value) ? $value : []) : [$value];
        foreach (array_values($files) as $i => $one) {
            if (!is_array($one) || ($one['path'] ?? '') === '') {
                continue;
            }
            $out[] = [
                'field' => (string) $key,
                'label' => $label,
                'index' => $i,
                'name'  => (string) ($one['name'] ?? 'file'),
                'size'  => (int) ($one['size'] ?? 0),
            ];
        }
    }
    return $out;
}

/**
 * Resolve the stored path of one file an admin-added field collected.
 *
 * Takes the field key and position rather than a path, so the caller never
 * supplies a path of its own -- the same rule the résumé and photo delivery
 * follows.
 */
function ep_careers_extra_field_path(array $application, string $field, int $index): string
{
    $raw = json_decode((string) ($application['extra_fields'] ?? ''), true);
    if (!is_array($raw) || !isset($raw[$field])) {
        return '';
    }

    $defs = ep_application_answer_defs();
    $typeDef = ep_application_field_type((string) ($defs[$field]['type'] ?? 'text'));
    if (!$typeDef['upload']) {
        return '';
    }

    $value = $raw[$field];
    $files = $typeDef['multiple'] ? (is_array($value) ? array_values($value) : []) : [$value];
    $one = $files[$index] ?? null;
    if (!is_array($one)) {
        return '';
    }
    return (string) ($one['path'] ?? '');
}

/**
 * Field definitions for reading back stored answers, including fields that
 * were deleted after applications had already answered them.
 *
 * ep_application_field_defs() is what the builder and the public form work
 * from, so it deliberately leaves deleted fields out. Anything that reads an
 * existing application has to see them, or the answer loses the label and
 * type that make it meaningful.
 *
 * @return array<string, array<string, mixed>>
 */
function ep_application_answer_defs(): array
{
    if (isset($GLOBALS['_ep_app_answerdefs_cache'])) {
        return $GLOBALS['_ep_app_answerdefs_cache'];
    }

    $defs = ep_application_field_defs();
    foreach (ep_application_deleted_custom_fields() as $key => $def) {
        if (!isset($defs[$key])) {
            $defs[$key] = [
                'label'   => $def['label'],
                'hint'    => $def['hint'],
                'lock'    => null,
                'type'    => $def['type'],
                'core'    => false,
                'options' => $def['options'],
                'deleted' => true,
            ];
        }
    }

    $GLOBALS['_ep_app_answerdefs_cache'] = $defs;
    return $defs;
}

/**
 * How many applications hold an answer for this field.
 *
 * Used to decide whether deleting it can remove the configuration outright
 * or has to keep it so those answers stay readable.
 */
function ep_careers_field_answer_count(string $key): int
{
    if ($key === '' || !($GLOBALS['db'] ?? null)) {
        return 0;
    }
    if (isset($GLOBALS['_ep_answer_counts'][$key])) {
        return $GLOBALS['_ep_answer_counts'][$key];
    }

    // One query rather than reading every application into PHP: the builder
    // asks this once per field on every load. An empty answer -- "", null or
    // [] -- is not something worth protecting a field for, so it does not
    // count.
    $stmt = $GLOBALS['db']->prepare("SELECT COUNT(*) AS c FROM ep_job_applications
        WHERE extra_fields IS NOT NULL AND extra_fields <> ''
          AND JSON_EXTRACT(extra_fields, CONCAT('$.\"', ?, '\"')) IS NOT NULL
          AND JSON_EXTRACT(extra_fields, CONCAT('$.\"', ?, '\"')) NOT IN ('\"\"', 'null', '[]')");
    if (!$stmt) {
        return 0;
    }
    $stmt->bind_param('ss', $key, $key);
    $stmt->execute();
    $count = (int) ($stmt->get_result()->fetch_assoc()['c'] ?? 0);
    $stmt->close();

    $GLOBALS['_ep_answer_counts'][$key] = $count;
    return $count;
}

/**
 * Is this field name already taken -- by a live field, a soft-deleted one, or
 * by answers still on file from a field that was removed for good?
 *
 * New, duplicated and renamed fields must avoid all three. A soft-deleted
 * field still holds its row (and the key is unique), and reusing the name of
 * a removed field would make its old answers appear under the new field's
 * label and type.
 */
function ep_application_key_taken(string $key): bool
{
    return isset(ep_application_field_rows()[$key]) || ep_careers_field_answer_count($key) > 0;
}

/* ---------------------------------------------------------------------
 * Application form: saved versions
 *
 * Every change to the form's configuration is recorded as a complete
 * snapshot, so nothing an admin does is unrecoverable: a wrong edit, an
 * accidental delete or a bad reorder can be put back by restoring the
 * version before it.
 *
 * Snapshots live in their own table rather than in ep_site_settings,
 * because setting_value is TEXT (64 KB) -- a history kept there would be
 * silently truncated into invalid JSON as it grew. Like the other feature
 * tables, it creates itself on first use.
 * ------------------------------------------------------------------ */

function ep_application_versions_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $db = $GLOBALS['db'] ?? null;
    if (!$db) {
        return $ready = false;
    }
    $ok = $db->query("CREATE TABLE IF NOT EXISTS ep_application_form_versions (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT,
      created_at DATETIME NOT NULL,
      admin_id INT UNSIGNED NULL,
      admin_name VARCHAR(150) NOT NULL DEFAULT '',
      action VARCHAR(190) NOT NULL DEFAULT '',
      config_hash CHAR(40) NOT NULL,
      config MEDIUMTEXT NOT NULL,
      PRIMARY KEY (id),
      KEY created_idx (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    return $ready = (bool) $ok;
}

/**
 * Record the current configuration as a version.
 *
 * Skipped when nothing changed since the last version, so a validation error
 * or a Save with no edits does not pad the history with identical copies.
 * Older versions beyond the newest $keep are pruned.
 *
 * @param array<string, mixed>|null $user the admin who made the change
 */
function ep_application_record_version(string $action, ?array $user = null, int $keep = 50): ?int
{
    if (!ep_application_versions_ready()) {
        return null;
    }
    $db = $GLOBALS['db'];

    // Read straight from the table, not the request cache: this runs after
    // the change was written, possibly from a shutdown handler.
    $GLOBALS['_ep_settings_cache'] = null;
    $config = ep_application_config_snapshot();
    $json = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $hash = sha1((string) $json);

    $last = $db->query('SELECT config_hash FROM ep_application_form_versions ORDER BY id DESC LIMIT 1');
    $lastRow = $last ? $last->fetch_assoc() : null;
    if ($lastRow && hash_equals((string) $lastRow['config_hash'], $hash)) {
        return null;
    }

    $stmt = $db->prepare('INSERT INTO ep_application_form_versions
        (created_at, admin_id, admin_name, action, config_hash, config) VALUES (?, ?, ?, ?, ?, ?)');
    if (!$stmt) {
        return null;
    }
    $now = date('Y-m-d H:i:s');
    $adminId = isset($user['id']) ? (int) $user['id'] : null;
    $adminName = mb_substr((string) ($user['name'] ?? ''), 0, 150);
    $action = mb_substr($action, 0, 190);
    $stmt->bind_param('sissss', $now, $adminId, $adminName, $action, $hash, $json);
    $stmt->execute();
    $id = (int) $stmt->insert_id;
    $stmt->close();

    $keep = max(5, $keep);
    $db->query('DELETE FROM ep_application_form_versions WHERE id NOT IN (
        SELECT id FROM (SELECT id FROM ep_application_form_versions ORDER BY id DESC LIMIT ' . $keep . ') AS newest
    )');

    return $id ?: null;
}

/**
 * The newest versions, newest first, without their (large) config payload.
 *
 * @return array<int, array{id: int, created_at: string, admin_name: string, action: string}>
 */
function ep_application_versions(int $limit = 20): array
{
    if (!ep_application_versions_ready()) {
        return [];
    }
    $limit = max(1, min(100, $limit));
    $res = $GLOBALS['db']->query('SELECT id, created_at, admin_name, action
        FROM ep_application_form_versions ORDER BY id DESC LIMIT ' . $limit);
    $out = [];
    while ($res && ($row = $res->fetch_assoc())) {
        $row['id'] = (int) $row['id'];
        $out[] = $row;
    }
    return $out;
}

/**
 * Put a saved version back: both field tables are replaced with the snapshot
 * in one transaction (ep_application_config_apply()), so a restore genuinely
 * returns to that state rather than merging it over the current one.
 */
function ep_application_restore_version(int $id): bool
{
    if (!ep_application_versions_ready()) {
        return false;
    }
    $stmt = $GLOBALS['db']->prepare('SELECT config FROM ep_application_form_versions WHERE id = ?');
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $config = $row ? json_decode((string) $row['config'], true) : null;
    return is_array($config) && ep_application_config_apply($config);
}

/* =====================================================================
 * Application form storage: ep_application_form_fields and
 * ep_application_form_field_options
 *
 * One row per field, one row per dropdown/radio/checkbox option. This
 * replaces seven JSON values in ep_site_settings (application_custom_fields,
 * _field_labels, _form_fields, _field_active, _field_order, _field_settings,
 * _field_options), for three reasons found while building the form builder:
 *
 *  - one field's configuration was spread over up to seven settings, keyed
 *    by its name, so a rename or delete had to update all of them -- and the
 *    data-loss bugs fixed along the way were all a path that missed one;
 *  - every save read and rewrote whole JSON blobs, so two admins saving at
 *    the same time could overwrite each other;
 *  - setting_value is TEXT and this server's sql_mode is not strict, so a
 *    blob that outgrew 64 KB would be silently cut into invalid JSON.
 *
 * The functions the rest of the site calls -- ep_application_field_defs(),
 * ep_application_fields(), ep_application_field_order() and the rest -- keep
 * their names and return exactly what they returned before; only where the
 * data comes from has changed. On first use the tables create themselves and
 * are filled from the old settings, which are left in place untouched as a
 * backup.
 * ===================================================================== */

/**
 * The built-in fields. Each is a real column on ep_job_applications, so its
 * key and type are fixed; everything else about it lives in the table.
 * 'required' is its requirement before any admin changed it, and 'lock' is
 * behaviour rather than configuration, so it stays in code.
 *
 * @return array<string, array{label: string, hint: string, type: string, lock: ?string, required: bool}>
 */
function ep_application_core_seed(): array
{
    return [
        'full_name'           => ['label' => 'Full name',              'hint' => '', 'type' => 'text',     'lock' => null, 'required' => false],
        'email'               => ['label' => 'Email',                  'hint' => '', 'type' => 'email',    'lock' => null, 'required' => false],
        'whatsapp'            => ['label' => 'WhatsApp number',        'hint' => 'Include your country code — this is how our HR team will contact you.', 'type' => 'tel', 'lock' => null, 'required' => true],
        'city'                => ['label' => 'City',                   'hint' => '', 'type' => 'text',     'lock' => null, 'required' => true],
        'photo'               => ['label' => 'Profile photo',          'hint' => 'JPG or PNG · 2 MB maximum', 'type' => 'file', 'lock' => null, 'required' => true],
        'resume'              => ['label' => 'Resume / CV',            'hint' => 'PDF, DOC or DOCX · 5 MB maximum', 'type' => 'file', 'lock' => null, 'required' => true],
        'years_experience'    => ['label' => 'Years of experience',    'hint' => '', 'type' => 'text',     'lock' => null, 'required' => true],
        'relevant_experience' => ['label' => 'Relevant experience',    'hint' => '', 'type' => 'textarea', 'lock' => null, 'required' => false],
        'expected_salary'     => ['label' => 'Expected salary',        'hint' => '', 'type' => 'text',     'lock' => null, 'required' => true],
        'joining_time'        => ['label' => 'How soon can you join?', 'hint' => '', 'type' => 'select',   'lock' => null, 'required' => true],
        'linkedin'            => ['label' => 'LinkedIn profile',       'hint' => '', 'type' => 'url',      'lock' => null, 'required' => false],
        // An optional consent tick-box means nothing -- either you are
        // recording consent or you are not. So it may be required or hidden,
        // never optional.
        // Its label is the sentence applicants tick, so it is data like any
        // other label -- {site_name} keeps it in step with the site's name.
        'consent'             => ['label' => 'I agree that {site_name} may store my information for recruitment purposes.', 'hint' => '', 'type' => 'checkbox', 'lock' => 'no-optional', 'required' => true],
    ];
}

/** Forget everything derived from the field tables in this request. */
function ep_application_form_changed(): void
{
    foreach ([
        '_ep_app_rows_cache', '_ep_app_custom_cache', '_ep_app_allcustom_cache',
        '_ep_app_states_cache', '_ep_app_active_cache', '_ep_app_fieldset_cache',
        '_ep_app_coreopts_cache', '_ep_app_answerdefs_cache',
    ] as $k) {
        unset($GLOBALS[$k]);
    }
}

/**
 * Create the two tables if they are missing, and fill them from the old
 * settings the first time. Safe to call on every request.
 */
function ep_application_form_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $db = $GLOBALS['db'] ?? null;
    if (!$db) {
        return $ready = false;
    }

    $ok = $db->query("CREATE TABLE IF NOT EXISTS ep_application_form_fields (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT,
      field_key VARCHAR(60) NOT NULL COMMENT 'Stable name: the ep_job_applications column for a built-in field, the extra_fields key for a custom one',
      is_core TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = built in; its key and type cannot change',
      field_label VARCHAR(150) NOT NULL,
      field_type VARCHAR(20) NOT NULL DEFAULT 'text' COMMENT 'A key of ep_application_field_types()',
      hint_text VARCHAR(255) NOT NULL DEFAULT '',
      is_required TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Kept while the field is Hidden, so un-hiding restores it',
      status VARCHAR(20) NOT NULL DEFAULT 'Active' COMMENT 'Active / Hidden',
      placeholder VARCHAR(150) NULL COMMENT 'NULL = the field''s built-in default',
      default_value VARCHAR(255) NULL,
      css_class VARCHAR(100) NULL,
      field_width VARCHAR(10) NULL COMMENT 'half / full',
      min_length SMALLINT UNSIGNED NULL COMMENT 'NULL = built-in default, 0 = none',
      max_length SMALLINT UNSIGNED NULL COMMENT 'NULL = built-in default, 0 = none; always capped at what the column stores',
      input_pattern VARCHAR(255) NULL COMMENT 'Regular expression the whole answer must match',
      validation_rule VARCHAR(20) NULL COMMENT 'A key of ep_application_field_rules()',
      sort_order INT(11) NOT NULL DEFAULT 0,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      deleted_at DATETIME NULL COMMENT 'Soft delete: kept because applications answered it',
      PRIMARY KEY (id),
      UNIQUE KEY field_key_uq (field_key),
      KEY form_idx (deleted_at, sort_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $ok = $ok && $db->query("CREATE TABLE IF NOT EXISTS ep_application_form_field_options (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT,
      field_id INT UNSIGNED NOT NULL,
      option_label VARCHAR(150) NOT NULL COMMENT 'What the applicant sees',
      option_value VARCHAR(150) NOT NULL COMMENT 'What is stored with the application',
      sort_order INT(11) NOT NULL DEFAULT 0,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      KEY field_idx (field_id, sort_order),
      CONSTRAINT fk_ep_application_form_field_options FOREIGN KEY (field_id)
        REFERENCES ep_application_form_fields (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    if (!$ok) {
        error_log('EduPortal: could not create the application form tables: ' . $db->error);
        return $ready = false;
    }

    $res = $db->query('SELECT COUNT(*) AS c FROM ep_application_form_fields');
    $count = $res ? (int) $res->fetch_assoc()['c'] : 0;
    if ($count === 0) {
        ep_application_form_migrate_from_settings();
    }

    // Consent's public sentence used to be hard-coded in the form template,
    // with an admin-facing label and hint beside it that applicants never saw.
    // A row that still carries those original texts takes the sentence as its
    // label instead. Only exact original text is touched, so an admin's own
    // wording is never overwritten; once done, the WHERE no longer matches.
    $db->query("UPDATE ep_application_form_fields
        SET field_label = 'I agree that {site_name} may store my information for recruitment purposes.'
        WHERE field_key = 'consent' AND field_label = 'Recruitment-data consent'");
    $db->query("UPDATE ep_application_form_fields SET hint_text = ''
        WHERE field_key = 'consent' AND hint_text = 'Required if you want a recorded consent for storing applicant data.'");

    return $ready = true;
}

/**
 * One-time move of the configuration out of the JSON settings.
 *
 * Reproduces exactly what the settings-based code worked out: the same
 * labels, requirements, statuses, order, settings and options. Runs in a
 * transaction, so a failure leaves the tables empty and the next request
 * simply tries again. The settings themselves are not touched.
 */
function ep_application_form_migrate_from_settings(): void
{
    $db = $GLOBALS['db'];
    $get = static function (string $key): array {
        $v = json_decode((string) ep_setting($key, ''), true);
        return is_array($v) ? $v : [];
    };

    $seed      = ep_application_core_seed();
    $labels    = $get('application_field_labels');
    $states    = $get('application_form_fields');
    $active    = $get('application_field_active');
    $orderSave = $get('application_field_order');
    $settings  = $get('application_field_settings');
    $coreOpts  = $get('application_field_options');
    $allowed   = ep_application_custom_field_types();

    // Every field, core first then custom in list order: the order the old
    // code built its definitions in.
    $fields = [];
    foreach ($seed as $key => $s) {
        $label = trim((string) ($labels[$key]['label'] ?? ''));
        $fields[$key] = [
            'core'    => true,
            'label'   => $label !== '' ? $label : $s['label'],
            'hint'    => array_key_exists('hint', (array) ($labels[$key] ?? [])) ? trim((string) $labels[$key]['hint']) : $s['hint'],
            'type'    => $s['type'],
            'default_required' => $s['required'],
            'deleted' => false,
            'options' => $key === 'joining_time' ? ep_careers_joining_times() : [],
        ];
    }
    if (isset($coreOpts['joining_time']) && is_array($coreOpts['joining_time'])) {
        $clean = [];
        foreach ($coreOpts['joining_time'] as $o) {
            $o = trim((string) $o);
            if ($o !== '' && !in_array($o, $clean, true)) {
                $clean[] = $o;
            }
        }
        if ($clean) {
            $fields['joining_time']['options'] = $clean;
        }
    }
    foreach ($get('application_custom_fields') as $row) {
        if (!is_array($row)) {
            continue;
        }
        $key = (string) ($row['key'] ?? '');
        $label = trim((string) ($row['label'] ?? ''));
        $type = (string) ($row['type'] ?? 'text');
        if ($key === '' || $label === '' || !isset($allowed[$type]) || isset($fields[$key])) {
            continue;
        }
        $opts = [];
        if (ep_application_field_type($type)['options'] && is_array($row['options'] ?? null)) {
            foreach ($row['options'] as $o) {
                $o = trim((string) $o);
                if ($o !== '') {
                    $opts[] = $o;
                }
            }
        }
        $fields[$key] = [
            'core' => false, 'label' => $label, 'hint' => trim((string) ($row['hint'] ?? '')),
            'type' => $type, 'default_required' => false,
            'deleted' => !empty($row['deleted']), 'options' => $opts,
        ];
    }

    // Order: the saved list, stale keys dropped, anything missing appended.
    $live = array_keys(array_filter($fields, static function ($f) { return !$f['deleted']; }));
    $order = [];
    foreach ($orderSave as $k) {
        $k = (string) $k;
        if (in_array($k, $live, true) && !in_array($k, $order, true)) {
            $order[] = $k;
        }
    }
    foreach ($live as $k) {
        if (!in_array($k, $order, true)) {
            $order[] = $k;
        }
    }

    $toInt = static function ($v): ?int {
        $v = trim((string) $v);
        return $v === '' ? 0 : max(0, min(65535, (int) $v));
    };

    $db->begin_transaction();
    try {
        $ins = $db->prepare('INSERT INTO ep_application_form_fields
            (field_key, is_core, field_label, field_type, hint_text, is_required, status,
             placeholder, default_value, css_class, field_width, min_length, max_length,
             input_pattern, validation_rule, sort_order, deleted_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $opt = $db->prepare('INSERT INTO ep_application_form_field_options
            (field_id, option_label, option_value, sort_order) VALUES (?, ?, ?, ?)');

        $tail = count($order);
        foreach ($fields as $key => $f) {
            // Requirement: the saved value when there is one. A legacy
            // 'hidden' predates the status split and says nothing about the
            // requirement; the builder showed such a field as Optional and
            // saved it as Optional on the next Save, so that is what it becomes.
            $st = (string) ($states[$key] ?? '');
            $required = $st === 'required' ? 1 : (($st === 'optional' || $st === 'hidden') ? 0 : (int) $f['default_required']);

            // Status: the saved flag, or for a field that never had one, the
            // legacy 'hidden' state.
            $isActive = array_key_exists($key, $active) ? (bool) $active[$key] : ($st !== 'hidden');
            $status = $isActive ? 'Active' : 'Hidden';

            $s = isset($settings[$key]) && is_array($settings[$key]) ? $settings[$key] : null;
            $pick = static function (string $k) use ($s): ?string {
                return ($s !== null && array_key_exists($k, $s)) ? (string) $s[$k] : null;
            };
            $placeholder = $pick('placeholder');
            $default     = $pick('default');
            $css         = $pick('css');
            $width       = $pick('width');
            $min         = $pick('minlength') === null ? null : $toInt($pick('minlength'));
            $max         = $pick('maxlength') === null ? null : $toInt($pick('maxlength'));
            $pattern     = $pick('pattern');
            $rule        = $pick('rule');

            $pos = array_search($key, $order, true);
            $sort = $pos === false ? $tail++ : (int) $pos;
            $deletedAt = $f['deleted'] ? date('Y-m-d H:i:s') : null;
            $core = (int) $f['core'];

            $ins->bind_param(
                'sisssisssssiissis',
                $key, $core, $f['label'], $f['type'], $f['hint'], $required, $status,
                $placeholder, $default, $css, $width, $min, $max, $pattern, $rule, $sort, $deletedAt
            );
            if (!$ins->execute()) {
                throw new RuntimeException($ins->error);
            }
            $fieldId = (int) $ins->insert_id;
            foreach (array_values($f['options']) as $i => $o) {
                $opt->bind_param('issi', $fieldId, $o, $o, $i);
                if (!$opt->execute()) {
                    throw new RuntimeException($opt->error);
                }
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        error_log('EduPortal: application form migration failed: ' . $e->getMessage());
    }
    ep_application_form_changed();
}

/**
 * Every field row, deleted ones included, keyed by field_key, each with its
 * options. Built-in fields first in their fixed order, then custom fields in
 * the order they were created -- the order the definitions have always come
 * in. The on-form order is sort_order, see ep_application_field_order().
 *
 * @return array<string, array<string, mixed>>
 */
function ep_application_field_rows(): array
{
    if (isset($GLOBALS['_ep_app_rows_cache'])) {
        return $GLOBALS['_ep_app_rows_cache'];
    }
    if (!ep_application_form_ready()) {
        return [];
    }
    $db = $GLOBALS['db'];

    $rows = [];
    $res = $db->query('SELECT * FROM ep_application_form_fields ORDER BY is_core DESC, id ASC');
    while ($res && ($r = $res->fetch_assoc())) {
        $r['options'] = [];
        $rows[(string) $r['field_key']] = $r;
    }
    $byId = [];
    foreach ($rows as $k => $r) {
        $byId[(int) $r['id']] = $k;
    }
    $res = $db->query('SELECT field_id, option_label, option_value FROM ep_application_form_field_options ORDER BY field_id, sort_order, id');
    while ($res && ($o = $res->fetch_assoc())) {
        $k = $byId[(int) $o['field_id']] ?? null;
        if ($k !== null) {
            $rows[$k]['options'][] = ['label' => (string) $o['option_label'], 'value' => (string) $o['option_value']];
        }
    }

    // Built-in fields in their seed order, not by id: a restored version
    // re-inserts rows, and the definitions must not reshuffle when it does.
    $seedOrder = array_keys(ep_application_core_seed());
    uksort($rows, static function ($a, $b) use ($rows, $seedOrder) {
        $ca = (int) $rows[$a]['is_core'];
        $cb = (int) $rows[$b]['is_core'];
        if ($ca !== $cb) {
            return $cb - $ca;
        }
        if ($ca === 1) {
            return array_search($a, $seedOrder, true) <=> array_search($b, $seedOrder, true);
        }
        return (int) $rows[$a]['id'] <=> (int) $rows[$b]['id'];
    });

    $GLOBALS['_ep_app_rows_cache'] = $rows;
    return $rows;
}

/** The option values of a row, in order. */
function ep_application_row_option_values(array $row): array
{
    return array_map(static function ($o) { return (string) $o['value']; }, $row['options'] ?? []);
}

/* ---------------------------------------------------------------------
 * Writing
 * ------------------------------------------------------------------ */

/**
 * Run a prepared statement for the row API. mysqli is set to throw here, so
 * without this a constraint violation -- a duplicate field_key, say -- would
 * be an uncaught fatal error on the admin page instead of a false return the
 * caller can report.
 */
function ep_application_exec(mysqli_stmt $stmt): bool
{
    try {
        return $stmt->execute();
    } catch (mysqli_sql_exception $e) {
        error_log('EduPortal: application form write failed: ' . $e->getMessage());
        return false;
    }
}


/**
 * Update columns on one field. Only the listed columns can be written, so a
 * caller cannot touch id, field_key, is_core or the timestamps by accident.
 *
 * @param array<string, mixed> $cols
 */
function ep_application_field_update(string $key, array $cols): bool
{
    $allowed = [
        'field_label' => 's', 'field_type' => 's', 'hint_text' => 's', 'is_required' => 'i',
        'status' => 's', 'placeholder' => 's', 'default_value' => 's', 'css_class' => 's',
        'field_width' => 's', 'min_length' => 'i', 'max_length' => 'i', 'input_pattern' => 's',
        'validation_rule' => 's', 'sort_order' => 'i', 'deleted_at' => 's',
    ];
    $sets = [];
    $types = '';
    $vals = [];
    foreach ($cols as $c => $v) {
        if (!isset($allowed[$c])) {
            continue;
        }
        $sets[] = $c . ' = ?';
        $types .= $allowed[$c];
        $vals[] = $v;
    }
    if (!$sets || !ep_application_form_ready()) {
        return false;
    }
    $types .= 's';
    $vals[] = $key;
    $stmt = $GLOBALS['db']->prepare('UPDATE ep_application_form_fields SET ' . implode(', ', $sets) . ' WHERE field_key = ?');
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param($types, ...$vals);
    $ok = ep_application_exec($stmt);
    $stmt->close();
    ep_application_form_changed();
    return $ok;
}

/**
 * Add a custom field. Goes to the end of the form unless $after names the
 * field it should follow.
 *
 * @param array<string, mixed> $data field_label, field_type, hint_text, is_required, status
 * @param array<int, string>   $options
 */
function ep_application_field_create(string $key, array $data, array $options = [], string $after = ''): bool
{
    if (!ep_application_form_ready()) {
        return false;
    }
    $db = $GLOBALS['db'];
    $res = $db->query('SELECT COALESCE(MAX(sort_order), -1) + 1 AS n FROM ep_application_form_fields');
    $sort = $res ? (int) $res->fetch_assoc()['n'] : 0;

    $label = (string) ($data['field_label'] ?? $key);
    $type = (string) ($data['field_type'] ?? 'text');
    $hint = (string) ($data['hint_text'] ?? '');
    $req = (int) !empty($data['is_required']);
    $status = ($data['status'] ?? 'Active') === 'Hidden' ? 'Hidden' : 'Active';

    $stmt = $db->prepare('INSERT INTO ep_application_form_fields
        (field_key, is_core, field_label, field_type, hint_text, is_required, status, sort_order)
        VALUES (?, 0, ?, ?, ?, ?, ?, ?)');
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('ssssisi', $key, $label, $type, $hint, $req, $status, $sort);
    $ok = ep_application_exec($stmt);
    $stmt->close();
    ep_application_form_changed();

    if ($ok && $options) {
        ep_application_field_set_options($key, $options);
    }
    if ($ok && $after !== '') {
        $order = ep_application_field_order();
        $order = array_values(array_diff($order, [$key]));
        $pos = array_search($after, $order, true);
        array_splice($order, $pos === false ? count($order) : $pos + 1, 0, [$key]);
        ep_application_save_field_order($order);
    }
    return $ok;
}

/**
 * Replace a field's options, in the order given. The stored value is the
 * label: that is what applicants' answers have always been saved as, so
 * existing answers keep matching.
 *
 * @param array<int, string> $options
 */
function ep_application_field_set_options(string $key, array $options): void
{
    $rows = ep_application_field_rows();
    if (!isset($rows[$key])) {
        return;
    }
    $db = $GLOBALS['db'];
    $id = (int) $rows[$key]['id'];
    $db->begin_transaction();
    $del = $db->prepare('DELETE FROM ep_application_form_field_options WHERE field_id = ?');
    $del->bind_param('i', $id);
    ep_application_exec($del);
    $ins = $db->prepare('INSERT INTO ep_application_form_field_options
        (field_id, option_label, option_value, sort_order) VALUES (?, ?, ?, ?)');
    foreach (array_values($options) as $i => $o) {
        $o = (string) $o;
        $ins->bind_param('issi', $id, $o, $o, $i);
        ep_application_exec($ins);
    }
    $db->commit();
    ep_application_form_changed();
}

/** Rename a custom field's key. Stored answers are moved separately. */
function ep_application_field_rename(string $from, string $to): bool
{
    if ($from === $to || !ep_application_form_ready()) {
        return false;
    }
    $stmt = $GLOBALS['db']->prepare('UPDATE ep_application_form_fields SET field_key = ? WHERE field_key = ? AND is_core = 0');
    $stmt->bind_param('ss', $to, $from);
    $ok = ep_application_exec($stmt) && $stmt->affected_rows === 1;
    $stmt->close();
    ep_application_form_changed();
    return $ok;
}

/** Soft delete: off the form and out of the builder, but kept. */
function ep_application_field_soft_delete(string $key): void
{
    ep_application_field_update($key, ['deleted_at' => date('Y-m-d H:i:s')]);
}

/** Bring a soft-deleted field back, Hidden and Optional. */
function ep_application_field_undelete(string $key): void
{
    if (!ep_application_form_ready()) {
        return;
    }
    $stmt = $GLOBALS['db']->prepare("UPDATE ep_application_form_fields
        SET deleted_at = NULL, status = 'Hidden' WHERE field_key = ?");
    $stmt->bind_param('s', $key);
    ep_application_exec($stmt);
    $stmt->close();
    ep_application_form_changed();
}

/** Remove a custom field and its options for good. */
function ep_application_field_purge(string $key): void
{
    if (!ep_application_form_ready()) {
        return;
    }
    $stmt = $GLOBALS['db']->prepare('DELETE FROM ep_application_form_fields WHERE field_key = ? AND is_core = 0');
    $stmt->bind_param('s', $key);
    ep_application_exec($stmt);
    $stmt->close();
    ep_application_form_changed();
}

/**
 * Put every field's requirement and status back to its defaults: built-in
 * fields to how they started, custom fields to Optional, all on the form.
 */
function ep_application_reset_requirements(): void
{
    $seed = ep_application_core_seed();
    foreach (ep_application_field_rows() as $key => $row) {
        if ($row['deleted_at'] !== null) {
            continue;
        }
        ep_application_field_update($key, [
            'is_required' => (int) ($seed[$key]['required'] ?? false),
            'status'      => 'Active',
        ]);
    }
}

/* ---------------------------------------------------------------------
 * Versions: a complete, id-free picture of both tables
 * ------------------------------------------------------------------ */

/**
 * The configuration as data that can be stored and put back. Ids and
 * timestamps are left out, so the same configuration always produces the
 * same snapshot, and a restore does not have to match up ids.
 *
 * @return array{format: int, fields: array<int, array<string, mixed>>}
 */
function ep_application_config_snapshot(): array
{
    $out = [];
    foreach (ep_application_field_rows() as $key => $r) {
        $out[] = [
            'field_key' => $key, 'is_core' => (int) $r['is_core'],
            'field_label' => (string) $r['field_label'], 'field_type' => (string) $r['field_type'],
            'hint_text' => (string) $r['hint_text'], 'is_required' => (int) $r['is_required'],
            'status' => (string) $r['status'],
            'placeholder' => $r['placeholder'], 'default_value' => $r['default_value'],
            'css_class' => $r['css_class'], 'field_width' => $r['field_width'],
            'min_length' => $r['min_length'] === null ? null : (int) $r['min_length'],
            'max_length' => $r['max_length'] === null ? null : (int) $r['max_length'],
            'input_pattern' => $r['input_pattern'], 'validation_rule' => $r['validation_rule'],
            'sort_order' => (int) $r['sort_order'],
            'deleted' => $r['deleted_at'] !== null,
            'options' => array_map(static function ($o) { return [$o['label'], $o['value']]; }, $r['options']),
        ];
    }
    return ['format' => 2, 'fields' => $out];
}

/** Replace both tables with a snapshot, in one transaction. */
function ep_application_config_apply(array $snap): bool
{
    if (($snap['format'] ?? 0) !== 2 || !is_array($snap['fields'] ?? null) || !ep_application_form_ready()) {
        return false;
    }
    $db = $GLOBALS['db'];
    $db->begin_transaction();
    try {
        // Options go with their fields through the foreign key.
        $db->query('DELETE FROM ep_application_form_fields');
        $ins = $db->prepare('INSERT INTO ep_application_form_fields
            (field_key, is_core, field_label, field_type, hint_text, is_required, status,
             placeholder, default_value, css_class, field_width, min_length, max_length,
             input_pattern, validation_rule, sort_order, deleted_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $opt = $db->prepare('INSERT INTO ep_application_form_field_options
            (field_id, option_label, option_value, sort_order) VALUES (?, ?, ?, ?)');
        foreach ($snap['fields'] as $f) {
            $deletedAt = !empty($f['deleted']) ? date('Y-m-d H:i:s') : null;
            $ins->bind_param(
                'sisssisssssiissis',
                $f['field_key'], $f['is_core'], $f['field_label'], $f['field_type'], $f['hint_text'],
                $f['is_required'], $f['status'], $f['placeholder'], $f['default_value'], $f['css_class'],
                $f['field_width'], $f['min_length'], $f['max_length'], $f['input_pattern'],
                $f['validation_rule'], $f['sort_order'], $deletedAt
            );
            if (!$ins->execute()) {
                throw new RuntimeException($ins->error);
            }
            $id = (int) $ins->insert_id;
            foreach (($f['options'] ?? []) as $i => $o) {
                $opt->bind_param('issi', $id, $o[0], $o[1], $i);
                if (!$opt->execute()) {
                    throw new RuntimeException($opt->error);
                }
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        error_log('EduPortal: restoring an application form version failed: ' . $e->getMessage());
        ep_application_form_changed();
        return false;
    }
    ep_application_form_changed();
    return true;
}

/**
 * The fields on the public form, in order: exactly
 *
 *   SELECT field_key FROM ep_application_form_fields
 *   WHERE status = 'Active' AND deleted_at IS NULL
 *   ORDER BY sort_order ASC
 *
 * plus the two rules that protect every application whatever the stored
 * state -- consent is always collected, and at least one of Email and
 * WhatsApp is on the form so HR can reply. The builder's save paths already
 * enforce both before writing, so normally these add nothing.
 *
 * @return array<int, string>
 */
function ep_application_public_field_keys(): array
{
    if (!ep_application_form_ready()) {
        return [];
    }
    $res = $GLOBALS['db']->query("SELECT field_key FROM ep_application_form_fields
        WHERE status = 'Active' AND deleted_at IS NULL
        ORDER BY sort_order ASC, id ASC");
    $keys = [];
    while ($res && ($r = $res->fetch_assoc())) {
        $keys[] = (string) $r['field_key'];
    }

    $active = ep_application_field_active_map();
    foreach (ep_application_field_order() as $key) {
        if (!in_array($key, $keys, true) && !empty($active[$key])) {
            // Put back in its saved place, not at the end.
            $order = ep_application_field_order();
            $keys[] = $key;
            usort($keys, static function ($a, $b) use ($order) {
                return array_search($a, $order, true) <=> array_search($b, $order, true);
            });
        }
    }
    return $keys;
}

/**
 * Fill the tokens an admin can use in a label, hint or placeholder:
 *   {site_name}  the site's name, from Settings
 *   {role}       "this role" on a job's form, "the work we do" on the general one
 */
function ep_application_text(string $text, ?array $job = null): string
{
    if (strpos($text, '{') === false) {
        return $text;
    }
    return strtr($text, [
        '{site_name}' => (string) ep_setting('site_name', 'EduPortal'),
        '{role}'      => $job ? 'this role' : 'the work we do',
    ]);
}
