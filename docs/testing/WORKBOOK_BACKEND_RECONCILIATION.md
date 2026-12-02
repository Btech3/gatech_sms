# Workbook Backend Reconciliation

**Checked:** 2026-12-02

**Evidence baseline:** full PHPUnit suite, SQLite, 135 tests / 907 assertions
**Source:** School Management Portal User Stories.xlsx supplied by the product owner

This ledger records evidence for the Student stories being started in Stage 2 and preserves all seven Dashboard story IDs for their planned Stage 4 implementation. “Partial” means code covers only some acceptance criteria; passing a tagged test does not make the entire story complete. No story below has been verified against MySQL or through authenticated live Swagger.

## Workbook tracking discrepancy

The workbook headline and delivery-stage totals report **127 stories / 254 test cases**, while the module summary totals **115 / 230**. The module summary lists **M02 “schools” as zero stories**, although the detailed stories contain **STU-001–STU-012** and Stage 2 includes them. These totals need product-owner correction in the workbook. Its story and test execution cells remain “Not Started” / “Not Run”; this ledger reports repository evidence and does not change those workbook cells.

## Stage 2 — Students

| Story | Priority | Acceptance scope retained | Workbook cases | Repository status and evidence |
|---|---|---|---|---|
| STU-001 | Must | Student list; status chips/counts; combined course/class/cohort filters; sorting and 25/50/100 pagination; profile navigation | `TC-STU-001-P`, `TC-STU-001-N` | **Partial.** Campus-scoped list, Active default, status counts, course/class filters, sorting, pagination, and 404 for cross-campus detail are implemented and covered. Cohort filtering returns an explicit 422 because cohorts do not exist; balance flag and portal row navigation are not implemented. Both tagged cases pass in SQLite. |
| STU-002 | Must | Partial case-insensitive search by name, student ID, phone, or email; reversed name order; global/header search and empty-state shortcut | `TC-STU-002-P`, `TC-STU-002-N` | **Partial.** List search covers case-insensitive name, ID, phone, email, and reversed two-part names. Global search, highlighted matches, empty-state UI, and the 10,000-record / 2-second performance target are unimplemented or unverified. Only the positive case is tagged and passes. |
| STU-003 | Must | Manual registration; generated ID and Active status; guardian details for minors; duplicate warning/link; validation; success link and audit | `TC-STU-003-P`, `TC-STU-003-N` | **Partial.** Direct Student creation was approved; required fields, optional email, minor guardian validation, duplicate conflict/link, generated `STU-YYYY-NNNN`, profile URL, and audit event are covered by passing SQLite tests. Manual creation does not create an Application or Enrollment; course assignment remains a separate workflow. |
| STU-004 | Should | CSV/XLSX template, preview and row-level validation, duplicate skipping, confirmed import/report, limits and audit | `TC-STU-004-P`, `TC-STU-004-N` | **Not started.** No import endpoint or file-processing workflow. |
| STU-005 | Should | Filtered CSV/Excel export; asynchronous large exports; sensitive-field permission rules; export audit | `TC-STU-005-P`, `TC-STU-005-N` | **Not started.** No Student export endpoint. |
| STU-006 | Must | Profile overview and personal data; role-aware balance indicator; edit audit; concurrent-edit conflict; immutable Student ID | `TC-STU-006-P`, `TC-STU-006-N` | **Partial.** Campus-scoped profile read and personal update with old/new audit values are covered; Student ID and campus are not mutable. No full profile tabs/photo, financial balance indicator, or optimistic concurrency conflict handling. Both tagged cases pass in SQLite. |
| STU-007 | Must | Read-only admission history, current/past enrollments, class/instructor/schedule data, links, and empty states | `TC-STU-007-P`, `TC-STU-007-N` | **Partial.** Existing course enrollments and class placements can be returned from their source records. Admission history, instructor/schedule detail, source links, full history, and workbook scenario coverage remain. No workbook case is tagged. |
| STU-008 | Must | Attendance history/percentage and payment/invoice position; hide payment tab without `Payments.View`; detail links | `TC-STU-008-P`, `TC-STU-008-N` | **Not started.** No student attendance or payment profile endpoint. The implementation deliberately does not fabricate a balance or percentage. |
| STU-009 | Must | Secure document upload, verification, checklist, reasoned soft-delete, malware/type validation, access audit | `TC-STU-009-P`, `TC-STU-009-N` | **Not started.** No Student document model or workflow. |
| STU-010 | Must | Status transitions with reason/effective date; withdrawn enrollment end and finance-review flag; graduated attendance lock; audit | `TC-STU-010-P`, `TC-STU-010-N` | **Partial.** Active/inactive/withdrawn/graduated transitions are validated and audited; withdrawal ends active course/class enrollments and raises a finance-review flag; attendance marking/correction is blocked for graduated students. Reactivating withdrawn students is blocked pending Academy Head approval workflow. Both tagged cases pass in SQLite. |
| STU-011 | Should | Cohort/ad-hoc groups; multiple memberships; archive rather than delete; filters and reports | `TC-STU-011-P`, `TC-STU-011-N` | **Not started.** No group/cohort models or endpoints. |
| STU-012 | Must | Append-only activity timeline with actor, timestamp, IP, event/date filters and pagination | `TC-STU-012-P`, `TC-STU-012-N` | **Partial.** Student create, personal edits, and status changes generate append-only audit records. No per-student timeline endpoint, filters, pagination, or aggregation of enrollment/payment/document activity. |

### Product decision recorded

The product owner selected **direct Student creation** for walk-in and legacy registration, without requiring an Application. This resolves the workbook’s STU-003 manual-admission question. It does not imply automatic course enrollment; that remains governed by the existing course/intake/class enrollment workflow.

## Stage 4 — Dashboard stories preserved

These are not marked complete merely because a real-data dashboard endpoint exists. Their priorities, acceptance scope, and workbook case IDs remain tracked for Stage 4.

| Story | Priority | Acceptance scope retained | Workbook cases | Dependencies | Repository status |
|---|---|---|---|---|---|
| DSH-001 | Must | Active students, classes today, attendance rate, payments received, outstanding fees; drill-downs; zero values; 3-second target at 10,000 students; hide unauthorized tiles | `TC-DSH-001-P`, `TC-DSH-001-N` | Academic session and operational data | **Partial.** Some real counts/totals exist; the five requested KPIs, drill-downs, and performance threshold are not all met. No `TC-DSH-*` test group. |
| DSH-002 | Must | Sessions ordered by start time with class/course/instructor/room/status; in-progress and cancelled treatment; empty state; session link | `TC-DSH-002-P`, `TC-DSH-002-N` | Schedule and class-session data | **Partial.** A limited session count/list is returned; required status, instructor, room, course, cancelled-session display, and UX are incomplete. |
| DSH-003 | Should | Marked/unmarked sessions, present percentage, late unmarked flag and instructor, attendance link, completed state | `TC-DSH-003-P`, `TC-DSH-003-N` | Attendance module | **Partial.** Present/absent/late counts exist; unmarked-session calculations, percentage, threshold flag, and navigation are incomplete. |
| DSH-004 | Should | Latest 10 admitted students with course/intake/date/status; profile link; sorted full list; empty state | `TC-DSH-004-P`, `TC-DSH-004-N` | Admissions module | **Partial.** A limited recent-admission application list exists, not the complete student/course/intake display or navigation. |
| DSH-005 | Must | Today/week/month payment totals by method; top five overdue balances; student payment link; permission gating; reversals excluded | `TC-DSH-005-P`, `TC-DSH-005-N` | Payments module | **Partial.** Real aggregate totals exist, but period/method breakdown, top-five list, and full acceptance coverage remain. |
| DSH-006 | Must | Register Student, New Admission, Create Class, Record Payment, Mark Attendance; open/save/cancel flows; hide unauthorized actions; role-specific set | `TC-DSH-006-P`, `TC-DSH-006-N` | Permissions and enabled modules | **Partial.** Some permission-based quick actions exist. Register Student, Mark Attendance, enabled-module handling, and form/navigation flows are missing. |
| DSH-007 | Should | Instructor, Finance Officer, Registrar home views and multi-role switching | `TC-DSH-007-P`, `TC-DSH-007-N` | Roles and permissions | **Partial.** The API returns one role label; role-specific home contents and switching are not implemented. |

## Verification and next reconciliation actions

- Current explicit workbook-group inventory: **50 distinct `TC-*` IDs** in tests; the nine Student IDs listed above pass in the full SQLite suite.
- The Student, attendance-guard, admissions-numbering, and OpenAPI changes have not been verified against local MySQL. The three new Student migrations are pending; do not apply them until the local target and backup are approved.
- No authenticated live Swagger Student workflow has been demonstrated.
- Continue row-by-row reconciliation for the remaining workbook modules. Keep each story “Partial” until all acceptance criteria and its positive and negative/edge cases have evidence; route presence alone is not completion.
