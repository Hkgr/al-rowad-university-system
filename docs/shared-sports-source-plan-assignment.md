# Approved sports source plan and explicit existing-student assignment

This increment is separate from experimental-mark reset, mark import and official offering approval. It never performs any of those actions. No schema change, SQL installation, permission grant, dependency or frontend change is required.

## Academic authority

The operator reaffirmed the previously approved shared workbook curriculum on 2026-12-10. Its immutable SHA-256 is `921fbce7dc423cf66706bc261885f9082308b62a5d845fc15ae30559e38a613b`. The `الخطة_الدرسية` sheet, `A220:G273`, contains 54 sports rows totaling **140 credits**, including the three explicit elective budget slots. `G270` gives `TS423` two credits. This is a new approval profile; the earlier 141-credit catalog manifest, historical plans and issued reviews/receipts are unchanged.

The new academic-only resource `backend/resources/academic-catalog/shared-sports-plan-2026-12-10.json` records 51 verified source identities and their row hashes, three choice budgets and nine retained approved elective alternatives. It creates no placeholder subjects, changes no contact hours/prerequisites and duplicates no origins. The six required budgets are university mandatory 12/elective 4, college mandatory 62/elective 6, department mandatory 50/elective 6. Their sum is 140. Advisory placements follow the verified source ordinal semester for named subjects; retained alternatives keep their approved placements. Runtime verifies academic-level and semester identities.

## Why the live review was blocked

At revision 6783, the fifty explicitly reviewed students still used the empty fixed transitional reference 15, while the program default was approved version 16. Their 221 closed, officially settled registrations were not blockers. The current department-mandatory pool had 50 credits against the old 51-credit budget.

The placement verifier also expected pre-credit-correction hashes for two course protection triggers. The installed snapshot bodies exactly matched the known audited source-credit profile. Runtime now recognizes that profile only after verifying its complete function, signature, code-correction and trigger contract, and substitutes only those two expected hashes in its read query. All remaining schema, FK, index, CHECK, ownership and trigger checks remain intact. Unknown/no-op protections fail closed. Do not reinstall older triggers to satisfy the old verifier.

## Protected operation

`transcript-replacement:shared-sports-plan` defaults to `preview`. It requires an existing authorized actor and a separately fingerprinted private cohort file. All three existing plan permissions and the actual program scope are checked; there are no new permissions. Cohorts are explicit, bounded to 50, matched by student ID and university number, and restricted to program 40/source 15/template 16. No name matching or automatic cohort expansion occurs.

Publication and assignment use a single catalog-first transaction, then the existing program/student locks and canonical plan services. The writer copies source 15 into a **new** draft, builds the approved 140-credit plan, validates/approves it, selects it for new admissions, records its new source-profile publication proof and invokes the existing audited completion assignment boundary. Old versions 15/16, their membership/group IDs, registrations, grades, components, approvals, announcement times, decisions and other students remain intact. Existing assignments end historically and a current assignment is added. Students outside the reviewed cohort are not transferred.

An invalidation, pending registration/appeal/supplementary work, lifecycle conflict, graduation decision, changed origin/template/default/source or stale revision stops the operation. Nothing silently repairs academic evidence. A failed operation rolls back publication, assignment, audit and receipt together. Exact authorized UUID replay returns its saved result **before** checking the current revision; different content under that UUID is rejected. No automatic retry occurs.

## Read-only review on the server

After the code is made available separately, use the new private preview launcher. It does not deploy or apply anything. Preserve all earlier packages and files, including the R3 read report. The approved cohort file is the unchanged `targets.json` from the R3 sports review package; it contains private identifiers and must stay outside Git/web roots.

From `backend`, with the actual PHP binary selected:

```bash
TARGETS="$HOME/alrowad-private/alrowad-sports-assignment-read-review-20261210-r3/targets.json"
TARGETS_SHA=$(sha256sum "$TARGETS" | awk '{print $1}')
REVIEW_DIR=$(mktemp -d "$HOME/alrowad-private/alrowad-sports-source-plan.XXXXXXXX")
"$PHP_BIN" -d memory_limit=2048M artisan transcript-replacement:shared-sports-plan preview \
  --actor=1 --targets="$TARGETS" --targets-hash="$TARGETS_SHA" \
  --output="$REVIEW_DIR/plan-assignment-review.json"
```

Review the actual blockers, revision and complete private proposal. `REVIEW_REQUIRED` means a reviewed proposal, not completed assignment. Do not infer eligibility merely from the previous revision or the absence of individual student blockers.

## Explicit application and recovery

Use the **new** review's SHA-256, canonical content hash and revision. Persist a fresh UUID exclusively to an operation file before invoking the writer; never regenerate it after a lost response. An operator must explicitly confirm publication of the 140-credit plan and assignment of that exact cohort:

Before a separately scheduled application, retain a verified database backup and pause affected academic writes for the maintenance window. This guide and the private preview launcher do not execute either deployment or application.

```bash
"$PHP_BIN" -d memory_limit=2048M artisan transcript-replacement:shared-sports-plan apply \
  --actor=1 --targets="$TARGETS" --targets-hash="$TARGETS_SHA" \
  --review="$REVIEW_DIR/plan-assignment-review.json" --review-sha256="$NEW_REVIEW_SHA256" \
  --review-hash="$NEW_REVIEW_CONTENT_HASH" --expected-revision="$NEW_REVIEW_REVISION" \
  --operation-id="$PERSISTED_OPERATION_UUID" \
  --confirm=PUBLISH_APPROVED_140_HOUR_PLAN_AND_ASSIGN_REVIEWED_STUDENTS \
  --output="$FRESH_PRIVATE_APPLICATION_OUTPUT"
```

These are parameterized operating instructions, not authorization to guess hashes/revisions or apply an old review. After a lost response, invoke `status` with the same actor/cohort/UUID first. If explicitly replaying, use the exact original arguments, including the original revision/review, and only change the fresh output filename. Do not start a replacement UUID to evade a conflict.

```bash
"$PHP_BIN" artisan transcript-replacement:shared-sports-plan status \
  --actor=1 --targets="$TARGETS" --targets-hash="$TARGETS_SHA" \
  --operation-id="$PERSISTED_OPERATION_UUID" --output="$FRESH_STATUS_OUTPUT"
"$PHP_BIN" -d memory_limit=2048M artisan transcript-replacement:shared-sports-plan verify \
  --actor=1 --targets="$TARGETS" --targets-hash="$TARGETS_SHA" \
  --operation-id="$PERSISTED_OPERATION_UUID" --output="$FRESH_VERIFY_OUTPUT"
```

Verify the assignment **before** any separately approved mark reset/import: the history proof deliberately detects subsequent changes too. Assignment advances the catalog revision. Therefore discard no artifacts, but obtain **fresh** hold/reset/mark-preflight reviews afterward; do not reuse revision 6783. This operation creates no offering approvals and does not resolve unrelated source-mark holds.

## Isolated verification

Use the existing PHPUnit installation and `tests/Feature/SharedSportsPlanCompletionTest.php`. The MariaDB integration driver starts a new marker-verified local instance using already installed binaries:

```powershell
./tests/mariadb/shared-sports-plan.ps1 -MariaDbHome C:/wamp64/bin/mariadb/mariadb11.4.9 -Php C:/php8.4/php.exe
```

It uses synthetic students/receipts only, canonical publication and connection-bound source-credit permits, installed real catalog/plan/placement protections, independent connections and content comparisons. It never imports the supplied SQL snapshot or raw workbooks. Record the actual runtime/server version and retain failed fixture evidence separately. A run on 11.4.9 is not proof of compatibility with the production 10.11.19 server.
