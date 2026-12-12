# Approved whole-attempt supplement: executed verification

Base: `d69c89f19de6a904aac1923ab345211aa9140e80` (`origin/develop` when the isolated worktree was created). Date: 2026-12-12. Runtime: PHP **8.4.14**. The isolated server returned **10.11.18-MariaDB** from `SELECT VERSION()`.

## Executed checks

| Check | Actual result |
| --- | --- |
| Affected import, source, authority, projection and supplement PHPUnit regressions | 87 tests, 1,774 assertions; no errors, failures or skips |
| New supplement subset within that run | 9 tests, 509 assertions |
| Transcript export/unification and GPA contracts | 8 tests, 606 assertions; no errors, failures or skips |
| Installed-protection MariaDB scenario | 21 checks passed; 28 new results, 12 students, 21 offerings; one inherited result, 29 cumulative results |
| MariaDB scenario timing / parent PHP peak | 225.983 seconds / 39,845,888 bytes (38 MiB) |
| Final real private source reconstruction, without database access | 28 selected attempts and 27 number-bound identities; 18.311 seconds / 400,556,032 bytes (382 MiB) |
| PHP syntax and Laravel Pint | All 11 changed PHP files passed |
| Composer | `validate --strict --no-check-publish` and `check-platform-reqs --lock` passed; no dependency installation or lock-file changes |
| Launcher and diff | Bash syntax, all 14 packaged files' hashes, ZIP content/CRC verification and `git diff --check` passed |

The source reconstruction retained the exact semantic hash `2d80b12ee10b301d4ab4c289b1fcb1cf3285e580c6680e2191e7add19b65205d`. Both workbooks were read as cached OOXML data, without executing macros or recalculating formulas. The 27 identity checks correspond to the previously reviewed 83 registrations; they do not authorize result creation for those registrations.

The MariaDB scenario uses fresh synthetic databases with the existing installed catalog, lifecycle and evidence protections. Independent connections exercise a competing catalog revision and two simultaneous requests with the same UUID. An exception injected after an actual outcome insertion proves rollback of results, credits, receipts and the catalog epoch. Exact replay, cumulative status/verify, actual remainder reads and the packaged PHP launcher are exercised. Existing results, student identities, approvals and history remain unchanged, and no offering is approved automatically.

The launcher is tested with its actual read-only SQL guard. Preview produces no UUID; a second apply cannot replace an already persisted UUID. Recovery reads and explicit exact replay produce no duplicate results or history. PHPUnit also checks changed UUID content, missing/changed source values, number identity conflicts, ambiguous registrations, unauthorized actors and existing outcome protection. The old full-publication entry point rejects the supplemental receipt rather than republishing inherited offerings.

Reproduce the isolated MariaDB check with a fresh guarded database name and an existing empty private output directory:

```bash
MARK_RESET_TEST_PORT=<isolated-high-port> \
MARK_RESET_TEST_PASSWORD=<private-local-password> \
MARK_RESET_TEST_DATABASE=codex_shared_catalogue_marks_<fresh_name> \
MARK_RESET_TEST_OUTPUT=<fresh_private_directory> \
php -d memory_limit=1024M tests/Support/experimental_marks_mariadb.php import-supplement-run
```

The harness refuses an existing database or an unapproved database-name prefix. No university SQL snapshot is imported. The sanitized machine-readable results are in [the evidence file](../evidence/approved-whole-attempt-supplement-20261212.json).

## Private operator artifact

`alrowad-approved-whole-supplement-20261212-r1.zip` contains the immutable source inputs, prepared supplement, checksums, launcher and Arabic operating instructions. It is intentionally outside Git because it contains student data. Its SHA-256 is:

```text
fd397f065db81a1fc6b7a7fd125b5d09e2fd65cd2bc4315e263f99939e6ae027
```

Use the [operating guide](../approved-whole-attempt-supplement.md). Upload the private artifact outside the web tree, deploy the reviewed code through the normal procedure, then run a fresh preview. No old revision is supplied as application authority. Application persists a new UUID once for this new supplemental intent; all recovery/replay uses that same saved UUID and reviewed revision.

## Limits

No production connection, university live preview, real-data application, offering approval, deployment or merge was performed. The synthetic scenario contains one inherited result; its memory/timing figures do not establish full real-import scale performance. Source preparation memory is measured separately and is not a live-write measurement. Current university readiness, revision and remaining counts must come from the fresh authorized server preview and post-application reads. The old private bundles, reviews, receipts and source files were not edited.

This is backend-only. No browser, responsive visual check or PDF download/opening was performed or claimed. The complete unrelated test suite was not run; all named affected checks passed, with no inherited failures in those checks. Offering approval remains a separately reviewed next step.
