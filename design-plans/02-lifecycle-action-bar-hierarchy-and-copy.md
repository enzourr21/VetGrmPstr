# Plan 02: Lifecycle Action Bar Hierarchy & Em-Dash Copy Cleanup

- **Status:** Ready for execution
- **Surface:** Veterinary Clinic (Unit 2) Staff Consultation (`/vet/clinical/consultations/{id}`)
- **Primary Files:**
  - `app/Views/vetclinic_clinical/consultation.php`
  - `public/assets/css/vetclinic_clinical.css`

## Problem Statement
1. **Competing solid buttons inside a 7th boxed card:** At the bottom of `app/Views/vetclinic_clinical/consultation.php` (lines 1147-1168), three full-saturation solid buttons (`Hold for Lab Results` in solid orange `.vc-btn-warn`, `Finalize Record` in solid green `.vc-btn-primary`, and `Close — Incomplete` in solid red `.vc-btn-danger`) sit side by side inside a bordered `.vc-lifecycle-bar` card (`public/assets/css/vetclinic_clinical.css`, line 81). This gives destructive, secondary, and primary actions identical visual weight and adds a 7th rounded card container to the vertical stack.
2. **Em-dash copy tells:** UI headings, notices, and button labels use em dashes (`Close — Incomplete` at lines 146 and 1161, `Omitted Measurements — Reason Required` at line 374, and `Revision #N — Reason` at line 1136).

## Exact Changes

### 1. Unbox `.vc-lifecycle-bar` and Establish Clear Button Hierarchy
In `public/assets/css/vetclinic_clinical.css` (lines 47-51 and 81):
- Update `.vc-lifecycle-bar` from a bordered card (`background: var(--surface-raised, #f9fafb); border: 1px solid var(--line, #e5e7eb); border-radius: 12px; padding: 1rem 1.25rem;`) to a clean, unboxed footer action strip separated by a subtle top rule:
  ```css
  .vc-lifecycle-bar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 0.75rem;
    flex-wrap: wrap;
    padding: 1rem 0 0;
    margin-top: 0.25rem;
    border-top: 1px solid var(--line, #e5e7eb);
  }
  .vc-lifecycle-group {
    display: flex;
    align-items: center;
    gap: 0.65rem;
    flex-wrap: wrap;
  }
  ```
- Add a restrained outline danger button variant `.vc-btn-danger-outline` for the secondary destructive trigger (`Close Incomplete`) while preserving `.vc-btn-danger` for the confirmation submit inside its popover:
  ```css
  .vc-btn-danger-outline {
    background: transparent;
    color: #b91c1c;
    border-color: #fca5a5;
  }
  .vc-btn-danger-outline:hover {
    background: #fef2f2;
    border-color: #f87171;
  }
  ```

### 2. Reorder & Restyle Lifecycle Actions in `consultation.php`
In `app/Views/vetclinic_clinical/consultation.php` (lines 1147-1168, when `$isOpen`):
- Left group (`.vc-lifecycle-group`):
  - `Hold for Lab Results` using `.vc-btn.vc-btn-secondary` (demoted from solid orange `.vc-btn-warn`).
  - `Close Incomplete` `<details class="vc-inline-details">` summary using `.vc-btn.vc-btn-danger-outline` (demoted from solid red `.vc-btn-danger`; keep the inner confirmation button as `.vc-btn.vc-btn-danger.vc-btn-sm`).
- Right group (`.vc-lifecycle-group`):
  - `Finalize Record` as the single solid `.vc-btn.vc-btn-primary`.

### 3. Remove Em Dashes from Staff Consultation UI Copy
In `app/Views/vetclinic_clinical/consultation.php`:
- Line 146: `Closed — Incomplete:` -> `Closed (Incomplete):`
- Line 374: `Omitted Measurements — Reason Required` -> `Omitted Measurements: Reason Required`
- Line 1136: `Revision #<?= (int)$add['revision_number'] ?> — <?= e($add['revision_reason']) ?>` -> `Revision #<?= (int)$add['revision_number'] ?>: <?= e($add['revision_reason']) ?>`
- Line 1161: `Close — Incomplete` -> `Close Incomplete`
- Check `app/Controllers/VetClinicalWorkflowController.php` line 604 (`'Consultation ' . $detail['record']['record_number'] . ' — Veterinary Clinic'`) and replace the em dash with a hyphen or vertical bar (`- Veterinary Clinic`).

## Verification
1. Lint modified PHP files with `D:\VETGRPETproj\tools\php83\php.exe -l`.
2. Run `MAIL_DRIVER=null D:\VETGRPETproj\tools\php83\php.exe tests/vetclinic_clinical_workflow_stage2_tests.php` and confirm all 77 assertions pass with clean teardown.
3. Visually confirm that `Finalize Record` is the sole solid green primary CTA in the unboxed footer action strip, `Hold for Lab Results` and `Close Incomplete` read as subordinate actions, and no em dashes remain in consultation headings or buttons.
