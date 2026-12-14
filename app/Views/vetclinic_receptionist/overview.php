<?php
$title = $title ?? 'Overview · Veterinary Clinic Receptionist';
$curAppt = $currentAppointment ?? null;
$svcList = $services ?? [];
$curSvcPage = $servicePage ?? 1;
$totalSvcPages = $totalServicePages ?? 1;
?>

<div class="page-head" style="margin-bottom: 1.5rem;">
  <div>
    <p class="eyebrow">Veterinary Clinic Workspace</p>
    <h1>Overview</h1>
    <p class="muted">Live overview of current medical consultations, clinic services catalog, daily appointment summaries, and clinical staff presence.</p>
  </div>
</div>

<!-- SECTION A: Current / Upcoming Appointments (Shared with BM2 Overview) -->
<?php
$vetCalendarUrl = '/vetclinic/receptionist/appointments?tab=calendar';
$isBmOverview = false;
require APP_ROOT . '/app/Views/partials/vet_current_appointment_card.php';
?>

<!-- SECTIONS B & C: Services Card (50%) & Today's Summary Card (50%) with Matching Height -->
<div class="grid grid-2" style="margin-bottom: 1.5rem; gap: 1.25rem; align-items: stretch;">

  <!-- SECTION B: Services Card (Veterinary Medical Services & Prices, paginated) -->
  <div class="card" style="padding: 1.25rem 1.5rem; display: flex; flex-direction: column; justify-content: space-between; height: 100%; box-sizing: border-box;">
    <div>
      <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 0.75rem;">
        <div>
          <h2 style="margin: 0; font-size: 1.15rem;">Medical Services Catalog</h2>
        </div>
        <span class="caption muted"><?= (int)$totalServices ?> services</span>
      </div>

      <?php if (empty($svcList)): ?>
        <p class="muted caption" style="padding: 1rem 0;">No active medical services currently listed.</p>
      <?php else: ?>
        <div style="display: flex; flex-direction: column; gap: 0.65rem; margin-top: 0.5rem;">
          <?php foreach ($svcList as $svc): ?>
            <div style="display: flex; justify-content: space-between; align-items: center; padding: 0.65rem 0.85rem; background: var(--color-bg-subtle, #f9fafb); border-radius: 6px; border: 1px solid var(--color-border, #e5e7eb);">
              <div>
                <div style="font-weight: 600; font-size: 0.9rem; color: var(--color-text, #111827);">
                  <?= e($svc['service_name']) ?>
                </div>
                <div class="caption muted" style="display: flex; gap: 0.6rem; align-items: center; margin-top: 0.15rem;">
                  <span>⏱ ~<?= (int)$svc['estimated_duration_minutes'] ?> mins</span>
                  <span>•</span>
                  <span>Medical Care</span>
                </div>
              </div>
              <div style="font-weight: 700; font-size: 1rem; color: var(--brand, #0e8a75);">
                ₱<?= number_format((float)$svc['base_price'], 2) ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <!-- Pagination Controls -->
    <?php if ($totalSvcPages > 1): ?>
      <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 1rem; padding-top: 0.75rem; border-top: 1px solid var(--color-border, #f3f4f6);">
        <span class="caption muted">Page <?= (int)$curSvcPage ?> of <?= (int)$totalSvcPages ?></span>
        <div style="display: flex; gap: 0.5rem;">
          <?php if ($curSvcPage > 1): ?>
            <a href="/vetclinic/receptionist/overview?service_page=<?= $curSvcPage - 1 ?>" class="btn ghost btn-sm">&larr; Prev</a>
          <?php endif; ?>
          <?php if ($curSvcPage < $totalSvcPages): ?>
            <a href="/vetclinic/receptionist/overview?service_page=<?= $curSvcPage + 1 ?>" class="btn ghost btn-sm">Next &rarr;</a>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <!-- SECTION C: Daily Summary (Two-tier 3x2 layout) -->
  <?php
    $summary = $dailySummary ?? [];
    $walkInsToday = (int)($summary['walk_ins_today'] ?? 0);
    $reservationsToday = (int)($summary['reservations_today'] ?? 0);
    $completedToday = (int)($summary['completed_today'] ?? 0);
    $totalCustomers = (int)($summary['total_customers'] ?? 0);
    $totalPets = (int)($summary['total_pets'] ?? 0);
    $clinicItemSalesToday = (float)($summary['clinic_item_sales_today'] ?? 0.0);
    $todayManilaLabel = (string)($summary['today_manila_label'] ?? (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('M j, Y'));
  ?>
  <style>
    .vc-summary-card {
      padding: 1.35rem 1.5rem;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      gap: 1rem;
      height: 100%;
      box-sizing: border-box;
    }
    .vc-summary-head {
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 0.6rem;
      padding-bottom: 0.85rem;
      border-bottom: 1px solid var(--color-border, #e5e7eb);
    }
    .vc-summary-head h2 {
      margin: 0;
      font-size: 1.15rem;
      letter-spacing: -0.01em;
    }
    .vc-summary-date-pill {
      display: inline-flex;
      align-items: center;
      gap: 0.35rem;
      padding: 0.24rem 0.62rem;
      border-radius: 999px;
      background: var(--surface-subtle, #f1f5f9);
      border: 1px solid var(--color-border, #e2e8f0);
      color: var(--ink-secondary, #475569);
      font-size: 0.76rem;
      font-weight: 600;
      font-variant-numeric: tabular-nums;
    }
    .vc-summary-body {
      display: flex;
      flex-direction: column;
      justify-content: center;
      gap: 1rem;
      flex: 1;
    }
    .vc-summary-kpis {
      display: grid;
      grid-template-columns: repeat(3, minmax(0, 1fr));
      gap: 0.5rem;
      padding: 0.35rem 0;
    }
    .vc-summary-kpi {
      padding: 0.6rem 0.5rem;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      gap: 0.5rem;
      text-align: center;
      min-width: 0;
    }
    .vc-summary-kpi + .vc-summary-kpi {
      border-left: 1px solid var(--color-border, #f1f5f9);
    }
    .vc-summary-kpi-val {
      font-size: 2.75rem;
      font-weight: 800;
      line-height: 1.05;
      letter-spacing: -0.03em;
      font-variant-numeric: tabular-nums;
    }
    .vc-summary-kpi-label {
      font-size: 0.95rem;
      font-weight: 700;
      color: var(--ink-strong, #0f172a);
      letter-spacing: -0.01em;
      line-height: 1.25;
    }
    .vc-summary-divider {
      height: 1px;
      background: var(--color-border, #e5e7eb);
      width: 100%;
    }
    .vc-summary-substats {
      display: grid;
      grid-template-columns: repeat(3, minmax(0, 1fr));
      gap: 0.5rem;
      padding: 0.25rem 0;
    }
    .vc-summary-substat {
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      text-align: center;
      padding: 0.25rem 0.5rem;
      gap: 0.18rem;
      min-width: 0;
    }
    .vc-summary-substat + .vc-summary-substat {
      border-left: 1px solid var(--color-border, #f1f5f9);
    }
    .vc-summary-substat-val {
      font-size: 1.25rem;
      font-weight: 700;
      line-height: 1.2;
      letter-spacing: -0.02em;
      color: var(--ink-strong, #0f172a);
      font-variant-numeric: tabular-nums;
      white-space: nowrap;
    }
    .vc-summary-substat-val.is-sales {
      color: var(--brand, #0e8a75);
    }
    .vc-summary-substat-label {
      font-size: 0.78rem;
      font-weight: 600;
      color: var(--ink-secondary, #334155);
      line-height: 1.25;
    }
    .vc-summary-substat-scope {
      font-size: 0.68rem;
      font-weight: 600;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      color: var(--muted, #64748b);
    }
    .vc-summary-foot {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 0.75rem;
      padding-top: 0.85rem;
      border-top: 1px solid var(--color-border, #f1f5f9);
    }
    .vc-summary-billing-link {
      display: inline-flex;
      align-items: center;
      gap: 0.25rem;
      font-size: 0.84rem;
      font-weight: 600;
      color: var(--ink-secondary, #475569);
      text-decoration: none;
      transition: color 0.15s ease;
    }
    .vc-summary-billing-link:hover {
      color: var(--brand, #0e8a75);
      text-decoration: underline;
    }
    @media (max-width: 520px) {
      .vc-summary-kpis,
      .vc-summary-substats {
        grid-template-columns: 1fr;
      }
      .vc-summary-kpi + .vc-summary-kpi,
      .vc-summary-substat + .vc-summary-substat {
        border-left: none;
        border-top: 1px solid var(--color-border, #f1f5f9);
        padding-top: 0.75rem;
      }
    }
  </style>
  <div class="card vc-summary-card">
    <div class="vc-summary-head">
      <h2>Daily Summary</h2>
      <span class="vc-summary-date-pill">
        <svg width="13" height="13" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true">
          <rect x="2" y="3" width="12" height="11" rx="2"></rect>
          <path d="M5 1.75v2.5M11 1.75v2.5M2 6.5h12" stroke-linecap="round"></path>
        </svg>
        <?= e($todayManilaLabel) ?>
      </span>
    </div>

    <div class="vc-summary-body">
      <div class="vc-summary-kpis">
        <div class="vc-summary-kpi">
          <div class="vc-summary-kpi-label">Walk-Ins</div>
          <div class="vc-summary-kpi-val" style="color: #d97706;"><?= $walkInsToday ?></div>
        </div>

        <div class="vc-summary-kpi">
          <div class="vc-summary-kpi-label">Reservations</div>
          <div class="vc-summary-kpi-val" style="color: #2563eb;"><?= $reservationsToday ?></div>
        </div>

        <div class="vc-summary-kpi">
          <div class="vc-summary-kpi-label">Completed</div>
          <div class="vc-summary-kpi-val" style="color: #059669;"><?= $completedToday ?></div>
        </div>
      </div>

      <div class="vc-summary-divider" role="separator" aria-hidden="true"></div>

      <div class="vc-summary-substats">
        <div class="vc-summary-substat">
          <div class="vc-summary-substat-val"><?= number_format($totalCustomers) ?></div>
          <div class="vc-summary-substat-label">Total Customers</div>
          <div class="vc-summary-substat-scope">All-time</div>
        </div>

        <div class="vc-summary-substat">
          <div class="vc-summary-substat-val"><?= number_format($totalPets) ?></div>
          <div class="vc-summary-substat-label">Total Pets</div>
          <div class="vc-summary-substat-scope">All-time</div>
        </div>

        <div class="vc-summary-substat">
          <div class="vc-summary-substat-val is-sales">₱<?= number_format($clinicItemSalesToday, 2) ?></div>
          <div class="vc-summary-substat-label">Clinic Item Sales</div>
          <div class="vc-summary-substat-scope">Today</div>
        </div>
      </div>
    </div>

    <div class="vc-summary-foot">
      <a href="/vetclinic/receptionist/billing" class="vc-summary-billing-link" id="view-billing-link">
        View Billing &rarr;
      </a>
      <a href="/vetclinic/receptionist/appointments" class="btn primary btn-sm" id="see-appointments-link">
        See Appointments &rarr;
      </a>
    </div>
  </div>
</div>

<!-- SECTION D: Employees Present (Duty Attendance) -->
<?php
$totalEmployeesPresent = count($employeesPresent);
$previewEmployees = array_slice($employeesPresent, 0, 6);
?>
<section class="card" style="margin-bottom: 2rem; padding: 1.25rem 1.5rem;">
  <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 1rem;">
    <div style="display: flex; align-items: baseline; gap: 0.6rem; flex-wrap: wrap;">
      <h2 style="margin: 0; font-size: 1.15rem;">Employees Present &amp; Work Status</h2>
      <?php if ($totalEmployeesPresent > 0): ?>
        <span class="caption muted">Showing <?= count($previewEmployees) ?> of <?= $totalEmployeesPresent ?></span>
      <?php endif; ?>
    </div>
    <a href="/vetclinic/receptionist/employees" class="btn ghost btn-sm">
      All Employees &rarr;
    </a>
  </div>

  <?php if (empty($previewEmployees)): ?>
    <div class="empty" style="padding: 1.5rem; text-align: center;">
      <p class="muted" style="margin: 0;">No personnel recorded for Veterinary Clinic.</p>
    </div>
  <?php else: ?>
    <div style="overflow-x: auto; width: 100%;">
      <table style="width: 100%; border-collapse: collapse;">
        <thead>
          <tr style="border-bottom: 1px solid var(--color-border, #e5e7eb); text-align: left; background: var(--color-bg-subtle, #f9fafb);">
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Staff Name</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Position</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase; text-align: center;">Work Presence</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase; text-align: center;">Today's Assignments</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Contact Number</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($previewEmployees as $emp): ?>
            <?php
            $ws = (string)($emp['work_status'] ?? 'Off Duty');
            $wsBadge = match ($ws) {
                'Free' => 'ok',
                'Busy' => 'warn',
                'Inactive' => 'err',
                default => 'secondary',
            };
            ?>
            <tr style="border-bottom: 1px solid var(--color-border, #f3f4f6);">
              <td style="padding: 0.75rem 1rem; font-weight: 600; color: var(--color-text, #111827);">
                <?= e($emp['first_name'] . ' ' . $emp['last_name']) ?>
                <span class="caption muted" style="font-weight: normal; font-size: 0.75rem;">(ID #<?= (int)$emp['employee_id'] ?>)</span>
              </td>
              <td style="padding: 0.75rem 1rem;">
                <span class="meta-label">
                  <?= e($emp['position'] ?: 'Staff') ?>
                </span>
              </td>
              <td style="padding: 0.75rem 1rem; text-align: center;">
                <span class="status <?= $wsBadge ?>">
                  <?= e($ws) ?>
                </span>
              </td>
              <td style="padding: 0.75rem 1rem; text-align: center; font-weight: 600; color: var(--color-text, #111827);">
                <?= (int)($emp['active_assignments'] ?? 0) ?>
              </td>
              <td style="padding: 0.75rem 1rem; color: var(--color-text, #4b5563); font-size: 0.85rem;">
                <?= e($emp['phone'] ?? '—') ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

