<?php
$appointmentType = ($appointmentType ?? 'grooming') === 'medical' ? 'medical' : 'grooming';
$isMedical = ($appointmentType === 'medical');
$oldDate = trim((string)($old['preferred_date'] ?? ''));
$oldTime = trim((string)($old['preferred_time'] ?? ''));
$oldNotes = (string)($old['notes'] ?? '');
$oldPetReasons = is_array($old['pet_reasons'] ?? null) ? $old['pet_reasons'] : [];
$todayDate = (string)($todayDate ?? date('Y-m-d'));
$operatingHours = is_array($operatingHours ?? null) ? $operatingHours : [];
$operatingHoursByType = is_array($operatingHoursByType ?? null) ? $operatingHoursByType : [
    'medical' => $operatingHours,
    'grooming' => $operatingHours,
];
$paymentSettings = is_array($paymentSettings ?? null) ? $paymentSettings : [
    'cod_enabled' => false,
    'gcash_enabled' => false,
    'maya_enabled' => false,
];
$walletStatus = is_array($walletStatus ?? null) ? $walletStatus : [
    'gcash' => ['unit_registered' => false, 'customer_registered' => false, 'both_verified' => false],
    'maya' => ['unit_registered' => false, 'customer_registered' => false, 'both_verified' => false],
];
$cashEnabled = !empty($paymentSettings['cod_enabled']);
$gcashEnabled = !empty($paymentSettings['gcash_enabled']);
$mayaEnabled = !empty($paymentSettings['maya_enabled']);
$gcashAvailable = $gcashEnabled && !empty($walletStatus['gcash']['both_verified']);
$mayaAvailable = $mayaEnabled && !empty($walletStatus['maya']['both_verified']);
$oldPaymentMethod = strtolower(trim((string)($old['payment_method'] ?? '')));

$allOpenVisitsByPet = is_array($openVisitsByPet ?? null) ? $openVisitsByPet : [];
$openVisitsByPet = $isMedical ? $allOpenVisitsByPet : [];

$initialActivePetIds = [];
foreach ($pets as $pItem) {
    $pItemId = (int)$pItem['pet_id'];
    if (isset($openVisitsByPet[$pItemId])) {
        continue;
    }
    if (array_key_exists($pItemId, $selected) || !empty($oldPetReasons[$pItemId])) {
        $initialActivePetIds[] = $pItemId;
    }
}
if (!$initialActivePetIds && count($pets) === 1 && !isset($openVisitsByPet[(int)$pets[0]['pet_id']])) {
    $initialActivePetIds[] = (int)$pets[0]['pet_id'];
}
$hasInitialActivePets = count($initialActivePetIds) > 0;

$formatServiceDesc = static function (?string $raw): array {
    $clean = trim((string)$raw);
    $clean = (string)preg_replace('/^\s*\[SAMPLE\]\s*/i', '', $clean);
    $clean = (string)preg_replace('/\s+/', ' ', $clean);
    if ($clean === '') {
        return ['short' => '', 'full' => ''];
    }
    $short = $clean;
    if (preg_match('/^(.{15,90}?[.!?])(?:\s|$)/u', $clean, $m)) {
        $short = trim($m[1]);
    }
    if (mb_strlen($short) > 84) {
        $short = rtrim(mb_substr($short, 0, 81), " \t\n\r\0\x0B.,;:-") . '…';
    }
    return ['short' => $short, 'full' => $clean];
};

$scheduleConfig = [
    'today' => $todayDate,
    'initialDate' => $oldDate,
    'initialTime' => $oldTime,
    'operatingHours' => $operatingHours,
    'operatingHoursByType' => $operatingHoursByType,
    'defaultOpen' => '09:00',
    'defaultClose' => '18:00',
    'slotStepMinutes' => 30,
];
?>
<style>
  .appt-req {
    max-width: 920px;
    margin: 0 auto;
    text-align: left;
  }
  .appt-req .sr-only {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    margin: -1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    white-space: nowrap;
    border: 0;
  }
  .appt-req-header {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    justify-content: space-between;
    gap: 1rem;
    margin-bottom: 1.25rem;
  }
  .appt-req-header h1 {
    margin: 0 0 0.25rem;
  }
  .appt-req-header p {
    margin: 0;
  }

  /* Step 1: Pet selector card */
  .appt-pet-selector {
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-xs, 0 1px 2px rgba(12, 18, 16, 0.04));
    overflow: hidden;
    margin-bottom: 1rem;
    text-align: left;
  }
  .appt-pet-selector.has-error {
    border-color: var(--err-border);
  }
  .appt-pet-selector-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem 1rem;
    padding: 0.95rem 1.2rem;
    background: var(--surface-raised);
    border-bottom: 1px solid var(--line);
  }
  .appt-pet-selector-head h2 {
    margin: 0;
    font-size: 1rem;
    font-weight: 700;
    color: var(--ink-strong);
    letter-spacing: -0.01em;
  }
  .appt-pet-selector-head p {
    margin: 0.14rem 0 0;
    font-size: 0.82rem;
    color: var(--muted);
  }
  .appt-pet-selector-body {
    padding: 1rem 1.2rem;
  }
  .appt-pet-toggle-grid {
    display: flex;
    flex-wrap: wrap;
    gap: 0.65rem;
  }
  .appt-pet-toggle {
    appearance: none;
    display: inline-flex;
    align-items: center;
    gap: 0.65rem;
    padding: 0.62rem 0.95rem;
    min-width: 170px;
    border-radius: var(--radius-md);
    border: 1.5px solid var(--line);
    background: var(--surface);
    color: var(--ink);
    cursor: pointer;
    text-align: left;
    transition: background-color var(--dur-fast) var(--ease-out), border-color var(--dur-fast) var(--ease-out), box-shadow var(--dur-fast) var(--ease-out), transform var(--dur-press) var(--ease-apple);
  }
  .appt-pet-toggle:hover {
    background: var(--surface-raised);
    border-color: var(--brand-border);
  }
  .appt-pet-toggle:active {
    transform: scale(0.98);
  }
  .appt-pet-toggle.is-active {
    background: var(--surface-tint);
    border-color: var(--brand);
    box-shadow: 0 2px 8px rgba(13, 110, 87, 0.12);
  }
  .appt-pet-toggle.is-unavailable,
  .appt-pet-toggle:disabled {
    opacity: 0.68;
    cursor: not-allowed;
    background: var(--surface-subtle, #f8fafc);
    border-style: dashed;
    border-color: #d97706;
  }
  .appt-pet-unavail-note {
    margin-top: 0.75rem;
    padding: 0.65rem 0.85rem;
    border-radius: var(--radius-sm, 6px);
    background: #fffbeb;
    border: 1px solid #fde68a;
    color: #92400e;
    font-size: 0.82rem;
    line-height: 1.45;
  }
  .appt-pet-check {
    width: 20px;
    height: 20px;
    border-radius: 999px;
    border: 1.5px solid var(--line-strong);
    background: var(--surface);
    color: var(--brand-ink);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    transition: background-color var(--dur-fast) var(--ease-out), border-color var(--dur-fast) var(--ease-out);
  }
  .appt-pet-check svg {
    width: 12px;
    height: 12px;
    opacity: 0;
    transform: scale(0.7);
    transition: opacity var(--dur-fast) var(--ease-out), transform var(--dur-fast) var(--ease-apple);
  }
  .appt-pet-toggle.is-active .appt-pet-check {
    background: var(--brand);
    border-color: var(--brand);
  }
  .appt-pet-toggle.is-active .appt-pet-check svg {
    opacity: 1;
    transform: scale(1);
  }
  .appt-pet-toggle-info {
    display: flex;
    flex-direction: column;
    min-width: 0;
  }
  .appt-pet-toggle-name {
    font-size: 0.92rem;
    font-weight: 700;
    color: var(--ink-strong);
    line-height: 1.25;
  }
  .appt-pet-toggle-sub {
    font-size: 0.76rem;
    color: var(--muted);
    line-height: 1.25;
    margin-top: 0.08rem;
  }
  .appt-pet-toggle.is-active .appt-pet-toggle-sub {
    color: var(--brand-text);
    font-weight: 600;
  }
  .appt-pet-selector-errors {
    margin-top: 0.7rem;
  }
  .appt-pet-selector-errors .field-error {
    margin: 0;
  }

  .appt-services-empty {
    padding: 1.1rem 1.25rem;
    margin-bottom: 1rem;
    border-radius: var(--radius-lg);
    border: 1px dashed var(--line-strong);
    background: var(--surface-raised);
    color: var(--muted);
    font-size: 0.88rem;
    text-align: left;
  }

  /* Summary bar */
  .appt-req .selection-summary-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    padding: 0.85rem 1.1rem;
    margin-bottom: 1rem;
    background: var(--surface-tint);
    border: 1px solid var(--brand-border);
    border-radius: var(--radius-md);
    text-align: left;
  }
  .appt-req .selection-summary-bar[hidden] {
    display: none;
  }
  .appt-req .selection-summary-bar strong {
    font-size: 0.92rem;
    color: var(--ink-strong);
    font-variant-numeric: tabular-nums;
  }

  /* Pet service cards */
  .appt-pet-card {
    border: 1px solid var(--line);
    border-radius: var(--radius-lg);
    background: var(--surface);
    padding: 0;
    margin: 0 0 1rem;
    overflow: hidden;
    box-shadow: var(--shadow-xs, 0 1px 2px rgba(12, 18, 16, 0.04));
    text-align: left;
  }
  .appt-pet-card[hidden] {
    display: none;
  }
  .appt-pet-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    padding: 0.9rem 1.2rem;
    background: var(--surface-raised);
    border-bottom: 1px solid var(--line);
  }
  .appt-pet-head-actions {
    display: inline-flex;
    align-items: center;
    gap: 0.65rem;
    flex-shrink: 0;
  }
  .appt-pet-remove {
    appearance: none;
    border: 0;
    background: transparent;
    color: var(--muted);
    font-size: 0.78rem;
    font-weight: 600;
    padding: 0.2rem 0.45rem;
    border-radius: var(--radius-xs);
    cursor: pointer;
    transition: color var(--dur-fast) var(--ease-out), background-color var(--dur-fast) var(--ease-out);
  }
  .appt-pet-remove:hover {
    color: var(--err);
    background: var(--err-bg);
  }
  .appt-pet-ident {
    display: flex;
    align-items: center;
    gap: 0.55rem;
    min-width: 0;
  }
  .appt-pet-name {
    font-size: 1rem;
    font-weight: 700;
    color: var(--ink-strong);
    letter-spacing: -0.01em;
  }
  .appt-pet-species {
    display: inline-flex;
    align-items: center;
    padding: 0.14rem 0.55rem;
    border-radius: 999px;
    background: var(--surface);
    border: 1px solid var(--line);
    font-size: 0.74rem;
    font-weight: 600;
    color: var(--muted);
  }
  .appt-pet-count {
    font-size: 0.78rem;
    font-weight: 600;
    color: var(--muted);
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }
  .appt-pet-count.has-selection {
    color: var(--brand-text);
  }

  .appt-svc-list {
    display: flex;
    flex-direction: column;
  }
  .appt-req label.appt-svc-row {
    display: grid;
    grid-template-columns: 20px minmax(0, 1fr) auto;
    align-items: center;
    justify-content: initial;
    gap: 0;
    column-gap: 0.9rem;
    min-height: 0;
    font-size: 0.94rem;
    font-weight: 400;
    letter-spacing: normal;
    line-height: 1.35;
    color: var(--ink);
    padding: 0.85rem 1.2rem;
    margin: 0;
    border-bottom: 1px solid var(--line);
    border-left: 3px solid transparent;
    cursor: pointer;
    text-align: left;
    background: var(--surface);
    transition: background-color var(--dur-fast) var(--ease-out), border-color var(--dur-fast) var(--ease-out);
  }
  .appt-req label.appt-svc-row:last-child {
    border-bottom: 0;
  }
  .appt-req label.appt-svc-row:hover {
    background: var(--surface-raised);
  }
  .appt-req label.appt-svc-row.is-selected,
  .appt-req label.appt-svc-row:has(input:checked) {
    background: var(--surface-tint);
    border-left-color: var(--brand);
  }
  .appt-req label.appt-svc-row input[type="checkbox"] {
    width: 18px;
    height: 18px;
    margin: 0;
    padding: 0;
    accent-color: var(--brand);
    cursor: pointer;
    flex-shrink: 0;
    justify-self: start;
  }
  .appt-svc-body {
    min-width: 0;
    text-align: left;
    display: flex;
    flex-direction: column;
    gap: 0.16rem;
  }
  .appt-svc-name {
    font-size: 0.94rem;
    font-weight: 600;
    color: var(--ink-strong);
    line-height: 1.3;
  }
  .appt-svc-desc {
    font-size: 0.81rem;
    color: var(--muted);
    line-height: 1.35;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .appt-svc-meta {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 0.7rem;
    flex-shrink: 0;
  }
  .appt-svc-dur {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 0.28rem;
    min-width: 4.9rem;
    padding: 0.24rem 0.58rem;
    border-radius: 999px;
    background: var(--surface-subtle);
    border: 1px solid var(--line);
    color: var(--ink-secondary);
    font-size: 0.78rem;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }
  .appt-svc-dur svg {
    width: 12px;
    height: 12px;
    opacity: 0.72;
    flex-shrink: 0;
  }
  .appt-svc-price {
    min-width: 4.8rem;
    text-align: right;
    font-size: 0.96rem;
    font-weight: 700;
    color: var(--brand-text);
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }

  /* Unified Preferred Schedule Card (Apple Calendar + Clock inspired) */
  .appt-schedule-card {
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-xs, 0 1px 2px rgba(12, 18, 16, 0.04));
    overflow: hidden;
    margin-top: 1.15rem;
    text-align: left;
  }
  .appt-schedule-card.has-error {
    border-color: var(--err-border);
  }
  .appt-schedule-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem 1rem;
    padding: 1rem 1.25rem;
    background: var(--surface-raised);
    border-bottom: 1px solid var(--line);
  }
  .appt-schedule-title-wrap h2 {
    margin: 0;
    font-size: 1.02rem;
    font-weight: 700;
    color: var(--ink-strong);
    letter-spacing: -0.01em;
  }
  .appt-schedule-title-wrap p {
    margin: 0.15rem 0 0;
    font-size: 0.82rem;
    color: var(--muted);
  }
  .appt-schedule-pill {
    display: inline-flex;
    align-items: center;
    gap: 0.45rem;
    padding: 0.42rem 0.85rem;
    border-radius: 999px;
    background: var(--surface);
    border: 1px solid var(--line);
    color: var(--muted);
    font-size: 0.84rem;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    transition: background-color var(--dur-fast) var(--ease-out), border-color var(--dur-fast) var(--ease-out), color var(--dur-fast) var(--ease-out);
  }
  .appt-schedule-pill.is-filled {
    background: var(--brand-soft);
    border-color: var(--brand-border);
    color: var(--brand-text);
  }
  .appt-schedule-pill svg {
    width: 15px;
    height: 15px;
    flex-shrink: 0;
  }

  .appt-schedule-errors {
    padding: 0.7rem 1.25rem 0;
  }
  .appt-schedule-errors .field-error {
    margin: 0 0 0.25rem;
  }

  .appt-schedule-body {
    display: grid;
    grid-template-columns: minmax(0, 1.04fr) minmax(0, 1fr);
  }

  /* Left: Apple Calendar-inspired Date Picker */
  .appt-cal-pane {
    padding: 1.1rem 1.25rem 1.25rem;
    border-right: 1px solid var(--line);
  }
  .appt-quick-dates {
    display: flex;
    gap: 0.45rem;
    overflow-x: auto;
    padding-bottom: 0.2rem;
    margin-bottom: 0.95rem;
    scrollbar-width: thin;
  }
  .appt-quick-chip {
    appearance: none;
    display: inline-flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    min-width: 68px;
    padding: 0.42rem 0.65rem;
    border-radius: var(--radius-md);
    border: 1px solid var(--line);
    background: var(--surface-subtle);
    color: var(--ink);
    cursor: pointer;
    flex-shrink: 0;
    transition: background-color var(--dur-fast) var(--ease-out), border-color var(--dur-fast) var(--ease-out), color var(--dur-fast) var(--ease-out), transform var(--dur-press) var(--ease-apple);
  }
  .appt-quick-chip:hover {
    background: var(--surface-tint);
    border-color: var(--brand-border);
  }
  .appt-quick-chip:active {
    transform: scale(0.97);
  }
  .appt-quick-chip .chip-top {
    font-size: 0.71rem;
    font-weight: 600;
    color: var(--muted);
    line-height: 1.15;
  }
  .appt-quick-chip .chip-main {
    font-size: 0.84rem;
    font-weight: 700;
    color: var(--ink-strong);
    font-variant-numeric: tabular-nums;
    margin-top: 0.12rem;
    line-height: 1.2;
  }
  .appt-quick-chip.is-selected {
    background: var(--brand);
    border-color: var(--brand);
    color: var(--brand-ink);
    box-shadow: 0 4px 12px rgba(13, 110, 87, 0.22);
  }
  .appt-quick-chip.is-selected .chip-top,
  .appt-quick-chip.is-selected .chip-main {
    color: var(--brand-ink);
  }

  .appt-cal-nav {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 0.65rem;
  }
  .appt-cal-month {
    font-size: 0.96rem;
    font-weight: 700;
    color: var(--ink-strong);
    letter-spacing: -0.015em;
  }
  .appt-cal-arrows {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
  }
  .appt-cal-nav-btn {
    appearance: none;
    width: 32px;
    height: 32px;
    border-radius: 999px;
    border: 1px solid var(--line);
    background: var(--surface);
    color: var(--ink);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: background-color var(--dur-fast) var(--ease-out), border-color var(--dur-fast) var(--ease-out), color var(--dur-fast) var(--ease-out);
  }
  .appt-cal-nav-btn:hover:not(:disabled) {
    background: var(--surface-tint);
    border-color: var(--brand-border);
    color: var(--brand-text);
  }
  .appt-cal-nav-btn:disabled {
    opacity: 0.35;
    cursor: not-allowed;
  }

  .appt-cal-weekdays,
  .appt-cal-days {
    display: grid;
    grid-template-columns: repeat(7, minmax(0, 1fr));
    column-gap: 0.24rem;
    row-gap: 0.28rem;
  }
  .appt-cal-days {
    grid-template-rows: repeat(6, 36px);
    align-items: center;
    justify-items: center;
  }
  .appt-cal-weekdays {
    margin-bottom: 0.3rem;
  }
  .appt-cal-weekdays span {
    text-align: center;
    font-size: 0.7rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--muted);
    padding: 0.25rem 0;
  }
  .appt-cal-spacer {
    width: 36px;
    height: 36px;
  }
  .appt-cal-day {
    appearance: none;
    position: relative;
    width: 36px;
    height: 36px;
    border-radius: 999px;
    border: 1.5px solid transparent;
    background: transparent;
    color: var(--ink);
    font-size: 0.86rem;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: background-color var(--dur-fast) var(--ease-out), color var(--dur-fast) var(--ease-out), border-color var(--dur-fast) var(--ease-out), transform var(--dur-press) var(--ease-apple);
  }
  .appt-cal-day:hover:not(:disabled) {
    background: var(--surface-tint);
    color: var(--brand-text);
  }
  .appt-cal-day:active:not(:disabled) {
    transform: scale(0.93);
  }
  .appt-cal-day.is-today:not(.is-selected) {
    border-color: var(--brand-border);
    color: var(--brand-text);
    background: var(--surface-tint);
    font-weight: 700;
  }
  .appt-cal-day.is-today:not(.is-selected)::after {
    content: "";
    position: absolute;
    bottom: 4px;
    width: 4px;
    height: 4px;
    border-radius: 999px;
    background: var(--brand);
  }
  .appt-cal-day.is-selected {
    background: var(--brand);
    border-color: var(--brand);
    color: var(--brand-ink);
    font-weight: 700;
    box-shadow: 0 4px 10px rgba(13, 110, 87, 0.24);
  }
  .appt-cal-day:disabled {
    color: var(--muted);
    opacity: 0.32;
    cursor: not-allowed;
  }
  .appt-cal-day.is-closed:disabled {
    text-decoration: line-through;
  }

  /* Right: Full-Height Casino-Arcade Rolling Drum Time Picker */
  .appt-time-pane {
    padding: 1.1rem 1.25rem 1.25rem;
    display: flex;
    flex-direction: column;
    gap: 0.9rem;
    min-height: 100%;
  }
  .appt-time-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 0.5rem 0.65rem;
  }
  .appt-time-heading {
    display: flex;
    align-items: center;
    gap: 0.45rem;
  }
  .appt-time-heading strong {
    font-size: 0.92rem;
    color: var(--ink-strong);
  }
  .appt-time-head-right {
    display: inline-flex;
    align-items: center;
    gap: 0.45rem;
    flex-wrap: wrap;
  }
  .appt-hours-badge {
    display: inline-flex;
    align-items: center;
    gap: 0.3rem;
    padding: 0.28rem 0.62rem;
    border-radius: 999px;
    background: var(--surface-subtle, #f3f6f5);
    border: 1px solid var(--line);
    color: var(--ink-secondary, #475569);
    font-size: 0.74rem;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }
  .appt-arcade-stage {
    flex: 1 1 auto;
    display: flex;
    flex-direction: column;
    justify-content: center;
    align-items: center;
    gap: 0.85rem;
    padding: 1.35rem 1rem;
    border-radius: var(--radius-md, 14px);
    background: linear-gradient(180deg, var(--surface-raised, #f8faf9) 0%, var(--surface, #ffffff) 50%, var(--surface-raised, #f8faf9) 100%);
    border: 1.5px solid var(--line);
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.9), 0 4px 16px rgba(12, 18, 16, 0.04);
    transition: border-color var(--dur-fast) var(--ease-out), box-shadow var(--dur-fast) var(--ease-out);
  }
  .appt-arcade-stage.is-active {
    border-color: var(--brand);
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.95), 0 8px 24px rgba(13, 110, 87, 0.11);
  }
  .appt-arcade-stage.is-standby .appt-drum-val {
    opacity: 0.42;
  }
  .appt-arcade-stage.is-standby .appt-arcade-colon {
    opacity: 0.35;
  }
  .appt-arcade-reels {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 0.65rem;
    width: 100%;
  }
  .appt-drum-col {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 0.4rem;
    flex: 1 1 0;
    max-width: 112px;
  }
  .appt-drum-col.is-period {
    max-width: 96px;
  }
  .appt-drum-step {
    appearance: none;
    width: 100%;
    height: 30px;
    border: 1px solid transparent;
    border-radius: 8px;
    background: transparent;
    color: var(--muted, #64748b);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: background-color 0.14s ease, color 0.14s ease, transform 0.12s ease;
  }
  .appt-drum-step:hover {
    background: var(--surface-tint, #ecfdf5);
    color: var(--brand, #0d6e57);
  }
  .appt-drum-step:active {
    transform: scale(0.93);
  }
  .appt-drum-window {
    position: relative;
    width: 100%;
    height: 112px;
    border-radius: 14px;
    background: var(--surface, #ffffff);
    border: 1.5px solid var(--line);
    box-shadow: inset 0 10px 16px -10px rgba(15, 23, 42, 0.16), inset 0 -10px 16px -10px rgba(15, 23, 42, 0.16), 0 2px 6px rgba(15, 23, 42, 0.04);
    overflow: hidden;
    cursor: text;
    outline: none;
    user-select: none;
    transition: border-color 0.16s ease, box-shadow 0.16s ease, background-color 0.16s ease;
  }
  .appt-drum-window:hover {
    border-color: var(--brand-border, #6ee7b7);
  }
  .appt-drum-window:focus,
  .appt-drum-window.is-focused {
    border-color: var(--brand, #0d6e57);
    box-shadow: 0 0 0 3px rgba(13, 110, 87, 0.18), inset 0 10px 16px -10px rgba(15, 23, 42, 0.12), inset 0 -10px 16px -10px rgba(15, 23, 42, 0.12);
    background: #fcfffd;
  }
  .appt-drum-window::before,
  .appt-drum-window::after {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    height: 26px;
    pointer-events: none;
    z-index: 3;
  }
  .appt-drum-window::before {
    top: 0;
    background: linear-gradient(180deg, rgba(255, 255, 255, 0.96) 0%, rgba(255, 255, 255, 0) 100%);
  }
  .appt-drum-window::after {
    bottom: 0;
    background: linear-gradient(0deg, rgba(255, 255, 255, 0.96) 0%, rgba(255, 255, 255, 0) 100%);
  }
  .appt-drum-highlight {
    position: absolute;
    left: 8px;
    right: 8px;
    top: 50%;
    height: 54px;
    transform: translateY(-50%);
    border-radius: 9px;
    background: rgba(13, 110, 87, 0.05);
    border-top: 1px solid rgba(13, 110, 87, 0.14);
    border-bottom: 1px solid rgba(13, 110, 87, 0.14);
    pointer-events: none;
    z-index: 1;
  }
  .appt-drum-track {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    z-index: 2;
    will-change: transform, filter;
  }
  .appt-drum-neighbor {
    font-size: 1.05rem;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    color: var(--muted, #94a3b8);
    opacity: 0.34;
    line-height: 1;
    height: 26px;
    display: flex;
    align-items: center;
    justify-content: center;
  }
  .appt-drum-val {
    font-size: 2.65rem;
    font-weight: 800;
    letter-spacing: -0.03em;
    font-variant-numeric: tabular-nums;
    color: var(--ink-strong, #0f172a);
    line-height: 1;
    height: 56px;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: opacity 0.16s ease;
  }
  .appt-drum-col.is-period .appt-drum-val {
    font-size: 1.85rem;
    letter-spacing: 0.02em;
    color: var(--brand-text, #0d6e57);
  }
  .appt-drum-reel-anim {
    position: absolute;
    left: 0;
    right: 0;
    top: 0;
    z-index: 2;
    display: flex;
    flex-direction: column;
    align-items: center;
    will-change: transform, filter;
  }
  .appt-drum-reel-item {
    height: 112px;
    width: 100%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 2.65rem;
    font-weight: 800;
    letter-spacing: -0.03em;
    font-variant-numeric: tabular-nums;
    color: var(--ink-strong, #0f172a);
  }
  .appt-drum-col.is-period .appt-drum-reel-item {
    font-size: 1.85rem;
    letter-spacing: 0.02em;
    color: var(--brand-text, #0d6e57);
  }
  .appt-drum-label {
    font-size: 0.7rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--muted, #64748b);
  }
  .appt-arcade-colon {
    font-size: 2.35rem;
    font-weight: 800;
    color: var(--ink-strong, #0f172a);
    line-height: 1;
    padding-bottom: 1.35rem;
    user-select: none;
    transition: opacity 0.16s ease;
  }
  .appt-arcade-hint {
    font-size: 0.76rem;
    color: var(--muted, #64748b);
    text-align: center;
    margin: 0;
  }
  .appt-drum-window.is-typing-pending {
    border-color: var(--brand, #0d6e57);
  }
  .appt-drum-window.is-typing-pending .appt-drum-val {
    color: var(--brand, #0d6e57);
  }
  .appt-any-btn {
    appearance: none;
    padding: 0.34rem 0.72rem;
    border-radius: 999px;
    border: 1px solid var(--line);
    background: var(--surface-subtle);
    color: var(--ink-secondary);
    font-size: 0.78rem;
    font-weight: 600;
    cursor: pointer;
    transition: background-color var(--dur-fast) var(--ease-out), border-color var(--dur-fast) var(--ease-out), color var(--dur-fast) var(--ease-out);
  }
  .appt-any-btn:hover {
    border-color: var(--brand-border);
    color: var(--brand-text);
  }
  .appt-any-btn.is-selected {
    background: var(--brand-soft);
    border-color: var(--brand);
    color: var(--brand-text);
  }

  .appt-slot-groups {
    display: flex;
    flex-direction: column;
    gap: 0.9rem;
  }
  .appt-slot-group-label {
    display: flex;
    align-items: center;
    gap: 0.38rem;
    font-size: 0.73rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--muted);
    margin-bottom: 0.45rem;
  }
  .appt-slot-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 0.45rem;
  }
  .appt-slot-btn {
    appearance: none;
    padding: 0.52rem 0.4rem;
    border-radius: var(--radius-sm);
    border: 1px solid var(--line);
    background: var(--surface);
    color: var(--ink);
    font-size: 0.82rem;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    text-align: center;
    cursor: pointer;
    transition: background-color var(--dur-fast) var(--ease-out), border-color var(--dur-fast) var(--ease-out), color var(--dur-fast) var(--ease-out), transform var(--dur-press) var(--ease-apple);
  }
  .appt-slot-btn:hover:not(:disabled) {
    background: var(--surface-tint);
    border-color: var(--brand-border);
    color: var(--brand-text);
  }
  .appt-slot-btn:active:not(:disabled) {
    transform: scale(0.96);
  }
  .appt-slot-btn.is-selected {
    background: var(--brand);
    border-color: var(--brand);
    color: var(--brand-ink);
    font-weight: 700;
    box-shadow: 0 3px 10px rgba(13, 110, 87, 0.22);
  }
  .appt-slot-btn:disabled {
    background: var(--surface-subtle);
    color: var(--muted);
    opacity: 0.4;
    cursor: not-allowed;
  }

  .appt-time-notice {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.55rem;
    padding: 0.65rem 0.85rem;
    border-radius: var(--radius-sm);
    background: var(--surface-subtle);
    border: 1px solid var(--line);
    font-size: 0.82rem;
    color: var(--muted);
  }
  .appt-time-notice button {
    appearance: none;
    border: 1px solid var(--brand-border);
    background: var(--surface);
    color: var(--brand-text);
    font-size: 0.78rem;
    font-weight: 600;
    padding: 0.28rem 0.65rem;
    border-radius: 999px;
    cursor: pointer;
  }
  .appt-time-notice button:hover {
    background: var(--brand-soft);
  }

  /* Notes & Actions section */
  .appt-notes-card {
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: var(--radius-lg);
    padding: 1.1rem 1.25rem 1.25rem;
    margin-top: 1rem;
    box-shadow: var(--shadow-xs, 0 1px 2px rgba(12, 18, 16, 0.04));
    text-align: left;
  }
  .appt-notes-card textarea {
    width: 100%;
    resize: vertical;
  }
  .appt-form-actions {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    margin-top: 1.15rem;
    padding-top: 1rem;
    border-top: 1px solid var(--line);
  }

  /* Focus ring consistency */
  .appt-pet-toggle:focus-visible,
  .appt-cal-day:focus-visible,
  .appt-cal-nav-btn:focus-visible,
  .appt-quick-chip:focus-visible,
  .appt-slot-btn:focus-visible,
  .appt-any-btn:focus-visible {
    outline: none;
    border-color: var(--brand);
    box-shadow: 0 0 0 3px var(--brand-ring);
  }

  /* Responsive */
  @media (max-width: 780px) {
    .appt-schedule-body {
      grid-template-columns: 1fr;
    }
    .appt-cal-pane {
      border-right: 0;
      border-bottom: 1px solid var(--line);
    }
  }
  @media (max-width: 580px) {
    .appt-pet-selector-head,
    .appt-pet-selector-body,
    .appt-pet-head,
    .appt-schedule-head,
    .appt-cal-pane,
    .appt-time-pane,
    .appt-notes-card {
      padding-left: 0.95rem;
      padding-right: 0.95rem;
    }
    .appt-pet-toggle {
      flex: 1 1 140px;
      min-width: 0;
    }
    .appt-req label.appt-svc-row {
      grid-template-columns: 20px minmax(0, 1fr);
      align-items: start;
      padding: 0.8rem 0.95rem;
      row-gap: 0.42rem;
    }
    .appt-req label.appt-svc-row input[type="checkbox"] {
      margin-top: 0.14rem;
    }
    .appt-svc-desc {
      white-space: normal;
      display: -webkit-box;
      -webkit-line-clamp: 2;
      -webkit-box-orient: vertical;
    }
    .appt-svc-meta {
      grid-column: 2;
      justify-content: flex-start;
      gap: 0.55rem;
    }
    .appt-svc-price {
      min-width: 0;
      text-align: left;
    }
    .appt-svc-dur {
      min-width: 0;
    }
    .appt-slot-grid {
      grid-template-columns: repeat(3, minmax(0, 1fr));
    }
    .appt-form-actions {
      flex-direction: column-reverse;
      align-items: stretch;
    }
    .appt-form-actions .btn {
      width: 100%;
      justify-content: center;
    }
  }
  .appt-pet-panel[hidden] {
    display: none !important;
  }
  .appt-pet-panel.is-panel-entering {
    animation: apptPanelSwap 220ms cubic-bezier(0.16, 1, 0.3, 1) both;
  }
  @keyframes apptPanelSwap {
    from {
      opacity: 0;
      transform: translateY(6px);
    }
    to {
      opacity: 1;
      transform: translateY(0);
    }
  }
  @media (prefers-reduced-motion: reduce) {
    .appt-svc-row,
    .appt-quick-chip,
    .appt-cal-day,
    .appt-slot-btn,
    .appt-any-btn,
    .appt-schedule-pill {
      transition: none;
    }
    .appt-pet-panel.is-panel-entering {
      animation: none;
    }
  }
</style>

<div class="appt-req">
  <a class="breadcrumb-link" href="/appointments"><span class="arrow-back" aria-hidden="true">&larr;</span> My appointment requests</a>

  <div class="page-header appt-req-header">
    <div>
      <h1 data-appt-heading><?= $isMedical ? 'Request a veterinary appointment' : 'Request a grooming appointment' ?></h1>
    </div>
    <div class="tabs" role="tablist" aria-label="Appointment service type">
      <a class="tab-link <?= $isMedical ? 'is-active' : '' ?>" href="/appointments/new?type=medical" role="tab" aria-selected="<?= $isMedical ? 'true' : 'false' ?>" data-appt-unit-tab="medical" <?= $isMedical ? 'aria-current="page"' : '' ?>>Veterinary Clinic</a>
      <a class="tab-link <?= !$isMedical ? 'is-active' : '' ?>" href="/appointments/new?type=grooming" role="tab" aria-selected="<?= !$isMedical ? 'true' : 'false' ?>" data-appt-unit-tab="grooming" <?= !$isMedical ? 'aria-current="page"' : '' ?>>Grooming Services</a>
    </div>
  </div>

  <?php if (!$pets): ?>
    <div class="card">
      <h3>No registered pets yet</h3>
      <p class="muted" style="margin-bottom: 1rem;">You need a registered pet before requesting an appointment.</p>
      <a class="btn" href="/pets/new">Add a pet</a>
    </div>
  <?php else: ?>
    <form method="post" action="/appointments" data-appointment-form data-appointment-type="<?= e($appointmentType) ?>" novalidate>
      <?= \App\Core\CSRF::field() ?>
      <input type="hidden" name="appointment_type" value="<?= e($appointmentType) ?>">

      <?php if (isset($errors['pets'])): ?>
        <div class="flash flash-error" role="alert"><?= e($errors['pets']) ?></div>
      <?php endif; ?>

      <section class="appt-pet-selector<?= isset($errors['pets']) ? ' has-error' : '' ?>" aria-labelledby="select-pets-heading" data-pet-selector>
        <div class="appt-pet-selector-head">
          <div>
            <h2 id="select-pets-heading">Select Pet(s)</h2>
          </div>
          <a class="action-link" href="/pets/new">+ Register another pet</a>
        </div>
        <div class="appt-pet-selector-body">
          <div class="appt-pet-toggle-grid" role="group" aria-label="Registered pets">
            <?php $unavailablePetNames = []; ?>
            <?php foreach ($pets as $p):
              $pid = (int)$p['pet_id'];
              $openVisitAny = $allOpenVisitsByPet[$pid] ?? null;
              $hasOpenVisit = ($openVisitAny !== null);
              if ($hasOpenVisit) {
                $unavailablePetNames[] = (string)$p['pet_name'] . ' (' . ((string)$openVisitAny['visit_status'] === 'AWAITING_TEST_RESULTS' ? 'Awaiting Lab Results' : 'In Progress') . ')';
              }
              $isUnavailable = ($isMedical && $hasOpenVisit);
              $isActivePet = !$isUnavailable && in_array($pid, $initialActivePetIds, true);
            ?>
              <button
                type="button"
                class="appt-pet-toggle<?= $isActivePet ? ' is-active' : '' ?><?= $isUnavailable ? ' is-unavailable' : '' ?>"
                data-pet-toggle="<?= $pid ?>"
                data-pet-name="<?= e($p['pet_name']) ?>"
                data-pet-species="<?= e($p['species']) ?>"
                data-has-open-visit="<?= $hasOpenVisit ? '1' : '0' ?>"
                aria-pressed="<?= $isActivePet ? 'true' : 'false' ?>"
                <?= $isUnavailable ? 'disabled title="This pet currently has an open veterinary visit"' : '' ?>
              >
                <span class="appt-pet-check" aria-hidden="true">
                  <svg viewBox="0 0 14 14" fill="none" stroke="currentColor" stroke-width="2.2">
                    <path d="M2.8 7.3L5.6 10.1L11.2 4.2" stroke-linecap="round" stroke-linejoin="round"></path>
                  </svg>
                </span>
                <span class="appt-pet-toggle-info">
                  <span class="appt-pet-toggle-name"><?= e($p['pet_name']) ?></span>
                  <span class="appt-pet-toggle-sub" data-pet-pill-meta="<?= $pid ?>"<?= $isUnavailable ? ' style="color:#b45309;font-weight:600;"' : '' ?>><?= $isUnavailable ? 'Unavailable · Active Visit Open' : e($p['species']) ?></span>
                </span>
              </button>
            <?php endforeach; ?>
          </div>
          <?php if ($unavailablePetNames !== []): ?>
            <div class="appt-pet-unavail-note" data-pet-unavail-note role="status"<?= $isMedical ? '' : ' hidden' ?>>
              <strong>Unavailable for new veterinary booking:</strong> <?= e(implode(', ', $unavailablePetNames)) ?>.
              This patient currently has an open clinical visit (In Progress or Awaiting Lab Results). Close or finalize the active visit before booking a new veterinary appointment.
            </div>
          <?php endif; ?>
          <div class="appt-pet-selector-errors" data-pet-errors hidden>
            <div class="field-error" role="alert" data-pet-client-error hidden></div>
          </div>
        </div>
      </section>

      <div class="selection-summary-bar" aria-live="polite" data-summary-bar<?= (!$isMedical && $hasInitialActivePets) ? '' : ' hidden' ?>>
        <strong data-appointment-summary>Select at least one grooming service for your selected pet(s) below.</strong>
      </div>

      <div class="appt-services-empty" data-services-empty<?= $hasInitialActivePets ? ' hidden' : '' ?>>
        <?= $isMedical ? 'Select one or more pets above to provide the reason for visit.' : 'Select one or more pets above to choose grooming services.' ?>
      </div>

      <?php foreach ($pets as $p):
        $pid = (int)$p['pet_id'];
        $isActivePet = in_array($pid, $initialActivePetIds, true);
        $oldReasonVal = (string)($oldPetReasons[$pid] ?? '');
      ?>
        <fieldset class="appt-pet-card" data-pet-card="<?= $pid ?>" data-pet-name="<?= e($p['pet_name']) ?>"<?= $isActivePet ? '' : ' hidden' ?>>
          <legend class="sr-only"><?= e($p['pet_name']) ?> (<?= e($p['species']) ?>) <?= $isMedical ? 'reason for visit' : 'services' ?></legend>
          <div class="appt-pet-head">
            <div class="appt-pet-ident">
              <span class="appt-pet-name"><?= e($p['pet_name']) ?></span>
              <span class="appt-pet-species"><?= e($p['species']) ?></span>
            </div>
            <div class="appt-pet-head-actions">
              <?php if ($isMedical): ?>
                <span class="appt-pet-count<?= trim($oldReasonVal) !== '' ? ' has-selection' : '' ?>" data-pet-badge="<?= $pid ?>"><?= trim($oldReasonVal) !== '' ? 'Reason added' : 'Reason required' ?></span>
              <?php else: ?>
                <span class="appt-pet-count" data-pet-badge="<?= $pid ?>">0 selected</span>
              <?php endif; ?>
              <?php if (count($pets) > 1): ?>
                <button type="button" class="appt-pet-remove" data-pet-remove="<?= $pid ?>" aria-label="Remove <?= e($p['pet_name']) ?> from this appointment">Remove</button>
              <?php endif; ?>
            </div>
          </div>
          <div class="appt-pet-panel" data-pet-panel="medical" style="padding: 1rem 1.2rem;"<?= $isMedical ? '' : ' hidden' ?>>
            <input type="hidden" name="selected_pets[]" value="<?= $pid ?>" data-pet-selected-input <?= ($isMedical && $isActivePet) ? '' : 'disabled' ?>>
            <div class="field" style="margin:0;">
              <label for="pet-reason-<?= $pid ?>" style="display:block;margin-bottom:0.35rem;font-weight:600;">
                Reason for Visit <span style="color:#dc2626;">*</span>
              </label>
              <textarea
                id="pet-reason-<?= $pid ?>"
                name="pet_reasons[<?= $pid ?>]"
                rows="3"
                maxlength="500"
                placeholder="Describe symptoms, reason for checkup, or concerns for <?= e($p['pet_name']) ?>..."
                data-pet-reason-input="<?= $pid ?>"
                <?= ($isMedical && $isActivePet) ? 'required' : 'disabled' ?>
                style="width:100%;"
              ><?= e($oldReasonVal) ?></textarea>
              <p class="caption muted" style="margin:0.35rem 0 0;">Our veterinary team will assess <?= e($p['pet_name']) ?> and determine any necessary exams, tests, or treatments during the visit.</p>
            </div>
          </div>
          <div class="appt-pet-panel appt-svc-list" data-pet-panel="grooming"<?= !$isMedical ? '' : ' hidden' ?>>
            <?php foreach ($services as $s):
              $sid = (int)$s['service_id'];
              $isChecked = in_array($sid, $selected[$pid] ?? [], true);
              $descInfo = $formatServiceDesc($s['description'] ?? '');
              $mins = (int)$s['estimated_duration_minutes'];
            ?>
              <label class="appt-svc-row<?= $isChecked ? ' is-selected' : '' ?>">
                <input
                  type="checkbox"
                  name="pets[<?= $pid ?>][]"
                  value="<?= $sid ?>"
                  data-pet-id="<?= $pid ?>"
                  data-price="<?= (float)$s['base_price'] ?>"
                  data-mins="<?= $mins ?>"
                  <?= $isChecked ? 'checked' : '' ?>
                  <?= (!$isMedical && $isActivePet) ? '' : 'disabled' ?>
                >
                <span class="appt-svc-body">
                  <span class="appt-svc-name"><?= e($s['service_name']) ?></span>
                  <?php if ($descInfo['short'] !== ''): ?>
                    <span class="appt-svc-desc" title="<?= e($descInfo['full']) ?>"><?= e($descInfo['short']) ?></span>
                  <?php endif; ?>
                </span>
                <span class="appt-svc-meta">
                  <span class="appt-svc-dur" aria-label="<?= $mins ?> minutes">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                      <circle cx="8" cy="8" r="6.25"></circle>
                      <path d="M8 4.6V8l2.2 1.4" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                    <?= $mins ?> min
                  </span>
                  <span class="appt-svc-price"><?= money($s['base_price']) ?></span>
                </span>
              </label>
            <?php endforeach; ?>
          </div>
        </fieldset>
      <?php endforeach; ?>

      <section
        class="appt-schedule-card<?= (isset($errors['preferred_date']) || isset($errors['preferred_time'])) ? ' has-error' : '' ?>"
        aria-labelledby="preferred-schedule-heading"
        data-schedule-picker
        data-schedule-config='<?= e(json_encode($scheduleConfig, JSON_UNESCAPED_SLASHES)) ?>'
      >
        <input type="hidden" id="preferred_date" name="preferred_date" value="<?= e($oldDate) ?>">
        <input type="hidden" id="preferred_time" name="preferred_time" value="<?= e($oldTime) ?>">

        <div class="appt-schedule-head">
          <div class="appt-schedule-title-wrap">
            <h2 id="preferred-schedule-heading">Preferred Schedule</h2>
          </div>
          <div class="appt-schedule-pill" data-schedule-pill aria-live="polite">
            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
              <rect x="2" y="3" width="12" height="11" rx="2"></rect>
              <path d="M5 1.75v2.5M11 1.75v2.5M2 6.5h12" stroke-linecap="round"></path>
            </svg>
            <span data-schedule-pill-text>Select a date</span>
          </div>
        </div>

        <div class="appt-schedule-errors" data-schedule-errors<?= (isset($errors['preferred_date']) || isset($errors['preferred_time'])) ? '' : ' hidden' ?>>
          <?php if (isset($errors['preferred_date'])): ?>
            <div class="field-error" role="alert"><?= e($errors['preferred_date']) ?></div>
          <?php endif; ?>
          <?php if (isset($errors['preferred_time'])): ?>
            <div class="field-error" role="alert"><?= e($errors['preferred_time']) ?></div>
          <?php endif; ?>
          <div class="field-error" role="alert" data-schedule-client-error hidden></div>
        </div>

        <div class="appt-schedule-body">
          <div class="appt-cal-pane">
            <div class="appt-quick-dates" data-quick-dates role="group" aria-label="Quick date shortcuts"></div>

            <div class="appt-cal-nav">
              <span class="appt-cal-month" data-cal-month-label></span>
              <div class="appt-cal-arrows">
                <button type="button" class="appt-cal-nav-btn" data-cal-prev aria-label="Previous month">
                  <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                    <path d="M9.8 3.5L5.3 8l4.5 4.5" stroke-linecap="round" stroke-linejoin="round"></path>
                  </svg>
                </button>
                <button type="button" class="appt-cal-nav-btn" data-cal-next aria-label="Next month">
                  <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                    <path d="M6.2 3.5L10.7 8l-4.5 4.5" stroke-linecap="round" stroke-linejoin="round"></path>
                  </svg>
                </button>
              </div>
            </div>

            <div class="appt-cal-weekdays" aria-hidden="true">
              <span>Sun</span><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span>
            </div>
            <div class="appt-cal-days" data-cal-days role="grid" aria-label="Select preferred date"></div>
          </div>

          <div class="appt-time-pane">
            <div class="appt-time-head">
              <div class="appt-time-heading">
                <strong>Preferred Time</strong>
                <span class="label-optional">Optional</span>
              </div>
              <div class="appt-time-head-right">
                <span class="appt-hours-badge" data-operating-hours-badge title="Business operating hours">10:00 AM – 6:00 PM</span>
                <button type="button" class="appt-any-btn is-selected" data-slot-any aria-pressed="true">Any time</button>
              </div>
            </div>

            <div class="appt-arcade-stage is-standby" data-arcade-stage>
              <div class="appt-arcade-reels" role="group" aria-label="Specific appointment time selector">
                <!-- Hour Column (01 - 12) -->
                <div class="appt-drum-col" data-drum-col="hour">
                  <button type="button" class="appt-drum-step" data-drum-step="hour:1" aria-label="Increase hour">
                    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 10l4-4 4 4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                  </button>
                  <div class="appt-drum-window" tabindex="0" role="spinbutton" aria-label="Hour" aria-valuemin="1" aria-valuemax="12" aria-valuenow="10" data-drum-window="hour">
                    <div class="appt-drum-highlight" aria-hidden="true"></div>
                    <div class="appt-drum-track" data-drum-track="hour">
                      <span class="appt-drum-neighbor" data-drum-prev="hour">09</span>
                      <span class="appt-drum-val" data-drum-val="hour">10</span>
                      <span class="appt-drum-neighbor" data-drum-next="hour">11</span>
                    </div>
                  </div>
                  <button type="button" class="appt-drum-step" data-drum-step="hour:-1" aria-label="Decrease hour">
                    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 6l4 4 4-4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                  </button>
                  <span class="appt-drum-label">Hour</span>
                </div>

                <span class="appt-arcade-colon" aria-hidden="true">:</span>

                <!-- Minute Column (00 - 59) -->
                <div class="appt-drum-col" data-drum-col="minute">
                  <button type="button" class="appt-drum-step" data-drum-step="minute:1" aria-label="Increase minute">
                    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 10l4-4 4 4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                  </button>
                  <div class="appt-drum-window" tabindex="0" role="spinbutton" aria-label="Minute" aria-valuemin="0" aria-valuemax="59" aria-valuenow="0" data-drum-window="minute">
                    <div class="appt-drum-highlight" aria-hidden="true"></div>
                    <div class="appt-drum-track" data-drum-track="minute">
                      <span class="appt-drum-neighbor" data-drum-prev="minute">59</span>
                      <span class="appt-drum-val" data-drum-val="minute">00</span>
                      <span class="appt-drum-neighbor" data-drum-next="minute">01</span>
                    </div>
                  </div>
                  <button type="button" class="appt-drum-step" data-drum-step="minute:-1" aria-label="Decrease minute">
                    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 6l4 4 4-4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                  </button>
                  <span class="appt-drum-label">Min</span>
                </div>

                <!-- AM / PM Column -->
                <div class="appt-drum-col is-period" data-drum-col="period">
                  <button type="button" class="appt-drum-step" data-drum-step="period:1" aria-label="Toggle AM or PM">
                    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 10l4-4 4 4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                  </button>
                  <div class="appt-drum-window" tabindex="0" role="spinbutton" aria-label="AM or PM" aria-valuetext="AM" data-drum-window="period">
                    <div class="appt-drum-highlight" aria-hidden="true"></div>
                    <div class="appt-drum-track" data-drum-track="period">
                      <span class="appt-drum-neighbor" data-drum-prev="period">PM</span>
                      <span class="appt-drum-val" data-drum-val="period">AM</span>
                      <span class="appt-drum-neighbor" data-drum-next="period">PM</span>
                    </div>
                  </div>
                  <button type="button" class="appt-drum-step" data-drum-step="period:-1" aria-label="Toggle AM or PM">
                    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 6l4 4 4-4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                  </button>
                  <span class="appt-drum-label">AM / PM</span>
                </div>
              </div>
              <p class="appt-arcade-hint" data-arcade-hint>Click any column and type, scroll, or use arrows</p>
            </div>
          </div>
        </div>
      </section>

      <div class="appt-notes-card">
        <div class="field" style="margin:0">
          <div class="field-label-row">
            <label for="notes" style="margin:0">Notes</label>
            <span class="label-optional">Optional</span>
          </div>
          <textarea id="notes" name="notes" rows="3" maxlength="1000" placeholder="Any special coat, temperament, or handling notes..."><?= e($oldNotes) ?></textarea>
          <?php if (isset($errors['notes'])): ?>
            <div class="field-error"><?= e($errors['notes']) ?></div>
          <?php endif; ?>
        </div>

        <input type="hidden" name="payment_method" id="grooming-payment-method-input" value="<?= e($oldPaymentMethod) ?>"<?= $isMedical ? ' disabled' : '' ?>>
        <?php if (!$isMedical && isset($errors['payment_method'])): ?>
          <div class="field-error" style="margin-bottom: 0.75rem;"><?= e($errors['payment_method']) ?></div>
        <?php endif; ?>

        <div class="appt-form-actions">
          <a class="btn secondary" href="/appointments">Cancel</a>
          <button class="btn" type="submit">Submit request</button>
        </div>
      </div>
    </form>

    <dialog class="modal modal-checkout-flow" id="grooming-payment-modal" aria-labelledby="gpay-modal-title">
      <div class="modal-head">
        <h3 id="gpay-modal-title">Payment Method &middot; Grooming Services</h3>
        <button type="button" class="btn ghost btn-sm" data-gpay-close aria-label="Close payment method dialog">Close</button>
      </div>
      <div class="modal-body">
        <div class="co-step">
          <div class="co-pay-summary-bar">
            <span class="caption" data-gpay-summary-label>Grooming appointment</span>
            <strong class="price tabular" data-gpay-summary-total>₱0.00</strong>
          </div>

          <p class="co-pay-prompt">Choose your payment method</p>

          <div class="co-pay-options" role="radiogroup" aria-label="Payment method">
            <?php if ($cashEnabled): ?>
              <button
                type="button"
                class="co-pay-option"
                role="radio"
                aria-checked="false"
                data-gpay-option="cash"
              >
                <span class="co-pay-option-main">
                  <strong>Cash (Pay at Salon)</strong>
                  <span class="caption">Pay in cash at the grooming salon counter</span>
                </span>
                <span class="co-pay-radio-dot" aria-hidden="true"></span>
              </button>
            <?php endif; ?>

            <button
              type="button"
              class="co-pay-option <?= $gcashAvailable ? '' : 'is-disabled' ?>"
              role="radio"
              aria-checked="false"
              aria-disabled="<?= $gcashAvailable ? 'false' : 'true' ?>"
              data-gpay-option="gcash"
              <?= $gcashAvailable ? '' : 'disabled' ?>
            >
              <span class="co-pay-option-main">
                <strong>GCash</strong>
                <?php if ($gcashAvailable): ?>
                  <span class="caption">Online wallet payment</span>
                <?php elseif (!$gcashEnabled): ?>
                  <span class="co-pay-unregistered">Not enabled by Grooming Services</span>
                <?php else: ?>
                  <span class="co-pay-unregistered">No account registered</span>
                <?php endif; ?>
              </span>
              <span class="co-pay-radio-dot" aria-hidden="true"></span>
            </button>

            <button
              type="button"
              class="co-pay-option <?= $mayaAvailable ? '' : 'is-disabled' ?>"
              role="radio"
              aria-checked="false"
              aria-disabled="<?= $mayaAvailable ? 'false' : 'true' ?>"
              data-gpay-option="maya"
              <?= $mayaAvailable ? '' : 'disabled' ?>
            >
              <span class="co-pay-option-main">
                <strong>Maya</strong>
                <?php if ($mayaAvailable): ?>
                  <span class="caption">Online wallet payment</span>
                <?php elseif (!$mayaEnabled): ?>
                  <span class="co-pay-unregistered">Not enabled by Grooming Services</span>
                <?php else: ?>
                  <span class="co-pay-unregistered">No account registered</span>
                <?php endif; ?>
              </span>
              <span class="co-pay-radio-dot" aria-hidden="true"></span>
            </button>
          </div>

          <div class="flash flash-error" data-gpay-error role="alert" hidden></div>

          <div class="co-foot co-foot-split">
            <button type="button" class="btn secondary" data-gpay-close>Back</button>
            <button type="button" class="btn co-primary-btn" data-gpay-confirm disabled>Confirm</button>
          </div>
        </div>
      </div>
    </dialog>
  <?php endif; ?>
</div>

<script>
(function () {
  'use strict';

  var unitTabs = document.querySelectorAll('[data-appt-unit-tab]');
  var headingEl = document.querySelector('[data-appt-heading]');
  var form = document.querySelector('[data-appointment-form]');
  if (!form) {
    unitTabs.forEach(function (tab) {
      tab.addEventListener('click', function (ev) {
        ev.preventDefault();
        var nextType = tab.getAttribute('data-appt-unit-tab') === 'medical' ? 'medical' : 'grooming';
        var nextMedical = nextType === 'medical';
        unitTabs.forEach(function (t) {
          var sel = t.getAttribute('data-appt-unit-tab') === nextType;
          t.classList.toggle('is-active', sel);
          t.setAttribute('aria-selected', sel ? 'true' : 'false');
          if (sel) t.setAttribute('aria-current', 'page');
          else t.removeAttribute('aria-current');
        });
        var nextHeading = nextMedical ? 'Request a veterinary appointment' : 'Request a grooming appointment';
        if (headingEl) headingEl.textContent = nextHeading;
        document.title = nextHeading;
        try {
          if (window.history && typeof window.history.replaceState === 'function') {
            window.history.replaceState(null, '', '/appointments/new?type=' + nextType);
          }
        } catch (e) {}
      });
    });
    return;
  }

  // ---- Pet-first selection & per-pet service/reason sync ---------------
  var isMedical = form.getAttribute('data-appointment-type') === 'medical';
  var apptTypeInput = form.querySelector('input[name="appointment_type"]');
  var petSelector = form.querySelector('[data-pet-selector]');
  var petUnavailNote = form.querySelector('[data-pet-unavail-note]');
  var petErrorsWrap = form.querySelector('[data-pet-errors]');
  var petClientErrEl = form.querySelector('[data-pet-client-error]');
  var summaryBar = form.querySelector('[data-summary-bar]');
  var servicesEmptyEl = form.querySelector('[data-services-empty]');

  function clearPetClientError() {
    if (petClientErrEl) {
      petClientErrEl.textContent = '';
      petClientErrEl.setAttribute('hidden', 'hidden');
    }
    if (petErrorsWrap) petErrorsWrap.setAttribute('hidden', 'hidden');
    if (petSelector) petSelector.classList.remove('has-error');
  }

  function showPetClientError(msg) {
    if (petClientErrEl) {
      petClientErrEl.textContent = msg;
      petClientErrEl.removeAttribute('hidden');
    }
    if (petErrorsWrap) petErrorsWrap.removeAttribute('hidden');
    if (petSelector) petSelector.classList.add('has-error');
  }

  function getActivePetCards() {
    var active = [];
    form.querySelectorAll('[data-pet-card]').forEach(function (card) {
      if (!card.hasAttribute('hidden')) active.push(card);
    });
    return active;
  }

  function syncPetSelectionUI() {
    var activeCount = 0;
    form.querySelectorAll('[data-pet-card]').forEach(function (card) {
      var petId = card.getAttribute('data-pet-card');
      var pillBtn = form.querySelector('[data-pet-toggle="' + petId + '"]');
      var pillMeta = form.querySelector('[data-pet-pill-meta="' + petId + '"]');
      var species = pillBtn ? (pillBtn.getAttribute('data-pet-species') || '') : '';
      var hasOpenVisit = pillBtn ? (pillBtn.getAttribute('data-has-open-visit') === '1') : false;
      var isUnavailable = isMedical && hasOpenVisit;

      if (isUnavailable && !card.hasAttribute('hidden')) {
        card.setAttribute('hidden', 'hidden');
      }
      var isActive = !isUnavailable && !card.hasAttribute('hidden');
      if (isActive) activeCount += 1;

      var badge = card.querySelector('[data-pet-badge="' + petId + '"]');
      var medPanel = card.querySelector('[data-pet-panel="medical"]');
      var groomPanel = card.querySelector('[data-pet-panel="grooming"]');
      var reasonEl = card.querySelector('[data-pet-reason-input]');
      var selInput = card.querySelector('[data-pet-selected-input]');
      var boxes = card.querySelectorAll('input[type="checkbox"][data-pet-id]');

      if (medPanel) {
        if (isMedical) medPanel.removeAttribute('hidden');
        else medPanel.setAttribute('hidden', 'hidden');
      }
      if (groomPanel) {
        if (isMedical) groomPanel.setAttribute('hidden', 'hidden');
        else groomPanel.removeAttribute('hidden');
      }

      if (selInput) selInput.disabled = !(isMedical && isActive);
      if (reasonEl) {
        reasonEl.disabled = !(isMedical && isActive);
        reasonEl.required = Boolean(isMedical && isActive);
      }

      if (pillBtn) {
        pillBtn.classList.toggle('is-unavailable', isUnavailable);
        pillBtn.disabled = isUnavailable;
        if (isUnavailable) {
          pillBtn.setAttribute('title', 'This pet currently has an open veterinary visit');
        } else {
          pillBtn.removeAttribute('title');
        }
        pillBtn.classList.toggle('is-active', isActive);
        pillBtn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
      }

      if (isMedical) {
        boxes.forEach(function (cb) {
          cb.disabled = true;
        });
        var hasReason = reasonEl ? reasonEl.value.trim().length > 0 : false;
        if (badge) {
          badge.textContent = hasReason ? 'Reason added' : 'Reason required';
          badge.classList.toggle('has-selection', hasReason);
        }
        if (pillMeta) {
          if (isUnavailable) {
            pillMeta.textContent = 'Unavailable · Active Visit Open';
            pillMeta.style.color = '#b45309';
            pillMeta.style.fontWeight = '600';
          } else {
            pillMeta.style.color = '';
            pillMeta.style.fontWeight = '';
            pillMeta.textContent = !isActive ? species : (hasReason ? (species + ' · Reason added') : (species + ' · Selected'));
          }
        }
      } else {
        var count = 0;
        var mins = 0;
        boxes.forEach(function (cb) {
          cb.disabled = !isActive;
          var row = cb.closest('.appt-svc-row');
          if (row) row.classList.toggle('is-selected', cb.checked);
          if (cb.checked) {
            count += 1;
            mins += parseInt(cb.getAttribute('data-mins') || '0', 10);
          }
        });
        if (badge) {
          badge.textContent = count === 0 ? '0 selected' : count + ' selected · ' + mins + ' min';
          badge.classList.toggle('has-selection', count > 0);
        }
        if (pillMeta) {
          pillMeta.style.color = '';
          pillMeta.style.fontWeight = '';
          if (!isActive) {
            pillMeta.textContent = species;
          } else if (count > 0) {
            pillMeta.textContent = species + ' · ' + count + ' service' + (count === 1 ? '' : 's');
          } else {
            pillMeta.textContent = species + ' · Selected';
          }
        }
      }
    });

    if (petUnavailNote) {
      if (isMedical) petUnavailNote.removeAttribute('hidden');
      else petUnavailNote.setAttribute('hidden', 'hidden');
    }

    if (summaryBar) {
      if (!isMedical && activeCount > 0) {
        summaryBar.removeAttribute('hidden');
      } else {
        summaryBar.setAttribute('hidden', 'hidden');
      }
    }
    if (servicesEmptyEl) {
      servicesEmptyEl.textContent = isMedical
        ? 'Select one or more pets above to provide the reason for visit.'
        : 'Select one or more pets above to choose grooming services.';
      if (activeCount > 0) {
        servicesEmptyEl.setAttribute('hidden', 'hidden');
      } else {
        servicesEmptyEl.removeAttribute('hidden');
      }
    }
  }

  function setPetActive(petId, shouldActivate) {
    var card = form.querySelector('[data-pet-card="' + petId + '"]');
    if (!card) return;
    if (shouldActivate) {
      card.removeAttribute('hidden');
    } else {
      card.setAttribute('hidden', 'hidden');
      var boxes = card.querySelectorAll('input[type="checkbox"][data-pet-id]');
      var changed = false;
      boxes.forEach(function (cb) {
        if (cb.checked) {
          cb.checked = false;
          changed = true;
          cb.dispatchEvent(new Event('change', { bubbles: true }));
        }
      });
      if (!changed) {
        syncPetSelectionUI();
      }
    }
    clearPetClientError();
    syncPetSelectionUI();
  }

  form.querySelectorAll('[data-pet-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var petId = btn.getAttribute('data-pet-toggle');
      var card = form.querySelector('[data-pet-card="' + petId + '"]');
      if (!card) return;
      var currentlyActive = !card.hasAttribute('hidden');
      setPetActive(petId, !currentlyActive);
    });
  });

  form.querySelectorAll('[data-pet-remove]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var petId = btn.getAttribute('data-pet-remove');
      setPetActive(petId, false);
    });
  });

  form.querySelectorAll('input[type="checkbox"][data-pet-id]').forEach(function (cb) {
    cb.addEventListener('change', function () {
      clearPetClientError();
      syncPetSelectionUI();
    });
  });
  form.querySelectorAll('[data-pet-reason-input]').forEach(function (ta) {
    ta.addEventListener('input', function () {
      clearPetClientError();
      syncPetSelectionUI();
    });
  });
  syncPetSelectionUI();

  // ---- Apple Calendar & Clock Inspired Preferred Schedule Picker ------
  var picker = form.querySelector('[data-schedule-picker]');
  if (!picker) return;

  var cfg = {};
  try {
    cfg = JSON.parse(picker.getAttribute('data-schedule-config') || '{}');
  } catch (e) {
    cfg = {};
  }

  var dateInput = document.getElementById('preferred_date');
  var timeInput = document.getElementById('preferred_time');
  var quickDatesEl = picker.querySelector('[data-quick-dates]');
  var monthLabelEl = picker.querySelector('[data-cal-month-label]');
  var prevBtn = picker.querySelector('[data-cal-prev]');
  var nextBtn = picker.querySelector('[data-cal-next]');
  var daysEl = picker.querySelector('[data-cal-days]');
  var operatingHoursBadgeEl = picker.querySelector('[data-operating-hours-badge]');
  var arcadeStageEl = picker.querySelector('[data-arcade-stage]');
  var arcadeHintEl = picker.querySelector('[data-arcade-hint]');
  var anyTimeBtn = picker.querySelector('[data-slot-any]');
  var reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var pillEl = picker.querySelector('[data-schedule-pill]');
  var pillTextEl = picker.querySelector('[data-schedule-pill-text]');
  var errorsWrap = picker.querySelector('[data-schedule-errors]');
  var clientErrEl = picker.querySelector('[data-schedule-client-error]');

  var MONTH_NAMES = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  var MONTH_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var WEEKDAY_SHORT = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
  var WEEKDAY_LONG = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

  function pad2(n) {
    return n < 10 ? '0' + n : String(n);
  }

  function formatYmd(d) {
    return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate());
  }

  function parseYmd(str) {
    if (!str || !/^\d{4}-\d{2}-\d{2}$/.test(str)) return null;
    var parts = str.split('-');
    var y = parseInt(parts[0], 10);
    var m = parseInt(parts[1], 10) - 1;
    var day = parseInt(parts[2], 10);
    var dt = new Date(y, m, day);
    if (dt.getFullYear() !== y || dt.getMonth() !== m || dt.getDate() !== day) return null;
    return dt;
  }

  function addDays(d, delta) {
    return new Date(d.getFullYear(), d.getMonth(), d.getDate() + delta);
  }

  function isoDayOfWeek(d) {
    var jsDay = d.getDay(); // 0=Sun..6=Sat
    return jsDay === 0 ? 7 : jsDay; // 1=Mon..7=Sun
  }

  function timeToMinutes(hhmm) {
    if (!hhmm || !/^\d{2}:\d{2}$/.test(hhmm)) return null;
    var p = hhmm.split(':');
    return parseInt(p[0], 10) * 60 + parseInt(p[1], 10);
  }

  function minutesToHhmm(totalMins) {
    return pad2(Math.floor(totalMins / 60)) + ':' + pad2(totalMins % 60);
  }

  function formatTime12(hhmm) {
    var mins = timeToMinutes(hhmm);
    if (mins === null) return hhmm;
    var h24 = Math.floor(mins / 60);
    var m = mins % 60;
    var suffix = h24 >= 12 ? 'PM' : 'AM';
    var h12 = h24 % 12;
    if (h12 === 0) h12 = 12;
    return h12 + ':' + pad2(m) + ' ' + suffix;
  }

  var todayObj = parseYmd(cfg.today) || new Date();
  todayObj = new Date(todayObj.getFullYear(), todayObj.getMonth(), todayObj.getDate());
  var todayStr = formatYmd(todayObj);
  var tomorrowStr = formatYmd(addDays(todayObj, 1));
  var maxMonthDate = new Date(todayObj.getFullYear(), todayObj.getMonth() + 12, 1);

  var opHours = cfg.operatingHours || {};
  var defaultOpen = cfg.defaultOpen || '09:00';
  var defaultClose = cfg.defaultClose || '18:00';
  var stepMins = parseInt(cfg.slotStepMinutes, 10) || 30;

  function getDaySchedule(dateObj) {
    var dow = isoDayOfWeek(dateObj);
    var rule = opHours[dow] || opHours[String(dow)] || null;
    if (!rule) {
      return { isOpen: true, open: defaultOpen, close: defaultClose };
    }
    return {
      isOpen: Boolean(rule.is_open),
      open: rule.open_time || defaultOpen,
      close: rule.close_time || defaultClose
    };
  }

  function isDateBookable(dateObj) {
    if (dateObj < todayObj) return false;
    return getDaySchedule(dateObj).isOpen;
  }

  function getSlotsForDate(dateObj) {
    var sched = getDaySchedule(dateObj);
    if (!sched.isOpen) return [];
    var start = timeToMinutes(sched.open);
    var end = timeToMinutes(sched.close);
    if (start === null) start = 9 * 60;
    if (end === null || end <= start) end = 18 * 60;
    var slots = [];
    for (var m = start; m <= end - stepMins; m += stepMins) {
      slots.push(minutesToHhmm(m));
    }
    return slots;
  }

  function isSlotPastForDate(hhmm, dateStr) {
    if (dateStr !== todayStr) return false;
    var now = new Date();
    var localToday = formatYmd(now);
    if (localToday !== todayStr) return false;
    var slotMins = timeToMinutes(hhmm);
    if (slotMins === null) return false;
    var cutoff = now.getHours() * 60 + now.getMinutes() + 15;
    return slotMins < cutoff;
  }

  function findNextOpenDate(startDateObj) {
    for (var i = 0; i < 60; i++) {
      var candidate = addDays(startDateObj, i);
      if (isDateBookable(candidate)) return candidate;
    }
    return startDateObj;
  }

  // State
  var selectedDate = '';
  var selectedTime = '';

  var parsedInitialDate = parseYmd(cfg.initialDate || (dateInput ? dateInput.value : ''));
  if (parsedInitialDate && parsedInitialDate >= todayObj) {
    selectedDate = formatYmd(parsedInitialDate);
  }
  var rawInitialTime = (cfg.initialTime || (timeInput ? timeInput.value : '') || '').trim();
  if (/^([01]\d|2[0-3]):[0-5]\d$/.test(rawInitialTime)) {
    selectedTime = rawInitialTime;
  }

  var viewAnchor = parsedInitialDate && parsedInitialDate >= todayObj ? parsedInitialDate : todayObj;
  var viewYear = viewAnchor.getFullYear();
  var viewMonth = viewAnchor.getMonth();

  function clearClientError() {
    if (clientErrEl) {
      clientErrEl.textContent = '';
      clientErrEl.setAttribute('hidden', 'hidden');
    }
    var hasServerErr = errorsWrap && errorsWrap.querySelector('.field-error:not([data-schedule-client-error])');
    if (errorsWrap && !hasServerErr) {
      errorsWrap.setAttribute('hidden', 'hidden');
    }
    if (!hasServerErr) {
      picker.classList.remove('has-error');
    }
  }

  function showClientError(msg) {
    if (clientErrEl) {
      clientErrEl.textContent = msg;
      clientErrEl.removeAttribute('hidden');
    }
    if (errorsWrap) errorsWrap.removeAttribute('hidden');
    picker.classList.add('has-error');
  }

  function formatFriendlyDate(ymd) {
    var d = parseYmd(ymd);
    if (!d) return '';
    var shortDate = MONTH_SHORT[d.getMonth()] + ' ' + d.getDate();
    if (ymd === todayStr) return 'Today, ' + shortDate;
    if (ymd === tomorrowStr) return 'Tomorrow, ' + shortDate;
    var prefix = WEEKDAY_SHORT[d.getDay()] + ', ' + shortDate;
    if (d.getFullYear() !== todayObj.getFullYear()) {
      prefix += ', ' + d.getFullYear();
    }
    return prefix;
  }

  function syncHiddenInputsAndPill() {
    if (dateInput) dateInput.value = selectedDate;
    if (timeInput) timeInput.value = selectedTime;

    if (pillEl && pillTextEl) {
      if (!selectedDate) {
        pillEl.classList.remove('is-filled');
        pillTextEl.textContent = 'Select a date';
      } else {
        pillEl.classList.add('is-filled');
        var timePart = selectedTime ? formatTime12(selectedTime) : 'Any time';
        pillTextEl.textContent = formatFriendlyDate(selectedDate) + ' · ' + timePart;
      }
    }

    if (anyTimeBtn) {
      var isAny = selectedTime === '';
      anyTimeBtn.classList.toggle('is-selected', isAny);
      anyTimeBtn.setAttribute('aria-pressed', isAny ? 'true' : 'false');
    }
    if (arcadeStageEl) {
      var isActiveTime = selectedTime !== '';
      arcadeStageEl.classList.toggle('is-active', isActiveTime);
      arcadeStageEl.classList.toggle('is-standby', !isActiveTime);
    }
    if (arcadeHintEl) {
      arcadeHintEl.textContent = selectedTime
        ? 'Type directly, scroll, or use arrows to adjust'
        : 'Click any column and type, scroll, or use arrows';
    }
  }

  function renderQuickDates() {
    if (!quickDatesEl) return;
    quickDatesEl.innerHTML = '';
    var added = 0;
    for (var offset = 0; offset < 21 && added < 5; offset++) {
      var d = addDays(todayObj, offset);
      if (!isDateBookable(d)) continue;
      var ymd = formatYmd(d);
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'appt-quick-chip' + (selectedDate === ymd ? ' is-selected' : '');
      btn.setAttribute('aria-pressed', selectedDate === ymd ? 'true' : 'false');
      btn.setAttribute('data-quick-ymd', ymd);

      var topLabel = ymd === todayStr ? 'Today' : (ymd === tomorrowStr ? 'Tomorrow' : WEEKDAY_SHORT[d.getDay()]);
      var mainLabel = MONTH_SHORT[d.getMonth()] + ' ' + d.getDate();

      btn.innerHTML = '<span class="chip-top">' + topLabel + '</span><span class="chip-main">' + mainLabel + '</span>';
      btn.addEventListener('click', (function (targetYmd, targetDate) {
        return function () {
          selectDate(targetYmd, targetDate);
        };
      })(ymd, d));
      quickDatesEl.appendChild(btn);
      added++;
    }
  }

  function renderCalendar() {
    if (!daysEl || !monthLabelEl) return;
    monthLabelEl.textContent = MONTH_NAMES[viewMonth] + ' ' + viewYear;

    if (prevBtn) {
      var atMinMonth = viewYear < todayObj.getFullYear() || (viewYear === todayObj.getFullYear() && viewMonth <= todayObj.getMonth());
      prevBtn.disabled = atMinMonth;
    }
    if (nextBtn) {
      var atMaxMonth = viewYear > maxMonthDate.getFullYear() || (viewYear === maxMonthDate.getFullYear() && viewMonth >= maxMonthDate.getMonth());
      nextBtn.disabled = atMaxMonth;
    }

    daysEl.innerHTML = '';
    var firstOfMonth = new Date(viewYear, viewMonth, 1);
    var leadingBlanks = firstOfMonth.getDay();
    var totalDays = new Date(viewYear, viewMonth + 1, 0).getDate();

    for (var b = 0; b < leadingBlanks; b++) {
      var sp = document.createElement('span');
      sp.className = 'appt-cal-spacer';
      sp.setAttribute('aria-hidden', 'true');
      daysEl.appendChild(sp);
    }

    for (var day = 1; day <= totalDays; day++) {
      var d = new Date(viewYear, viewMonth, day);
      var ymd = formatYmd(d);
      var isPast = d < todayObj;
      var isOpen = getDaySchedule(d).isOpen;
      var isSelected = selectedDate === ymd;
      var isToday = ymd === todayStr;

      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'appt-cal-day';
      if (isToday) btn.classList.add('is-today');
      if (isSelected) btn.classList.add('is-selected');
      if (!isPast && !isOpen) btn.classList.add('is-closed');
      btn.textContent = String(day);
      btn.setAttribute('data-cal-ymd', ymd);
      btn.setAttribute('aria-label', WEEKDAY_LONG[d.getDay()] + ', ' + MONTH_NAMES[viewMonth] + ' ' + day + ', ' + viewYear + (!isOpen ? ' (Closed)' : ''));
      btn.setAttribute('aria-pressed', isSelected ? 'true' : 'false');

      if (isPast || !isOpen) {
        btn.disabled = true;
        if (!isPast && !isOpen) btn.title = 'Closed';
      } else {
        btn.addEventListener('click', (function (targetYmd, targetDate) {
          return function () {
            selectDate(targetYmd, targetDate);
          };
        })(ymd, d));
      }

      daysEl.appendChild(btn);
    }
  }

  // ---- Casino-Arcade Rolling Drum State & Blur-Spin Animation ---------
  var drumHour = 10;
  var drumMinute = 0;
  var drumPeriod = 'AM';
  var drumActiveAnim = { hour: null, minute: null, period: null };
  var typeBuffer = { hour: '', minute: '' };
  var typeTimers = { hour: null, minute: null };

  function hhmmToDrumParts(hhmm) {
    var m = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(String(hhmm || ''));
    if (!m) return { hour: 10, minute: 0, period: 'AM' };
    var h24 = parseInt(m[1], 10);
    var min = parseInt(m[2], 10);
    var period = h24 >= 12 ? 'PM' : 'AM';
    var h12 = h24 % 12;
    if (h12 === 0) h12 = 12;
    return { hour: h12, minute: min, period: period };
  }

  function drumPartsToHhmm(h12, min, period) {
    var h24 = h12 % 12;
    if (period === 'PM') h24 += 12;
    return pad2(h24) + ':' + pad2(min);
  }

  function initDrumFromTime(hhmm) {
    var p = hhmmToDrumParts(hhmm);
    drumHour = p.hour;
    drumMinute = p.minute;
    drumPeriod = p.period;
  }

  if (selectedTime) {
    initDrumFromTime(selectedTime);
  } else {
    var initSched = getDaySchedule(selectedDate ? (parseYmd(selectedDate) || todayObj) : findNextOpenDate(todayObj));
    initDrumFromTime(initSched.open || defaultOpen);
  }

  function setDrumStaticDisplay(col) {
    var win = picker.querySelector('[data-drum-window="' + col + '"]');
    var track = picker.querySelector('[data-drum-track="' + col + '"]');
    var prevEl = picker.querySelector('[data-drum-prev="' + col + '"]');
    var valEl = picker.querySelector('[data-drum-val="' + col + '"]');
    var nextEl = picker.querySelector('[data-drum-next="' + col + '"]');
    if (!track || !valEl) return;

    if (col === 'hour') {
      var prevH = drumHour === 1 ? 12 : drumHour - 1;
      var nextH = drumHour === 12 ? 1 : drumHour + 1;
      if (prevEl) prevEl.textContent = pad2(prevH);
      valEl.textContent = pad2(drumHour);
      if (nextEl) nextEl.textContent = pad2(nextH);
      if (win) win.setAttribute('aria-valuenow', String(drumHour));
    } else if (col === 'minute') {
      var prevM = (drumMinute + 59) % 60;
      var nextM = (drumMinute + 1) % 60;
      if (prevEl) prevEl.textContent = pad2(prevM);
      valEl.textContent = pad2(drumMinute);
      if (nextEl) nextEl.textContent = pad2(nextM);
      if (win) win.setAttribute('aria-valuenow', String(drumMinute));
    } else if (col === 'period') {
      var other = drumPeriod === 'AM' ? 'PM' : 'AM';
      if (prevEl) prevEl.textContent = other;
      valEl.textContent = drumPeriod;
      if (nextEl) nextEl.textContent = other;
      if (win) win.setAttribute('aria-valuetext', drumPeriod);
    }
  }

  function buildRollSequence(col, fromVal, toVal) {
    if (col === 'period') {
      return [fromVal, toVal];
    }
    var seq = [fromVal];
    if (fromVal === toVal) return seq;
    var maxSteps = 11;
    var diff = toVal - fromVal;
    var dir = diff > 0 ? 1 : -1;
    var dist = Math.abs(diff);

    if (dist <= maxSteps) {
      for (var s = 1; s <= dist; s++) {
        seq.push(fromVal + dir * s);
      }
    } else {
      // Sample smooth arcade intermediate stops so rolling e.g. 00 -> 45 feels fast & fluid
      for (var k = 1; k < maxSteps; k++) {
        var frac = k / maxSteps;
        var v = Math.round(fromVal + diff * frac);
        if (seq[seq.length - 1] !== v) seq.push(v);
      }
      if (seq[seq.length - 1] !== toVal) seq.push(toVal);
    }
    return seq;
  }

  function animateDrumRoll(col, fromVal, toVal) {
    var win = picker.querySelector('[data-drum-window="' + col + '"]');
    var track = picker.querySelector('[data-drum-track="' + col + '"]');
    setDrumStaticDisplay(col);
    if (!win || !track || reducedMotion || fromVal === toVal) return;

    // Cancel any in-flight reel animation on this column
    if (drumActiveAnim[col]) {
      if (drumActiveAnim[col].el && drumActiveAnim[col].el.parentNode) {
        drumActiveAnim[col].el.parentNode.removeChild(drumActiveAnim[col].el);
      }
      if (drumActiveAnim[col].timer) clearTimeout(drumActiveAnim[col].timer);
      track.style.visibility = '';
      drumActiveAnim[col] = null;
    }

    var seq = buildRollSequence(col, fromVal, toVal);
    if (seq.length < 2) return;

    var itemH = 112;
    var reel = document.createElement('div');
    reel.className = 'appt-drum-reel-anim';
    seq.forEach(function (v) {
      var item = document.createElement('div');
      item.className = 'appt-drum-reel-item';
      item.textContent = col === 'period' ? String(v) : pad2(v);
      reel.appendChild(item);
    });

    track.style.visibility = 'hidden';
    win.appendChild(reel);

    var distance = (seq.length - 1) * itemH;
    var durationMs = Math.min(540, Math.max(210, 160 + seq.length * 36));
    var blurPx = seq.length >= 5 ? 3.2 : (seq.length >= 3 ? 2.2 : 1.4);

    if (typeof reel.animate === 'function') {
      var anim = reel.animate([
        { transform: 'translateY(0px)', filter: 'blur(0px)', offset: 0 },
        { transform: 'translateY(-' + Math.round(distance * 0.28) + 'px)', filter: 'blur(' + blurPx + 'px)', offset: 0.22 },
        { transform: 'translateY(-' + Math.round(distance * 0.86) + 'px)', filter: 'blur(' + (blurPx * 0.75).toFixed(2) + 'px)', offset: 0.76 },
        { transform: 'translateY(-' + (distance + 4) + 'px)', filter: 'blur(0.4px)', offset: 0.91 },
        { transform: 'translateY(-' + distance + 'px)', filter: 'blur(0px)', offset: 1 }
      ], {
        duration: durationMs,
        easing: 'cubic-bezier(0.22, 1, 0.36, 1)',
        fill: 'forwards'
      });

      var finish = function () {
        if (reel.parentNode) reel.parentNode.removeChild(reel);
        track.style.visibility = '';
        if (drumActiveAnim[col] && drumActiveAnim[col].el === reel) {
          drumActiveAnim[col] = null;
        }
      };
      anim.onfinish = finish;
      anim.oncancel = finish;
      drumActiveAnim[col] = { el: reel, anim: anim, timer: setTimeout(finish, durationMs + 60) };
    } else {
      reel.parentNode.removeChild(reel);
      track.style.visibility = '';
    }
  }

  function commitDrumTime(animCol, fromVal, toVal) {
    var nextHhmm = drumPartsToHhmm(drumHour, drumMinute, drumPeriod);
    selectedTime = nextHhmm;
    if (!selectedDate) {
      var autoDate = findNextOpenDate(todayObj);
      selectedDate = formatYmd(autoDate);
      viewYear = autoDate.getFullYear();
      viewMonth = autoDate.getMonth();
    }
    clearClientError();
    syncHiddenInputsAndPill();
    renderQuickDates();
    renderCalendar();
    if (animCol) {
      animateDrumRoll(animCol, fromVal, toVal);
    } else {
      setDrumStaticDisplay('hour');
      setDrumStaticDisplay('minute');
      setDrumStaticDisplay('period');
    }
  }

  function stepDrum(col, delta) {
    if (col === 'hour') {
      var prevH = drumHour;
      drumHour = ((drumHour - 1 + delta + 12) % 12) + 1;
      commitDrumTime('hour', prevH, drumHour);
    } else if (col === 'minute') {
      var prevM = drumMinute;
      drumMinute = (drumMinute + delta + 60) % 60;
      commitDrumTime('minute', prevM, drumMinute);
    } else if (col === 'period') {
      var prevP = drumPeriod;
      drumPeriod = drumPeriod === 'AM' ? 'PM' : 'AM';
      commitDrumTime('period', prevP, drumPeriod);
    }
  }

  function clearTypeBuffer(col) {
    typeBuffer[col] = '';
    if (typeTimers[col]) {
      clearTimeout(typeTimers[col]);
      typeTimers[col] = null;
    }
    var win = picker.querySelector('[data-drum-window="' + col + '"]');
    if (win) win.classList.remove('is-typing-pending');
  }

  function handleDrumDigit(col, digitChar) {
    var win = picker.querySelector('[data-drum-window="' + col + '"]');
    if (typeTimers[col]) clearTimeout(typeTimers[col]);

    if (col === 'hour') {
      var nextBuf = typeBuffer.hour + digitChar;
      if (nextBuf.length === 1) {
        var d1 = parseInt(nextBuf, 10);
        if (d1 === 0) {
          typeBuffer.hour = '0';
          if (win) win.classList.add('is-typing-pending');
        } else if (d1 === 1) {
          // Could be 1 or 10/11/12 — roll immediately to 1 and wait briefly for optional 2nd digit
          typeBuffer.hour = '1';
          if (win) win.classList.add('is-typing-pending');
          var from1 = drumHour;
          drumHour = 1;
          commitDrumTime('hour', from1, drumHour);
        } else {
          // 2..9 -> complete single-digit hour immediately & advance to minute
          clearTypeBuffer('hour');
          var fromSingle = drumHour;
          drumHour = d1;
          commitDrumTime('hour', fromSingle, drumHour);
          var minWin = picker.querySelector('[data-drum-window="minute"]');
          if (minWin) minWin.focus();
          return;
        }
        typeTimers.hour = setTimeout(function () { clearTypeBuffer('hour'); }, 1100);
      } else {
        var two = parseInt(nextBuf.slice(-2), 10);
        clearTypeBuffer('hour');
        var targetH = (two >= 1 && two <= 12) ? two : parseInt(digitChar, 10);
        if (targetH < 1 || targetH > 12) targetH = 12;
        var fromTwo = drumHour;
        drumHour = targetH;
        commitDrumTime('hour', fromTwo, drumHour);
        var minWin2 = picker.querySelector('[data-drum-window="minute"]');
        if (minWin2) minWin2.focus();
      }
    } else if (col === 'minute') {
      var mBuf = typeBuffer.minute + digitChar;
      if (mBuf.length === 1) {
        var md1 = parseInt(mBuf, 10);
        if (md1 <= 5) {
          typeBuffer.minute = mBuf;
          if (win) win.classList.add('is-typing-pending');
          var fromM1 = drumMinute;
          drumMinute = md1;
          commitDrumTime('minute', fromM1, drumMinute);
          typeTimers.minute = setTimeout(function () { clearTypeBuffer('minute'); }, 1100);
        } else {
          clearTypeBuffer('minute');
          var fromMS = drumMinute;
          drumMinute = md1;
          commitDrumTime('minute', fromMS, drumMinute);
          var perWin = picker.querySelector('[data-drum-window="period"]');
          if (perWin) perWin.focus();
        }
      } else {
        var twoM = parseInt(mBuf.slice(-2), 10);
        clearTypeBuffer('minute');
        if (twoM > 59) twoM = parseInt(digitChar, 10);
        var fromM2 = drumMinute;
        drumMinute = twoM;
        commitDrumTime('minute', fromM2, drumMinute);
        var perWin2 = picker.querySelector('[data-drum-window="period"]');
        if (perWin2) perWin2.focus();
      }
    }
  }

  picker.querySelectorAll('[data-drum-step]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var parts = String(btn.getAttribute('data-drum-step') || '').split(':');
      var col = parts[0];
      var delta = parseInt(parts[1] || '1', 10);
      clearTypeBuffer('hour');
      clearTypeBuffer('minute');
      stepDrum(col, delta);
    });
  });

  ['hour', 'minute', 'period'].forEach(function (col) {
    var win = picker.querySelector('[data-drum-window="' + col + '"]');
    if (!win) return;

    win.addEventListener('focus', function () {
      win.classList.add('is-focused');
    });
    win.addEventListener('blur', function () {
      win.classList.remove('is-focused');
      if (col === 'hour' || col === 'minute') clearTypeBuffer(col);
    });
    win.addEventListener('click', function () {
      win.focus();
      if (col === 'period') {
        stepDrum('period', 1);
      } else if (!selectedTime) {
        commitDrumTime(null, null, null);
      }
    });
    win.addEventListener('wheel', function (ev) {
      ev.preventDefault();
      clearTypeBuffer('hour');
      clearTypeBuffer('minute');
      stepDrum(col, ev.deltaY < 0 ? 1 : -1);
    }, { passive: false });
    win.addEventListener('keydown', function (ev) {
      if (ev.key === 'ArrowUp') {
        ev.preventDefault();
        clearTypeBuffer('hour');
        clearTypeBuffer('minute');
        stepDrum(col, 1);
      } else if (ev.key === 'ArrowDown') {
        ev.preventDefault();
        clearTypeBuffer('hour');
        clearTypeBuffer('minute');
        stepDrum(col, -1);
      } else if (ev.key === 'ArrowRight') {
        ev.preventDefault();
        var nextMap = { hour: 'minute', minute: 'period' };
        if (nextMap[col]) {
          var nw = picker.querySelector('[data-drum-window="' + nextMap[col] + '"]');
          if (nw) nw.focus();
        }
      } else if (ev.key === 'ArrowLeft') {
        ev.preventDefault();
        var prevMap = { minute: 'hour', period: 'minute' };
        if (prevMap[col]) {
          var pw = picker.querySelector('[data-drum-window="' + prevMap[col] + '"]');
          if (pw) pw.focus();
        }
      } else if (col === 'period' && (ev.key === 'a' || ev.key === 'A' || ev.key === 'p' || ev.key === 'P' || ev.key === ' ')) {
        ev.preventDefault();
        var prevP = drumPeriod;
        var nextP = (ev.key === 'a' || ev.key === 'A') ? 'AM' : ((ev.key === 'p' || ev.key === 'P') ? 'PM' : (drumPeriod === 'AM' ? 'PM' : 'AM'));
        drumPeriod = nextP;
        commitDrumTime('period', prevP, drumPeriod);
      } else if ((col === 'hour' || col === 'minute') && /^[0-9]$/.test(ev.key)) {
        ev.preventDefault();
        handleDrumDigit(col, ev.key);
      } else if (ev.key === 'Backspace' || ev.key === 'Delete') {
        ev.preventDefault();
        clearTypeBuffer('hour');
        clearTypeBuffer('minute');
        selectedTime = '';
        syncHiddenInputsAndPill();
      }
    });
  });

  function renderSlots() {
    var refDateObj = selectedDate ? (parseYmd(selectedDate) || todayObj) : findNextOpenDate(todayObj);
    var sched = getDaySchedule(refDateObj);
    var openStr = sched.open || defaultOpen;
    var closeStr = sched.close || defaultClose;

    if (operatingHoursBadgeEl) {
      operatingHoursBadgeEl.textContent = formatTime12(openStr) + ' – ' + formatTime12(closeStr);
    }
    if (!selectedTime) {
      initDrumFromTime(openStr);
    } else {
      initDrumFromTime(selectedTime);
    }
    setDrumStaticDisplay('hour');
    setDrumStaticDisplay('minute');
    setDrumStaticDisplay('period');
  }

  function selectDate(ymd, dateObj) {
    selectedDate = ymd;
    if (dateObj) {
      viewYear = dateObj.getFullYear();
      viewMonth = dateObj.getMonth();
    }
    if (selectedTime && isSlotPastForDate(selectedTime, selectedDate)) {
      selectedTime = '';
    }
    clearClientError();
    syncHiddenInputsAndPill();
    renderQuickDates();
    renderCalendar();
    renderSlots();
  }

  function selectTime(hhmm) {
    if (selectedTime === hhmm) {
      selectedTime = '';
    } else {
      selectedTime = hhmm;
      if (!selectedDate) {
        var autoDate = findNextOpenDate(todayObj);
        var autoYmd = formatYmd(autoDate);
        if (isSlotPastForDate(hhmm, autoYmd)) {
          autoDate = findNextOpenDate(addDays(autoDate, 1));
          autoYmd = formatYmd(autoDate);
        }
        selectedDate = autoYmd;
        viewYear = autoDate.getFullYear();
        viewMonth = autoDate.getMonth();
        clearClientError();
      }
    }
    syncHiddenInputsAndPill();
    renderQuickDates();
    renderCalendar();
    renderSlots();
  }

  if (anyTimeBtn) {
    anyTimeBtn.addEventListener('click', function () {
      clearTypeBuffer('hour');
      clearTypeBuffer('minute');
      selectedTime = '';
      clearClientError();
      syncHiddenInputsAndPill();
      renderSlots();
    });
  }

  if (prevBtn) {
    prevBtn.addEventListener('click', function () {
      var prev = new Date(viewYear, viewMonth - 1, 1);
      if (prev.getFullYear() < todayObj.getFullYear() || (prev.getFullYear() === todayObj.getFullYear() && prev.getMonth() < todayObj.getMonth())) {
        return;
      }
      viewYear = prev.getFullYear();
      viewMonth = prev.getMonth();
      renderCalendar();
    });
  }

  if (nextBtn) {
    nextBtn.addEventListener('click', function () {
      var next = new Date(viewYear, viewMonth + 1, 1);
      if (next > maxMonthDate) return;
      viewYear = next.getFullYear();
      viewMonth = next.getMonth();
      renderCalendar();
    });
  }

  form.addEventListener('submit', function (ev) {
    var activeCards = getActivePetCards();
    if (activeCards.length === 0) {
      ev.preventDefault();
      showPetClientError('Please select at least one pet for this appointment.');
      if (petSelector) {
        petSelector.scrollIntoView({ behavior: 'smooth', block: 'center' });
        var firstToggle = petSelector.querySelector('[data-pet-toggle]');
        if (firstToggle) firstToggle.focus();
      }
      return;
    }

    if (isMedical) {
      var missingReasonPets = [];
      var firstMissingReasonInput = null;
      activeCards.forEach(function (card) {
        var ta = card.querySelector('[data-pet-reason-input]');
        if (!ta || ta.value.trim() === '') {
          missingReasonPets.push(card.getAttribute('data-pet-name') || 'your pet');
          if (!firstMissingReasonInput && ta) firstMissingReasonInput = ta;
        }
      });
      if (missingReasonPets.length > 0) {
        ev.preventDefault();
        showPetClientError('Please provide a reason for visit for ' + missingReasonPets.join(', ') + '.');
        if (firstMissingReasonInput) {
          firstMissingReasonInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
          firstMissingReasonInput.focus();
        }
        return;
      }
    } else {
      var missingServicePets = [];
      var totalChecked = 0;
      activeCards.forEach(function (card) {
        var checkedInCard = card.querySelectorAll('input[type="checkbox"][data-pet-id]:checked').length;
        totalChecked += checkedInCard;
        if (checkedInCard === 0) {
          missingServicePets.push(card.getAttribute('data-pet-name') || 'your pet');
        }
      });

      if (totalChecked === 0 || missingServicePets.length > 0) {
        ev.preventDefault();
        var msg = totalChecked === 0
          ? 'Please choose at least one service for your selected pet(s).'
          : 'Please choose at least one service for ' + missingServicePets.join(', ') + ', or remove them from this appointment.';
        showPetClientError(msg);
        var firstMissingCard = activeCards.find(function (card) {
          return card.querySelectorAll('input[type="checkbox"][data-pet-id]:checked').length === 0;
        }) || activeCards[0];
        if (firstMissingCard) {
          firstMissingCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
          var firstBox = firstMissingCard.querySelector('input[type="checkbox"][data-pet-id]');
          if (firstBox) firstBox.focus();
        }
        return;
      }
    }

    if (!dateInput || !dateInput.value) {
      ev.preventDefault();
      showClientError('Please select a preferred date for your appointment.');
      picker.scrollIntoView({ behavior: 'smooth', block: 'center' });
      var firstDay = picker.querySelector('.appt-quick-chip, .appt-cal-day:not(:disabled)');
      if (firstDay) firstDay.focus();
      return;
    }

    if (!isMedical && groomingPayModal && !groomingPayConfirmed) {
      ev.preventDefault();
      openGroomingPaymentModal();
    }
  });

  // Grooming Services Payment Method Modal (mirrors Shop Proceed to Payment)
  var groomingPayModal = document.getElementById('grooming-payment-modal');
  var groomingPayInput = document.getElementById('grooming-payment-method-input');
  var groomingPayConfirmed = false;
  var groomingSelectedPay = groomingPayInput ? (groomingPayInput.value || '') : '';

  function openGroomingPaymentModal() {
    if (!groomingPayModal) return;
    var activeCards = getActivePetCards();
    var svcCount = 0;
    var totalPhp = 0;
    activeCards.forEach(function (card) {
      card.querySelectorAll('input[type="checkbox"][data-pet-id]:checked').forEach(function (cb) {
        svcCount += 1;
        var p = parseFloat(cb.getAttribute('data-price') || '0');
        if (!isNaN(p)) totalPhp += p;
      });
    });

    var sumLabel = groomingPayModal.querySelector('[data-gpay-summary-label]');
    var sumTotal = groomingPayModal.querySelector('[data-gpay-summary-total]');
    var errBox = groomingPayModal.querySelector('[data-gpay-error]');
    if (sumLabel) {
      sumLabel.textContent = activeCards.length + ' pet' + (activeCards.length === 1 ? '' : 's') + ' · ' + svcCount + ' service' + (svcCount === 1 ? '' : 's');
    }
    if (sumTotal) {
      sumTotal.textContent = '₱' + totalPhp.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    if (errBox) {
      errBox.textContent = '';
      errBox.hidden = true;
    }

    syncGroomingPayOptions();
    if (typeof groomingPayModal.showModal === 'function') {
      if (!groomingPayModal.open) groomingPayModal.showModal();
    } else {
      groomingPayModal.setAttribute('open', 'open');
    }
  }

  function closeGroomingPaymentModal() {
    if (!groomingPayModal) return;
    if (typeof groomingPayModal.close === 'function') {
      if (groomingPayModal.open) groomingPayModal.close();
    } else {
      groomingPayModal.removeAttribute('open');
    }
  }

  function syncGroomingPayOptions() {
    if (!groomingPayModal) return;
    var opts = groomingPayModal.querySelectorAll('[data-gpay-option]');
    var confirmBtn = groomingPayModal.querySelector('[data-gpay-confirm]');
    var validSelected = false;
    opts.forEach(function (btn) {
      var val = btn.getAttribute('data-gpay-option') || '';
      var isSel = !btn.disabled && groomingSelectedPay !== '' && val === groomingSelectedPay;
      if (isSel) validSelected = true;
      btn.classList.toggle('is-selected', isSel);
      btn.setAttribute('aria-checked', isSel ? 'true' : 'false');
    });
    if (!validSelected) groomingSelectedPay = '';
    if (confirmBtn) confirmBtn.disabled = !validSelected;
  }

  if (groomingPayModal) {
    groomingPayModal.querySelectorAll('[data-gpay-option]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        if (btn.disabled || btn.classList.contains('is-disabled')) return;
        groomingSelectedPay = btn.getAttribute('data-gpay-option') || '';
        var errBox = groomingPayModal.querySelector('[data-gpay-error]');
        if (errBox) { errBox.textContent = ''; errBox.hidden = true; }
        syncGroomingPayOptions();
      });
    });

    groomingPayModal.querySelectorAll('[data-gpay-close]').forEach(function (btn) {
      btn.addEventListener('click', closeGroomingPaymentModal);
    });

    groomingPayModal.addEventListener('click', function (ev) {
      if (ev.target === groomingPayModal) closeGroomingPaymentModal();
    });

    var gpayConfirmBtn = groomingPayModal.querySelector('[data-gpay-confirm]');
    if (gpayConfirmBtn) {
      gpayConfirmBtn.addEventListener('click', function () {
        if (!groomingSelectedPay) {
          var errBox = groomingPayModal.querySelector('[data-gpay-error]');
          if (errBox) {
            errBox.textContent = 'Please choose a payment method.';
            errBox.hidden = false;
          }
          return;
        }
        if (groomingPayInput) groomingPayInput.value = groomingSelectedPay;

        var isOnlineWallet = (groomingSelectedPay === 'gcash' || groomingSelectedPay === 'maya');
        if (!isOnlineWallet) {
          groomingPayConfirmed = true;
          gpayConfirmBtn.disabled = true;
          gpayConfirmBtn.textContent = 'Submitting...';
          form.submit();
          return;
        }

        // Open simulated GCash / Maya QR payment link in a new tab (mirrors Shop checkout)
        var brand = groomingSelectedPay === 'maya' ? 'Maya' : 'GCash';
        var bg = groomingSelectedPay === 'maya' ? '#091b18' : '#0057e7';
        var gwWin = null;
        try {
          gwWin = window.open('about:blank', '_blank');
          if (gwWin && gwWin.document) {
            gwWin.document.open();
            gwWin.document.write(
              '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Connecting to ' + brand + '…</title>' +
              '<style>body{margin:0;min-height:100vh;display:flex;flex-direction:column;font-family:system-ui,sans-serif;background:#eceff4;color:#1b2a4a}' +
              '.h{height:96px;background:' + bg + ';display:flex;align-items:center;justify-content:center;color:#fff;font-size:1.4rem;font-weight:700}' +
              '.b{margin:48px auto;background:#fff;padding:28px 36px;border-radius:10px;box-shadow:0 8px 24px rgba(15,23,42,.08);text-align:center;font-weight:600}</style>' +
              '</head><body><div class="h">' + brand + '</div><div class="b">Preparing your secure ' + brand + ' payment link…</div></body></html>'
            );
            gwWin.document.close();
          }
        } catch (e) {
          gwWin = null;
        }

        var errBox = groomingPayModal.querySelector('[data-gpay-error]');
        if (errBox) {
          errBox.textContent = '';
          errBox.hidden = true;
        }
        gpayConfirmBtn.disabled = true;
        gpayConfirmBtn.textContent = 'Opening ' + brand + '…';

        fetch(form.getAttribute('action') || '/appointments', {
          method: 'POST',
          headers: {
            'X-Requested-With': 'XMLHttpRequest',
            'Accept': 'application/json'
          },
          body: new FormData(form),
          credentials: 'same-origin'
        })
          .then(function (resp) {
            return resp.json().catch(function () { return null; }).then(function (data) {
              return { ok: resp.ok, data: data };
            });
          })
          .then(function (res) {
            gpayConfirmBtn.disabled = false;
            gpayConfirmBtn.textContent = 'Confirm';
            if (res.ok && res.data && res.data.ok && res.data.redirect_url) {
              closeGroomingPaymentModal();
              if (gwWin && !gwWin.closed) {
                gwWin.location.href = res.data.redirect_url;
                return;
              }
              window.location.href = res.data.redirect_url;
              return;
            }
            if (gwWin && !gwWin.closed) {
              try { gwWin.close(); } catch (e) {}
            }
            if (errBox) {
              errBox.textContent = (res.data && res.data.error) ? res.data.error : 'Unable to start online payment. Please try again.';
              errBox.hidden = false;
            }
          })
          .catch(function () {
            if (gwWin && !gwWin.closed) {
              try { gwWin.close(); } catch (e) {}
            }
            gpayConfirmBtn.disabled = false;
            gpayConfirmBtn.textContent = 'Confirm';
            if (errBox) {
              errBox.textContent = 'Network error while opening payment link. Please try again.';
              errBox.hidden = false;
            }
          });
      });
    }
  }

  function switchAppointmentUnit(nextType) {
    var normalized = nextType === 'medical' ? 'medical' : 'grooming';
    var nextMedical = normalized === 'medical';
    if (nextMedical === isMedical) return;

    isMedical = nextMedical;
    form.setAttribute('data-appointment-type', normalized);
    if (apptTypeInput) apptTypeInput.value = normalized;
    if (groomingPayInput) groomingPayInput.disabled = isMedical;
    groomingPayConfirmed = false;

    unitTabs.forEach(function (t) {
      var sel = t.getAttribute('data-appt-unit-tab') === normalized;
      t.classList.toggle('is-active', sel);
      t.setAttribute('aria-selected', sel ? 'true' : 'false');
      if (sel) t.setAttribute('aria-current', 'page');
      else t.removeAttribute('aria-current');
    });

    var nextHeading = isMedical ? 'Request a veterinary appointment' : 'Request a grooming appointment';
    if (headingEl) headingEl.textContent = nextHeading;
    document.title = nextHeading;

    try {
      if (window.history && typeof window.history.replaceState === 'function') {
        window.history.replaceState(null, '', '/appointments/new?type=' + normalized);
      }
    } catch (e) {}

    clearPetClientError();
    clearClientError();
    syncPetSelectionUI();

    // Animate only the swapped pet card panels
    form.querySelectorAll('[data-pet-card]:not([hidden]) [data-pet-panel="' + normalized + '"]').forEach(function (panel) {
      panel.classList.remove('is-panel-entering');
      void panel.offsetWidth;
      panel.classList.add('is-panel-entering');
      panel.addEventListener('animationend', function onPanelDone() {
        panel.removeEventListener('animationend', onPanelDone);
        panel.classList.remove('is-panel-entering');
      });
    });

    if (cfg.operatingHoursByType && cfg.operatingHoursByType[normalized]) {
      cfg.operatingHours = cfg.operatingHoursByType[normalized];
      opHours = cfg.operatingHours;
      renderQuickDates();
      renderCalendar();
      renderSlots();
      syncHiddenInputsAndPill();
    }
  }

  unitTabs.forEach(function (tab) {
    tab.addEventListener('click', function (ev) {
      if (ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey || ev.button !== 0) return;
      ev.preventDefault();
      switchAppointmentUnit(tab.getAttribute('data-appt-unit-tab'));
    });
  });

  syncHiddenInputsAndPill();
  renderQuickDates();
  renderCalendar();
  renderSlots();
})();
</script>
