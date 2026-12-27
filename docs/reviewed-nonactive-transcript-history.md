# Historical transcript results for students who are no longer active

## Scope

The reviewed source is a transcript for an existing, completed attempt in the student's enrolment year. The student's current status can be frozen, dismissed or deceased. It describes the record at review time. It does not establish a status on the exam date. This path cannot activate a student, create a registration, transfer a student, enter marks in a current offering or approve a result.

Only a private, separately authorized operator can call `SharedMarkImport::recordHistoricalTranscript` in the locked batch. The operator checks both the earlier read-only evidence study and a separate explicit decision. Existing transcript-total, equivalence and ordinary grade-entry paths retain their existing restrictions. There is no new HTTP or Artisan entry point, migration or permission.

## Evidence and safeguards

- The private operator binds the source files, exact selection, reviewed existing attempts, actor, previous import and approval receipts, revision and canonical row hashes. It reconstructs the study in preflight and again under catalog-first locks. A changed review stops the operation.
- The writer checks the dedicated start receipt, student number, programme, status, enrolment date, year boundaries, term, offering, course identity and credits. The closed offering must have a single active returned-for-correction approval. The attempt must still be unique and empty. Existing restrictions on incomplete, historical and supplementary work still apply.
- The transcript supplies the grades. The primary plan supplies credit evidence. Retain the selected row and the other referenced rows with their hashes. Require a unique highest numeric total for this attempt. Preserve the source label, including a conditional pass. For two reported parts their sum must match the total. A literal exam dash is allowed only with an explicit failing total equal to the numeric coursework value. It remains unknown in the transcript. A numeric zero remains zero.
- Results, existing registration outcome caches, credit evidence, history and receipts are committed together. No activity marks, maxima, announcement dates or student updates are generated. The operator checks student content and preserves previous academic evidence.
- The read path validates the stored evidence against the recorded context. A subsequent administrative change does not rewrite a historical result. The public summary exposes the reported components without private source data. The ordinary offering approval requirement still controls transcript and GPA visibility.

## Private operation

Keep the original review, both workbooks, authority, scope, operator and operation files outside the web root and Git. Run from the deployed backend. Verify the archive and backend checksums. Retain a recoverable backup before any authorized write.

1. Run `preflight` on the original evidence study. Check the revision, selected attempts, statuses, totals, missing exams and projected rosters. A successful read does not import anything.
2. After an explicit decision, use the batch-specific confirmation documented in the private package. The operator reserves a UUID exclusively before the transaction. An import ends pending approval. Use `check` to reconcile an uncertain response.
3. Run `publication-preview` after verification. Review the saved offering IDs, complete rosters and remaining gaps. Only a separate explicit approval with that exact token may publish complete offerings. Check the approval receipt using `check-approval`.
4. Stop on changed evidence, stale revisions, mismatched identities or a missing receipt. Keep the original UUID and all artifacts for investigation. Never reset marks, replace a reservation or silently retry a write.

## Verification

- PHP 8.4.14 ran 325 tests with 5,920 assertions across 14 affected suites. Seven static contracts passed for result symbols, academic records, transcript export and manual grade entry. PHP syntax, Composer validation and platform requirements passed.
- A disposable MariaDB 10.11.18 database used synthetic workbooks and a test-only operator copy with fixture pins, academic period, reduced diagnostic columns and roster counts. Its 60 results covered six students and 29 offerings. The fixture had 42 numeric pairs, 18 exam dashes and 15 explicitly zero totals. No official marks or GPA credits appeared before approval.
- The rehearsal added 60 results to 63 earlier results with no student, offering, registration status or component changes. A fault after four inserted outcomes and another after two approval updates each restored the prior digest of 11 tables. Same-intent replay returned the original receipt. Changed intent, stale review and a second launch were refused.
- Separate approval and verification covered 23 complete synthetic offerings with 93 registrations. The grade service returned 46 newly visible marks, 138 GPA credits and 57 passed credits. Four visible exam components remained unknown. Fourteen results stayed pending. These counts describe the synthetic fixture only.
- Private files, real operations and student records are excluded. The deployed backend, actual review reconstruction and live outcomes require separate operator verification.
