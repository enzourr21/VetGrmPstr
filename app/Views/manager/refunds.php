<?php
require __DIR__ . '/_nav.php';
$q = $searchQuery ?? '';
$stFilter = $statusFilter ?? '';
$activeSort = $sortKey ?? 'default';
$hasActiveFilters = ($q !== '' || $stFilter !== '' || $activeSort !== 'default');
$formAction = $paginationBasePath ?? '/manager/refunds';
$resetUrl = $formAction . ((!empty($isSuper) && !str_contains($formAction, '/units/')) ? ('?unit_id=' . (int)$unitId) : '');
?>

<div class="page-head">
  <div>
    <p class="eyebrow">Refund Management</p>
    <h1>Refunds</h1>
    <p class="muted">Review all customer refund requests across pending, approved, and rejected outcomes without altering completed sales history.</p>
  </div>
</div>

<!-- Search, Status Filter & Sorting Bar -->
<section class="card" style="margin-bottom: 1.5rem; padding: 1rem 1.25rem;">
  <form method="get"
        action="<?= e($formAction) ?>"
        class="row"
        style="gap: 0.75rem; align-items: flex-end; flex-wrap: wrap;"
        data-async-form
        data-async-target="manager-refunds-results">
    <?php if (!empty($isSuper) && !str_contains($formAction, '/units/')): ?>
      <input type="hidden" name="unit_id" value="<?= (int)$unitId ?>">
    <?php endif; ?>

    <div class="field" style="margin: 0; min-width: 250px; flex: 1;">
      <label for="refund-search" class="caption" style="display: block; margin-bottom: 0.25rem;">Search Customer Name, Customer ID, or Order ID</label>
      <div class="search-input-wrap">
        <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <circle cx="11" cy="11" r="8"></circle>
          <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
        </svg>
        <input id="refund-search" type="search" name="q" value="<?= e($q) ?>" data-default-value="" placeholder="Customer name, Customer ID, Order ID, or ref... (Press Enter)" class="search-input">
      </div>
    </div>

    <div class="field" style="margin: 0; width: 175px;">
      <label for="refund-status" class="caption" style="display: block; margin-bottom: 0.25rem;">Request Status</label>
      <select id="refund-status" name="status" data-default-value="" onchange="this.form.submit()" style="width: 100%;">
        <option value="" <?= $stFilter === '' ? 'selected' : '' ?>>All Statuses</option>
        <option value="pending" <?= $stFilter === 'pending' ? 'selected' : '' ?>>Pending Review</option>
        <option value="approved" <?= $stFilter === 'approved' ? 'selected' : '' ?>>Approved</option>
        <option value="rejected" <?= $stFilter === 'rejected' ? 'selected' : '' ?>>Rejected</option>
      </select>
    </div>

    <div class="field" style="margin: 0; width: 230px;">
      <label for="refund-sort" class="caption" style="display: block; margin-bottom: 0.25rem;">Sort By</label>
      <select id="refund-sort" name="sort" data-default-value="default" onchange="this.form.submit()" style="width: 100%;">
        <option value="default" <?= $activeSort === 'default' ? 'selected' : '' ?>>Pending First (Newest)</option>
        <option value="date_desc" <?= $activeSort === 'date_desc' ? 'selected' : '' ?>>Request Date: Newest First</option>
        <option value="date_asc" <?= $activeSort === 'date_asc' ? 'selected' : '' ?>>Request Date: Oldest First</option>
        <option value="amount_desc" <?= $activeSort === 'amount_desc' ? 'selected' : '' ?>>Requested Amount: Highest First</option>
        <option value="amount_asc" <?= $activeSort === 'amount_asc' ? 'selected' : '' ?>>Requested Amount: Lowest First</option>
      </select>
    </div>

    <div class="row" style="align-items: center;">
      <a href="<?= e($resetUrl) ?>"
         class="btn ghost btn-sm"
         data-async-reset
         data-async-target="manager-refunds-results"
         <?= $hasActiveFilters ? '' : 'hidden' ?>>Reset</a>
    </div>
  </form>
</section>

<div id="manager-refunds-results" data-async-region="manager-refunds-results">
  <?php require __DIR__ . '/_refunds_results.php'; ?>
</div>
