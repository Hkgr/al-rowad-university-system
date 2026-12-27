# Reviewed historical supplementary totals

The ordinary transcript importer requires an internally consistent grade split. An empty coursework field and a different regular exam mark cannot establish the final result. This backend adds one internal, separately authorized path for a historical supplementary result on an existing registration. It creates no current supplementary exam, registration, component mark, approval or announcement.

## Evidence and visibility

- The primary workbook must record a regular sitting, a higher first supplementary sitting and a matching selected exam cache. Further sitting columns must be empty. The primary total is nonnumeric and the primary pass label is retained as source evidence.
- The second workbook must explicitly identify a supplementary result. Its ordinary exam must match the regular sitting and its numeric total must equal the first supplementary sitting. The reviewed transcript outcome governs the stored result, including a failure where the primary label says pass. A dash in both coursework fields remains unknown. No subtraction, inferred attendance, activity, maximum or exam date is used.
- Both sources and the selected plan row must agree on identity and credits. The source rows must agree on student number, academic year and ordinal term. The review binds these to the exact student, programme, course, offering, registration, year and semester. Use the original typed cells, row hashes, source hashes and reviewed decision.
- The writer requires the authorized actor and a matching start receipt inside the locked transaction. It rejects ambiguous, non-active, completed, protected, already populated or changed targets. The offering must be closed and returned for correction. The existing incomplete, historical and supplementary guards still run.
- The stored evidence uses `shared-supplementary-transcript.v1`. The public assessment summary keeps the ordinary exam mark and null coursework. The result carries the supplementary final total. Existing approval, GPA and repeat rules apply. This exception does not open the ordinary aggregate path.

## Operation and recovery

Keep the operator, workbooks, previous studies, reviews and operation files together outside Git and the web root. No database migration or permission change is required. After a separately authorized backend release, use the matching private operator from the backend directory.

1. Run `bash "$P/run.sh" preflight` with `P` pointing at the private operator. Check the original file hashes, review hash, current revision, selected attempts, outcomes and remaining gaps. This stage does not create an operation ID. A successful feasibility review alone cannot authorize an import.
2. Only after explicit authorization, use the operator's guarded import stage. It persists a unique operation file before the transaction, locks the catalogue and affected rows, reconstructs the review and records only the reviewed results. Check for a saved receipt and independent verification. A pending result is still hidden from the official transcript.
3. Run `bash "$P/run.sh" publication-preview` after verification. Review the complete roster and the latest revision. Any remaining gap keeps the entire affected offering pending. Only an independently confirmed publication review token permits approval. Approval must preserve marks, student status and announcement dates.
4. After an interrupted response use only `bash "$P/run.sh" check` for import or `bash "$P/run.sh" check-approval` for approval. Retain all artifacts, including the original operation file. If the receipt is absent or mismatched, stop and investigate. Never remove the reservation, issue a replacement UUID, edit a digest or force a revision.

## Regression coverage

Run `php vendor/bin/phpunit tests/Feature/SharedMarkSupplementTest.php --filter reviewed_supplementary_total` in the isolated backend test environment. The synthetic cases exercise the canonical writer and receipt guards, stale identities and statuses, inconsistent source evidence, append-only outcome reads, approval visibility, credits and GPA. The private operator is deliberately separate from the repository.
