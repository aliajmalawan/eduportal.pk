<?php
/**
 * AI Blog encryption compatibility + migration tests (plain PHP CLI).
 * DUMMY credentials only. Uses its own throw-away tables (zz_encmig_*) on the
 * LOCAL database; it never reads or writes ep_ai_blog_settings.
 *
 *   php tests/aiblog/encryption.php
 */
putenv('APP_ENV=local');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost';
$root = dirname(__DIR__, 2);
$lib = is_dir($root . '/app') ? $root . '/app' : $root . '/includes';   // either layout
require_once $lib . '/env.php';
require_once $lib . '/callMe.php';
require_once $lib . '/aiblog/core.php';
if (!defined('EP_ENV') || EP_ENV !== 'local') {
    fwrite(STDERR, "Refusing to run outside local.\n");
    exit(2);
}
global $m;
$db = $m->mysqli();

$pass = 0; $fail = 0;
function ok(bool $c, string $name, string $detail = ''): void {
    global $pass, $fail;
    if ($c) { $pass++; echo "  ok   $name\n"; } else { $fail++; echo "  FAIL $name $detail\n"; }
}
function section(string $t): void { echo "\n== $t ==\n"; }

const T = 'zz_encmig_settings';
const TB = 'zz_encmig_settings_enc_backup';
const DUMMY_OPENAI = 'sk-DUMMY-openai-0000000000000000';
const DUMMY_GEMINI = 'DUMMY-gemini-1111111111111111';
const LEGACY_MATERIAL = '|eduportal|eduportal-ai-blog-v1';
const STABLE = 'dummy-stable-secret-0123456789abcdef-XYZ';   // >= 32 chars

/** Encrypt like the pre-migration code did, with an explicit key material. */
function enc_with_material(string $plain, string $material): string {
    $key = hash('sha256', $material, true);
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return 'v1:' . base64_encode($iv . $tag . $ct);
}
function set_env(array $v): void { foreach (['AI_BLOG_SECRET', 'DB_PASS', 'DB_NAME'] as $k) { putenv(isset($v[$k]) ? "$k={$v[$k]}" : $k); } }
function reset_tables(): void {
    global $db;
    $db->query('DROP TABLE IF EXISTS ' . TB);
    $db->query('DROP TABLE IF EXISTS ' . T);
    $db->query('CREATE TABLE ' . T . " (setting_key varchar(80) NOT NULL, setting_value mediumtext DEFAULT NULL, is_secret tinyint(1) NOT NULL DEFAULT 0, updated_at datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(), PRIMARY KEY (setting_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function put(string $k, string $v, int $secret): void {
    global $m;
    $m->rawQuery('INSERT INTO ' . T . ' (setting_key, setting_value, is_secret) VALUES (?,?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), is_secret=VALUES(is_secret)', [$k, $v, $secret]);
}
function val(string $k): string { global $m; $r = $m->rawQuery('SELECT setting_value v FROM ' . T . ' WHERE setting_key=?', [$k]); return $r ? (string) $r[0]['v'] : ''; }
function backup_val(string $k): ?string { global $m; try { $r = $m->rawQuery('SELECT original_value v FROM ' . TB . ' WHERE setting_key=?', [$k]); } catch (Throwable $e) { return null; } return $r ? (string) $r[0]['v'] : null; }
function backup_exists(): bool { global $db; $r = $db->query("SHOW TABLES LIKE '" . TB . "'"); return $r && $r->num_rows > 0; }

try {
    /* ---------------------------------------------------------------- 1 */
    section('1. Legacy decryption (production before cutover: no .env)');
    set_env([]);
    $legacyCt = enc_with_material(DUMMY_OPENAI, LEGACY_MATERIAL);
    ok(aiblog_decrypt($legacyCt) === DUMMY_OPENAI, 'legacy ciphertext decrypts in the same environment');
    ok(aiblog_encrypt(DUMMY_OPENAI) !== '' && aiblog_decrypt(aiblog_encrypt(DUMMY_OPENAI)) === DUMMY_OPENAI, 'current encrypt/decrypt round trip (no secret, derived key)');

    section('2. Environment changes after cutover (.env adds DB_*, then AI_BLOG_SECRET)');
    set_env(['DB_PASS' => 'dummy-db-pass', 'DB_NAME' => 'dummy_db']);
    $d = aiblog_decrypt_ex($legacyCt);
    ok($d['plain'] === DUMMY_OPENAI && $d['via'] === 'legacy', 'legacy value still decrypts after DB_PASS/DB_NAME appear (via legacy)', $d['via']);
    set_env(['DB_PASS' => 'dummy-db-pass', 'DB_NAME' => 'dummy_db', 'AI_BLOG_SECRET' => STABLE]);
    $d = aiblog_decrypt_ex($legacyCt);
    ok($d['plain'] === DUMMY_OPENAI && $d['via'] === 'legacy', 'legacy value still decrypts with AI_BLOG_SECRET set (via legacy)', $d['via']);
    $derivedCt = enc_with_material(DUMMY_GEMINI, 'dummy-db-pass|dummy_db|eduportal-ai-blog-v1');
    $d = aiblog_decrypt_ex($derivedCt);
    ok($d['plain'] === DUMMY_GEMINI && $d['via'] === 'derived', 'value made under DB_PASS|DB_NAME derivation decrypts (via derived)', $d['via']);

    section('3. New encryption');
    $new = aiblog_encrypt(DUMMY_OPENAI);
    $d = aiblog_decrypt_ex($new);
    ok(str_starts_with($new, 'v1:') && $d['plain'] === DUMMY_OPENAI && $d['via'] === 'current', 'new value is v1 and decrypts via current key');
    ok(aiblog_decrypt_with($new, hash('sha256', LEGACY_MATERIAL, true)) === null, 'new value cannot be read with the legacy key');
    ok($new !== aiblog_encrypt(DUMMY_OPENAI), 'random IV: two encryptions of the same value differ');
    ok(strpos($new, DUMMY_OPENAI) === false, 'ciphertext does not contain the plaintext');

    section('4. Invalid ciphertext');
    $bad = ['garbage', 'v1:', 'v1:!!!notbase64!!!', 'v1:' . base64_encode('short'), 'v2:' . substr($new, 3), ''];
    $allEmpty = true;
    foreach ($bad as $b) { if (aiblog_decrypt($b) !== '') { $allEmpty = false; } }
    ok($allEmpty, 'malformed / empty / wrong-version values decrypt to empty string without error');
    $raw = base64_decode(substr($new, 3));
    $tampered = 'v1:' . base64_encode(substr($raw, 0, 12) . strrev(substr($raw, 12, 16)) . substr($raw, 28));
    ok(aiblog_decrypt($tampered) === '' && aiblog_decrypt_ex($tampered)['via'] === 'none', 'tampered authentication tag is rejected (via none)');
    $otherKey = enc_with_material(DUMMY_OPENAI, 'some-other-material');
    ok(aiblog_decrypt_ex($otherKey)['via'] === 'none', 'ciphertext from an unknown key is reported as undecryptable');

    /* ---------------------------------------------------------------- */
    section('5. Missing / weak secret blocks migration');
    reset_tables();
    set_env(['DB_PASS' => 'dummy-db-pass', 'DB_NAME' => 'dummy_db']);              // no AI_BLOG_SECRET
    put('key_openai', $legacyCt, 1);
    $r = aiblog_encryption_migrate(true, T);
    ok($r['ok'] === false && $r['rows']['key_openai'] === 'blocked_no_secret' && $r['secret'] === 'missing', 'no AI_BLOG_SECRET: blocked, even with apply');
    ok(val('key_openai') === $legacyCt && !backup_exists(), 'no AI_BLOG_SECRET: nothing written, no backup table created');
    set_env(['DB_PASS' => 'dummy-db-pass', 'DB_NAME' => 'dummy_db', 'AI_BLOG_SECRET' => 'too-short']);
    $r = aiblog_encryption_migrate(true, T);
    ok($r['ok'] === false && $r['rows']['key_openai'] === 'blocked_weak_secret' && val('key_openai') === $legacyCt, 'weak AI_BLOG_SECRET: blocked, nothing written');

    section('6. Dry run changes nothing');
    set_env(['DB_PASS' => 'dummy-db-pass', 'DB_NAME' => 'dummy_db', 'AI_BLOG_SECRET' => STABLE]);
    put('key_gemini', $derivedCt, 1);
    put('site_title', 'Not a secret', 0);
    $before = [val('key_openai'), val('key_gemini'), val('site_title')];
    $s = aiblog_encryption_status(T);
    ok($s['rows']['key_openai'] === 'legacy' && $s['rows']['key_gemini'] === 'derived' && $s['pending'] === 2 && $s['done'] === false && !isset($s['rows']['site_title']), 'status: legacy + derived pending, non-secret row ignored');
    $r = aiblog_encryption_migrate(false, T);
    ok($r['ok'] && $r['rows']['key_openai'] === 'would_migrate' && $r['rows']['key_gemini'] === 'would_migrate', 'dry run reports would_migrate');
    ok([val('key_openai'), val('key_gemini'), val('site_title')] === $before && !backup_exists(), 'dry run: no value changed, no backup table');

    section('7. Apply: successful migration');
    $r = aiblog_encryption_migrate(true, T);
    ok($r['ok'] && $r['rows']['key_openai'] === 'migrated' && $r['rows']['key_gemini'] === 'migrated', 'apply migrates both secret rows');
    ok(aiblog_decrypt_with(val('key_openai'), aiblog_secret_key()) === DUMMY_OPENAI, 'migrated value decrypts with the stable key and equals the original dummy key');
    ok(aiblog_decrypt_with(val('key_gemini'), aiblog_secret_key()) === DUMMY_GEMINI, 'derived-key value migrated too');
    ok(aiblog_decrypt_with(val('key_openai'), hash('sha256', LEGACY_MATERIAL, true)) === null, 'migrated value no longer readable with the legacy key');
    ok(val('site_title') === 'Not a secret', 'non-secret row untouched');
    ok(backup_val('key_openai') === $legacyCt && backup_val('key_gemini') === $derivedCt, 'original ciphertext backed up byte for byte');
    $json = json_encode($r);
    ok(strpos($json, DUMMY_OPENAI) === false && strpos($json, DUMMY_GEMINI) === false && strpos($json, STABLE) === false, 'result data contains no plaintext and no secret');

    section('8. Idempotent: repeated migration');
    $v1 = [val('key_openai'), val('key_gemini')];
    $b1 = [backup_val('key_openai'), backup_val('key_gemini')];
    $r = aiblog_encryption_migrate(true, T);
    ok($r['ok'] && $r['rows']['key_openai'] === 'already_current' && $r['rows']['key_gemini'] === 'already_current', 'second apply: already_current for every row');
    ok([val('key_openai'), val('key_gemini')] === $v1, 'second apply: stored values byte-identical (not re-encrypted)');
    ok([backup_val('key_openai'), backup_val('key_gemini')] === $b1, 'second apply: backup rows unchanged (original kept)');
    $r = aiblog_encryption_migrate(true, T);
    ok([val('key_openai'), val('key_gemini')] === $v1, 'third apply: still identical');
    $s = aiblog_encryption_status(T);
    ok($s['done'] === true && $s['pending'] === 0, 'status reports migration complete');

    section('9. Undecryptable / invalid rows are never overwritten');
    put('key_claude', $otherKey, 1);
    put('key_empty', '', 1);
    $r = aiblog_encryption_migrate(true, T);
    ok($r['ok'] === false && $r['rows']['key_claude'] === 'undecryptable' && val('key_claude') === $otherKey, 'unknown-key ciphertext: reported, left untouched, run marked failed');
    ok($r['rows']['key_empty'] === 'empty' && val('key_empty') === '', 'empty secret row skipped');
    ok(backup_val('key_claude') === null, 'no backup created for a row that is not migrated');

    section('10. Rollback from the backed-up ciphertext');
    $r = aiblog_encryption_rollback(false, T);
    ok($r['ok'] && $r['rows']['key_openai'] === 'would_restore' && val('key_openai') === $v1[0], 'rollback dry run changes nothing');
    $r = aiblog_encryption_rollback(true, T);
    ok($r['ok'] && $r['rows']['key_openai'] === 'restored' && $r['rows']['key_gemini'] === 'restored', 'rollback apply restores both rows');
    ok(val('key_openai') === $legacyCt && val('key_gemini') === $derivedCt, 'restored values equal the original ciphertext exactly');
    ok(aiblog_decrypt($legacyCt) === DUMMY_OPENAI, 'restored legacy value still decrypts through the fallback');
    $r = aiblog_encryption_rollback(true, T);
    ok($r['ok'] && $r['rows']['key_openai'] === 'already_original', 'second rollback: already_original');
    $r = aiblog_encryption_migrate(true, T);
    ok(val('key_openai') !== $legacyCt && aiblog_decrypt_with(val('key_openai'), aiblog_secret_key()) === DUMMY_OPENAI && backup_val('key_openai') === $legacyCt, 'migrating again after a rollback works and keeps the original backup');

    section('11. Safety');
    $threw = false;
    try { aiblog_encryption_migrate(false, 'x; DROP TABLE y'); } catch (Throwable $e) { $threw = true; }
    $rr = aiblog_encryption_migrate(false, 'x; DROP TABLE y');
    ok($rr['ok'] === false && strpos($rr['error'], 'Migration aborted') === 0, 'invalid table name is rejected, no SQL executed');
    $rb = aiblog_encryption_rollback(true, 'zz_encmig_does_not_exist');
    ok($rb['ok'] === false && $rb['error'] === 'No backup table found', 'rollback without a backup table fails cleanly');
} finally {
    set_env([]);
    $db->query('DROP TABLE IF EXISTS ' . TB);
    $db->query('DROP TABLE IF EXISTS ' . T);
}

echo "\n----------------------------------------\n";
echo "Passed: $pass   Failed: $fail\n";
exit($fail === 0 ? 0 : 1);
