# Experimental registration reconciliation — 12 December 2026

Base: `4a2786ac5d75de8cbb789272bcc752fa31c767a1` (`origin/develop` at task start).
Implementation and operating sequence: [guide](../experimental-registration-reconciliation.md).
Machine-readable, non-identifying results: [evidence](../evidence/experimental-registration-reconciliation-20261212.json).

## Executed

| Check | Actual result |
| --- | --- |
| Shared import/authority/projection/binding/hold/reset/source/inventory + timestamp unit tests | **178 passed**, 2,258 assertions, 97.973 seconds |
| Historical completion/reconciliation/registration + incomplete reads | **251 of 252 passed**, 7,302 assertions, 197.535 seconds; one inherited source-contract failure below |
| Course-result symbols behavior/contracts and transcript GPA policy | **45 passed**, 529 assertions, 19.374 seconds |
| New focused correction regressions (included above) | **14 passed**, 83 assertions: persisted CLI preview/apply/status/verify and replay, registered/completed inputs, no preview writes, separate continuation approval, exact receipt proof/tampering, stale review, authorization loss, source-anchor changes, current enrollment, non-attendance, TC, actual zero, rollback and reactivation guard |
| Synthetic MariaDB acceptance | **24 checks passed**, actual `10.11.18-MariaDB`, PHP `8.4.14`, 49.776 seconds, parent PHP peak **48,234,496 bytes** |
| PHP syntax | All 13 changed/new PHP files passed |
| Pint | 11 changed/new files passed; two existing shared files retain inherited style violations (see below) |
| Composer | `validate --no-check-publish` and `check-platform-reqs` passed; no install/update |
| Static contracts | Phase 1/2 symbols, manual grade entry, transcript export, registration phase 6 passed |
| Patch whitespace | `git diff --check` passed |
| Private artifact preparation | 432 exact targets reclassified, zero DB connections/writes, PHP peak 322,961,408 bytes |
| Private read-only launcher | PHP syntax, Bash syntax and archive checksums checked; server execution not performed |

The MariaDB runner creates a new database on a dedicated loopback/high-port disposable server and installs the existing real catalog/plan/lifecycle/historical protection packages using synthetic fixture data. It does **not** import the supplied university SQL snapshot. Two independent worker processes prove a single committed correction for the same UUID and exact replay before revision rejection. A third independent connection changes a registration under the catalog-first lock and proves the reviewed write becomes stale without a correction receipt. An unknown direct FK remains a blocker. UTC snapshot instants correctly match live `TIMESTAMP` values displayed in a +03 session, and ordinary preview performs no locking reads.

Content hashes compare student rows, results and announcement timestamps, empty components, historical outcomes, credit evidence, old offering approvals and part approvals across correction. The later explicit continuation retains the prior approved row and adds only the newly covered offering; cumulative verification and repeated request succeed without duplicate approvals. This is a small synthetic correctness/concurrency fixture, **not a full-size 432-row apply rehearsal**.

## Inherited diagnostics and limits

`StudentRegistrationLifecycleContractTest::test_withdrawal_review_requires_actual_advisor_role_and_assigned_permission` expects literal `effectivePermissions()` in `RegistrationWithdrawalService`; the unchanged baseline uses `hasPermission()`. The exact failure was reproduced with exported baseline test/service/model files from the base commit. No permission behavior was changed to satisfy that stale assertion.

The attempted wider run could not load `SemesterRegistrationModificationsPhase5BehaviorTest`: its private `seed()` conflicts with the installed Laravel TestCase's public method. Requiring the exported baseline file reproduces the same fatal error. That class's behavioral tests did **not** run. The separate affected run above excludes it.

Pint reports existing broad formatting issues in `HistoricalExams/ExamEvidence.php` and `RegistrationService.php`; these also reproduce on exported baseline files. Their changes remain limited to the exact correction proof and reactivation guard rather than formatting unrelated code. Syntax checks pass for both.

No production connection, apply, approval, deployment or merge was performed. No browser, responsive visual or actual PDF acceptance was performed or inferred from tests. The private live review has not run. The 41 additionally coverable offerings and 343 remaining registrations are offline projections, to be rechecked against actual current receipts, contexts and revision.

## Private preview handoff

**Follow-up:** the operator's r2 run encountered a false-positive SQL guard rejection. Preserve the archive/output below as historical evidence, and use [the corrected r3 launcher](experimental-preview-read-guard-20261212.md). The target manifest is byte-for-byte unchanged; no r2 write or operation UUID was created.

The private `alrowad-empty-registration-review-20261212-r2.zip` is outside Git, 17,963 bytes, SHA-256:

```text
9325ad1727120159f6dcc6b189cf492e22e4c8b7bbc6f19899ffe6f52c02e868
```

Its target manifest file SHA-256 is `67b318dd460048f6172f7f66848565674fbef52ed70e47d58de1a02e751d56cc`; canonical content hash is `21af6dc8d429043d4710ff550997ea420c2c3400a7a4fcb833c273d7799f6d46`. These fingerprints do not authorize a write. It includes a read-only launcher and no mutation launcher, raw workbook, SQL dump, encryption key or operation UUID. Original sources and old artifacts remain untouched.

After deploying the reviewed code through the normal process and uploading the archive privately, the operator can run from `backend`:

```bash
(
set -euo pipefail
umask 077
ZIP="$HOME/alrowad-private/alrowad-empty-registration-review-20261212-r2.zip"
printf '%s  %s\n' \
  9325ad1727120159f6dcc6b189cf492e22e4c8b7bbc6f19899ffe6f52c02e868 \
  "$ZIP" | sha256sum -c -
unzip -n "$ZIP" -d "$HOME/alrowad-private"
bash "$HOME/alrowad-private/alrowad-empty-registration-review-20261212-r2/run-read-only-preview.sh" "$PWD"
)
```

Review that new output before following the **separate** correction and publication stages in the guide. Never automatically reuse revision `104225`, a former review hash, source-import UUID or previous publication UUID.
