<?php
$signedIn = (bool)\App\Core\Session::get('customer_id') || (bool)\App\Core\Session::get('user_id');
$unitImageMap = [
    \App\Models\Units::PET_STORE => '/assets/images/units/pet-store.jpg',
    \App\Models\Units::VET_CLINIC => '/assets/images/units/veterinary-clinic.jpg',
    \App\Models\Units::GROOMING => '/assets/images/units/grooming-services.jpg',
];
$unitImageById = [
    1 => '/assets/images/units/pet-store.jpg',
    2 => '/assets/images/units/veterinary-clinic.jpg',
    3 => '/assets/images/units/grooming-services.jpg',
];
?>
<div data-products-root data-signed-in="<?= $signedIn ? '1' : '0' ?>">
<div class="page-header">
  <div>
    <h1>Shop</h1>
  </div>
</div>

<div class="shop-search-bar" style="margin-bottom: 1.75rem;">
  <form
    class="hero-search-form home-secondary-search home-search-combobox"
    method="get"
    action="/search"
    role="search"
    data-home-search-combobox
    data-suggest-url="/search/suggestions"
    data-max-suggestions="3"
    style="margin: 0; max-width: 100%;"
  >
    <span class="hero-search-icon" aria-hidden="true">
      <svg class="home-search-svg-lens" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <circle cx="11" cy="11" r="8"></circle>
        <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
      </svg>
      <span class="home-search-spinner" aria-hidden="true"></span>
    </span>
    <input
      id="shop-catalog-search"
      class="hero-search-input"
      type="search"
      name="q"
      role="combobox"
      autocomplete="off"
      aria-autocomplete="list"
      aria-expanded="false"
      aria-haspopup="listbox"
      aria-controls="shop-catalog-suggestions"
      placeholder="Search products, veterinary services, or grooming treatments..."
      aria-label="Search products, veterinary services, or grooming treatments"
      data-home-suggest-input
    >
    <button class="hero-search-btn" type="submit">Search</button>
    <div
      id="shop-catalog-suggestions"
      class="home-suggest-panel"
      role="listbox"
      aria-label="Catalog and service suggestions"
      data-home-suggest-panel
      hidden
    ></div>
  </form>
</div>

<h2 style="margin-top: 0;">Browse by Business Unit</h2>
<div class="grid" style="margin-bottom: 2.25rem;">
<?php foreach ($units as $u):
  $buId = (int)$u['business_unit_id'];
  $unitName = (string)$u['business_unit_name'];
  $unitImg = $unitImageMap[$unitName] ?? ($unitImageById[$buId] ?? '/assets/images/units/pet-store.jpg');
  $unitHref = '/shop/' . $buId;
?>
  <article class="card overview-card unit-browse-card" data-unit-card="<?= $buId ?>" data-unit-href="<?= e($unitHref) ?>">
    <div>
      <div class="unit-card-media">
        <img src="<?= e($unitImg) ?>" alt="<?= e($unitName) ?>" loading="lazy">
      </div>
      <div class="unit-card-body">
        <h3 style="margin-bottom: 0;"><?= e($unitName) ?></h3>
      </div>
    </div>
    <div class="overview-card-footer unit-card-footer">
      <a class="action-link unit-card-browse-btn" href="<?= e($unitHref) ?>">
        Browse products <span class="arrow" aria-hidden="true">&rarr;</span>
      </a>
    </div>
  </article>
<?php endforeach; ?>
</div>

<dialog class="modal" id="guest-checkout-signin-modal" aria-labelledby="guest-checkout-signin-title">
  <div class="modal-head">
    <h3 id="guest-checkout-signin-title" data-signin-modal-title>Sign in required</h3>
    <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close">Close</button>
  </div>
  <div class="modal-body">
    <p class="muted" style="margin-bottom: 1.25rem;" data-signin-modal-message>
      Please sign in first to add items to your cart or proceed to checkout.
    </p>
    <div class="row" style="justify-content: flex-end; gap: 0.65rem;">
      <button type="button" class="btn secondary" data-modal-close data-continue-browsing>Continue Browsing</button>
      <a class="btn" href="/login" data-signin-proceed-link>Sign In</a>
    </div>
  </div>
</dialog>

<?php if (!empty($allProducts)):
  $page = max(1, (int)($page ?? 1));
  $totalPages = max(1, (int)($totalPages ?? 1));
  $totalProducts = max(count($allProducts), (int)($totalProducts ?? count($allProducts)));
  $perPage = max(1, (int)($perPage ?? 12));
  $startNum = (($page - 1) * $perPage) + 1;
  $endNum = min($totalProducts, $startNum + count($allProducts) - 1);
  $basePath = rtrim((string)parse_url($_SERVER['REQUEST_URI'] ?? '/products', PHP_URL_PATH), '/') ?: '/products';
  $pageHref = static fn(int $p): string => $basePath . '?page=' . $p . '#all-available-products';
?>
<section id="all-available-products" style="scroll-margin-top: 5.5rem;">
<div class="row" style="justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
  <h2 style="margin: 0;">All Available Products</h2>
  <span class="caption tabular">Showing <?= $startNum ?>&ndash;<?= $endNum ?> of <?= $totalProducts ?></span>
</div>
<div class="grid">
<?php foreach ($allProducts as $p):
  $avail = (int)$p['available'];
  $in = $avail > 0;
  $buId = (int)$p['business_unit_id'];
  $bpId = (int)$p['business_product_id'];
  $unitName = (string)$p['business_unit_name'];
  $imgUrl = \App\Controllers\ShopController::productImageUrl($p);
  $desc = trim((string)($p['description'] ?? ''));
?>
  <article class="card overview-card product-card"
           data-product-card
           data-bp-id="<?= $bpId ?>"
           data-unit-id="<?= $buId ?>"
           data-unit-name="<?= e($unitName) ?>"
           data-product-name="<?= e($p['product_name']) ?>"
           data-product-desc="<?= e($desc) ?>"
           data-product-price="<?= e(money($p['selling_price'])) ?>"
           data-product-image="<?= e($imgUrl) ?>"
           data-product-available="<?= $avail ?>"
           data-product-category="<?= e((string)($p['product_category'] ?? '')) ?>">
    <div class="product-card-media">
      <img src="<?= e($imgUrl) ?>" alt="<?= e($p['product_name']) ?>" loading="lazy">
    </div>
    <div class="product-card-body">
      <div class="product-card-meta">
        <span class="caption"><?= e($unitName) ?></span>
        <?php if (!$in): ?>
          <span class="status err">Out of stock</span>
        <?php elseif ($avail <= 5): ?>
          <span class="status warn tabular">Only <?= $avail ?> left</span>
        <?php else: ?>
          <span class="status ok tabular">In stock</span>
        <?php endif; ?>
      </div>
      <h3 class="product-card-title">
        <a href="/shop/<?= $buId ?>/product/<?= $bpId ?>" data-product-open><?= e($p['product_name']) ?></a>
      </h3>
    </div>
    <div class="overview-card-footer product-card-footer">
      <span class="price tabular"><?= money($p['selling_price']) ?></span>
      <button type="button" class="btn btn-sm unit-add-cart-btn" data-product-open <?= $in ? '' : 'aria-label="View ' . e($p['product_name']) . ' (out of stock)"' ?>>
        <?php if ($in): ?>
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="9" cy="21" r="1"></circle>
            <circle cx="20" cy="21" r="1"></circle>
            <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"></path>
          </svg>
          <span>Add to cart</span>
        <?php else: ?>
          <span>Out of stock</span>
        <?php endif; ?>
      </button>
    </div>
  </article>
<?php endforeach; ?>
</div>
<?php if ($totalPages > 1): ?>
  <nav class="pagination" aria-label="All Available Products pagination">
    <?php if ($page > 1): ?>
      <a class="page-link" href="<?= e($pageHref($page - 1)) ?>" rel="prev">&larr; Previous</a>
    <?php else: ?>
      <span class="page-link" aria-disabled="true">&larr; Previous</span>
    <?php endif; ?>

    <?php for ($pNum = 1; $pNum <= $totalPages; $pNum++): ?>
      <?php if ($pNum === $page): ?>
        <span class="page-link is-active tabular" aria-current="page"><?= $pNum ?></span>
      <?php else: ?>
        <a class="page-link tabular" href="<?= e($pageHref($pNum)) ?>"><?= $pNum ?></a>
      <?php endif; ?>
    <?php endfor; ?>

    <?php if ($page < $totalPages): ?>
      <a class="page-link" href="<?= e($pageHref($page + 1)) ?>" rel="next">Next &rarr;</a>
    <?php else: ?>
      <span class="page-link" aria-disabled="true">Next &rarr;</span>
    <?php endif; ?>
  </nav>
<?php endif; ?>
</section>
<?php endif; ?>

<?php require APP_ROOT . '/app/Views/partials/product_detail_modal.php'; ?>
<div class="cart-toast" data-products-toast role="status" aria-live="polite" hidden></div>
</div>
