# Read-only preview guard correction — 12 December 2026

Base: `0f8160470bac1191fca9fdd3bdf7c0d084aa6c30` (`origin/develop`, merged PR #210).

## Root cause

The operator's r2 run stopped after 639 successful queries, 24.154 seconds, at PHP peak 406,265,856 bytes. It reported no academic writes and no operation UUID. Runtime was PHP 8.4.28 / MariaDB 10.11.19. No review or successful correction was inferred from that failure.

The launcher searched for write keywords anywhere outside simple quoted strings. Both real `HistoricalExamSchema::issuesSql(true)` and `IncompleteSchemaContract::issuesSql(true)` use the read-only scalar function `REPLACE(a.CHECK_CLAUSE, CHAR(96), '')` to normalize CHECK definitions inside a SELECT/CTE. The r2 regex incorrectly treated the function token as a `REPLACE INTO` statement. This was a defect in the private launcher's guard, not authority to disable read protection or repair academic evidence.

## Correction

`backend/tools/experimental-registration-preview/ReadOnlySqlGuard.php` is the canonical standalone guard. The private r3 package includes an identical copy and loads it explicitly, so the operator does not need another application deployment beyond PR #210 to run the corrected preview.

- Permit the verified scalar `REPLACE(...)` expression; actual REPLACE statements and CTE writes remain rejected.
- Distinguish read-only `SHOW CREATE` introspection from CREATE execution.
- Exclude quoted literals/identifiers from keyword classification and fail closed on ambiguous escaping or unterminated quoting.
- Continue rejecting DML, DDL, SET/CALL, multi-statements, comments/executable comments, SELECT INTO, locking reads and advisory lock mutation.
- Report only a rejection rule and SQL SHA-256, never full SQL, bindings, student data or private provenance.

This fixed-purpose helper is not a general untrusted-SQL execution API. The launcher continues calling only the existing authenticated `preview` command, with the original source/authority/manifest hashes and a fresh output directory. Apply, approval, status, verify, authorization, catalog fences, UUIDs and academic semantics are unchanged.

## Actual verification

- 31 guard tests / 80 assertions passed. They reproduce the old false-positive against **both actual schema-read SQL builders** and cover REPLACE statements, CTE writes, locking reads, SHOW CREATE, literals, identifiers, executable comments, exports, session changes and ambiguous SQL.
- Focused correction/guard/timestamp suite: **45 passed, 163 assertions**, 11.879 seconds.
- Fresh isolated **10.11.18-MariaDB**, PHP **8.4.14**: **27 checks passed**, 47.018 seconds, parent PHP peak **48,234,496 bytes**. The fixture runs the real persisted-artifact CLI preview with the old guard first (controlled REPLACE rejection, no receipt), then with the exact canonical r3 guard (successful complete review, no locking reads or writes). It continues the prior synthetic independent-connection correction/replay/concurrency and separate approval/preservation checks.
- PHP syntax and Pint passed on the three changed/new PHP files. Composer validate/platform checks, applicable static contracts and `git diff --check` passed. No dependency installation/update.
- The package PHP/Bash launchers and archive checksums were checked; the packaged guard exactly matches the tested repository file. The target manifest and original preparation report exactly match r2.

No production connection, apply, deployment or merge was performed by the developer. The real r3 live preview has not run. The synthetic fixture is not a full-size 432-row application rehearsal and does not establish live readiness. Previous PR #210 broader tests and inherited diagnostics remain recorded separately; they are not represented as newly rerun here.

## Operator commands

Upload `alrowad-empty-registration-review-20261212-r3.zip` privately. Its size is **20,964 bytes**, SHA-256:

```text
4c4bde77b5afc82c382e6e9ed207ddafeecaa20e2218f61de7b1ae563f954111
```

The target SHA-256 remains `67b318dd460048f6172f7f66848565674fbef52ed70e47d58de1a02e751d56cc`. The tested guard file SHA-256 is `00aacd1990fa53dbdbaab2a6111ee2502fc4dff7543cf2bfe2d719ac014de3d5`. Do not edit or overwrite the r2 archive, failed directory or original source artifacts.

From the deployed `backend` directory:

```bash
(
set -euo pipefail
umask 077
test -f artisan
ZIP="$HOME/alrowad-private/alrowad-empty-registration-review-20261212-r3.zip"
printf '%s  %s\n' \
  4c4bde77b5afc82c382e6e9ed207ddafeecaa20e2218f61de7b1ae563f954111 \
  "$ZIP" | sha256sum -c -
unzip -n "$ZIP" -d "$HOME/alrowad-private"
bash "$HOME/alrowad-private/alrowad-empty-registration-review-20261212-r3/run-read-only-preview.sh" "$PWD"
)
```

Send the new JSON summary and read-only metrics. Review their actual blockers/hash/revision before following the separate correction and publication stages in the [operating guide](../experimental-registration-reconciliation.md). No UUID or apply is included in this launcher. Do not reuse revision 104225 automatically.
