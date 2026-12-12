# Approved complete secondary examination attempts

This backend-only increment appends the explicitly approved 28 complete attempts to their existing empty historical registrations. The selection covers 12 active students and 21 offerings. The 27 university-number identities associated with 83 other registrations are retained as read-only identity checks; this operation does not supply their missing results, renumber students, or transfer programmes.

There is no reset, deletion, migration, SQL installation, new permission, dependency, frontend change, automatic offering approval, announcement, or inferred coursework/examination mark. Other numeric totals, assessment-mode questions, equivalences, different-period attempts and conflicting rows remain outside this selection.

## Immutable inputs and contracts

`transcript-replacement:supplement-marks prepare` reads the original primary bundle, its approved authority, both hashed workbooks, the explicit approved selection, and the resolved-identity document. The original primary bundle is reconstructed without treating its historical physical file path as academic content. Its original content/hash is then used for the authority and previous-import anchor; it is never rewritten.

Only `OutcomeofMater` is used as the secondary marks sheet. Every selected row is checked against its approved cached values, exact university number, explicit year/ordinal term, existing registration/offering, primary source references and approved canonical course. Both numeric parts must exist and sum exactly to the retained aggregate. Observed zero is valid; missing parts and special results are not silently converted. The original `ناجح شرطي` label is retained while its already approved passing outcome is represented as `passed`; this is scoped to the new source authority and does not change grade thresholds.

The earlier selection document remains a non-executable proposal. Preparation explicitly produces a new `shared-secondary-whole-attempts.source.v1` artifact. Live review uses `shared-secondary-whole-attempts.review.v1`. Recorded outcomes use `shared-secondary-complete-outcome.v1`, with an independent, narrowly validated source authority. Issued primary v2/v3 outcomes, old bundles, reviews and receipts keep their meanings.

All source workbooks, identifiable selections, identity checks and live outputs must stay outside Git and the public web tree. No encryption key or application `.env` belongs in the operator package.

## Safety and execution

The existing active `super_admin`, independent data scopes, canonical manual-recording context checks, incomplete/supplementary/history guards and catalog-first transaction are reused. Existing registered/completed registrations are required. No registrations, components or student identities are created.

The live review is anchored to the latest reviewed publication and its original import. Changed academic evidence, target identities, duplicate registration contexts, populated targets, archived/nonactive selected students, approved target offerings or a stale revision stop the operation. The complete selected set is atomic: one blocked target prevents the reviewed write.

The writer reuses the existing source-result writer and credit/history facilities. It preserves preexisting results, components, credits, registrations, decisions, approval records and announcement dates. The new receipt cumulatively references the inherited and newly imported results, without editing any parent receipt. After authorization and catalog locking, an exact saved UUID replay returns its original result before current revision revalidation; changed content with that UUID is rejected. No mutation is retried automatically.

New credit references explicitly retain the primary plan's hash and plan-row references. Secondary mark-sheet credit cells are not used to change hours. Old snapshot verifications can legitimately report `CHANGED` after the declared registration cached-status additions; the new cumulative operation verifies the post-supplement baseline. Do not edit an old receipt or repair an old snapshot to make it match.

`remaining` verifies the saved cumulative import and reads actual uncovered registrations in its offering universe. It includes university numbers and course/period references, without deriving missing grades, absence or assessment modes. Its counts are actual reads, not a hardcoded subtraction from an offline report.

Offering approval is deliberately separate. The old full-publication entry point rejects a supplemental import rather than approving inherited offerings again. First deliver the supplemental import and its actual remainder; any subsequent approval needs a separately reviewed cumulative publication step. Newly inserted results remain subject to the existing official-approval visibility filter.

## Operator sequence

Deploy the reviewed backend code by the normal deployment procedure. No database or permission command is required. This repository change and the private launcher do not deploy themselves.

The private package contains unchanged source files, a fixed manifest and copies of `backend/tools/approved-mark-supplement/run-reviewed.{sh,php}`. Its manifest records the previously verified publication operation, actor, exact selection count, resolved identity count and input hashes. Use fresh package/review filenames; preserve existing artifacts.

From the deployed `backend` directory, after uploading and checking the supplied ZIP hash:

```bash
unzip -n "$HOME/alrowad-private/alrowad-approved-whole-supplement-20261212-r1.zip" \
  -d "$HOME/alrowad-private"
PACKAGE="$HOME/alrowad-private/alrowad-approved-whole-supplement-20261212-r1"
bash "$PACKAGE/run-reviewed.sh" preview "$PWD"
```

Preview is guarded against database writes and locking reads. It creates no operation UUID. It must report the exact 28 requested/selected targets, zero held targets, 27 resolved identity checks and zero changed identities. A source, scope, parent-publication or current-state conflict is a stop, not permission to change hashes or reuse an old revision.

Set `REVIEW_DIR` to the actual `PRIVATE_REVIEW_DIRECTORY` printed by that successful preview. Inspect the private report and the live revision. The user has approved these exact source selections; if that intent and the fresh target set still match, explicitly run:

```bash
bash "$PACKAGE/run-reviewed.sh" apply "$PWD" "$REVIEW_DIR"
```

The launcher persists `supplement-operation.json` before the write, with one UUID, the original revision, immutable review hash and exact request arguments. It then applies once, verifies, and reads the actual remainder. No prior revision, reset UUID or publication UUID is reused as the new write identity.

After a lost response, do not call `apply` again, reset, change the revision, or generate another UUID:

```bash
bash "$PACKAGE/run-reviewed.sh" status "$PWD" "$REVIEW_DIR"
bash "$PACKAGE/run-reviewed.sh" verify "$PWD" "$REVIEW_DIR"
bash "$PACKAGE/run-reviewed.sh" remaining "$PWD" "$REVIEW_DIR"
```

If the outcome is still uncertain, inspect the saved operation, current revision, receipts and worker state first. Only an explicit decision to replay uses `explicit-replay`; it sends the original request verbatim and cannot replace its UUID or rebase it. A known stale rejection without a saved result needs a newly reviewed operation, not an edited old artifact. A saved start without a result requires inspection; the service refuses to invent a recovery operation.

Saved status/verify/remaining do not need source workbooks. If the private launcher/context itself is damaged, use the deployed command directly with the original persisted UUID and a fresh output filename:

```bash
php artisan transcript-replacement:supplement-marks status \
  --actor=1 --operation-id="$ORIGINAL_OPERATION_ID" --output="$FRESH_PRIVATE_OUTPUT"
```

## Verification

See [the verification record](verification/approved-whole-attempt-supplement-20261212.md) for executed checks and limitations. Synthetic database checks do not prove a live university import, live counts, visual acceptance or PDF output. No university SQL snapshot is imported into a database by this increment's verification.
