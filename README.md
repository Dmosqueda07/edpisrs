# EDP IT Support Request System

This is an employee portal for submitting and tracking IT support requests handled by the Electronic Data Processing (EDP) team. It replaces the previous paper/Google Form-style intake with ticket numbers, a shared work queue, technician actions, audit history, and operational reports.

This guide describes the checked-out application as inspected on **11 December 2026**. It is also a handoff for the next maintainer. The separate `Laravel Build Prompt - EDP IT Support Request System.docx` records the original, broader product brief; some of those ideas have not been built or were later removed from the current workflow.

## What the application does

- Employees register, wait for an administrator to approve their account, sign in, submit requests, and track their own tickets.
- Active users whose division is EDP act as technicians. They can see the shared intake queue, claim an unassigned ticket, and work on tickets assigned to them.
- Administrators manage accounts, review the request queue, see operational dashboard metrics, view reports, and review request activity.
- Requests have a generated reference such as `EDP-2026-00001`, type-specific answers, optional private attachments, a status, and an append-only event log.
- Emails are queued for selected events, including request receipt, account registration, ticket claim, and reopening.

The project is a focused request intake and tracking system, not yet the full self-service/help-content and communications portal described in the original prompt.

## Technology and local setup

- PHP 8.3+, Laravel 12, Blade, Livewire 3 / Volt, Tailwind CSS, Vite, and Pest.
- Eloquent models, backed PHP enums, policies and Gates; there is no third-party role/permission package.
- The default `.env.example` uses SQLite, database sessions/cache/queue, and the log mailer. `config/database.php` also defines MySQL, MariaDB, PostgreSQL, and SQL Server connections; a custom SQL Server connector is included.
- Uploaded request documents and signatures use Laravel's `private` local disk. They are served through authenticated, authorized controller routes rather than public file URLs.
- Request types and their dynamic form fields are defined in `config/request_forms.php` and copied/updated in the database by `RequestTypeSeeder`.

For a normal local setup, use the Composer setup script from the repository root:

```sh
composer setup
composer dev
```

`composer setup` installs PHP and JavaScript dependencies, creates `.env` if missing, generates an application key, runs migrations and seeders, then builds frontend assets. `composer dev` starts Laravel, a queue listener, the log viewer, and Vite together. It is a development setup, not a production service definition.

Useful commands:

```sh
composer test
npm run build
php artisan migrate
php artisan db:seed --class=RequestTypeSeeder
php artisan queue:work
php artisan schedule:work
```

The general seeder seeds request types only; it does **not** create a production administrator or sample accounts. Provision the initial privileged account through an approved, secure process.

## Accounts, roles, and access

An account stores a first and last name, email, password, role, division, approval status, active flag, optional signature, and a forced-password-change flag.

Account lifecycle:

1. A person registers with their name, email, division, and password. The server assigns the `Staff` role; submitted role/status values cannot grant privileges.
2. The account starts `pending`. Active administrators receive a new-registration notification.
3. An administrator approves it, making it active. Administrators can also change permitted roles/divisions, suspend/reactivate accounts, and issue a one-time temporary password that must be changed at next sign-in.
4. Login rejects pending, suspended, and inactive accounts and is rate-limited. Email verification, password reset links, password update, and forced password change flows are present.
5. Users can update their profile and upload a PNG/JPG signature (up to 1 MB). The signature is private and can be retrieved only by its owner or an administrator.

The role enum contains: Super Administrator, Administrator, Receiving, Records Chief, City Assessor, ACA Admin, Division Secretary, Division Head, Staff, and ACA OP. The divisions are `ADMIN`, `PVSD`, `EDP`, `TMD`, `ARMD`, `PAD`, `CA`, `ACA_Admin`, and `ACA_OP`.

Current practical access model:

- **Super Administrator and Administrator:** administrator dashboard, all-request intake, user management, reports, and request activity. The Super Administrator has the additional privileged-account and account-activity permissions.
- **Active EDP-division users:** technician behavior (intake, claim, assigned work). The `User::technicians()` scope is the single definition of an eligible technician: active status, active flag, and EDP division.
- **Other active users:** employee dashboard and their own requests.
- The other named employee roles do not currently have special approval powers. Roles such as Division Head and Records Chief are retained as values, but the request approval workflow is not part of the current application.

Authorization is enforced by policies/Gates as well as by hiding unavailable buttons in views. Do not rely on navigation visibility alone as access control.

## Pages and user journey

| Page / route | Who uses it | Purpose |
|---|---|---|
| `/` | Everyone | Public landing page, explains the basic support process and links to sign-in. It is not a full public FAQ/resource site. |
| `/register`, `/login`, password reset and email verification routes | Guests / account holders | Account creation, sign-in, reset links, email verification, and password confirmation. |
| `/dashboard` | Signed-in users | Employee dashboard offers submit/track shortcuts. Admin dashboard shows queue counts, pending/suspended user totals, monthly report counts, and recent request events. |
| `/profile` | Signed-in users | Edit profile/password and upload a private signature image. |
| `/it-support-requests/create` | Signed-in users | Submit the dynamic IT support form; can be opened from an eligible existing request as a follow-up. |
| `/it-support-requests` | Signed-in users | “My IT Support Requests”: only the current user's tickets, status filter, pagination, and detail links. |
| `/it-support-requests/{ticket}` | Request owner, assigned technician, EDP technician, or administrator as authorized | Ticket summary, status, answers, attachments, resolution notes, linked follow-ups, and actions allowed in its current state. |
| `/edp/it-support-requests` | Active EDP users and administrators | Shared EDP intake queue with status tabs, search, type/division/technician/date filters, overdue and other quick filters. Admins can release an assignment; eligible technicians can claim an unassigned request. |
| `/edp/assigned-requests` | Active EDP technicians and administrators | Assigned-work list, with filtering and overdue indicators. A technician's work actions remain limited to their own assignment. |
| `/users` | Administrators | Search accounts; approve, suspend/reactivate, change permitted role/division, reset passwords, and view authorized signatures. |
| `/reports` | Active administrators | On-screen accomplishment, division, request-type/reopen, turnaround, and status reports for a selected period. |
| `/activity-logs` | Active administrators | Search/filter request events. The Accounts tab is visible only to the Super Administrator but is currently a placeholder, not a searchable account-audit view. |

### Request submission

The form takes a short title, request type, required type-specific answer, optional attachments, and required certification. Name and division are taken from the signed-in account and shown read-only. The type determines the follow-up question; there are currently 12 types in `config/request_forms.php`:

1. Check / Repair Computer
2. Fix Printer / Scanner
3. Create / Reset Account
4. Report Network / Internet Issue
5. Extract Database Records (System / Database)
6. Grant / Restore File Access
7. File / Folder Access Request
8. Set Up / Fix Email / LGU Domain Account Creation
9. Set Up / Replace IT Equipment
10. Install / Configure Software
11. Troubleshoot System / Application
12. Other IT Request

The form supports up to five PDF/image attachments, up to 5 MB each. Files are stored privately and downloaded through an authorization-checked route. Submitting a request creates its ticket number and audit event inside a database transaction, stores an identity/division snapshot and type-specific answers, then queues a confirmation email.

To add/edit a request type, update `config/request_forms.php`, then run:

```sh
php artisan db:seed --class=RequestTypeSeeder
```

Keep the configured field keys aligned with validation, display, and historical request answers. Database migrations that rename tables/keys or change the request schema should be added as new migrations; do not rewrite migrations already applied to a shared database.

### Ticket lifecycle

Current statuses are `submitted`, `assigned`, `in_progress`, `on_hold`, `resolved`, `closed`, and `cancelled`.

```text
Submitted -> Assigned -> In progress -> Resolved -> Closed
                              ^             |
                              |             +-> requester confirms
                              |
                         On hold
```

- A technician atomically claims a submitted, unassigned request. This prevents two technicians winning the same ticket.
- The assigned technician starts work, can put it on hold/resume with a reason, uploads proof photos if needed, and marks it resolved with required resolution notes.
- The requester can confirm a resolved request, which closes it. A resolved request may be reopened within three days by the requester, resolving technician, or an active administrator (with a reason); it returns to the assigned technician.
- An employee can cancel their own submitted request. Administrators can cancel unresolved requests. Cancellation reasons are recorded when supplied.
- After one working day without work starting, the scheduled lifecycle command returns an untouched assignment to the shared queue. After three days without requester confirmation, it automatically closes a resolved ticket.
- After closure, or after a resolution has been resolved for more than three days, the requester can submit a follow-up of the same type. The new ticket links back to the original.
- The system marks open requests overdue after two working days, based on request age. Overdue is a queue/dashboard/reporting indicator, not an automatic escalation.

The scheduler is defined in `routes/console.php` and runs `support-requests:process-lifecycle` every minute. Production must run Laravel's scheduler for these automatic transitions to happen.

## How the code is organized

- `routes/web.php`, `routes/auth.php`: URL definitions and authentication/middleware groups.
- `app/Http/Controllers/`: request mutations, user management, dashboard, reports, activity logs, signatures, and authentication endpoints.
- `app/Livewire/`: dynamic request form, “my requests”, intake queue, and assigned-work queue.
- `resources/views/`: Blade pages and layouts; corresponding Livewire templates are under `resources/views/livewire/`.
- `app/Models/`: `User`, `SupportRequest`, `RequestType`, `RequestAttachment`, and `RequestLog` with their database relationships.
- `app/Enums/`: division, role, account status, and request status values.
- `app/Policies/` and `app/Providers/AppServiceProvider.php`: object-level authorization and report/activity Gates.
- `app/Services/`: shared audit logging, dashboard/badge counts, and overdue calculations.
- `app/Notifications/` and `app/Mail/`: queued email notices.
- `app/Console/Commands/ProcessSupportRequestLifecycle.php`: scheduled release/auto-close work.
- `database/migrations/`: the schema history. The current request tables are `support_requests`, `request_types`, `request_attachments`, and append-only `request_logs`; the final request primary keys use names such as `requests_id`, `request_types_id`, `attachments_id`, and `logs_id`.
- `tests/Feature/`: workflow, authorization, registration, reports, user-management, lifecycle, and page tests.

Request history is recorded in `request_logs` and the model rejects normal update/delete operations. User-management actions currently go to the `audit` logging channel. Although a `user_management_audit_logs` migration exists, the current user-audit service writes to the log channel and the Accounts activity page says those records are not imported there.

## Test coverage and current verification

The Pest suite has feature coverage for registration and login rules, account management, role-based pages/navigation, ticket creation/validation/attachments, access isolation, claiming/releasing, technician work, cancel/reopen/follow-up, reports, signatures, and scheduled ticket lifecycle behavior.

The full `composer test` suite passed in the inspected checkout. This verifies the configured test environment; it does **not** prove production database compatibility, SMTP delivery, queue-worker operation, scheduler operation, file permissions, or a successful production deployment. Re-run the suite after changes and add/run UAT against the selected deployment database.

## Known gaps and deployment-readiness checklist

Treat this as a backlog to confirm with the project owner. The original build brief contains a wider scope than the current implementation; don't assume every item below is approved for the first release.

### Must resolve before a real deployment

- [ ] **Review the working tree before changing it.** At handoff time, the checkout contains uncommitted and untracked work across the request controller/components/policy/model/views/tests, a lifecycle command, a notification, and a migration. Preserve it; inspect `git status` and `git diff` before cleanup, merge, or release.
- [ ] **Choose and test the actual production database.** The original brief names MySQL/MariaDB; the current local default is SQLite and the code also includes a SQL Server connector. Test a fresh install and an upgrade using the chosen database/version, especially the schema-rename/data-backfill migrations.
- [ ] **Configure production environment values.** Set a real app name/URL/key, `APP_ENV=production`, `APP_DEBUG=false`, database credentials, SMTP, secure session settings, and approved allowed email domains. The checked-in example currently has `APP_NAME=Laravel`, `APP_DEBUG=true`, SQLite, log mail, and the app timezone is UTC; the original brief calls for Asia/Manila.
- [ ] **Prove queued email and scheduled automation.** Configure and continuously supervise a queue worker; configure the server cron to invoke `php artisan schedule:run` every minute. Check failed jobs, logs, outgoing mail, and automatic ticket transitions.
- [ ] **Prepare private file storage and backup/recovery.** Ensure the web/worker accounts can write private uploads and logs; back up the database and private files, protect backups, and test restoring them.
- [ ] **Fix/verify the request-received email against the current schema.** The mail template currently refers to a legacy `details` field, while current submissions store answers in `answers` and the current model has no `details` attribute. Render and test a real queued message using the current request data.
- [ ] **Complete deployment and user handover docs.** Document supported PHP/extensions, web-server configuration with the public directory as document root, HTTPS, migration/seed procedure, queue worker, scheduler, backups, initial administrator provisioning, log rotation, and rollback/restore steps. The current README previously contained only Laravel starter documentation; this handoff replaces it.
- [ ] **Run acceptance testing with real roles.** Test an employee, active EDP technician, administrator, and Super Administrator from registration through request closure, including unauthorized access, upload/download, mail, reopen, follow-up, and account suspension. Record who signs off and how to report operational problems.
- [ ] **Review privacy and operations policy.** Confirm the approved email domains, privacy notice/consent language, retention period for ticket records and attachments, access to account data, and who may read logs.

### Product-scope items not in the current app

- [ ] **Approval workflow — decide whether it is still required.** The initial prompt proposed approval for sensitive request types and extra approver roles. The current request type config has no approval flags; the active workflow sends all request types directly to `submitted`, and migration history removes the approval tables. Do not reintroduce approvals without confirming the rules and approvers.
- [ ] **Report exports.** Reports currently render in HTML. PDF and Excel export, official report formatting, and signature/noted-by report output from the original brief are not implemented; the DomPDF/Excel packages are not in `composer.json`.
- [ ] **Public help and resource pages.** The landing page exists, but there is no FAQ, tutorial/how-to, contact directory/form, editable legal/privacy page, or admin-managed content system.
- [ ] **Software installation catalog and account-request shortcuts.** No software package catalog/download/admin CRUD or friendly preset pages exist.
- [ ] **Ticket conversation and in-app notification center.** There is no ticket comments/chat thread or general support chat. Selected events use queued email, but the original notification bell/unread-count and all-status-change notification experience is not implemented. The ticket detail does not currently display a full chronological request-log timeline.
- [ ] **Account audit screen.** User changes are logged to the configured audit log channel; the Accounts tab in the activity-log screen is a placeholder, despite a database migration for an account-audit table.
- [ ] **Remote support sessions — optional and gated.** No device inventory or remote session workflow exists. The original brief explicitly requires a chosen/approved remote-support tool and written office approval before implementing launch/connection features.
- [ ] **UAT/admin guide and release runbook.** Prepare short daily-use instructions for approving accounts, handling/claiming requests, resolving tickets, and producing monthly reports, plus an employee acceptance checklist.

## Important handoff note

This repository is the source of truth for what currently runs. The Word build prompt is a historical specification, not proof that each numbered step was completed. Before promising a feature, find its route/view/controller/test in the current branch and verify it in the target environment.
