# Plan 03: Flush Visit Date Tabs & Inline SVG Lock Indicators

- **Status:** Ready for execution
- **Surface:** Veterinary Clinic (Unit 2) Staff Consultation (`/vet/clinical/consultations/{id}`)
- **Primary Files:**
  - `app/Views/vetclinic_clinical/consultation.php`
  - `public/assets/css/vetclinic_clinical.css`
- **Exemplar & Shared Primitives (Read-Only Reference):**
  - `app/Views/customer_clinical/consultation.php` (line 209, `.vc-tabs-bar.vc-tabs-bar--flush`)
  - `public/assets/css/vetclinic_clinical.css` (lines 87-92, `.vc-tabs-bar--flush`)

## Problem Statement
1. **Floating date tabs:** `app/Views/vetclinic_clinical/consultation.php` (line 156) uses `.vc-tabs-bar` without `.vc-tabs-bar--flush`. Because `.vc-tabs-bar` defines `padding-bottom: 0.5rem; margin-bottom: 1rem;` (`public/assets/css/vetclinic_clinical.css`, line 22), the active visit tab floats 8px above its bottom border instead of sitting flush on the baseline like `app/Views/customer_clinical/consultation.php` (line 209).
2. **Emoji lock characters:** Raw `🔒` emojis are still rendered inside locked visit tabs (`consultation.php`, lines 160 and 174) and locked treatment rows (`consultation.php`, line 602), clashing with the crisp inline SVG iconography used in the navbar and accordion chevrons.

## Exact Changes

### 1. Apply `.vc-tabs-bar--flush` to Staff Visit Tabs
In `app/Views/vetclinic_clinical/consultation.php` (line 156):
- Update `<div class="vc-tabs-bar" role="tablist" aria-label="Consultation visit date tabs">` to `<div class="vc-tabs-bar vc-tabs-bar--flush" role="tablist" aria-label="Consultation visit date tabs">`.
- Ensure the inline `<form>` wrapping `+ New Visit Tab` (line 180) aligns flush with sibling tabs by adding `margin-left: 0.35rem;` or a `.vc-tab-add-form` class (`display: inline-flex; margin-left: 0.4rem;`) in `public/assets/css/vetclinic_clinical.css` so `+ New Visit Tab` sits cleanly next to the flush tab group without overlapping the `-1px` adjacent-tab border.

### 2. Replace Literal `🔒` Emojis with a Restrained 13px Inline SVG Lock Icon
In `app/Views/vetclinic_clinical/consultation.php`:
- Define a reusable `$lockSvg` variable alongside `$chevronSvg` (near line 109):
  ```php
  $lockSvg = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>';
  ```
- Replace `<span class="vc-muted">🔒</span>` (line 160), `<span title="Locked">🔒</span>` (line 174), and `<span class="vc-muted" title="Locked">🔒</span>` (line 602) with `<span class="vc-lock-icon" title="Locked"><?= $lockSvg ?></span>`.
- Add `.vc-lock-icon` in `public/assets/css/vetclinic_clinical.css`:
  ```css
  .vc-lock-icon {
    display: inline-flex;
    align-items: center;
    color: var(--vet-muted, var(--muted, #6b7280));
    vertical-align: middle;
  }
  ```

## Verification
1. Lint `app/Views/vetclinic_clinical/consultation.php` with `D:\VETGRPETproj\tools\php83\php.exe -l`.
2. Run `MAIL_DRIVER=null D:\VETGRPETproj\tools\php83\php.exe tests/vetclinic_clinical_workflow_stage2_tests.php` and confirm 100% pass with clean teardown.
3. Visually confirm on `/vet/clinical/consultations/{id}` that the active visit tab connects flush to the tab baseline, `+ New Visit Tab` sits cleanly beside the tab strip, and locked tabs/treatments display the subtle SVG lock icon instead of emoji.
