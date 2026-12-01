# Examination transcript calculation

## Approved scope

The reviewed examination-transcript workbook is the reference for weighted grade
points and the highest attempt for one subject. The user explicitly chose the
academic safeguards over literal replication of the macro's missing-to-zero,
code-only lookup, fixed row capacity and advisory-semester behavior.

Reference workbook SHA-256:
`8fbe45fa22280da854af08da8efe556dc7a6d9a33b3590e93b100696cd832f10`.
No workbook, source student record or private source path is included in Git.

## Current calculation

`TranscriptGpaPolicy` is the only PHP selector/weighted-average implementation for
current GradeService calculations. The existing official scale and outcome
evaluator remain authoritative. There is no legacy calculation flag, endpoint,
user option, schema-dependent arithmetic fallback or client-side GPA engine.

1. Use authorized, officially visible academic attempts. The latest offering
   approval must be approved. Returned, draft and pending outcomes do not become
   official through this change.
2. Resolve a subject by canonical course ID, never by display/source code. Use
   the attempt's applicable credits, preserving pinned plan and historical credit
   evidence. Missing credit evidence never creates a fictional three-hour course.
3. In the requested scope select the best eligible attempt by official points,
   retained final mark and then registration ID descending. The final tie-break
   matches report SQL and makes different historical credit references stable.
4. Divide the sum of points times applicable credits by included credits, rounded
   to two decimal places. An empty denominator is null, not zero.
5. Apply the same selection to a semester, an academic year, a running cumulative
   prefix and the final cumulative result. A later improvement does not move its
   mark into an earlier actual semester. Periods remain chronologically truthful.
6. Preserve official F/Z as zero-point attempts with their hours, even with no
   numeric mark or a retained high mark. Unresolved I, W and ordinary missing
   required marks remain excluded. All Incomplete settlements and historical
   outcome guards remain intact. No equivalence or numeric mark is fabricated.

One display row per course is returned within a transcript term. Other attempts
in that term are retained in the authorized `attempt_history` read field and in
the unchanged database. Attempts in different real terms remain in those terms.
This intentionally preserves academic history rather than reproducing the
workbook's relocation of a later mark to an advisory semester.

`total_passed_credit_hours`, passed/failed/deprived course counts and current
completed/failed-course summaries use the selected subjects. Historical attempted
hours and workload remain separate; retakes do not create earned credits twice.

## Consumers

| Consumer | Current source |
| --- | --- |
| Student/dean GPA and CGPA endpoints | GradeService and TranscriptGpaPolicy |
| Student GPA overview, annual totals and trend | Same policy in every period |
| Academic record and examination PDF payload | GradeService transcript and officialTermMetrics |
| Term workflow and generic term resource reads | Current officialTermMetrics, never stored GPA fallback |
| Progression's latest official term | Current officialTermMetrics even without the I schema |
| Registration and graduation eligibility | Existing GradeService official cumulative entry point |
| Requirement progress | Existing official best-attempt selector |
| Executive reports | Same official eligibility, SQL best-attempt ordering and shared weighted SQL expression |
| Ministry student terms, also reused by president reads | Current GradeService metrics; original term visibility restrictions remain |

Stored finalized term rows, prior progression/graduation decisions, their audit
events and published-result timestamps are not updated. A historical decision may
still quote its original decision-time evidence; it never chooses today's live
arithmetic. No new calculation version is presented as a user-selectable option.

## Developer-only previous implementation

`calculation-history/previous-policy.json` records the immutable Git base, source
hashes and pre-change examples. Reconstruct previous source with
`git show <base>:<path>` and verify SHA-256 from the manifest. These documentation
files are outside application autoload paths and never imported by the runtime.

Do not reintroduce the old all-row period sum or a finalized-snapshot fallback to
handle missing configuration. Correct configuration failures must remain visible.

## Validation and release

Only synthetic fixtures are used. No student-by-student private comparison is
generated in this increment, as requested. Focused HTTP/service tests cover same-
period repeats, chronological later improvements, canonical identities, official
outcomes, missing marks, empty results, stale term snapshots and read-only state.
The existing lifecycle, transcript/export, registration, progression, ministry
and executive-report regressions are rerun; actual results are recorded below.

No SQL, migration, permission grant, dependency or data import is required.
After review, deploy compatible backend code and refresh autoload/configuration
caches and long-running workers using the normal release process. Existing
frontend rendering consumes the updated API; there is no replacement visual
design. Do not bulk recalculate stored finalized terms or rewrite historical
decisions to activate this policy.

### Actual verification (2026-12-01)

Runtime: PHP 8.4.14, PHPUnit 12.5.30, Composer 2.8.12, Node 24.11.0,
Vite 8.0.16. Existing dependencies were reused; lockfiles are unchanged.

| PHPUnit class | Result |
| --- | --- |
| TranscriptGpaPolicyTest | 4 passed |
| TranscriptGpaUnificationTest | 7 passed / 605 assertions |
| ExamTranscriptExportTest | 6 passed |
| CourseResultSymbolsBehaviorTest | 40 passed |
| MinistryPortalTest | 15 passed |
| ExecutiveReportsPhase1BehaviorTest | 24 passed |
| SemesterRegistrationEligibilityPhase3GradeBoundaryTest | 3 passed |
| StudentTranscriptExportUnificationContractTest | 1 passed |
| MinistryPortalSqlContractTest | 4 passed |
| ApprovedHistoricalExamReconciliationTest | 135 passed / 5,081 assertions |
| ExamStudentAcademicRecordServiceTest | 2 passed |
| StudentSelfAcademicRecordAuthorizationTest | 3 passed |
| ExamStudentAcademicRecordAuthorizationTest | 3 passed |
| StudentAcademicProgressionContractTest | 13 passed, 2 inherited source-contract failures |

The two remaining progression source assertions expect `ProgramCourse::query()`
and `effectivePermissions()` strings that are already absent on clean base
`0bf30c1593aa115e5613879853a3ffcab48a7cf6`. Both failures were reproduced in
a separate unmodified worktree. Their unrelated plan/authorization code is not
changed. Snapshot-fallback contract assertions were deliberately updated to the
new current-read contract. A pre-existing expectation of four points for a mark
of 90 also failed on that base; it now correctly expects the approved 3.50 band.

All six standalone contracts passed: executive reports, semester-registration
eligibility, course-result symbols phases 1 and 2, Exam Board academic record,
and shared student transcript export. The affected Node suites passed 19 tests.
The frontend build passed with its existing large-chunk warning. Changed PHP
syntax, Composer strict validation/platform requirements and diff whitespace
checks passed.

The disposable MariaDB acceptance runner uses its own newly initialized data
directory, random credentials, loopback high port and a checked server/datadir
identity. The actual server is **11.4.9-MariaDB**, REPEATABLE-READ; no 10.11
compatibility claim is made. It exercises lifecycle calculations and independent
connection races in fallback and installed catalog paths, plus incompatible
schema rejection, starvation protection and immutable history. The added
`TRANSCRIPT_POLICY` assertions cover same-term best-attempt weighting, annual
parity, unique earned credits and retained failure history.

The final runner completed with `TRANSCRIPT_POLICY | PASS` and `OVERALL | PASS`,
including both catalog paths and a guarded shutdown of its disposable server.

No live application browser session, responsive visual acceptance or actual PDF
download/opening was performed. Node/source/PDF-payload tests do not establish
those acceptance results. No real student/catalog/result data was applied, and
no production service was contacted.
