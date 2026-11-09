# Student form lookup repair

Base: `257d39012e3f79b8f87bb1872dba151d58213ad1` (develop after PR #194).
The manual academic-level selector is removed from both student forms. Editing
preserves the recorded level. Creation uses the first active level returned by
the ordered lookup automatically, preserving the existing required API field.

## Cause and behavior

AddStudentPage and EditStudentPage used generic academic CRUD lists. A normal
Student Affairs operator with students.view/manage and a valid scope could get
403 from academic-programs (academic_structure.view is separate), while the
generic student-statuses read returned an empty scoped list. The old loader
parsed non-401 error envelopes as empty arrays without reporting the rejection.
Generic pagination could also omit valid options after the first page.

The forms now read a small dedicated projection:

`GET /api/v1/students/form-options[?student_id=11]`

It requires existing StudentPolicy viewAny plus create, or update on the actual
student when student_id is supplied. Program options use existing
DataScopeService::scopePrograms. Active programs/statuses are returned in a
deterministic order; an inactive current program/status is retained for an
authorized edit so opening the form does not silently replace it. Creation also
gets active academic levels in their existing level order. Edit gets no level
choices. This is a private/no-store read without writes, new grants or access to
academic CRUD. Existing administrator/VP authority remains centralized.

The frontend checks HTTP/envelope errors, aborts stale reads, reports failures
with explicit retry and blocks saving before successful loading. Empty scoped
choices have an explicit explanation. Edit responses are matched to their
student target. The edit form and its PUT payload omit
current_academic_level_id entirely, preserving the level currently stored on
the server, including when it changes independently. Add has no level control:
after options load, it assigns the first ordered active level internally and
sends its actual ID with the create request. It never assumes that the first
level has ID 1. If no active level exists, it shows a configuration error with
retry and keeps creation disabled.

Program-transfer, graduation-status and progression guards/writers were not
changed. Showing a lookup does not bypass those existing save rules. The API
base and office navigation helpers are reused; both Student Affairs and the
administrative VP use the same repaired forms. No shared CSS/components or
portal design were changed. The two remaining academic fields in both forms share two
columns and stack at the existing mobile breakpoint.

## Original PR verification (2026-11-09)

PHP 8.4.14, SQLite 3.49.2, PHPUnit 12.5.30, Node 24.11.0 and Vite 8.0.16;
existing locked dependencies reused without manifest/lockfile changes.

| Check | Actual result |
| --- | --- |
| StudentFormOptionsTest + StudentStatusStatementTest + StudentDisciplineInterfaceTest | **24 passed, 168 assertions**, actual Laravel HTTP middleware and synthetic isolated SQLite. |
| New form component tests + existing statement/discipline suites | **16 passed**, actual React/router events in the existing no-layout host with synthetic responses. |
| Changed JS ESLint / new test syntax | Passed. |
| Changed PHP syntax / Pint | Passed. |
| Composer validate / platform requirements | Passed. |
| Frontend production build | Passed; existing large-chunk warning remains. |
| git diff --check | Passed. |

Backend tests reproduce the generic academic-program denial and empty generic
status list for an ordinary scoped editor, then verify 21 complete scoped
program options, statuses, levels, read-only behavior, missing permission and
foreign-target rejection, inactive-current retention and invalid input. An
actual PUT changing an ordinary student status keeps level 2 and the exact
official-result row unchanged; attempting a direct level change still gets409.

Component tests exercise both existing edit routes, populated program/status
selectors, absence of the edit level control and payload field, status
selection/save, automatic add-level assignment, denial feedback and explicit retry.
These tests have no layout engine and do not establish visual acceptance.

**Live browser/responsive acceptance is unexecuted.** The permitted browser
reported `The browser access host is unavailable`; inventory confirmed no
browser/native surfaces, with both the browser host and native pipe unavailable.
Local Laravel and Vite with the synthetic fixture were prepared, but no browser
interaction or desktop/390px screenshot was possible. No alternate automation
or rendered-source substitute was used. Those servers were stopped. No
MariaDB locking or production-data verification is claimed.

UI reference sources: existing AddStudentPage, EditStudentPage and
StudentProfilePage; retain their Cairo/RTL fields, borders, spacing and actions.
Manual acceptance when a permitted browser is available: open edit in both
portals, open the program/status selectors, verify no level selector, save an
ordinary permitted status change and check the stored level; open add and verify
it has no level selector and saves using the first configured active level;
test denial/retry and desktop/390px layout against the
existing pages. No current screenshots are supplied as accepted evidence.

## Reproduction and release

```powershell
# From backend: disposable synthetic SQLite only, never university data.
php tests/browser/prepare-student-form.php D:/TEMP/student-discipline-form-demo.sqlite D:/TEMP/student-form-private-credentials.json
php vendor/bin/phpunit tests/Feature/StudentFormOptionsTest.php tests/Feature/StudentStatusStatementTest.php tests/Feature/StudentDisciplineInterfaceTest.php
# From frontend:
node --test --test-concurrency=1 tests/components/student-form-options.mjs tests/components/student-status-statement.mjs tests/studentDiscipline.test.mjs tests/components/student-discipline.mjs
npm run build
```

Use APP_ENV=testing, explicit local SQLite/DB_URL and a local-only API target
for a future browser run; keep tokens and helpers outside Git. Release backend
route/controller and rebuilt frontend assets together. Refresh the route cache
through the existing deployment process if used. No SQL, migration, permission
grant/sync or dependency change is required. No merge, deployment or production
connection was performed.

## Follow-up: remove the creation selector

Only AddStudentPage, its existing component tests, and this document change.
The backend create validator still requires current_academic_level_id; the
frontend supplies it internally from the ordered lookup, without changing the
API contract, student progression, existing records, or ministry enrollment.
The program/status fields reuse EditStudentPage's existing two-column layout.
UI references are the existing AddStudentPage, EditStudentPage and
StudentProfilePage in frontend/src/features/student-affairs/pages/.

Validation: the updated component suite passes all five tests. It submits a
complete new student without a level control, checks an initial level ID of 37
(ahead of ID 5 in the server's supplied order), and blocks creation when no
initial level exists. Both edit-route regressions and denied-request retry
also pass. Changed-file ESLint passes. The new creation regression fails on
the original AddStudentPage, where the unwanted selector is present.
An isolated production bundle exporting the actual AddStudentPage and
EditStudentPage also builds successfully with Vite 8.0.16 (431 modules).

These component checks use synthetic responses in the documented no-layout
host; they are not production, database, or visual acceptance. The full
application build and PHP suites were not rerun in the partial checkout.
An attempted real-browser comparison against a temporary local fixture could
not run: the cloud browser returned ERR_CONNECTION_REFUSED for the local
preview. No new rendered desktop or mobile acceptance is claimed.

