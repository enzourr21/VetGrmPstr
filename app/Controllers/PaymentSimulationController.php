<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Session;
use App\Services\Payment\SimulatedOrderPaymentService;

/**
 * Customer-facing simulated online payment controller (Phase 2: Pet Store orders).
 *
 * Never treats GET requests or timers as proof of payment; requires an explicit
 * CSRF-protected POST action to trigger server-side verified capture.
 */
final class PaymentSimulationController extends Controller
{
    public function show(string $token): void
    {
        [, $cid] = $this->requireCustomer();
        $service = new SimulatedOrderPaymentService($this->db);
        $res = $service->loadSessionForCustomer($token, $cid);

        $status = (int)($res['status'] ?? 200);
        if ($status === 403) {
            $this->forbidden((string)($res['error'] ?? 'You do not have access to this payment session.'));
        }
        if ($status === 404) {
            $this->notFound();
        }
        if ($status !== 200) {
            http_response_code($status);
        }

        $sessionData = $res['session'] ?? null;
        $methodLabel = is_array($sessionData)
            ? (string)($sessionData['method_label'] ?? 'Simulated Online Payment')
            : 'Simulated Online Payment';

        $this->renderStandalone('payments/simulate', [
            'title' => $methodLabel,
            'token' => $token,
            'state' => (string)($res['state'] ?? 'failed'),
            'session' => $sessionData,
            'orderId' => $res['order_id'] ?? ($sessionData['order_id'] ?? null),
            'errorMessage' => $res['error'] ?? null,
            'justPaid' => (($_GET['paid'] ?? '') === '1'),
        ]);
    }

    public function complete(string $token): void
    {
        [$uid, $cid] = $this->requireCustomer();
        CSRF::check();

        $service = new SimulatedOrderPaymentService($this->db);
        $res = $service->completeSessionByCustomer($token, $cid, $uid);

        if (!empty($res['ok']) && !empty($res['order_id'])) {
            $orderId = (int)$res['order_id'];
            $attemptId = (int)($res['attempt_id'] ?? 0);
            $this->forgetRememberedToken($attemptId);

            $label = SimulatedOrderPaymentService::formatMethodLabel(
                (string)($res['payment_method'] ?? ''),
                (string)($res['provider_name'] ?? '')
            );
            Session::flash(
                'success',
                "Order #{$orderId} confirmed via {$label}. Simulation only — no real money was transferred."
            );
            $this->redirect('/payments/simulate/' . rawurlencode($token) . '?paid=1');
        }

        $status = (int)($res['status'] ?? 409);
        if ($status === 403) {
            $this->forbidden((string)($res['error'] ?? 'You do not have access to this payment session.'));
        }
        if ($status === 404) {
            $this->notFound();
        }

        if (($res['state'] ?? '') === 'already_completed' && !empty($res['order_id'])) {
            $orderId = (int)$res['order_id'];
            $attemptId = (int)($res['attempt_id'] ?? 0);
            $this->forgetRememberedToken($attemptId);
            Session::flash('info', "This simulated payment was already completed for Order #{$orderId}.");
            $this->redirect('/payments/simulate/' . rawurlencode($token) . '?paid=1');
        }

        if (($res['state'] ?? '') === 'reconciliation_required' && !empty($res['attempt_id'])) {
            Session::flash('error', (string)($res['error'] ?? 'This checkout attempt requires staff reconciliation.'));
            $this->redirect('/checkout/attempts/' . (int)$res['attempt_id']);
        }

        // Re-load session context for clean status presentation (never leaking internal exceptions)
        $viewRes = $service->loadSessionForCustomer($token, $cid);
        $sessionData = $viewRes['session'] ?? null;
        $methodLabel = is_array($sessionData)
            ? (string)($sessionData['method_label'] ?? 'Simulated Online Payment')
            : 'Simulated Online Payment';
        $renderState = ($status === 500 && ($viewRes['state'] ?? '') === 'pending')
            ? 'pending'
            : (string)($res['state'] ?? $viewRes['state'] ?? 'failed');

        http_response_code($status);
        $this->renderStandalone('payments/simulate', [
            'title' => $methodLabel,
            'token' => $token,
            'state' => $renderState,
            'session' => $sessionData,
            'orderId' => $res['order_id'] ?? ($viewRes['order_id'] ?? null),
            'errorMessage' => (string)($res['error'] ?? 'This simulated payment session could not be completed.'),
            'justPaid' => false,
        ]);
    }

    public function cancel(string $token): void
    {
        [$uid, $cid] = $this->requireCustomer();
        CSRF::check();

        $service = new SimulatedOrderPaymentService($this->db);
        $res = $service->cancelSessionByCustomer($token, $cid, $uid);

        $status = (int)($res['status'] ?? 200);
        if ($status === 403) {
            $this->forbidden((string)($res['error'] ?? 'You do not have access to this payment session.'));
        }
        if ($status === 404) {
            $this->notFound();
        }

        if (($res['state'] ?? '') === 'completed' && !empty($res['order_id'])) {
            $orderId = (int)$res['order_id'];
            Session::flash('info', "Order #{$orderId} was already completed and cannot be cancelled from the payment page.");
            $this->redirect("/orders/{$orderId}");
        }

        if (empty($res['ok'])) {
            // Transaction rolled back cleanly: preserve remembered token and let customer retry cancellation.
            Session::flash('error', (string)($res['error'] ?? 'Could not cancel this simulated payment session right now. Please try again.'));
            $this->redirect('/payments/simulate/' . rawurlencode($token));
        }

        $attemptId = (int)($res['attempt_id'] ?? 0);
        $this->forgetRememberedToken($attemptId);

        $buId = (int)($res['business_unit_id'] ?? 1);
        Session::flash(
            'info',
            !empty($res['cancelled'])
                ? 'Simulated payment cancelled and your temporary stock hold was released.'
                : 'This simulated payment session is no longer active.'
        );
        $this->redirect("/shop/{$buId}?checkout=payment");
    }

    private function forgetRememberedToken(int $attemptId): void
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
}
