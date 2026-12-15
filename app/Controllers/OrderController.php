<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Session;
use App\Models\Cart;
use App\Models\Units;
use App\Services\CheckoutHoldService;
use App\Services\DeliveryFeeCalculatorService;
use App\Services\OrderCancellationService;
use App\Services\Payment\SimulatedEWalletGateway;
use App\Services\Payment\SimulatedOrderPaymentService;
use App\Services\Payment\UnitPaymentConfigService;
use RuntimeException;

final class OrderController extends Controller
{
    public function checkout(int $bu): void
    {
        [$uid, $cid] = $this->requireCustomer();
        $unit = Units::find($bu) ?? $this->notFound();
        $items = Cart::items(Cart::id($cid, $bu));
        if (!$items) {
            Session::flash('info', 'Your cart is empty.');
            $this->redirect("/shop/$bu");
        }

        $c = $this->db->prepare(
            'SELECT address_barangay_id, address_barangay_name, address_street, address_unit,
                    address_line1, address_line2, city, province, postal_code
             FROM customer WHERE customer_id=?'
        );
        $c->execute([$cid]);
        $checkoutService = new CheckoutHoldService($this->db);
        $paymentSettings = $this->resolveCheckoutPaymentSettings($checkoutService, $bu);
        $deliveryConfig = DeliveryFeeCalculatorService::getUnitDeliveryConfig($this->db, $bu);
        $supportedBarangays = DeliveryFeeCalculatorService::listBarangaysForUnit($this->db, $bu, true);
        $subtotal = Cart::total($items);
        $addrRow = $c->fetch() ?: [];
        $addrRow['city'] = DeliveryFeeCalculatorService::DEFAULT_CITY;
        $addrRow['province'] = DeliveryFeeCalculatorService::DEFAULT_PROVINCE;
        if (empty($addrRow['postal_code'])) {
            $addrRow['postal_code'] = '7000';
        }
        if (!empty($addrRow['address_barangay_id'])) {
            $addrRow['delivery_barangay_id'] = (string)$addrRow['address_barangay_id'];
        } elseif (strcasecmp(trim((string)($addrRow['address_barangay_name'] ?? '')), 'Outside Supported Barangays') === 0) {
            $addrRow['delivery_barangay_id'] = DeliveryFeeCalculatorService::OUTSIDE_BARANGAY_VALUE;
        }
        if (trim((string)($addrRow['address_street'] ?? '')) !== '') {
            $addrRow['address_line1'] = trim((string)$addrRow['address_street']);
        }
        if (trim((string)($addrRow['address_unit'] ?? '')) !== '') {
            $addrRow['address_line2'] = trim((string)$addrRow['address_unit']);
        }

        $this->render('shop/checkout', [
            'title' => 'Checkout',
            'unit' => $unit,
            'items' => $items,
            'subtotal' => $subtotal,
            'total' => $subtotal,
            'amounts' => $checkoutService->calculateOrderAmounts($subtotal, 'pickup', $bu),
            'addr' => $addrRow,
            'deliveryConfig' => $deliveryConfig,
            'supportedBarangays' => $supportedBarangays,
            'errors' => [],
            'paymentSettings' => $paymentSettings,
            'activeHold' => $checkoutService->getActiveHoldForCustomerUnit($cid, $bu),
            'checkoutToken' => bin2hex(random_bytes(16)),
            'minStockThreshold' => CheckoutHoldService::MIN_ONLINE_STOCK_THRESHOLD,
            'holdMinutes' => (int)(CheckoutHoldService::HOLD_DURATION_SECONDS / 60),
            'old' => [],
        ]);
    }

    private function wantsJson(): bool
    {
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        $xhr = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
        return str_contains($accept, 'application/json') || strtolower($xhr) === 'xmlhttprequest';
    }

    private function jsonResponse(array $payload, int $status = 200): never
    {
        $payload['csrf_token'] = CSRF::token();
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($payload);
        exit;
    }

    public function place(int $bu): void
    {
        [$uid, $cid] = $this->requireCustomer();
        CSRF::check();
        $wantsJson = $this->wantsJson();
        $unit = Units::find($bu) ?? $this->notFound();

        $checkoutService = new CheckoutHoldService($this->db);
        $unitPayService = new UnitPaymentConfigService($this->db);
        $paymentSettings = $this->resolveCheckoutPaymentSettings($checkoutService, $bu, $unitPayService);

        $method = $this->post('fulfillment_method');
        $paymentMethod = strtolower($this->post('payment_method'));
        $checkoutToken = $this->post('checkout_token');
        $addr = [];
        foreach (['address_line1', 'address_line2', 'postal_code'] as $k) {
            $addr[$k] = trim($this->post($k));
        }
        if ($addr['address_line1'] === '') {
            $altStreet = trim($this->post('delivery_street'));
            if ($altStreet !== '') {
                $addr['address_line1'] = $altStreet;
            }
        }
        $addr['city'] = DeliveryFeeCalculatorService::DEFAULT_CITY;
        $addr['province'] = DeliveryFeeCalculatorService::DEFAULT_PROVINCE;
        if ($addr['postal_code'] === '') {
            $addr['postal_code'] = '7000';
        }
        $rawBarangaySel = trim((string)$this->post('delivery_barangay_id'));
        $selectedBarangayId = ($rawBarangaySel !== '' && ctype_digit($rawBarangaySel) && (int)$rawBarangaySel > 0)
            ? (int)$rawBarangaySel
            : null;
        $addr['delivery_barangay_id'] = $selectedBarangayId;
        $resolvedBarangayName = null;
        $notes = $this->post('notes');

        $errors = [];
        if (!in_array($method, ['pickup', 'delivery'], true)) {
            $errors[] = 'Choose pickup or delivery.';
        }
        if ($paymentMethod === 'cod') {
            if (empty($paymentSettings['cod_enabled'])) {
                $errors[] = 'Cash on Delivery is not enabled for this shop.';
            }
        } elseif (in_array($paymentMethod, UnitPaymentConfigService::SUPPORTED_WALLETS, true)) {
            $walletLabel = UnitPaymentConfigService::labelForWallet($paymentMethod);
            if (empty($paymentSettings[$paymentMethod . '_enabled'])) {
                $errors[] = "{$walletLabel} (Simulated) online payment is not enabled for this shop.";
            } else {
                $walletStatus = $unitPayService->getWalletVerificationStatus($bu, (int)$cid);
                if (empty($walletStatus[$paymentMethod]['both_verified'])) {
                    $errors[] = "No account registered for {$walletLabel}. Both the store and your account must have a registered and verified {$walletLabel} account.";
                }
            }
        } else {
            $errors[] = 'Choose a valid enabled payment method.';
        }
        if ($method === 'delivery') {
            if ($rawBarangaySel === DeliveryFeeCalculatorService::OUTSIDE_BARANGAY_VALUE || $selectedBarangayId === null) {
                $errors[] = 'Delivery is only available within our 35 supported Zamboanga City barangays. Please select a supported barangay or choose Store Pickup.';
            } else {
                $quoteCheck = DeliveryFeeCalculatorService::quoteForUnitAndBarangay($this->db, $bu, $selectedBarangayId);
                if (!$quoteCheck['deliverable']) {
                    $errors[] = (string)($quoteCheck['error'] ?? 'Delivery is not available for the selected barangay. Please select Store Pickup.');
                } else {
                    $resolvedBarangayName = (string)($quoteCheck['barangay_name'] ?? '');
                }
            }
            if (trim((string)$addr['address_line1']) === '' || mb_strlen((string)$addr['address_line1']) > 255) $errors[] = 'Enter your Drive / Street (Dr. / St.) delivery address.';
            if (mb_strlen((string)$addr['address_line2']) > 255 || mb_strlen((string)$addr['postal_code']) > 20) $errors[] = 'An address field is too long.';
        }
        if (mb_strlen($notes) > 1000) {
            $errors[] = 'Notes are too long.';
        }
        if ($checkoutToken === '' || mb_strlen($checkoutToken) > 128) {
            $errors[] = 'Missing checkout submission token. Please try submitting again.';
        }

        $httpErrorCode = 422;
        if (!$errors) {
            try {
                if ($paymentMethod === 'cod') {
                    $result = $checkoutService->placeCodOrder(
                        $cid,
                        $bu,
                        $uid,
                        $method,
                        $addr,
                        $notes,
                        $checkoutToken
                    );
                    $orderId = (int)$result['order_id'];
                    if ($method === 'delivery' && $selectedBarangayId !== null) {
                        $this->maybeSaveProfileAddressIfBlank((int)$cid, $selectedBarangayId, $resolvedBarangayName, $addr);
                    }
                    $msg = "Order #{$orderId} confirmed (Cash on Delivery). Stock has been reserved.";
                    Cart::unmarkUnit($bu);
                    if ($wantsJson) {
                        $generalCounts = Cart::savedGeneralCountsByUnit((int)$cid);
                        $generalTotal = 0;
                        foreach ($generalCounts as $gc) {
                            $generalTotal += max(0, (int)$gc);
                        }
                        $this->jsonResponse([
                            'ok' => true,
                            'order_id' => $orderId,
                            'order_url' => "/orders/{$orderId}",
                            'payment_method' => 'cod',
                            'general_count' => $generalTotal,
                            'message' => $msg,
                        ], 200);
                    }
                    Session::flash('success', $msg);
                    $this->redirect("/orders/{$orderId}");
                }

                $gateway = new SimulatedEWalletGateway($this->db, $paymentMethod, $unitPayService);
                $result = $checkoutService->initiateOnlineCheckoutHold(
                    $cid,
                    $bu,
                    $uid,
                    $method,
                    $addr,
                    $notes,
                    $checkoutToken,
                    $gateway
                );

                $attemptId = (int)($result['attempt_id'] ?? 0);
                if ($method === 'delivery' && $selectedBarangayId !== null) {
                    $this->maybeSaveProfileAddressIfBlank((int)$cid, $selectedBarangayId, $resolvedBarangayName, $addr);
                }
                $redirectUrl = (string)($result['redirect_url'] ?? "/checkout/attempts/{$attemptId}");
                if (!empty($result['raw_session_token']) && $attemptId > 0) {
                    $this->rememberSimulatedToken($attemptId, (string)$result['raw_session_token']);
                } elseif (!empty($result['idempotent_replay']) && $attemptId > 0 && $redirectUrl === "/checkout/attempts/{$attemptId}") {
                    $simService = new SimulatedOrderPaymentService($this->db, $unitPayService, $checkoutService);
                    $remembered = $this->getRememberedSimulatedToken($attemptId);
                    if ($remembered !== null && $simService->isRememberedTokenValidForAttempt($attemptId, $cid, $remembered)) {
                        $redirectUrl = '/payments/simulate/' . $remembered;
                    } else {
                        if ($remembered !== null) {
                            $this->forgetRememberedSimulatedToken($attemptId);
                        }
                        // PHP session no longer contains a valid raw token: safely rotate & reissue one for the active hold.
                        $reissued = $simService->reissueTokenForCustomerAttempt($attemptId, $cid, $uid);
                        if (!empty($reissued['ok']) && !empty($reissued['raw_session_token'])) {
                            $this->rememberSimulatedToken($attemptId, (string)$reissued['raw_session_token']);
                            $redirectUrl = (string)$reissued['redirect_url'];
                        } elseif (($reissued['state'] ?? '') === 'already_completed' && !empty($reissued['order_id'])) {
                            $redirectUrl = '/orders/' . (int)$reissued['order_id'];
                        }
                    }
                }

                if (empty($result['idempotent_replay'])) {
                    $label = SimulatedOrderPaymentService::formatMethodLabel($paymentMethod, $gateway->providerName());
                    Session::flash(
                        'info',
                        "Temporary 3-minute stock hold created. Complete your {$label} payment in the opened gateway window (simulation only — no real money will be transferred)."
                    );
                }
                if ($wantsJson) {
                    $this->jsonResponse([
                        'ok' => true,
                        'redirect_url' => $redirectUrl,
                        'attempt_url' => "/checkout/attempts/{$attemptId}",
                        'attempt_id' => $attemptId,
                        'payment_method' => $paymentMethod,
                        'idempotent_replay' => !empty($result['idempotent_replay']),
                    ], 200);
                }
                $this->redirect($redirectUrl);
            } catch (RuntimeException $e) {
                $errors[] = $e->getMessage();
                $code = $e->getCode();
                if ($code === CheckoutHoldService::ERR_CONFLICT) {
                    $httpErrorCode = 409;
                }
            }
        }

        if ($wantsJson) {
            $this->jsonResponse([
                'ok' => false,
                'errors' => $errors,
                'status' => $httpErrorCode,
            ], $httpErrorCode);
        }

        http_response_code($httpErrorCode);
        $items = Cart::items(Cart::id($cid, $bu));
        $subtotal = Cart::total($items);
        $previewMethod = in_array($method, ['pickup', 'delivery'], true) ? $method : 'pickup';
        $amounts = $checkoutService->calculateOrderAmounts($subtotal, $previewMethod, $bu, $selectedBarangayId);
        $deliveryConfig = DeliveryFeeCalculatorService::getUnitDeliveryConfig($this->db, $bu);
        $supportedBarangays = DeliveryFeeCalculatorService::listBarangaysForUnit($this->db, $bu, true);

        $this->render('shop/checkout', [
            'title' => 'Checkout',
            'unit' => $unit,
            'items' => $items,
            'subtotal' => $subtotal,
            'total' => $amounts['total_amount'],
            'amounts' => $amounts,
            'addr' => $addr,
            'deliveryConfig' => $deliveryConfig,
            'supportedBarangays' => $supportedBarangays,
            'errors' => $errors,
            'paymentSettings' => $paymentSettings,
            'activeHold' => $checkoutService->getActiveHoldForCustomerUnit($cid, $bu),
            'checkoutToken' => $checkoutToken !== '' ? $checkoutToken : bin2hex(random_bytes(16)),
            'minStockThreshold' => CheckoutHoldService::MIN_ONLINE_STOCK_THRESHOLD,
            'holdMinutes' => (int)(CheckoutHoldService::HOLD_DURATION_SECONDS / 60),
            'old' => [
                'fulfillment_method' => $method,
                'payment_method' => $paymentMethod,
                'delivery_barangay_id' => $rawBarangaySel,
                'notes' => $notes,
            ],
        ]);
    }

    public function checkoutSession(int $attemptId): void
    {
        [, $cid] = $this->requireCustomer();
        $checkoutService = new CheckoutHoldService($this->db);
        $attempt = $checkoutService->getAttemptDetailsForCustomer($attemptId, $cid);
        if (!$attempt) {
            $this->notFound();
        }

        if ($attempt['attempt_status'] === 'completed' && $attempt['order_id'] !== null) {
            $this->redirect('/orders/' . (int)$attempt['order_id']);
        }

        $isSimulatedProvider = str_starts_with((string)($attempt['provider_name'] ?? ''), 'simulated_');
        $rememberedToken = null;
        if (!empty($attempt['is_hold_currently_active']) && $isSimulatedProvider) {
            $candidate = $this->getRememberedSimulatedToken($attemptId);
            if ($candidate !== null) {
                $simService = new SimulatedOrderPaymentService($this->db, null, $checkoutService);
                if ($simService->isRememberedTokenValidForAttempt($attemptId, $cid, $candidate)) {
                    $rememberedToken = $candidate;
                } else {
                    $this->forgetRememberedSimulatedToken($attemptId);
                }
            }
        }

        $this->render('shop/checkout_session', [
            'title' => 'Online Checkout Hold #' . $attemptId,
            'attempt' => $attempt,
            'items' => $attempt['items'],
            'simulatedPaymentUrl' => $rememberedToken !== null ? ('/payments/simulate/' . $rememberedToken) : null,
            'canResumeSimulatedPayment' => !empty($attempt['is_hold_currently_active']) && $isSimulatedProvider && $rememberedToken === null,
        ]);
    }

    public function resumeSimulatedPayment(int $attemptId): void
    {
        [$uid, $cid] = $this->requireCustomer();
        CSRF::check();

        $simService = new SimulatedOrderPaymentService($this->db);
        $res = $simService->reissueTokenForCustomerAttempt($attemptId, $cid, $uid);

        $status = (int)($res['status'] ?? 409);
        if ($status === 403) {
            $this->forbidden((string)($res['error'] ?? 'You do not have access to this checkout session.'));
        }
        if ($status === 404) {
            $this->notFound();
        }

        if (($res['state'] ?? '') === 'already_completed' && !empty($res['order_id'])) {
            $this->forgetRememberedSimulatedToken($attemptId);
            $orderId = (int)$res['order_id'];
            Session::flash('info', "Order #{$orderId} was already completed.");
            $this->redirect("/orders/{$orderId}");
        }

        if (!empty($res['ok']) && !empty($res['raw_session_token'])) {
            $rawToken = (string)$res['raw_session_token'];
            $this->rememberSimulatedToken($attemptId, $rawToken);
            Session::flash('info', 'Generated a fresh simulated payment link for your active hold.');
            $this->redirect('/payments/simulate/' . $rawToken);
        }

        $this->forgetRememberedSimulatedToken($attemptId);
        Session::flash('error', (string)($res['error'] ?? 'Could not resume this simulated payment session.'));
        $this->redirect("/checkout/attempts/{$attemptId}");
    }

    public function cancelCheckoutHold(int $attemptId): void
    {
        [$uid, $cid] = $this->requireCustomer();
        CSRF::check();
        $checkoutService = new CheckoutHoldService($this->db);

        try {
            $res = $checkoutService->cancelActiveHoldByCustomer($attemptId, $cid, $uid);
            $this->forgetRememberedSimulatedToken($attemptId);
            if ($res['released']) {
                Session::flash('info', 'Your online checkout hold has been cancelled and the held stock was released.');
            } else {
                Session::flash('info', 'This checkout hold is no longer active.');
            }
            $this->redirect('/shop/' . (int)$res['business_unit_id'] . '?checkout=payment');
        } catch (RuntimeException $e) {
            if ($e->getCode() === CheckoutHoldService::ERR_NOT_FOUND) {
                $this->notFound();
            }
            Session::flash('error', $e->getMessage());
            $this->redirect('/shop');
        }
    }

    public function index(): void
    {
        [, $cid] = $this->requireCustomer();
        $checkoutService = new CheckoutHoldService($this->db);
        $pendingAttempts = $checkoutService->listPendingPaymentAttemptsForCustomer((int)$cid);

        $s = $this->db->prepare(
            "SELECT o.order_id, o.business_unit_id, o.order_date, o.fulfillment_method, o.order_status,
                    o.subtotal_amount, o.delivery_fee, o.total_amount,
                    bu.business_unit_name,
                    p.payment_method,
                    p.provider_name,
                    CASE WHEN COALESCE(ps.has_refunded, 0) = 1 THEN 'refunded' ELSE p.payment_status END AS payment_status
             FROM customer_order o
             JOIN business_unit bu ON bu.business_unit_id=o.business_unit_id
             {$this->paymentSummaryJoinSql()}
             WHERE o.customer_id=?
               AND o.order_status <> 'void'
             ORDER BY o.order_date DESC, o.order_id DESC"
        );
        $s->execute([$cid]);
        $allOrders = $s->fetchAll();
        if (!empty($allOrders)) {
            $allOrders = (new OrderCancellationService($this->db))->hydrateOrders($allOrders, Units::petStoreId());
        }

        $confirmedOrders = [];
        $pendingOrders = [];
        foreach ($allOrders as $o) {
            $pm = strtolower((string)($o['payment_method'] ?? ''));
            $ps = strtolower((string)($o['payment_status'] ?? ''));
            $st = strtolower((string)($o['order_status'] ?? ''));
            // Non-COD online orders still marked pending payment go to Pending Payment;
            // COD orders and paid/fulfilled/cancelled orders belong in Confirmed Orders.
            if ($pm !== 'cod' && $pm !== '' && $ps === 'pending' && $st !== 'cancelled') {
                $pendingOrders[] = $o;
            } else {
                $confirmedOrders[] = $o;
            }
        }

        $requestedTab = strtolower(trim((string)($_GET['tab'] ?? '')));
        $pendingTotalCount = count($pendingAttempts) + count($pendingOrders);
        if ($requestedTab === 'pending') {
            $activeTab = 'pending';
        } elseif ($requestedTab === 'confirmed') {
            $activeTab = 'confirmed';
        } else {
            $activeTab = ($pendingTotalCount > 0 && count($confirmedOrders) === 0) ? 'pending' : 'confirmed';
        }

        $perPage = 7;
        $requestedPage = \App\Core\Pagination::parsePage($_GET['page'] ?? 1);
        $confirmedPagination = \App\Core\Pagination::resolve(
            count($confirmedOrders),
            $activeTab === 'confirmed' ? $requestedPage : 1,
            $perPage
        );
        $confirmedPageOrders = array_slice($confirmedOrders, $confirmedPagination['offset'], $perPage);

        $pendingCombined = [];
        foreach ($pendingAttempts as $att) {
            $pendingCombined[] = ['kind' => 'attempt', 'data' => $att];
        }
        foreach ($pendingOrders as $po) {
            $pendingCombined[] = ['kind' => 'order', 'data' => $po];
        }
        $pendingPagination = \App\Core\Pagination::resolve(
            count($pendingCombined),
            $activeTab === 'pending' ? $requestedPage : 1,
            $perPage
        );
        $pendingPageItems = array_slice($pendingCombined, $pendingPagination['offset'], $perPage);

        $viewData = [
            'title' => 'My orders',
            'orders' => $confirmedPageOrders,
            'confirmedOrders' => $confirmedPageOrders,
            'confirmedTotal' => count($confirmedOrders),
            'confirmedPagination' => $confirmedPagination,
            'pendingAttempts' => $pendingAttempts,
            'pendingOrders' => $pendingOrders,
            'pendingPageItems' => $pendingPageItems,
            'pendingTotal' => $pendingTotalCount,
            'pendingPagination' => $pendingPagination,
            'activeTab' => $activeTab,
        ];

        $asyncRegion = $this->requestedAsyncRegion(['customer-orders-results']);
        if ($asyncRegion !== null) {
            $this->renderPartialView($asyncRegion, 'orders/_list_results', $viewData);
        }

        $this->render('orders/index', $viewData);
    }

    public function show(int $id): void
    {
        [, $cid] = $this->requireCustomer();
        $s = $this->db->prepare(
            "SELECT o.*, bu.business_unit_name,
                    p.payment_method,
                    p.provider_name,
                    CASE WHEN COALESCE(ps.has_refunded, 0) = 1 THEN 'refunded' ELSE p.payment_status END AS payment_status
             FROM customer_order o
             JOIN business_unit bu ON bu.business_unit_id=o.business_unit_id
             {$this->paymentSummaryJoinSql()}
             WHERE o.order_id=? AND o.customer_id=? AND o.order_status <> 'void'"
        );
        $s->execute([$id, $cid]);
        $o = $s->fetch() ?: $this->notFound();
        $hydrated = (new OrderCancellationService($this->db))->hydrateOrders([$o], (int)$o['business_unit_id']);
        $o = $hydrated[0] ?? $o;
        $i = $this->db->prepare('SELECT oi.quantity, oi.unit_price, p.product_name, p.product_category, p.image_url, bp.product_status FROM order_item oi JOIN business_product bp ON bp.business_product_id=oi.business_product_id JOIN product p ON p.product_id=bp.product_id WHERE oi.order_id=? ORDER BY oi.order_item_id');
        $i->execute([$id]);
        $lines = $i->fetchAll();
        $isModal = (($_GET['modal'] ?? '') === '1');
        if ($isModal) {
            header('Content-Type: text/html; charset=UTF-8');
            require APP_ROOT . '/app/Views/orders/show.php';
            return;
        }
        $this->render('orders/show', ['title' => 'Order #' . $id, 'o' => $o, 'lines' => $lines]);
    }

    /**
     * Resolve authoritative per-unit payment settings for product checkout.
     * Phase 2 enables simulated GCash/Maya strictly for Pet Store orders based on UnitPaymentConfigService.
     *
     * @return array{
     *   cod_enabled:bool,
     *   gcash_enabled:bool,
     *   maya_enabled:bool,
     *   online_enabled:bool,
     *   enabled_wallets:array<int, string>,
     *   delivery_fee:?float,
     *   delivery_fee_configured:bool
     * }
     */
    private function resolveCheckoutPaymentSettings(
        CheckoutHoldService $checkoutService,
        int $bu,
        ?UnitPaymentConfigService $unitPayService = null
    ): array {
        $base = $checkoutService->getUnitPaymentSettings($bu);
        $unitConfig = ($unitPayService ?? new UnitPaymentConfigService($this->db))->getForUnit($bu);
        $isPetStore = ($bu === Units::petStoreId());

        $codEnabled = $isPetStore && !empty($unitConfig['cod_enabled']);
        $gcashEnabled = !empty($unitConfig['gcash_enabled']);
        $mayaEnabled = !empty($unitConfig['maya_enabled']);
        $enabledWallets = [];
        if ($gcashEnabled) {
            $enabledWallets[] = UnitPaymentConfigService::WALLET_GCASH;
        }
        if ($mayaEnabled) {
            $enabledWallets[] = UnitPaymentConfigService::WALLET_MAYA;
        }

        return [
            'cod_enabled' => $codEnabled,
            'gcash_enabled' => $gcashEnabled,
            'maya_enabled' => $mayaEnabled,
            'online_enabled' => $gcashEnabled || $mayaEnabled,
            'enabled_wallets' => $enabledWallets,
            'delivery_fee' => $base['delivery_fee'],
            'delivery_fee_configured' => $base['delivery_fee_configured'],
        ];
    }

    private function rememberSimulatedToken(int $attemptId, string $rawToken): void
    {
        if ($attemptId <= 0 || !SimulatedOrderPaymentService::isValidRawToken($rawToken)) {
            return;
        }
        $tokens = Session::get('sim_payment_tokens', []);
        if (!is_array($tokens)) {
            $tokens = [];
        }
        $tokens[$attemptId] = $rawToken;
        if (count($tokens) > 20) {
            $tokens = array_slice($tokens, -20, null, true);
        }
        Session::set('sim_payment_tokens', $tokens);
    }

    private function getRememberedSimulatedToken(int $attemptId): ?string
    {
        if ($attemptId <= 0) {
            return null;
        }
        $tokens = Session::get('sim_payment_tokens', []);
        if (!is_array($tokens) || !isset($tokens[$attemptId])) {
            return null;
        }
        $candidate = (string)$tokens[$attemptId];
        return SimulatedOrderPaymentService::isValidRawToken($candidate) ? $candidate : null;
    }

    private function forgetRememberedSimulatedToken(int $attemptId): void
    {
        if ($attemptId <= 0) {
            return;
        }
        $tokens = Session::get('sim_payment_tokens', []);
        if (is_array($tokens) && isset($tokens[$attemptId])) {
            unset($tokens[$attemptId]);
            Session::set('sim_payment_tokens', $tokens);
        }
    }

    private function maybeSaveProfileAddressIfBlank(int $customerId, int $barangayId, ?string $barangayName, array $addr): void
    {
        try {
            $chk = $this->db->prepare(
                'SELECT address_barangay_id, address_street FROM customer WHERE customer_id = ? LIMIT 1'
            );
            $chk->execute([$customerId]);
            $row = $chk->fetch();
            if (!$row) {
                return;
            }
            $hasBrgy = !empty($row['address_barangay_id']);
            $hasStreet = trim((string)($row['address_street'] ?? '')) !== '';
            if ($hasBrgy || $hasStreet) {
                return;
            }
            $street = trim((string)($addr['address_line1'] ?? ''));
            $unit = trim((string)($addr['address_line2'] ?? ''));
            if ($street === '') {
                return;
            }
            $cleanBrgyName = $barangayName !== null && trim($barangayName) !== '' ? trim($barangayName) : null;
            $legacyAddr1 = $street . ($cleanBrgyName !== null ? ', Brgy. ' . $cleanBrgyName : '');
            $upd = $this->db->prepare(
                'UPDATE customer
                 SET address_barangay_id = ?, address_barangay_name = ?, address_street = ?, address_unit = ?,
                     address_line1 = ?, address_line2 = ?, city = ?, province = ?, postal_code = ?
                 WHERE customer_id = ? AND address_barangay_id IS NULL'
            );
            $upd->execute([
                $barangayId,
                $cleanBrgyName,
                $street,
                $unit !== '' ? mb_substr($unit, 0, 120) : null,
                mb_substr($legacyAddr1, 0, 255),
                $unit !== '' ? mb_substr($unit, 0, 255) : null,
                DeliveryFeeCalculatorService::DEFAULT_CITY,
                DeliveryFeeCalculatorService::DEFAULT_PROVINCE,
                '7000',
                $customerId,
            ]);
        } catch (\Throwable $e) {
            // Non-fatal: never block order placement if optional profile autofill save fails.
        }
    }

    private function paymentSummaryJoinSql(): string
    {
        return "LEFT JOIN (
                    SELECT p_sub.order_id,
                           MAX(CASE WHEN (p_sub.payment_type = 'refund' AND p_sub.payment_status = 'completed') OR p_sub.payment_status = 'refunded' THEN 1 ELSE 0 END) AS has_refunded,
                           MAX(CASE WHEN p_sub.payment_type = 'payment' AND p_sub.payment_status = 'completed' THEN p_sub.payment_id END) AS latest_completed_payment_id,
                           MAX(CASE WHEN p_sub.payment_type = 'payment' THEN p_sub.payment_id END) AS latest_payment_id
                    FROM payment p_sub
                    WHERE p_sub.order_id IS NOT NULL
                    GROUP BY p_sub.order_id
                ) ps ON ps.order_id = o.order_id
                LEFT JOIN payment p ON p.payment_id = COALESCE(ps.latest_completed_payment_id, ps.latest_payment_id)";
    }
}
