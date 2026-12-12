# Birthplace verification — 13 December 2026

Base: `origin/develop` at `2c8b96475c4af0afab84c42881011a4089cd653d`. All database writes below used synthetic fixtures only. No production connection, schema installation, student fill or deployment was performed. No dependencies were installed or changed.

## Executed checks

| Check | Actual result |
| --- | --- |
| PHP runtime | 8.4.14 CLI |
| MariaDB `SELECT VERSION()` | **10.11.18-MariaDB**, verified disposable loopback server; fresh allowlisted synthetic database |
| `StudentBirthplaceTest`, `StudentFormOptionsTest`, `StudentStatusStatementTest`, `ExamTranscriptExportTest` | **30 tests, 562 assertions, passed** |
| `tests/mariadb/student-birthplaces.php` | **31 checks passed**, PHP peak 37,748,736 bytes |
| Node React/form/statement and transcript PDF/model suites | **23 tests passed**, `--test-concurrency=1` |
| PHP syntax | Passed for all 17 changed/new PHP files |
| Pint | Passed for the new PHP implementation, fixtures, isolated harness and preview tool; no wholesale reformatting of existing services |
| Changed-file ESLint | Add/Edit/StatementDialog and changed component tests passed. Profile page retains two inherited errors, below |
| Frontend build | Passed, Node 24.11.0 / Vite 8.0.16; existing large-chunk advisory remains |
| Composer 2.8.12 | `validate --strict --no-check-publish` and `check-platform-reqs` passed |
| Transcript export unification contract | `tests/Contracts/student_transcript_export_unification_contract.php` passed |
| `git diff --check` | Passed |

The feature tests exercise actual Student HTTP create/update/read, optional clearing, maximum length, scope/permission denial, absent-schema 503, unchanged unrelated updates, statement prefill and real PDF generation without persisting document-only edits. Transcript reads the stored birthplace, preserves missing values and never substitutes an address or nationality. Source tests cover primary precedence, fallback, example/invalid-number exclusions, primary internal conflict and the private writer/JSON reload boundary. Command tests run persisted prepare/preview/apply/exact replay/status/verify, preserving official results and rejected/archived/nonempty values, rolling back a failure after the first update, rejecting a changed review and an inactive account.

The MariaDB harness executes the exact three manual SQL files, reapplication, incompatible type/capacity/default rejection and runtime readiness. Existing synthetic rows remain byte-equivalent after rejected installation. It runs the actual read-only preview launcher in a separate process, compares its persisted review with direct command output, applies and replays the operation, reads status/verifies, and uses an independent PHP connection competing behind the canonical epoch lock. A concurrent student change invalidates the reviewed writer without a birthplace or receipt mutation. The harness imports no user SQL and removes only its newly created, allowlisted synthetic database.

Reproduce the isolated run only with a **CatalogEnvironment-verified disposable configuration**, not application credentials:

```powershell
$env:SCIENTIFIC_MARIADB_CONFIG = '<verified disposable connection.json>'
$db = 'codex_student_birthplace_' + [guid]::NewGuid().ToString('N').Substring(0,16)
php tests/mariadb/student-birthplaces.php $db
```

## Source and snapshot evidence (private)

The unchanged source workbooks were prepared through the real Artisan command, using pinned hashes in [the operating guide](student-birthplace.md). Peak PHP memory: **39,845,888 bytes**. Result: 1,003 numbered subjects; 996 primary, seven fallback; nine resolved cross-source differences; zero internal source conflicts. One documented example row and five nonempty birthplace observations without a valid university number were excluded. No name matching or fabricated number was used.

The SQL file's SHA-256 was recalculated and matched the parsed snapshot's hash and 587,953,733-byte size before matching. The snapshot was read as data only, never executed/imported. It matched 1,000 unique non-archived student records; three source numbers had no unique match. This does not establish current permissions, installed field readiness, empty values or live eligibility. The new private source artifact and snapshot report remain outside Git. Existing issued source bundles and receipts were not regenerated.

Private preview package SHA-256:
`2476aa771ea63c03bea616c7b035ae20b6058a698d9ed911ec8985a4cc632a09`

## Browser evidence and limits

The permitted in-app browser displayed the actual editor components, existing global styles, adjacent reference fields and new optional birthplace. The standalone host used **synthetic HTTP responses**, including the actual Student Affairs and administrative-VP route contexts. No backend requests were intercepted on a production page.

![Actual editor at 1440px with synthetic data](evidence/student-birthplace/edit-1440.jpg)

![Actual birthplace and adjacent fields at 390px](evidence/student-birthplace/edit-390.jpg)

![Administrative-VP route context at 390px](evidence/student-birthplace/vp-edit-390.jpg)

The mobile full-page screenshot API failed; viewport captures of the actual field succeeded and are attached. A **browser connected end-to-end to Laravel/MariaDB**, the full profile page, the add-page visual check, and newly downloaded/opened transcript/statement PDFs carrying this field remain **unexecuted** in this increment. HTTP PDF generation and synthetic component tests do not close these visual/integration gaps. The existing PDF layout and transcript arithmetic were not changed.

## Inherited diagnostics

`StudentProfilePage.jsx` has `no-unused-vars` for `ac` (line 131) and `year` (274). The same two diagnostics were reproduced by linting `origin/develop` content through ESLint stdin (lines 130/273 before the added field). They were left untouched. The initial concurrent Node invocation logged a Vite HMR-port collision; the final serial run passed all 23 tests. Vite's large-chunk warning remains an advisory, not a build failure. No claim is made about unrelated full-suite or production acceptance.
