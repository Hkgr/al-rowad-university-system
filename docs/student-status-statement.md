# Student Affairs: status statement

Base: develop `92d2e70c090f9ca31c8d48395cc78321c0fb9eb2`. Branch:
`codex/student-status-statement`. No production connection, deployment, data
application, SQL, migration, permission grant or dependency change.

## Scope

The student profile has an **استخراج بيان وضع** action beside its existing
actions. It opens an editable, responsive dialog with all 14 model fields plus
issue number and issue date. Edits exist only in the dialog and submitted PDF
request; neither endpoint writes student/academic/document records. No official
outgoing number is generated. Issue number, first/last name and issue date are
required; optional details may remain blank, including passport/national ID.

Endpoints (authenticated existing `/api/v1` group):

- `GET students/{student}/status-statement`: `{success:true,data:{student_id,
  original_student_number,fields,hints}}`; private/no-store.
- `POST students/{student}/status-statement/pdf`: the named text fields and
  `issue_date` (`Y-m-d`). Returns a private/no-store PDF attachment. Limits are
  100 characters per text field, 180 for college/department; arrays, control
  characters and invalid issue dates are rejected. User input is rendered with
  TCPDF plain-text cells, never passed to an HTML renderer.

Filename is `بيان_وضع_<original student number>.pdf` with unsafe characters
replaced. Editing the displayed university number changes only PDF contents,
never the target or download filename. Both endpoints reauthorize the real
student; payloads cannot select another student or bypass scope.

## Authorization

`StudentStatusStatementAccess` requires an active account, an active **actual**
`registration_officer` assignment whose start is not in the future, existing
`students.view`, and a real university/college/department/program scope matching
the target. This deliberately does not use the generic super-admin or
administrative-office role substitution. An owner, administrator, administrative
VP, examination officer, dean or student does not gain access by broad read
permissions alone. A multi-role person can use it through their actual Student
Affairs role, permission and target scope. Even such an administrator remains
bounded by their actual document scope. No new permission is registered.

The frontend uses the same explicit role/permission/scope rule rather than
`canAccess` (which has a generic administrator bypass). Server denial is
authoritative. No new navigation entry or another portal is introduced.

## Initial values and interpretation

| Field | Read source / conservative behavior |
| --- | --- |
| First/last/father/mother names, birth date, nationality, university number | Actual `students` fields. No lookup by name. |
| Birth place / passport | Empty, manual and optional. Address is never substituted. |
| Study year | `currentAcademicLevel.level_name` (الأولى/الثانية). The reference separately asks for semester, so this is the student's recorded level, not an academic-year label or an inferred promotion. Editable and explained in the dialog. |
| College / department | Actual program → department → college. |
| National ID | Exact student admission application → applicant FK → ministry placement rows. One unique nonblank ID is used; missing/dangling linkage or contradictory IDs leave the field blank with a reason. Subscription/university numbers are never substituted. Optional missing ministry table leaves it manual. |
| Semester | Only the single distinct student-linked semester from terms/registrations in one date-bounded current academic year. Ambiguous years, multiple linked semesters, or no linked period leave it blank. An active semester lookup is not enrollment evidence. No admission year or curriculum semester inference. |
| Issue date | Today's calendar date in `Asia/Damascus`, editable. |
| Issue number | Empty; entered by staff from their approved process. |

The supplied SQL SHA-256 was
`f2e107615e436891fc472b10b704f855de34411428f433015dcf2e5a684516ff`.
Selected CREATE TABLE definitions were read as data only; the snapshot was not
executed/imported, and no real student records were used in tests.

## PDF and UI

TCPDF **6.11.4**, existing Cairo regular/bold TTFs and existing font-cache
preparation are reused. The approved header image is extracted from the
reference (asset provenance in `backend/resources/student-status/README.md`).
One portrait A4 page retains the green title, paired seven-row table, official
paragraph and named signatories (أ. عاصم دياب and أ. ياسين ياسين). No artificial
signatures or new footer claims are added. Text cells wrap/shrink within bounds;
the header is an image, while variable data/body/signatories are real embedded-
font text. No helper hints appear in the PDF.

UI references: actual `StudentProfilePage.jsx` header/actions,
`GovernanceUi.jsx` Dialog/Field/Notice/buttons and the existing disciplinary
dialog. Shared UI/CSS components were not changed. The local wrapper traps Tab,
handles Escape and restores focus. Cancellation and navigation protect edited
fields. A synchronous pending guard prevents duplicate export clicks. Failed
exports preserve edits; there is no automatic retry. Requests are abortable,
keyed by student/identity and late responses are ignored. Identity is rechecked
before downloading. PDF MIME/magic/name are checked before offering the file.

## Verification performed — 2026-11-02

Runtime: PHP **8.4.14**, PHPUnit **12.5.30**, Laravel **13.15.0**, SQLite
**3.49.2**, Node **24.11.0**, Vite **8.0.16**. Existing locked dependencies were
reused; no install or dependency-file change was required for this increment.

| Check | Actual evidence |
| --- | --- |
| Laravel `StudentStatusStatementTest` + `StudentDisciplineInterfaceTest` | **18 passed, 124 assertions**, synthetic SQLite, actual HTTP middleware/auth/scope. Includes both direct endpoint denials, multi-role admin bounded by actual scope, absent grants/scopes, future role, inactive account, linked/conflicting/missing ministry records, ambiguous/no period, Damascus date boundary, validation, original filename, unchanged student data and actual long-name PDF. |
| Node actual-component/helper suites | **12 passed** (4 new statement + 8 disciplinary regressions). Real React/router in the existing no-layout host with synthetic responses. Covers explicit access, malformed/mismatched context, preserved edits after rejection, duplicate clicks, stale response after switching students. Not visual proof. |
| Changed-file PHP syntax / Pint | Passed. |
| Changed new JS lint | Passed. |
| StudentProfilePage lint | Two inherited unused variables (`ac`, `year`) remain, reproduced on the clean base. No suppression or unrelated repair. |
| Composer validate / platform requirements | Passed. |
| Frontend build / diff whitespace | Passed; existing large-chunk warning remains. |

Actual permitted-browser integration used React + local Laravel/Sanctum + the
synthetic SQLite fixture. Application API responses were **not intercepted**.
A localhost-only helper seeded synthetic sessions; credentials/database remain
outside Git. Desktop default **1101×831** and requested mobile **390×844** were inspected.
Mobile dialog width was 343; document width 375 within the 390 viewport.

Observed: prefilled fields, editable long Arabic name and document-only student
number, blank passport, successful real PDF download, cancel/focus restoration,
Tab moving between fields, and no statement action for the exam-role session.
Download filename remained `بيان_وضع_SYN-11.pdf` despite the manual PDF number
`EDITED-DOCUMENT-ONLY`. The downloaded file was reopened with a PDF parser,
rendered with Poppler and visually inspected. Arabic/logo/long names/table/body/
signatories fit one A4 page. A second, longer-name sample was also rendered and
inspected, with optional fields blank. Fonts are embedded and actual PDF text
was extracted (not an image-only page).

After browser export, student 11 still had the original synthetic name and
`SYN-11`; the official-result row still contained `81.50` and its original
announcement time. The new feature has no database mutation path.

Evidence (synthetic, safe to commit):

- [Desktop dialog](verification/student-status-statement/dialog-desktop.jpg)
- [Existing profile reference](verification/student-status-statement/profile-reference-desktop.jpg)
- [Mobile dialog](verification/student-status-statement/dialog-mobile.jpg)
- [Exam role without action](verification/student-status-statement/exam-role-no-action.jpg)
- [Downloaded PDF](verification/student-status-statement/statement-synthetic.pdf)
- [Long-name PDF](verification/student-status-statement/statement-long-name.pdf)

Limits: no MariaDB or production schema/data verification. Existing profile
background grade/document/lookup calls for this deliberately limited account
can return 403 or fixture-only missing-column errors; this does not establish
acceptance of transcript, documents, GPA or other profile workflows. PDF visual
inspection is of synthetic samples, not a guarantee for arbitrary typography.

## Local reproduction and release

```powershell
# From backend, only creates a disposable synthetic SQLite file with this prefix.
php tests/browser/prepare-student-statement.php D:/TEMP/student-discipline-statement-demo.sqlite D:/TEMP/statement-private-credentials.json
php vendor/bin/phpunit tests/Feature/StudentStatusStatementTest.php tests/Feature/StudentDisciplineInterfaceTest.php
# From frontend
node --test --test-concurrency=1 tests/components/student-status-statement.mjs tests/studentDiscipline.test.mjs tests/components/student-discipline.mjs
npm run build
```

Run the acceptance Laravel server with APP_ENV=testing, an explicit private
SQLite path, empty DB_URL and ephemeral local key, and proxy frontend `/api` to
that local server. Never publish session helpers or credentials.

Release backend code **including the letterhead asset**, existing Cairo font
resources and rebuilt frontend together. TCPDF/Cairo cache directory
`backend/storage/app/pdf-fonts` must be writable under the existing deployment
process. No new schema/SQL/permission synchronization is necessary. Existing
Student Affairs role/grants/scopes must be valid; this increment assigns none.
No production/release commands were executed.

## Cross-origin download correction (PR #194 follow-up, 2026-11-02)

The original browser acceptance above used a same-origin Vite proxy. It did not
exercise browser CORS header visibility. On the reviewed head
`89b5a13cae0ec5bdcb1ee1d94112cb1946684f45`, the API returned a valid PDF and
`Content-Disposition`, but `config/cors.php` exposed no response headers. A
cross-origin browser therefore could not read the required filename and the
unchanged `exportStatement` correctly refused an unnamed download.

Only `Content-Disposition` was added to `exposed_headers`. Origins, methods,
allowed request headers, credentials policy and authorization remain unchanged.
No frontend fallback filename or document-generation change was made.

Actual reproduction and verification:

- Before the fix, the new HTTP regression failed because
  `Access-Control-Expose-Headers` was absent. The real React dialog also displayed
  **لم يصل اسم ملف الإفادة المعتمد.**, retaining its input after successful PDF
  generation.
- The permitted browser ran the actual app at **http://localhost:5173** (already
  an allowed origin), with `VITE_API_BASE_URL=http://127.0.0.1:8194/api`. Laravel
  ran on **http://127.0.0.1:8194** with a separate synthetic SQLite fixture. There
  was **no API proxy, mocked application response or changed allowed-origin
  list** in this verification.
- After the one-line configuration fix, explicitly retrying the same retained
  proposal downloaded a PDF. Its server filename was **بيان_وضع_SYN-11.pdf**,
  despite `EDITED-DOCUMENT-ONLY` inside the document. The browser saved
  **بيان_وضع_SYN-11 (1).pdf** because the earlier file already existed. No earlier
  download was removed or replaced.
- The downloaded file was reopened: one A4 page, actual PDF text containing the
  edited document number. The synthetic student's original name/number and the
  official result/announcement timestamp remained unchanged.
- A separate direct local HTTP check recorded status 200,
  `Access-Control-Allow-Origin: http://localhost:5173`,
  `Access-Control-Expose-Headers: Content-Disposition`, and the backend's UTF-8
  filename header. This header check supplements, rather than substitutes for,
  the actual browser download.
- **20 Laravel tests passed, 141 assertions** (8 statement + 12 disciplinary).
  The additions cover the actual PDF response with Origin, preflight for
  Authorization/Content-Type, unchanged absence of credential allowance, and no
  origin allowance for `https://unlisted.invalid`.
- PHP syntax, changed-file Pint, Composer validation/platform requirements,
  **12 Node/React regressions**, frontend production build and `git diff --check`
  passed. The existing large-chunk build warning remains. No JS source was
  modified, so the original lint diagnostics above were not changed or rerun.
  No production or MariaDB verification;
  this remains local SQLite acceptance. The original visual/responsive evidence
  and its limits above are preserved.

Evidence: [post-download dialog](verification/student-status-statement/cors-after.jpg),
[sanitized origins/headers/download evidence](verification/student-status-statement/cors-evidence.json).
No credentials or private source data are included.

To reproduce locally with the disposable fixture and Laravel server configured
as above, use a separate frontend process from `frontend`:

```powershell
$env:VITE_API_BASE_URL='http://127.0.0.1:8194/api'
npm run dev -- --host localhost --port 5173 --strictPort
```

Use `http://localhost:5173`, not a different hostname/origin, and authenticate
only with synthetic local Student Affairs credentials. Do not configure an API
proxy for this CORS check. A same-origin test is not evidence of this correction.

### Configuration cache on release

The CORS-only follow-up changes backend configuration; it does not require a new
frontend change. After deploying the updated backend release through the normal
approved process, **rebuild an existing Laravel configuration cache** from its
`backend` directory so it includes the new exposed header:

```powershell
php artisan config:cache
```

If the deployment intentionally runs without a configuration cache, remove any
stale cache using `php artisan config:clear` instead. Follow the existing process
for reloading long-running web workers if applicable. Do not change the origins
or enable credentials to work around this issue. Verify a fresh allowed-origin
PDF response and the real cross-origin browser download after release. The
local acceptance used uncached configuration; **neither cache command nor any
release step was executed against production**.
