# Approved source-qualified subject bindings

This opt-in preparation revision records the 11 December 2026 academic decisions
for the approved database-2 source. It does not create subjects, curriculum
memberships, registrations, grades, approvals or operation UUIDs. The ordinary
recording, assignment, scope, revision and historical-outcome guards remain in
force. Do not clear the 12,700 imported results again.

## Academic decisions and preparation contract

The private `shared-mark-operator-decisions.v2` format extends the original
decisions with `course_bindings` and `source_holds`, both objects keyed by exact
source worksheet row. Original v1 decisions/authorities/reviews and receipts
keep their meaning. New fields under the old decision contract are rejected.
The compiled authority uses `shared-mark-approved-authority.v2` and declares
the explicit `shared-mark-course-bindings.2026-12-11.v1` binding profile. Older
code rejects this new contract rather than ignoring its additional checks;
downgrading the authority contract is also rejected by new code.

Each binding contains the exact `source_reference` and `source_row_hash`, the
number-resolved `student_id` and `academic_program_id`, and `program_context`
with the program, department and college IDs. No student name is an identity
key. `REUSE_ORIGIN` includes the complete typed `SharedMarkAuthority::course`
fingerprint and **every reviewed** department, membership and requirement-group
reference returned by `SharedMarkCourseBindings::contexts`. Canonical hashes
make associative key order irrelevant; missing/changed references still block.
Additional references do not invalidate otherwise intact approvals.

Approved existing subjects use their explicitly reviewed snapshot credits;
source codes/names, cells, hashes and attempts remain intact. This is not a
global substitution of codes or a fuzzy subject merge. Wrong subjects, changed
credits/activity, student/program changes and changed source evidence cannot
fall through into another automatic match.

`PENDING_ORIGIN` records an approved name/code/credit descriptor without a
fabricated ID. The five public-relations observations remain blocked until the
new origin is created through a separately reviewed canonical catalog operation
and a **new authority** binds its real identity. A newly appearing matching code
requires fresh identity review; it is never automatically adopted. Its approved
three credits are an explicit academic exception based on the mark rows, not a
general permission to take credits from marks or invent contact hours.

The Law student's accounting observation and the prior Physics observation
stay under explicit source holds. The existing equivalence, missing-number,
ambiguous-registration, source-absence and protected-outcome rules are unchanged.

## Private reconstruction and read-only review

Keep identifying files outside Git/web roots. Use fresh filenames and the
existing `transcript-replacement:prepare-mark-authority` command with the new
decisions and verified source/snapshot hashes. SQL is parsed as data only.
Do not edit the existing v3 source, old authority, old reviews or receipts.

After code availability has been handled separately:

```sh
bash tools/preview-approved-subject-append.sh "$PWD" \
  "$PRIVATE/approved-subject-authority-v2.json" "$AUTHORITY_SHA256" \
  91aa4897-fcb4-451b-8073-c4f1b501bc72 1
```

This creates a fresh private **append preview only**. It does not call reset,
apply, approval, origin creation or deployment. The real parent must still
verify, with its original receipts and source. No revision is hardcoded; the
fresh live review provides its actual revision/hash and blockers. Do not reuse
102363 automatically, create a replacement parent UUID, or infer write readiness
from the offline report.

Only after reviewing that live result may the existing explicit append apply
use a newly persisted operation UUID and that exact reviewed hash/revision.
Status/verify and uncertain-result handling remain the existing workflow.
Finish intended append work before publication; changing approval fingerprints
can make the original parent ineligible for later append.

## Actual offline result and unresolved work

Against the supplied 11 December snapshot, read as data only:

- 204 approved observation bindings: 199 existing origins and five observations
  of the approved but uncreated public-relations origin. Two explicit holds.
- 197 additional identity contexts; two source observations become retained
  attempts within these contexts under the unchanged highest-whole-row rule.
- All 12,700 previous imported semantic bindings remain identical. No old
  context would require correction because of these new decisions.
- 180 additional contexts pass the offline structural relationship check.
  This includes valid legacy/null-version memberships.
- 17 still lack the canonical student's recording relationship: research in
  Surveying/Drawing (10), university life in Environment (3), and historical
  transportation in Civil (4). Identity approval alone cannot manufacture this
  evidence, amend pinned plans, add graduation requirements, or bypass the guard.
- The five public-relations observations require origin creation plus a valid
  recording relationship. Existing missing students/equivalences/ambiguous
  registrations and explicit holds remain blocked.

These are offline projections, **not an executed live review or application**.
They do not prove the final live candidate count or authorize all 204 rows.
The operating package therefore exposes remaining blockers rather than claiming
that every academic approval is already writable.
