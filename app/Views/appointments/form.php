<?php
$appointmentType = ($appointmentType ?? 'grooming') === 'medical' ? 'medical' : 'grooming';
$isMedical = ($appointmentType === 'medical');
$oldDate = trim((string)($old['preferred_date'] ?? ''));
$oldTime = trim((string)($old['preferred_time'] ?? ''));
$oldNotes = (string)($old['notes'] ?? '');
$todayDate = (string)($todayDate ?? date('Y-m-d'));
$operatingHours = is_array($operatingHours ?? null) ? $operatingHours : [];

$initialActivePetIds = [];
foreach ($pets as $pItem) {
    $pItemId = (int)$pItem['pet_id'];
    if (!empty($selected[$pItemId])) {
        $initialActivePetIds[] = $pItemId;
    }
}
if (!$initialActivePetIds && count($pets) === 1) {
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

  /* Right: Apple Clock-inspired Time Slot Picker */
  .appt-time-pane {
    padding: 1.1rem 1.25rem 1.25rem;
    display: flex;
    flex-direction: column;
    gap: 0.85rem;
  }
  .appt-time-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.65rem;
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
  @media (prefers-reduced-motion: reduce) {
    .appt-svc-row,
    .appt-quick-chip,
    .appt-cal-day,
    .appt-slot-btn,
    .appt-any-btn,
    .appt-schedule-pill {
      transition: none;
    }
  }
</style>

<div class="appt-req">
  <a class="breadcrumb-link" href="/appointments"><span class="arrow-back" aria-hidden="true">&larr;</span> My appointment requests</a>

  <div class="page-header appt-req-header">
    <div>
      <h1><?= $isMedical ? 'Request a veterinary appointment' : 'Request a grooming appointment' ?></h1>
      <p class="muted">This is a request. It is not a confirmed booking until the receptionist confirms it.</p>
    </div>
    <div class="tabs" role="navigation" aria-label="Appointment service type">
      <a class="tab-link <?= $isMedical ? 'is-active' : '' ?>" href="/appointments/new?type=medical" <?= $isMedical ? 'aria-current="page"' : '' ?>>Veterinary Clinic</a>
      <a class="tab-link <?= !$isMedical ? 'is-active' : '' ?>" href="/appointments/new?type=grooming" <?= !$isMedical ? 'aria-current="page"' : '' ?>>Grooming Services</a>
    </div>
  </div>

  <?php if (!$pets): ?>
    <div class="card">
      <h3>No registered pets yet</h3>
      <p class="muted" style="margin-bottom: 1rem;">You need a registered pet before requesting an appointment.</p>
      <a class="btn" href="/pets/new">Add a pet</a>
    </div>
  <?php else: ?>
    <form method="post" action="/appointments" data-appointment-form novalidate>
      <?= \App\Core\CSRF::field() ?>
      <input type="hidden" name="appointment_type" value="<?= e($appointmentType) ?>">

      <?php if (isset($errors['pets'])): ?>
        <div class="flash flash-error" role="alert"><?= e($errors['pets']) ?></div>
      <?php endif; ?>

      <section class="appt-pet-selector<?= isset($errors['pets']) ? ' has-error' : '' ?>" aria-labelledby="select-pets-heading" data-pet-selector>
        <div class="appt-pet-selector-head">
          <div>
            <h2 id="select-pets-heading">Select Pet(s)</h2>
            <p>Choose which pet(s) to include in this appointment.</p>
          </div>
          <a class="action-link" href="/pets/new">+ Register another pet</a>
        </div>
        <div class="appt-pet-selector-body">
          <div class="appt-pet-toggle-grid" role="group" aria-label="Registered pets">
            <?php foreach ($pets as $p):
              $pid = (int)$p['pet_id'];
              $isActivePet = in_array($pid, $initialActivePetIds, true);
            ?>
              <button
                type="button"
                class="appt-pet-toggle<?= $isActivePet ? ' is-active' : '' ?>"
                data-pet-toggle="<?= $pid ?>"
                data-pet-name="<?= e($p['pet_name']) ?>"
                data-pet-species="<?= e($p['species']) ?>"
                aria-pressed="<?= $isActivePet ? 'true' : 'false' ?>"
              >
                <span class="appt-pet-check" aria-hidden="true">
                  <svg viewBox="0 0 14 14" fill="none" stroke="currentColor" stroke-width="2.2">
                    <path d="M2.8 7.3L5.6 10.1L11.2 4.2" stroke-linecap="round" stroke-linejoin="round"></path>
                  </svg>
                </span>
                <span class="appt-pet-toggle-info">
                  <span class="appt-pet-toggle-name"><?= e($p['pet_name']) ?></span>
                  <span class="appt-pet-toggle-sub" data-pet-pill-meta="<?= $pid ?>"><?= e($p['species']) ?></span>
                </span>
              </button>
            <?php endforeach; ?>
          </div>
          <div class="appt-pet-selector-errors" data-pet-errors hidden>
            <div class="field-error" role="alert" data-pet-client-error hidden></div>
          </div>
        </div>
      </section>

      <div class="selection-summary-bar" aria-live="polite" data-summary-bar<?= $hasInitialActivePets ? '' : ' hidden' ?>>
        <strong data-appointment-summary>Select at least one <?= $isMedical ? 'veterinary' : 'grooming' ?> service for your selected pet(s) below.</strong>
      </div>

      <div class="appt-services-empty" data-services-empty<?= $hasInitialActivePets ? ' hidden' : '' ?>>
        Select one or more pets above to choose <?= $isMedical ? 'veterinary' : 'grooming' ?> services.
      </div>

      <?php foreach ($pets as $p):
        $pid = (int)$p['pet_id'];
        $isActivePet = in_array($pid, $initialActivePetIds, true);
      ?>
        <fieldset class="appt-pet-card" data-pet-card="<?= $pid ?>" data-pet-name="<?= e($p['pet_name']) ?>"<?= $isActivePet ? '' : ' hidden' ?>>
          <legend class="sr-only"><?= e($p['pet_name']) ?> (<?= e($p['species']) ?>) services</legend>
          <div class="appt-pet-head">
            <div class="appt-pet-ident">
              <span class="appt-pet-name"><?= e($p['pet_name']) ?></span>
              <span class="appt-pet-species"><?= e($p['species']) ?></span>
            </div>
            <div class="appt-pet-head-actions">
              <span class="appt-pet-count" data-pet-badge="<?= $pid ?>">0 selected</span>
              <?php if (count($pets) > 1): ?>
                <button type="button" class="appt-pet-remove" data-pet-remove="<?= $pid ?>" aria-label="Remove <?= e($p['pet_name']) ?> from this appointment">Remove</button>
              <?php endif; ?>
            </div>
          </div>
          <div class="appt-svc-list">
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
            <p>Choose a date and an optional time slot.</p>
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
                <strong>Available Times</strong>
                <span class="label-optional">Optional</span>
              </div>
              <button type="button" class="appt-any-btn is-selected" data-slot-any aria-pressed="true">Any time</button>
            </div>
            <div class="appt-slot-groups" data-slot-groups role="group" aria-label="Selectable appointment time slots"></div>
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

        <div class="appt-form-actions">
          <a class="btn secondary" href="/appointments">Cancel</a>
          <button class="btn" type="submit">Submit request</button>
        </div>
      </div>
    </form>
  <?php endif; ?>
</div>

<script>
(function () {
  'use strict';

  var form = document.querySelector('[data-appointment-form]');
  if (!form) return;

  // ---- Pet-first selection & per-pet service count sync ---------------
  var petSelector = form.querySelector('[data-pet-selector]');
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
      var isActive = !card.hasAttribute('hidden');
      if (isActive) activeCount += 1;

      var badge = card.querySelector('[data-pet-badge="' + petId + '"]');
      var pillBtn = form.querySelector('[data-pet-toggle="' + petId + '"]');
      var pillMeta = form.querySelector('[data-pet-pill-meta="' + petId + '"]');
      var species = pillBtn ? (pillBtn.getAttribute('data-pet-species') || '') : '';
      var boxes = card.querySelectorAll('input[type="checkbox"][data-pet-id]');
      var count = 0;
      var mins = 0;
      boxes.forEach(function (cb) {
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
      if (pillBtn) {
        pillBtn.classList.toggle('is-active', isActive);
        pillBtn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
      }
      if (pillMeta) {
        if (!isActive) {
          pillMeta.textContent = species;
        } else if (count > 0) {
          pillMeta.textContent = species + ' · ' + count + ' service' + (count === 1 ? '' : 's');
        } else {
          pillMeta.textContent = species + ' · Selected';
        }
      }
    });

    if (summaryBar) {
      if (activeCount > 0) {
        summaryBar.removeAttribute('hidden');
      } else {
        summaryBar.setAttribute('hidden', 'hidden');
      }
    }
    if (servicesEmptyEl) {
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
  var slotGroupsEl = picker.querySelector('[data-slot-groups]');
  var anyTimeBtn = picker.querySelector('[data-slot-any]');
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

  function renderSlots() {
    if (!slotGroupsEl) return;
    slotGroupsEl.innerHTML = '';

    var refDateObj = selectedDate ? (parseYmd(selectedDate) || todayObj) : findNextOpenDate(todayObj);
    var activeDateStr = selectedDate || '';
    var slots = getSlotsForDate(refDateObj);

    if (selectedTime && slots.indexOf(selectedTime) === -1) {
      slots.push(selectedTime);
      slots.sort();
    }

    var availableCount = 0;
    var groups = [
      { key: 'morning', label: 'Morning', items: [] },
      { key: 'afternoon', label: 'Afternoon', items: [] },
      { key: 'evening', label: 'Evening', items: [] }
    ];

    slots.forEach(function (hhmm) {
      var mins = timeToMinutes(hhmm);
      if (mins === null) return;
      var disabled = activeDateStr !== '' && isSlotPastForDate(hhmm, activeDateStr);
      if (!disabled) availableCount++;
      var entry = { hhmm: hhmm, disabled: disabled };
      if (mins < 12 * 60) {
        groups[0].items.push(entry);
      } else if (mins < 18 * 60) {
        groups[1].items.push(entry);
      } else {
        groups[2].items.push(entry);
      }
    });

    if (selectedTime && activeDateStr !== '' && isSlotPastForDate(selectedTime, activeDateStr)) {
      selectedTime = '';
      syncHiddenInputsAndPill();
    }

    if (activeDateStr === todayStr && availableCount === 0) {
      var notice = document.createElement('div');
      notice.className = 'appt-time-notice';
      var nextDay = findNextOpenDate(addDays(todayObj, 1));
      var nextYmd = formatYmd(nextDay);
      notice.innerHTML = '<span>No remaining time slots today. Leave as <strong>Any time</strong> or pick another day.</span>';
      var jumpBtn = document.createElement('button');
      jumpBtn.type = 'button';
      jumpBtn.textContent = 'Pick ' + (nextYmd === tomorrowStr ? 'Tomorrow' : formatFriendlyDate(nextYmd));
      jumpBtn.addEventListener('click', function () {
        selectDate(nextYmd, nextDay);
      });
      notice.appendChild(jumpBtn);
      slotGroupsEl.appendChild(notice);
    }

    groups.forEach(function (grp) {
      if (grp.items.length === 0) return;
      var section = document.createElement('div');
      var label = document.createElement('div');
      label.className = 'appt-slot-group-label';
      label.textContent = grp.label;
      section.appendChild(label);

      var grid = document.createElement('div');
      grid.className = 'appt-slot-grid';

      grp.items.forEach(function (slot) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'appt-slot-btn' + (selectedTime === slot.hhmm ? ' is-selected' : '');
        btn.textContent = formatTime12(slot.hhmm);
        btn.setAttribute('data-slot-time', slot.hhmm);
        btn.setAttribute('aria-pressed', selectedTime === slot.hhmm ? 'true' : 'false');
        if (slot.disabled) {
          btn.disabled = true;
        } else {
          btn.addEventListener('click', (function (targetTime) {
            return function () {
              selectTime(targetTime);
            };
          })(slot.hhmm));
        }
        grid.appendChild(btn);
      });

      section.appendChild(grid);
      slotGroupsEl.appendChild(section);
    });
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
      selectedTime = '';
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

    if (!dateInput || !dateInput.value) {
      ev.preventDefault();
      showClientError('Please select a preferred date for your appointment.');
      picker.scrollIntoView({ behavior: 'smooth', block: 'center' });
      var firstDay = picker.querySelector('.appt-quick-chip, .appt-cal-day:not(:disabled)');
      if (firstDay) firstDay.focus();
    }
  });

  syncHiddenInputsAndPill();
  renderQuickDates();
  renderCalendar();
  renderSlots();
})();
</script>
