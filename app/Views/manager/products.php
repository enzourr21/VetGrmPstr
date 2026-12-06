<?php
require __DIR__ . '/_nav.php';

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
$currentPage = (int)$listing['page'];
$totalPages = max(1, (int)$listing['pages']);
$totalMatching = (int)$listing['total'];
$rangeStart = (int)$listing['range_start'];
$rangeEnd = (int)$listing['range_end'];
$counts = $listing['counts'] ?? ['total' => $totalMatching, 'available' => 0, 'unavailable' => 0];
$catalogCategories = $catalogCategories ?? [];
$initialCatalog = $initialCatalog ?? ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'range_start' => 0, 'range_end' => 0];

$buildPageUrl = static function (array $overrides = []) use ($isSuper, $unitId, $q, $catFilter, $availFilter, $currentPage): string {
    $params = array_merge([
        'unit_id' => !empty($isSuper) ? (int)$unitId : null,
        'q' => $q !== '' ? $q : null,
        'category' => $catFilter !== '' ? $catFilter : null,
        'availability' => $availFilter !== '' ? $availFilter : null,
        'page' => $currentPage > 1 ? $currentPage : null,
    ], $overrides);
    $params = array_filter($params, static fn($v) => $v !== null && $v !== '');
    if (isset($params['page']) && (int)$params['page'] <= 1) {
        unset($params['page']);
    }
    return '/manager/products' . ($params ? '?' . http_build_query($params) : '');
};

$catalogEndpoint = !empty($isSuper)
    ? '/manager/units/' . (int)$unitId . '/products/catalog'
    : '/manager/products/catalog';
$addEndpoint = !empty($isSuper)
    ? '/manager/units/' . (int)$unitId . '/products'
    : '/manager/products';
$csrfToken = \App\Core\CSRF::token();
?>

<style>
.bm-products-bar {
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
  align-items: flex-end;
}
.bm-products-bar .field {
  margin: 0;
}
.bm-products-search {
  flex: 1 1 240px;
  min-width: 200px;
}
.bm-products-select {
  flex: 0 1 180px;
  min-width: 150px;
}
.bm-products-table {
  width: 100%;
  border-collapse: collapse;
  table-layout: fixed;
}
.bm-products-table th,
.bm-products-table td {
  padding: 0.7rem 0.75rem;
  vertical-align: middle;
}
.bm-prod-row {
  cursor: pointer;
  transition: background-color 140ms ease;
}
.bm-prod-row:hover,
.bm-prod-row:focus-visible {
  background: var(--bg-subtle, rgba(13, 110, 87, 0.04));
  outline: none;
}
.bm-prod-cell {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  min-width: 0;
}
.bm-prod-thumb {
  width: 44px;
  height: 44px;
  border-radius: 8px;
  background: var(--bg-subtle, #f3f4f6);
  border: 1px solid var(--border, #e5e7eb);
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: hidden;
  flex-shrink: 0;
  font-size: 1.1rem;
  color: var(--muted, #6b7280);
}
.bm-prod-thumb img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.bm-prod-meta {
  min-width: 0;
  flex: 1;
}
.bm-prod-name {
  display: block;
  font-weight: 600;
  line-height: 1.3;
  color: var(--ink, #111827);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.bm-prod-desc {
  display: block;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  font-size: 0.82rem;
  color: var(--muted, #6b7280);
  margin-top: 0.1rem;
}
.bm-prod-action-cell {
  text-align: right;
  white-space: nowrap;
}
.bm-detail-hero {
  display: flex;
  gap: 1.1rem;
  align-items: flex-start;
  margin-bottom: 1rem;
}
.bm-detail-thumb {
  width: 84px;
  height: 84px;
  border-radius: 10px;
  background: var(--bg-subtle, #f3f4f6);
  border: 1px solid var(--border, #e5e7eb);
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: hidden;
  flex-shrink: 0;
  font-size: 2rem;
}
.bm-detail-thumb img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.bm-detail-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.65rem 1rem;
  background: var(--bg-subtle, #f9fafb);
  padding: 0.85rem 1rem;
  border-radius: 8px;
  margin-bottom: 1rem;
}
.bm-detail-item-label {
  display: block;
  font-size: 0.75rem;
  color: var(--muted, #6b7280);
  margin-bottom: 0.15rem;
}
.bm-catalog-list {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  max-height: 52vh;
  overflow-y: auto;
  padding-right: 0.15rem;
}
.bm-catalog-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.85rem;
  padding: 0.65rem 0.75rem;
  border: 1px solid var(--border, #e5e7eb);
  border-radius: 10px;
  background: var(--surface, #fff);
}
.bm-catalog-row-main {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  min-width: 0;
  flex: 1;
}
.bm-catalog-row-sub {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem 0.65rem;
  align-items: center;
  font-size: 0.8rem;
  color: var(--muted, #6b7280);
  margin-top: 0.15rem;
}
.bm-catalog-row-act {
  flex-shrink: 0;
  display: flex;
  align-items: center;
  gap: 0.5rem;
}
@media (max-width: 720px) {
  .bm-prod-desc {
    max-width: 190px;
  }
  .bm-catalog-row {
    flex-direction: column;
    align-items: stretch;
  }
  .bm-catalog-row-act {
    justify-content: flex-end;
  }
}
</style>

<div class="page-head">
  <div>
    <p class="eyebrow"><?= e($unitName) ?> · Digital Store</p>
    <h1>Products</h1>
  </div>
  <div class="row" style="gap: 0.5rem; align-items: center;">
    <button type="button" class="btn primary" data-modal-open="add-product-modal" id="open-add-product-btn">
      + Add Product
    </button>
  </div>
</div>

<!-- Search & Filter Bar -->
<section class="card" style="margin-bottom: 1.25rem; padding: 1rem 1.25rem;">
  <form method="get" action="/manager/products" class="bm-products-bar" id="products-filter-form">
    <?php if (!empty($isSuper)): ?>
      <input type="hidden" name="unit_id" value="<?= (int)$unitId ?>">
    <?php endif; ?>

    <div class="field bm-products-search">
      <label for="prod-search" class="caption" style="display: block; margin-bottom: 0.25rem;">Search Name or SKU</label>
      <div class="search-input-wrap">
        <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <circle cx="11" cy="11" r="8"></circle>
          <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
        </svg>
        <input id="prod-search" type="search" name="q" value="<?= e($q) ?>" placeholder="Search by product name or SKU..." class="search-input">
      </div>
    </div>

    <div class="field bm-products-select">
      <label for="prod-cat" class="caption" style="display: block; margin-bottom: 0.25rem;">Category</label>
      <select id="prod-cat" name="category" style="width: 100%;" onchange="this.form.submit()">
        <option value="">All Categories</option>
        <?php foreach ($categories as $cat): ?>
          <option value="<?= e($cat) ?>" <?= $catFilter === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="field bm-products-select">
      <label for="prod-avail" class="caption" style="display: block; margin-bottom: 0.25rem;">Availability</label>
      <select id="prod-avail" name="availability" style="width: 100%;" onchange="this.form.submit()">
        <option value="">All (<?= (int)$counts['total'] ?>)</option>
        <option value="available" <?= $availFilter === 'available' ? 'selected' : '' ?>>Available (<?= (int)$counts['available'] ?>)</option>
        <option value="unavailable" <?= $availFilter === 'unavailable' ? 'selected' : '' ?>>Unavailable (<?= (int)$counts['unavailable'] ?>)</option>
      </select>
    </div>

    <div class="row" style="gap: 0.45rem; align-items: center;">
      <button type="submit" class="btn secondary">Search</button>
      <?php if ($q !== '' || $catFilter !== '' || $availFilter !== ''): ?>
        <a href="<?= e($buildPageUrl(['q' => null, 'category' => null, 'availability' => null, 'page' => null])) ?>" class="btn ghost">Reset</a>
      <?php endif; ?>
    </div>
  </form>
</section>

<!-- Store Products Catalog Card -->
<section class="card" id="bm-products-card">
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

    <?php if ($totalPages > 1): ?>
      <nav class="pagination-centered" id="bm-products-pagination" aria-label="Products pagination" style="margin-top: 1.25rem;"
           data-current-page="<?= $currentPage ?>"
           data-total-pages="<?= $totalPages ?>">
        <button type="button"
                class="btn ghost btn-sm pagination-prev"
                data-store-page-action="prev"
                <?= $currentPage <= 1 ? 'disabled aria-disabled="true"' : '' ?>>&larr; Previous</button>

        <span class="pagination-sep">&middot;</span>
        <span class="pagination-status" id="bm-products-page-status">Page <?= $currentPage ?> of <?= $totalPages ?></span>
        <span class="pagination-sep">&middot;</span>

        <button type="button"
                class="btn ghost btn-sm pagination-next"
                data-store-page-action="next"
                <?= $currentPage >= $totalPages ? 'disabled aria-disabled="true"' : '' ?>>Next &rarr;</button>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
</section>

<!-- Product Full Details Modal -->
<dialog class="modal" id="product-detail-modal" aria-labelledby="pd-modal-title">
  <div class="modal-head">
    <h3 id="pd-modal-title">Product Details</h3>
    <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close">&times;</button>
  </div>
  <div class="modal-body">
    <div class="bm-detail-hero">
      <div class="bm-detail-thumb" id="pd-thumb"></div>
      <div style="min-width: 0; flex: 1;">
        <h4 id="pd-name" style="margin: 0 0 0.35rem 0; font-size: 1.1rem;"></h4>
        <div class="row" style="gap: 0.45rem; align-items: center; flex-wrap: wrap;">
          <span class="status" id="pd-status"></span>
          <strong class="tabular" id="pd-price" style="font-size: 1.05rem;"></strong>
        </div>
      </div>
    </div>
    <div class="bm-detail-grid">
      <div>
        <span class="bm-detail-item-label">SKU / Code</span>
        <code id="pd-sku"></code>
      </div>
      <div>
        <span class="bm-detail-item-label">Category</span>
        <span class="meta-label" id="pd-category"></span>
      </div>
    </div>
    <div>
      <span class="bm-detail-item-label">Description</span>
      <p id="pd-description" style="margin: 0; line-height: 1.5; white-space: pre-line;"></p>
    </div>
  </div>
  <div class="modal-foot" style="display: flex; justify-content: flex-end;">
    <button type="button" class="btn ghost btn-sm" data-modal-close>Close</button>
  </div>
</dialog>

<!-- Add Product from Shared Global Catalog Modal -->
<dialog class="modal modal-wide" id="add-product-modal" aria-labelledby="add-prod-title">
  <div class="modal-head">
    <h3 id="add-prod-title">Add Product from Shared Catalog</h3>
    <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close">&times;</button>
  </div>
  <div class="modal-body">
    <div id="catalog-feedback" style="display: none; margin-bottom: 0.75rem; padding: 0.6rem 0.85rem; border-radius: 8px; font-size: 0.875rem;"></div>

    <div class="bm-products-bar" style="margin-bottom: 0.85rem;">
      <div class="field bm-products-search">
        <label for="catalog-search" class="caption" style="display: block; margin-bottom: 0.25rem;">Search Global Catalog</label>
        <input id="catalog-search" type="search" placeholder="Search by product name or SKU...">
      </div>
      <div class="field bm-products-select">
        <label for="catalog-category" class="caption" style="display: block; margin-bottom: 0.25rem;">Category</label>
        <select id="catalog-category" style="width: 100%;">
          <option value="">All Categories</option>
          <?php foreach ($catalogCategories as $cat): ?>
            <option value="<?= e($cat) ?>"><?= e($cat) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>

    <div class="row" style="justify-content: space-between; align-items: center; margin-bottom: 0.5rem;">
      <span class="caption tabular" id="catalog-range-label">
        <?php if ((int)$initialCatalog['total'] > 0): ?>
          Showing <?= (int)$initialCatalog['range_start'] ?>&ndash;<?= (int)$initialCatalog['range_end'] ?> of <?= (int)$initialCatalog['total'] ?> catalog products
        <?php else: ?>
          0 catalog products
        <?php endif; ?>
      </span>
      <span class="caption" id="catalog-page-label">
        Page <?= (int)$initialCatalog['page'] ?> of <?= max(1, (int)$initialCatalog['pages']) ?>
      </span>
    </div>

    <div class="bm-catalog-list" id="catalog-results" aria-live="polite">
      <?php if (empty($initialCatalog['rows'])): ?>
        <div class="empty">No products found in the shared global catalog.</div>
      <?php else: ?>
        <?php foreach ($initialCatalog['rows'] as $cp): ?>
          <div class="bm-catalog-row" data-product-id="<?= (int)$cp['product_id'] ?>">
            <div class="bm-catalog-row-main">
              <div class="bm-prod-thumb">
                <?php if (!empty($cp['image_url'])): ?>
                  <img src="<?= e($cp['image_url']) ?>" alt="<?= e($cp['product_name']) ?>" loading="lazy">
                <?php else: ?>
                  <span aria-hidden="true">&#128230;</span>
                <?php endif; ?>
              </div>
              <div class="bm-prod-meta">
                <span class="bm-prod-name"><?= e($cp['product_name']) ?></span>
                <div class="bm-catalog-row-sub">
                  <code><?= e($cp['sku'] ?: '—') ?></code>
                  <span><?= e($cp['product_category'] ?: 'Uncategorized') ?></span>
                  <strong class="tabular"><?= peso((float)$cp['reference_price']) ?></strong>
                </div>
              </div>
            </div>
            <div class="bm-catalog-row-act">
              <?php if (!empty($cp['is_added'])): ?>
                <span class="status ok">Already in Store</span>
              <?php else: ?>
                <form method="post" action="<?= e($addEndpoint) ?>" class="catalog-add-form" style="display: inline;">
                  <?= \App\Core\CSRF::field() ?>
                  <input type="hidden" name="product_id" value="<?= (int)$cp['product_id'] ?>">
                  <input type="hidden" name="return_q" value="<?= e($q) ?>">
                  <input type="hidden" name="return_category" value="<?= e($catFilter) ?>">
                  <input type="hidden" name="return_availability" value="<?= e($availFilter) ?>">
                  <input type="hidden" name="return_page" value="<?= $currentPage ?>">
                  <button type="submit" class="btn secondary btn-sm">Add to Store</button>
                </form>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

    <nav class="pagination-centered" id="catalog-pagination" aria-label="Global catalog pagination" style="margin-top: 0.9rem;">
      <button type="button" class="btn ghost btn-sm" id="catalog-prev" <?= (int)$initialCatalog['page'] <= 1 ? 'disabled aria-disabled="true"' : '' ?>>&larr; Previous</button>
      <span class="pagination-sep">&middot;</span>
      <span class="pagination-status" id="catalog-page-status">Page <?= (int)$initialCatalog['page'] ?> of <?= max(1, (int)$initialCatalog['pages']) ?></span>
      <span class="pagination-sep">&middot;</span>
      <button type="button" class="btn ghost btn-sm" id="catalog-next" <?= (int)$initialCatalog['page'] >= max(1, (int)$initialCatalog['pages']) ? 'disabled aria-disabled="true"' : '' ?>>Next &rarr;</button>
    </nav>
  </div>
  <div class="modal-foot" style="display: flex; justify-content: flex-end; gap: 0.5rem;">
    <button type="button" class="btn ghost" data-modal-close id="catalog-done-btn">Close</button>
  </div>
</dialog>

<script>
(function () {
  const modal = document.getElementById('add-product-modal');
  const searchInput = document.getElementById('catalog-search');
  const catSelect = document.getElementById('catalog-category');
  const listEl = document.getElementById('catalog-results');
  const rangeEl = document.getElementById('catalog-range-label');
  const pageLabelEl = document.getElementById('catalog-page-label');
  const pageStatusEl = document.getElementById('catalog-page-status');
  const prevBtn = document.getElementById('catalog-prev');
  const nextBtn = document.getElementById('catalog-next');
  const feedbackEl = document.getElementById('catalog-feedback');
  if (!modal || !listEl) return;

  const catalogEndpoint = <?= json_encode($catalogEndpoint) ?>;
  const addEndpoint = <?= json_encode($addEndpoint) ?>;
  const csrfToken = <?= json_encode($csrfToken) ?>;

  let catPage = <?= (int)$initialCatalog['page'] ?>;
  let catPages = <?= max(1, (int)$initialCatalog['pages']) ?>;
  let addedAny = false;
  let debounceTimer = null;

  function showFeedback(message, isOk) {
    if (!feedbackEl) return;
    feedbackEl.textContent = message;
    feedbackEl.style.display = 'block';
    feedbackEl.style.background = isOk ? 'var(--ok-bg, #ecfdf5)' : 'var(--err-bg, #fef2f2)';
    feedbackEl.style.color = isOk ? 'var(--ok, #065f46)' : 'var(--err, #991b1b)';
    feedbackEl.style.border = '1px solid ' + (isOk ? 'var(--ok-border, #a7f3d0)' : 'var(--err-border, #fecaca)');
  }

  function renderCatalog(rows) {
    listEl.textContent = '';
    if (!rows.length) {
      const empty = document.createElement('div');
      empty.className = 'empty';
      empty.textContent = 'No shared catalog products match your search.';
      listEl.appendChild(empty);
      return;
    }
    rows.forEach(function (item) {
      const row = document.createElement('div');
      row.className = 'bm-catalog-row';
      row.dataset.productId = String(item.product_id);

      const main = document.createElement('div');
      main.className = 'bm-catalog-row-main';

      const thumb = document.createElement('div');
      thumb.className = 'bm-prod-thumb';
      if (item.image_url) {
        const img = document.createElement('img');
        img.src = item.image_url;
        img.alt = item.product_name || '';
        img.loading = 'lazy';
        thumb.appendChild(img);
      } else {
        const icon = document.createElement('span');
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = '\uD83D\uDCE6';
        thumb.appendChild(icon);
      }
      main.appendChild(thumb);

      const meta = document.createElement('div');
      meta.className = 'bm-prod-meta';

      const name = document.createElement('span');
      name.className = 'bm-prod-name';
      name.textContent = item.product_name || '';
      meta.appendChild(name);

      const sub = document.createElement('div');
      sub.className = 'bm-catalog-row-sub';

      const sku = document.createElement('code');
      sku.textContent = item.sku || '—';
      sub.appendChild(sku);

      const cat = document.createElement('span');
      cat.textContent = item.product_category || 'Uncategorized';
      sub.appendChild(cat);

      const price = document.createElement('strong');
      price.className = 'tabular';
      price.textContent = item.reference_price_formatted || '';
      sub.appendChild(price);

      meta.appendChild(sub);
      main.appendChild(meta);
      row.appendChild(main);

      const act = document.createElement('div');
      act.className = 'bm-catalog-row-act';

      if (item.is_added) {
        const badge = document.createElement('span');
        badge.className = 'status ok';
        badge.textContent = 'Already in Store';
        act.appendChild(badge);
      } else {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn secondary btn-sm';
        btn.textContent = 'Add to Store';
        btn.addEventListener('click', function () {
          addCatalogProduct(item.product_id, btn, act);
        });
        act.appendChild(btn);
      }

      row.appendChild(act);
      listEl.appendChild(row);
    });
  }

  async function addCatalogProduct(productId, btn, actContainer) {
    btn.disabled = true;
    btn.textContent = 'Adding...';
    try {
      const fd = new FormData();
      fd.append('_csrf', csrfToken);
      fd.append('product_id', String(productId));

      const res = await fetch(addEndpoint, {
        method: 'POST',
        body: fd,
        headers: {
          'X-Requested-With': 'XMLHttpRequest',
          'Accept': 'application/json'
        },
        credentials: 'same-origin'
      });
      const data = await res.json();
      if (data && data.ok) {
        addedAny = true;
        actContainer.textContent = '';
        const badge = document.createElement('span');
        badge.className = 'status ok';
        badge.textContent = 'Added (Unavailable)';
        actContainer.appendChild(badge);
        showFeedback(data.message || 'Product added to store catalog.', true);
      } else {
        btn.disabled = false;
        btn.textContent = 'Add to Store';
        showFeedback((data && data.message) || 'Could not add product.', false);
      }
    } catch (e) {
      btn.disabled = false;
      btn.textContent = 'Add to Store';
      showFeedback('Network error while adding product. Please try again.', false);
    }
  }

  function syncCatalogNav(page, pages, total, start, end) {
    catPage = page;
    catPages = Math.max(1, pages);
    const pText = 'Page ' + catPage + ' of ' + catPages;
    if (pageLabelEl) pageLabelEl.textContent = pText;
    if (pageStatusEl) pageStatusEl.textContent = pText;
    if (rangeEl) {
      rangeEl.textContent = total > 0
        ? ('Showing ' + start + '–' + end + ' of ' + total + ' catalog products')
        : '0 catalog products';
    }
    if (prevBtn) {
      prevBtn.disabled = catPage <= 1;
      prevBtn.setAttribute('aria-disabled', catPage <= 1 ? 'true' : 'false');
    }
    if (nextBtn) {
      nextBtn.disabled = catPage >= catPages;
      nextBtn.setAttribute('aria-disabled', catPage >= catPages ? 'true' : 'false');
    }
  }

  async function fetchCatalog(targetPage) {
    const url = new URL(catalogEndpoint, window.location.origin);
    const qVal = (searchInput ? searchInput.value : '').trim();
    const cVal = catSelect ? catSelect.value : '';
    if (qVal !== '') url.searchParams.set('q', qVal);
    if (cVal !== '') url.searchParams.set('category', cVal);
    if (targetPage > 1) url.searchParams.set('page', String(targetPage));

    listEl.style.opacity = '0.55';
    try {
      const res = await fetch(url.toString(), {
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
        credentials: 'same-origin'
      });
      if (!res.ok) throw new Error('HTTP ' + res.status);
      const data = await res.json();
      if (!data || !data.ok) throw new Error('Invalid catalog payload');
      renderCatalog(data.rows || []);
      syncCatalogNav(data.page, data.pages, data.total, data.range_start, data.range_end);
    } catch (e) {
      showFeedback('Unable to load global catalog products right now.', false);
    } finally {
      listEl.style.opacity = '';
    }
  }

  // Wire initial SSR buttons to AJAX add as well
  listEl.querySelectorAll('.catalog-add-form').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      const pid = parseInt((form.querySelector('input[name="product_id"]') || {}).value || '0', 10);
      const btn = form.querySelector('button[type="submit"]');
      const act = form.parentElement;
      if (pid > 0 && btn && act) {
        addCatalogProduct(pid, btn, act);
      }
    });
  });

  if (searchInput) {
    searchInput.addEventListener('input', function () {
      clearTimeout(debounceTimer);
      debounceTimer = setTimeout(function () { fetchCatalog(1); }, 220);
    });
  }
  if (catSelect) {
    catSelect.addEventListener('change', function () { fetchCatalog(1); });
  }
  if (prevBtn) {
    prevBtn.addEventListener('click', function () {
      if (catPage > 1) fetchCatalog(catPage - 1);
    });
  }
  if (nextBtn) {
    nextBtn.addEventListener('click', function () {
      if (catPage < catPages) fetchCatalog(catPage + 1);
    });
  }

  // ---- Direct JSON Pagination for Store Catalog (Zero Page Reload) ----
  const storeCard = document.getElementById('bm-products-card');
  const storeTbody = document.getElementById('bm-products-tbody');
  const storeNav = document.getElementById('bm-products-pagination');
  const storeRangeEl = document.getElementById('bm-products-range');
  const storeStatusEl = document.getElementById('bm-products-page-status');
  const storePrevBtn = storeNav ? storeNav.querySelector('[data-store-page-action="prev"]') : null;
  const storeNextBtn = storeNav ? storeNav.querySelector('[data-store-page-action="next"]') : null;

  let storePage = storeNav ? parseInt(storeNav.dataset.currentPage || '1', 10) : 1;
  let storePages = storeNav ? parseInt(storeNav.dataset.totalPages || '1', 10) : 1;
  let storeLoading = false;

  function buildStorePageUrl(targetPage, asJson) {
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

  function renderStoreRows(rows) {
    if (!storeTbody) return;
    storeTbody.textContent = '';
    rows.forEach(function (p) {
      const isAvail = p.product_status === 'active';
      const tr = document.createElement('tr');
      tr.className = 'bm-prod-row';
      tr.tabIndex = 0;
      tr.setAttribute('role', 'button');
      tr.setAttribute('aria-label', 'View details for ' + (p.product_name || ''));
      tr.dataset.name = p.product_name || '';
      tr.dataset.sku = p.sku || '—';
      tr.dataset.category = p.product_category || 'Uncategorized';
      tr.dataset.price = p.selling_price_formatted || '';
      tr.dataset.status = isAvail ? 'active' : 'inactive';
      tr.dataset.description = p.description || 'No description provided.';
      tr.dataset.image = p.image_url || '';

      // Col 1: Product
      const tdProd = document.createElement('td');
      const cell = document.createElement('div');
      cell.className = 'bm-prod-cell';

      const thumb = document.createElement('div');
      thumb.className = 'bm-prod-thumb';
      if (p.image_url) {
        const img = document.createElement('img');
        img.src = p.image_url;
        img.alt = p.product_name || '';
        img.loading = 'lazy';
        thumb.appendChild(img);
      } else {
        const icon = document.createElement('span');
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = '\uD83D\uDCE6';
        thumb.appendChild(icon);
      }
      cell.appendChild(thumb);

      const meta = document.createElement('div');
      meta.className = 'bm-prod-meta';
      const nameEl = document.createElement('span');
      nameEl.className = 'bm-prod-name';
      nameEl.textContent = p.product_name || '';
      meta.appendChild(nameEl);
      if (p.description) {
        const descEl = document.createElement('span');
        descEl.className = 'bm-prod-desc';
        descEl.textContent = p.description;
        meta.appendChild(descEl);
      }
      cell.appendChild(meta);
      tdProd.appendChild(cell);
      tr.appendChild(tdProd);

      // Col 2: Price
      const tdPrice = document.createElement('td');
      tdPrice.className = 'tabular';
      const strongPrice = document.createElement('strong');
      strongPrice.textContent = p.selling_price_formatted || '';
      tdPrice.appendChild(strongPrice);
      tr.appendChild(tdPrice);

      // Col 3: Availability
      const tdAvail = document.createElement('td');
      const pill = document.createElement('span');
      pill.className = 'status ' + (isAvail ? 'ok' : 'err');
      pill.setAttribute('data-status-pill', '');
      pill.textContent = isAvail ? 'Available' : 'Unavailable';
      tdAvail.appendChild(pill);
      tr.appendChild(tdAvail);

      // Col 4: Action
      const tdAct = document.createElement('td');
      tdAct.className = 'bm-prod-action-cell';
      const form = document.createElement('form');
      form.method = 'post';
      form.action = p.toggle_action || '';
      form.className = 'availability-toggle-form';
      form.style.display = 'inline';

      const csrfIn = document.createElement('input');
      csrfIn.type = 'hidden';
      csrfIn.name = '_csrf';
      csrfIn.value = csrfToken;
      form.appendChild(csrfIn);

      const availIn = document.createElement('input');
      availIn.type = 'hidden';
      availIn.name = 'availability';
      availIn.value = isAvail ? 'unavailable' : 'available';
      form.appendChild(availIn);

      const btn = document.createElement('button');
      btn.type = 'submit';
      btn.className = 'btn ' + (isAvail ? 'ghost' : 'secondary') + ' btn-sm';
      btn.setAttribute('data-toggle-btn', '');
      btn.textContent = isAvail ? 'Mark Unavailable' : 'Mark Available';
      form.appendChild(btn);

      tdAct.appendChild(form);
      tr.appendChild(tdAct);

      storeTbody.appendChild(tr);
    });
  }

  function syncStoreNav(page, pages, total, start, end) {
    storePage = page;
    storePages = Math.max(1, pages);
    if (storeNav) {
      storeNav.dataset.currentPage = String(storePage);
      storeNav.dataset.totalPages = String(storePages);
    }
    if (storeStatusEl) {
      storeStatusEl.textContent = 'Page ' + storePage + ' of ' + storePages;
    }
    if (storeRangeEl && typeof total === 'number') {
      storeRangeEl.textContent = total > 0
        ? ('Showing ' + start + '–' + end + ' of ' + total + ' ' + (total === 1 ? 'product' : 'products'))
        : '0 products';
    }
    if (storePrevBtn) {
      const disPrev = storePage <= 1;
      storePrevBtn.disabled = disPrev;
      storePrevBtn.setAttribute('aria-disabled', disPrev ? 'true' : 'false');
    }
    if (storeNextBtn) {
      const disNext = storePage >= storePages;
      storeNextBtn.disabled = disNext;
      storeNextBtn.setAttribute('aria-disabled', disNext ? 'true' : 'false');
    }
  }

  async function loadStorePage(targetPage, pushHistory) {
    if (storeLoading || !storeTbody || targetPage < 1 || targetPage > storePages) return;
    storeLoading = true;
    if (storeCard) storeCard.setAttribute('aria-busy', 'true');
    storeTbody.style.opacity = '0.55';
    if (storePrevBtn) storePrevBtn.disabled = true;
    if (storeNextBtn) storeNextBtn.disabled = true;

    try {
      const res = await fetch(buildStorePageUrl(targetPage, true), {
        headers: {
          'X-Requested-With': 'XMLHttpRequest',
          'Accept': 'application/json'
        },
        credentials: 'same-origin'
      });
      if (!res.ok) throw new Error('HTTP ' + res.status);
      const data = await res.json();
      if (!data || !data.ok || !Array.isArray(data.rows)) {
        throw new Error('Invalid products response');
      }
      renderStoreRows(data.rows);
      syncStoreNav(data.page, data.pages, data.total, data.range_start, data.range_end);
      if (data.counts) {
        syncFilterCounts(data.counts);
      }
      if (pushHistory && window.history && typeof window.history.pushState === 'function') {
        window.history.pushState({ bmProductsPage: data.page }, '', buildStorePageUrl(data.page, false));
      }
    } catch (err) {
      window.location.href = buildStorePageUrl(targetPage, false);
    } finally {
      storeLoading = false;
      if (storeCard) storeCard.removeAttribute('aria-busy');
      storeTbody.style.opacity = '';
      syncStoreNav(storePage, storePages, null, 0, 0);
    }
  }

  if (storePrevBtn) {
    storePrevBtn.addEventListener('click', function () {
      if (storePage > 1) loadStorePage(storePage - 1, true);
    });
  }
  if (storeNextBtn) {
    storeNextBtn.addEventListener('click', function () {
      if (storePage < storePages) loadStorePage(storePage + 1, true);
    });
  }

  window.addEventListener('popstate', function () {
    if (!storeTbody) return;
    const params = new URLSearchParams(window.location.search);
    const p = parseInt(params.get('page') || '1', 10);
    const safePage = Number.isFinite(p) && p >= 1 ? p : 1;
    if (safePage !== storePage) {
      loadStorePage(safePage, false);
    }
  });

  // Refresh store table in-place when closing Add Product modal if at least one product was added
  modal.addEventListener('close', function () {
    if (addedAny) {
      addedAny = false;
      if (storeTbody) {
        loadStorePage(storePage, false);
      } else {
        window.location.reload();
      }
    }
  });

  // ---- Product Full Details Modal & In-Place AJAX Availability Toggle ----
  const detailModal = document.getElementById('product-detail-modal');
  const pdThumb = document.getElementById('pd-thumb');
  const pdName = document.getElementById('pd-name');
  const pdStatus = document.getElementById('pd-status');
  const pdPrice = document.getElementById('pd-price');
  const pdSku = document.getElementById('pd-sku');
  const pdCategory = document.getElementById('pd-category');
  const pdDescription = document.getElementById('pd-description');

  function openProductDetail(row) {
    if (!detailModal || !row) return;
    const isAvail = row.dataset.status === 'active';
    if (pdThumb) {
      pdThumb.textContent = '';
      if (row.dataset.image) {
        const img = document.createElement('img');
        img.src = row.dataset.image;
        img.alt = row.dataset.name || '';
        pdThumb.appendChild(img);
      } else {
        const icon = document.createElement('span');
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = '\uD83D\uDCE6';
        pdThumb.appendChild(icon);
      }
    }
    if (pdName) pdName.textContent = row.dataset.name || '';
    if (pdStatus) {
      pdStatus.className = 'status ' + (isAvail ? 'ok' : 'err');
      pdStatus.textContent = isAvail ? 'Available' : 'Unavailable';
    }
    if (pdPrice) pdPrice.textContent = row.dataset.price || '';
    if (pdSku) pdSku.textContent = row.dataset.sku || '—';
    if (pdCategory) pdCategory.textContent = row.dataset.category || 'Uncategorized';
    if (pdDescription) pdDescription.textContent = row.dataset.description || 'No description provided.';

    if (typeof detailModal.showModal === 'function') {
      detailModal.showModal();
    }
  }

  function showInlineToast(message, isOk) {
    const toast = document.getElementById('products-inline-toast');
    if (!toast) return;
    toast.textContent = message;
    toast.style.display = 'block';
    toast.style.background = isOk ? 'var(--ok-bg, #ecfdf5)' : 'var(--err-bg, #fef2f2)';
    toast.style.color = isOk ? 'var(--ok, #065f46)' : 'var(--err, #991b1b)';
    toast.style.border = '1px solid ' + (isOk ? 'var(--ok-border, #a7f3d0)' : 'var(--err-border, #fecaca)');
  }

  function syncFilterCounts(counts) {
    if (!counts) return;
    const sel = document.getElementById('prod-avail');
    if (!sel) return;
    const optAll = sel.querySelector('option[value=""]');
    const optAvail = sel.querySelector('option[value="available"]');
    const optUnavail = sel.querySelector('option[value="unavailable"]');
    if (optAll) optAll.textContent = 'All (' + counts.total + ')';
    if (optAvail) optAvail.textContent = 'Available (' + counts.available + ')';
    if (optUnavail) optUnavail.textContent = 'Unavailable (' + counts.unavailable + ')';
  }

  document.addEventListener('click', function (e) {
    const row = e.target.closest ? e.target.closest('tr.bm-prod-row') : null;
    if (!row) return;
    if (e.target.closest('form, button, a, input, select')) return;
    openProductDetail(row);
  });

  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Enter' && e.key !== ' ') return;
    const row = e.target.closest ? e.target.closest('tr.bm-prod-row') : null;
    if (!row || e.target.closest('form, button, a, input, select')) return;
    e.preventDefault();
    openProductDetail(row);
  });

  document.addEventListener('submit', async function (e) {
    const form = e.target.closest ? e.target.closest('form.availability-toggle-form') : null;
    if (!form) return;
    e.preventDefault();

    const row = form.closest('tr.bm-prod-row');
    const btn = form.querySelector('[data-toggle-btn]');
    const hiddenAvail = form.querySelector('input[name="availability"]');
    const pill = row ? row.querySelector('[data-status-pill]') : null;
    if (!btn || btn.disabled) return;

    const prevText = btn.textContent;
    btn.disabled = true;
    btn.textContent = 'Updating...';

    try {
      const res = await fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        headers: {
          'X-Requested-With': 'XMLHttpRequest',
          'Accept': 'application/json'
        },
        credentials: 'same-origin'
      });
      const data = await res.json();
      if (!res.ok || !data || !data.ok) {
        throw new Error((data && data.message) || 'Failed to update product availability.');
      }

      const nowAvail = data.product_status === 'active';
      if (row) row.dataset.status = nowAvail ? 'active' : 'inactive';
      if (pill) {
        pill.className = 'status ' + (nowAvail ? 'ok' : 'err');
        pill.textContent = nowAvail ? 'Available' : 'Unavailable';
      }
      if (hiddenAvail) {
        hiddenAvail.value = nowAvail ? 'unavailable' : 'available';
      }
      btn.className = 'btn ' + (nowAvail ? 'ghost' : 'secondary') + ' btn-sm';
      btn.textContent = nowAvail ? 'Mark Unavailable' : 'Mark Available';
      btn.disabled = false;

      if (data.counts) {
        syncFilterCounts(data.counts);
      }
      showInlineToast(data.message || 'Availability updated.', true);
    } catch (err) {
      btn.disabled = false;
      btn.textContent = prevText;
      showInlineToast(err.message || 'Could not update availability. Please try again.', false);
    }
  });
})();
</script>
