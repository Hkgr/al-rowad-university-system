# Two-stage shared-workbook mark replacement

The opt-in [approved-decision workflow](shared-mark-approved-authority.md) adds
source-bound authority, a pre-reset import preflight, separate administrative
holds and safe append-before-publication. Use that guide for newly reviewed
decisions; the original contracts and receipts described below remain readable.

## Authority and release boundary

The user declared **all current database marks experimental**, selected
`قاعدة_البيانات (2)` for every explicitly dated year (including 2025–2026),
selected `الخطة_الدرسية.G` for credits, and explicitly authorized the historical
registrations necessary to record those marks separately from current enrollment.
Source bundle v3 and all issued catalogue/source/review artifacts retain their
original meaning and hashes. The catalogue operation reported by the user as
verified, `6006e7eb-d7ae-473d-938a-da2d0e699185`, is not a mark-reset/import UUID.
Its old revision **6753 must not be reused**. A new live read supplies the actual
revision after that operation and any subsequent writes.

This increment is backend/CLI/tests/documentation only. No migration, new SQL
package, permission, dependency or frontend change. It uses the **already existing**
catalogue/plan controls, I schema, historical work/outcome/credit schema and audit
receipts. Missing/incompatible installed packages stop the operation; these
commands do not install or alter them. No production connection/apply/deploy was
performed from the implementation environment.

## First obtain read-only evidence

After the reviewed code is made available by the operator, from `backend`:

```sh
bash tools/preview-shared-examination-marks.sh "$PWD"
```

This reuses the **unchanged** private R1 source/workbook already on the server,
verifies both file fingerprints, checks that the new implementation exists, and
creates a fresh private directory. It executes only `review-marks live` and
`marks reset-preview`. It does not deploy, reset, import, approve or execute SQL.
Actor **1** is the existing super_admin identified by the supplied snapshot and
the user's prior live catalogue preview; the actual current active account/role
is checked again. No user/role/scope is created or modified.

Send the two console summaries, including the directory, counts, blockers,
content hashes, file SHA-256 and live revision. Keep both JSON files private and
unchanged. A marks read review is **candidate classification**, not an import
authorization. A local SQL snapshot is parsed as text only and cannot authorize
live writes. Never import that SQL dump into a test database.

## Stage 1: reviewed experimental reset

`transcript-replacement:marks reset-preview` returns the exact before-image of:
results, component-mark rows, registrations, offering approvals and part approvals.
It also fingerprints preserved tables. Persist this private JSON and obtain a
separate verified full database backup before clearing anything. Keep affected
application writers, jobs and academic decisions in maintenance throughout the
replacement/review window; do not allow admissions/registration decisions against
temporarily empty or partially imported results.

The reviewed effect is intentionally precise:

| Data | Reset behavior |
| --- | --- |
| `student_course_results` | Delete the reviewed experimental result rows only; before-images and announcement timestamps remain in the private backup. |
| `student_grade_components` | Keep identifiers/foreign keys; clear `mark` to NULL, including a real old zero; return row state to draft. Append old→NULL mark audit. |
| `student_course_registrations` | Clear only cached result status; retain IDs, ownership, dates, registration status and pinned plan references. |
| `grade_approvals` | Retain IDs and original submission fields; return the mutable current decision using the existing `returned_for_correction` status. Append exact before/after audit. Do not append a second mutable approval row: the existing part finalizer uses one current record per offering. Existing multiple approval records are a blocker requiring review. |
| `grade_part_approvals` | Return to `returned`, retain submission version/history and append an `experimental_reset` event. |
| Definitions/plans/students/accounts | Preserve. No origin, membership, requirement budget, enrollment request, account, profile or payroll mutation. |
| Old audit/receipts/decisions | Preserve old rows and snapshots; no deletion/relabeling of old history as current results. |

Any lifecycle case/event, prior historical work/outcome/credit evidence, deferral,
appeal or supplementary materialization/registration blocks this global reset.
Unsupported cached/result statuses also block. Installed FKs to result rows are
inspected, including unrecognized packages; populated dependencies block rather
than cascade. No trigger or FK check is disabled. A missing active
`returned_for_correction` status is not created silently.

After reviewing and safeguarding the before-image, the **operator's explicit**
write uses values from that exact fresh review (placeholders below are not defaults):

```sh
php -d memory_limit=2048M artisan transcript-replacement:marks reset --actor=1 \
  --review="<private>/reset-review.json" --review-sha256="<actual-file-sha256>" \
  --review-hash="<actual-content-hash>" --expected-revision="<reviewed-live-revision>" \
  --operation-id="<new-once-persisted-reset-uuid>" \
  --confirm=clear-all-experimental-marks --output="<private>/reset-result-new.json"
php artisan transcript-replacement:marks status --actor=1 \
  --operation-id="<same-reset-uuid>" --output="<private>/reset-status-new.json"
php artisan transcript-replacement:marks verify-reset --actor=1 \
  --operation-id="<same-reset-uuid>" --output="<private>/reset-verify-new.json"
```

The reset review's `bundle_hash` is the canonical **content hash** of the decoded
immutable source bundle, not its file SHA. The read-only launcher calculates it.
The reset re-reads the persisted backup and checks its byte/content fingerprints
under the catalogue-first locks, and checks its file SHA again before commit.
All changes/audits/result receipts commit in one transaction. Failure rolls back
everything; a lost response is recovered by status and exact original replay,
not a replacement UUID. Saved-result lookup precedes stale revision rejection.

Do not run reset again to repair an import. After any new import, its durable
history deliberately blocks another global reset. Recovery after a committed
reset is a maintenance operation using the verified full backup/before-image,
with a fresh review of anything written since then. There is no blind rollback
script or automatic restoration overwriting later records.

## Stage 2: separate source review and explicit import

Only after reset verifies, obtain a **new** import review:

```sh
php -d memory_limit=2048M artisan transcript-replacement:import-marks preview --actor=1 \
  --source="<private>/shared-source-v3.json" --source-hash="<source-file-sha256>" \
  --workbook="<private>/approved-shared.xlsm" --reset-operation-id="<verified-reset-uuid>" \
  --output="<private>/import-review-new.json"
```

The command reconstructs the source from the unchanged workbook. Relocation of
the workbook path is not a changed academic fact. The source must match the one
bound to the reset. The preview classifies every observation and then checks
canonical recording identity/authorization, offering ambiguity, existing
registration eligibility, lifecycle/supplementary ownership and official locks.
Readiness is not inferred from a course code, matching revision number or a
generic college label alone. No student, programme transfer, origin, membership,
prerequisite, academic year or exam date is invented to remove a blocker.

Periods use source B for the calendar year and source E for study year/first or
second semester (1/2 = year one, 3/4 = year two, etc.). They are not inferred from
cohort, curriculum parity or supplementary column position. Every regular and
supplementary source value/reference remains in the immutable source/review.
Highest **whole numeric row** is selected only inside a proven student, subject,
calendar year and semester; a later year is a separate attempt. Equal highest
rows with different academic values remain held. Components from different rows
are never combined. Missing values and zero stay different. Explicit absence is
not invented zero; equivalence remains subject to its existing workflow.

An exact eligible historical registration is reused. Necessary new historical
registrations use the canonical manual-recording services and actual persisted
programme relationship evidence. Newly created offerings are closed; new
recordings are completed historical attempts. Their recording date is the
actual technical recording date, not a fictional old exam/enrollment date.
Existing registration dates/statuses/pins are not rewritten. Current enrollment
requests and academic levels are not changed.

After reviewing the **actual** selected/held counts and agreeing to leave held
rows unapplied, the explicit operator write is:

```sh
php -d memory_limit=2048M artisan transcript-replacement:import-marks apply --actor=1 \
  --source="<same-private-source>" --source-hash="<same-source-file-sha256>" \
  --workbook="<same-workbook>" --review="<private>/import-review-new.json" \
  --review-sha256="<actual-review-file-sha256>" --review-hash="<actual-review-content-hash>" \
  --expected-revision="<this-import-review-live-revision>" \
  --operation-id="<new-once-persisted-import-uuid>" \
  --confirm=import-reviewed-results-leave-held-rows --output="<private>/import-result-new.json"
php artisan transcript-replacement:import-marks status --actor=1 \
  --operation-id="<same-import-uuid>" --output="<private>/import-status-new.json"
php -d memory_limit=2048M artisan transcript-replacement:import-marks verify --actor=1 \
  --operation-id="<same-import-uuid>" --output="<private>/import-verify-new.json"
```

The import is atomic and never automatically retried. One pre-write full
revalidation is performed, not one full bundle/review/state rebuild per action.
The original UUID/intent are preserved across an uncertain response. A committed
result replays before current revision checks; changed content with that UUID is
rejected. An unexpectedly start-only receipt requires inspection. No stale
revision override or replacement UUID is a recovery mechanism.

Imported numeric outcomes retain source total and source pass/fail, including the
user-approved source exceptions, in `shared-examination-approved-outcome.v2`.
This is separate from unchanged default grading rules and older historical
aggregate contracts. It stores source aggregates without allocating them to
individual activities, and records applicable attempt credits from the qualified
source plan. The legacy non-null `coursework_total` column is technical retained
metadata when source coursework is missing; the authoritative summary retains
NULL and never claims an observed zero. Theoretical/practical activity totals
remain NULL. Private provenance stays in authorized historical/audit data.

A source `MAX` cache of zero is not an observed examination zero when all five
actual examination cells are blank or symbolic. Keep the approved numeric total
and source pass/fail, but expose the examination aggregate as NULL. Retain the
original cache and all sitting cells privately. A recorded numeric sitting of
zero remains zero. A numeric cache conflicting with recorded numeric sittings
is held, rather than silently reconciled. This distinction was checked against
the unchanged supplied source: 1,200 numeric-total observations have no numeric
sitting; none of the observations with numeric sittings has a conflicting cache.

The existing outcome guard checks the current result/marks/registration/credits
and actual offering identity against the immutable source settlement. Ordinary
recalculation/legacy writes cannot replace it. Existing old handoff workflows
and issued receipts are not repurposed as this new source profile. Current
screens/transcripts consume the persisted total/outcome and official eligibility;
the new aggregate kind does not claim the old `/40` and `/60` display contract.
No new frontend group-caption support or visual/PDF acceptance is claimed here.

**Import does not approve an offering or announce a result.** It returns
`IMPORTED_PENDING_APPROVAL` or `PARTIAL_IMPORTED_PENDING_APPROVAL`, never a false
claim that held students/rows were completed. GPA eligibility still requires
official approval. Announcement timestamps are not invented/backdated.

## Explicit approval within stage two

This is a distinct, deliberate review after import, not an automatic side effect
of importing, and not approval of any held row. It supports completed historical
recordings without fabricating activity definitions/submissions to satisfy an
ordinary teaching workflow. It uses the existing offering-approval data model,
current active super_admin authorization and the same catalogue-first locks.

```sh
php -d memory_limit=2048M artisan transcript-replacement:import-marks approval-preview \
  --actor=1 --import-operation-id="<verified-import-uuid>" \
  --output="<private>/approval-review-new.json"
```

An offering is eligible only when **every** registered/completed attempt in it
belongs to this verified import. Uncovered registrations and ambiguous approval
records block that offering with references. Independently fully covered
offerings may be reviewed separately; partial coverage is never published as a
complete offering. Inspect the eligible/blocked offering lists before approval.

```sh
php artisan transcript-replacement:import-marks approve --actor=1 \
  --review="<private>/approval-review-new.json" --review-sha256="<actual-file-sha256>" \
  --review-hash="<actual-content-hash>" --expected-revision="<approval-review-live-revision>" \
  --operation-id="<new-once-persisted-approval-uuid>" \
  --confirm=approve-reviewed-source-offerings-only --output="<private>/approval-result-new.json"
php artisan transcript-replacement:import-marks approval-status --actor=1 \
  --operation-id="<same-approval-uuid>" --output="<private>/approval-status-new.json"
php -d memory_limit=2048M artisan transcript-replacement:import-marks verify-approval --actor=1 \
  --operation-id="<same-approval-uuid>" --output="<private>/approval-verify-new.json"
```

Approval records the actual operator/time and exact before/after audit; it changes
no marks, result dates, part submissions, source evidence or general policy.
Run import verification **before** approval and approval verification afterward:
the import's original before-approval fingerprint is expected to change when a
subsequent explicit approval succeeds. No approval or historical result is erased
to make a verification report green. Keep maintenance until held cases and the
scope safe to resume have been explicitly reviewed.

## Schema-check performance without disabling guards

The new CLI batches opt into `TransactionSchemaProof`. Full I/historical schema
definitions are validated once at the root MySQL transaction after acquiring
metadata locks on the inspected tables. The proof is tied to the exact Laravel
root transaction object and PDO connection, and cleared in `finally`. It cannot
survive transaction end/rollback/reconnect or an implicit DDL commit. Savepoints
cannot establish a new proof. Outside this explicit batch scope (including
ordinary HTTP requests) and on SQLite, validation remains uncached. Row ownership,
authorization, revisions and outcome evidence are never cached. No DB bypass
variable, disabled trigger or weakened definition validation is introduced.

Source planning uses a root-only bulk **read**, with scoped student/course/program
sets, the canonical assigned-plan resolver once per student and membership reads
once per fixed context. It shares the canonical relationship description; it
does not guess a default plan. Every actual materialization still uses the
existing manual-recording services and their write guards. Ordinary office/HTTP
callers do not acquire a new bypass. Reset FK inspection reads current-schema
reference definitions once on MariaDB, retaining the unknown result-reference
blockers; no cascading dependency is deleted to make reset succeed.
Offering-wide availability is checked through the existing **readable** roster
guard once per offering, rather than locking/reloading its entire roster once
for every source observation. The actual recording writers retain their own
canonical guards. Reset also refuses to clear marks when the existing target
import schema is not ready.

## Snapshot findings are not live readiness

The final private snapshot report uses the unchanged SQL as **text only**. It
contains 14,189 observations: 11,860 selected context candidates, 2,099 held
observations and 230 retained duplicate observations. Of the selected contexts,
5,100 would require a historical registration. These are not current production
counts: this snapshot predates the user's 15 catalogue corrections. A fresh live
review is mandatory. Blocker counts overlap and must not be added as student
counts. In particular, do not erase unresolved course/program identities,
ambiguous attempts, missing periods, equivalences, explicit absence or the
explicitly held physics row to force a complete import.

## Verification

See [the de-identified evidence](evidence/shared-examination-mark-replacement-20261204.json).

Actual final checks on PHP **8.4.14** and isolated **11.4.9-MariaDB**:

| Check | Actual result |
| --- | --- |
| Affected PHPUnit suites | 290 tests / 7,250 assertions passed. Focused new cases: 29 / 190. |
| Full old-inventory reset | 7,911 result rows, 3,590 component rows, 7,925 registrations; 11 checks passed, including independent connections and unchanged identities. |
| Installed-schema/import/approval/concurrency | 26 MariaDB checks passed, including unknown FK protection, metadata-lock validation and the readable-roster guard. |
| Full-size actual CLI apply | 14,189 synthetic outcomes on 900 students, 16 subjects, 64 offering contexts and two years; 9,089 existing registrations retained and 5,100 historical registrations created. 1,891.186 s, 1,246,081 SQL queries. |
| Peak memory | CLI apply **790,626,304 bytes (~754 MiB)** with `memory_limit=2048M`; source 15,929,728 bytes, review 26,012,215 bytes. |
| Recovery and verification | Original persisted import UUID, review hash and original revision reused after interruption; actual CLI status, verify, exact replay and separate explicit approval/verification passed. Replay added no result, work, credit, registration or audit rows. Complete recovery pipeline: 1,946.827 s. |
| Preserved content | 17 recorded-baseline checks passed, including full student/course/plan fingerprints and the 9,089 old registration identities, dates, status and pins. Approval changed only through its separate audited action; no activity marks or announcement dates invented. |
| Other checks | Changed-file PHP syntax, new-file/helper Pint, Composer validation/platform requirements, Bash syntax and diff checks passed. |

The original attached full-size process stopped before commit after its last
14,000-action progress record. Inspection found zero committed work/results/
credits and the original revision unchanged. Its exact termination cause is not
established; it is **not** reported as a successful run. Recovery used a separate
hidden local test controller with persistent stdout/stderr and the **same**
import operation/artifacts. The full actual-command run then completed. A
deliberate earlier 100-action exception also proved full transaction rollback.
No memory limit was raised above 2 GiB.

The source-policy exception tests include both a high numeric mark recorded as
failed and a below-normal-minimum source pass: preserve source status and credits
without inventing grade points or changing the general bands. Cache zero without
a numeric sitting remains missing examination evidence.

One unrelated operational-source contract failed with three text diagnostics;
the identical diagnostics were reproduced on clean base `1b884888`. Four compact
legacy PHP files have the same Pint fixers on that clean base; they were not
broadly reformatted. This is not a claim that every repository-wide test/lint
check passes. No frontend build/browser/PDF acceptance was performed for this
backend-only increment. MariaDB 10.11 and current live data readiness remain
unverified. Synthetic success does not resolve the real snapshot's held rows.

For reproducible isolated tests, `tests/Support/experimental_marks_mariadb.php`
requires a fresh `codex_shared_catalogue_marks_*` database, an existing private
output directory, testing environment and the dedicated local port **33097**.
`run` checks reset, `import-run` checks installed-package/concurrency behavior,
and `import-scale` generates the synthetic full-size case. For a stopped,
not-yet-published synthetic scale only, `import-scale-recover` takes
`MARK_IMPORT_SCALE_ORIGINAL` pointing to its immutable original artifacts and a
**fresh separate** `MARK_RESET_TEST_OUTPUT`. It reads status and verifies reset/
the original revision before one explicit original apply. It never substitutes
an import UUID or overrides a revision. These are test harnesses, **not server
recovery commands for real data**. Worker output includes persistent diagnostic
and memory/query metric files. No university SQL dump is imported.

Private source/review files contain student identifiers and must stay outside
Git and public web storage. Exact old hashes, raw sources, encrypted keys and
real SQL dumps are not PR attachments. Only synthetic tests and aggregate evidence
are committed. Compatibility/performance claims must use actual measured runtime
versions; MariaDB 11.4.9 is not evidence for 10.11.
