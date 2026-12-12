# Plan 01: Staff Consultation Header & Human-Readable Status Labels

- **Status:** Ready for execution
- **Surface:** Veterinary Clinic (Unit 2) Staff Consultation (`/vet/clinical/consultations/{id}`)
- **Primary Files:**
  - `app/Views/vetclinic_clinical/consultation.php`
  - `tests/vetclinic_clinical_workflow_stage2_tests.php` (verification/assertion alignment if needed)
- **Exemplar & Shared Primitives (Read-Only Reference):**
  - `app/Views/customer_clinical/consultation.php` (lines 141-205)
  - `public/assets/css/vetclinic_clinical.css` (`.vc-card`, `.vc-consult-head`, `.vc-consult-head-top`, `.vc-consult-title-row`, `.vc-meta-strip`, `.vc-meta-cell`, `.vc-meta-sub`, `.vc-badge*`)

## Problem Statement
The staff consultation header (`app/Views/vetclinic_clinical/consultation.php`, lines 48-57 and 116-135) renders raw uppercase database enums (`IN_PROGRESS`, `PRELIMINARY`, `AWAITING_TEST_RESULTS`, `CLOSED_INCOMPLETE`) as status and assessment pills and packs patient, owner, consultation date, and attending veterinarian into middle-dot-separated prose paragraphs inside `.vet-panel.vc-head`. Its sibling surface (`app/Views/customer_clinical/consultation.php`) already defines and uses `.vc-card.vc-consult-head`, `.vc-meta-strip`, and sentence-case status/stage labels from the shared `public/assets/css/vetclinic_clinical.css` stylesheet.

## Exact Changes

### 1. Map Consultation Status & Assessment Stage to Human-Readable Labels
In `app/Views/vetclinic_clinical/consultation.php` (lines 48-57):
- Replace raw `$statusBadgeLabel = $status;` with a `match ($status)` mapping:
  - `'FINALIZED'` -> `'Finalized'`
  - `'REVISED'` -> `'Revised'`
  - `'AWAITING_TEST_RESULTS'` -> `'Awaiting Test Results'`
  - `'CLOSED_INCOMPLETE'` -> `'Closed (Incomplete)'`
  - default (`'IN_PROGRESS'`) -> `'In Progress'`
- **Automated test contract note:** `tests/vetclinic_clinical_workflow_stage2_tests.php` (line 575) asserts `str_contains($rViewA['body'], 'FINALIZED · Addendum Added')` when `$isSigned && !empty($rec['has_post_finalization_addendum'])`. Either preserve `'FINALIZED · Addendum Added'` for that specific addendum state or update line 575 of `tests/vetclinic_clinical_workflow_stage2_tests.php` to match `'Finalized · Addendum Added'` and re-run the Stage 2 suite.
- Map `$rec['assessment_stage']` to sentence case matching `app/Views/customer_clinical/consultation.php` (lines 143-148):
  - `'CONFIRMED'` -> `['Confirmed', 'vc-badge-ok']`
  - `'INTERIM'` -> `['Interim', 'vc-badge-warn']`
  - default (`'PRELIMINARY'`) -> `['Preliminary', 'vc-badge-info']`

### 2. Replace `.vet-panel.vc-head` Prose with `.vc-card.vc-consult-head` + `.vc-meta-strip`
In `app/Views/vetclinic_clinical/consultation.php` (lines 116-135):
- Change `<header class="vet-panel vc-head">` to `<header class="vc-card vc-consult-head">`.
- Place the record number `<h1>` and status/stage `.vc-badge` pills inside `<div class="vc-consult-head-top"><div><div class="vc-consult-title-row">...</div></div></div>` (removing inline `style="display:flex;..."` and `style="margin:0;"`).
- Replace the two `<p class="vc-muted">` metadata lines with `<dl class="vc-meta-strip">` containing `.vc-meta-cell` items:
  1. `dt`: `Patient` / `dd`: `<strong>{pet_name}</strong>` + `<span class="vc-meta-sub">{species} ({breed})</span>`
  2. `dt`: `Owner` / `dd`: `<strong>{owner_name}</strong>` + `<span class="vc-meta-sub">Customer #{customer_id}</span>`
  3. `dt`: `Consultation Date` / `dd`: `<strong>{header_display_formatted}</strong>` + `<span class="vc-meta-sub">{tz}</span>`
  4. Conditional (if `!empty($rec['attending_name'])`): `dt`: `Attending Veterinarian` / `dd`: `<strong>{attending_name}</strong>`
- Do not introduce new CSS classes unless required; `.vc-consult-head`, `.vc-consult-head-top`, `.vc-consult-title-row`, `.vc-meta-strip`, `.vc-meta-cell`, and `.vc-meta-sub` already exist in `public/assets/css/vetclinic_clinical.css` (lines 104-115).

## Verification
1. Run `D:\VETGRPETproj\tools\php83\php.exe -l app/Views/vetclinic_clinical/consultation.php`.
2. Run `MAIL_DRIVER=null D:\VETGRPETproj\tools\php83\php.exe tests/vetclinic_clinical_workflow_stage2_tests.php` and confirm 100% pass with clean disposable DB teardown.
3. Visually confirm on `/vet/clinical/consultations/{id}` that the header card matches `.vc-card` border/radius, shows sentence-case status/stage pills, and displays Patient, Owner, Consultation Date, and Attending Veterinarian in a clean horizontal `.vc-meta-strip` grid.
