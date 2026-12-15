<?php if (empty($logs)): ?>
  <div class="card">
    <p class="muted" style="margin: 0;">No audit log entries match the selected filters.</p>
  </div>
<?php else: ?>
  <div class="table-wrap">
    <table class="sa-activity-table">
      <thead>
        <tr>
          <th>#</th>
          <th>Timestamp</th>
          <th>Action</th>
          <th>Business Unit</th>
          <th>Actor</th>
          <th>Summary</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($logs as $log): ?>
          <tr>
            <td class="tabular caption" style="white-space: nowrap;">#<?= (int)$log['log_id'] ?></td>
            <td class="tabular caption" style="white-space: nowrap;"><?= e((string)$log['created_at']) ?></td>
            <td style="white-space: nowrap;"><code><?= e((string)$log['action_code']) ?></code></td>
            <td style="white-space: nowrap;"><?= e((string)($log['business_unit_name'] ?: 'System-Wide')) ?></td>
            <td><?= e(trim((string)($log['actor_name'] ?? '')) !== '' ? (string)$log['actor_name'] : (string)($log['actor_email'] ?: 'System')) ?></td>
            <td><?= e((string)$log['summary']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php require dirname(__DIR__) . '/partials/pagination.php'; ?>
<?php endif; ?>
