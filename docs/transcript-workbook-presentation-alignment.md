# Examination transcript: workbook-style accounting rows

## Scope of this historical record

The original attempt order below still describes the chronological record. The [exam office paper form](exam-board-approved-transcript.md) now uses one best attempt in the student's designated plan semester, on one A4 sheet. This supersedes the earlier print-order and pagination decisions.

## Earlier behavior

The user selected **show attempts in their actual semesters, count the best eligible attempt in cumulative GPA**. No attempt is moved to another academic period or removed from the stored record to reproduce the workbook macro's single-row output. Within each semester the optional private index follows the workbook's first occurrence of each course for this student.

The supplied examination workbook and its exported paper form are presentation/calculation references. Their checked SHA-256 values are:

- Workbook: `8fbe45fa22280da854af08da8efe556dc7a6d9a33b3590e93b100696cd832f10`.
- Reference PDF: `054dab7543ff50701fcbadb742060525b8c08ef9cb4851020fcd106b86f001ad`.

No source workbook, private student record or real student's PDF is committed.

## Root cause and changes

`TranscriptGpaPolicy` already calculates the weighted sum and selects eligible attempts. `officialTermMetrics()` previously returned GPA and term hours without exposing weighted term/cumulative points or cumulative hours. Consequently, the examination paper form had only its final GPA row, while the reference form shows the numerator and denominator too. Missing presentation fields must not be interpreted as a zero calculation.

The existing authorized `/api/v1/students/{student}/exam-transcript` response now adds these read-only fields to each `exam_export.terms[]` entry:

| Field | Meaning |
| --- | --- |
| `included_credit_hours` | Term GPA denominator from the canonical evaluator |
| `term_grade_points` | Term weighted points; null when no GPA is available |
| `cumulative_included_credit_hours` | Best-eligible-attempt denominator through this actual term |
| `cumulative_grade_points` | Corresponding weighted numerator; null when no GPA is available |

`term_gpa` and `cumulative_gpa` continue to use the same policy. JavaScript formats supplied values only; it does not calculate GPA, sum displayed rows, choose retakes or derive credits. A failed or deprived eligible attempt contributes zero points with its hours. Unresolved I/W and unavailable results do not become fabricated zeros. A withdrawn-only term has no invented numeric GPA or points.

The examination PDF now shows the workbook-style hours/points/cumulative-hours/cumulative-points/GPA/CGPA rows, the existing explicit Arabic average row, Arabic headings for ordinary semesters and summer, and a short explanation of cumulative retake selection. The two tables remain first semester on the right and second on the left. The paired tables use flexible blank rows. Real courses remain unlimited and paginate intact with continuation headings. No font reduction or clipping is used to keep the long fixture at eight pages.

The current examination paper template is the changed surface. Other offices' existing default export template and routes are preserved. No new endpoint, permission, schema, dependency, mark write, approval, lifecycle writer, rounding rule or historical decision is introduced. The shared PDF capture engine is unchanged.

The earlier private example compared different sets of officially visible results. An arithmetic match requires the same eligible attempts, periods and credit evidence. This change cannot make unapproved offerings visible or force a target GPA by adding pending marks to the official denominator. Offering completion/approval remains a separate reviewed workflow.

## Course order and paired tables · 2026-12-28

The workbook macro scans `OutcomeofMater` from row 2 down. For each exact student number in H, it encounters course codes in E in worksheet order. The first occurrence sets the position even when a later row supplies a better mark. The plan sheet does not determine that order.

`TranscriptCourseOrder` compiles the ordered unique codes from the pinned workbook once, outside the web request. It trims the student number, trims and uppercases the displayed code, and ignores empty keys. A student's order applies across all periods. Within each actual semester, `GradeService::getTranscript` sorts the **already selected and officially visible** courses by that position. Unmatched codes follow in the existing code order. Codes are compared directly, without title matching or substituting another subject. No ranking information is returned to the browser. The sort never selects an attempt, adds a registration or affects grade points, credits, term GPA, cumulative GPA, or approval visibility.

Both the shared transcript and Exam Affairs export keep this order. The Exam Affairs PDF aligns the two tables' totals and reserves nine rows in each of the first two regular year pairs, then eight. Decorative blank rows can shrink to avoid a page break. They never supply marks or symbols. All real courses and extra years remain printable. Overlong tables still split at course boundaries. A missing semester stays empty.

### Private installation after release

1. Deploy the reviewed backend and frontend through the normal release process. The web application reads only `storage/app/transcript-order/outcome-v1.json` on the standard Laravel storage volume, outside the public disk. Keep it private and persistent across releases, readable by the PHP worker. Its keys are pseudonymous and its values reveal course lists. Never put it in Git or a publicly served directory.
2. Keep the separately delivered operator and the pinned secondary workbook outside the web root. From `backend`, run the operator's `run.sh preview`. Require `ORDER_PREVIEW_MATCHED`, 506 indexed numbers and 10,156 distinct number/code pairs. The operator verifies the workbook, the backend files and the generated bytes. It never runs VBA.
3. Run `run.sh install install-reviewed-display-order` then `run.sh check`. Expect `ORDER_INSTALLED` or `ORDER_ALREADY_INSTALLED` then `ORDER_VERIFIED`. The operator creates a private index with no overwrite and does not boot the application or open a database connection. No migration, grade import, approval or cache rebuild is involved.
4. Re-export a known transcript through the normal authorized screen. Compare the sequence of matching codes inside the same term and verify unchanged totals. Previously downloaded files are unchanged.

If the index is missing, the student is unknown, or the index digest is invalid, the system retains code order. An invalid digest also reports a diagnostic. Preserve any conflicting file and investigate the release, storage location and source before proceeding. A new source needs a separately reviewed digest. To revert only this display preference, archive the verified index outside the lookup path. No academic records need to be restored.

### Verification

- An independent worksheet XML read matched the compiled order for 10,449 keyed rows, 10,156 distinct pairs and 506 student numbers. Reversing each list and sorting through the Laravel key restored all sequences. These are workbook counts, not a census of live enrollments.
- PHP 8.4.14 with synthetic SQLite fixtures passed 91 tests and 1,777 assertions, including authorized transcript export, attempts, GPA, historical codes, result symbols and a missing or altered index. The endpoint test first reproduced the alphabetical order. PHP syntax, the nine relevant contracts, Composer strict validation and platform checks passed. Pint covered the order class and the two changed test files.
- Node 24.11.0 passed 21 tests, changed-file ESLint and the production build. Vite retained its large-chunk warning.
- The local browser harness at `frontend/tests/fixtures/exam-transcript.html` exercised `frontend/src/features/exam-board/pages/ExamStudentAcademicRecordPage.jsx` and `ApprovalsPage.jsx`. Reference, dialog and mobile captures at 1440 × 1000 and 390 × 844 matched their baseline images. Chrome 159 downloaded eight synthetic PDFs. The unequal fixture uses the authorized test response with 10 and 2 attempts. Its two summaries aligned, and its course IDs retained API order. The 132-course fixture remained eight A4 pages. The Windows runner used the installed Playwright driver and PyMuPDF for page inspection and rendering in place of Poppler. No live student session was used.
- Local private-operator tests covered preview without installation, exclusive installation, repeat installation, missing and corrupt files, and a changed workbook. No source, index, private output, or student data is included in this repository.

## Actual verification: 2026-12-12

Base: `5e5b7ac408e63224c0ba36626e9782bff131e92a` (`origin/develop` when work started). PHP **8.4.14**, Node **24.11.0**, Vite **8.0.16**. Existing dependency trees were reused after checking lockfile equivalence; lockfiles are unchanged.

- **59 PHPUnit tests / 1,538 assertions**, all passed: examination export HTTP tests, transcript GPA unification/policy, result symbols and shared export contract. New assertions cover weighted totals, replacing a failed attempt in cumulative totals while preserving its historical term, F/Z zero points with hours, and I/W null points. Existing read-only, scope, retained-credit and lifecycle checks remain active. Fixtures use isolated SQLite; this is not MariaDB concurrency evidence.
- **25 Node tests**, all passed: presentation totals, Arabic labels, missing/zero values, term pairing, pagination and shared export contracts.
- Changed JavaScript ESLint, all three changed PHP files' syntax, Pint on the two normally formatted service/test files, Composer strict validation/platform requirements and `git diff --check` passed. The large legacy `GradeService.php` file was not globally reformatted.
- Frontend production build passed with the existing large-chunk/plugin-timing notices. No dependency was installed or changed.
- The permitted in-app browser downloaded actual PDFs using production renderer code and synthetic snapshots generated by the real Laravel HTTP tests. Five desktop samples and a 390px export were exercised: short retake, long history, historical credits/codes, F/Z/I/W and withdrawal-only. No browser errors or clipped table cells were reported. The long fixture contains **132 distinct course rows, 18 term summaries and 8 A4 pages**, matching the unmodified template's eight-page count on the same data. The final six files contain 13 pages altogether; all were reopened/rasterized, with representative first/last/status pages inspected.

Synthetic retake example: first term `12 / 5 = 2.40`; after a later improvement, cumulative numerator/denominator are `15 / 5 = 3.00`, while both attempts remain printed. A separate failed-retake regression distinguishes this from all-row arithmetic. Historical credit evidence produces `19 / 6 = 3.17`. F/Z yields `0 / 6 = 0.00`; a withdrawn-only term keeps points/GPA blank.

The public [evidence record](evidence/transcript-workbook-alignment-20261212.json) and [synthetic PDF preview](review-evidence/transcript-workbook-alignment/short-1.png) contain no real student data. Private sources and previous artifacts were not edited.

### Limits and deployment

Browser verification used static synthetic snapshots produced by Laravel HTTP tests, not a live authenticated Laravel/MariaDB browser session. No production connection, university live PDF regeneration, database change, deployment or merge was performed. No full unrelated test suite or new MariaDB run is claimed. Desktop/mobile checks establish PDF generation at those viewports; they do not establish responsive acceptance of all portal pages.

Release compatible backend code and rebuild/deploy frontend assets together through the normal procedure. No SQL, migration, permission sync or bulk grade recalculation is needed. The official approval filter remains in force after deployment.
