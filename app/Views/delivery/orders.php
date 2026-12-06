<?php
$title = $title ?? 'Delivery Orders · Pet Store';
$activeTab = $activeTab ?? 'queue';
$q = $searchQuery ?? '';
$isCourier = !empty($isCourier);
$todayDate = $todayDate ?? date('Y-m-d');

$tabs = [
    'queue' => 'Dispatch Queue',
    'active' => 'My Deliveries',
    'history' => 'Delivery History',
];

$buildTabUrl = function (string $t) use ($q): string {
    $params = ['tab' => $t];
    if ($q !== '') {
        $params['q'] = $q;
    }
    return '/delivery/orders?' . http_build_query($params);
};
?>

<div class="page-head" style="margin-bottom: 1.5rem;">
  <div>
    <p class="eyebrow">Pet Store Delivery Portal</p>
    <h1>Delivery Orders</h1>
    <p class="muted">Claim available Pet Store delivery orders, track active deliveries, and record delivery outcomes.</p>
  </div>
</div>

<?php if (!$isCourier): ?>
  <div class="alert alert-info" style="margin-bottom: 1.25rem;">
    <strong>Administrative Oversight Mode (Read-Only):</strong> Operational courier actions (dispatching, completing, or reporting failures) require an active Pet Store <code>DELIVERY_PERSONNEL</code> role assignment.
  </div>
<?php endif; ?>

<nav class="tabs" style="margin-bottom: 1.5rem;">
  <?php foreach ($tabs as $tabKey => $tabLabel): ?>
    <a href="<?= e($buildTabUrl($tabKey)) ?>"
       class="tab-link <?= $activeTab === $tabKey ? 'is-active' : '' ?>"
      >
      <?= e($tabLabel) ?>
    </a>
  <?php endforeach; ?>
</nav>

<section class="card" style="margin-bottom: 2rem;">
  <div class="row" style="justify-content: space-between; align-items: flex-end; gap: 1rem; margin-bottom: 1.25rem; flex-wrap: wrap;">
    <div>
      <h2 style="margin: 0; font-size: 1.25rem;"><?= e($tabs[$activeTab] ?? 'Delivery Orders') ?> (<?= count($orders) ?>)</h2>
      <p class="caption muted" style="margin: 0.25rem 0 0 0;">
        Click any order row to inspect delivery address, customer contact, items, and available actions.
      </p>
    </div>

    <form method="get" action="/delivery/orders" class="row" style="gap: 0.75rem; align-items: flex-end; flex-wrap: wrap; flex: 1 1 280px; max-width: 440px;">
      <input type="hidden" name="tab" value="<?= e($activeTab) ?>">
      <div class="field" style="margin: 0; min-width: 220px; flex: 1;">
        <label for="delivery-search" class="caption" style="display: block; margin-bottom: 0.25rem;">Search Order #, Customer, Phone, or City</label>
        <input id="delivery-search" type="search" name="q" value="<?= e($q) ?>" placeholder="Search Order ID, Customer Name, Phone, City..." class="search-input">
      </div>
      <?php if ($q !== ''): ?>
        <div class="row" style="align-items: center;">
          <a href="/delivery/orders?tab=<?= e($activeTab) ?>" class="btn ghost btn-sm">Reset</a>
        </div>
      <?php endif; ?>
    </form>
  </div>

  <?php if (empty($orders)): ?>
    <div class="empty" style="padding: 3rem 1rem; text-align: center;">
      <p style="margin: 0; font-size: 1rem; color: var(--muted);">
        No delivery orders found in <strong><?= e($tabs[$activeTab] ?? 'this view') ?></strong>.
      </p>
    </div>
  <?php else: ?>
    <div style="overflow-x: auto; width: 100%;">
      <table style="width: 100%; border-collapse: collapse;">
        <thead>
          <tr style="border-bottom: 1px solid var(--line); text-align: left; background: var(--surface-raised);">
            <th style="padding: 0.75rem 1rem;">Order ID</th>
            <th style="padding: 0.75rem 1rem;">Customer</th>
            <th style="padding: 0.75rem 1rem;">Destination</th>
            <th style="padding: 0.75rem 1rem;">Payment</th>
            <th style="padding: 0.75rem 1rem; text-align: right;">Total</th>
            <th style="padding: 0.75rem 1rem; text-align: center;">Status</th>
            <th style="padding: 0.75rem 1rem; text-align: right;">Action</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($orders as $o): ?>
            <?php
            $st = (string)$o['order_status'];
            $badgeClass = 'neutral';
            if (in_array($st, ['completed', 'confirmed'], true)) {
                $badgeClass = 'ok';
            } elseif (in_array($st, ['out_for_delivery', 'processing'], true)) {
                $badgeClass = 'info';
            } elseif ($st === 'pending') {
                $badgeClass = 'warn';
            } elseif ($st === 'delivery_failed') {
                $badgeClass = 'err';
            }
            $payLabel = !empty($o['is_refunded'])
                ? 'Refunded'
                : (!empty($o['payment_status']) ? ucfirst((string)$o['payment_status']) . ' (' . strtoupper((string)$o['payment_method']) . ')' : 'Unverified (No Record)');
            ?>
            <tr style="border-bottom: 1px solid var(--line); cursor: pointer;"
                data-modal-open="delivery-modal-<?= (int)$o['order_id'] ?>"
                class="order-table-row">
              <td style="padding: 0.875rem 1rem; font-weight: 600; font-family: var(--font-mono, monospace);">
                #ORD-<?= (int)$o['order_id'] ?>
                <div class="caption muted" style="font-weight: 400;"><?= date('M j, Y', strtotime((string)$o['order_date'])) ?></div>
              </td>
              <td style="padding: 0.875rem 1rem;">
                <div style="font-weight: 500;"><?= e($o['customer_name']) ?></div>
                <div class="caption muted"><?= e($o['customer_phone'] ?: $o['customer_email'] ?: 'No contact') ?></div>
              </td>
              <td style="padding: 0.875rem 1rem;">
                <div><?= e($o['delivery_address_line1'] ?? '') ?></div>
                <div class="caption muted"><?= e(implode(', ', array_filter([$o['delivery_city'] ?? '', $o['delivery_province'] ?? '', $o['delivery_postal_code'] ?? '']))) ?></div>
              </td>
              <td style="padding: 0.875rem 1rem;">
                <span class="status <?= !empty($o['payment_eligible']) ? 'ok' : 'warn' ?>">
                  <?= e($payLabel) ?>
                </span>
              </td>
              <td style="padding: 0.875rem 1rem; text-align: right; font-weight: 700;">
                ₱<?= number_format((float)$o['total_amount'], 2) ?>
              </td>
              <td style="padding: 0.875rem 1rem; text-align: center;">
                <span class="status <?= $badgeClass ?>"><?= e(ucwords(str_replace('_', ' ', $st))) ?></span>
                <?php
                $rowAttCount = (int)($o['attempt_count'] ?? 0);
                $rowDisplayAtt = (int)($o['display_attempt_number'] ?? $rowAttCount);
                $rowMaxAtt = (int)($o['max_attempts'] ?? 4);
                ?>
                <?php if ($rowDisplayAtt > 0): ?>
                  <div class="caption muted" style="font-size: 0.75rem; margin-top: 0.2rem; font-weight: 600;">
                    Attempt <?= $rowDisplayAtt ?> of <?= $rowMaxAtt ?>
                  </div>
                <?php elseif ($st === 'processing'): ?>
                  <div class="caption muted" style="font-size: 0.75rem; margin-top: 0.2rem;">
                    Ready &middot; Attempt 1 of <?= $rowMaxAtt ?>
                  </div>
                <?php endif; ?>
                <?php if ($st === 'delivery_failed' && !empty($o['can_retry_now'])): ?>
                  <div class="caption" style="font-size: 0.75rem; margin-top: 0.15rem; color: #0369a1; font-weight: 600;">
                    Retry Eligible (Scheduled <?= date('M j, Y', strtotime((string)$o['rescheduled_date'])) ?>)
                  </div>
                <?php elseif ($st === 'delivery_failed' && !empty($o['rescheduled_future'])): ?>
                  <div class="caption" style="font-size: 0.75rem; margin-top: 0.15rem; color: #b91c1c;">
                    Scheduled: <?= date('M j, Y', strtotime((string)$o['rescheduled_date'])) ?>
                  </div>
                <?php elseif ($st === 'delivery_failed' && !empty($o['awaiting_reschedule'])): ?>
                  <div class="caption muted" style="font-size: 0.75rem; margin-top: 0.15rem;">
                    Awaiting Reschedule
                  </div>
                <?php elseif (!empty($o['rescheduled_date'])): ?>
                  <div class="caption muted" style="font-size: 0.75rem; margin-top: 0.15rem; color: #0369a1;">
                    Scheduled: <?= date('M j, Y', strtotime((string)$o['rescheduled_date'])) ?>
                  </div>
                <?php endif; ?>
              </td>
              <td style="padding: 0.875rem 1rem; text-align: right;" onclick="event.stopPropagation();">
                <button type="button" class="btn ghost btn-sm" data-modal-open="delivery-modal-<?= (int)$o['order_id'] ?>">
                  View Details &rarr;
                </button>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>

  <?php if (!empty($isCourier) && ($activeTab ?? '') === 'history'): ?>
    <div style="margin-top: 1.5rem; display: grid; gap: 1.25rem;">
      <div class="card" style="padding: 1.25rem;">
        <h3 style="margin: 0 0 0.5rem 0; font-size: 1.05rem;">Unremitted Courier COD Collections</h3>
        <?php if (empty($unremittedCodPayments)): ?>
          <p class="caption muted" style="margin: 0;">All confirmed courier COD collections have been submitted for remittance.</p>
        <?php else: ?>
          <form method="post" action="/delivery/remittances" style="margin: 0;">
            <?= \App\Core\CSRF::field() ?>
            <div style="overflow-x: auto; margin-bottom: 0.75rem;">
              <table style="width: 100%; border-collapse: collapse;">
                <thead>
                  <tr style="border-bottom: 1px solid var(--line); text-align: left;">
                    <th style="padding: 0.5rem;">Include</th>
                    <th style="padding: 0.5rem;">Order</th>
                    <th style="padding: 0.5rem;">Customer</th>
                    <th style="padding: 0.5rem;">Collected At (UTC)</th>
                    <th style="padding: 0.5rem; text-align: right;">Order Total (Collected)</th>
                    <th style="padding: 0.5rem; text-align: right;">Delivery Fee (Excluded)</th>
                    <th style="padding: 0.5rem; text-align: right;">Remittable Subtotal</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($unremittedCodPayments as $up): ?>
                    <tr style="border-bottom: 1px solid var(--line);">
                      <td style="padding: 0.5rem;">
                        <input type="checkbox" name="payment_ids[]" value="<?= (int)$up['payment_id'] ?>" checked>
                      </td>
                      <td style="padding: 0.5rem; font-family: var(--font-mono, monospace);">#ORD-<?= (int)$up['order_id'] ?></td>
                      <td style="padding: 0.5rem;"><?= e((string)$up['customer_name']) ?></td>
                      <td style="padding: 0.5rem;" class="caption muted"><?= e((string)$up['collected_at']) ?></td>
                      <td style="padding: 0.5rem; text-align: right;">₱<?= number_format((float)$up['amount'], 2) ?></td>
                      <td style="padding: 0.5rem; text-align: right;" class="caption muted">₱<?= number_format((float)($up['delivery_fee'] ?? 0), 2) ?></td>
                      <td style="padding: 0.5rem; text-align: right; font-weight: 600;">
                        <?= $up['subtotal_amount'] !== null ? '₱' . number_format((float)$up['subtotal_amount'], 2) : 'Invalid' ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <div style="display: flex; gap: 0.75rem; flex-wrap: wrap; align-items: center;">
              <input type="text" name="notes" maxlength="500" placeholder="Optional remittance batch notes" style="flex: 1; min-width: 220px; padding: 0.45rem 0.65rem; border: 1px solid var(--color-border, #cbd5e1); border-radius: 6px;">
              <button type="submit" class="btn primary btn-sm">Submit Exact COD Remittance Batch</button>
            </div>
          </form>
        <?php endif; ?>
      </div>

      <?php if (!empty($courierRemittances)): ?>
        <div class="card" style="padding: 1.25rem;">
          <h3 style="margin: 0 0 0.5rem 0; font-size: 1.05rem;">Submitted COD Remittance Batches</h3>
          <div style="overflow-x: auto;">
            <table style="width: 100%; border-collapse: collapse;">
              <thead>
                <tr style="border-bottom: 1px solid var(--color-border, #e5e7eb); text-align: left;">
                  <th style="padding: 0.5rem;">Reference</th>
                  <th style="padding: 0.5rem;">Submitted At (UTC)</th>
                  <th style="padding: 0.5rem; text-align: center;">Orders</th>
                  <th style="padding: 0.5rem; text-align: right;">Total Remitted</th>
                  <th style="padding: 0.5rem; text-align: center;">Status</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($courierRemittances as $rmt): ?>
                  <tr style="border-bottom: 1px solid var(--color-border, #f3f4f6);">
                    <td style="padding: 0.5rem; font-family: var(--font-mono, monospace); font-weight: 600;"><?= e((string)$rmt['remittance_reference']) ?></td>
                    <td style="padding: 0.5rem;" class="caption muted"><?= e((string)$rmt['submitted_at']) ?></td>
                    <td style="padding: 0.5rem; text-align: center;"><?= (int)$rmt['payment_count'] ?></td>
                    <td style="padding: 0.5rem; text-align: right; font-weight: 600;">₱<?= number_format((float)$rmt['remitted_total'], 2) ?></td>
                    <td style="padding: 0.5rem; text-align: center;">
                      <span class="status info"><?= e(ucfirst((string)$rmt['remittance_status'])) ?></span>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</section>

<?php
$ordersForModals = $orders;
if (!empty($selectedOrder)) {
    $found = false;
    foreach ($ordersForModals as $m) {
        if ((int)$m['order_id'] === (int)$selectedOrder['order_id']) {
            $found = true;
            break;
        }
    }
    if (!$found) {
        $ordersForModals[] = $selectedOrder;
    }
}
?>

<?php foreach ($ordersForModals as $orderModal): ?>
  <?php
  $ordId = (int)$orderModal['order_id'];
  $isAutoOpen = (!empty($selectedOrder) && (int)$selectedOrder['order_id'] === $ordId) ? 'true' : 'false';
  $st = (string)$orderModal['order_status'];
  $attemptsList = $orderModal['delivery_attempts'] ?? [];
  $attemptCount = (int)($orderModal['attempt_count'] ?? count($attemptsList));
  $maxAttempts = (int)($orderModal['max_attempts'] ?? 4);
  $displayAttempt = (int)($orderModal['display_attempt_number'] ?? $attemptCount);
  $nextAttempt = $orderModal['next_attempt_number'] ?? ($attemptCount < $maxAttempts ? $attemptCount + 1 : null);
  $remainingAttempts = (int)($orderModal['remaining_attempts'] ?? max(0, $maxAttempts - $attemptCount));
  $isFinalAttemptActive = !empty($orderModal['is_final_attempt_active']);
  $isNextAttemptFinal = !empty($orderModal['is_next_attempt_final']);
  $awaitingReschedule = !empty($orderModal['awaiting_reschedule']);
  $rescheduledFuture = !empty($orderModal['rescheduled_future']);
  $canDispatch = $isCourier
      && $st === 'processing'
      && !empty($orderModal['payment_eligible'])
      && $attemptCount === 0;
  $canRetryDispatch = $isCourier
      && $st === 'delivery_failed'
      && !empty($orderModal['can_retry_now'])
      && !empty($orderModal['payment_eligible']);
  $canCompleteOrFail = $isCourier
      && $st === 'out_for_delivery'
      && (int)($orderModal['delivery_employee_id'] ?? 0) === (int)($empId ?? 0);
  ?>
  <dialog class="modal modal-wide" id="delivery-modal-<?= $ordId ?>" data-open-on-load="<?= $isAutoOpen ?>" aria-labelledby="delivery-modal-title-<?= $ordId ?>">
    <div class="modal-head">
      <div>
        <h3 id="delivery-modal-title-<?= $ordId ?>" style="margin: 0; font-size: 1.25rem;">
          Delivery Order #ORD-<?= $ordId ?>
        </h3>
        <span class="caption muted">Placed on <?= date('M j, Y g:i A', strtotime((string)$orderModal['order_date'])) ?></span>
      </div>
      <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
    </div>

    <div class="modal-body" style="padding: 1.5rem;">
      <div class="grid grid-3" style="gap: 1rem; margin-bottom: 1.5rem;">
        <div style="background: var(--color-bg-subtle, #f9fafb); padding: 1rem; border-radius: 8px; border: 1px solid var(--color-border, #e5e7eb);">
          <span class="caption muted" style="font-weight: 600; text-transform: uppercase;">Customer</span>
          <div style="font-weight: 600; font-size: 1rem; margin-top: 0.25rem;"><?= e($orderModal['customer_name']) ?></div>
          <?php if (!empty($orderModal['customer_phone'])): ?>
            <div class="caption" style="margin-top: 0.25rem;">📞 <?= e($orderModal['customer_phone']) ?></div>
          <?php endif; ?>
          <?php if (!empty($orderModal['customer_email'])): ?>
            <div class="caption" style="margin-top: 0.25rem;">✉️ <?= e($orderModal['customer_email']) ?></div>
          <?php endif; ?>
        </div>

        <div style="background: var(--color-bg-subtle, #f9fafb); padding: 1rem; border-radius: 8px; border: 1px solid var(--color-border, #e5e7eb);">
          <span class="caption muted" style="font-weight: 600; text-transform: uppercase;">Payment Eligibility</span>
          <?php if (!empty($orderModal['is_refunded'])): ?>
            <div style="margin-top: 0.35rem;"><span class="status err">Refunded (Ineligible)</span></div>
          <?php elseif (!empty($orderModal['payment_status'])): ?>
            <div class="caption muted" style="margin-top: 0.25rem;">Method: <strong><?= e($orderModal['payment_method']) ?></strong></div>
            <div class="caption" style="margin-top: 0.25rem;">
              Status:
              <span class="status <?= !empty($orderModal['payment_eligible']) ? 'ok' : 'warn' ?>">
                <?= e(ucfirst((string)$orderModal['payment_status'])) ?>
              </span>
            </div>
            <?php if (!empty($orderModal['collection_channel'])): ?>
              <div class="caption muted" style="margin-top: 0.25rem;">
                Collected: <strong><?= e((string)$orderModal['collection_channel']) ?></strong>
                <?php if (!empty($orderModal['collected_at'])): ?>
                  (<?= e((string)$orderModal['collected_at']) ?> UTC)
                <?php endif; ?>
              </div>
            <?php endif; ?>
            <?php if (!empty($orderModal['active_remittance_reference'])): ?>
              <div class="caption muted" style="margin-top: 0.25rem;">
                Remittance: <strong><?= e((string)$orderModal['active_remittance_reference']) ?></strong>
                (<?= e(ucfirst((string)($orderModal['active_remittance_status'] ?? 'submitted'))) ?>)
              </div>
            <?php endif; ?>
          <?php else: ?>
            <div style="margin-top: 0.35rem;"><span class="status warn">No Payment Record</span></div>
            <div class="caption muted" style="margin-top: 0.25rem;">Blocked until payment or COD is verified.</div>
          <?php endif; ?>
        </div>

        <div style="background: var(--color-bg-subtle, #f9fafb); padding: 1rem; border-radius: 8px; border: 1px solid var(--color-border, #e5e7eb);">
          <span class="caption muted" style="font-weight: 600; text-transform: uppercase;">Delivery Status</span>
          <div style="margin-top: 0.25rem;">
            <span class="status <?= $st === 'completed' ? 'ok' : ($st === 'delivery_failed' ? 'err' : 'info') ?>">
              <?= e(ucwords(str_replace('_', ' ', $st))) ?>
            </span>
          </div>
          <div class="caption" style="margin-top: 0.35rem; font-weight: 600;">
            <?php if ($displayAttempt > 0): ?>
              Attempt <?= $displayAttempt ?> of <?= $maxAttempts ?>
            <?php else: ?>
              Not Dispatched (Attempt 0 of <?= $maxAttempts ?>)
            <?php endif; ?>
          </div>
          <?php if ($st === 'delivery_failed'): ?>
            <div class="caption muted" style="margin-top: 0.15rem;">
              Remaining retries: <strong><?= $remainingAttempts ?></strong>
            </div>
          <?php endif; ?>
          <?php if (!empty($orderModal['delivery_employee_name'])): ?>
            <div class="caption muted" style="margin-top: 0.35rem;">
              <?= $st === 'out_for_delivery' ? 'Assigned Courier:' : 'Last Courier:' ?> <strong><?= e($orderModal['delivery_employee_name']) ?></strong>
            </div>
          <?php endif; ?>
          <?php if (!empty($orderModal['rescheduled_date'])): ?>
            <div class="caption muted" style="margin-top: 0.25rem;">
              Scheduled Date (PH): <strong><?= date('M j, Y', strtotime((string)$orderModal['rescheduled_date'])) ?></strong>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <div style="background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: 1rem 1.25rem; margin-bottom: 1.5rem;">
        <h4 style="margin: 0 0 0.5rem 0; font-size: 0.95rem; color: #166534;">Delivery Address &amp; Notes</h4>
        <p style="margin: 0; font-size: 0.9rem; color: #1e293b;">
          <?= e(implode(', ', array_filter([
              $orderModal['delivery_address_line1'] ?? '',
              $orderModal['delivery_address_line2'] ?? '',
              $orderModal['delivery_city'] ?? '',
              $orderModal['delivery_province'] ?? '',
              $orderModal['delivery_postal_code'] ?? '',
          ]))) ?>
        </p>
        <?php if (!empty($orderModal['notes'])): ?>
          <p class="caption muted" style="margin: 0.4rem 0 0 0;"><strong>Notes:</strong> <?= e($orderModal['notes']) ?></p>
        <?php endif; ?>
      </div>

      <?php if ($st === 'delivery_failed'): ?>
        <div style="background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: 1rem 1.25rem; margin-bottom: 1.5rem;">
          <h4 style="margin: 0 0 0.5rem 0; font-size: 0.95rem; color: #991b1b;">Latest Delivery Failure (Attempt <?= $attemptCount ?> of <?= $maxAttempts ?>)</h4>
          <p style="margin: 0; font-size: 0.9rem; color: #b91c1c;">
            <strong>Reason:</strong> <?= e($orderModal['delivery_failure_reason'] ?: 'Not specified') ?>
          </p>
          <?php if (!empty($orderModal['delivery_failed_at'])): ?>
            <p class="caption muted" style="margin: 0.25rem 0 0 0;">
              Failed at (UTC): <?= e((string)$orderModal['delivery_failed_at']) ?>
            </p>
          <?php endif; ?>
          <?php if ($awaitingReschedule): ?>
            <p class="caption" style="margin: 0.5rem 0 0 0; color: #991b1b; font-weight: 600;">
              Waiting for Pet Store Receptionist to set a rescheduled delivery date before retry is permitted.
            </p>
          <?php elseif ($rescheduledFuture): ?>
            <p class="caption" style="margin: 0.5rem 0 0 0; color: #991b1b; font-weight: 600;">
              Re-delivery is scheduled for <?= date('l, M j, Y', strtotime((string)$orderModal['rescheduled_date'])) ?> (Asia/Manila) and cannot be dispatched early.
            </p>
          <?php endif; ?>
          <p class="caption muted" style="margin: 0.4rem 0 0 0;">
            Policy: Maximum <?= $maxAttempts ?> total attempts. Failing Attempt <?= $maxAttempts ?> of <?= $maxAttempts ?> automatically marks the order <strong>Void</strong>.
          </p>
        </div>
      <?php endif; ?>

      <?php if (!empty($attemptsList)): ?>
        <h4 style="margin: 0 0 0.75rem 0; font-size: 1rem;">Delivery Attempt History (<?= count($attemptsList) ?> of <?= $maxAttempts ?>)</h4>
        <div style="border: 1px solid var(--color-border, #e5e7eb); border-radius: 6px; overflow-x: auto; margin-bottom: 1.5rem;">
          <table style="width: 100%; border-collapse: collapse; font-size: 0.875rem;">
            <thead>
              <tr style="background: var(--color-bg-subtle, #f9fafb); border-bottom: 1px solid var(--color-border, #e5e7eb); text-align: left;">
                <th style="padding: 0.55rem 0.75rem;">Attempt</th>
                <th style="padding: 0.55rem 0.75rem;">Courier</th>
                <th style="padding: 0.55rem 0.75rem;">Dispatched (UTC)</th>
                <th style="padding: 0.55rem 0.75rem;">Outcome</th>
                <th style="padding: 0.55rem 0.75rem;">Notes / Accuracy Check</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($attemptsList as $att): ?>
                <?php
                $attNum = (int)$att['attempt_number'];
                $attOutcome = (string)$att['outcome'];
                $attBadge = $attOutcome === 'completed' ? 'ok' : ($attOutcome === 'failed' ? 'err' : 'info');
                ?>
                <tr style="border-bottom: 1px solid var(--color-border, #f3f4f6);">
                  <td style="padding: 0.55rem 0.75rem; font-weight: 600; white-space: nowrap;">
                    Attempt <?= $attNum ?> of <?= $maxAttempts ?>
                  </td>
                  <td style="padding: 0.55rem 0.75rem;"><?= e((string)($att['courier_name'] ?? ('Employee #' . (int)$att['courier_employee_id']))) ?></td>
                  <td style="padding: 0.55rem 0.75rem;" class="caption muted"><?= !empty($att['dispatched_at']) ? e((string)$att['dispatched_at']) : 'Unknown (legacy)' ?></td>
                  <td style="padding: 0.55rem 0.75rem;">
                    <span class="status <?= $attBadge ?>"><?= e(ucwords(str_replace('_', ' ', $attOutcome))) ?></span>
                    <?php if ($attOutcome === 'failed' && !empty($att['failed_at'])): ?>
                      <div class="caption muted"><?= e((string)$att['failed_at']) ?> UTC</div>
                    <?php elseif ($attOutcome === 'completed' && !empty($att['completed_at'])): ?>
                      <div class="caption muted"><?= e((string)$att['completed_at']) ?> UTC</div>
                    <?php endif; ?>
                  </td>
                  <td style="padding: 0.55rem 0.75rem;">
                    <?php if ($attOutcome === 'failed' && !empty($att['failure_reason'])): ?>
                      <div style="color: #b91c1c;"><strong>Failure:</strong> <?= e((string)$att['failure_reason']) ?></div>
                    <?php elseif ($attOutcome === 'completed'): ?>
                      <div class="caption" style="color: #166534;">Delivered successfully</div>
                    <?php else: ?>
                      <div class="caption muted">Currently out for delivery</div>
                    <?php endif; ?>
                    <?php if ($attNum >= 2 && !empty($att['confirmed_items_match']) && !empty($att['confirmed_quantities_match']) && !empty($att['confirmed_no_damage'])): ?>
                      <div class="caption muted" style="margin-top: 0.2rem;">
                        &#10003; 3-point accuracy confirmed by <?= e((string)($att['confirmed_by_name'] ?? ('Employee #' . (int)($att['confirmed_by_employee_id'] ?? 0)))) ?>
                        <?php if (!empty($att['confirmed_at'])): ?>
                          (<?= e((string)$att['confirmed_at']) ?> UTC)
                        <?php endif; ?>
                      </div>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>

      <h4 style="margin: 0 0 0.75rem 0; font-size: 1rem;">Ordered Items</h4>
      <div style="border: 1px solid var(--color-border, #e5e7eb); border-radius: 6px; overflow: hidden; margin-bottom: 1.5rem;">
        <table style="width: 100%; border-collapse: collapse;">
          <thead>
            <tr style="background: var(--color-bg-subtle, #f9fafb); border-bottom: 1px solid var(--color-border, #e5e7eb); text-align: left;">
              <th style="padding: 0.6rem 0.75rem; font-size: 0.8rem;">Product</th>
              <th style="padding: 0.6rem 0.75rem; font-size: 0.8rem;">SKU</th>
              <th style="padding: 0.6rem 0.75rem; font-size: 0.8rem; text-align: center;">Qty</th>
              <th style="padding: 0.6rem 0.75rem; font-size: 0.8rem; text-align: right;">Unit Price</th>
              <th style="padding: 0.6rem 0.75rem; font-size: 0.8rem; text-align: right;">Line Total</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach (($orderModal['items'] ?? []) as $it): ?>
              <?php $lTot = (float)$it['unit_price'] * (int)$it['quantity']; ?>
              <tr style="border-bottom: 1px solid var(--color-border, #f3f4f6);">
                <td style="padding: 0.65rem 0.75rem; font-weight: 500;"><?= e($it['product_name']) ?></td>
                <td style="padding: 0.65rem 0.75rem; font-family: var(--font-mono, monospace); font-size: 0.85rem;" class="muted"><?= e($it['sku'] ?: '—') ?></td>
                <td style="padding: 0.65rem 0.75rem; text-align: center; font-weight: 600;"><?= (int)$it['quantity'] ?></td>
                <td style="padding: 0.65rem 0.75rem; text-align: right;">₱<?= number_format((float)$it['unit_price'], 2) ?></td>
                <td style="padding: 0.65rem 0.75rem; text-align: right; font-weight: 600;">₱<?= number_format($lTot, 2) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
          <tfoot>
            <?php
            $dFee = (float)($orderModal['delivery_fee'] ?? 0.0);
            $dSub = isset($orderModal['subtotal_amount']) && $orderModal['subtotal_amount'] !== null
                ? (float)$orderModal['subtotal_amount']
                : max(0.0, (float)$orderModal['total_amount'] - $dFee);
            ?>
            <tr style="background: var(--color-bg-subtle, #f9fafb); border-top: 1px solid var(--color-border, #e5e7eb);">
              <th colspan="4" style="padding: 0.5rem 1rem; text-align: right; font-weight: 500;">Product Subtotal:</th>
              <th style="padding: 0.5rem 1rem; text-align: right; font-weight: 500;">₱<?= number_format($dSub, 2) ?></th>
            </tr>
            <tr style="background: var(--color-bg-subtle, #f9fafb);">
              <th colspan="4" style="padding: 0.5rem 1rem; text-align: right; font-weight: 500;">Delivery Fee:</th>
              <th style="padding: 0.5rem 1rem; text-align: right; font-weight: 500;">₱<?= number_format($dFee, 2) ?></th>
            </tr>
            <tr style="background: var(--color-bg-subtle, #f9fafb); border-top: 2px solid var(--color-border, #e5e7eb);">
              <th colspan="4" style="padding: 0.75rem 1rem; text-align: right;">Total:</th>
              <th style="padding: 0.75rem 1rem; text-align: right; color: var(--color-primary, #047857);">₱<?= number_format((float)$orderModal['total_amount'], 2) ?></th>
            </tr>
          </tfoot>
        </table>
      </div>

      <?php if ($isCourier): ?>
        <?php
        $isPendingCod = empty($orderModal['is_refunded'])
            && in_array(strtolower(trim((string)($orderModal['payment_method'] ?? ''))), ['cod', 'cash'], true)
            && (string)($orderModal['payment_status'] ?? '') === 'pending';
        ?>
        <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 1rem 1.25rem;">
          <h4 style="margin: 0 0 0.75rem 0; font-size: 0.95rem; color: #1e293b;">Courier Actions</h4>

          <?php if ($st === 'processing'): ?>
            <?php if ($canDispatch): ?>
              <form method="post" action="/delivery/orders/<?= $ordId ?>/dispatch" style="margin: 0;">
                <?= \App\Core\CSRF::field() ?>
                <button type="submit" class="btn primary btn-sm">
                  🚚 Claim &amp; Dispatch Delivery
                </button>
              </form>
            <?php else: ?>
              <p class="caption" style="margin: 0; color: #b91c1c;">
                <?php if (empty($orderModal['payment_eligible'])): ?>
                  <?= e((string)($orderModal['payment_ineligible_reason'] ?? 'Order is not eligible for dispatch.')) ?>
                <?php else: ?>
                  This order is not available for dispatch.
                <?php endif; ?>
              </p>
            <?php endif; ?>

          <?php elseif ($st === 'delivery_failed'): ?>
            <?php if ($canRetryDispatch && $nextAttempt !== null): ?>
              <form method="post" action="/delivery/orders/<?= $ordId ?>/redispatch" style="margin: 0; display: flex; flex-direction: column; gap: 0.75rem;">
                <?= \App\Core\CSRF::field() ?>
                <div>
                  <strong style="font-size: 0.95rem;">Re-Dispatch Delivery &mdash; Attempt <?= (int)$nextAttempt ?> of <?= $maxAttempts ?></strong>
                  <p class="caption muted" style="margin: 0.2rem 0 0 0;">
                    Any active Pet Store Delivery Personnel employee may claim this rescheduled retry. Confirm all three order-accuracy checks below before re-dispatching (existing in-transit stock reservations are reused).
                  </p>
                </div>

                <?php if ($isNextAttemptFinal): ?>
                  <div style="background: #fef2f2; border: 1px solid #fca5a5; border-radius: 6px; padding: 0.65rem 0.85rem; color: #991b1b; font-size: 0.85rem; font-weight: 600;">
                    &#9888;&#65039; Final Attempt Notice: This is Attempt <?= $maxAttempts ?> of <?= $maxAttempts ?>. A fourth failed delivery attempt will automatically mark this order <strong>Void</strong>.
                  </div>
                <?php endif; ?>

                <div style="display: flex; flex-direction: column; gap: 0.45rem; background: var(--surface, #ffffff); border: 1px solid #cbd5e1; border-radius: 6px; padding: 0.75rem 0.9rem;">
                  <span class="caption" style="font-weight: 700; text-transform: uppercase; letter-spacing: 0.02em;">Mandatory Pre-Dispatch Accuracy Confirmations <span style="color: #b91c1c;">*</span></span>
                  <label for="chk-items-<?= $ordId ?>" class="caption" style="display: flex; align-items: flex-start; gap: 0.5rem; cursor: pointer;">
                    <input type="checkbox" id="chk-items-<?= $ordId ?>" name="confirm_items_match" value="1" required style="margin-top: 0.15rem;">
                    <span>Items physically packed exactly match the ordered products above.</span>
                  </label>
                  <label for="chk-qty-<?= $ordId ?>" class="caption" style="display: flex; align-items: flex-start; gap: 0.5rem; cursor: pointer;">
                    <input type="checkbox" id="chk-qty-<?= $ordId ?>" name="confirm_quantities_match" value="1" required style="margin-top: 0.15rem;">
                    <span>Quantities for every line item exactly match the order.</span>
                  </label>
                  <label for="chk-dmg-<?= $ordId ?>" class="caption" style="display: flex; align-items: flex-start; gap: 0.5rem; cursor: pointer;">
                    <input type="checkbox" id="chk-dmg-<?= $ordId ?>" name="confirm_no_damage" value="1" required style="margin-top: 0.15rem;">
                    <span>No items are damaged, opened, expired, or defective.</span>
                  </label>
                </div>

                <div>
                  <button type="submit" class="btn primary btn-sm">
                    &#128666; Confirm &amp; Re-Dispatch (Attempt <?= (int)$nextAttempt ?> of <?= $maxAttempts ?>)
                  </button>
                </div>
              </form>
            <?php else: ?>
              <p class="caption" style="margin: 0; color: #991b1b; font-weight: 500;">
                <?php if ($attemptCount >= $maxAttempts): ?>
                  Maximum <?= $maxAttempts ?> delivery attempts reached. No further retries are permitted.
                <?php elseif (empty($orderModal['payment_eligible'])): ?>
                  <?= e((string)($orderModal['payment_ineligible_reason'] ?? 'Order payment state is not eligible for re-dispatch.')) ?>
                <?php elseif ($awaitingReschedule): ?>
                  Re-dispatch blocked: Pet Store Receptionist must reschedule this failed delivery first.
                <?php elseif ($rescheduledFuture): ?>
                  Re-dispatch blocked until the rescheduled date (<?= date('M j, Y', strtotime((string)$orderModal['rescheduled_date'])) ?>, Asia/Manila).
                <?php else: ?>
                  Re-dispatch is currently unavailable for this order (missing prior attempt record).
                <?php endif; ?>
              </p>
            <?php endif; ?>

          <?php elseif ($canCompleteOrFail): ?>
            <div style="display: flex; flex-direction: column; gap: 1rem;">
              <form method="post" action="/delivery/orders/<?= $ordId ?>/complete" style="margin: 0; display: flex; flex-direction: column; gap: 0.6rem; align-items: flex-start;">
                <?= \App\Core\CSRF::field() ?>
                <?php if ($isPendingCod): ?>
                  <label class="caption" style="display: flex; align-items: center; gap: 0.45rem; cursor: pointer; font-weight: 600;">
                    <input type="checkbox" name="confirm_cod_collected" value="1" required>
                    Confirm COD cash collected from customer (₱<?= number_format((float)$orderModal['total_amount'], 2) ?>) <span style="color: #b91c1c;">*</span>
                  </label>
                <?php endif; ?>
                <button type="submit" class="btn primary btn-sm">✓ Mark Delivered (Completed)</button>
              </form>

              <form method="post" action="/delivery/orders/<?= $ordId ?>/fail" style="margin: 0; padding-top: 0.75rem; border-top: 1px solid #e2e8f0;">
                <?= \App\Core\CSRF::field() ?>
                <?php if ($isFinalAttemptActive): ?>
                  <div style="background: #fef2f2; border: 1px solid #fca5a5; border-radius: 6px; padding: 0.55rem 0.8rem; color: #991b1b; font-size: 0.825rem; font-weight: 600; margin-bottom: 0.55rem;">
                    &#9888;&#65039; Final Attempt (<?= $maxAttempts ?> of <?= $maxAttempts ?>): Reporting a failure here will automatically transition Order #ORD-<?= $ordId ?> to <strong>Void</strong>.
                  </div>
                <?php endif; ?>
                <label for="fail-reason-<?= $ordId ?>" class="caption" style="display: block; font-weight: 600; color: #991b1b; margin-bottom: 0.35rem;">
                  Report Delivery Failure &mdash; Attempt <?= max(1, $displayAttempt) ?> of <?= $maxAttempts ?> (Reason required):
                </label>
                <div style="display: flex; gap: 0.75rem; flex-wrap: wrap; align-items: center;">
                  <input type="text"
                         id="fail-reason-<?= $ordId ?>"
                         name="delivery_failure_reason"
                         maxlength="255"
                         required
                         placeholder="e.g., Customer unavailable, wrong address, unreachable"
                         style="flex: 1; min-width: 240px; padding: 0.45rem 0.65rem; border: 1px solid #fca5a5; border-radius: 6px;">
                  <button type="submit" class="btn danger btn-sm">
                    <?= $isFinalAttemptActive ? '⚠️ Mark Failed &amp; Void Order' : '⚠️ Mark Delivery Failed' ?>
                  </button>
                </div>
              </form>
            </div>

          <?php elseif ($st === 'completed'): ?>
            <div style="display: flex; gap: 0.75rem; align-items: center; flex-wrap: wrap;">
              <span class="status ok">✓ Delivery completed.</span>
              <?php if ($isPendingCod): ?>
                <form method="post" action="/delivery/orders/<?= $ordId ?>/collect-cod" style="margin: 0;">
                  <?= \App\Core\CSRF::field() ?>
                  <button type="submit" class="btn primary btn-sm">💵 Confirm COD Cash Collected (₱<?= number_format((float)$orderModal['total_amount'], 2) ?>)</button>
                </form>
              <?php endif; ?>
            </div>
          <?php else: ?>
            <span class="caption muted">No courier actions available for this order.</span>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
  </dialog>
<?php endforeach; ?>

<style>
.order-table-row:hover {
  background: var(--color-bg-subtle, #f9fafb);
}
</style>
