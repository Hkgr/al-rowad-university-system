# Empty experimental registration reconciliation

## Purpose and boundaries

An imported source outcome is not official until its offering is separately approved. The completed shared-source import contains 12,880 outcomes, but uncovered experimental registrations still prevent whole-roster approval. A blank experimental registration must not acquire an invented zero, F, Z, withdrawal or equivalence merely to publish other students' results.

This increment adds a super-admin-only, explicitly reviewed **data correction**, not a new student withdrawal workflow. It changes only the reviewed registration status from `registered` or `completed` to the existing active `dropped` status and records an exact before/after receipt. It retains registration IDs, notes, original creation times, plan links, empty component rows, source outcomes, students and previous offering approvals. Ordinary completed-registration transition restrictions remain intact. A corrected entry cannot be silently reactivated through ordinary dropped-registration reuse.

There are no frontend, permission, schema, SQL or dependency changes. No real data was applied or connected to during development.

## Evidence and proposed first group

The operator's live audit found 775 uncovered registrations in 211 returned offerings, with no results or populated components. A subsequent timestamp proof established that all 1,550 timestamp instants were unchanged: the SQL snapshot used UTC while the live session displayed +03. This is not permission to ignore timestamps. The new comparison requires actual `TIMESTAMP NOT NULL` columns with precision 0 and compares `UNIX_TIMESTAMP()` to the reviewed UTC baseline; every other registration field remains compared, including NULL, status and plan links. It never changes session settings or stored timestamps to reconcile representations.

The private manifest targets only 432 registrations of 101 active, non-archived students (265 registered, 167 completed). Reclassification against the unchanged source and approved v2 authority produced:

| Source exclusion | Registrations |
| --- | ---: |
| Same approved subject only in another actual period | 157 |
| Subject absent from this student's source | 161 |
| Student absent from the source | 105 |
| Source code resolves to a different approved subject | 9 |
| Total | 432 |

All seven current enrollment source rows are protected, with zero intersections. This group affects 104 offerings; **41** would have no uncovered registrations left according to the offline evidence. These are conditional counts, not a live publication review or assurance of success. The live preview can reject changed contexts or receipts.

The other **343** registrations remain outside this correction: 69 belong to protected student statuses, 222 have explicit non-attendance source evidence, 31 need equivalence handling, 14 concern duplicate registrations, and seven belong to the expressly held student. Do not blanket-delete or change them. Non-attendance is not an observed numerical zero, and this PR does not decide its academic outcome.

## Contracts and safeguards

`transcript-replacement:experimental-registrations` supports `preview`, `apply`, `status`, and `verify`.

- The immutable private target contract is `experimental-registration-correction.targets.v1`; live reviews use `experimental-registration-correction.review.v1`.
- Preview authenticates the existing actor and checks the previous publication and source-import receipts. The canonical source and authority hashes must match the import's stored intent. The original workbook is hash-checked and its actual current-enrollment sheet is read without evaluating formulas or macros.
- Preview rechecks student activity/archive/program identity, approved course identities, bindings, period, every registration field and instant, result caches, components and dependencies. Missing/unresolved source context, actual marks (including zero), I/historical/supplementary/workflow evidence, imported targets and unknown FK references prevent correction. It uses epoch-fenced reads with no `FOR UPDATE`, no writes and no generated operation UUID.
- Apply locks the catalog first, then the plan control, sorted students, offerings, registrations and components. It reauthorizes and checks an exact matching saved operation **before** rejecting a stale revision. A new operation needs the exact current review/hash/revision and explicit confirmation. It does not retry, rebase or choose another registration.
- Each row's before/after event and the final receipt commit with all registration changes in one transaction. Failure rolls back all rows and receipts. No `exam_start` deletion, historical receipt rewrite or guard disabling is involved.
- Existing `ExamEvidence` only accepts the exact old-to-new registration hash explained by a row event plus its matching committed operation receipt, actor, UUID, manifest/review hashes and unchanged empty components. A missing, tampered, unrelated or uncommitted event does not relax preservation. All other evidence tables retain their existing checks.

## Operator sequence

Deploy the reviewed code through the normal deployment process first; the private preview package does not deploy anything. Preserve the old source bundle, authority, workbook, all reviews and receipts. Take the normal database/private-artifact backup before any later approved write.

Start with a **new read-only preview**. Use fresh private filenames outside the checkout; never reuse an old output path. `ACTOR` must be the existing super-admin that owns the earlier publication/import receipts. The server-specific package uses actor 1 and the previously recorded publication UUID; these are not user creation or role changes.

Use the **r3** private launcher. The r2 launcher incorrectly rejected the `REPLACE()` function in the existing read-only schema introspection query. The [guard correction evidence and r3 commands](verification/experimental-preview-read-guard-20261212.md) supersede the old r2 launch instructions. Preserve the r2 archive and failed output; no source, target or review is edited. The r3 launcher embeds the tested guard and works with the already deployed PR #210 application code.

```bash
php artisan transcript-replacement:experimental-registrations preview \
  --actor="$ACTOR" \
  --manifest="$TARGETS" --manifest-sha256="$TARGETS_SHA256" \
  --source="$SOURCE" --source-sha256="$SOURCE_SHA256" \
  --authority="$AUTHORITY" --authority-sha256="$AUTHORITY_SHA256" \
  --workbook="$WORKBOOK" --output="$NEW_REVIEW"
```

Review its actual status, row blockers, content hash and revision. `104225` was the last supplied read, **not a revision to insert into a command**. If the previous publication no longer verifies, or the source/bindings/targets differ, stop and investigate. Do not edit the manifest/review to remove a blocker.

Only after that review, persist a **new correction UUID** once to a private operation file. Preserve and reread that same file on recovery. Use the reviewed values verbatim (the content hash differs from the file's SHA-256):

```bash
php artisan transcript-replacement:experimental-registrations apply \
  --actor="$ACTOR" \
  --manifest="$TARGETS" --manifest-sha256="$TARGETS_SHA256" \
  --source="$SOURCE" --source-sha256="$SOURCE_SHA256" \
  --authority="$AUTHORITY" --authority-sha256="$AUTHORITY_SHA256" \
  --workbook="$WORKBOOK" \
  --review="$NEW_REVIEW" --review-sha256="$REVIEW_FILE_SHA256" \
  --review-hash="$REVIEW_CONTENT_HASH" --expected-revision="$REVIEWED_REVISION" \
  --operation-id="$CORRECTION_UUID" \
  --confirm=void-reviewed-empty-experimental-registrations \
  --output="$NEW_CORRECTION_RESULT"

php artisan transcript-replacement:experimental-registrations status \
  --actor="$ACTOR" --operation-id="$CORRECTION_UUID" --output="$NEW_STATUS"
php artisan transcript-replacement:experimental-registrations verify \
  --actor="$ACTOR" --operation-id="$CORRECTION_UUID" --output="$NEW_VERIFY"
```

These commands do not publish any offering. After successful correction verification, generate another **separate** live review for the newly covered offerings:

```bash
php artisan transcript-replacement:import-marks approval-preview \
  --actor="$ACTOR" \
  --previous-approval-operation-id="$PREVIOUS_APPROVAL_UUID" \
  --registration-correction-operation-id="$CORRECTION_UUID" \
  --output="$NEW_APPROVAL_REVIEW"
```

This uses `shared-examination-publication.continuation-review.v1`; old v1 publication reviews retain their original meaning. It verifies both anchors, excludes already owned approved offerings, and retains their exact approval rows. Only wholly covered, unambiguous offerings become eligible; unrelated approved offerings and changed prior rosters cannot be silently adopted.

Review the actual newly eligible/blocked offerings, current revision, file SHA-256 and content hash. Persist a **different new publication UUID** once. Then explicitly call `transcript-replacement:import-marks approve` with that review, its hashes/revision, the new publication UUID and `--confirm=approve-reviewed-source-offerings-only`. Use `approval-status` and `verify-approval` with that publication UUID and fresh output paths afterward. The cumulative receipt records previous and new approvals; it never changes marks or announcement timestamps.

After the continuation changes additional approval rows, an older correction/publication verification may correctly report `CHANGED` because its original preservation baseline included those returned rows. Its receipt remains unchanged. Verify the **latest cumulative publication** for the current accepted state. Do not rewrite old baselines to make every old verification green.

## Interrupted/uncertain operations

Read `status` using the already persisted correction or publication UUID first. An exact explicit replay uses the original manifest, sources, review, hashes, expected revision and UUID; it returns its saved result before the current revision comparison. A different payload with that UUID is rejected. There is no automatic replay and no invented resume/reset operation. If no committed result exists and a concurrent change makes the old revision/review stale, the old operation cannot be applied; investigate and explicitly prepare/review a new operation rather than bypassing the guard.

Never reuse the original source-import UUID or earlier publication UUID for the new correction or continuation. Never clear receipts/components or reset marks again as a retry.

## Verification

See [the dated evidence](verification/experimental-registration-reconciliation-20261212.md). The MariaDB fixture creates a new synthetic database and installs the existing real catalog/plan/lifecycle/historical guards; it imports no real SQL snapshot. The private 432-row preparation reads supplied source artifacts as data only, connects to no database and remains **not** a live write review. Live preview/apply and browser/PDF acceptance have not been performed by the developer.
