<div class="orders-page">
  <div class="page-header">
    <div>
      <h1>My orders</h1>
    </div>
    <a class="btn secondary btn-sm" href="/products">Browse shop</a>
  </div>

  <div id="customer-orders-results" data-async-region="customer-orders-results">
    <?php require APP_ROOT . '/app/Views/orders/_list_results.php'; ?>
  </div>
</div>

<dialog class="modal modal-detail-sheet" id="customer-detail-modal" aria-labelledby="customer-detail-modal-title">
  <div class="modal-head">
    <h3 id="customer-detail-modal-title" data-detail-modal-title-el>Details</h3>
    <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close details">&times;</button>
  </div>
  <div class="modal-body" data-detail-modal-body></div>
</dialog>
