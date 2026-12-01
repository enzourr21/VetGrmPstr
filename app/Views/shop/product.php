<?php
$avail = (int)$p['available'];
$in = $avail > 0;
$maxQty = $in ? min(\App\Models\Cart::MAX_QTY, $avail) : 1;
$buId = (int)$unit['business_unit_id'];
$unitName = (string)$unit['business_unit_name'];
$imgUrl = \App\Controllers\ShopController::productImageUrl($p);
$desc = trim((string)($p['description'] ?? ''));
?>
<a class="breadcrumb-link" href="/shop/<?= $buId ?>"><span class="arrow-back" aria-hidden="true">&larr;</span> <?= e($unitName) ?> products</a>
<article class="card pd-page-card">
  <div class="pd-layout">
    <div class="pd-media">
      <img src="<?= e($imgUrl) ?>" alt="<?= e($p['product_name']) ?>">
    </div>
    <div class="pd-info">
      <div class="pd-meta-row">
        <span class="meta-label"><?= e($unitName) ?><?= !empty($p['product_category']) ? ' · ' . e($p['product_category']) : '' ?></span>
        <?php if ($in): ?>
          <span class="status <?= $avail <= 5 ? 'warn' : 'ok' ?> tabular"><?= $avail ?> available</span>
        <?php else: ?>
          <span class="status err">Out of stock</span>
        <?php endif; ?>
      </div>
      <h1 class="pd-page-title"><?= e($p['product_name']) ?></h1>
      <div class="pd-price price tabular"><?= money($p['selling_price']) ?></div>
      <p class="pd-description muted"><?= $desc !== '' ? e($desc) : 'Available at ' . e($unitName) . '.' ?></p>

      <form method="post" action="/cart/<?= $buId ?>/add" class="pd-form">
        <?= \App\Core\CSRF::field() ?>
        <input type="hidden" name="business_product_id" value="<?= (int)$p['business_product_id'] ?>">
        <div class="pd-purchase-row">
          <div class="pd-qty-group">
            <label for="quantity" class="sr">Quantity</label>
            <input id="quantity" class="qty pd-qty-input" type="number" name="quantity" value="1" min="1" max="<?= $maxQty ?>" <?= $in ? '' : 'disabled' ?>>
          </div>
          <button class="btn pd-submit-btn" type="submit" <?= $in ? '' : 'disabled' ?>>
            <?= $in ? 'Add to cart' : 'Out of stock' ?>
          </button>
        </div>
        <p class="caption pd-unit-note">Added to your <?= e($unitName) ?> cart.</p>
      </form>
    </div>
  </div>
</article>
