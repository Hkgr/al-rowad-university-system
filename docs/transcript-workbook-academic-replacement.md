# Transcript-workbook academic replacement

## Current implementation boundary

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

Before a destructive writer can be implemented, the remaining scope decision is
which old experimental source path is retired. General historical examination,
   correction, Incomplete, audit and receipt-reconstruction services must not be
   deleted merely because an earlier private spreadsheet preparation is superseded.

These are functional scope decisions, not permission to connect to production.

## Private preparation

Run from backend with an existing private output directory outside the checkout:

    php artisan transcript-replacement:prepare \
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
