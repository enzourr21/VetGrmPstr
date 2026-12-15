<?php
declare(strict_types=1);

$s = is_array($session ?? null) ? $session : null;
$curState = (string)($state ?? 'failed');
$buId = $s !== null ? (int)$s['business_unit_id'] : \App\Models\Units::petStoreId();
$attemptId = $s !== null ? (int)$s['attempt_id'] : 0;
$walletCode = $s !== null ? strtolower((string)$s['payment_method']) : 'gcash';
$isMaya = ($walletCode === 'maya');
$brandName = $isMaya ? 'Maya' : 'GCash';
$methodLabel = $s !== null ? (string)$s['method_label'] : ($brandName . ' (Simulated)');
$resolvedOrderId = isset($orderId) && $orderId !== null
    ? (int)$orderId
    : ($s !== null && ($s['order_id'] ?? null) !== null ? (int)$s['order_id'] : null);
$resolvedAppointmentId = isset($appointmentId) && $appointmentId !== null
    ? (int)$appointmentId
    : ($s !== null && ($s['appointment_id'] ?? null) !== null ? (int)$s['appointment_id'] : null);
$entityLabel = (string)($entityLabel ?? ($resolvedAppointmentId !== null ? 'Appointment' : 'Order'));
$isAppointmentEntity = (strtolower($entityLabel) === 'appointment');
$resolvedEntityId = $isAppointmentEntity ? $resolvedAppointmentId : $resolvedOrderId;
$returnUrl = isset($customReturnUrl) && is_string($customReturnUrl) && $customReturnUrl !== ''
    ? $customReturnUrl
    : ($resolvedOrderId !== null ? "/orders/{$resolvedOrderId}" : "/shop/{$buId}?checkout=payment");
$cancelReturnUrl = isset($customCancelReturnUrl) && is_string($customCancelReturnUrl) && $customCancelReturnUrl !== ''
    ? $customCancelReturnUrl
    : "/shop/{$buId}?checkout=payment";
$completeActionUrl = isset($completeActionUrl) && is_string($completeActionUrl) && $completeActionUrl !== ''
    ? $completeActionUrl
    : ('/payments/simulate/' . rawurlencode((string)$token) . '/complete');
$cancelActionUrl = isset($cancelActionUrl) && is_string($cancelActionUrl) && $cancelActionUrl !== ''
    ? $cancelActionUrl
    : ('/payments/simulate/' . rawurlencode((string)$token) . '/cancel');
$amountFormatted = $s !== null ? money($s['amount']) : '';
$merchantName = $s !== null ? ('PawCariño · ' . (string)$s['business_unit_name']) : 'PawCariño · Pet Store';
$attemptRef = $s !== null ? (string)($s['attempt_reference'] ?? '') : '';
$providerPayId = $s !== null ? (string)($s['provider_payment_id'] ?? '') : '';
$qrSeed = $s !== null
    ? ('pawcarino-sim-qr|' . $brandName . '|' . $attemptId . '|' . $attemptRef . '|' . ($s['expires_at'] ?? ''))
    : 'pawcarino-sim-qr|fallback';

// Build a deterministic, authentic-looking 29x29 SVG QR matrix (never embeds raw session token)
$renderSimulatedQrSvg = static function (string $seed, string $moduleColor): string {
    $size = 29;
    $grid = array_fill(0, $size, array_fill(0, $size, 0));
    $reserved = array_fill(0, $size, array_fill(0, $size, false));

    $placeFinder = static function (int $r0, int $c0) use (&$grid, &$reserved, $size): void {
        for ($dr = -1; $dr <= 7; $dr++) {
            for ($dc = -1; $dc <= 7; $dc++) {
                $r = $r0 + $dr;
                $c = $c0 + $dc;
                if ($r < 0 || $r >= $size || $c < 0 || $c >= $size) {
                    continue;
                }
                $reserved[$r][$c] = true;
                if ($dr === -1 || $dr === 7 || $dc === -1 || $dc === 7) {
                    $grid[$r][$c] = 0;
                } elseif (
                    $dr === 0 || $dr === 6 || $dc === 0 || $dc === 6
                    || ($dr >= 2 && $dr <= 4 && $dc >= 2 && $dc <= 4)
                ) {
                    $grid[$r][$c] = 1;
                } else {
                    $grid[$r][$c] = 0;
                }
            }
        }
    };

    $placeFinder(0, 0);
    $placeFinder(0, $size - 7);
    $placeFinder($size - 7, 0);

    // 5x5 alignment pattern near bottom-right (center at 22, 22)
    for ($dr = -2; $dr <= 2; $dr++) {
        for ($dc = -2; $dc <= 2; $dc++) {
            $r = 22 + $dr;
            $c = 22 + $dc;
            $reserved[$r][$c] = true;
            $grid[$r][$c] = (abs($dr) === 2 || abs($dc) === 2 || ($dr === 0 && $dc === 0)) ? 1 : 0;
        }
    }

    // Timing patterns
    for ($i = 8; $i < $size - 8; $i++) {
        $reserved[6][$i] = true;
        $grid[6][$i] = ($i % 2 === 0) ? 1 : 0;
        $reserved[$i][6] = true;
        $grid[$i][6] = ($i % 2 === 0) ? 1 : 0;
    }

    // Deterministic data modules from SHA-256 chain of non-secret seed
    $bytes = '';
    for ($round = 0; $round < 6; $round++) {
        $bytes .= hash('sha256', $seed . '|' . $round, true);
    }
    $bitIdx = 0;
    for ($r = 0; $r < $size; $r++) {
        for ($c = 0; $c < $size; $c++) {
            if ($reserved[$r][$c]) {
                continue;
            }
            $byteVal = ord($bytes[($bitIdx >> 3) % strlen($bytes)]);
            $grid[$r][$c] = (($byteVal >> ($bitIdx & 7)) & 1);
            $bitIdx++;
        }
    }

    $quiet = 2;
    $vb = $size + ($quiet * 2);
    $rects = [];
    for ($r = 0; $r < $size; $r++) {
        for ($c = 0; $c < $size; $c++) {
            if ($grid[$r][$c] === 1) {
                $x = $c + $quiet;
                $y = $r + $quiet;
                $rects[] = "<rect x=\"{$x}\" y=\"{$y}\" width=\"1\" height=\"1\"/>";
            }
        }
    }

    $safeColor = htmlspecialchars($moduleColor, ENT_QUOTES, 'UTF-8');
    return '<svg class="gw-qr-svg" viewBox="0 0 ' . $vb . ' ' . $vb . '" width="224" height="224" role="img" aria-label="Simulated '
        . htmlspecialchars($brandName ?? 'Wallet', ENT_QUOTES, 'UTF-8')
        . ' payment QR code" shape-rendering="crispEdges">'
        . '<rect width="' . $vb . '" height="' . $vb . '" fill="#ffffff"/>'
        . '<g fill="' . $safeColor . '">' . implode('', $rects) . '</g>'
        . '</svg>';
};

$pageTitle = ($curState === 'completed' ? 'Payment Successful' : 'Pay with ' . $brandName) . ' | ' . $brandName . ' Checkout';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($pageTitle) ?></title>
<style>
  :root {
    --gw-page-bg: #eceff4;
    --gw-card-bg: #ffffff;
    --gw-border: #e2e8f0;
    --gw-text: #1b2a4a;
    --gw-muted: #5b6b82;
    --gw-success: #0d9458;
    --gw-success-soft: #e9f9f0;
    --gw-danger: #c62828;
    --gw-danger-soft: #fdecec;
    --gw-ease-out: cubic-bezier(0.23, 1, 0.32, 1);
    --gw-dur-fast: 160ms;
    --gw-dur-ui: 220ms;
    <?php if ($isMaya): ?>
    --gw-header-bg: #091b18;
    --gw-header-accent: #00d170;
    --gw-accent: #00b462;
    --gw-accent-hover: #009852;
    --gw-accent-soft: #e8faf1;
    --gw-accent-text: #066338;
    --gw-qr-color: #091b18;
    <?php else: ?>
    --gw-header-bg: #0057e7;
    --gw-header-accent: #ffffff;
    --gw-accent: #0057e7;
    --gw-accent-hover: #0045ba;
    --gw-accent-soft: #ebf3ff;
    --gw-accent-text: #0045ba;
    --gw-qr-color: #0b1220;
    <?php endif; ?>
  }

  *, *::before, *::after {
    box-sizing: border-box;
  }

  html, body {
    margin: 0;
    padding: 0;
    min-height: 100%;
    background: var(--gw-page-bg);
    color: var(--gw-text);
    font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
    line-height: 1.5;
    -webkit-font-smoothing: antialiased;
  }

  .gw-header {
    background: var(--gw-header-bg);
    height: 126px;
    padding: 20px 16px 0;
    display: flex;
    justify-content: center;
    align-items: flex-start;
    position: relative;
  }

  <?php if ($isMaya): ?>
  .gw-header::after {
    content: "";
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 3px;
    background: var(--gw-header-accent);
  }
  <?php endif; ?>

  .gw-brand {
    display: inline-flex;
    align-items: center;
    gap: 9px;
    color: #ffffff;
    text-decoration: none;
    user-select: none;
    margin-top: 2px;
  }

  .gw-brand-gcash-word {
    font-size: 1.45rem;
    font-weight: 700;
    letter-spacing: -0.025em;
    line-height: 1;
  }

  .gw-brand-maya-word {
    font-size: 1.7rem;
    font-weight: 800;
    letter-spacing: -0.04em;
    line-height: 1;
    text-transform: lowercase;
    color: #ffffff;
  }

  .gw-brand-maya-dot {
    display: inline-block;
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--gw-header-accent);
    margin-left: 2px;
    vertical-align: baseline;
  }

  .gw-main {
    max-width: 780px;
    margin: -60px auto 40px;
    padding: 0 16px;
    position: relative;
    z-index: 2;
  }

  .gw-card {
    background: var(--gw-card-bg);
    border-radius: 10px;
    box-shadow: 0 10px 30px rgba(15, 23, 42, 0.08), 0 1px 3px rgba(15, 23, 42, 0.05);
    padding: 36px 28px 32px;
    text-align: center;
    animation: gwCardIn var(--gw-dur-ui) var(--gw-ease-out) both;
  }

  @keyframes gwCardIn {
    from {
      opacity: 0;
      transform: translateY(6px) scale(0.985);
    }
    to {
      opacity: 1;
      transform: translateY(0) scale(1);
    }
  }

  .gw-subtitle {
    margin: 0 0 8px;
    font-size: 0.88rem;
    color: var(--gw-muted);
    font-weight: 500;
  }

  .gw-headline {
    margin: 0 0 22px;
    font-size: 1.12rem;
    font-weight: 600;
    color: var(--gw-accent-text);
    letter-spacing: -0.01em;
  }

  .gw-qr-frame {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 12px;
    background: #ffffff;
    border: 1px solid var(--gw-border);
    border-radius: 10px;
    margin: 0 auto 20px;
  }

  .gw-qr-svg {
    display: block;
    width: 224px;
    height: 224px;
    max-width: 100%;
    height: auto;
  }

  .gw-amount-pill {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    padding: 9px 18px;
    border-radius: 999px;
    background: var(--gw-accent-soft);
    color: var(--gw-accent-text);
    font-size: 0.95rem;
    font-weight: 600;
    margin-bottom: 18px;
    font-variant-numeric: tabular-nums;
  }

  .gw-amount-pill .gw-sep {
    opacity: 0.4;
  }

  .gw-status-row {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    font-size: 0.93rem;
    font-weight: 600;
    color: var(--gw-text);
    margin: 2px auto 14px;
    font-variant-numeric: tabular-nums;
  }

  .gw-spinner {
    width: 15px;
    height: 15px;
    border-radius: 50%;
    border: 2px solid var(--gw-accent-soft);
    border-top-color: var(--gw-accent);
    animation: gwSpin 0.8s linear infinite;
    flex-shrink: 0;
  }

  @keyframes gwSpin {
    to { transform: rotate(360deg); }
  }

  .gw-progress-track {
    width: 240px;
    max-width: 100%;
    height: 4px;
    background: var(--gw-border);
    border-radius: 999px;
    margin: 0 auto 20px;
    overflow: hidden;
  }

  .gw-progress-bar {
    height: 100%;
    width: 100%;
    background: var(--gw-accent);
    transform-origin: left center;
    transform: scaleX(0);
    transition: transform 0.9s linear;
  }

  .gw-disclosure {
    max-width: 500px;
    margin: 0 auto 18px;
    padding: 10px 14px;
    border-radius: 8px;
    background: #f8fafc;
    border: 1px solid var(--gw-border);
    color: var(--gw-muted);
    font-size: 0.82rem;
    line-height: 1.45;
  }

  .gw-disclosure strong {
    color: var(--gw-text);
  }

  .gw-alert {
    max-width: 520px;
    margin: 0 auto 18px;
    padding: 11px 14px;
    border-radius: 8px;
    background: var(--gw-danger-soft);
    color: var(--gw-danger);
    font-size: 0.88rem;
    font-weight: 500;
    text-align: left;
  }

  .gw-badge-icon {
    width: 64px;
    height: 64px;
    border-radius: 50%;
    margin: 0 auto 18px;
    display: flex;
    align-items: center;
    justify-content: center;
  }

  .gw-badge-icon.is-success {
    background: var(--gw-success-soft);
    color: var(--gw-success);
  }

  .gw-badge-icon.is-error {
    background: var(--gw-danger-soft);
    color: var(--gw-danger);
  }

  .gw-result-title {
    margin: 0 0 8px;
    font-size: 1.45rem;
    font-weight: 700;
    letter-spacing: -0.02em;
    color: var(--gw-text);
  }

  .gw-result-lead {
    margin: 0 auto 22px;
    max-width: 460px;
    font-size: 0.96rem;
    color: var(--gw-muted);
  }

  .gw-receipt {
    max-width: 440px;
    margin: 0 auto 24px;
    border: 1px solid var(--gw-border);
    border-radius: 10px;
    background: #f8fafc;
    padding: 14px 18px;
    text-align: left;
    font-size: 0.9rem;
  }

  .gw-receipt-row {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 12px;
    padding: 6px 0;
    border-bottom: 1px solid #e9eef5;
  }

  .gw-receipt-row:last-child {
    border-bottom: 0;
    padding-bottom: 0;
  }

  .gw-receipt-row:first-child {
    padding-top: 0;
  }

  .gw-receipt-label {
    color: var(--gw-muted);
    font-size: 0.85rem;
  }

  .gw-receipt-value {
    color: var(--gw-text);
    font-weight: 600;
    text-align: right;
    font-variant-numeric: tabular-nums;
    word-break: break-word;
  }

  .gw-actions {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 10px;
    margin-top: 6px;
  }

  .gw-btn-primary {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-width: 240px;
    padding: 12px 24px;
    border: 0;
    border-radius: 8px;
    background: var(--gw-accent);
    color: #ffffff;
    font-size: 0.96rem;
    font-weight: 600;
    text-decoration: none;
    cursor: pointer;
    transition: background-color var(--gw-dur-fast) ease, transform var(--gw-dur-fast) var(--gw-ease-out);
  }

  .gw-btn-primary:active {
    transform: scale(0.98);
  }

  .gw-btn-primary:focus-visible,
  .gw-btn-link:focus-visible {
    outline: 3px solid var(--gw-accent);
    outline-offset: 2px;
  }

  .gw-btn-link {
    background: transparent;
    border: 0;
    color: var(--gw-muted);
    font-size: 0.86rem;
    font-weight: 500;
    cursor: pointer;
    text-decoration: underline;
    text-underline-offset: 3px;
    padding: 6px 10px;
    border-radius: 6px;
    transition: color var(--gw-dur-fast) ease;
  }

  @media (hover: hover) and (pointer: fine) {
    .gw-btn-primary:hover {
      background: var(--gw-accent-hover);
    }
    .gw-btn-link:hover {
      color: var(--gw-text);
    }
  }

  .gw-footer-note {
    margin-top: 16px;
    font-size: 0.78rem;
    color: #7b8aa0;
    text-align: center;
  }

  @media (max-width: 520px) {
    .gw-header {
      height: 110px;
    }
    .gw-main {
      margin-top: -50px;
      padding: 0 12px;
    }
    .gw-card {
      padding: 26px 18px 24px;
    }
    .gw-btn-primary {
      width: 100%;
    }
  }

  @media (prefers-reduced-motion: reduce) {
    .gw-card {
      animation: none;
    }
    .gw-spinner {
      animation: none;
    }
    .gw-progress-bar {
      transition: none;
    }
    .gw-btn-primary:active {
      transform: none;
    }
  }
</style>
</head>
<body data-gateway-wallet="<?= e($walletCode) ?>" data-gateway-state="<?= e($curState) ?>">
  <header class="gw-header" aria-label="<?= e($brandName) ?> Payment Gateway">
    <div class="gw-brand">
      <?php if ($isMaya): ?>
        <span class="gw-brand-maya-word">maya<span class="gw-brand-maya-dot" aria-hidden="true"></span></span>
      <?php else: ?>
        <svg width="28" height="28" viewBox="0 0 32 32" fill="none" aria-hidden="true">
          <circle cx="16" cy="16" r="14.5" stroke="#ffffff" stroke-width="2.2" stroke-opacity="0.92"/>
          <path d="M20.8 12.2a6.4 6.4 0 1 0 1.4 6.2h-5.6v-2.6h8.4c.1.7.1 1.4 0 2.1a8.8 8.8 0 1 1-2.5-7.6l-1.7 1.9Z" fill="#ffffff"/>
        </svg>
        <span class="gw-brand-gcash-word">GCash</span>
      <?php endif; ?>
    </div>
  </header>

  <main class="gw-main">
    <section class="gw-card" aria-live="polite">
      <?php if (!empty($errorMessage)): ?>
        <div class="gw-alert" role="alert"><?= e($errorMessage) ?></div>
      <?php endif; ?>

      <?php if ($curState === 'pending' && $s !== null): ?>
        <p class="gw-subtitle">Securely complete the payment with your <?= e($brandName) ?> app</p>
        <h1 class="gw-headline">Log in to <?= e($brandName) ?> and scan this QR with the QR Scanner.</h1>

        <div class="gw-qr-frame">
          <?= $renderSimulatedQrSvg($qrSeed, $isMaya ? '#091b18' : '#0b1220') ?>
        </div>

        <div>
          <span class="gw-amount-pill">
            <span><?= e($merchantName) ?></span>
            <span class="gw-sep" aria-hidden="true">|</span>
            <strong><?= e($amountFormatted) ?></strong>
          </span>
        </div>

        <div class="gw-status-row" id="gw-status-row">
          <span class="gw-spinner" aria-hidden="true"></span>
          <span id="gw-status-text">Waiting for <?= e($brandName) ?> payment confirmation (<span id="gw-countdown">5</span>s)&hellip;</span>
        </div>
        <div class="gw-progress-track" aria-hidden="true">
          <div class="gw-progress-bar" id="gw-progress-bar"></div>
        </div>

        <form method="post" action="<?= e($completeActionUrl) ?>" id="gw-auto-complete-form">
          <?= \App\Core\CSRF::field() ?>
          <noscript>
            <div class="gw-actions" style="margin-bottom: 12px;">
              <button type="submit" class="gw-btn-primary">Complete Simulated <?= e($brandName) ?> Payment</button>
            </div>
          </noscript>
        </form>

        <form method="post" action="<?= e($cancelActionUrl) ?>" id="gw-cancel-form">
          <?= \App\Core\CSRF::field() ?>
          <button type="submit" class="gw-btn-link" id="gw-cancel-btn">Cancel payment and return to PawCariño</button>
        </form>

        <script>
          (function () {
            var totalSeconds = 5;
            var remaining = totalSeconds;
            var countdownEl = document.getElementById('gw-countdown');
            var statusTextEl = document.getElementById('gw-status-text');
            var progressEl = document.getElementById('gw-progress-bar');
            var completeForm = document.getElementById('gw-auto-complete-form');
            var cancelForm = document.getElementById('gw-cancel-form');
            var cancelled = false;
            var submitted = false;
            var timerId = null;

            function setProgress(step) {
              if (!progressEl) return;
              var ratio = Math.max(0, Math.min(1, step / totalSeconds));
              progressEl.style.transform = 'scaleX(' + ratio.toFixed(3) + ')';
            }

            if (cancelForm) {
              cancelForm.addEventListener('submit', function () {
                cancelled = true;
                if (timerId !== null) {
                  clearInterval(timerId);
                  timerId = null;
                }
              });
            }

            // Kick off subtle linear progress fill immediately
            requestAnimationFrame(function () {
              setProgress(1);
            });

            timerId = setInterval(function () {
              if (cancelled || submitted) {
                clearInterval(timerId);
                return;
              }
              remaining -= 1;
              if (remaining > 0) {
                if (countdownEl) countdownEl.textContent = String(remaining);
                setProgress(totalSeconds - remaining + 1);
              } else {
                clearInterval(timerId);
                timerId = null;
                submitted = true;
                setProgress(totalSeconds);
                if (statusTextEl) {
                  statusTextEl.textContent = 'Confirming payment with PawCariño…';
                }
                if (completeForm) {
                  completeForm.submit();
                }
              }
            }, 1000);
          })();
        </script>

      <?php elseif ($curState === 'completed'): ?>
        <div class="gw-badge-icon is-success" aria-hidden="true">
          <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round">
            <polyline points="20 6 9 17 4 12"></polyline>
          </svg>
        </div>
        <h1 class="gw-result-title">Payment Successful!</h1>
        <p class="gw-result-lead">
          Your <?= e($brandName) ?> payment<?= $amountFormatted !== '' ? ' of <strong>' . e($amountFormatted) . '</strong>' : '' ?> has been confirmed.
        </p>

        <div class="gw-receipt">
          <div class="gw-receipt-row">
            <span class="gw-receipt-label">Merchant</span>
            <span class="gw-receipt-value"><?= e($merchantName) ?></span>
          </div>
          <?php if ($resolvedEntityId !== null): ?>
            <div class="gw-receipt-row">
              <span class="gw-receipt-label"><?= e($entityLabel) ?></span>
              <span class="gw-receipt-value">#<?= $resolvedEntityId ?></span>
            </div>
          <?php endif; ?>
          <div class="gw-receipt-row">
            <span class="gw-receipt-label">Payment Method</span>
            <span class="gw-receipt-value"><?= e($methodLabel) ?></span>
          </div>
          <?php if ($amountFormatted !== ''): ?>
            <div class="gw-receipt-row">
              <span class="gw-receipt-label">Amount Paid</span>
              <span class="gw-receipt-value"><?= e($amountFormatted) ?></span>
            </div>
          <?php endif; ?>
          <?php if ($providerPayId !== ''): ?>
            <div class="gw-receipt-row">
              <span class="gw-receipt-label">Reference No.</span>
              <span class="gw-receipt-value"><?= e($providerPayId) ?></span>
            </div>
          <?php endif; ?>
          <div class="gw-receipt-row">
            <span class="gw-receipt-label">Status</span>
            <span class="gw-receipt-value" style="color: var(--gw-success);">Paid (Simulated)</span>
          </div>
        </div>

        <div class="gw-actions">
          <a href="<?= e($returnUrl) ?>" class="gw-btn-primary" id="gw-return-app-btn">
            Return to PawCariño<?= $resolvedEntityId !== null ? ' (' . e($entityLabel) . ' #' . $resolvedEntityId . ')' : '' ?>
          </a>
        </div>

        <script>
          (function () {
            var targetUrl = <?= json_encode($returnUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            var btn = document.getElementById('gw-return-app-btn');

            // If opened in a separate tab from PawCariño, keep the opener tab synced to the confirmed order too
            try {
              if (window.opener && !window.opener.closed) {
                window.opener.location.href = targetUrl;
              }
            } catch (e) {}

            if (btn) {
              btn.addEventListener('click', function (ev) {
                try {
                  if (window.opener && !window.opener.closed) {
                    ev.preventDefault();
                    window.opener.location.href = targetUrl;
                    window.opener.focus();
                    window.close();
                    // If browser refuses window.close(), navigate this tab directly
                    setTimeout(function () {
                      window.location.href = targetUrl;
                    }, 150);
                  }
                } catch (e) {}
              });
            }
          })();
        </script>

      <?php elseif ($curState === 'expired'): ?>
        <div class="gw-badge-icon is-error" aria-hidden="true">
          <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="12" cy="12" r="10"></circle>
            <polyline points="12 6 12 12 16 14"></polyline>
          </svg>
        </div>
        <h1 class="gw-result-title">Payment Link Expired</h1>
        <p class="gw-result-lead">
          <?= $isAppointmentEntity
            ? 'This temporary ' . e($brandName) . ' payment link has expired. Return to PawCariño to submit your appointment request again.'
            : 'This temporary ' . e($brandName) . ' payment link has expired and your held items were returned to stock. Return to PawCariño to start a fresh checkout.' ?>
        </p>
        <div class="gw-actions">
          <a href="<?= e($cancelReturnUrl) ?>" class="gw-btn-primary">Return to PawCariño</a>
        </div>

      <?php elseif ($curState === 'cancelled'): ?>
        <div class="gw-badge-icon is-error" aria-hidden="true">
          <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
            <line x1="18" y1="6" x2="6" y2="18"></line>
            <line x1="6" y1="6" x2="18" y2="18"></line>
          </svg>
        </div>
        <h1 class="gw-result-title">Payment Cancelled</h1>
        <p class="gw-result-lead">
          <?= $isAppointmentEntity
            ? 'This ' . e($brandName) . ' payment was cancelled and your appointment request was not submitted.'
            : 'This ' . e($brandName) . ' payment was cancelled and your temporary stock hold has been released.' ?>
        </p>
        <div class="gw-actions">
          <a href="<?= e($cancelReturnUrl) ?>" class="gw-btn-primary">Return to PawCariño</a>
        </div>

      <?php else: ?>
        <div class="gw-badge-icon is-error" aria-hidden="true">
          <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="12" cy="12" r="10"></circle>
            <line x1="12" y1="8" x2="12" y2="12"></line>
            <line x1="12" y1="16" x2="12.01" y2="16"></line>
          </svg>
        </div>
        <h1 class="gw-result-title">Payment Link Unavailable</h1>
        <p class="gw-result-lead">
          This temporary <?= e($brandName) ?> payment link can no longer be completed. Return to PawCariño to review your checkout.
        </p>
        <div class="gw-actions">
          <a href="<?= e($cancelReturnUrl) ?>" class="gw-btn-primary">Return to PawCariño</a>
        </div>
      <?php endif; ?>
    </section>

    <p class="gw-footer-note">
      PawCariño Simulated <?= e($brandName) ?> Payment Gateway · Reference <?= e($attemptRef !== '' ? $attemptRef : ('#' . $attemptId)) ?>
    </p>
  </main>
</body>
</html>
