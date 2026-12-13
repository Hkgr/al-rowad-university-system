# Student birthplace: explicit storage and reviewed empty-field completion

The student schema previously had a birth **date**, address and nationality, but no birthplace. The examination transcript deliberately returned a missing birthplace; the status statement allowed a document-only entry. A workbook value could not persist through those APIs.

This change adds the optional `students.place_of_birth` field, the existing create/edit/profile surfaces, Student/Profile resources, the examination transcript identity and the status-statement prefill. Statement payloads retain the existing `birth_place` key. Editing a statement does not update the student. Address, nationality and a student's name are never birthplace substitutes. No academic calculation, registration, approval or historical result changes.

## Approved source authority

The user approved Student Affairs first, with transcript data only for blanks (12 December 2026). Match normalized, exact university numbers only; no name matching or student creation.

| Source | Cached cells read | SHA-256 |
| --- | --- | --- |
| Student Affairs workbook | `بيانات الطلاب`, header row 3, number A, birthplace H; exclude documented example row 4 | `cfbb172365c101ac536adb2528b96182e7d917a2ffe6a75d66bcba4cd8f9afa4` |
| Transcript workbook | `Data`, header row 2, number P, birthplace G | `8fbe45fa22280da854af08da8efe556dc7a6d9a33b3590e93b100696cd832f10` |

`student-birthplaces.source.v1` is a new, independent contract. It preserves typed source cells, row references, both source hashes and the selected policy. Existing student-completion/profile bundles and receipts are unchanged. Macros and formulas are not executed. A disagreement within the chosen source blocks that number; a secondary value cannot resolve a primary conflict. Example/invalid-number rows are held outside the match set.

Preparation produced **1,003 numbered subjects**, **996 primary values**, **7 transcript fallbacks**, **9 primary-precedence decisions** and **0 internal source conflicts**. The unchanged supplied SQL snapshot was read as data only, SHA-256 `2064b55aa355d2defe29480a0ca995624210d12dd6fd9937ec5ecc598ab51276`: 1,000 unique non-archived records matched, three numbers had no unique match. These are snapshot counts, **not live eligibility or write authorization**. Identifying reports and original workbooks remain outside Git. No snapshot was imported.

## Manual schema installation

Use the intended application database and a verified backup. There is **no Laravel migration**. Run separately, without a client `--force` option:

1. `backend/database/manual/student-birthplace/00_preflight.sql` (read only).
2. `01_apply.sql` (adds one nullable `VARCHAR(255)` UTF-8 field only).
3. `02_check.sql` (read only; must report `VERIFIED`).

MariaDB DDL commits implicitly. This schema installation is separate from the demographic transaction. Compatible reapplication is a no-op; incompatible types, capacity, nullability, charset, generated definitions or non-null defaults are rejected, without replacing them. Do not remove protections or force a blocked installation. Do not drop a populated field as rollback; retain data and restore compatible application code. Runtime writes explicitly targeting this field return controlled `503 student_birthplace_schema_not_ready` until the field is compatible. Existing reads tolerate an uninstalled field and unrelated student updates remain available.

Deployment needs the backend, manually installed field, and rebuilt frontend. Update configuration caches through the site's normal deployment procedure if its configuration changed; no new configuration or permission is introduced here. This task did not deploy or install anything on production.

## Private operator workflow

Run from the deployed `backend` directory. Put the unchanged workbooks and prepared `source.json` outside the checkout/public directory, with owner-only access. The prepared private package contains `manifest.json`, hashes and a read-only launcher. Its launcher calls the checked-in `tools/student-birthplaces/preview.php` with a SQL read guard; it never installs the column, creates a UUID or calls apply.

```bash
set -euo pipefail
umask 077
test -f artisan
PACKAGE="$HOME/alrowad-private/alrowad-student-birthplaces-20261213-r1"
# Verify the separately supplied ZIP SHA-256 before extraction; do not overwrite old artifacts.
RUN=$(mktemp -d "$HOME/alrowad-private/student-birthplaces-preview.XXXXXXXX")
bash "$PACKAGE/run-read-only-preview.sh" "$PWD" 1 "$RUN/review.json"
```

Actor `1` is an explicit operator argument, not an account created or granted access by this feature. The active account needs the existing `students.view`, `students.manage` and per-student view/update scope. If it is not the intended authorized actor, supply the existing authorized ID and generate a new review. Known out-of-scope students reject the entire read/write, without leaking a partial report. Missing/archived/ambiguous/source-conflicting students and existing nonempty differing birthplaces are reported as blocked; independently eligible empty fields can be reviewed.

Review the private file and console counts/current revision before any application. `students:birthplaces prepare` is offline; `preview`, `status` and `verify` do not write. The command's complete options are available through:

```bash
php artisan help students:birthplaces
```

An explicit apply uses all three unchanged private files and their **actual file hashes**, the reviewed **content hash** (not the JSON file hash), the **review's original revision**, the same actor, a newly persisted UUID, a fresh output filename and `--confirm=fill-reviewed-empty-birthplaces`. Example with values copied from the reviewed package/console:

```bash
php -d memory_limit=512M artisan students:birthplaces apply \
  --actor="$ACTOR" \
  --roster="$PACKAGE/student-affairs.xlsx" --roster-sha256="$ROSTER_SHA256" \
  --transcript="$PACKAGE/transcript.xlsm" --transcript-sha256="$TRANSCRIPT_SHA256" \
  --source="$PACKAGE/source.json" --source-sha256="$SOURCE_SHA256" \
  --review="$RUN/review.json" --review-sha256="$REVIEW_FILE_SHA256" \
  --review-hash="$REVIEW_CONTENT_HASH" --expected-revision="$REVIEW_REVISION" \
  --operation-id="$PERSISTED_OPERATION_UUID" \
  --confirm=fill-reviewed-empty-birthplaces --output="$RUN/apply.json"
```

Persist the UUID and the complete reviewed arguments **before** invoking apply. Never substitute a later revision, regenerate an input, overwrite an artifact or generate another UUID as a retry. The writer locks the canonical catalog epoch before students in ascending ID order, rechecks authorization, full student before-images and source/review hashes, then updates only eligible birthplace fields and normal timestamps. The existing model/admission guards stay enabled. Both start/result receipts use the existing audited facility in the same transaction. An injected failure rolls back every field change and receipt.

After a missing response, read the original operation first:

```bash
php artisan students:birthplaces status --actor="$ACTOR" \
  --operation-id="$PERSISTED_OPERATION_UUID" --output="$RUN/status-1.json"
php artisan students:birthplaces verify --actor="$ACTOR" \
  --operation-id="$PERSISTED_OPERATION_UUID" --output="$RUN/verify-1.json"
```

If the matching result exists, it is returned after authorization and the writer's locks before a later revision can reject an exact replay. A changed intent under the same UUID is rejected. If status cannot establish a committed result, inspect the error and current state; do not infer success/failure or automatically repeat. Explicit replay uses the original arguments/UUID and a fresh output filename. There is no per-student partial resume: the transaction commits all reviewed eligible rows or none. `PARTIAL_COMPLETED` describes reviewed blocked rows left unchanged, not a partially committed transaction. No existing student identity, father name, program, status, level, email, mark or receipt is rewritten.

## Presentation references and verification

References: actual `AddStudentPage.jsx` / `EditStudentPage.jsx` Field/input components and `StudentProfilePage.jsx` InfoField, existing Cairo/RTL/global styles; no shared component or portal route changes. Edit omits an unchanged birthplace from its payload and sends `null` for an explicitly cleared value. Both Student Affairs and administrative-VP routes reuse these pages.

Verification evidence and remaining limits are in [student-birthplace-verification.md](student-birthplace-verification.md). Local screenshots use synthetic responses and a standalone host for the actual editor; they do not prove a live Laravel-connected browser flow. No real student field was applied. A fresh live source preview remains required after compatible schema/code deployment.
