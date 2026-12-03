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

Before a destructive writer can be implemented, the operator must settle:

1. Whether an explicitly approved odd/even advisory-term conversion is allowed,
   or actual examination/registration periods must remain independently proven.
2. Which old experimental source path is retired. General historical examination,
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
- Keeps advisory terms explicitly labelled and actual_semester NULL. Preparation
  does not invent an actual exam period.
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

### Executed checkpoint, 2026-12-03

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
