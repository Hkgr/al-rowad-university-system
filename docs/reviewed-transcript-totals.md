# Reviewed transcript totals

A separately reviewed transcript row can supply an exact numeric total and an explicit pass/fail outcome even when the workbook has no complete breakdown. The existing complete-outcome supplement still requires both parts and their sum. Ordinary entry, calculation and approval rules remain in force.

## Evidence and visibility

* The private operator must verify the original workbook, the primary row without a numeric total, the plan references, the exact approved selection, the prior import and approval receipts, and an unchanged live review. Keep those files and all student data outside version control.
* The internal writer requires an authorized actor in a transaction and a start receipt binding the operation, review, selection, workbook and exact intent for the registration. The caller must take the catalog lock, compare the expected revision, lock the reviewed context and revalidate the proposal before writing.
* Only an existing empty registered or completed attempt for an active student on a closed offering returned for correction qualifies. The existing historical, Incomplete and supplementary protections still apply. The writer records the result, registration outcome, historical evidence, credit evidence and audit together.
* `shared-secondary-transcript-total.v1` requires a numeric L in the range 0–100 and an explicit outcome in M. At least one of J and K must be absent (null, empty text or a dash). A supplied numeric part must equal L. Never infer L from a missing mark or infer the outcome from a threshold. Preserve explicit zeroes.
* Read the nullable parts via the shared historical summary. The existing non-null coursework cache can contain a compatibility value of 0.00 when the evidence records no coursework. That value alone cannot establish an observed mark. The writer creates no individual component marks. PHP validates the source and snapshot, and the SQL eligibility predicate recognizes the new evidence separately.
* Deploy the backend to all readers and writers before using the private operator. There is no schema change, new route or permission. Avoid reverting the reader while stored results depend on this contract.

## Operator sequence

1. Preserve a verified backup and the existing private preview, source material and receipts. Check the deployed code and run the read-only preflight. Stop on any difference.
2. Run the separately authorized import once. Verify the saved result and retained evidence. This step does not approve any offering.
3. Preview publication separately. Confirm all registrations for each target, prior approvals and the remaining uncovered registrations. Approval requires its own current reviewed token and operation ID. It must leave the results and announcement times unchanged.
4. After an uncertain response, keep the same files and operation ID. Use the read-only check for the attempted step. Investigate missing receipts or evidence drift before any further action. Never recreate the operation file or automatically retry.

## Local verification

The focused PHPUnit run covered the shared mark supplement, import, authority and projection suites (75 tests, 1,085 assertions on PHP 8.4.14). The new fixtures exercise missing parts, numeric zeroes, source tampering, mismatched receipts, intact components and approval rows, and PHP/SQL reads.

A separate private operator rehearsal used isolated MariaDB 10.11.18 and synthetic data. Eight imports increased the synthetic result count from 50 to 58 without creating registrations, component marks or approvals. A separate review covered 30 registrations across eight offerings. The approved offering count went from 4 to 12, and the independent post-approval check passed. The rehearsal also exercised transaction rollback, stale reviews and duplicate requests. These runs do not establish production readiness for any particular live review.
