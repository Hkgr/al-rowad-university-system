# Shared examination workbook: approved catalogue authority

The subsequent [approved spelling supplement](shared-catalogue-approved-titles.md)
adds three exact title decisions without changing source-v3 facts, identity
profile v4 or the installed SQL package. Earlier 17-change evidence below is
preserved; it is not an authorization to apply the old review after the new
approval. Generate a fresh live review using the supplement's read-only launcher.

## Approved scope and boundaries

- `الخطة_الدرسية.G` supplies credits. Mark-row `G` is retained as observed
  evidence only; it never overrides curriculum credits.
- `قاعدة_البيانات (2)` supplies **all** examination observations, including
  2025–2026 and all regular/supplementary fields. Preparation does not collapse
  retakes, add marks together, invent examination dates, run VBA or evaluate
  formulas. Unknown years remain held. Ordinals 1/2, 3/4, etc. retain the agreed
  two-semesters-per-student-study-year interpretation and source calendar year.
- Source contract `shared-exam-academic-replacement.source.v3`, authority
  `shared-exam-plan-credits-all-years.2026-12-04.v1`, preparation profile
  `shared-exam-plan-v3`. Neither older source artifacts nor their original
  identity decisions are reinterpreted.
- The catalogue correction updates reviewed origin credits/text and can create
  a proven independent origin/owner link. It preserves existing course IDs,
  codes, contact hours, prerequisite edges, memberships, budgets, assignments,
  results, component marks, approvals and audit history. It does **not** replace
  curriculum memberships, approve a new plan, transfer students or delete/import
  marks. The complete experimental-mark replacement remains a separate,
  unimplemented dependency/reset/import stage; do not describe it as completed.
- Changing a shared origin's credits intentionally affects current calculations
  using that origin, in every programme referencing it. Official per-attempt,
  plan-credit and Incomplete evidence must not be reinterpreted; the writer
  stops for protected evidence requiring a separate review. Historical snapshots
  and decisions are not rewritten. Budget totals are not inferred from sums.

## Exact identity decisions

`shared-exam-identities.2026-12-04.v2` records user decisions separately from
source facts:

- Six exact source observations labelled `مخبر برمجة 1` reuse existing
  **BR111 / 413**, `برمجة (1) C++`, four credits.
- Seven exact observations labelled `مختبر برمجة (2)` reuse existing
  **BR121 / 414**, `برمجة (2) C++`, four credits.
- Both targets must still have their reviewed code, subject, activity, credits
  and actual information-engineering ownership. This supersedes the earlier
  independent-lab interpretation for the new preparation only. No lab origin,
  summed mark, student transfer or invented registration is created.
- `الخطة_الدرسية:150`, `هندسة مواصلات(2)`, three credits, receives the distinct
  historical code **CE-TR324-LEGACY**, following the user's authorization to
  distinguish this problematic historical subject. Source plan code `CES32X`,
  source mark code `CES324`, original row hash and corroborating mark references
  remain intact. Existing **878 / CES324**, `تطبيقات العناصر المحددة في الهندسة
  الجيوفيزيائية`, is preserved. A collision on the new target code blocks the
  operation; no suffix is added automatically. Do not recode existing CES324.

The lab mappings do not prove student/programme eligibility. Missing student
numbers, unresolved source years, the previously held physics observation and
other grade-specific issues remain separate. Catalogue readiness is not mark
import readiness.

## Projection and protection

`source-plan-resolution.2026-12-04.v4` resolves the selected plan using actual
college/department context, qualified source subjects, current memberships and
explicit programme/placement anchors. It preserves source aliases. Generic
elective positions are not course origins. Missing credits can be corroborated
only by consistent matching **plan** evidence, never marks or database credits.
Conflicting identities/credits/scopes, inactive targets, ambiguous ownership,
unresolved prerequisites for new origins and target-code collisions block apply.
Unknown new-origin contact hours stay NULL, without inferred prerequisites.

Ordinary protected-course writes continue to fail. The manual package
`backend/database/sql/shared-workbook-catalogue/` extends only two **known**
trigger definitions with `sc_shared_credit_allowed`. It preserves the exact
existing approved D05 code-swap branch and validates known bodies/signatures
before installation/reapplication. Unknown trigger/function definitions are
rejected rather than overwritten. Runtime readiness checks definitions too.
No tables, migrations, permissions or dependencies are added.

The credit-only permit is a durable audit record linked to the operation start,
actor, bundle/review hashes, source profile, connection, course ID/code and exact
before/after credits. All other protected attributes must remain equal in that
UPDATE. A consumed permit/finished operation cannot authorize another write.
The session permit is cleared in `finally`. Text correction is a separate write
in the same transaction. There is no global bypass/session flag for arbitrary
course changes, no trigger removal and no disabled foreign-key checks.

Only an active existing `super_admin`, using the unchanged central identity
check, can review/apply/read this replacement. No role, account or scope is
created. Apply takes the catalogue epoch first, reauthorizes, checks a saved
matching UUID result **before** the revision comparison, then locks plan control
and affected courses in order and recomputes the review. Different content with
the same UUID conflicts. All changes/permits/receipts are atomic; no automatic
retry or silent rebase is performed. History content fingerprints are checked
before commit and during later verification.

## Operator sequence (not executed against production)

Use fresh private filenames outside Git/public storage. Retain all old artifacts.
Database backup/restore verification and a maintenance window for academic
writes are required before an eventual authorized deployment/application. This
PR does not authorize or perform it.

1. Prepare the new source with the reviewed workbook SHA-256:

   ```sh
   php artisan transcript-replacement:prepare --profile=shared-exam-plan-v3 \
     --workbook="<private>/approved-shared.xlsm" --workbook-hash="<workbook-sha256>" \
     --output="<private>/shared-source-v3-new.json"
   ```

2. Optional offline comparison, **SQL read as data only**, not live authorization:

   ```sh
   php artisan transcript-replacement:catalogue snapshot \
     --source="<private>/shared-source-v3-new.json" --source-hash="<source-file-sha256>" \
     --snapshot="<private>/supplied.sql" --snapshot-hash="<snapshot-sha256>" \
     --output="<private>/catalogue-snapshot-new.json"
   ```

3. During an eventual separately authorized maintenance, select the intended
   database and run protection-only `00_preflight.sql`, `01_apply.sql`, then
   `02_verify.sql` in phpMyAdmin. Existing catalogue/plan/D05 packages must already
   be installed. These scripts apply **no academic data**. Stop on any unknown
   definition. `03_rollback.sql` deliberately refuses a destructive rollback;
   preserve audit history and use a separately reviewed forward correction.

4. Generate a **new live review**, using an existing active root actor. The source
   must reconstruct exactly from the workbook; relocation alone is allowed.

   ```sh
   php artisan transcript-replacement:catalogue preview --actor="<existing-root-id>" \
     --source="<private>/shared-source-v3-new.json" --source-hash="<source-file-sha256>" \
     --workbook="<private>/approved-shared.xlsm" --output="<private>/catalogue-review-new.json"
   ```

   Review every before/after, alias, shared-origin impact, preserved-history
   digest and blocker. `REVIEW_REQUIRED` means a proposal, not prior approval.
   `BLOCKED` cannot be applied, including when only one subject is unresolved.
   Save the returned **content_hash** and actual **expected_revision**. Do not
   use the file SHA as review content hash or reuse a revision from a snapshot.

5. After review, persist a new UUID once outside Git. Explicit apply:

   ```sh
   php artisan transcript-replacement:catalogue apply --actor="<same-root-id>" \
     --source="<private>/shared-source-v3-new.json" --source-hash="<source-file-sha256>" \
     --workbook="<private>/approved-shared.xlsm" --review="<private>/catalogue-review-new.json" \
     --review-hash="<review-content-hash>" --expected-revision="<reviewed-live-revision>" \
     --operation-id="<persisted-uuid>" --confirm=apply-catalogue-only \
     --output="<private>/catalogue-result-new.json"
   ```

6. If the response/output is lost, read status first. Repeating apply explicitly
   uses the **exact original source, review, revision, actor and UUID**; a saved
   result is replayed without duplication. Do not replace the UUID after an
   uncertain response. A transaction that failed completely leaves no partial
   correction. An unexpected start-only receipt requires inspection, not an
   invented resume. A genuinely stale review requires a fresh review/new intent.

   ```sh
   php artisan transcript-replacement:catalogue status --actor="<same-root-id>" \
     --operation-id="<persisted-uuid>" --output="<private>/catalogue-status-new.json"
   php artisan transcript-replacement:catalogue verify --actor="<same-root-id>" \
     --operation-id="<persisted-uuid>" --output="<private>/catalogue-verify-new.json"
   ```

Verification reports later changes rather than repairing them. No production
command, schema change, mark deletion/import or academic application was run in
this implementation session.

## Executed evidence (2026-12-04)

- PHP **8.4.14**. The unchanged workbook fingerprint is
  `921fbce7dc423cf66706bc261885f9082308b62a5d845fc15ae30559e38a613b`.
  The local SQL fingerprint is
  `8dc4aaa6ae9e279d1dd8df32def843be2d9f3a38d7df37bd14bb1f4553dbf1f9`.
  The SQL was parsed as text, never imported/executed.
- Actual v3 preparation: **14,189** observations, **14,174** explicitly dated
  selected observations, **8,044** in 2025–2026, **15** unresolved-year rows
  held; **630** complete and **53** incomplete plan rows. Original missing
  source codes/student IDs remain visible as source facts. All observations
  and original marks/formulas/hashes remain intact.
- Final actual **offline command** projection: **683** plan rows, **21** choice
  positions, **0** blocked subject rows after the explicit transportation-code
  decision; **17** distinct proposed origin changes: **7** credit corrections,
  **9** text corrections and **1** independent historical origin. This is
  `PLANNED_NOT_LIVE_REVIEW`, not current database readiness or an applied result.
- The seven proposed credit corrections are CES311 **2→3**, CES321 **2→3**,
  ES221 **3→2**, TS423 **3→2**, ES421 **2→3**, ESI112 **2→3**, ESI114 **2→3**.
  PSCS source aliases retain the actual CES target identities. The newly selected
  authoritative plan has three credits for ESI112/ESI114; older two-credit
  decisions/artifacts are preserved, not modified. No graduation budget changes.
- Actual source preparation PHP peak **188,743,680 bytes** (180 MiB). Actual
  offline catalogue command, including the full supplied SQL parser, peaked at
  **616,562,688 bytes** (588 MiB), with a 768 MiB limit. These measurements do
  not establish performance of a complete mark-reset/import writer.
- Focused source/identity/projection/service/protection regressions:
  **43 passed, 315 assertions**. They exercise retained source contracts,
  exact lab identity reuse, distinct historical transportation/collisions,
  zero/missing values, plan-credit authority, serialization, authorization,
  read-only preparation/preview, rollback, stale reviews, UUID replay/content
  conflict, no-op behavior and preserved academic content.
- Isolated **11.4.9-MariaDB**, obtained by `SELECT VERSION()`, synthetic schema
  only: **25 checks passed**, **7.623 seconds**, PHP peak **33,554,432 bytes**
  (32 MiB). Real command + persisted synthetic workbook/source/review, manual
  package install/reapply/verify, rejection of an unknown trigger/no-op function,
  preservation of rejected definitions, ordinary protected-write rejection,
  injected post-update history failure/full rollback, independent registration
  write versus reviewed correction, two independent PHP/PDO workers with one
  UUID (one write, exact replay), status/verify, no duplicate audit and NULL
  contact hours on a new origin were checked.
- That MariaDB fixture uses the actual epoch/readiness procedures and actual
  protective trigger bodies; its used/fixed predicates are deliberately narrow
  synthetic predicates. The full university DDL/dump was not installed/imported.
  This is **not** evidence for MariaDB 10.11 compatibility or real-data apply.
- A broad additional regression batch was interrupted after **530.870 seconds**
  without a completed result. It is not counted as passed. Unrestricted PHPUnit
  discovery also encounters an existing incompatible `result()` override in
  `AcademicCalendarPhase5OccurrenceResponseTest`; that unrelated test was not
  changed. Source-only/full-suite results must not be inferred from focused tests.
- Separate existing scientific-course suite/contract: **20 passed, 2 failed**
  (22 total, 172 assertions). Both failures were reproduced with the same
  dependencies on a clean detached **7ccd6fb5488f2031da2c103315bf3bb9cec82a3c**:
  the listing query-bound assertion (143 vs maximum 94), and MySQL-grammar read
  using a synthetic fixture missing `user_roles.assigned_at` (500 vs 200). They
  were not repaired or counted as new regressions. Scientific-course, scientific
  programme-workspace and transcript-export static contracts passed.
- Changed-file PHP syntax/Pint, Composer validation and `git diff --check`
  passed. Dependency/lock files were not changed or installed.
- No frontend change, browser/PDF acceptance, production connection, production
  SQL, existing-mark deletion/import, new curriculum publication or student
  reassignment was performed. Original workbooks, all earlier bundles/reviews,
  receipts and private reports remain outside Git and unchanged.
