# API test cases

Use the same host, cookie jar, `Accept: application/json`, configured `Origin`, and CSRF setup described in the [Postman beginner guide](POSTMAN_BEGINNER_GUIDE.md). Examples use fictional `example.test` emails and local-only passwords.

> **Coverage boundary:** This file does not yet contain every workbook test case. The suite currently tags 21 of the 48 expected ADN/XCT/ADM positive and negative IDs; no XCT IDs and only three ADM IDs are tagged. Instructor dependency tests additionally carry `TC-INS-001-P` and `TC-INS-001-N`. Do not mark unlisted workbook cases as passed. The latest MySQL status check showed 14 migrations applied and the academic-delivery migration pending. Admissions, instructor, and academic-delivery HTTP workflows have not been verified against MySQL. See the [project status report](PROJECT_STATUS_AND_LIVE_API_VERIFICATION.md).

| ID | Endpoint and purpose | Prerequisite / request | Success | Useful failure test |
|---|---|---|---|---|
| TC-API-001 | `GET /api/v1/auth/csrf-cookie` — start cookie session | No account required. Send GET. | `204`, blank body; cookies appear in Postman. | In production over HTTP, expect `400` secure-transport response. |
| TC-API-002 | `POST /api/v1/auth/register` — create basic account | JSON: `{"first_name":"Ada","last_name":"Lovelace","email":"ada@example.test","password":"StrongPass123","password_confirmation":"StrongPass123"}` | `201`, `message` and `data` with public fields only. Account is stored unverified/inactive. | Repeat the same email, omit a required field, use a malformed email, weak/mismatched password, or include `"role":"administrator"`; expect `422`. |
| TC-API-003 | `POST /api/v1/auth/login` — create sign-in session | Account exists. JSON: `{"email":"ada@example.test","password":"StrongPass123"}` | Normal role: `200`, `data` user and cookies. Configured sensitive role: `202` MFA challenge. Neither response returns a bearer token. | Wrong credentials return generic `422`; five password failures cause `429` and `Retry-After: 900`. Verified inactive accounts are rejected. The unverified local/testing bypass does not allow sensitive-role users to complete MFA before email verification. |
| TC-API-004 | `GET /api/v1/auth/user` — inspect current signed-in identity | Complete login in the same cookie jar. | `200`, `data` public user; response is `no-store`. | Clear cookies or logout first; expect `401`. |
| TC-API-005 | `POST /api/v1/auth/logout` — end session | Signed in; send CSRF header and cookie. | `204`, no body. | After logout, call TC-API-004; it must return `401`. Without a valid session expect `401`. |
| TC-API-006 | `GET /api/v1/auth/email/verify/{id}/{hash}` — activate verified account | Use the complete signed URL from the verification email/log. No bearer token. | `200`, “Email verified. Your account is now active.” | Alter/remove signature or use expired link; expect `403`. Unknown user may return `404`; throttled link requests return `429`. |
| TC-API-007 | `POST /api/v1/auth/email/verification-notification` — resend verification | JSON: `{"email":"ada@example.test"}` | `202`, generic message. For an eligible unverified address, notification is dispatched. | Unknown address returns the same `202` body; malformed email returns `422`. A pending email address sends its email-change notification. |
| TC-API-008 | `POST /api/v1/auth/password/forgot` — request reset | JSON: `{"email":"ada@example.test"}` | `202`, generic message; local log mailer writes link to Laravel log. | Try `unknown@example.test`; response remains identical. Malformed email returns `422`. |
| TC-API-009 | `POST /api/v1/auth/password/reset` — set password using reset token | JSON: `{"email":"ada@example.test","token":"TOKEN_FROM_EMAIL_OR_LOG","password":"NewStrong456","password_confirmation":"NewStrong456"}` | `200`, reset confirmation message; prior sessions invalidated. | Reuse/alter token, wait over 30 minutes, or submit weak/mismatched password; expect `422`. |
| TC-API-010 | `PATCH /api/v1/auth/profile` — update user details | Sign in. JSON: `{"first_name":"Ada","last_name":"Lovelace","phone":"+1 555 0100"}` | `200`, message plus public `data`. | Try another user's email, a duplicate/pending email, role/state fields, invalid photo type/size; expect `422`. An unverified current email attempting email change gets `403`. |
| TC-API-011 | `GET /api/v1/auth/profile/photo` — retrieve private photo | Signed in and photo previously uploaded. | `200`, image response; not JSON. | No photo returns `404`; no session returns `401`. |
| TC-API-012 | `PUT /api/v1/auth/password` — change current password | Signed in. JSON: `{"current_password":"StrongPass123","password":"NewStrong456","password_confirmation":"NewStrong456"}` | `200`, confirmation; other database sessions invalidated. | Wrong current password, weak new password, or mismatch returns `422`. |
| TC-API-013 | `GET /api/v1/auth/email/change/verify/{id}/{hash}` — apply pending email | Request email change while signed in; open complete signed link sent to new address. | `200`, new address verified and applied. | Alter/expire link or reuse after success; expect `403`. Unknown user may return `404`. |
| TC-API-014 | `POST /api/v1/auth/login` — require MFA for a sensitive role | Use an active, verified account assigned a configured MFA-required role. | `202`, `data.enrollment_required`, and a short-lived session challenge; no authenticated profile or bearer token yet. | A regular role still gets `200`; an expired challenge receives `401`. |
| TC-API-015 | `POST /api/v1/auth/mfa/enrollment/start` and `/enrollment/confirm` — enroll TOTP | After the first `202`, request setup details and submit the current six-digit authenticator code. | Start returns `200` and a five-minute setup secret; confirm returns `200`, public identity, and eight one-time recovery codes. | Missing/invalid code returns `422`; a missing or expired challenge returns `401`. Do not save setup secrets or recovery codes in exported collections. |
| TC-API-016 | `POST /api/v1/auth/mfa/verify` — complete a returning MFA login | After password login returns `202` with `enrollment_required: false`, submit a fresh six-digit code. | `200`, public identity; `GET /api/v1/auth/user` then returns `200` with the same cookie. | Reusing a TOTP timestep returns `422`; the same code must not authenticate twice. |
| TC-API-017 | `POST /api/v1/auth/mfa/recovery` — use an emergency recovery code | Start a fresh MFA challenge and submit one unused 32-character recovery code. | `200`, authenticated public identity; the used recovery code is removed. | Reusing that code returns `422`. |
| TC-API-018 | MFA invalid-code lockout — deny repeated guesses | During a valid MFA challenge, submit five incorrect six-digit codes. | First four return `422`; fifth returns `429` with `Retry-After: 900`; password login remains locked for 15 minutes. | After the lock expires, a new password login can start a fresh MFA challenge. |

## Phase A — Roles and permissions

Before using these endpoints, an operator must run the CLI bootstrap command for an existing active, email-verified account. This assigns the only reserved System Administrator role; there is no public role-assignment endpoint. Role and permission changes use the same Sanctum cookie session and CSRF header described above.

| ID | Endpoint and purpose | Prerequisite / request | Success | Useful failure test |
|---|---|---|---|---|
| TC-ADN-002-P | `POST /api/v1/admin/roles/{role}/clone` — clone Registrar | Sign in as bootstrapped System Administrator. Clone the `Registrar / Admissions Officer` role with `{"name":"Senior Registrar"}`. | `201`; the new custom role has the same permission keys. | Try a duplicate role name; expect `422`. |
| TC-ADN-002-N | `DELETE /api/v1/admin/roles/{role}` — protect a role in use | Assign the role to at least one user, then send DELETE. | Not a success case: expect `409` and a message containing the assigned-user count; role remains. | Try deleting an unassigned built-in role; expect `409`. |
| TC-ADN-003-P | `PUT /api/v1/admin/roles/{role}/permissions` — remove `Payments.Record` | As System Administrator, replace Finance Officer permissions with its current list excluding `Payments.Record`. | `200`; matrix reports `Payments.Record` as `granted: false`. Requests to `POST /api/v1/admin/payments` then return `403`. | Try to grant a permission the actor does not hold; expect `403` and an audit event. The payment route exists, but authenticated Swagger/MySQL execution has not been verified. |
| TC-ADN-003-N | `PUT /api/v1/admin/roles/{role}/permissions` — prevent privilege escalation | Sign in as `Registrar / Admissions Officer` and attempt to update Finance Officer permissions. | `403`; matrix is unchanged and the denied attempt is recorded in `audit_logs`. | As a limited permission manager, try granting a permission not held by the actor; expect `403` and an audit event. |

## Admissions workflow (SQLite feature tests; MySQL workflow not yet verified)

Run these steps only against an approved local development database where the admissions migrations have been safely applied and a dedicated account has the required admissions permissions. Keep the same authenticated session and CSRF header. Prepare an open intake with available capacity first; course, campus, and intake administration routes are available, but you must use real records created in the same environment.

1. **Create and submit an application:** `POST /api/v1/admin/applications` with:

   ```json
   {
     "intake_id": 1,
     "first_name": "Ada",
     "last_name": "Lovelace",
     "email": "ada-applicant@example.test",
     "submit": true
   }
   ```

   Replace `1` with the ID of an open intake that has an associated course and available capacity. Expect `201`, `data.status` equal to `submitted`, an `APP-` application number, and `duplicate_applicant_warning`.
2. **Read the application:** `GET /api/v1/admin/applications/{application_id}`. Expect applicant details and status history. This requires `Admissions.View`.
3. **Start review:** `POST /api/v1/admin/applications/{application_id}/review` with `{"notes":"Eligibility checked"}`. Expect `200` and `data.status` equal to `under_review`.
4. **Accept:** `POST /api/v1/admin/applications/{application_id}/decision` with `{"decision":"accept"}`. Expect `200` and `data.status` equal to `accepted` if the intake still has capacity. A full intake must reject acceptance with `422`.
5. **Admit:** `POST /api/v1/admin/applications/{application_id}/admit` with an empty body. Expect `200`, `data.status` equal to `admitted`, and `student_id`, `student_number`, and `letter_number`. Confirm the student, enrollment, and admission-letter records exist.
6. **Test rejection on a separate under-review application:** send `{"decision":"reject","reason":"Eligibility requirements were not met"}` to the decision endpoint. Expect `200` and `rejected`; omitting the reason must produce `422`.
7. **Test waitlisting on a separate under-review application:** send `{"decision":"waitlist","waitlist_expires_at":"2027-01-30 12:00:00"}`. Expect `200`, `waitlisted`, and a queue position. `POST /api/v1/admin/applications/{application_id}/waitlist/promote` promotes the next eligible entry when capacity becomes available.
8. **Withdraw a separate eligible application:** `POST /api/v1/admin/applications/{application_id}/withdraw` with `{"reason":"Applicant changed plans"}`. Expect `200`, `withdrawn`, and a withdrawal timestamp.
9. **Check public submission:** `POST /api/v1/auth/admissions/applications` is disabled by default and returns `404` for both empty and valid request bodies. When enabled, invalid data returns `422` and a valid submission returns `201`. Do not enable public submission without the configured CAPTCHA and legal-policy integrations.

The current SQLite feature tests exercise create/review/accept/admit, waitlist/withdrawal, capacity/rejection validation, and the public flag. Only `TC-ADM-001-P`, `TC-ADM-002-P`, and `TC-ADM-004-N` are explicitly attached as workbook groups. The disabled-feature empty-body regression is also covered, but is not assigned a workbook ID because the workbook is unavailable in this workspace. None of these admissions success steps was executed against MySQL.

## Student registry and manual registration (SQLite feature tests; MySQL not verified)

The Student API supports campus-scoped listing, search, student details, direct manual creation, personal-detail updates, and status changes. Direct creation without an application was approved for walk-in and legacy records. A manual Student record is not automatically enrolled in a course; use the existing enrollment workflow with a real course and intake.

1. Sign in as a user with `Students.View` and access to the relevant campus. `GET /api/v1/admin/students` returns active students by default, paginated 25 at a time, with visible status counts. Use `status=all|active|inactive|withdrawn|graduated`, `search` (at least two characters), `course_id`, `class_id`, `sort_by`, `sort_direction`, and `per_page=25|50|100` to filter and sort. Cohort filtering returns `422` until cohort management exists.
2. Register a walk-in student with `POST /api/v1/admin/students` and `Students.Create`:

   ```json
   {
     "campus_id": 1,
     "first_name": "Ada",
     "last_name": "Lovelace",
     "date_of_birth": "2000-12-10",
     "gender": "female",
     "phone": "+1 555 123 4567",
     "email": "ada@example.test"
   }
   ```

   Expect `201`, a `STU-YYYY-NNNN` student number, Active status, an audit event, and `profile_url`. Email is optional. For a student under 18, guardian name and phone are required. Duplicate email or phone-plus-date-of-birth matches return `409`; an existing-record link is included only when the actor can view that student.
3. Read the profile with `GET /api/v1/admin/students/{student}`. Update personal details with `PATCH` and `Students.Edit`. Student number, campus, and status are not editable through this endpoint; changed personal fields are recorded in the audit log.
4. Change status with `PATCH /api/v1/admin/students/{student}/status` and `Students.ChangeStatus`, supplying `status`, `reason`, and `effective_on`. A withdrawal ends active course and class enrollments and sets a finance-review flag. Graduated students cannot have attendance marked or corrected. Reactivating a withdrawn student is blocked until the Academy Head approval workflow exists.
5. Test campus boundaries by requesting a student assigned to another campus; expect `404`. Requests without the matching permission return `403`.

The feature tests carry `TC-STU-001-P/N`, `TC-STU-002-P`, `TC-STU-003-P/N`, `TC-STU-006-P/N`, and `TC-STU-010-P/N`. The complete PHPUnit suite passes, but import, export, the full profile tabs, documents, cohorts, and student activity timeline are not implemented. These results are SQLite tests only; the new student migrations have not been applied to local MySQL and these routes have not been exercised through authenticated Swagger.

## Instructor creation (SQLite feature tests; live MySQL request not verified)

The local development schema includes the instructor table, but there is no prepared active administrator account for a live authenticated test. Seed and bootstrap an approved local test administrator before trying this through Postman. Never use production credentials or seed a production database as part of this test.

| ID | Endpoint and purpose | Prerequisite / request | Success | Useful failure test |
|---|---|---|---|---|
| TC-INS-001-P | `POST /api/v1/admin/instructors` — create an active instructor and optionally invite an account | Sign in as an administrator with `Instructors.Create`. Send the required profile fields and `create_user_account: true`. | `201`; instructor is active, invited user is initially inactive/unverified, has only the trusted Instructor role, and invitation is dispatched. Response does not expose a password or invitation token. | Omit `create_user_account`; instructor is still created but no user or invitation is made. |
| TC-INS-001-N | `POST /api/v1/admin/instructors` — prevent duplicate email account creation | Repeat the request with an email already assigned to an instructor. | `422` email validation error; no duplicate instructor, user, or invitation is created. | An email already used by a user is also rejected; a user without `Instructors.Create` receives `403`. Extra role IDs cannot grant a privileged role. |

Example request:

```json
{
  "staff_id": "STAFF-001",
  "first_name": "Mary",
  "last_name": "Bello",
  "email": "bello@example.test",
  "phone": "08012345678",
  "qualifications": ["BSc Education"],
  "specialisation": "Mathematics",
  "employment_type": "Full-time",
  "start_date": "2026-01-15",
  "create_user_account": true
}
```

The endpoint has focused SQLite feature tests for account creation, duplicate addresses, permission denial, ignored privileged role input, and creating an instructor without a user account. Its migration has been applied to local MySQL, but live HTTP behavior and invitation delivery have not been verified.

## Class transfer fee handling (SQLite feature tests; MySQL workflow not yet verified)

1. Prepare an enrolled student with an issued source invoice and an open target class with a configured fee in the same currency.
2. Send `POST /api/v1/admin/class-enrollments/{enrollment}/transfer` with `target_class_id` and `reason`. If the target fee is higher, expect `409` with `data.fee_difference` and no enrollment or invoice changes.
3. If the preview remains current, retry with `"confirm_fee_difference": true` and `"expected_fee_difference"` exactly matching the preview. The caller must also have `Invoices.Create`. Expect `200`, a new target enrollment, and an invoice for only the positive difference.
4. If the fee changed after preview, the retry returns a fresh `409`; review and confirm the new amount. A caller without `Invoices.Create` receives `403` and no records are changed.
5. A lower fee, mixed currencies, or missing fee baseline returns `409` for manual finance review. No credit, refund, transfer, or invoice is created.
6. Future sessions remain associated with their classes. Transferring creates the student's enrollment in the target class, making that class's schedule applicable to them; it does not move shared source-class sessions.

The targeted tests carry `TC-CLS-008-P` and `TC-CLS-008-N`. These are SQLite results only; the MySQL migration is pending and this workflow has not been tested through authenticated Swagger.

## Uploading a profile photo

For TC-API-010, choose **Body → form-data**. Add `profile_photo`, change its type from **Text** to **File**, and choose a JPG, JPEG, PNG, or WebP file no larger than 2 MB. Send as multipart form data; do not manually set a JSON `Content-Type`.

## How to decide pass/fail

Treat a test as passed only when the status, response body, and resulting behavior match the expected result. For example, after a password reset, test the new password with login and confirm the old session no longer accesses the protected user endpoint. A success status by itself is not enough.
