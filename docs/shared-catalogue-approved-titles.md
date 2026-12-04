# Approved catalogue spelling corrections

The operator reported a successful, **unapplied** live preview at revision 6753:
17 proposed changes, content hash
`1ba21c85b63a585984be818ed2a96c60cc111f153aa4d72075a99d6023422221`.
Reviewing the displayed before/after values revealed three source spelling
errors. The user explicitly approved these titles:

| Existing code / ID | Approved title | Source plan row |
| --- | --- | --- |
| CE314 / 864 | منشآت بيتون مسلح (1) | 141 |
| CE411 / 872 | هندسة الأساسات (1) | 152 |
| CE421 / 875 | هندسة الأساسات (2) | 159 |

## Scope and artifact preservation

`shared-plan-approved-titles.2026-12-04.v1` is a separate approval profile. It is
bound to the exact original workbook SHA-256, worksheet, row and cell hash,
existing course ID/code, known title variants, active state and three credits.
Changed source facts, missing/wrong identities, unexpected credits/activity or
an unrecognized target title remain blockers. This is not a global spelling
normalizer or an origin-creation exception.

The original XLSM, source-v3 bundle, all source names/hashes, and review 6753
remain unchanged. Identity resolution profile v4 and its installed credit permit
are unchanged. The new title approval is explicit in the proposal/review and
audit/result, rather than silently changing the meaning of raw source facts.
No additional SQL, migrations, permissions, dependencies or frontend changes.

Title overrides occur **after** ordinary qualified identity resolution. Hours,
codes, IDs, contacts, prerequisites, ownership, memberships, budgets, assignments,
marks, approvals and history retain their existing handling. Other proposed
changes are unchanged. Correct titles are no-ops, so they do not create academic
changes or cause unnecessary course writes. The receipt still records the
approval evidence separately from its actual change list.

An old **unexecuted** review is rejected by the existing locked recomputation
(`shared_catalogue_review_changed`, or stale revision when appropriate). Never
edit the old JSON/hash or substitute a new revision. A matching **completed**
old receipt still replays before the current revision comparison, and status /
verification retain their existing behavior. No writer/retry/authorization or
SQL protection is bypassed.

## Fresh live preview after the code update

The R1 payload remains usable; do not regenerate or edit its source bundle or
checksums. Its source file SHA-256 remains
`4dacbc901b670137fe589334953516d470aabb56d70f43c6842d6645c9d551ec`.
The new read-only launcher requires the approved-title implementation before
using the existing private package. It does not update/deploy code or apply data.

From the application's existing `backend` directory, **after** a separately
authorized code update:

```bash
bash tools/preview-approved-catalogue-titles.sh "$PWD"
```

It uses `$HOME/alrowad-private/alrowad-catalogue-preview-20261204-r1` by default
and chooses the existing compatible Plesk/system PHP CLI. An alternative private
R1 directory can be passed as the second argument. Every run creates a fresh
output directory through the unchanged R1 launcher. The console now includes
`title_decisions_profile` and `approved_title_rows` (three for this source).

Keep the old `review-20261204-165147-c8f73390519a/review.json` as historical
evidence. Obtain and inspect the new live review's actual blockers, revision and
content hash before a future explicit apply with a newly persisted UUID. There
is no automatic apply, review replacement, UUID generation or revision override.
If an old operation actually completed, use its existing status/receipt first.

The offline snapshot is expected to go from 17 to **15 actual changes**, because
CE411 and CE421 already have their approved titles: seven credit corrections,
seven actual title corrections, and one independent historical origin. This
count is not a hardcoded readiness requirement; a fresh live preview establishes
the actual current state. Catalogue correction still does not reset/import marks
or publish/assign replacement curricula.

## Executed verification

- PHP **8.4.14**. Focused source/identity/title/projection/service/protection
  suite: **48 passed, 373 assertions**. Includes exact source/target binding,
  changed/missing evidence rejection, correct-title no-ops, before/after audit,
  unchanged marks/contacts/credits, serialized artifacts, rejection of an old
  unexecuted review, and replay/status/verify of a completed legacy receipt.
- Isolated **11.4.9-MariaDB** (actual `SELECT VERSION()`): **33 checks passed**,
  **11.082 seconds**, **35,651,584-byte PHP peak**. The unchanged protection
  package installed/reapplied/verified, unknown definitions and ordinary writes
  remained blocked, old review rejection created no receipt, injected failure
  rolled back, independent registration/UUID races remained protected, and the
  approved titles/audit/no-ops/replay/verify succeeded. Synthetic fixtures only;
  full university SQL was not imported. MariaDB 10.11 was not executed.
- Full immutable source plus the existing **data-only** snapshot projection:
  **0 blocked rows, 15 actual changes** (7 credit, 7 text, 1 origin), versus 17
  previously. All **659 other intents** and all **14 unrelated changes** matched
  the old projection content exactly. Of the three approved rows, only proposed
  titles/actions/approval evidence changed; IDs/codes/hours/contacts/prerequisites
  and original evidence did not. The original source, workbook and old snapshot
  projection fingerprints remained unchanged. PHP peak **220,200,960 bytes**;
  **17.085 seconds**. This is not a live university readiness assertion.
- The new Bash launcher ran with the real immutable R1 payload against the
  existing minimal **synthetic SQLite** catalogue. It required the new title
  profile, preserved all input checksums, emitted three title-approval rows and
  correctly reported BLOCKED for that deliberately incomplete test catalogue.
  This does not substitute for the pending fresh live preview.
- Changed-file PHP syntax/Pint, Bash syntax, Composer validation/platform checks,
  scientific-course/programme-workspace/transcript-export static contracts and
  `git diff --check` passed. No dependencies installed or lock files changed.
- No production connection/application/deployment, new SQL execution requirement,
  new live review or browser verification was performed. The full academic test
  suite was not rerun for this narrow backend correction; earlier limitations
  remain documented in the base guide.
