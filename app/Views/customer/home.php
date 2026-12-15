<?php
/** @var array $home */
$metrics = is_array($home['metrics'] ?? null) ? $home['metrics'] : [];
$attentionItems = is_array($home['attention_items'] ?? null) ? $home['attention_items'] : [];
$openNowUnits = is_array($home['open_now_units'] ?? null) ? $home['open_now_units'] : [];
$pets = is_array($home['pets'] ?? null) ? $home['pets'] : [];
$recentActivity = is_array($home['recent_activity'] ?? null) ? $home['recent_activity'] : [];

$ordersCount = (int)($metrics['orders_count'] ?? 0);
$appointmentsCount = (int)($metrics['appointments_count'] ?? 0);
$activeAppointmentsCount = (int)($metrics['active_appointments_count'] ?? 0);
$petsCount = (int)($metrics['pets_count'] ?? 0);
$consultationsCount = (int)($metrics['consultations_count'] ?? 0);
$consultationsUrl = (string)($metrics['consultations_url'] ?? '/pets');
?>
<div class="chome-page">
  <?php
    $showRiderSec = !empty($showRiderApplicationSection);
    $isVerifiedCustHome = !empty($isVerifiedCustomer);
    $raHome = is_array($riderApplication ?? null) ? $riderApplication : null;
    $raHomeStatus = strtoupper(trim((string)($raHome['status'] ?? '')));
    $canApplyHome = $showRiderSec && $isVerifiedCustHome && !in_array($raHomeStatus, ['PENDING', 'APPROVED'], true);
  ?>
  <div class="page-header chome-header">
    <div>
      <h1>Home</h1>
    </div>
    <?php if ($showRiderSec && ($canApplyHome || $raHomeStatus === 'PENDING')): ?>
      <div class="row" data-delivery-app-home-slot>
        <?php if ($raHomeStatus === 'PENDING'): ?>
          <a href="/profile#rider-application" class="status warn" style="text-decoration:none;">Delivery Application: Pending</a>
        <?php elseif ($canApplyHome): ?>
          <button type="button"
                  class="btn secondary btn-sm"
                  data-modal-open="delivery-application-modal"
                  data-delivery-app-trigger>
            Apply as Delivery Personnel
          </button>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

  <!-- 1. Your Activity -->
  <section class="chome-section" aria-labelledby="chome-sec-activity">
    <div class="chome-section-head">
      <h2 id="chome-sec-activity">Your Activity</h2>
    </div>
    <div class="chome-metrics-grid">
      <a href="/orders" class="chome-metric-card">
        <span class="chome-metric-label">Orders</span>
        <strong class="chome-metric-value tabular"><?= $ordersCount ?></strong>
        <span class="chome-metric-sub">Total placed</span>
      </a>
      <a href="/appointments" class="chome-metric-card">
        <span class="chome-metric-label">Appointments</span>
        <strong class="chome-metric-value tabular"><?= $appointmentsCount ?></strong>
        <span class="chome-metric-sub"><?= $activeAppointmentsCount > 0 ? ($activeAppointmentsCount . ' active') : 'Vet &amp; grooming' ?></span>
      </a>
      <a href="/pets" class="chome-metric-card">
        <span class="chome-metric-label">Registered Pets</span>
        <strong class="chome-metric-value tabular"><?= $petsCount ?></strong>
        <span class="chome-metric-sub">Pet profiles</span>
      </a>
      <a href="<?= e($consultationsUrl) ?>" class="chome-metric-card">
        <span class="chome-metric-label">Consultations</span>
        <strong class="chome-metric-value tabular"><?= $consultationsCount ?></strong>
        <span class="chome-metric-sub">Veterinary records</span>
      </a>
    </div>
  </section>

  <!-- 2. Needs Your Attention -->
  <section class="chome-section" aria-labelledby="chome-sec-attention">
    <div class="chome-section-head">
      <h2 id="chome-sec-attention">Needs Your Attention</h2>
      <?php if (count($attentionItems) > 0): ?>
        <span class="chome-count-badge tabular"><?= count($attentionItems) ?></span>
      <?php endif; ?>
    </div>
    <?php if ($attentionItems === []): ?>
      <div class="card chome-empty-compact">
        <span class="chome-empty-icon is-ok" aria-hidden="true">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
            <polyline points="22 4 12 14.01 9 11.01"></polyline>
          </svg>
        </span>
        <div>
          <strong>You're all caught up</strong>
          <p class="muted" style="margin: 0.15rem 0 0;">No pending responses, active deliveries, or incomplete payments right now.</p>
        </div>
      </div>
    <?php else: ?>
      <div class="chome-attention-list">
        <?php foreach ($attentionItems as $item): ?>
          <a href="<?= e((string)$item['url']) ?>" class="card chome-attention-item">
            <div class="chome-attention-main">
              <div class="chome-attention-top">
                <span class="status <?= e((string)$item['badge_class']) ?>"><?= e((string)$item['badge_label']) ?></span>
                <?php if (!empty($item['meta'])): ?>
                  <span class="caption muted tabular"><?= e((string)$item['meta']) ?></span>
                <?php endif; ?>
              </div>
              <strong class="chome-attention-title"><?= e((string)$item['title']) ?></strong>
              <?php if (!empty($item['subtitle'])): ?>
                <p class="muted chome-attention-sub"><?= e((string)$item['subtitle']) ?></p>
              <?php endif; ?>
            </div>
            <span class="chome-row-cta"><?= e((string)($item['action_label'] ?? 'View')) ?> &rarr;</span>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <!-- 3. Open Now -->
  <section class="chome-section" aria-labelledby="chome-sec-open">
    <div class="chome-section-head">
      <h2 id="chome-sec-open">Open Now</h2>
    </div>
    <div class="chome-units-grid">
      <?php foreach ($openNowUnits as $unit):
        $isOpen = !empty($unit['is_open']);
      ?>
        <article class="card chome-unit-card">
          <div class="chome-unit-top">
            <h3 class="chome-unit-name"><?= e((string)$unit['name']) ?></h3>
            <span class="status <?= $isOpen ? 'ok' : 'err' ?>"><?= e((string)$unit['status_label']) ?></span>
          </div>
          <p class="chome-unit-hours tabular"><?= e((string)$unit['hours_label']) ?></p>
          <div class="chome-unit-footer">
            <a href="<?= e((string)$unit['cta_url']) ?>" class="btn secondary btn-sm"><?= e((string)$unit['cta_label']) ?></a>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  </section>

  <!-- 4. My Pets -->
  <section class="chome-section" aria-labelledby="chome-sec-pets">
    <div class="chome-section-head">
      <h2 id="chome-sec-pets">My Pets</h2>
      <a href="/pets" class="chome-section-link">Manage pets &rarr;</a>
    </div>
    <?php if ($pets === []): ?>
      <div class="card chome-empty-card">
        <p class="muted" style="margin: 0 0 0.85rem;">You haven't registered any pets yet. Add your pet to book veterinary or grooming visits.</p>
        <a href="/pets/new" class="btn btn-sm">Register a pet</a>
      </div>
    <?php else: ?>
      <div class="chome-pets-grid">
        <?php foreach ($pets as $pet):
          $petId = (int)$pet['pet_id'];
          $petImg = trim((string)($pet['image_url'] ?? ''));
          $species = trim((string)($pet['species'] ?? ''));
          $breed = trim((string)($pet['breed'] ?? ''));
          $petSub = $breed !== '' ? ($species . ' · ' . $breed) : $species;
        ?>
          <a href="/pets/<?= $petId ?>/consultations" class="card chome-pet-card">
            <div class="chome-pet-avatar <?= $petImg !== '' ? 'has-image' : '' ?>">
              <?php if ($petImg !== ''): ?>
                <img src="<?= e($petImg) ?>" alt="<?= e((string)$pet['pet_name']) ?>" loading="lazy">
              <?php else: ?>
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <circle cx="11" cy="4" r="2"></circle>
                  <circle cx="18" cy="8" r="2"></circle>
                  <circle cx="20" cy="16" r="2"></circle>
                  <path d="M9 10a5 5 0 0 1 5 5v3.5a3.5 3.5 0 0 1-6.84 1.045Q6.52 17.48 4.46 16.84A3.5 3.5 0 0 1 5.5 10Z"></path>
                </svg>
              <?php endif; ?>
            </div>
            <div class="chome-pet-info">
              <strong class="chome-pet-name"><?= e((string)$pet['pet_name']) ?></strong>
              <span class="caption muted"><?= e($petSub !== '' ? $petSub : 'Pet profile') ?></span>
            </div>
            <span class="chome-pet-arrow" aria-hidden="true">&rarr;</span>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <!-- 5. Recent Activity -->
  <section class="chome-section" aria-labelledby="chome-sec-recent">
    <div class="chome-section-head">
      <h2 id="chome-sec-recent">Recent Activity</h2>
    </div>
    <?php if ($recentActivity === []): ?>
      <div class="card chome-empty-card">
        <p class="muted" style="margin: 0;">No orders, appointments, or consultations recorded yet. Once you shop or book a visit, your activity will appear here.</p>
      </div>
    <?php else: ?>
      <div class="card chome-feed-card">
        <ul class="chome-feed-list">
          <?php foreach ($recentActivity as $act): ?>
            <li class="chome-feed-item">
              <a href="<?= e((string)$act['url']) ?>" class="chome-feed-link">
                <div class="chome-feed-main">
                  <div class="chome-feed-top">
                    <span class="chome-feed-type"><?= e((string)$act['type_label']) ?></span>
                    <strong class="chome-feed-title"><?= e((string)$act['title']) ?></strong>
                  </div>
                  <div class="chome-feed-sub muted">
                    <span><?= e((string)$act['subtitle']) ?></span>
                    <?php if (!empty($act['amount_label'])): ?>
                      <span class="tabular">· <strong><?= e((string)$act['amount_label']) ?></strong></span>
                    <?php endif; ?>
                  </div>
                </div>
                <div class="chome-feed-meta">
                  <span class="status <?= e((string)$act['status_class']) ?>"><?= e((string)$act['status_label']) ?></span>
                  <?php if (!empty($act['time_label'])): ?>
                    <span class="caption muted tabular"><?= e((string)$act['time_label']) ?></span>
                  <?php endif; ?>
                </div>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>
  </section>
</div>
<?php if (!empty($canApplyHome)): ?>
  <?php require dirname(__DIR__) . '/partials/_delivery_application_modal.php'; ?>
<?php endif; ?>
