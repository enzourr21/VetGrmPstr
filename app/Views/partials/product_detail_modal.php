<dialog class="modal modal-product-detail" id="product-detail-modal" aria-labelledby="pd-modal-title">
  <div class="modal-head">
    <h3 id="pd-modal-title" data-pd-title>Product details</h3>
    <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close product details">Close</button>
  </div>
  <div class="modal-body">
    <div class="pd-layout">
      <div class="pd-media">
        <img src="/assets/images/products/product-placeholder.svg" alt="" data-pd-image>
      </div>
      <div class="pd-info">
        <div class="pd-meta-row">
          <span class="meta-label" data-pd-unit></span>
          <span class="status ok tabular" data-pd-stock></span>
        </div>
        <div class="pd-price price tabular" data-pd-price></div>
        <p class="pd-description muted" data-pd-description></p>

        <div class="flash flash-error" data-pd-feedback role="alert" hidden></div>

        <form method="post" action="/cart/1/add" class="pd-form" data-pd-form>
          <?= \App\Core\CSRF::field() ?>
          <input type="hidden" name="business_product_id" value="" data-pd-bp-id>
          <input type="hidden" name="source" value="catalog" data-pd-source>
          <div class="pd-purchase-row">
            <div class="pd-qty-group">
              <label for="pd-qty-input" class="sr">Quantity</label>
              <button type="button" class="pd-qty-step" data-pd-step="-1" aria-label="Decrease quantity">&minus;</button>
              <input id="pd-qty-input" class="qty pd-qty-input" type="number" name="quantity" value="1" min="1" max="99" inputmode="numeric" data-pd-qty>
              <button type="button" class="pd-qty-step" data-pd-step="1" aria-label="Increase quantity">+</button>
            </div>
            <button type="submit" class="btn pd-submit-btn" data-pd-submit>
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <circle cx="9" cy="21" r="1"></circle>
                <circle cx="20" cy="21" r="1"></circle>
                <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"></path>
              </svg>
              <span data-pd-submit-label>Add to cart</span>
            </button>
          </div>
          <p class="caption pd-unit-note" data-pd-unit-note></p>
        </form>
      </div>
    </div>
  </div>
</dialog>
