# EDP IT Support Request System

Employee portal for submitting and tracking IT support tickets handled by the EDP division.
`README.md` is the full handoff guide (features, roles, lifecycle rules, backlog). Read it before
planning a feature. The Word build prompt in the root is a historical brief, not a record of what exists.

## Stack

Laravel 12, Livewire 3 / Volt, Blade, Tailwind CSS 3, Vite 7, Pest 3. No API and no role/permission package.
`composer.json` requires PHP 8.3+.

## Commands

- Dev (server, queue, Vite): `composer dev`. Laravel Pail is left out because it needs `pcntl`, which Windows lacks.
- Watch logs (PowerShell): `Get-Content storage\logs\laravel.log -Wait -Tail 50`
- Tests: `composer test`, or one file: `php vendor/bin/pest tests/Feature/ReportsTest.php`
- Format only files you changed: `vendor/bin/pint <files>`
- Build assets: `npm run build`
- Sync request types after editing `config/request_forms.php`: `php artisan db:seed --class=RequestTypeSeeder`

## Database safety

- The SQL Server database in `.env` is a development database with no real users yet (as of 2026-12-29).
  Migrations still need the user's explicit approval. Check the target before any command that connects to it.
- Never run `migrate`, `migrate:fresh`, `migrate:rollback`, `db:wipe` or seeders without explicit approval.
- Tests use in-memory SQLite, set in `phpunit.xml`. Do not run `config:cache` or `optimize` in development:
  cached config overrides those settings, so `RefreshDatabase` could wipe the real database.
- Passing tests do not prove SQL Server compatibility. Check migrations, raw SQL and locking against a
  disposable SQL Server database.
- Add new migrations. Do not edit existing ones.

## Where things live

- `app/Http/Controllers/ItSupportRequestController.php`: every user-driven ticket state change
- `app/Livewire/`: request form, "my requests", intake queue, assigned queue
- `app/Policies/SupportRequestPolicy.php`: who may do what, and in which status
- `app/Console/Commands/ProcessSupportRequestLifecycle.php`: scheduled auto-release and auto-close
- `app/Services/`: audit logging, dashboard counts, overdue query
- `app/Providers/AppServiceProvider.php`: report and activity-log Gates, custom SQL Server connector
- `config/request_forms.php`: request types and their questions

## Conventions

- Primary keys are custom: `user_id`, `requests_id`, `request_types_id`, `attachments_id`, `logs_id`.
  Use `getKey()` / `whereKey()`, and name both keys explicitly in relationships.
- Older names use `ItSupportRequest`; the model is `SupportRequest` and the table is `support_requests`.
- Use the enums in `app/Enums/` for status, role, division and account status, not raw strings.
- `User::technicians()` is the only definition of an eligible technician (active user in the EDP division).
- Ticket state changes follow one pattern: open a transaction, re-read the row with `lockForUpdate()`,
  authorize against the locked row, save, then record through `ItSupportRequestAuditLogger`.
  `claim()` is the exception and uses a conditional update. Send mail after the transaction.
- `request_logs` is append-only. The model throws on update or delete.
- Reopen counts shown in the app are computed from `request_logs`, not the `reopen_count` column.
- Create tickets inside a transaction. Ticket number allocation throws otherwise.
- Answers are stored as JSON in `answers`, keyed by the field keys in `config/request_forms.php`.
- Store uploads on the `private` disk and serve them only through authorized controller routes.
- Enforce access in policies or Gates. Hiding a button is not access control.

## Testing

- Pest `it('...')` tests in `tests/Feature/`, using `RefreshDatabase` and model factories.
- For ticket actions, cover the allowed user, forbidden users, the wrong status, and the audit log entry.

## Git

- No CI is configured, so run the full test suite before each commit.
- Many files already fail Pint, mostly on line endings. Do not mix bulk reformatting with other changes.
- Do not commit or push unless asked.
