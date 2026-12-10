# Shared sports source-plan assignment — verification, 2026-12-10

Base: `19dcbb27ee1e75b6dbd77d8ae67a383db36b947b` (`origin/develop` when work began). Machine-readable aggregate evidence is in [the verification report](../evidence/shared-sports-source-plan-20261210.json). No identifying student data, raw workbook, SQL dump, connection configuration or encryption key is included.

## Verified academic source and incident

The immutable approved shared workbook (`921fbce7dc423cf66706bc261885f9082308b62a5d845fc15ae30559e38a613b`) was read with PhpSpreadsheet, without running macros or editing it. `الخطة_الدرسية!A220:G273` has 54 sports rows totaling 140 credits. `G270` gives the graduation project two credits. The existing qualified identity projection resolves all 51 named subjects without blockers; three other rows are choice budgets, not subjects. Nine additional approved real elective alternatives remain available, for 60 memberships in total.

The six budgets are 12/4 university, 62/6 college and 50/6 department (mandatory/elective), totaling 140. This is a new explicit source-plan profile. The earlier 141-credit manifest, prior source bundles, decisions, reviews, receipts and old academic references are not rewritten.

The supplied SQL snapshot (`448cf074bdae3cecfa6b2324ed613008e2fad46373e9382f60ebd83ba6f5aa0b`) was parsed as data only, never executed/imported. It independently confirms group 148 requires 51 against a 50-credit pool, and that both installed course-update guards exactly match the known audited source-credit profile. The old placement verifier expected their previous hashes. Its remaining structural checks are retained; only the two exact expected hashes change after verifying the complete known protection contract.

The operator's live R3 report showed PHP 8.4.28/MariaDB 10.11.19, revision 6783, fifty students, 221 historical settled registrations, no student-specific blockers, invalid target requirements and the placement-schema block. This was read-only evidence of the old head; it is **not** a new-code live readiness or application result.

## Behavioral checks

- Affected suite: **167 tests, 14,931 assertions**, no errors/failures, 406.387 seconds, PHPUnit-reported memory 90 MiB. Includes original academic plan/catalog completion and shared catalog/mark import regressions.
- Final focused rerun after the source/template metadata guards: **9 tests, 110 assertions**, no errors/failures, 26.495 seconds (JUnit), PHPUnit-reported memory 62 MiB. These runs overlap; they are not 176 distinct tests.
- Covered source arithmetic/new-vs-old manifests; read-only preview; closed officially settled `registered` attempts; open offerings and pending work; scope and assignment permission denial; number changes without name matching; publication/assignment/history/GPA preservation; failure rollback; exact replay and UUID mismatch; and actual CLI consumption of persisted cohort/review artifacts, explicit confirmation and byte-identical persisted replay output.
- The SQLite history fixture includes closed selected-student results, announcement times, a zero-valued component and part approval. SQLite verifies application behavior, not MariaDB locking/schema compatibility.

## Real isolated MariaDB checks

Actual server: **11.4.9-MariaDB**, PHP **8.4.14**. The complete checked-in `tests/mariadb/shared-sports-plan.ps1` driver ran on a fresh marker-verified local instance using installed binaries, including the final source/template metadata guards. All **18 checks passed**. Runtime phase: **31.095 seconds**, PHP peak **46,137,344 bytes (44 MiB)**. The owned instance was shut down using its isolation guard.

The test reproduced the old verifier's false negative after installing the real known source-credit protections, then verified the corrected reader. No-op triggers and permissive replacement functions remained rejected. The synthetic incident was prepared using canonical publication and real durable connection-bound credit permits; no guard/check was disabled to create a successful write.

An independent connection committed pending registration work: the old reviewed write was rejected and a refreshed preview remained blocked. After explicitly closing that test request, two independent executions with the same UUID produced one exact result, one new approved plan and fifty assignments. Old versions 15/16, existing official result content, components, approvals and other protected history remained intact. The actual CLI `status` and `verify` passed; replay with the original review/revision returned the original result, and a changed cohort under the same UUID was rejected.

MariaDB fixture limit: the fifty selected synthetic students had no registrations; an unrelated student's official result/components/approval history was retained and checked. Closed selected registrations/GPA/announcement preservation were tested separately in SQLite. No private SQL snapshot was imported.

## Private preview launcher

The new R4 launcher was executed on the synthetic MariaDB post-assignment state, where it correctly returned a blocked fresh read because the prior source/default context had already changed. Its SQL guard permitted the exact new credit-profile metadata query and no writes/locking reads. Full database content hashes before/after were identical. Runtime: 10.875 seconds; PHP peak 39,845,888 bytes (38 MiB). Only the private synthetic cohort hash replaced the real private hash for this test; the issued reader/guard logic was unchanged.

The real private R3 cohort bytes are preserved in R4. Earlier packages and live outputs are unchanged. This launcher test is not a real-student eligibility result.

## Other checks and limits

- PHP syntax passed for all eight changed PHP files. Composer validation and installed non-dev platform checks passed. No dependencies were installed or dependency files changed.
- Six static contracts passed: academic program management, approved catalog completion, scientific workspace, scientific course management, course-result symbols phase 1 and transcript export unification. These are source/pure checks, not browser or concurrency proof.
- Pint passed for seven changed/new PHP files. `AcademicPlanWorkflow.php` remains noncompliant in both the clean base and current head; the compact legacy file was not broadly reformatted. The current report also lists the overlapping `unary_operator_spaces` fixer category. Do not describe all changed-file lint as passing.
- PowerShell/Bash helper syntax, private package integrity and `git diff --check` passed.
- New-code execution on MariaDB 10.11.19 was not performed. The 11.4.9 run does not establish 10.11 compatibility.
- No production connection/application, real student assignment, real mark change, offering approval, migration, SQL file, permission grant, deployment or merge occurred.
- No frontend/browser/responsive/PDF work was required or performed for this backend increment.

## Operational boundary

Use the [operating guide](../shared-sports-source-plan-assignment.md). First generate a **new live read-only source-plan preview** after code availability. Review its actual blockers/hash/revision. Explicit application must use that exact reviewed cohort and a fresh persisted UUID, followed by `status`/`verify` before any mark reset. Assignment changes the catalog revision; all subsequent hold/reset/import reviews must be fresh. Do not reuse revision 6783 or treat this PR as a completed production assignment.
