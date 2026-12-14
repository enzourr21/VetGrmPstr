<?php
$q = $searchQuery ?? '';
$catFilter = $categoryFilter ?? '';
$availFilter = $availabilityFilter ?? '';
$listing = $listing ?? [
    'rows' => $products ?? [],
    'total' => count($products ?? []),
    'page' => 1,
    'pages' => 1,
    'per_page' => 12,
    'range_start' => !empty($products) ? 1 : 0,
    'range_end' => count($products ?? []),
    'counts' => ['total' => count($products ?? []), 'available' => 0, 'unavailable' => 0],
];
$products = $listing['rows'] ?? ($products ?? []);
$currentPage = (int)($listing['page'] ?? 1);
$totalPages = max(1, (int)($listing['pages'] ?? 1));
$totalMatching = (int)($listing['total'] ?? count($products));
$rangeStart = (int)($listing['range_start'] ?? 0);
$rangeEnd = (int)($listing['range_end'] ?? 0);
$perPage = max(1, (int)($listing['per_page'] ?? 12));
$pagination = [
    'total' => $totalMatching,
    'page' => $currentPage,
    'pages' => $totalPages,
    'per_page' => $perPage,
    'offset' => ($currentPage - 1) * $perPage,
    'range_start' => $rangeStart,
    'range_end' => $rangeEnd,
    'has_prev' => $currentPage > 1,
    'has_next' => $currentPage < $totalPages,
];
$paginationBasePath = $paginationBasePath ?? '/manager/products';
$paginationQuery = $paginationQuery ?? [];
$paginationAriaLabel = 'Products pagination';
?>
<div class="row" style="justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 1rem;">
  <h2 style="margin: 0;"><?= e($unitName) ?> Store Catalog</h2>
  <span class="caption tabular" id="bm-products-range">
    <?php if ($totalMatching > 0): ?>
      Showing <?= $rangeStart ?>&ndash;<?= $rangeEnd ?> of <?= $totalMatching ?> <?= $totalMatching === 1 ? 'product' : 'products' ?>
    <?php else: ?>
      0 products
    <?php endif; ?>
  </span>
</div>

<div id="products-inline-toast" style="display: none; margin-bottom: 0.85rem; padding: 0.6rem 0.85rem; border-radius: 8px; font-size: 0.875rem;"></div>

<?php if (empty($products)): ?>
  <div class="empty">
    <?php if ($q !== '' || $catFilter !== '' || $availFilter !== ''): ?>
      No products match the current search or filter criteria.
    <?php else: ?>
      No products have been added to <?= e($unitName) ?>'s digital store yet. Use <strong>+ Add Product</strong> to select from the shared catalog.
    <?php endif; ?>
  </div>
<?php else: ?>
  <table class="bm-products-table">
    <thead>
      <tr>
        <th style="width: 48%;">Product</th>
        <th style="width: 16%;">Selling Price</th>
        <th style="width: 16%;">Availability</th>
        <th style="width: 20%; text-align: right;">Action</th>
      </tr>
    </thead>
    <tbody id="bm-products-tbody">
      <?php foreach ($products as $p):
        $bpId = (int)$p['business_product_id'];
        $isAvailable = ((string)$p['product_status'] === 'active');
        $toggleAction = !empty($isSuper)
            ? "/manager/units/{$unitId}/products/{$bpId}/status"
            : "/manager/products/{$bpId}/status";
      ?>
        <tr class="bm-prod-row"
            tabindex="0"
            role="button"
            aria-label="View details for <?= e($p['product_name']) ?>"
            data-name="<?= e((string)$p['product_name']) ?>"
            data-sku="<?= e((string)($p['sku'] ?: '—')) ?>"
            data-category="<?= e((string)($p['product_category'] ?: 'Uncategorized')) ?>"
            data-price="<?= e(peso((float)$p['selling_price'])) ?>"
            data-status="<?= $isAvailable ? 'active' : 'inactive' ?>"
            data-description="<?= e((string)($p['description'] ?: 'No description provided.')) ?>"
            data-image="<?= e((string)($p['image_url'] ?? '')) ?>">
          <td>
            <div class="bm-prod-cell">
              <div class="bm-prod-thumb">
                <?php if (!empty($p['image_url'])): ?>
                  <img src="<?= e($p['image_url']) ?>" alt="<?= e($p['product_name']) ?>" loading="lazy">
                <?php else: ?>
                  <span aria-hidden="true">&#128230;</span>
                <?php endif; ?>
              </div>
              <div class="bm-prod-meta">
                <span class="bm-prod-name"><?= e($p['product_name']) ?></span>
                <?php if (!empty($p['description'])): ?>
                  <span class="bm-prod-desc"><?= e($p['description']) ?></span>
                <?php endif; ?>
              </div>
            </div>
          </td>
          <td class="tabular"><strong><?= peso((float)$p['selling_price']) ?></strong></td>
          <td>
            <span class="status <?= $isAvailable ? 'ok' : 'err' ?>" data-status-pill>
              <?= $isAvailable ? 'Available' : 'Unavailable' ?>
            </span>
          </td>
          <td class="bm-prod-action-cell">
            <form method="post" action="<?= e($toggleAction) ?>" class="availability-toggle-form" style="display: inline;">
              <?= \App\Core\CSRF::field() ?>
              <input type="hidden" name="availability" value="<?= $isAvailable ? 'unavailable' : 'available' ?>">
              <input type="hidden" name="return_q" value="<?= e($q) ?>">
              <input type="hidden" name="return_category" value="<?= e($catFilter) ?>">
              <input type="hidden" name="return_availability" value="<?= e($availFilter) ?>">
              <input type="hidden" name="return_page" value="<?= $currentPage ?>">
              <button type="submit" class="btn <?= $isAvailable ? 'ghost' : 'secondary' ?> btn-sm" data-toggle-btn>
                <?= $isAvailable ? 'Mark Unavailable' : 'Mark Available' ?>
              </button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>

  <?php require APP_ROOT . '/app/Views/partials/pagination.php'; ?>
<?php endif; ?>
