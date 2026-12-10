# Approved shared-mark decisions: verification

Backend/CLI changes only, based on `develop` `d7a531235c574309db9530d49ee046338a3320d5`.
No production connection, real-data application, SQL execution from a supplied
snapshot, schema/permission/dependency/frontend change, merge or deployment.

## Executed checks

| Check | Actual evidence |
| --- | --- |
| Focused and inherited mark/lifecycle regressions | 140 tests, 2,051 assertions passed on PHP 8.4.14 / PHPUnit 12.5.30; SQLite in memory. Includes real commands with persisted source/authority/preflight/reviews, source ties, missing years (including enrollment-anchored term 5), holds, append, exact replay and unchanged artifacts. SQLite is not lock evidence. |
| Adjacent student-completion/source/catalogue regressions | 61 tests, 320 assertions passed. |
| Installed-schema MariaDB integration | 28 checks passed on **11.4.9-MariaDB**, PHP 8.4.14. Two independent command connections commit once/replay the same UUID. The term-5 enrollment-anchor case, actual I/historical packages, unknown-FK protection, metadata locks, NULL component evidence, source pass/fail exceptions, separate approval and PHP/SQL eligibility were exercised. |
| Legacy v2 MariaDB compatibility | 26 checks passed using the unchanged original review contract without an authority. Independent apply/replay, historical recording, source exceptions and separate approval/verification still work. |
| MariaDB append/concurrency | 16 checks passed: a first partial import, separately reviewed resolution, two independent append connections, one new result, unchanged prior outcome/receipt, latest-chain verification and separate full-roster approval. A real absent-plan subject used verified snapshot credits, including official GPA eligibility. 56.150 s; PHP peak 35,651,584 bytes. |
| MariaDB administrative freeze | 12 checks passed through independent real command processes. Status is resolved by code (synthetic ID 89), the same UUID commits once, academic rows/approvals remain unchanged, and an open registration without a result blocks freezing with explicit registration references. |
| Static contracts | Phase-1 result symbols; manual grade entry/preparation; Exam Affairs academic record; shared transcript export all passed. These are contract checks, not browser acceptance. |
| Composer | `validate --no-check-publish` and `check-platform-reqs` passed without installing dependencies. |
| PHP syntax / Bash / diff | Passed for changed files / the read-only launcher / `git diff --check`. |
| Pint | All changed files except the pre-existing compact `CompletionProjection.php` pass. That file has the same 17 fixer categories on the clean base; no broad formatting rewrite was made. |

The full-scale evidence below is separate from the SQLite and small MariaDB tests.

## Full-size test status

The initial development run prepared **14,189 synthetic observations**, 900
students, 16 subjects and two years. Preflight selected all synthetic contexts:
435.673 s, 124,997 queries, PHP peak 559,939,584 bytes. Reset and post-reset preview
completed; a deliberate interruption after 100 uncommitted actions rolled back
work, outcomes, credits, results, audit and the revision. The enclosing process
later stopped before a full completion report. Inspection found zero committed
work/results/credits/outcomes and its original post-reset revision 9094. This run
is **not** reported as a successful full-size import.

A fresh completed run used a separate synthetic database, persistent diagnostics
and `memory_limit=2048M`. It imported **all 14,189 results**, retained the 9,089
existing registrations and created **5,100 completed historical registrations**.
The 900 students span 16 subjects, 64 offering contexts, two years and both
semesters. The deliberate 100-action interruption rolled back everything; the
same persisted UUID, original review and revision then completed successfully.

| Full-scale measurement | Actual result |
| --- | --- |
| Complete service pipeline | 3,665.503 s (61 min 5.503 s), including the deliberate interruption and recovery. 1,629,549 queries across measured phases. |
| Import transaction | 2,337.937 s / 1,246,075 queries. |
| Source / reviewed JSON | 15,929,713 / 42,888,972 bytes. |
| PHP peak | **1,291,845,632 bytes = 1,232 MiB (1.203125 GiB)**; limit never exceeded 2 GiB. |
| Observed process peak working set | 1,074,356,224 bytes; wall time 3,691.925 s. |
| Import status / verify / exact replay | Passed; no duplicate result, work item, credit evidence, registration or audit. |
| Separate synthetic approval | All 64 offerings approved and verified, without invented component marks or announcement timestamps. |
| Actual large CLI recovery | The committed verification harness and all four commands (status, exact-original apply replay, approval-status, verify-approval) exited **0**. Replay reconstructed the persisted source/workbook and peaked at 467,664,896 bytes; it took 12.343 s (an earlier independent run took 24.671 s at the same peak). |
| Preserved content during actual CLI recovery | SHA-256 content fingerprints of **25 tables** matched before/after, including results, registrations, work/outcomes/credits, approvals, audit, course definitions, programme/plan tables and students. Final-code authority reconstruction also matched the original synthetic artifact. |
| Final diagnostic artifact volume | 112,524,779 bytes for the scale run plus 10,337,765 bytes for the committed CLI verification harness. These are final logical file sizes, not a measured temporary-disk high-water mark. |

The PowerShell controller did not retain the service process's exit code (its
record is `null`); no zero exit is claimed for that process. The service's complete
post-assertion report, empty stderr, persisted final counts and independent actual
CLI commands with recorded zero exits establish the verified workflow outcome.
The original controller report remains unchanged. Per-phase metrics and complete
synthetic content fingerprints are in the
[aggregate evidence](../evidence/shared-mark-approved-decisions-20261210.json).

This benchmark uses the legacy-plan context with actual installed I/historical
packages. It does not establish all production plan contexts, MariaDB 10.11
compatibility or production throughput. The separately tested enrollment-anchor,
historical-credit and administrative-hold branches are not inferred from the
fully resolvable scale data. Production readiness still requires a fresh live
review of the real held cases.

For reproduction, use the existing isolated harness at local port **33097** with
a fresh `codex_shared_catalogue_marks_*` database and an existing fresh private
`MARK_RESET_TEST_OUTPUT` directory. `import-run` exercises independent writers;
set `MARK_IMPORT_APPROVED_AUTHORITY=1` and `MARK_IMPORT_ANCHOR_TEST=1` for the
source-v3/term-5 case, or leave them disabled for legacy v2. Use separate fresh
databases/directories for `import-append-run` and `import-hold-run`.

`import-scale` with `MARK_IMPORT_APPROVED_AUTHORITY=1` and
`MARK_IMPORT_SCALE=14189` generates the full synthetic case. After it completes,
retain that database and set `MARK_IMPORT_SCALE_ORIGINAL` to its original output,
with a new `MARK_RESET_TEST_OUTPUT` directory; run `import-scale-check-cli`.
It reuses the saved UUID/review and verifies 25 content fingerprints without a
replacement operation. The harness is
`backend/tests/Support/experimental_marks_mariadb.php`; all actual-command
verification code is included in the PR. These are isolated test commands,
**never production recovery commands**. No real SQL/workbook is imported.

## Private source classification, not live write authorization

The immutable workbook/source were reconstructed and the supplied SQL was read
as text only, not imported into a database. A fresh authority/review was prepared
after correcting the enrollment-derived year of one term-5 observation to the
third study year. The original source and preliminary private artifacts were
preserved. Fifteen missing-year decisions are bound to their enrollment anchors
and immutable source evidence; no recorded source year was overwritten.

| Classification | Observations / contexts |
| --- | ---: |
| Original source observations | 14,189 |
| Selected whole-row contexts | 12,700 |
| Proposed new historical registrations (snapshot candidates) | 5,754 |
| Held observations | 325 |
| Administrative number pending | 10 |
| Individually excluded observations | 16 |
| Source-only absence/blank aggregate | 869 |
| Additional retained source attempts | 269 |

The observation categories sum to 14,189 (new registrations are a subset, not an
additional observation category). The 325 held observations include 207 unresolved
course decisions, 60 observations with an absent numbered student, 52 equivalence
observations, seven ambiguous registrations and one explicit academic hold. These
blocker counts overlap. A course decision may remain unresolved because the
canonical programme relationship is not proved; it is not evidence that the live
course was changed. Do not clear blockers or add memberships/registrations merely
to force readiness.

Actual snapshot-review PHP peak: **656,408,576 bytes**. This read-only count is
distinct from a live canonical preflight. Existing reset/recording/approval guards
may add blockers against the current database. The requested administrative
freeze is separate: source observations are excluded immediately, while an
ongoing-registration blocker must preserve the student's actual status/history.

## Limits

- MariaDB 10.11 was not available/executed; 11.4.9 does not establish 10.11 compatibility.
- No production readiness, backup verification, maintenance window or real mark
  reset/import/approval was performed.
- No browser, responsive layout, frontend build or PDF visual acceptance was
  performed for this backend-only increment.
- Private workbooks, SQL, student identifiers, authority/review artifacts and
  original decision ledgers remain outside Git. Only synthetic tests and aggregate
  verification evidence belong in the PR.

Operator commands and recovery rules:
[approved-decision operating guide](../shared-mark-approved-authority.md).
