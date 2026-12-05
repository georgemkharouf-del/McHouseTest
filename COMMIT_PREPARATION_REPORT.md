# Commit Preparation Report

**Prepared:** December 4, 2026

## Current status


## 1. Check for credentials

1. In the Git clone, review `db.php` and `mail.php`. Confirm they read credentials from environment variables or a private, ignored configuration file rather than containing real database passwords, mail passwords, API keys, or tokens.
2. Check any `.env` or private configuration files locally, but do not paste their contents into tickets, chat, logs, or this report.
3. Keep `.env`, `private/`, and `config/secrets/` ignored. A `.gitignore` rule does not remove a file that Git already tracks; check the staged file list before committing.
4. If a real secret was ever committed or pushed, rotate it. Removing it in a later commit does not invalidate the exposed credential.
5. If the application needs an example configuration, use placeholder values only.

**Complete when:** no real credentials appear in staged files, and required local secrets remain outside the commit.

## 2. Include the required migrations

1. Compare the code changes with the SQL migrations in `database/migrations/`.
2. For the checkout, reservation-rate, and customer-name functionality, check whether these migrations are part of the change set:
   - `add_reservation_rate_management.sql`
   - `add_user_full_name.sql`
   - `add_booking_payments.sql` and `add_booking_cancellation_retention.sql` if the corresponding payment or cancellation code is included
3. Include any other migration needed by the files being committed. Keep the fresh-install schema in `database/database_schema.sql` consistent with the final schema.
4. Test unapplied migrations against a disposable database and confirm the documented order. Do not blindly rerun them against the live database; verify which migrations have already been applied.

**Complete when:** a new or restored database can reach the schema required by the committed code using the included schema and migration files.

## 3. Run final checks in the Git clone

After staging the intended files, run:

```powershell
git status --short
git diff --cached --name-status
git diff --check
git diff --cached --check
```

Review the staged diff and make sure it contains only intended source files, documentation, and migrations. Do not stage local credentials, database exports, logs, or customer data.

Run PHP lint on the staged PHP files with the XAMPP PHP executable:

```powershell
$php = 'C:\xampp\php\php.exe'
git diff --cached --name-only -- '*.php' | ForEach-Object {
    & $php $_
    if ($LASTEXITCODE -ne 0) { throw "PHP lint failed: $_" }
}
```

If PHP is installed elsewhere, change `$php` to that executable. A lint failure must be fixed before committing. The current checkout work already passed `api.php` lint, and browser testing confirmed that checkout displays a live rate and fails closed when the rate API is unavailable.

**Complete when:** the staged diff is reviewed, both whitespace checks pass, and every staged PHP file passes lint.

## Recommended follow-up before release

The stale-rate response was tested with an intercepted browser response rather than a live booking request. Before deploying to customers, test the full stale-rate path against a staging or disposable database: load checkout, change the configured default rate, submit the old quote, verify the server rejects it, and confirm the customer can return to checkout and see the new rate. Avoid testing this against production data.

Venmo/Zelle links and QR images are still pending. That does not prevent committing the code changes, but those payment details should be configured and verified before directing customers to pay.
