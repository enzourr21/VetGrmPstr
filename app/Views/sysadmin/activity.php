<?php
require __DIR__ . '/_nav.php';
$unitQuery = !empty($isSuper) ? '?unit_id=' . (int)$unitId : '';
$f = $filters;
$qs = function (array $extra = []) use ($f, $unitId, $isSuper): string {
    $q = array_filter([
        'unit_id' => $isSuper ? $unitId : null,
        'type' => $f['type'] ?: null,
        'employee_id' => $f['employee_id'] ?: null,
        'date_from' => $f['date_from'] ?: null,
        'date_to' => $f['date_to'] ?: null,
    ] + $extra, fn($v) => $v !== null && $v !== '');
    return $q ? '?' . http_build_query($q) : '';
};
$hasFilter = $f['type'] !== '' || $f['employee_id'] || $f['date_from'] !== '' || $f['date_to'] !== '';
$labels = \App\Models\Audit::ADMIN_ACTIVITY_TYPES;
?>

<div class="page-head">
  <div>
    <p class="eyebrow"><?= e($unitName) ?> · Audit Trail</p>
    <h1>Administrative Activity Log</h1>
    <p class="muted">A permanent, read-only history of administrative actions recorded within <strong><?= e($unitName) ?></strong>, newest first.</p>
  </div>
</div>

<section class="card" style="margin-bottom: 1.25rem;">
  <form method="get" action="/sysadmin/activity" class="activity-filters">
    <?php if ($isSuper): ?><input type="hidden" name="unit_id" value="<?= (int)$unitId ?>"><?php endif; ?>
    <div class="field">
      <label for="f-type">Activity type</label>
      <select id="f-type" name="type">
        <option value="">All activity</option>
        <?php foreach (\App\Models\Audit::ADMIN_ACTIVITY_FILTERS as $key => [$label]): ?>
          <option value="<?= e($key) ?>" <?= $f['type'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label for="f-emp">Affected employee</label>
      <select id="f-emp" name="employee_id">
        <option value="">Any employee</option>
        <?php foreach ($employeeOptions as $emp): ?>
          <option value="<?= (int)$emp['employee_id'] ?>" <?= (int)$f['employee_id'] === (int)$emp['employee_id'] ? 'selected' : '' ?>>
            <?= e($emp['first_name'] . ' ' . $emp['last_name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label for="f-from">From</label>
      <input id="f-from" name="date_from" type="date" value="<?= e($f['date_from']) ?>">
    </div>
    <div class="field">
      <label for="f-to">To</label>
      <input id="f-to" name="date_to" type="date" value="<?= e($f['date_to']) ?>">
    </div>
    <div class="row" style="align-items: flex-end; gap: 0.5rem;">
      <button type="submit" class="btn secondary">Filter</button>
      <?php if ($hasFilter): ?><a class="btn ghost" href="/sysadmin/activity<?= $unitQuery ?>">Reset</a><?php endif; ?>
    </div>
  </form>
</section>

<section class="card" id="activity-log-card">
  <div class="row" style="justify-content: space-between; margin-bottom: 1rem;">
    <h2>Activity (<span id="activity-total-count"><?= (int)$result['total'] ?></span>)</h2>
    <span class="caption" id="activity-page-header">Page <?= (int)$result['page'] ?> of <?= (int)$result['pages'] ?></span>
  </div>

  <?php if (!$result['rows']): ?>
    <div class="empty">
      <?= $hasFilter ? 'No activity matches the selected filters.' : 'No administrative activity has been recorded for ' . e($unitName) . ' yet.' ?>
    </div>
  <?php else: ?>
    <div class="activity-scroll">
      <table class="activity-table">
        <thead>
          <tr>
            <th>Date and time</th>
            <th>Administrator</th>
            <th>Activity</th>
            <th>Affected employee</th>
            <th>Details</th>
          </tr>
        </thead>
        <tbody id="activity-table-body">
          <?php foreach ($result['rows'] as $row): ?>
            <tr>
              <td class="tabular"><?= e(date('M j, Y, g:i A', strtotime((string)$row['created_at']))) ?></td>
              <td><?= e($row['actor_name'] !== '' ? $row['actor_name'] : ($row['actor_email'] ?: 'System')) ?></td>
              <td><strong><?= e($labels[$row['action_code']] ?? $row['action_code']) ?></strong></td>
              <td><?= e($row['affected_name'] !== '' ? $row['affected_name'] : '—') ?></td>
              <td>
                <?= e($row['summary']) ?>
                <?php if ($row['old_value'] !== null || $row['new_value'] !== null): ?>
                  <div class="caption">
                    <?php if ($row['old_value'] !== null): ?>Previous: <code><?= e($row['old_value']) ?></code><?php endif; ?>
                    <?php if ($row['old_value'] !== null && $row['new_value'] !== null): ?> &rarr; <?php endif; ?>
                    <?php if ($row['new_value'] !== null): ?>New: <code><?= e($row['new_value']) ?></code><?php endif; ?>
                  </div>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php
      $currentPage = (int)$result['page'];
      $totalPages = max(1, (int)$result['pages']);
      $prevUrl = '/sysadmin/activity' . $qs(['page' => max(1, $currentPage - 1)]);
      $nextUrl = '/sysadmin/activity' . $qs(['page' => min($totalPages, $currentPage + 1)]);
    ?>
    <nav class="pagination-centered" id="activity-pagination" aria-label="Administrative activity log pagination" style="margin-top: 1.25rem;"
         data-current-page="<?= $currentPage ?>"
         data-total-pages="<?= $totalPages ?>">
      <button type="button"
              class="btn ghost btn-sm pagination-prev"
              data-page-action="prev"
              <?= $currentPage <= 1 ? 'disabled aria-disabled="true"' : '' ?>>&larr; Previous</button>

      <span class="pagination-sep">&middot;</span>
      <span class="pagination-status" id="activity-pagination-status">Page <?= $currentPage ?> of <?= $totalPages ?></span>
      <span class="pagination-sep">&middot;</span>

      <button type="button"
              class="btn ghost btn-sm pagination-next"
              data-page-action="next"
              <?= $currentPage >= $totalPages ? 'disabled aria-disabled="true"' : '' ?>>Next &rarr;</button>
    </nav>

    <script>
    (function () {
      const card = document.getElementById('activity-log-card');
      const tbody = document.getElementById('activity-table-body');
      const nav = document.getElementById('activity-pagination');
      const headerStatus = document.getElementById('activity-page-header');
      const footerStatus = document.getElementById('activity-pagination-status');
      const totalEl = document.getElementById('activity-total-count');
      if (!card || !tbody || !nav) return;

      const prevBtn = nav.querySelector('[data-page-action="prev"]');
      const nextBtn = nav.querySelector('[data-page-action="next"]');
      let currentPage = parseInt(nav.dataset.currentPage || '1', 10);
      let totalPages = parseInt(nav.dataset.totalPages || '1', 10);
      let loading = false;

      function buildUrl(targetPage, asJson) {
        const url = new URL(window.location.href);
        if (targetPage <= 1) {
          url.searchParams.delete('page');
        } else {
          url.searchParams.set('page', String(targetPage));
        }
        if (asJson) {
          url.searchParams.set('format', 'json');
        } else {
          url.searchParams.delete('format');
        }
        return url.toString();
      }

      function renderRows(rows) {
        tbody.textContent = '';
        rows.forEach(function (row) {
          const tr = document.createElement('tr');

          const tdDate = document.createElement('td');
          tdDate.className = 'tabular';
          tdDate.textContent = row.date_time || '';
          tr.appendChild(tdDate);

          const tdActor = document.createElement('td');
          tdActor.textContent = row.actor || 'System';
          tr.appendChild(tdActor);

          const tdActivity = document.createElement('td');
          const strong = document.createElement('strong');
          strong.textContent = row.activity || '';
          tdActivity.appendChild(strong);
          tr.appendChild(tdActivity);

          const tdAffected = document.createElement('td');
          tdAffected.textContent = row.affected || '—';
          tr.appendChild(tdAffected);

          const tdDetails = document.createElement('td');
          tdDetails.appendChild(document.createTextNode(row.summary || ''));
          if (row.old_value !== null || row.new_value !== null) {
            const cap = document.createElement('div');
            cap.className = 'caption';
            if (row.old_value !== null) {
              cap.appendChild(document.createTextNode('Previous: '));
              const cOld = document.createElement('code');
              cOld.textContent = row.old_value;
              cap.appendChild(cOld);
            }
            if (row.old_value !== null && row.new_value !== null) {
              cap.appendChild(document.createTextNode(' → '));
            }
            if (row.new_value !== null) {
              cap.appendChild(document.createTextNode('New: '));
              const cNew = document.createElement('code');
              cNew.textContent = row.new_value;
              cap.appendChild(cNew);
            }
            tdDetails.appendChild(cap);
          }
          tr.appendChild(tdDetails);

          tbody.appendChild(tr);
        });
      }

      function syncControls(page, pages, total) {
        currentPage = page;
        totalPages = Math.max(1, pages);
        nav.dataset.currentPage = String(currentPage);
        nav.dataset.totalPages = String(totalPages);

        const label = 'Page ' + currentPage + ' of ' + totalPages;
        if (headerStatus) headerStatus.textContent = label;
        if (footerStatus) footerStatus.textContent = label;
        if (totalEl && typeof total === 'number') totalEl.textContent = String(total);

        if (prevBtn) {
          const disablePrev = currentPage <= 1;
          prevBtn.disabled = disablePrev;
          prevBtn.setAttribute('aria-disabled', disablePrev ? 'true' : 'false');
        }
        if (nextBtn) {
          const disableNext = currentPage >= totalPages;
          nextBtn.disabled = disableNext;
          nextBtn.setAttribute('aria-disabled', disableNext ? 'true' : 'false');
        }
      }

      async function loadPage(targetPage, pushHistory) {
        if (loading || targetPage < 1 || targetPage > totalPages || targetPage === currentPage) {
          return;
        }
        loading = true;
        card.setAttribute('aria-busy', 'true');
        tbody.style.opacity = '0.55';
        if (prevBtn) prevBtn.disabled = true;
        if (nextBtn) nextBtn.disabled = true;

        try {
          const res = await fetch(buildUrl(targetPage, true), {
            headers: {
              'X-Requested-With': 'XMLHttpRequest',
              'Accept': 'application/json'
            },
            credentials: 'same-origin'
          });
          if (!res.ok) throw new Error('HTTP ' + res.status);
          const data = await res.json();
          if (!data || !data.ok || !Array.isArray(data.rows)) {
            throw new Error('Invalid response');
          }
          renderRows(data.rows);
          syncControls(data.page, data.pages, data.total);
          if (pushHistory && window.history && typeof window.history.pushState === 'function') {
            window.history.pushState({ activityPage: data.page }, '', buildUrl(data.page, false));
          }
        } catch (err) {
          window.location.href = buildUrl(targetPage, false);
        } finally {
          loading = false;
          card.removeAttribute('aria-busy');
          tbody.style.opacity = '';
          syncControls(currentPage, totalPages, null);
        }
      }

      if (prevBtn) {
        prevBtn.addEventListener('click', function () {
          loadPage(currentPage - 1, true);
        });
      }
      if (nextBtn) {
        nextBtn.addEventListener('click', function () {
          loadPage(currentPage + 1, true);
        });
      }

      window.addEventListener('popstate', function () {
        const params = new URLSearchParams(window.location.search);
        const p = parseInt(params.get('page') || '1', 10);
        const safePage = Number.isFinite(p) && p >= 1 ? p : 1;
        if (safePage !== currentPage) {
          loadPage(safePage, false);
        }
      });
    })();
    </script>
  <?php endif; ?>
</section>

