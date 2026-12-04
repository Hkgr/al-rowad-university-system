# Transcript-workbook academic replacement

## Current authority (2026-12-04)

The user now approved **الخطة_الدرسية** for course/credit authority and
**قاعدة_البيانات (2)** for all examination observations, including 2025–2026,
in the shared examination workbook. The default preparation profile is now
`shared-exam-plan-v3`. See [the current catalogue guide](shared-workbook-catalogue.md)
for the separate audited catalogue correction, manual protection package,
latest identity decisions, measurements and remaining import boundaries.

The source-v2 sections below are a historical implementation record, not the
current source selection. Old bundles/reviews/receipts and source-v2 behavior
remain unchanged. Explicit `--profile=transcript-v2` is required to reproduce
them; they do not inherit decisions from the newly selected workbook.

## Earlier preparation checkpoint (source v2)

The selected source is the transcript workbook's **OutcomeofMater** marks and
**DBMater** curriculum. The copy named OutcomeofMater (2), the other workbook's
قاعدة_البيانات (2), and the later curriculum archive are not automatic fallbacks.
This changes source preparation for the new replacement operation, not the
meaning of previously issued bundles, reviews or receipts.

The implemented command is **offline preparation only**. It has no database
connection, actor lookup, mutation endpoint, deletion, result adoption, approval
or publication. Its output explicitly says PREPARED_NOT_APPLY_AUTHORIZATION.
It must not be presented as a completed academic import or a reviewed reset.

The approved student-record rule is explicit: terms 1/2 belong to study year 1,
3/4 to study year 2, 5/6 to study year 3, 7/8 to study year 4, and so on. The
within-year semester is first for odd ordinals and second for even ordinals.
This is recorded as policy student-record.two-semesters-per-study-year.2026-12-03.v1.
The calendar academic year remains the value in OutcomeofMater.R. It is not
silently moved forward by the study-year ordinal or inferred from the student's
number/cohort. Unknown source years remain held, and the 2025–2026 exclusion is
applied before period derivation or any later attempt selection.

This interpretation uses source contract v2. Keep the previously prepared v1
artifact unchanged; it does not acquire the new period policy retroactively.
A new source preparation and later live review are required for the new intent.

The user explicitly clarified that **all marks currently in the university
database are experimental**. This includes existing result rows and student
component marks, irrespective of source, year, student activity or archive state.
The 2025–2026 exclusion applies to incoming source observations, not to the
inventory of old experimental marks. Unknown source years stay held; they do not
become permission to reuse an old mark.

This is not a request to delete general historical examination, correction,
Incomplete, audit or receipt-reconstruction services. Their contracts and issued
artifacts remain intact. Related registration and approval records require a
specific dependency/reset review, rather than blanket deletion of academic
tables. Student profiles, accounts, payroll and university email remain outside
the replacement scope. The clarification does not authorize a production
connection or execution from this workspace.

## Approved FIE221 subject separation

The user explicitly confirmed that these are **two separate courses**:

- DBMater row 30: FIE221, معادلات تفاضلية, three credits, computer/AI programme.
- DBMater row 85: FIE221, تحليل رياضي (4), three credits, software programme.

The separate decision profile transcript-identities.2026-12-03.v2 records exact
workbook/worksheet/row references and original row hashes. It distinguishes the
two subjects without changing source cells, the source bundle or older profiles.
Changed or missing approved references remain explicit blockers.

This decision does not permit a global FIE221 substitution, automatic reuse of
one origin for both subjects, or copying prerequisites from the colliding origin.
The user subsequently approved **CEAI-DE221** as the separate differential-
equations target code. The original source FIE221 code remains unchanged in both
source references. The analysis target remains FIE221; no existing origin is
renamed or repurposed.

The offline target projection reports a new-origin requirement when CEAI-DE221
is absent. An existing code with a different subject, credits or activity is
blocked; a reused origin also needs the correct programme/college and explicit
current plan membership. Historical memberships are not selected as a fallback.
No arbitrary suffix, origin ID, contact hours or inherited prerequisites are
invented. The differential-equations row explicitly has no prerequisite; the
analysis row retains its own source FIE211 reference. Existing origin identity,
programme context, uniqueness and live state must be verified again before a
write. Snapshot matches are not live authorization.

Marks must be mapped separately using their actual evidence. The selected file
has eight dated FIE221 observations labelled تحليل (4), with a generic information
engineering faculty label. Their eight matched students are all in software in
the supplied snapshot. The curriculum decision alone does not turn them into
differential-equation marks on the basis of a shared code. No grade row or
prerequisite has been remapped by this checkpoint.

## Inventory of the old marks

    php artisan transcript-replacement:inventory \
      --source="<private>/transcript-source-new.json" \
      --source-hash="<actual-source-bundle-file-sha256>" \
      --snapshot="<private>/local-snapshot.sql" \
      --snapshot-hash="<reviewed-snapshot-sha256>" \
      --output="<private>/experimental-marks-inventory-new.json"

This reads the SQL file as data, never executes/imports it and never connects to
the database. It fingerprints every current result and component-mark row,
separately inventories registrations, approvals and mark audit records, and
records the preserved context. Incoming year filters never narrow the old-mark
inventory. Existing lifecycle or append-only historical evidence is reported
explicitly for separate review. All declared projection lists are required.
The SQL reader's empty table lists do not prove that the runtime schema is
installed or compatible: runtime_schema_validated is explicitly false.

The output is labelled LOCAL_SQL_SNAPSHOT_NOT_LIVE_REVIEW and
INVENTORIED_NOT_APPLY_AUTHORIZATION. A snapshot inventory is neither a live
authorization/revision check nor a backup/restore test or a deletion command.
It does not settle unresolved source identities, missing years, programme
requirements or the publication/assignment review. The writer is not implemented
yet, and no existing grade has been deleted or adopted by these commands.

## Private preparation

Run from backend with an existing private output directory outside the checkout:

    php artisan transcript-replacement:prepare \
      --profile=transcript-v2 \
      --workbook="<private>/selected-transcript.xlsm" \
      --workbook-hash="<reviewed-actual-sha256>" \
      --output="<private>/transcript-source-new.json"

The command refuses an existing output filename and an output path inside the
repository. Do not copy identifying artifacts into Git, public web storage or PR
attachments. Keep original workbooks and earlier source-selection artifacts.

The reader:

- Checks the exact file fingerprint before and after preparation.
- Requires the selected worksheets and their actual headers. A missing primary
  sheet is not replaced by a similarly named copy.
- Reads cached OOXML values and formula text only. It never evaluates formulas,
  executes VBA, follows external relationships or fills a missing formula cache.
- Selects explicitly dated 2023–2024 and 2024–2025 records. The inverted year
  notation is supported. 2025–2026 is excluded before any future attempt selection.
  Unknown, repeated or unsupported years are held separately, never inferred from
  the cohort or student number.
- Preserves zero, missing components, source totals and original cells separately.
  Missing student/course identifiers remain visible blockers.
- Preserves complete curriculum rows, incomplete rows and context-only rows
  separately. It does not create a course for a blank row, fill credit hours or
  recalculate a graduation budget.
- Keeps the original advisory ordinal, derives study_year and the within-year
  semester using the explicit rule above, and records the policy source. Invalid
  ordinals remain blocked. It does not invent an exam date or a missing calendar
  year. Curriculum rows use the same ordinal-to-study-year mapping.
- Preserves earlier explicit academic decisions for later reconciliation. A
  filename, source code collision or a cached spreadsheet total is not authority
  to rewrite a used origin or fixed plan.

No operation UUID, reset review or apply authorization is created by this command.
Authorization, catalog-first locking, live revisions, scoped reset inventories,
backup/restore checks, idempotent audited writes and official-history verification
remain requirements for the subsequent writer; none can be inferred from this
source bundle.

## Verification

Synthetic feature coverage checks source selection, year exclusion before attempt
selection, retained zero/missing formula caches, unproven periods, identity gaps,
incomplete curricula, changed fingerprints/headers, database-free CLI execution and
immutable private output files. No real marks or supplied SQL are imported into a
test database.

This preparation coverage does not establish destructive-reset safety, concurrency,
curriculum publication, student assignment, official grade adoption or production
readiness. Those require the settled scope and subsequent isolated database tests.

### Executed v1 checkpoint, 2026-12-03

- Runtime: PHP 8.4.14. Dependency lock matches develop; no dependency versions,
  composer.json or composer.lock were changed.
- Focused Laravel tests: 8 passed, 37 assertions. The command test rejects database
  queries and verifies that the reader resolves to this checkout.
- PHP syntax passed for the reader, command, fixture and focused test. Composer
  validation, changed-file Pint and git diff --check passed.
- The actual selected workbook was prepared privately with a 768 MiB CLI limit:
  10,455 observations, 6,506 explicitly dated selected observations, 3,837 excluded
  2025–2026 observations and 112 held observations with unresolved years.
- Six selected observations lack a student number. No selected observation lacks
  a course code. This does not certify any course identity or row for application.
- Curriculum: 907 complete source rows, one incomplete row and one context-only
  row. Generic elective positions remain source rows, not new course origins.
- Measured PHP peak allocation: 115,343,360 bytes (110 MiB). This is source
  preparation evidence, not a reset/import performance benchmark.
- The output bundle was written outside Git. Source files were not edited.
- No database was connected to, no SQL was imported, and no existing academic
  record, source artifact, historical receipt or general command was deleted.
- Reset/apply, live scope/revision checks, MariaDB races and post-replacement
  academic verification remain unexecuted because the writer is not implemented.

### Executed ordinal-period update

- Focused Laravel tests: 9 passed, 74 assertions, including terms 1–10, rejected
  ordinals, retained calendar years, zero/missing marks and the exclusion policy.
- All 6,506 selected real-source observations were independently checked against
  the two-semesters-per-study-year rule. No invalid source ordinal was found.
- A new private v2 source bundle was prepared; the v1 file and its hash stayed
  unchanged. PHP peak allocation was 117,440,512 bytes (112 MiB).
- PHP syntax, changed-file Pint and git diff --check passed. No database writes,
  deletion, result adoption or production operation was executed.

### Executed current-mark scope inventory

- The user's clarification is recorded separately as authority
  all-current-database-marks-are-experimental.2026-12-03.v1. It does not modify
  earlier source bundles, hashes or receipt contracts.
- The existing v2 source bundle and supplied local SQL snapshot were read with
  fingerprint checks before and after the operation. Neither file was modified.
- The snapshot contains 7,911 result rows and 3,590 student component-mark rows.
  All of them are inventoried, including zero and NULL; no old source/year filter
  is applied.
- Related inventory: 7,925 registrations, 421 offering approvals, five part
  approvals, four mark-audit records and eight part-approval events.
- The five explicitly protected lifecycle/historical evidence tables have zero
  parsed rows in this snapshot. This is not a live check or schema validation,
  and does not settle source/course matching, dependencies or apply readiness.
- The real-file inventory completed in approximately 3.8 seconds with PHP peak
  allocation 528,482,304 bytes (504 MiB), under a 1,536 MiB CLI limit. The supplied
  SQL was parsed as data only, not imported into any database.
- Combined focused tests: 13 passed, 107 assertions. These include the real
  command with persisted synthetic source/SQL artifacts, rejected fingerprints,
  refusal to overwrite outputs, unchanged inputs, all-year/archived mark scope,
  protected-history reporting, and content-sensitive per-row hashes.
- This is preparation and inventory evidence. A destructive writer, live review,
  transaction rollback/replay, MariaDB races, backup restoration, curriculum
  publication, assignment and final transcript checks are **not implemented or
  verified by this checkpoint**. No real mark was imported or deleted.

### Executed identity-decision update

- Combined source/inventory/decision regressions: 18 passed, 152 assertions.
  The new checks distinguish the two approved subjects, retain the exact source
  evidence after JSON serialization, reject changed/missing/duplicate decision
  references, and reject target collisions, changed credits, a wrong owner,
  missing current membership or a historical/wrong-programme plan context.
- The fresh private inventory (a new filename; earlier files unchanged) records
  CEAI-DE221 as NEW_ORIGIN_REQUIRED and the software FIE221 as matching existing
  course ID 464 and current membership in the supplied snapshot. It does not
  create that new origin or certify a live target.
- The fresh inventory completed in approximately 4.5 seconds, with unchanged
  504 MiB peak PHP allocation and unchanged old-mark counts. The source v2 bundle
  and SQL fingerprints still match.
- Changed-file Pint, PHP syntax, Composer validation and git diff --check passed.
  No new dependency, SQL package, migration or frontend change was added.
- No production connection, academic deletion, mark import, curriculum
  publication, assignment or live-state verification occurred.
