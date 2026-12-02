# Project status and live API verification

**Checked:** 2026-12-02

**Branch and revision:** `feature/auth-cookie-v1`, `650afb8` (the current working tree contains uncommitted Student API, lifecycle, migration, test, and documentation changes)

**Local test origin:** `http://127.0.0.1:8010`

## Executive summary

The repository contains a Laravel API backend for authentication, administration, admissions, instructors, student records, courses, classes, enrollment, schedules, attendance, payments, and dashboard summaries. It is not a complete School Management Portal: there is no student, applicant, or administrator-facing web application in this repository.

The PHPUnit suite passes on its configured SQLite test database: **135 tests, 907 assertions**. This includes focused Student registry, admission, academic-delivery, and API-documentation coverage. These results do not prove successful execution against the configured MySQL database.

The last MySQL migration-status check before the Student changes reported **14 migrations applied and the academic-delivery migration pending**. It was not rerun after adding three Student migrations, and none of those migrations was applied in this update. No production or staging database was accessed, migrated, or seeded.

Swagger's rendered UI and authenticated live business workflows were not exercised in this update. Automated HTTP tests ran against SQLite. OpenAPI route-path coverage passes, but this does not prove a successful Swagger login or MySQL workflow.

## Application structure

| Area | Contents |
|---|---|
| `app/` | API controllers, Form Requests, JSON resources, models, middleware, and authentication, authorization, audit, settings, and admissions services |
| `routes/api.php` | Versioned `/api/v1` authentication and administration routes |
| `routes/web.php` and `resources/views/` | Welcome page and Swagger UI; no user-facing portal screens |
| `database/migrations/` | 18 migration files covering authentication, MFA, instructor records, administration/admissions, academic delivery, and new Student fields/number sequences |
| `database/seeders/` | Role and permission catalogue and base seeding |
| `database/factories/` | Test data factories |
| `tests/` | PHPUnit feature coverage, including authentication and administration/admissions behavior |
| `docs/api/` and `docs/testing/` | OpenAPI contract, endpoint inventory, and manual testing guides |

Laravel reports **121 registered routes**, including 114 versioned API route registrations. The OpenAPI route-path test confirms that registered `/api/v1/auth/*` and `/api/v1/admin/*` paths are present in the specification. The OpenAPI YAML also parses successfully. These checks do not prove a full method/schema contract or successful live Swagger workflow.

## What is implemented in the repository

“Implemented” below means code and route definitions exist. It does not mean the feature has been exercised against the current MySQL schema.

| Area | Present in code | Current limitation |
|---|---|---|
| AUTH-001–004 | Session-cookie login/logout, registration, verification, password recovery, profile/password changes, idle timeout, and configured-role TOTP MFA with one-time recovery codes and five-failure lockout | Code and SQLite tests are present; MFA schema is applied only to the disposable local MySQL database. Live MFA/login and SMTP delivery remain unverified. |
| ADN-002/003 | Role catalogue, role CRUD/clone, permission matrix, permission middleware, and controlled CLI bootstrap of the first System Administrator | Schema is applied locally, but the role/permission catalogue has not been seeded in the local MySQL database. No live authenticated test has been completed. |
| ADN-001 | User listing/invitations, invitation acceptance, deactivation, soft deletion, and reset-email request routes | Schema is applied locally. Live user-management and invitation workflows remain unverified. |
| ADN-004–008 | Academy profile, campuses/rooms, academic sessions/intakes/holidays, departments, and supported system settings | Schema is applied locally. No front-end screens consume these APIs; live API workflows remain unverified. |
| ADN-009 | Audit search/export and rejected mutation routes; audit events are exercised by feature tests | Schema is applied locally. Retention and deployment operations still need end-to-end verification. |
| ADM-001–010 | API foundation for application creation, review, accept/reject/waitlist, admission into student/enrollment records, letters, withdrawal, waitlist promotion, and optional public submission | A successful admissions workflow has only been verified in SQLite tests, not in live HTTP. |
| STU-001–012 | New campus-scoped Student APIs provide filtered/searchable lists, profile reads, direct manual registration, personal-detail updates, status changes, audit events, and withdrawal/graduation safeguards | Partial Stage 2 slice only. Cohorts, import/export, full profile tabs, documents, finance/attendance profile views, Academy Head reactivation approval, and a student activity timeline remain incomplete. Course/class filters use existing enrollment data; the API does not invent balance values or enrollment records. New migrations have not been applied to local MySQL. |
| Academic delivery foundation | Course categories and course lifecycle/prerequisites/fee versions; class creation, capacity and assignments; class enrollment/transfer/withdrawal; sessions; attendance; invoices/payments; permission-aware real-data dashboard | Selected paths have passing SQLite tests, but workbook acceptance coverage is incomplete. Positive transfer fee differences now require preview, fresh confirmation, `Invoices.Create`, and invoice generation; lower fees and unknown baselines require manual finance review. Class schedules remain class-owned, and transfer changes the student's enrollment rather than reassigning shared source sessions. Recurring sessions, rescheduling, complete withdrawal finance/waitlist handling, finance adjustments/refunds/reconciliation, and several dashboard criteria remain unfinished. The academic-delivery migration is pending in local MySQL. |
| INS-001 dependency slice | `POST /api/v1/admin/instructors` creates an active instructor and optionally creates an inactive/unverified account with the trusted Instructor role and invitation | Focused SQLite tests pass and the instructor migration is applied locally. Live HTTP and actual invitation delivery have not been verified. |
| XCT-001 | Backend permission middleware and permission catalogue provide authorization building blocks | Permission-driven navigation UI/API is not present. |
| XCT-002 | None | Responsive portal UI is not present. |
| XCT-003 | Several administrative collection endpoints use pagination | Consistent list behavior across a portal UI is not implemented or verified. |
| XCT-004 | None | No legacy import pipeline or supplied legacy dataset was found in the repository. |
| XCT-005 | Authentication, backend authorization, validation, throttling, and audit building blocks exist | Backup, encryption-at-rest, retention, privacy review, and production operational controls are not proven by this code-only review. |

The exact workbook test-case trace remains incomplete. **50 distinct `TC-*` IDs** are attached to tests in the current repository, including nine Student cases (`TC-STU-001-P/N`, `TC-STU-002-P`, `TC-STU-003-P/N`, `TC-STU-006-P/N`, and `TC-STU-010-P/N`). Of the 48 expected positive/negative case IDs for ADN-001–009, XCT-001–005, and ADM-001–010, 21 IDs remain attached: all 18 ADN cases and three admissions cases; no XCT IDs are attached. Dashboard implementation has selected behavior but no `TC-DSH-*` groups. See the [workbook backend reconciliation](WORKBOOK_BACKEND_RECONCILIATION.md) for the current DSH and STU story-by-story state and the workbook total discrepancy. The passing suite must not be interpreted as all workbook acceptance cases passing.

### Least-privilege permission change

The documented role mapping is `Admin` → `Academy Administrator` and `Registrar` → `Registrar / Admissions Officer`; the separate System Administrator role is assigned only through the CLI bootstrap command.

The System Administrator seeder now excludes every permission in the `Payments`, `Invoices`, `Finance`, `Refunds`, and `Discounts` modules. Existing automated checks still verify configuration access and approval restrictions, and a new regression test covers the full module boundary. This change only takes effect in a target database when the reviewed role-permission seeder or controlled bootstrap command is deliberately run.

## Previously verified against the running local application

Swagger UI was previously opened at `http://127.0.0.1:8010/docs/api`; at that time the OpenAPI document loaded and exposed 68 operations. The following requests were sent from Swagger or checked over HTTP before the current instructor endpoint and documentation update:

| Request | Observed result | What this proves |
|---|---|---|
| `GET /up` | `200` | Laravel health route responds. |
| `GET /docs/api` | `200` | Swagger UI page is served. |
| `GET /docs/api/openapi.yaml` | Loaded by Swagger UI | The specification is served and the UI can parse/render it. |
| `GET /api/v1/auth/csrf-cookie` | `204`; `XSRF-TOKEN` and `laravel-session` cookie names were returned | CSRF/session bootstrap works on the local origin. Cookie values were not recorded. |
| `GET /api/v1/auth/user` without a login session | `401` with `Unauthenticated.` | Protected identity access is denied when unauthenticated. |
| `POST /api/v1/auth/register` with `{}` | `422`; required-field errors for first name, last name, email, password, and confirmation | The live registration route and backend validation execute. No account was created by this invalid request. |
| `POST /api/v1/auth/admissions/applications` with `{}` | `422`; required-field validation errors | This was observed before the feature-gate fix. The updated route now checks the disabled flag in middleware before request validation; a SQLite test confirms the intended `404`. The live server was not rechecked after the code change. |

The admissions public-submission feature flag reports **false** in the local Laravel configuration. The prior `422` exposed that the controller-level check ran too late: the Form Request had already validated the empty payload. The check now runs as route middleware, and SQLite regression coverage verifies that disabled submissions consistently return `404` before validation. A valid live submission was not attempted.

A temporary local server returned `200` for `/up`, `/docs/api`, and `/docs/api/openapi.yaml` during the prior instructor check; the served document matched the repository file at that time. The server was stopped afterward. At that time, `POST /api/v1/admin/instructors` was guarded by Sanctum authentication, idle-session enforcement, MFA verification, and `Instructors.Create`; it was not executed because no authorized local test credentials were prepared. The current route table has since grown to 114 versioned API route registrations, but no new authenticated live check was performed.

The previous read-only MySQL check found five user rows, with **zero active** and **zero email-verified** accounts. No password was available for a known test account. No login credentials were guessed, no user was created or modified, and no mail was sent. Therefore these flows remain unverified live:

- Successful login, session-cookie authentication, `/auth/user` returning `200`, and logout.
- Successful email verification/password recovery and actual SMTP delivery.
- Any protected administration, admissions, or instructor operation that reads or writes business data.

## Step-by-step Swagger check performed

These are the low-risk requests executed in the previous live session; they do not create or alter school records. They are historical and have not been repeated since the latest code changes.

1. Start the server from the repository folder:

   ```powershell
   php artisan serve --host=127.0.0.1 --port=8010
   ```

2. Open `http://127.0.0.1:8010/docs/api`. The expected result is the School Management Portal Swagger page.
3. Expand **GET `/api/v1/auth/csrf-cookie`**, select **Try it out**, then **Execute**. The expected and observed result is `204`; the browser receives the XSRF and session cookies.
4. Expand **GET `/api/v1/auth/user`** and execute it without logging in. The expected and observed result is `401` with `{"message":"Unauthenticated."}`.
5. Expand **POST `/api/v1/auth/register`**, set the request body to `{}`, and execute. The expected and observed result is `422` with required-field errors. This is a validation check, not a successful registration.
6. Expand **POST `/api/v1/auth/admissions/applications`**, set the request body to `{}`, and execute. With the updated code and `ADMISSIONS_PUBLIC_ENABLED=false`, expect `404` before validation. This does not test a completed submission. The previously observed live result was `422`; a live recheck is still required after restarting/reloading the local server.
7. Check `GET /up` separately; the observed result is `200`.

### How to finish an authenticated Swagger workflow

There is currently no active, verified local account with known test credentials, so a valid login test cannot be completed without preparing a local test account. Authentication and authorization migrations are applied to the confirmed disposable local database, but the role/permission catalogue has not been seeded and the academic-delivery migration remains pending. Do not use production credentials. After preparing and verifying an authorized local test account:

1. Keep Swagger and the API on the same host and port.
2. Expand **POST `/api/v1/auth/login`**, enter the test account's email and password, and execute. Expect `200` and a public `data` user object, with no bearer token in the response.
3. Execute **GET `/api/v1/auth/user`** in the same Swagger browser session. Expect `200` and that user's public profile.
4. Test only endpoints appropriate to the account's assigned role and campus.
5. Execute **POST `/api/v1/auth/logout`**. Expect `204`.
6. Execute **GET `/api/v1/auth/user`** again. Expect `401`.

Do not treat an unauthenticated `401` as proof that a protected business operation works. Each workflow must be tested with authorized and unauthorized accounts and checked for the expected database result.

## Safe next steps

Use the [production release runbook](PRODUCTION_RELEASE_RUNBOOK.md) before selecting a deployment target. This update checked migration status only on the confirmed disposable local database; it did not connect to, migrate, or deploy to staging or production.

1. Restart the local Laravel server on port 8010 and confirm `/up`, Swagger UI, and the current OpenAPI specification load. Laravel currently reports 114 versioned API route registrations; this is not a count of fully verified operations.
2. Seed the role/permission catalogue only in the approved disposable local database, then provision a dedicated active, verified test administrator through the documented bootstrap process. No test-account credentials are currently available.
3. Complete the Swagger cookie-session workflow, then test authorized and unauthorized user, instructor, and admissions operations against local MySQL, checking expected database changes and rejection cases.
4. Apply the reviewed Student migrations only after approving the disposable local MySQL target; then run the Student list/create/update/status workflows through authenticated Swagger and compare against SQLite results.
5. Complete remaining Student criteria (cohorts, imports/exports, profile detail tabs, documents, and activity history), then reconcile Admissions and Courses against their workbook tests.
6. Expand tests and documentation to cover all missing workbook IDs, especially XCT-001–005 and ADM-003–010.
7. Continue into real Classes & Enrollment, Schedule, Attendance, and Payments data before completing dashboard widgets. Do not add placeholder figures.
8. Implement the missing portal UI, responsive layouts, permission-driven navigation, and legacy-import process as separately scoped work.
9. Rehearse MFA migration and enrollment/login/recovery/replay/lockout/logout behavior in staging, and verify SMTP/queue delivery plus privacy, backup, encryption, and retention controls before production.

Related references: [endpoint inventory](../api/endpoint-inventory.md), [OpenAPI specification](../api/openapi.yaml), [Postman beginner guide](POSTMAN_BEGINNER_GUIDE.md), and [API test cases](API_TEST_CASES.md).
