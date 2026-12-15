<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Session;
use App\Services\CustomerHomeService;

final class CustomerHomeController extends Controller
{
    /**
     * GET /customer/home
     * Guarded strictly for authenticated Customer accounts:
     * - Guests redirect to /login with /customer/home preserved in session.
     * - Non-customer roles operating in employee/admin context redirect to their own dashboard.
     */
    public function index(): void
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            $this->redirectUnauthenticated('/login', true, '/customer/home');
        }

        // Redirect non-customer staff/admin sessions operating in employee context to their own dashboard
        $baseContext = (string)Session::get('base_context', (Session::get('employee_id') || Session::get('is_super_admin')) ? 'employee' : 'customer');
        $activeContext = (string)Session::get('active_context', $baseContext);
        $authMethod = (string)Session::get('auth_method', 'email');
        if ($baseContext === 'employee' && $activeContext !== 'customer' && $authMethod !== 'username') {
            $isSuper = $this->isSystemAdmin();
            $landing = AuthController::resolveEmployeeLandingFor($this->db, (int)$uid, $isSuper);
            $this->redirect($landing);
        }

        [$uid, $cid] = $this->requireCustomer();

        $homeData = CustomerHomeService::buildHomeData($this->db, $cid);
        $isStaffOrAdmin = \App\Services\RiderApplicationService::isUserAlreadyStaffOrAdmin($this->db, (int)$uid);
        $isVerifiedCustomer = !$isStaffOrAdmin && \App\Services\RiderApplicationService::isVerifiedCustomer($this->db, (int)$uid);
        $riderApp = !$isStaffOrAdmin ? \App\Services\RiderApplicationService::getLatestForUser($this->db, (int)$uid) : null;

        $this->render('customer/home', [
            'title' => 'Home',
            'home' => $homeData,
            'showRiderApplicationSection' => !$isStaffOrAdmin,
            'isVerifiedCustomer' => $isVerifiedCustomer,
            'riderApplication' => $riderApp,
        ]);
    }
}
