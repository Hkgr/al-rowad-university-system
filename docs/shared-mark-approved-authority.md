# Approved database-2 mark decisions

This opt-in increment completes the reviewed two-stage replacement workflow. It
does not run a production operation. Source v3, the old projection/review v2,
catalogue decisions, issued UUIDs and receipts keep their original meaning. An
approved authority produces a **new review v3**, never an edited old review.

## Explicit decisions and boundaries

| Decision | Implemented effect |
| --- | --- |
| Student identity | Match the university number only. Verify its existing student ID and programme against the private snapshot authority and again against the live state. Never match a student by name or transfer a programme. |
| No university number | Retain `بلا رقم جامعي` as an administrative pending source observation. No fabricated number, student, grade or registration. |
| Programme context | Use the student's verified programme/department/college chain. A historical college label in a mark row cannot override it. The canonical recording service must still prove the assigned programme-course relationship or a prior real attempt. |
| Credits and subjects | Prefer the qualified source plan and its real credit evidence. A historical course absent from that plan may use an unambiguous existing subject/code, actual programme relationship and snapshot credits. Recheck all current course attributes. No curriculum membership, credit budget or course origin is changed here. |
| All years | Include all explicitly recorded years, including 2025–2026. Preserve ordinal-term parity; never use the advisory curriculum term as proof of the calendar year. |
| Missing year | Bind an explicit per-source-row decision to the recorded enrollment date and approved enrollment academic-year anchor. Derive the actual year as anchor + study year − 1: terms 1/2 use the anchor, terms 5/6 use its third year. Preserve the empty original year cell/hash. Never replace an already recorded source year. A changed enrollment or inconsistent derivation blocks the decision. |
| C++ laboratory labels | Reuse the existing, narrowly evidenced C++ course identities. Do not create laboratory origins or global aliases. |
| Highest total / ties | Select a whole source row per student/course/calendar year/semester. Among equal totals, the existing passed-before-failed best-attempt convention applies, then source-row order. Retain every valid source attempt and its exact components/status/reference/hash in immutable outcome/work evidence. Do not combine marks from different rows. |
| Attempt storage | One canonical registration/result per course and actual term. Source rows are independent source attempts, **not invented exam dates or duplicate same-term registrations**. Different actual terms remain different registrations. |
| Source absence / blank | Preserve source-only evidence. Neither `غير متقدم` nor a blank/symbolic aggregate becomes zero. A recorded numeric zero remains zero. |
| Individually held student | Exclude all source observations immediately. A separate explicit freeze uses the existing administrative blockers, model guards, catalogue-first locks and audit; resolve `frozen` by code. No programme transfer. |
| Equivalence / ambiguous registrations / explicit academic holds | Remain blocked. No conversion into ordinary grades, arbitrary selection, cancellation or evidence repair. |

Source-only observations remain in the immutable source/review. Only the selected
valid numeric contexts are written. A report that says “imported” does not mean
all source observations were imported or officially approved. Offering approval
still requires the complete eligible roster; excluded/unresolved registrations
can therefore keep an offering blocked. Do not weaken that protection.

## Private preparation

For the separately approved 11 December source-row mappings, use the opt-in v2
decision format and [source-qualified binding guide](shared-approved-subject-bindings.md).
It preserves this v1 contract and all previously issued artifacts. After an
existing import, use append-preview, not another reset or initial import.

Prepare an operator-decision JSON outside Git with contract
`shared-mark-operator-decisions.v1`, the canonical `bundle_hash`, the two explicit
booleans `plan_is_authoritative` / `allow_historical_snapshot_hours`, and objects
`missing_years` (source-row number → approved actual academic year),
`enrollment_anchor_years` (university number → approved enrollment academic year,
required for the enrollment-derived decisions in this handoff) and `held_students`
(university number → `proposed_status_code: frozen`, nonempty approved `reason`).
Do not derive these decisions from names or silently add unresolved mappings.
The original absolute per-row decision format remains readable; do not edit an
issued authority/review to add an anchor. Prepare new files and obtain a new live
review. In the current private handoff, fourteen missing-year rows are first-year
terms and one is term 5; that last row must use the third year, not the anchor itself.

```sh
"$PHP_BIN" -d memory_limit=2048M artisan transcript-replacement:prepare-mark-authority \
  --source="$SOURCE" --source-hash="$SOURCE_SHA" \
  --snapshot="$LOCAL_SNAPSHOT" --snapshot-hash="$SNAPSHOT_SHA" \
  --decisions="$DECISIONS" --decisions-hash="$DECISIONS_SHA" \
  --output="$PRIVATE/approved-authority-new.json"
```

This command parses SQL **as data only**, issues no database queries and does not
import the snapshot. It binds the immutable source rows, programme identities,
course fingerprints, credit evidence, source snapshot and operator decisions.
It outputs unresolved source rows honestly. Keep all identifying material,
workbooks, SQL, authority and decision files outside Git/web-accessible folders.
Preserve old files and use fresh output filenames.

## Read-only server review

After code availability has been handled separately, from `backend`, use the
private authority file and its actual file SHA-256:

```sh
bash tools/preview-approved-shared-examination-marks.sh \
  "$PWD" "$AUTHORITY" "$AUTHORITY_SHA" 1
```

The launcher verifies the original private R1 workbook/source fingerprints and
the new authority. It checks code compatibility, creates a fresh private output
directory and runs only `hold-preview`, `reset-preview` and `preflight`.
It never deploys, freezes, clears, imports, approves or executes SQL.

Review the **actual current revision**, reset blockers, candidate counts,
remaining holds, source-only observations, credit evidence and planned historical
registrations. A snapshot classification is not a live authorization. Neither a
preflight nor the old read-review JSON can authorize an import. Do not reuse a
revision from a previous console transcript.

The administrative freeze and mark exclusion are deliberately separate. If the
freeze review is blocked by ongoing registrations, preserve those registrations
and the real current status. The student stays excluded from mark import; the
report says `PENDING_SEPARATE_REVIEW`, not “frozen”. A successful freeze changes
the revision, so obtain **new reset and import preflight files afterwards**.

## Explicit freeze, if its own review is eligible

Select PHP 8.3+; on Plesk an explicit `$PHP_BIN` such as
`/opt/plesk/php/8.4/bin/php` avoids an older default CLI. All paths below are
private absolute paths. Obtain content hashes/revisions from each reviewed JSON,
and file SHA-256 from the immutable file. Do not confuse these two hashes.

Persist each new UUID once using exclusive creation. Define this helper from
`backend`, then call it with a different private filename for each operation:

```sh
persist_uuid() {
  "$PHP_BIN" -r '
  require "vendor/autoload.php";
  $f=$argv[1];
  if (!file_exists($f)) {
      $h=fopen($f,"xb");
      if (!$h) exit(1);
      chmod($f,0600);
      $s=(string) \Illuminate\Support\Str::uuid()."\n";
      if (fwrite($h,$s)!==strlen($s) || !fflush($h)) exit(1);
      if (function_exists("fsync") && !fsync($h)) exit(1);
      fclose($h);
  }
  $id=trim(file_get_contents($f));
  if (!\Illuminate\Support\Str::isUuid($id)) exit(1);
  echo $id;
  ' "$1"
}
HOLD_UUID=$(persist_uuid "$PRIVATE/freeze-operation.uuid")
# Only at the respective reviewed stage:
# RESET_UUID=$(persist_uuid "$PRIVATE/reset-operation.uuid")
# IMPORT_UUID=$(persist_uuid "$PRIVATE/import-operation.uuid")
```

Read it back on retries; never generate a replacement UUID after a lost response.
There is no shared UUID across freeze, reset, import and publication.

```sh
"$PHP_BIN" -d memory_limit=2048M artisan transcript-replacement:import-marks freeze \
  --actor=1 --review="$HOLD_REVIEW" --review-sha256="$HOLD_FILE_SHA" \
  --review-hash="$HOLD_CONTENT_HASH" --expected-revision="$HOLD_REVISION" \
  --operation-id="$HOLD_UUID" --confirm=freeze-reviewed-students-and-hold-import \
  --output="$PRIVATE/freeze-result-new.json"
"$PHP_BIN" -d memory_limit=2048M artisan transcript-replacement:import-marks verify-hold \
  --actor=1 --operation-id="$HOLD_UUID" --output="$PRIVATE/freeze-verification-new.json"
```

The freeze updates only the status, with a reason and durable before/after review
receipt. It preserves student identity, programme, marks, registrations and
academic evidence. Unsupported/protected states and ongoing work remain blockers.

## Stage 1: reviewed reset

Use the existing backup/maintenance instructions in
[the replacement guide](shared-examination-mark-replacement.md). Verify a full
database backup separately before clearing experimental data. A reset review is
an exact private before-image, not a substitute for that full backup. Keep the
academic writers in maintenance throughout the temporary empty/partial state.

The reviewed preflight is an additional reset binding; all original reset guards
remain. It is optional only for old contract compatibility. Use it for this new
workflow. No held row is fabricated to make the reset appear complete.

```sh
"$PHP_BIN" -d memory_limit=2048M artisan transcript-replacement:marks reset \
  --actor=1 --review="$RESET_REVIEW" --review-sha256="$RESET_FILE_SHA" \
  --review-hash="$RESET_CONTENT_HASH" --expected-revision="$RESET_REVISION" \
  --import-preflight="$PREFLIGHT" --import-preflight-sha256="$PREFLIGHT_FILE_SHA" \
  --operation-id="$RESET_UUID" --confirm=clear-all-experimental-marks \
  --output="$PRIVATE/reset-result-new.json"
"$PHP_BIN" artisan transcript-replacement:marks status \
  --actor=1 --operation-id="$RESET_UUID" --output="$PRIVATE/reset-status-new.json"
"$PHP_BIN" artisan transcript-replacement:marks verify-reset \
  --actor=1 --operation-id="$RESET_UUID" --output="$PRIVATE/reset-verification-new.json"
```

Stop on a changed revision/review or any blocker. Do not edit the artifacts or
relax the guard. If the result was lost, read status and retry the identical
operation only when appropriate; saved results are recovered before stale-review
rejection. Never reset again as an import retry.

## Stage 2: new live import review, then explicit application

```sh
"$PHP_BIN" -d memory_limit=2048M artisan transcript-replacement:import-marks preview \
  --actor=1 --source="$SOURCE" --source-hash="$SOURCE_SHA" --workbook="$WORKBOOK" \
  --authority="$AUTHORITY" --authority-hash="$AUTHORITY_SHA" \
  --reset-operation-id="$RESET_UUID" --output="$PRIVATE/import-review-new.json"
# Inspect this NEW post-reset review before the separate write.
"$PHP_BIN" -d memory_limit=2048M artisan transcript-replacement:import-marks apply \
  --actor=1 --source="$SOURCE" --source-hash="$SOURCE_SHA" --workbook="$WORKBOOK" \
  --review="$IMPORT_REVIEW" --review-sha256="$IMPORT_FILE_SHA" \
  --review-hash="$IMPORT_CONTENT_HASH" --expected-revision="$IMPORT_REVISION" \
  --operation-id="$IMPORT_UUID" --confirm=import-reviewed-results-leave-held-rows \
  --output="$PRIVATE/import-result-new.json"
"$PHP_BIN" artisan transcript-replacement:import-marks status \
  --actor=1 --operation-id="$IMPORT_UUID" --output="$PRIVATE/import-status-new.json"
"$PHP_BIN" -d memory_limit=2048M artisan transcript-replacement:import-marks verify \
  --actor=1 --operation-id="$IMPORT_UUID" --output="$PRIVATE/import-verification-new.json"
```

Historical recording uses the existing canonical context and registration
services. New registrations are completed on closed historical offerings; actual
execution dates are audit dates, not invented historical sitting dates. Source
aggregates retain source exceptions and NULL component marks. Import does not
announce results or create official approvals.

### Later independent resolutions, before publication

Do not clear imported results again. Compile a new explicit authority from the
fresh snapshot/decisions, preserving the original source bundle. Use:

```sh
"$PHP_BIN" -d memory_limit=2048M artisan transcript-replacement:import-marks append-preview \
  --actor=1 --source="$SOURCE" --source-hash="$SOURCE_SHA" --workbook="$WORKBOOK" \
  --authority="$NEW_AUTHORITY" --authority-hash="$NEW_AUTHORITY_SHA" \
  --previous-import-operation-id="$LATEST_IMPORT_UUID" \
  --output="$PRIVATE/append-review-new.json"
```

Review and apply that exact append review using `apply` and a **new persisted
UUID**. The parent must belong to this actor, use the same immutable source and
still verify. Exact prior contexts are `ALREADY_IMPORTED`; a different selected
outcome is a correction-review blocker. The result carries inherited outcomes so
the separate publication review can cover the full chain. No second reset,
overwrite, duplicate result or duplicate credit evidence is allowed. Append is
not promised after publication: a changed parent baseline, including approval
changes, must stop and use the existing authorized workflow.

### Official approval remains separate

Use `approval-preview --import-operation-id="$LATEST_IMPORT_UUID"`; inspect every
eligible and blocked offering. Then the existing explicit `approve` action with
its own immutable review/hash/current revision/new UUID and
`--confirm=approve-reviewed-source-offerings-only`. Read `approval-status` and
`verify-approval`. Do not infer publication from import completion or approve
incomplete rosters. The publication service and academic calculation policy are
unchanged.

## Verification evidence

See [the dated verification record](verification/shared-mark-approved-decisions-20261210.md)
for executed checks, measured synthetic scale, snapshot-only counts and limits.
No live server readiness or real-data application is claimed by those tests.
