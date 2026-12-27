# Reviewed cross-programme registration pairs

A completed registration and a second empty registration for the same student, course and calendar term can coexist in different programmes. Dropping the duplicate preserves its row. Ordinary import must continue to flag the ambiguity, including after correction.

## Scope of the internal operator

A separately controlled operator supplies an immutable pair study, original primary source bundle, approved source authority and matching workbook. Keep these, all live reviews and UUID files outside the checkout and public paths. No new HTTP route, permission or general-purpose ambiguity override is provided.

1. Run the private operator's `preflight` from the backend. It verifies the last approval and import receipts and exact previously uncovered IDs. The read uses the current catalogue revision, checks the active root operator and manual recording scope, and leaves the database unchanged. Preserve its new private review and token.
2. Review every pair and proposed source mark. Confirm a unique active student by number, current fixed plan assignment, identical membership, course and real period, a completed home attempt and an empty registered attempt in the other programme. Both offerings must be closed and returned for correction. Current enrolment, another attempt in that period, a protected reference, a populated component (including zero), a changed roster or a source conflict stops the batch.
3. Before any separately authorised write, take a recoverable database backup and preserve the private files. The explicit decision and the fresh review token are both required. The operator reserves one UUID before the transaction. Replay with a changed payload fails. Preserve the same files on interruption and use `check` to read the saved operation. Investigate missing receipts or changed revisions before taking further action. Never delete reservations or change the expected revision to retry.
4. Only after a verified import, run `publication-preview`. Review the complete rosters and outstanding gaps. Publication requires its own review token and separate operation. Use `check-approval` to verify the resulting cumulative approval, linked import and row evidence. An import alone creates zero approvals and no announcement dates.

## Implementation and evidence

The scoped projection removes only the reviewed foreign duplicate IDs from a local copy of the input to the existing approved-source projection. It still requires one selected complete primary attempt with the original row hash, matching coursework and regular examination total, outcome and source-plan credits. The ordinary projection is unchanged.

The writer acquires the catalogue lock first, locks the target context and rebuilds the review. The drop events, before and after registration evidence, source outcomes, credits, and receipts commit together. The original component rows and both registrations remain. The import receipt records the paired IDs alongside the cumulative results. Its held-observation count is inherited source history. Use the current publication review to measure uncovered registrations.

## Isolated regression

Use the repository's `backend/tests/mariadb/start-catalog.ps1` on a free high port and a fresh output directory. Set `SCIENTIFIC_MARIADB_CONFIG` to the generated connection file and populate `MARK_RESET_TEST_PORT` and `MARK_RESET_TEST_PASSWORD` from that disposable instance. Use a new `MARK_RESET_TEST_DATABASE` with prefix `codex_shared_catalogue_marks_` and set `MARK_RESET_TEST_OUTPUT` to the empty private directory. Run from the backend.

```sh
php -d memory_limit=1536M tests/Support/experimental_marks_mariadb.php import-pairs-run
```

The test uses synthetic workbooks and a new database. It exercises persisted reviews, a third attempt, active enrolment, a changed assignment, a conflicting term, a marked duplicate, unauthorised review, modified content, concurrent lock probes on an independent connection, rollback after the first outcome, replay, post-write evidence drift and unchanged ordinary ambiguity. It checks seven results and 18 credit hours across fourteen retained registrations. A live student transcript or offering release requires separate verification by the authorised operator.
