# Postman beginner guide

This guide uses the API that exists today: a session cookie, not an access token. It assumes Windows PowerShell, Laravel, and the local server.

## Simple definitions

- An **API** is a way for one program to ask another program to do something.
- A **request** is the question you send. A **response** is the server's answer.
- The **method** says what kind of action to take: GET reads, POST submits, PATCH updates selected details, and PUT replaces/changes a specific setting.
- A **URL** is the address of the operation.
- A **header** is extra information attached to a request, such as “expect JSON.”
- **JSON** is a structured way to write data using names and values.
- A **cookie** is a small browser/Postman-managed value that keeps your session signed in.
- A **status code** is a number describing the result: 2xx usually succeeded, 4xx usually means the request needs correction or authentication, and 5xx means a server problem.

## Install and prepare Postman

1. Download Postman from [postman.com/downloads](https://www.postman.com/downloads/), install it, and open the application.
2. Select **Workspaces → My Workspace** (or your current workspace).
3. Select **New → Collection** and name it `School Management Portal - Local`.
4. Create an environment named `SMP Local`.
5. Add variables:

   | Variable | Initial value |
   |---|---|
   | `base_url` | `http://127.0.0.1:8010` |
   | `spa_origin` | `http://localhost:5173` |

6. Select `SMP Local` in the environment picker.
7. Open the project's `.env` and ensure it contains the local server's host and port in both settings. For the example `8010` server, use:

   ```env
   APP_URL=http://localhost:8010
   SANCTUM_STATEFUL_DOMAINS=localhost,localhost:8010,127.0.0.1,127.0.0.1:8010,localhost:5173,127.0.0.1:5173,::1
   ```

   Keep any additional approved local SPA domains already present in your file.
8. Clear configuration cache, then start the backend from the project directory:

   ```powershell
   php artisan config:clear
   php artisan serve --host=127.0.0.1 --port=8010
   ```

   Leave this PowerShell window open while testing.

   Before testing administration or admissions, run `php artisan migrate:status`. The last local MySQL check showed 14 migrations applied and the academic-delivery migration pending. Do not apply it until you have confirmed `.env` targets the intended disposable development database and have an approved backup. This does not confirm any other environment; use the [production release runbook](PRODUCTION_RELEASE_RUNBOOK.md) for staging or production.
9. Open a second PowerShell window in the project directory and run `php artisan queue:work database`. Leave it open while testing registration so queued verification mail is processed. The default local `log` mailer records the message; it does not send mail to an inbox.
10. For each request, use `{{base_url}}` at the start of the URL. Save it into the collection with **Save**.

## Set up the cookie session

1. Create a request named `Bootstrap CSRF cookies`.
2. Select **GET** and enter `{{base_url}}/api/v1/auth/csrf-cookie`.
3. Add `Accept` = `application/json`.
4. Select **Send**. Expect `204 No Content`; a blank response body is normal.
5. Use Postman's **Cookies** button for `127.0.0.1` and confirm cookies exist, including `XSRF-TOKEN` and the session cookie (default name `laravel-session`).
6. For POST, PUT, and PATCH requests sent as the first-party session client, add `X-XSRF-TOKEN` with the URL-decoded value of `XSRF-TOKEN`. Postman sends the session cookie from the same host automatically.
7. Add these headers to JSON requests:

   | Header | Value |
   |---|---|
   | `Accept` | `application/json` |
   | `Origin` | `http://localhost:5173` |
   | `Content-Type` | `application/json` (Postman usually sets this when Body → raw → JSON is selected) |

   The origin must be listed in `SANCTUM_STATEFUL_DOMAINS` for the cookie session flow.

## Create and run a request

1. In your collection, select **Add request** and give it a clear name.
2. Choose the HTTP method and enter the URL.
3. Add the headers shown for that endpoint.
4. If there is a JSON body, choose **Body → raw → JSON** and paste the complete example.
5. Select **Send**.
6. Read the status shown above the response body. Compare the body with the example in [API test cases](API_TEST_CASES.md).
7. Select **Save** so the request remains in the collection.

## Authentication in Postman

There is **no access token** returned by login. Keep using the same Postman cookie jar:

1. Bootstrap CSRF cookies.
2. Register or prepare an account, then send `POST /api/v1/auth/login`.
3. Postman retains the `laravel-session` cookie for the same host.
4. Use `GET /api/v1/auth/user` to confirm the session.
5. Send the current URL-decoded `XSRF-TOKEN` cookie in `X-XSRF-TOKEN` on state-changing requests.
6. Logout, then confirm the current-user endpoint returns `401`.

Do not put a session cookie into `Authorization: Bearer ...`; that is not this application's login flow.

## Testing authenticator-app MFA

This flow applies to accounts assigned a configured sensitive role. Use a dedicated test account only; never use production credentials or share MFA secrets, recovery codes, or session cookies.

1. Request `GET {{base_url}}/api/v1/auth/csrf-cookie`.
2. Log in using `POST {{base_url}}/api/v1/auth/login`. Expect `202` and `data.enrollment_required: true` for a first-time MFA user. Postman must keep the session cookie from this same host.
3. Send `POST {{base_url}}/api/v1/auth/mfa/enrollment/start` with **Body → raw → JSON** and `{}`. Expect `200`; the response contains a setup secret and an `otpauth://` URI that expires with the five-minute challenge.
4. On your phone, open an authenticator app (for example, Microsoft Authenticator, Google Authenticator, or another TOTP-compatible app). Choose the manual setup-key option and enter the returned secret. Do not save the secret in the Postman collection.
5. Send `POST {{base_url}}/api/v1/auth/mfa/enrollment/confirm` with `{"code":"123456"}`, replacing the sample with the current six-digit code from the app. Expect `200`. The response shows eight one-time recovery codes; store them in an approved password manager. They will not be returned again.
6. Send `POST {{base_url}}/api/v1/auth/logout`, then log in again. Expect `202` with `data.enrollment_required: false`.
7. Send `POST {{base_url}}/api/v1/auth/mfa/verify` with the current six-digit code. Expect `200`, then send `GET {{base_url}}/api/v1/auth/user`; expect `200`.
8. If you have lost access to the authenticator, start a fresh login challenge and send one unused recovery code to `POST {{base_url}}/api/v1/auth/mfa/recovery`. Expect `200`; a second use of the same code must return `422`.
9. An invalid or replayed authenticator code returns `422`. Five invalid codes lock the account for 15 minutes (`429`, `Retry-After: 900`). A challenge expires after five minutes; log in again to create a new one.

For every POST, keep the same cookie jar and send the current decoded `XSRF-TOKEN` cookie as `X-XSRF-TOKEN`. Do not export or share a Postman collection containing cookies, MFA setup secrets, or recovery codes.

## Previous Swagger checks and current server availability

These requests were previously executed against the local Swagger UI at `http://127.0.0.1:8010/docs/api`:

| Request | Expected result | Observed result |
|---|---|---|
| `GET /api/v1/auth/csrf-cookie` | `204`; browser-managed XSRF and session cookies | `204`; both cookie names were present |
| `GET /api/v1/auth/user` without login | `401` | `401`, `Unauthenticated.` |
| `POST /api/v1/auth/register` with `{}` | `422` with required-field errors | `422` with all five required fields reported |
| `POST /api/v1/auth/admissions/applications` with `{}` | `404` while public admissions are disabled; no application created | The earlier live check returned `422` before the middleware fix. The new SQLite regression test confirms the disabled gate returns `404` before validation; live HTTP has not yet been rechecked. |

The requests in the table are earlier live local HTTP observations, not results from this turn. A successful login and authenticated business operation remain unverified: no active, verified local administrator with known test credentials was available. The feature suite in this turn ran against SQLite. The latest MySQL migration-status check showed the new academic-delivery migration is still pending; it was not applied. The invalid requests above do not create accounts or applications.

## Phase A: test roles and permissions

These are protected administrator APIs. Registration does not grant a role, and there is no public API for making someone an administrator.

### Prepare the first administrator (one-time, in PowerShell)

1. Make sure a user account already exists, is active, and has verified its email address.
2. Do not try to bypass email verification if the account has not completed it.
3. In a PowerShell window opened in the project folder, run this command, replacing the example with that user's email:

   ```powershell
   php artisan app:bootstrap-system-administrator admin@example.test
   ```

4. Expect `System Administrator access has been assigned.` The command creates the approved default roles and permission catalogue as needed. It fails if no matching active, verified account exists or if a System Administrator has already been bootstrapped.
5. In Postman, bootstrap CSRF cookies and log in as that account using the same cookie jar.

Do not use the command as part of routine user registration. It is an operator-only bootstrap path and is intentionally not an HTTP endpoint.

### Try the role and permission requests

All examples use `{{base_url}}`, the same `Origin`, session cookie, and CSRF header set up earlier. Add `X-XSRF-TOKEN` for POST, PATCH, PUT, and DELETE requests.

1. **List default roles:** send `GET {{base_url}}/api/v1/admin/roles`. Expect a paginated `data` list with role names, assigned-user counts, and permission keys. The approved mapped labels include `Academy Administrator` and `Registrar / Admissions Officer`.
2. **Read the permission catalogue:** send `GET {{base_url}}/api/v1/admin/permissions`. Expect the workbook-supported modules and their actions.
3. **Clone a role:** send `POST {{base_url}}/api/v1/admin/roles/{registrar_role_id}/clone` with:

   ```json
   {
     "name": "Senior Registrar",
     "description": "A custom role cloned from the registrar defaults."
   }
   ```

   Expect `201`. The new role copies the source role's permissions. A role created with `POST /api/v1/admin/roles` instead starts with no permissions.
4. **Read a role's matrix:** send `GET {{base_url}}/api/v1/admin/roles/{role_id}/permissions`. Each action includes its permission key and whether it is granted.
5. **Replace a role's permissions:** send `PUT {{base_url}}/api/v1/admin/roles/{finance_officer_role_id}/permissions` with:

   ```json
   {
     "permissions": [
       "Dashboard.View",
       "Payments.View",
       "Invoices.Create",
       "Reports.View",
       "Reports.Finance"
     ]
   }
   ```

   This example removes `Payments.Record` from Finance Officer. Read the returned matrix and confirm that permission is no longer granted. An authenticated user without `Permissions.Manage` receives `403`; a manager cannot grant permissions they do not personally hold.
6. **Try the assigned-role delete guard:** send `DELETE {{base_url}}/api/v1/admin/roles/{role_id}` for a role assigned to a user. Expect `409` with the assigned-user count. Built-in roles cannot be deleted.

The backend now includes course, class, enrollment, schedule, attendance, invoice, payment, and dashboard routes. There is still no frontend navigation interface. Automated HTTP tests exercise selected backend workflows on SQLite; they do not prove authenticated Swagger or MySQL behavior.

## Phase A continuation: academy setup, settings, and audit logs

These steps use the same authenticated Postman session as the role tests. The API requires the new administration migrations to exist in the selected database. The automated tests run on SQLite; they do not migrate or verify the configured MySQL database. Before applying migrations locally, confirm `.env` targets a development database and take a backup. Only then run `php artisan migrate` from the project directory; do not run it against production without the normal release and backup approvals.

1. **Check the signed-in user and permissions:** send `GET {{base_url}}/api/v1/auth/user`. Use the one-time CLI bootstrap instructions above if an existing active, verified account does not yet have the System Administrator role.
2. **Read the academy profile:** send `GET {{base_url}}/api/v1/admin/academy-profile`. Before first setup, `data` is null.
3. **Set academy details and logo:** send `PUT {{base_url}}/api/v1/admin/academy-profile`. Select **Body → form-data**. Add `name` (Text), `currency` (Text, for example `NGN`), `timezone` (Text, for example `Africa/Lagos`), and optional `address`, `email`, `phone`, `registration_number`, `date_format`, and `letterhead`. Add `logo` as a **File**. Only PNG/JPG/JPEG up to 2 MB is accepted. Expect `200` and a `data.logo_url`.
4. **Create a campus:** send `POST {{base_url}}/api/v1/admin/campuses` with **Body → raw → JSON**:

   ```json
   {
     "name": "North Campus",
     "address": "10 School Road",
     "phone": "+2348000000000",
     "email": "north@example.test"
   }
   ```

   Expect `201`. Non-bootstrap campus managers are automatically assigned to a campus they create. Save its returned `data.id` for the room request.
5. **Create a room:** send `POST {{base_url}}/api/v1/admin/campuses/{campus_id}/rooms`:

   ```json
   {
     "name": "Lab 1",
     "capacity": 30,
     "type": "lab",
     "status": "active"
   }
   ```

   Room names must be unique within a campus. The API returns `409` if deactivation conflicts with future scheduled sessions.
6. **Create a department:** send `POST {{base_url}}/api/v1/admin/departments`:

   ```json
   {
     "name": "ICT",
     "description": "Information and communications technology"
   }
   ```

   `GET /api/v1/admin/departments` lists departments and their course/user counts. Deleting a department that is still in use returns `409`.
7. **Create an academic session:** send `POST {{base_url}}/api/v1/admin/academic-sessions`:

   ```json
   {
     "name": "2027/2028",
     "starts_on": "2027-01-01",
     "ends_on": "2027-12-31",
     "is_current": true
   }
   ```

   Session dates cannot overlap. Marking a different session current clears the prior session's current flag.
8. **Create an intake:** send `POST {{base_url}}/api/v1/admin/intakes`, using the session ID returned above:

   ```json
   {
     "academic_session_id": 1,
     "campus_id": 1,
     "name": "January 2027",
     "starts_on": "2027-01-15",
     "applications_open_at": "2026-10-01 00:00:00",
     "applications_close_at": "2026-12-15 23:59:59",
     "capacity": 80
   }
   ```

   The close time must be later than the open time. Campus-specific intakes are only visible to users assigned to that campus.
9. **Add a holiday:** send `POST {{base_url}}/api/v1/admin/academic-holidays` with `name`, `holiday_date` (`YYYY-MM-DD`), and optional `academic_session_id`/`campus_id`.
10. **Change a supported setting:** send `PUT {{base_url}}/api/v1/admin/settings/discount.approval_threshold_percent` with:

    ```json
    {
      "value": 15
    }
    ```

    Expect `200`, the saved setting, and an audit row. Setting values are validated against a fixed catalog; unsupported keys and notification-provider secrets are not accepted. The catalog is the source for future workflows; this API does not retroactively change posted financial records.
11. **Search audit logs:** send `GET {{base_url}}/api/v1/admin/audit-logs?entity_type=student&entity_id=456`. You can also filter by `user_id`, `module`, `action`, `from`, and `to`; `per_page` can be 25, 50, or 100.
12. **Export audit logs:** send `GET {{base_url}}/api/v1/admin/audit-logs/export` with the same filters. Expect a CSV download. The export itself is audited. Try `DELETE {{base_url}}/api/v1/admin/audit-logs/{id}`; it returns `405`, logs the attempt, and keeps the original row.

The repository includes an admissions API foundation and related student/enrollment models, but there is no applicant/student portal UI or production payment workflow. Admissions success flows have SQLite feature tests, but have not been verified through a live MySQL HTTP workflow. These manual setup steps do not verify frontend or operational acceptance criteria.

## Phase B: create an instructor record

This is the first dependency step toward real class and schedule data. Do not treat it as a dashboard feature. The endpoint requires an authenticated user with `Instructors.Create`; a user role supplied in the request cannot grant additional access. Before trying it, start Laravel, ensure the local database migrations are applied, seed the role/permission catalogue through the approved local setup, and sign in as an authorized test administrator. The application currently has no prepared administrator credentials, so the steps below are a manual procedure, not a claim that a live request has passed.

1. In Postman, use the same host and cookie jar from **Set up the cookie session**. Confirm that the signed-in test administrator can access protected API routes.
2. Create a request named `Create instructor`. Select **POST** and enter `{{base_url}}/api/v1/admin/instructors`.
3. Add `Accept: application/json`, the configured `Origin`, `Content-Type: application/json`, the session cookie, and the current URL-decoded `X-XSRF-TOKEN` header.
4. Select **Body → raw → JSON** and enter:

   ```json
   {
     "staff_id": "STAFF-001",
     "first_name": "Mary",
     "last_name": "Bello",
     "email": "mary.bello@example.test",
     "phone": "08012345678",
     "qualifications": ["BSc Education"],
     "specialisation": "Mathematics",
     "employment_type": "Full-time",
     "start_date": "2026-01-15",
     "create_user_account": true
   }
   ```

5. Select **Send**. Expect `201` and an instructor record in the response. When `create_user_account` is true, the server creates an inactive, unverified user with only the Instructor role and queues an invitation; the response must not contain a password, invitation token, or secret. The invitee becomes active only after accepting the invitation.
6. Submit the same instructor email again. Expect `422` and no second instructor or user. If the acting account lacks `Instructors.Create`, expect `403`; if no session exists, expect `401`.
7. Check that the created instructor and optional user/account invitation are present in the local database or response as appropriate. Do not claim that notification delivery succeeded merely because the invitation was queued.

The route has focused automated feature tests on SQLite. The live request, notification delivery, and current Swagger rendering remain unverified while the server is unavailable.

## Courses, classes, schedule, attendance, and payments

These are API workflows, not UI checks. Use an account with the matching permissions, one cookie jar, and the CSRF header for every write request. Use IDs returned by earlier requests; do not copy production data into a local test.

1. In Swagger, open **Courses** and create a course category, then create a course with its duration, delivery mode, and currency. Publish it. Expect `201` for creation and `200` with active status after publishing.
2. In **Classes**, create a class using an active course, an open intake, a campus, and an active room. Publish the class. Expect `201`, then `200`; the class must be in `upcoming` or `active` state before enrollment.
3. Use a student who has an active admission enrollment for that course and intake. Submit `POST /api/v1/admin/class-enrollments` with `class_id` and `student_id`. Expect `201`. A student from another campus, a student not admitted to that intake, or a full class is rejected with `422`.
4. Create a scheduled session with a room and start/end times inside the class dates. A conflicting room booking returns `422`. For instructor sessions, the instructor must be active, assigned to the class, and free at that time.
5. Mark attendance at `POST /api/v1/admin/scheduled-sessions/{session_id}/attendance` with a `records` array of enrolled student IDs and statuses (`present`, `absent`, `late`, or `excused`). Expect `200`; records are locked and audited. Future sessions, cancelled sessions, non-enrolled students, and sessions outside the configured marking window return `422`.
6. Correct an existing record with `PATCH /api/v1/admin/scheduled-sessions/{session_id}/attendance/{record_id}` and both `status` and `reason`. Expect `200` and an audit entry. Only Academy/System Administrators can correct after 30 days or class closure.
7. Complete the session with `POST /api/v1/admin/scheduled-sessions/{session_id}/complete` after its end time and after every enrolled student has a record. Expect `200`. The class cannot close while it has unfinished sessions or missing attendance.
8. A payment requires an issued/partial invoice for that student and currency. Class enrollment creates invoices only when `enrollment.generate_invoice` is enabled and there is a configured non-zero fee. Submit `POST /api/v1/admin/payments` with `student_id`, `amount`, `currency`, `method`, `payment_date` (`YYYY-MM-DD`), and `invoice_id`. Non-cash methods also require `reference`. Expect `201`, a receipt number, allocations, and updated invoice balance. Future dates and overpayments are rejected unless the payment setting explicitly permits overpayment; duplicate references return a warning.
9. Load `GET /api/v1/admin/dashboard`. Values are built from real records and permissions; missing source data is not fabricated. Payment data is omitted when the user lacks `Payments.View`.

The full workflow has not been run against the configured MySQL database or through an authenticated Swagger session. The regression suite's SQLite results are reported separately and do not imply those live checks passed. Transfer fee preview and positive-difference confirmation are implemented, but lower-fee credits/refunds still require finance review. Rescheduling/make-up sessions, finance adjustments/refunds, and offline attendance remain incomplete; do not treat these steps as proving those stories.

## Troubleshooting

- **Could not get a response:** confirm Laravel is still running and the URL uses the same port.
- **419 / CSRF error:** call the CSRF-cookie endpoint again, refresh the decoded XSRF cookie header, and retry with the same host.
- **401 Unauthenticated:** log in again and check that Postman has not switched host between `localhost` and `127.0.0.1`.
- **400 Secure transport required:** production is configured to require HTTPS; local HTTP is for local/testing only.
- **No email arrived:** confirm the queue worker is running. The local default is the `log` mailer, so inspect `storage/logs/laravel.log` after the job is processed; SMTP is not configured by default.
- **Reset link page is missing:** the backend has a reset endpoint but no frontend form. Submit the email's token to the reset API as shown in the test cases.

Continue in this order: [test data and execution order](TEST_DATA_AND_EXECUTION_ORDER.md), [API test cases](API_TEST_CASES.md), then [authentication scenarios](AUTHENTICATION_TESTING.md).
