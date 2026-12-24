# AI Blog: encryption compatibility and one-time key migration

Why: before a stable `AI_BLOG_SECRET` exists, the key that protects the saved API keys is derived from `DB_PASS` and `DB_NAME` **as read from the environment**. A server without `.env` therefore used the constant `|eduportal|eduportal-ai-blog-v1`. Adding `DB_PASS`/`DB_NAME` (or `AI_BLOG_SECRET`) to `.env` changes the key, and the old ciphertext would silently decrypt to an empty string.

What the code does (`includes/aiblog/core.php`, or `app/aiblog/core.php` after the restructure):

* **Reading** tries three keys: current, `DB_PASS|DB_NAME` derived, legacy constant. Old ciphertext keeps working immediately.
* **Writing** always uses the current key.
* **Migration** re-encrypts legacy/derived values under a stable `AI_BLOG_SECRET` (32+ characters). Dry run by default, backs up the original ciphertext in `ep_ai_blog_settings_enc_backup`, verifies the round trip, compare-and-swap update, idempotent.

CLI (`scripts/ai-blog-encryption-migrate.php`, CLI only, prints status words only, never a key or ciphertext):

```
php scripts/ai-blog-encryption-migrate.php                       status
php scripts/ai-blog-encryption-migrate.php --migrate             dry run
php scripts/ai-blog-encryption-migrate.php --migrate --apply     migrate
php scripts/ai-blog-encryption-migrate.php --rollback            dry run
php scripts/ai-blog-encryption-migrate.php --rollback --apply    restore the original ciphertext
```

Run the migration **only at cut-over**, after the Document Root has moved to the new code. The old code cannot read migrated values. Take a phpMyAdmin export of `ep_ai_blog_settings` first. Rollback: `--rollback --apply`, or re-import that export.

Tests (dummy credentials only, throw-away `zz_encmig_*` tables): `php tests/aiblog/encryption.php`.
