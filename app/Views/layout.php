<?php
$curPath = rtrim((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/') ?: '/';
$isIsolatedChrome = !empty($isolateSessionChrome);
$isSignedIn = !$isIsolatedChrome && (bool)\App\Core\Session::get('user_id');
$baseContext = $isIsolatedChrome ? 'customer' : (string)\App\Core\Session::get('base_context', \App\Core\Session::get('employee_id') ? 'employee' : 'customer');
$activeContext = $isIsolatedChrome ? 'customer' : (string)\App\Core\Session::get('active_context', $baseContext);
$authMethod = $isIsolatedChrome ? 'email' : (string)\App\Core\Session::get('auth_method', 'email');
$isEmployeeProfileRoute = ($curPath === '/profile')
    && $isSignedIn
    && $baseContext === 'employee'
    && $activeContext === 'employee'
    && $authMethod !== 'username';
$isWorkspaceRoute = str_starts_with($curPath, '/system-admin')
    || str_starts_with($curPath, '/super-admin')
    || str_starts_with($curPath, '/sysadmin')
    || str_starts_with($curPath, '/manager')
    || str_starts_with($curPath, '/petstore/receptionist')
    || str_starts_with($curPath, '/grooming/receptionist')
    || str_starts_with($curPath, '/vetclinic/receptionist')
    || str_starts_with($curPath, '/vetclinic/vet')
    || str_starts_with($curPath, '/vet/clinical')
    || str_starts_with($curPath, '/delivery')
    || (str_starts_with($curPath, '/staff') && !str_starts_with($curPath, '/staffs') && $curPath !== '/staff/login')
    || $isEmployeeProfileRoute;

// Staff / Administrator identification & role resolution
$isSuperAdmin = false;
$isSysAdmin = false;
$hasBmRole = false;
$switcherCtx = null;
$adminInitials = 'SA';
$customerInitials = 'CU';
$customerWelcomeName = '';
$activeWorkspaceInterface = (string)\App\Core\Session::get('active_workspace_interface', '');

// Keep active operational interface synchronized when visiting operational routes directly
if ($isSignedIn && $baseContext === 'employee' && $activeContext === 'employee') {
    $detectedOperationalInterface = null;
    if (str_starts_with($curPath, '/delivery')) {
        $detectedOperationalInterface = 'delivery-personnel';
    } elseif (str_starts_with($curPath, '/petstore/receptionist')) {
        $detectedOperationalInterface = 'petstore-receptionist';
    } elseif (str_starts_with($curPath, '/grooming/receptionist')) {
        $detectedOperationalInterface = 'grooming-receptionist';
    } elseif (str_starts_with($curPath, '/vetclinic/receptionist')) {
        $detectedOperationalInterface = 'vetclinic-receptionist';
    }
    if ($detectedOperationalInterface !== null && $activeWorkspaceInterface !== $detectedOperationalInterface) {
        $activeWorkspaceInterface = $detectedOperationalInterface;
        \App\Core\Session::set('active_workspace_interface', $detectedOperationalInterface);
    }
}

if ($isSignedIn && $baseContext === 'employee') {
    $uid = (int)\App\Core\Session::get('user_id');
    $db = \App\Core\Database::pdo();
    $switcherCtx = \App\Services\InterfaceSwitcherService::loadContext($db, $uid);

    $isSuperAdmin = !empty($switcherCtx['is_system_admin']) || !empty($switcherCtx['is_super_admin']);
    $isSysAdmin = $isSuperAdmin;
    $hasBmRole = !empty($switcherCtx['bm_units']);

    $first = $switcherCtx['first_name'] ?? '';
    $last = $switcherCtx['last_name'] ?? '';
    if ($first !== '' || $last !== '') {
        $adminInitials = strtoupper(substr($first, 0, 1) . substr($last, 0, 1));
        $customerWelcomeName = $first !== '' ? $first : $last;
    } else {
        $adminInitials = $isSuperAdmin ? 'SA' : 'EM';
    }
} elseif ($isSignedIn) {
    try {
        $custIdForNav = (int)\App\Core\Session::get('customer_id', 0);
        $uidForNav = (int)\App\Core\Session::get('user_id', 0);
        $db = \App\Core\Database::pdo();
        $cRow = null;
        if ($custIdForNav > 0) {
            $cStmt = $db->prepare('SELECT first_name, last_name FROM customer WHERE customer_id = ? LIMIT 1');
            $cStmt->execute([$custIdForNav]);
            $cRow = $cStmt->fetch();
        } elseif ($uidForNav > 0) {
            $cStmt = $db->prepare('SELECT first_name, last_name FROM customer WHERE user_account_id = ? LIMIT 1');
            $cStmt->execute([$uidForNav]);
            $cRow = $cStmt->fetch();
        }
        $cFirst = trim((string)($cRow['first_name'] ?? ''));
        $cLast = trim((string)($cRow['last_name'] ?? ''));
        if ($cFirst !== '' || $cLast !== '') {
            $customerInitials = strtoupper(substr($cFirst, 0, 1) . substr($cLast, 0, 1));
            $customerWelcomeName = $cFirst !== '' ? $cFirst : $cLast;
        }
    } catch (\Throwable $e) {
        $customerInitials = 'CU';
    }
}

// Global Delivery Personnel application eligibility for verified non-staff customers
$deliveryAppMenuState = 'hidden';
$shouldRenderDeliveryAppModal = false;
if ($isSignedIn && $baseContext !== 'employee' && !$isWorkspaceRoute) {
    $uidForDelivery = (int)\App\Core\Session::get('user_id', 0);
    if ($uidForDelivery > 0) {
        try {
            $dbForDelivery = \App\Core\Database::pdo();
            $isStaffOrDp = \App\Services\RiderApplicationService::isUserAlreadyStaffOrAdmin($dbForDelivery, $uidForDelivery);
            if (!$isStaffOrDp && \App\Services\RiderApplicationService::isVerifiedCustomer($dbForDelivery, $uidForDelivery)) {
                $latestRa = \App\Services\RiderApplicationService::getLatestForUser($dbForDelivery, $uidForDelivery);
                $latestRaStatus = strtoupper(trim((string)($latestRa['status'] ?? '')));
                if ($latestRaStatus === 'PENDING') {
                    $deliveryAppMenuState = 'pending';
                } elseif ($latestRaStatus !== 'APPROVED') {
                    $deliveryAppMenuState = 'eligible';
                    $shouldRenderDeliveryAppModal = true;
                }
            }
        } catch (\Throwable $e) {
            $deliveryAppMenuState = 'hidden';
            $shouldRenderDeliveryAppModal = false;
        }
    }
}

// Active Business Unit identification
if (
    str_starts_with($curPath, '/petstore/receptionist')
    || str_starts_with($curPath, '/delivery')
    || (str_starts_with($curPath, '/staff/attendance') && $activeWorkspaceInterface === 'petstore-receptionist')
) {
    $activeUnitId = 1;
} elseif (
    str_starts_with($curPath, '/vetclinic/receptionist')
    || str_starts_with($curPath, '/vetclinic/vet')
    || str_starts_with($curPath, '/vet/clinical')
    || (str_starts_with($curPath, '/staff/attendance') && (
        str_starts_with($activeWorkspaceInterface, 'vetclinic-')
        || ($activeWorkspaceInterface === '' && !$isSuperAdmin && !$hasBmRole && is_array($switcherCtx) && (int)($switcherCtx['emp_unit_id'] ?? 0) === 2)
    ))
) {
    $activeUnitId = 2;
} elseif (
    str_starts_with($curPath, '/grooming/receptionist')
    || str_starts_with($curPath, '/staff/appointments')
    || str_starts_with($curPath, '/staff/overview')
    || (str_starts_with($curPath, '/staff/attendance') && in_array($activeWorkspaceInterface, ['grooming-receptionist', 'grooming-salon-worker'], true))
    || ($activeWorkspaceInterface === 'grooming-salon-worker' && (str_starts_with($curPath, '/staff') || $isEmployeeProfileRoute))
) {
    $activeUnitId = 3;
} elseif (preg_match('#/units/(\d+)#', $curPath, $matches)) {
    $activeUnitId = (int)$matches[1];
} elseif (isset($_GET['unit_id']) && ctype_digit((string)$_GET['unit_id'])) {
    $activeUnitId = (int)$_GET['unit_id'];
} elseif (isset($unitId) && is_numeric($unitId)) {
    $activeUnitId = (int)$unitId;
} elseif ($isSysAdmin && !empty($switcherCtx['sysadmin_units'])) {
    $activeUnitId = (int)$switcherCtx['sysadmin_units'][0];
} elseif ($hasBmRole && !empty($switcherCtx['bm_units'])) {
    $activeUnitId = (int)$switcherCtx['bm_units'][0];
} elseif (!empty($switcherCtx['emp_unit_id'])) {
    $activeUnitId = (int)$switcherCtx['emp_unit_id'];
} elseif (!empty($switcherCtx['role_rows'][0]['business_unit_id'])) {
    $activeUnitId = (int)$switcherCtx['role_rows'][0]['business_unit_id'];
} else {
    $activeUnitId = 1;
}
$currentUnitId = $activeUnitId;

// Retired Inventory Manager mode is always disabled
$isInvMode = false;

// Temporary Inventory Access Key check
$isTempInv = !$isIsolatedChrome && !empty($isTempKeyAccess);
if (!$isTempInv && !empty($switcherCtx['employee_id'])) {
    $tempGrants = \App\Core\Session::get('temp_inventory_access', []);
    if (is_array($tempGrants)) {
        $empId = (int)$switcherCtx['employee_id'];
        foreach ($tempGrants as $bId => $g) {
            if (is_array($g) && (int)($g['employee_id'] ?? 0) === $empId && (int)$bId === (int)$currentUnitId) {
                $isTempInv = true;
                break;
            }
        }
    }
}

// Determine authorized business-grouped interfaces for the Switch Interface menu
$authorizedInterfaces = [];
if ($isSignedIn && $baseContext === 'employee' && $switcherCtx !== null) {
    $authorizedInterfaces = \App\Services\InterfaceSwitcherService::buildAuthorizedMenu(
        $switcherCtx,
        $curPath,
        $activeContext,
        $isWorkspaceRoute,
        $currentUnitId,
        $isInvMode,
        $activeWorkspaceInterface
    );
}

$inStaffWorkspace = $isSignedIn && $baseContext === 'employee' && $activeContext === 'employee' && $isWorkspaceRoute;
$showCustomerNav = $isSignedIn && ((bool)\App\Core\Session::get('customer_id') || $activeContext === 'customer' || !$isWorkspaceRoute);
$isAuthSignInOrOut = str_starts_with($curPath, '/login') || str_starts_with($curPath, '/staff/login') || str_starts_with($curPath, '/logout');
$isWideWorkspace = false;
$isCalendarView = str_starts_with($curPath, '/grooming/receptionist/appointments')
    || str_starts_with($curPath, '/vetclinic/receptionist/appointments')
    || str_starts_with($curPath, '/vetclinic/vet')
    || str_starts_with($curPath, '/manager/appointments');
$unitQuery = ($isSuperAdmin && isset($_GET['unit_id']) && ctype_digit((string)$_GET['unit_id'])) ? '?unit_id=' . (int)$_GET['unit_id'] : '';

// Customer navigation general cart & notification bell entry points (signed-in customers only; hidden from guests and staff workspaces)
$showNavCart = $isSignedIn && !$inStaffWorkspace && !$isIsolatedChrome && !$isAuthSignInOrOut;
$navCartTotal = 0;
$showCustomerNotifBell = false;
$customerNotifData = ['unread_count' => 0, 'items' => []];
if ($showNavCart) {
    try {
        $navCustId = (int)\App\Core\Session::get('customer_id', 0);
        if ($navCustId <= 0) {
            $navUid = (int)\App\Core\Session::get('user_id', 0);
            if ($navUid > 0) {
                $ncStmt = \App\Core\Database::pdo()->prepare('SELECT customer_id FROM customer WHERE user_account_id = ? LIMIT 1');
                $ncStmt->execute([$navUid]);
                $navCustId = (int)$ncStmt->fetchColumn();
            }
        }
        $navCartCounts = \App\Models\Cart::savedGeneralCountsByUnit($navCustId > 0 ? $navCustId : null);
        foreach ($navCartCounts as $cnt) {
            $navCartTotal += max(0, (int)$cnt);
        }
        if ($navCustId > 0) {
            $showCustomerNotifBell = true;
            $customerNotifData = \App\Services\CustomerNotificationService::listForCustomer(\App\Core\Database::pdo(), $navCustId, 15);
        }
    } catch (\Throwable $e) {
        $navCartTotal = 0;
    }
}

// Staff top-bar Handover: ₱n pill (Receptionists 1–3 & BMs 1–3) and DP Currency Bar (Pending Remittance + All-Time Earnings)
$showNavHandover = false;
$navHandoverAmount = 0.0;
$navHandoverHref = '';
$showDpCurrencyBar = false;
$dpNavPending = 0.0;
$dpNavEarnings = 0.0;
if ($inStaffWorkspace && !$isIsolatedChrome && !$isAuthSignInOrOut && !$isTempInv) {
    $navHandoverEmpId = (int)($switcherCtx['employee_id'] ?? \App\Core\Session::get('employee_id', 0));
    if (str_starts_with($curPath, '/delivery')) {
        $showDpCurrencyBar = true;
        try {
            $dpNavMetrics = (new \App\Services\CodRemittanceService(\App\Core\Database::pdo()))->getDpSummaryMetrics($navHandoverEmpId, $isSuperAdmin);
            $dpNavPending = (float)($dpNavMetrics['pending_remittance_total'] ?? 0.0);
            $dpNavEarnings = (float)($dpNavMetrics['all_time_earnings_total'] ?? 0.0);
        } catch (\Throwable $e) {
            $dpNavPending = 0.0;
            $dpNavEarnings = 0.0;
        }
    } elseif (
        str_starts_with($curPath, '/petstore/receptionist')
        || (str_starts_with($curPath, '/staff/attendance') && (
            $activeWorkspaceInterface === 'petstore-receptionist'
            || ($activeWorkspaceInterface === '' && !$isSuperAdmin && !$hasBmRole && is_array($switcherCtx) && \App\Services\InterfaceSwitcherService::hasAnyRoleInUnit($switcherCtx, \App\Services\InterfaceSwitcherService::UNIT_PET_STORE, ['RECEPTIONIST']))
        ))
    ) {
        $showNavHandover = true;
        $navHandoverHref = '/petstore/receptionist/orders?tab=delivery';
        $navHandoverAmount = \App\Services\CodRemittanceService::getNavHandoverAmount(\App\Core\Database::pdo(), 'receptionist', 1, $navHandoverEmpId, $isSuperAdmin);
    } elseif (
        str_starts_with($curPath, '/vetclinic/receptionist')
        || (str_starts_with($curPath, '/staff/attendance') && (
            $activeWorkspaceInterface === 'vetclinic-receptionist'
            || ($activeWorkspaceInterface === '' && !$isSuperAdmin && !$hasBmRole && is_array($switcherCtx) && \App\Services\InterfaceSwitcherService::hasAnyRoleInUnit($switcherCtx, \App\Services\InterfaceSwitcherService::UNIT_VET_CLINIC, ['RECEPTIONIST']))
        ))
    ) {
        $showNavHandover = true;
        $navHandoverHref = '/vetclinic/receptionist/orders?tab=delivery';
        $navHandoverAmount = \App\Services\CodRemittanceService::getNavHandoverAmount(\App\Core\Database::pdo(), 'receptionist', 2, $navHandoverEmpId, $isSuperAdmin);
    } elseif (
        str_starts_with($curPath, '/grooming/receptionist')
        || (str_starts_with($curPath, '/staff/attendance') && (
            $activeWorkspaceInterface === 'grooming-receptionist'
            || ($activeWorkspaceInterface === '' && !$isSuperAdmin && !$hasBmRole && is_array($switcherCtx) && \App\Services\InterfaceSwitcherService::hasAnyRoleInUnit($switcherCtx, \App\Services\InterfaceSwitcherService::UNIT_GROOMING, ['RECEPTIONIST']))
        ))
    ) {
        $showNavHandover = true;
        $navHandoverHref = '/grooming/receptionist/orders?tab=delivery';
        $navHandoverAmount = \App\Services\CodRemittanceService::getNavHandoverAmount(\App\Core\Database::pdo(), 'receptionist', 3, $navHandoverEmpId, $isSuperAdmin);
    } elseif (str_starts_with($curPath, '/manager')) {
        $showNavHandover = true;
        $navHandoverHref = '/manager/orders' . ($unitQuery !== '' ? ($unitQuery . '&tab=delivery') : '?tab=delivery');
        $navHandoverAmount = \App\Services\CodRemittanceService::getNavHandoverAmount(\App\Core\Database::pdo(), 'bm', (int)$currentUnitId, $navHandoverEmpId, $isSuperAdmin);
    }
}

$renderProfileMenu = static function (string $adminInitials, array $authorizedInterfaces, bool $isTempInv, bool $inCustomerInterface = false, string $curPath = '/', bool $showBusinessSettings = false, string $unitQuery = ''): void { ?>
      <div class="profile-menu">
        <button type="button" class="profile-avatar-btn" id="admin-profile-toggle" aria-expanded="false" aria-haspopup="true" aria-label="Employee profile menu">
          <span class="profile-avatar"><?= e($adminInitials) ?></span>
        </button>
        <div class="profile-dropdown" id="admin-profile-dropdown" role="menu" hidden>
          <a href="/profile" class="profile-dropdown-item <?= str_starts_with($curPath, '/profile') ? 'is-current' : '' ?>" role="menuitem">
            <svg class="dropdown-item-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
            <span>My Profile</span>
          </a>
          <div class="profile-switcher-wrap">
            <button type="button" class="profile-dropdown-item profile-switcher-btn" id="profile-switch-btn" aria-expanded="false" aria-haspopup="true">
              <span>Switch Interface</span>
              <svg class="profile-switcher-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"></polyline></svg>
            </button>
            <div class="profile-switcher-menu" id="profile-switcher-menu" hidden>
              <?php foreach ($authorizedInterfaces as $iface): ?>
                <?php if (!empty($iface['hasUnits']) && !empty($iface['units'])): ?>
                  <div class="profile-switcher-group">
                    <button type="button" class="profile-switcher-parent-btn <?= $iface['active'] ? 'is-current-parent' : '' ?>" data-target="<?= e($iface['id']) ?>" aria-expanded="<?= $iface['active'] ? 'true' : 'false' ?>" aria-controls="switcher-units-<?= e($iface['id']) ?>">
                      <span class="switcher-opt-indicator" aria-hidden="true"><?= $iface['active'] ? '●' : '○' ?></span>
                      <span class="switcher-opt-name"><?= e($iface['label']) ?></span>
                      <svg class="profile-switcher-parent-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="9 18 15 12 9 6"></polyline></svg>
                    </button>
                    <div class="profile-switcher-units" id="switcher-units-<?= e($iface['id']) ?>" <?= $iface['active'] ? '' : 'hidden' ?>>
                      <?php foreach ($iface['units'] as $u): ?>
                        <?php $isUnitCurrent = !empty($u['active']); ?>
                        <?php if (!empty($u['disabled'])): ?>
                          <span class="profile-switcher-unit-link is-disabled" role="menuitem" aria-disabled="true" style="opacity: 0.55; cursor: not-allowed;">
                            <span class="unit-dot" aria-hidden="true">▪</span>
                            <span class="unit-name"><?= e($u['name']) ?></span>
                          </span>
                        <?php else: ?>
                          <a href="<?= e($u['url']) ?>" class="profile-switcher-unit-link <?= $isUnitCurrent ? 'is-current-unit' : '' ?>" role="menuitem">
                            <span class="unit-dot" aria-hidden="true"><?= $isUnitCurrent ? '●' : '▪' ?></span>
                            <span class="unit-name"><?= e($u['name']) ?></span>
                            <?php if ($isUnitCurrent): ?>
                              <span class="unit-current">Current</span>
                            <?php endif; ?>
                          </a>
                        <?php endif; ?>
                      <?php endforeach; ?>
                    </div>
                  </div>
                <?php else: ?>
                  <a href="<?= e($iface['url']) ?>" class="profile-switcher-option <?= $iface['active'] ? 'is-current-interface' : '' ?>" role="menuitem">
                    <span class="switcher-opt-indicator" aria-hidden="true"><?= $iface['active'] ? '●' : '○' ?></span>
                    <span class="switcher-opt-name"><?= e($iface['label']) ?></span>
                    <?php if ($iface['active']): ?>
                      <span class="switcher-current">Current</span>
                    <?php endif; ?>
                  </a>
                <?php endif; ?>
              <?php endforeach; ?>
            </div>
          </div>
          <?php if ($isTempInv): ?>
            <form method="post" action="/staff/inventory-access/exit" class="profile-dropdown-form">
              <?= \App\Core\CSRF::field() ?>
              <button type="submit" class="profile-dropdown-item" role="menuitem">Exit Temporary Access</button>
            </form>
          <?php endif; ?>
          <?php if ($inCustomerInterface): ?>
            <a href="/pets" class="profile-dropdown-item <?= str_starts_with($curPath, '/pets') ? 'is-current' : '' ?>" role="menuitem">
              <svg class="dropdown-item-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="4" r="2"></circle><circle cx="18" cy="8" r="2"></circle><circle cx="20" cy="16" r="2"></circle><path d="M9 10a5 5 0 0 1 5 5v3.5a3.5 3.5 0 0 1-6.84 1.045Q6.52 17.48 4.46 16.84A3.5 3.5 0 0 1 5.5 10Z"></path></svg>
              <span>My Pets</span>
            </a>
          <?php endif; ?>
          <button type="button" class="profile-dropdown-item" id="admin-dark-mode-toggle" role="menuitem">
            <svg class="dropdown-item-icon" data-dark-mode-icon="moon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path></svg>
            <svg class="dropdown-item-icon" data-dark-mode-icon="sun" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" hidden><circle cx="12" cy="12" r="5"></circle><line x1="12" y1="1" x2="12" y2="3"></line><line x1="12" y1="21" x2="12" y2="23"></line><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line><line x1="1" y1="12" x2="3" y2="12"></line><line x1="21" y1="12" x2="23" y2="12"></line><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line></svg>
            <span data-dark-mode-label>Dark Mode</span>
          </button>
          <?php if ($showBusinessSettings): ?>
            <a href="/manager/settings<?= $unitQuery ?>" class="profile-dropdown-item <?= (str_contains($curPath, '/settings') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>" role="menuitem">
              <svg class="dropdown-item-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
              <span>Business Settings</span>
            </a>
          <?php endif; ?>
          <form method="post" action="/logout" class="profile-dropdown-form">
            <?= \App\Core\CSRF::field() ?>
            <button type="submit" class="profile-dropdown-item profile-dropdown-logout" role="menuitem">
              <svg class="dropdown-item-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><polyline points="16 17 21 12 16 7"></polyline><line x1="21" y1="12" x2="9" y2="12"></line></svg>
              <span>Sign Out</span>
            </button>
          </form>
        </div>
      </div>
<?php };

$renderCustomerProfileMenu = static function (string $customerInitials, string $curPath, string $deliveryAppMenuState = 'hidden'): void { ?>
      <div class="profile-menu">
        <button type="button" class="profile-avatar-btn" id="admin-profile-toggle" aria-expanded="false" aria-haspopup="true" aria-label="Account menu">
          <span class="profile-avatar"><?= e($customerInitials) ?></span>
        </button>
        <div class="profile-dropdown" id="admin-profile-dropdown" role="menu" hidden>
          <a href="/profile" class="profile-dropdown-item <?= str_starts_with($curPath, '/profile') ? 'is-current' : '' ?>" role="menuitem">
            <svg class="dropdown-item-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
            <span>Profile</span>
          </a>
          <a href="/pets" class="profile-dropdown-item <?= str_starts_with($curPath, '/pets') ? 'is-current' : '' ?>" role="menuitem">
            <svg class="dropdown-item-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="4" r="2"></circle><circle cx="18" cy="8" r="2"></circle><circle cx="20" cy="16" r="2"></circle><path d="M9 10a5 5 0 0 1 5 5v3.5a3.5 3.5 0 0 1-6.84 1.045Q6.52 17.48 4.46 16.84A3.5 3.5 0 0 1 5.5 10Z"></path></svg>
            <span>My Pets</span>
          </a>
          <button type="button" class="profile-dropdown-item" id="admin-dark-mode-toggle" role="menuitem">
            <svg class="dropdown-item-icon" data-dark-mode-icon="moon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path></svg>
            <svg class="dropdown-item-icon" data-dark-mode-icon="sun" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" hidden><circle cx="12" cy="12" r="5"></circle><line x1="12" y1="1" x2="12" y2="3"></line><line x1="12" y1="21" x2="12" y2="23"></line><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line><line x1="1" y1="12" x2="3" y2="12"></line><line x1="21" y1="12" x2="23" y2="12"></line><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line></svg>
            <span data-dark-mode-label>Dark Mode</span>
          </button>
          <?php if ($deliveryAppMenuState === 'eligible'): ?>
            <button type="button"
                    class="profile-dropdown-item"
                    role="menuitem"
                    data-modal-open="delivery-application-modal"
                    data-delivery-app-trigger
                    data-delivery-app-menu-slot>
              <svg class="dropdown-item-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="1" y="3" width="15" height="13"></rect><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"></polygon><circle cx="5.5" cy="18.5" r="2.5"></circle><circle cx="18.5" cy="18.5" r="2.5"></circle></svg>
              <span>Apply as Delivery Personnel</span>
            </button>
          <?php elseif ($deliveryAppMenuState === 'pending'): ?>
            <div class="profile-dropdown-item muted" role="menuitem" aria-disabled="true" style="cursor: default; opacity: 0.72;" data-delivery-app-menu-slot>
              <svg class="dropdown-item-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
              <span>Delivery Application: Pending</span>
            </div>
          <?php endif; ?>
          <form method="post" action="/logout" class="profile-dropdown-form">
            <?= \App\Core\CSRF::field() ?>
            <button type="submit" class="profile-dropdown-item profile-dropdown-logout" role="menuitem">
              <svg class="dropdown-item-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><polyline points="16 17 21 12 16 7"></polyline><line x1="21" y1="12" x2="9" y2="12"></line></svg>
              <span>Log Out</span>
            </button>
          </form>
        </div>
      </div>
<?php }; ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php
$rawTitle = trim((string)($title ?? ''));
$docTitle = ($curPath === '/' || $rawTitle === '' || $rawTitle === 'PawCariño')
    ? 'PawCariño'
    : ($rawTitle . ' | PawCariño');
?>
<title><?= e($docTitle) ?></title>
<link rel="icon" type="image/svg+xml" href="/assets/images/branding/favicon.svg">
<link rel="shortcut icon" href="/assets/images/branding/favicon.svg">
<link rel="apple-touch-icon" href="/assets/images/branding/pawcarino-emblem.svg">
<script>
  (function() {
    try {
      if (localStorage.getItem('vetgrpet_theme') === 'dark') {
        document.documentElement.setAttribute('data-theme', 'dark');
      }
    } catch (e) {}
  })();
</script>
<link rel="stylesheet" href="/assets/css/app.css?v=<?= file_exists(APP_ROOT . '/public/assets/css/app.css') ? filemtime(APP_ROOT . '/public/assets/css/app.css') : time() ?>">
</head>
<?php
$isVetWorkspace = str_starts_with($curPath, '/vetclinic/vet') || str_starts_with($curPath, '/vet/clinical');
$bodyClasses = [];
if (!empty($isCalendarView)) {
    $bodyClasses[] = 'has-calendar-view';
}
if (!empty($isWideWorkspace)) {
    $bodyClasses[] = 'is-wide-workspace';
}
if ($isVetWorkspace) {
    $bodyClasses[] = 'is-vet-workspace';
}
?>
<body class="<?= e(implode(' ', $bodyClasses)) ?>">
<a class="skip" href="#main">Skip to content</a>
<header class="topbar" data-topbar>
  <div class="topbar-inner">
    <?php $brandHref = ($isSignedIn && !$inStaffWorkspace && !$isIsolatedChrome) ? '/customer/home' : '/'; ?>
    <a class="brand" href="<?= e($brandHref) ?>" aria-label="PawCariño Home">
      <img
        class="brand-logo-horizontal"
        src="/assets/images/branding/pawcarino-logo-horizontal.svg"
        alt="PawCariño"
        width="165"
        height="44"
        decoding="async"
      >
    </a>
    <div class="topbar-utility-actions">
      <?php if ($showNavCart): ?>
        <div class="nav-cart-wrap">
          <a
            href="/cart"
            class="nav-cart-btn <?= str_starts_with($curPath, '/cart') ? 'is-current' : '' ?>"
            aria-label="Cart (<?= $navCartTotal ?> item<?= $navCartTotal === 1 ? '' : 's' ?>)"
            title="View cart"
            data-nav-cart-trigger
          >
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <circle cx="9" cy="21" r="1"></circle>
              <circle cx="20" cy="21" r="1"></circle>
              <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"></path>
            </svg>
            <span class="nav-cart-label">Cart</span>
            <span class="nav-cart-badge tabular" data-nav-cart-badge <?= $navCartTotal > 0 ? '' : 'hidden' ?>><?= $navCartTotal ?></span>
          </a>
        </div>
      <?php endif; ?>
      <?php if ($showCustomerNotifBell):
        $notifUnread = (int)($customerNotifData['unread_count'] ?? 0);
        $notifItems = is_array($customerNotifData['items'] ?? null) ? $customerNotifData['items'] : [];
      ?>
        <div class="notif-bell-wrap" data-notif-wrap data-csrf-token="<?= e(\App\Core\CSRF::token()) ?>">
          <button type="button"
                  class="notif-bell-btn"
                  id="customer-notif-toggle"
                  aria-expanded="false"
                  aria-haspopup="true"
                  aria-controls="customer-notif-dropdown"
                  aria-label="Notifications<?= $notifUnread > 0 ? " ({$notifUnread} unread)" : '' ?>"
                  title="Notifications"
                  data-notif-toggle>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
              <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
            </svg>
            <span class="notif-bell-badge" data-notif-badge <?= $notifUnread > 0 ? '' : 'hidden' ?>><?= $notifUnread > 99 ? '99+' : $notifUnread ?></span>
          </button>
          <div class="notif-dropdown" id="customer-notif-dropdown" role="region" aria-label="Notifications" data-notif-dropdown>
            <div class="notif-dropdown-head">
              <span class="notif-dropdown-title">Notifications</span>
              <?php if (!empty($notifItems)): ?>
                <button type="button" class="notif-mark-all-btn" data-notif-mark-all <?= $notifUnread > 0 ? '' : 'hidden' ?>>Mark all as read</button>
              <?php endif; ?>
            </div>
            <div class="notif-dropdown-list" data-notif-list>
              <?php if (empty($notifItems)): ?>
                <div class="notif-empty">No notifications yet</div>
              <?php else: ?>
                <?php foreach ($notifItems as $nItem): ?>
                  <a href="<?= e((string)$nItem['url']) ?>"
                     class="notif-item <?= empty($nItem['is_read']) ? 'is-unread' : '' ?>"
                     data-notif-item
                     data-notif-id="<?= (int)$nItem['notification_id'] ?>">
                    <span class="notif-unread-dot" aria-hidden="true"></span>
                    <div class="notif-item-body">
                      <div class="notif-item-title"><?= e((string)$nItem['title']) ?></div>
                      <div class="notif-item-msg"><?= e((string)$nItem['message']) ?></div>
                      <div class="notif-item-time"><?= e((string)$nItem['time_label']) ?></div>
                    </div>
                  </a>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </div>
        </div>
      <?php endif; ?>
      <?php if ($showDpCurrencyBar): ?>
        <div class="dp-currency-bar" role="group" aria-label="Delivery balance and earnings">
          <div class="dp-currency-item">
            <a href="/delivery/earnings#pending-handover"
               class="dp-currency-seg dp-currency-pending <?= $dpNavPending > 0 ? 'has-balance' : '' ?>"
               title="Pending COD Remittance"
               aria-describedby="dp-currency-pop-pending">
              <svg class="dp-currency-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M5 18V5h5a4 4 0 0 1 0 8H5"></path>
                <line x1="3" y1="7.5" x2="14" y2="7.5"></line>
                <line x1="3" y1="10.5" x2="14" y2="10.5"></line>
                <line x1="18" y1="11.5" x2="18" y2="20"></line>
                <polyline points="15 17 18 20 21 17"></polyline>
              </svg>
              <span class="dp-currency-val tabular" data-async-stat="dp_nav_pending"><?= number_format($dpNavPending, 2) ?></span>
            </a>
            <div class="dp-currency-popover" id="dp-currency-pop-pending" role="tooltip">
              <div class="dp-currency-pop-title" style="color: #b45309;">Pending COD Remittance</div>
              <p class="dp-currency-pop-desc">Total COD cash collected from your completed deliveries that still needs to be handed over to a Receptionist. Click to view breakdown by branch.</p>
            </div>
          </div>
          <div class="dp-currency-item">
            <a href="/delivery/earnings"
               class="dp-currency-seg dp-currency-earnings"
               title="All-Time Delivery Fee Earnings"
               aria-describedby="dp-currency-pop-earnings">
              <svg class="dp-currency-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M5 18V5h5a4 4 0 0 1 0 8H5"></path>
                <line x1="3" y1="7.5" x2="14" y2="7.5"></line>
                <line x1="3" y1="10.5" x2="14" y2="10.5"></line>
                <line x1="18" y1="20" x2="18" y2="11.5"></line>
                <polyline points="15 14.5 18 11.5 21 14.5"></polyline>
              </svg>
              <span class="dp-currency-val tabular" data-async-stat="dp_nav_earnings"><?= number_format($dpNavEarnings, 2) ?></span>
            </a>
            <div class="dp-currency-popover" id="dp-currency-pop-earnings" role="tooltip">
              <div class="dp-currency-pop-title" style="color: #15803d;">All-Time Delivery Fee Earnings</div>
              <p class="dp-currency-pop-desc">Total delivery fees you have earned across all completed deliveries. Click to view your Earnings dashboard.</p>
            </div>
          </div>
        </div>
      <?php elseif ($showNavHandover): ?>
        <a href="<?= e($navHandoverHref) ?>"
           class="nav-handover-pill <?= $navHandoverAmount > 0 ? 'has-balance' : '' ?>"
           data-async-stat="nav_handover_pill"
           title="COD cash handover balance">
          Handover: ₱<?= number_format($navHandoverAmount, 2) ?>
        </a>
      <?php endif; ?>
      <?php if ($isSignedIn && $baseContext === 'employee'): ?>
        <?php $showBmSettingsInProfile = $inStaffWorkspace && str_starts_with($curPath, '/manager') && !$isTempInv; ?>
        <?php $renderProfileMenu($adminInitials, $authorizedInterfaces, $isTempInv, !$inStaffWorkspace, $curPath, $showBmSettingsInProfile, $unitQuery); ?>
      <?php elseif ($isSignedIn): ?>
        <?php $renderCustomerProfileMenu($customerInitials, $curPath, $deliveryAppMenuState); ?>
      <?php else: ?>
        <div class="topbar-desktop-auth">
          <a href="/login" class="topbar-auth-link <?= str_starts_with($curPath, '/login') ? 'is-current' : '' ?>">Sign in</a>
          <a class="nav-cta" href="/register">Create account</a>
        </div>
      <?php endif; ?>
      <div class="topbar-mobile-actions">
        <?php if (!$isSignedIn): ?>
          <a href="/login" class="mobile-nav-signin <?= str_starts_with($curPath, '/login') ? 'is-current' : '' ?>">Sign in</a>
          <a href="/register" class="mobile-nav-signup <?= str_starts_with($curPath, '/register') ? 'is-current' : '' ?>">Sign up</a>
        <?php endif; ?>
        <button
          type="button"
          class="nav-mobile-toggle"
          id="mobile-nav-toggle"
          aria-expanded="false"
          aria-controls="main-nav"
          aria-label="Show more pages"
        >
          <svg class="nav-toggle-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <polyline points="6 9 12 15 18 9"></polyline>
          </svg>
        </button>
      </div>
    </div>
    <nav id="main-nav" aria-label="Main">
<?php if ($inStaffWorkspace): ?>
  <?php if (str_starts_with($curPath, '/system-admin') || str_starts_with($curPath, '/super-admin')): ?>
      <a href="/system-admin" class="has-nav-icon <?= ($curPath === '/system-admin' || $curPath === '/super-admin') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="9" rx="1.5"></rect><rect x="14" y="3" width="7" height="5" rx="1.5"></rect><rect x="14" y="12" width="7" height="9" rx="1.5"></rect><rect x="3" y="16" width="7" height="5" rx="1.5"></rect></svg>
        <span>Dashboard</span>
      </a>
      <a href="/system-admin/accounts" class="has-nav-icon <?= (str_starts_with($curPath, '/system-admin/accounts') || str_starts_with($curPath, '/super-admin/accounts') || str_starts_with($curPath, '/system-admin/employees') || str_starts_with($curPath, '/super-admin/employees')) ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M22 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
        <span>Accounts</span>
      </a>
      <a href="/system-admin/business-units" class="has-nav-icon <?= (str_starts_with($curPath, '/system-admin/business-units') || str_starts_with($curPath, '/super-admin/business-units')) ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 21h18"></path><path d="M5 21V7l8-4v18"></path><path d="M19 21V11l-6-4"></path><path d="M9 9h.01"></path><path d="M9 12h.01"></path><path d="M9 15h.01"></path><path d="M9 18h.01"></path></svg>
        <span>Business Units</span>
      </a>
      <a href="/system-admin/activity" class="has-nav-icon <?= (str_starts_with($curPath, '/system-admin/activity') || str_starts_with($curPath, '/super-admin/activity')) ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline></svg>
        <span>System Activity</span>
      </a>

  <?php elseif (str_starts_with($curPath, '/sysadmin')): ?>
      <a href="/sysadmin<?= $unitQuery ?>" class="<?= ($curPath === '/sysadmin' || preg_match('#^/sysadmin/units/\d+$#', $curPath)) ? 'is-current' : '' ?>">Overview</a>
      <a href="/sysadmin/employees<?= $unitQuery ?>" class="<?= (str_starts_with($curPath, '/sysadmin/employees') || preg_match('#^/sysadmin/units/\d+/employees#', $curPath)) ? 'is-current' : '' ?>">Unit Employees</a>
      <a href="/sysadmin/roles<?= $unitQuery ?>" class="<?= (str_starts_with($curPath, '/sysadmin/roles') || preg_match('#^/sysadmin/units/\d+/roles#', $curPath)) ? 'is-current' : '' ?>">Roles &amp; Permissions</a>
      <a href="/sysadmin/activity<?= $unitQuery ?>" class="<?= (str_starts_with($curPath, '/sysadmin/activity') || preg_match('#^/sysadmin/units/\d+/activity#', $curPath)) ? 'is-current' : '' ?>">Activity Log</a>

  <?php elseif (str_starts_with($curPath, '/manager')): ?>
    <?php if ($isTempInv): ?>
      <a href="/manager/inventory" class="<?= str_starts_with($curPath, '/manager/inventory') ? 'is-current' : '' ?>">Inventory</a>
      <a href="/staff/workspace">&larr; Employee Workspace</a>
    <?php else: /* Business Manager */ ?>
      <?php if ((int)$currentUnitId === 1): /* Pet Store Business Manager */ ?>
        <a href="/manager<?= $unitQuery ?>" class="has-nav-icon <?= ($curPath === '/manager' || preg_match('#^/manager/units/\d+(/overview)?$#', $curPath) || $curPath === '/manager/overview') ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="9" rx="1.5"></rect><rect x="14" y="3" width="7" height="5" rx="1.5"></rect><rect x="14" y="12" width="7" height="9" rx="1.5"></rect><rect x="3" y="16" width="7" height="5" rx="1.5"></rect></svg>
          <span>Overview</span>
        </a>
        <a href="/manager/sales<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/sales') && !str_contains($curPath, '/refunds') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="12" y1="1" x2="12" y2="23"></line><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path></svg>
          <span>Sales</span>
        </a>
        <a href="/manager/orders<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/orders') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
          <span>Orders</span>
        </a>
        <a href="/manager/refunds<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/refunds') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="1 4 1 10 7 10"></polyline><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"></path></svg>
          <span>Refunds</span>
        </a>
        <a href="/manager/employees<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/employees') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
          <span>Employees</span>
        </a>
        <a href="/manager/attendance<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/attendance') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
          <span>Attendance</span>
        </a>
        <a href="/manager/products<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/products') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"></path><line x1="3" y1="6" x2="21" y2="6"></line><path d="M16 10a4 4 0 0 1-8 0"></path></svg>
          <span>Products</span>
        </a>
      <?php elseif ((int)$currentUnitId === 2): /* Veterinary Clinic Business Manager */ ?>
        <a href="/manager<?= $unitQuery ?>" class="has-nav-icon <?= ($curPath === '/manager' || preg_match('#^/manager/units/\d+(/overview)?$#', $curPath) || $curPath === '/manager/overview') ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="9" rx="1.5"></rect><rect x="14" y="3" width="7" height="5" rx="1.5"></rect><rect x="14" y="12" width="7" height="9" rx="1.5"></rect><rect x="3" y="16" width="7" height="5" rx="1.5"></rect></svg>
          <span>Overview</span>
        </a>
        <a href="/manager/appointments<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/appointments') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
          <span>Appointments</span>
        </a>
        <a href="/manager/orders<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/orders') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
          <span>Orders</span>
        </a>
        <a href="/manager/employees<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/employees') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
          <span>Employees</span>
        </a>
        <a href="/manager/attendance<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/attendance') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
          <span>Attendance</span>
        </a>
        <a href="/manager/services<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/services') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 12h-4l-3 9L9 3l-3 9H2"></path></svg>
          <span>Services</span>
        </a>
        <a href="/manager/products<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/products') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"></path><line x1="3" y1="6" x2="21" y2="6"></line><path d="M16 10a4 4 0 0 1-8 0"></path></svg>
          <span>Products</span>
        </a>
      <?php else: /* Grooming Services Business Manager */ ?>
        <a href="/manager<?= $unitQuery ?>" class="has-nav-icon <?= ($curPath === '/manager' || preg_match('#^/manager/units/\d+(/overview)?$#', $curPath) || $curPath === '/manager/overview') ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="9" rx="1.5"></rect><rect x="14" y="3" width="7" height="5" rx="1.5"></rect><rect x="14" y="12" width="7" height="9" rx="1.5"></rect><rect x="3" y="16" width="7" height="5" rx="1.5"></rect></svg>
          <span>Overview</span>
        </a>
        <a href="/manager/appointments<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/appointments') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
          <span>Appointments</span>
        </a>
        <a href="/manager/orders<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/orders') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
          <span>Orders</span>
        </a>
        <a href="/manager/employees<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/employees') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
          <span>Employees</span>
        </a>
        <a href="/manager/attendance<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/attendance') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
          <span>Attendance</span>
        </a>
        <a href="/manager/services<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/services') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="6" cy="6" r="3"></circle><circle cx="6" cy="18" r="3"></circle><line x1="20" y1="4" x2="8.12" y2="15.88"></line><line x1="14.47" y1="14.48" x2="20" y2="20"></line><line x1="8.12" y1="8.12" x2="12" y2="12"></line></svg>
          <span>Services</span>
        </a>
        <a href="/manager/products<?= $unitQuery ?>" class="has-nav-icon <?= (str_contains($curPath, '/products') && str_starts_with($curPath, '/manager')) ? 'is-current' : '' ?>">
          <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"></path><line x1="3" y1="6" x2="21" y2="6"></line><path d="M16 10a4 4 0 0 1-8 0"></path></svg>
          <span>Products</span>
        </a>
      <?php endif; ?>
    <?php endif; ?>

  <?php elseif (
      str_starts_with($curPath, '/petstore/receptionist')
      || (str_starts_with($curPath, '/staff/attendance') && (
          $activeWorkspaceInterface === 'petstore-receptionist'
          || ($activeWorkspaceInterface === '' && !$isSuperAdmin && !$hasBmRole && is_array($switcherCtx) && \App\Services\InterfaceSwitcherService::hasAnyRoleInUnit($switcherCtx, \App\Services\InterfaceSwitcherService::UNIT_PET_STORE, ['RECEPTIONIST']))
      ))
  ): ?>
      <a href="/petstore/receptionist/overview" class="has-nav-icon <?= ($curPath === '/petstore/receptionist' || str_starts_with($curPath, '/petstore/receptionist/overview') || str_starts_with($curPath, '/petstore/receptionist/sales')) ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="9" rx="1.5"></rect><rect x="14" y="3" width="7" height="5" rx="1.5"></rect><rect x="14" y="12" width="7" height="9" rx="1.5"></rect><rect x="3" y="16" width="7" height="5" rx="1.5"></rect></svg>
        <span>Overview</span>
      </a>
      <a href="/petstore/receptionist/orders" class="has-nav-icon <?= str_starts_with($curPath, '/petstore/receptionist/orders') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
        <span>Orders</span>
      </a>
      <a href="/petstore/receptionist/employees" class="has-nav-icon <?= str_starts_with($curPath, '/petstore/receptionist/employees') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
        <span>Employees</span>
      </a>
      <a href="/staff/attendance" class="has-nav-icon <?= str_starts_with($curPath, '/staff/attendance') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
        <span>Attendance</span>
      </a>

  <?php elseif (
      str_starts_with($curPath, '/grooming/receptionist')
      || (str_starts_with($curPath, '/staff/attendance') && (
          $activeWorkspaceInterface === 'grooming-receptionist'
          || ($activeWorkspaceInterface === '' && !$isSuperAdmin && !$hasBmRole && is_array($switcherCtx) && \App\Services\InterfaceSwitcherService::hasAnyRoleInUnit($switcherCtx, \App\Services\InterfaceSwitcherService::UNIT_GROOMING, ['RECEPTIONIST']))
      ))
  ): ?>
      <a href="/grooming/receptionist/overview" class="has-nav-icon <?= str_starts_with($curPath, '/grooming/receptionist/overview') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="9" rx="1.5"></rect><rect x="14" y="3" width="7" height="5" rx="1.5"></rect><rect x="14" y="12" width="7" height="9" rx="1.5"></rect><rect x="3" y="16" width="7" height="5" rx="1.5"></rect></svg>
        <span>Overview</span>
      </a>
      <a href="/grooming/receptionist/appointments" class="has-nav-icon <?= str_starts_with($curPath, '/grooming/receptionist/appointments') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
        <span>Appointments</span>
      </a>
      <a href="/grooming/receptionist/billing" class="has-nav-icon <?= str_starts_with($curPath, '/grooming/receptionist/billing') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="12" y1="1" x2="12" y2="23"></line><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path></svg>
        <span>Billing</span>
      </a>
      <a href="/grooming/receptionist/orders" class="has-nav-icon <?= str_starts_with($curPath, '/grooming/receptionist/orders') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
        <span>Orders</span>
      </a>
      <a href="/grooming/receptionist/records" class="has-nav-icon <?= str_starts_with($curPath, '/grooming/receptionist/records') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line></svg>
        <span>Records</span>
      </a>
      <a href="/grooming/receptionist/employees" class="has-nav-icon <?= str_starts_with($curPath, '/grooming/receptionist/employees') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
        <span>Employees</span>
      </a>
      <a href="/staff/attendance" class="has-nav-icon <?= str_starts_with($curPath, '/staff/attendance') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
        <span>Attendance</span>
      </a>

  <?php elseif (
      str_starts_with($curPath, '/vetclinic/receptionist')
      || (str_starts_with($curPath, '/staff/attendance') && (
          $activeWorkspaceInterface === 'vetclinic-receptionist'
          || ($activeWorkspaceInterface === '' && !$isSuperAdmin && !$hasBmRole && is_array($switcherCtx) && \App\Services\InterfaceSwitcherService::hasAnyRoleInUnit($switcherCtx, \App\Services\InterfaceSwitcherService::UNIT_VET_CLINIC, ['RECEPTIONIST']))
      ))
  ): ?>
      <a href="/vetclinic/receptionist/overview" class="has-nav-icon <?= str_starts_with($curPath, '/vetclinic/receptionist/overview') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="9" rx="1.5"></rect><rect x="14" y="3" width="7" height="5" rx="1.5"></rect><rect x="14" y="12" width="7" height="9" rx="1.5"></rect><rect x="3" y="16" width="7" height="5" rx="1.5"></rect></svg>
        <span>Overview</span>
      </a>
      <a href="/vetclinic/receptionist/appointments" class="has-nav-icon <?= str_starts_with($curPath, '/vetclinic/receptionist/appointments') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
        <span>Appointments</span>
      </a>
      <a href="/vetclinic/receptionist/billing" class="has-nav-icon <?= str_starts_with($curPath, '/vetclinic/receptionist/billing') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="12" y1="1" x2="12" y2="23"></line><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path></svg>
        <span>Billing</span>
      </a>
      <a href="/vetclinic/receptionist/orders" class="has-nav-icon <?= str_starts_with($curPath, '/vetclinic/receptionist/orders') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
        <span>Orders</span>
      </a>
      <a href="/vetclinic/receptionist/records" class="has-nav-icon <?= str_starts_with($curPath, '/vetclinic/receptionist/records') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line></svg>
        <span>Records</span>
      </a>
      <a href="/vetclinic/receptionist/employees" class="has-nav-icon <?= str_starts_with($curPath, '/vetclinic/receptionist/employees') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
        <span>Employees</span>
      </a>
      <a href="/staff/attendance" class="has-nav-icon <?= str_starts_with($curPath, '/staff/attendance') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
        <span>Attendance</span>
      </a>

  <?php elseif (
      str_starts_with($curPath, '/vetclinic/vet')
      || str_starts_with($curPath, '/vet/clinical')
      || (str_starts_with($curPath, '/staff/attendance') && (
          in_array($activeWorkspaceInterface, ['vetclinic-lead-vet', 'vetclinic-associate-vet', 'vetclinic-vet-nurse', 'vetclinic-vet-assistant'], true)
          || ($activeWorkspaceInterface === '' && !$isSuperAdmin && !$hasBmRole && is_array($switcherCtx) && \App\Services\InterfaceSwitcherService::hasAnyRoleInUnit($switcherCtx, \App\Services\InterfaceSwitcherService::UNIT_VET_CLINIC, ['VETERINARIAN_WORKSPACE', 'VETERINARIAN', 'VETERINARY_NURSE_WORKSPACE', 'NURSE', 'VETERINARY_TECHNICIAN_WORKSPACE', 'TECHNICIAN']))
      ))
  ): ?>
      <?php
        $vetNavTier = 'vet';
        if ($activeWorkspaceInterface === 'vetclinic-vet-assistant') {
            $vetNavTier = 'assistant';
        } elseif ($activeWorkspaceInterface === 'vetclinic-vet-nurse') {
            $vetNavTier = 'nurse';
        } elseif (in_array($activeWorkspaceInterface, ['vetclinic-lead-vet', 'vetclinic-associate-vet'], true)) {
            $vetNavTier = 'vet';
        } elseif (!$isSuperAdmin && is_array($switcherCtx)) {
            if (\App\Services\InterfaceSwitcherService::hasAnyRoleInUnit($switcherCtx, \App\Services\InterfaceSwitcherService::UNIT_VET_CLINIC, ['VETERINARIAN_WORKSPACE', 'VETERINARIAN'])) {
                $vetNavTier = 'vet';
            } elseif (\App\Services\InterfaceSwitcherService::hasAnyRoleInUnit($switcherCtx, \App\Services\InterfaceSwitcherService::UNIT_VET_CLINIC, ['VETERINARY_NURSE_WORKSPACE', 'NURSE'])) {
                $vetNavTier = 'nurse';
            } elseif (\App\Services\InterfaceSwitcherService::hasAnyRoleInUnit($switcherCtx, \App\Services\InterfaceSwitcherService::UNIT_VET_CLINIC, ['VETERINARY_TECHNICIAN_WORKSPACE', 'TECHNICIAN'])) {
                $vetNavTier = 'assistant';
            }
        }
      ?>
      <a href="/vetclinic/vet/overview" class="has-nav-icon <?= ($curPath === '/vetclinic/vet' || str_starts_with($curPath, '/vetclinic/vet/overview')) ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="9" rx="1.5"></rect><rect x="14" y="3" width="7" height="5" rx="1.5"></rect><rect x="14" y="12" width="7" height="9" rx="1.5"></rect><rect x="3" y="16" width="7" height="5" rx="1.5"></rect></svg>
        <span>Overview</span>
      </a>
      <a href="/vetclinic/vet/appointments" class="has-nav-icon <?= (str_starts_with($curPath, '/vetclinic/vet/appointments') || str_starts_with($curPath, '/vet/clinical/walk-ins')) ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
        <span>Appointments</span>
      </a>
      <a href="/vetclinic/vet/patients" class="has-nav-icon <?= str_starts_with($curPath, '/vetclinic/vet/patients') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="4" r="2"></circle><circle cx="18" cy="8" r="2"></circle><circle cx="20" cy="16" r="2"></circle><path d="M9 10a5 5 0 0 1 5 5v3.5a3.5 3.5 0 0 1-6.84 1.045Q6.52 17.48 4.46 16.84A3.5 3.5 0 0 1 5.5 10Z"></path></svg>
        <span>Patients</span>
      </a>
      <?php if ($vetNavTier !== 'assistant'): ?>
      <a href="/vetclinic/vet/medical-records" class="has-nav-icon <?= (str_starts_with($curPath, '/vetclinic/vet/medical-records') || str_starts_with($curPath, '/vet/clinical/consultations')) ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="12" y1="11" x2="12" y2="17"></line><line x1="9" y1="14" x2="15" y2="14"></line></svg>
        <span>Medical Records</span>
      </a>
      <a href="/vetclinic/vet/diagnostics" class="has-nav-icon <?= str_starts_with($curPath, '/vetclinic/vet/diagnostics') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 2v7.527a2 2 0 0 1-.211.896L4.72 20.55a1 1 0 0 0 .9 1.45h12.76a1 1 0 0 0 .9-1.45l-5.069-10.127A2 2 0 0 1 14 9.527V2"></path><path d="M8.5 2h7"></path><path d="M7 16h10"></path></svg>
        <span>Diagnostic Results</span>
      </a>
      <?php endif; ?>
      <?php if ($vetNavTier === 'vet'): ?>
      <a href="/vetclinic/vet/employees" class="has-nav-icon <?= str_starts_with($curPath, '/vetclinic/vet/employees') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
        <span>Employees</span>
      </a>
      <?php endif; ?>
      <a href="/staff/attendance" class="has-nav-icon <?= str_starts_with($curPath, '/staff/attendance') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
        <span>Attendance</span>
      </a>

  <?php elseif (str_starts_with($curPath, '/delivery')): ?>
      <a href="/delivery/orders" class="has-nav-icon <?= str_starts_with($curPath, '/delivery/orders') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="1" y="3" width="15" height="13"></rect><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"></polygon><circle cx="5.5" cy="18.5" r="2.5"></circle><circle cx="18.5" cy="18.5" r="2.5"></circle></svg>
        <span>Deliveries</span>
      </a>
      <a href="/delivery/history" class="has-nav-icon <?= str_starts_with($curPath, '/delivery/history') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
        <span>History</span>
      </a>
      <a href="/delivery/earnings" class="has-nav-icon <?= str_starts_with($curPath, '/delivery/earnings') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="12" y1="1" x2="12" y2="23"></line><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path></svg>
        <span>Earnings</span>
      </a>

  <?php elseif (str_starts_with($curPath, '/staff') || $curPath === '/workspace'): ?>
      <?php
        $isSalonWorkerNav = false;
        if ($currentUnitId === \App\Services\InterfaceSwitcherService::UNIT_GROOMING && is_array($switcherCtx)) {
            if ($isSuperAdmin && ($activeWorkspaceInterface === 'grooming-salon-worker' || str_starts_with($curPath, '/staff/overview') || str_starts_with($curPath, '/staff/appointments'))) {
                $isSalonWorkerNav = true;
            } elseif (\App\Services\InterfaceSwitcherService::hasAnyRoleInUnit(
                $switcherCtx,
                \App\Services\InterfaceSwitcherService::UNIT_GROOMING,
                ['SALON_WORKER']
            )) {
                $isSalonWorkerNav = true;
            }
        }
      ?>
      <?php if ($isSalonWorkerNav): ?>
      <a href="/staff/overview" class="<?= ($curPath === '/staff/overview' || $curPath === '/staff/workspace' || $curPath === '/workspace') ? 'is-current' : '' ?>">Overview</a>
      <a href="/staff/appointments" class="<?= str_starts_with($curPath, '/staff/appointments') ? 'is-current' : '' ?>">Appointments</a>
      <a href="/staff/attendance" class="<?= str_starts_with($curPath, '/staff/attendance') ? 'is-current' : '' ?>">Attendance</a>
      <?php else: ?>
      <a href="/staff/workspace" class="<?= ($curPath === '/staff/workspace' || $curPath === '/workspace') ? 'is-current' : '' ?>">Workspace</a>
      <a href="/staff/attendance" class="<?= str_starts_with($curPath, '/staff/attendance') ? 'is-current' : '' ?>">Attendance</a>
      <?php if ($currentUnitId === \App\Services\InterfaceSwitcherService::UNIT_GROOMING && is_array($switcherCtx) && ($isSuperAdmin || \App\Services\InterfaceSwitcherService::hasAnyRoleInUnit($switcherCtx, \App\Services\InterfaceSwitcherService::UNIT_GROOMING, ['RECEPTIONIST', 'BUSINESS_MANAGER']))): ?>
      <a href="/staff/appointments" class="<?= str_starts_with($curPath, '/staff/appointments') ? 'is-current' : '' ?>">Appointments</a>
      <?php endif; ?>
      <a href="/customer-interface">Customer Interface</a>
      <?php endif; ?>

  <?php elseif ($isEmployeeProfileRoute): ?>
      <?php
        $isProfileSalonWorkerNav = false;
        if (is_array($switcherCtx)) {
            if ($activeWorkspaceInterface === 'grooming-salon-worker') {
                $isProfileSalonWorkerNav = true;
            } elseif (
                !$isSuperAdmin
                && !$isSysAdmin
                && !$hasBmRole
                && $currentUnitId === \App\Services\InterfaceSwitcherService::UNIT_GROOMING
                && \App\Services\InterfaceSwitcherService::hasAnyRoleInUnit(
                    $switcherCtx,
                    \App\Services\InterfaceSwitcherService::UNIT_GROOMING,
                    ['SALON_WORKER']
                )
                && !\App\Services\InterfaceSwitcherService::hasAnyRoleInUnit(
                    $switcherCtx,
                    \App\Services\InterfaceSwitcherService::UNIT_GROOMING,
                    ['RECEPTIONIST']
                )
            ) {
                $isProfileSalonWorkerNav = true;
            }
        }
      ?>
      <?php if ($isProfileSalonWorkerNav): ?>
      <a href="/staff/overview">Overview</a>
      <a href="/staff/appointments">Appointments</a>
      <?php else: ?>
      <a href="/workspace">Back to Workspace</a>
      <?php endif; ?>
  <?php endif; ?>

<?php else: /* Customer / Public navigation */ ?>
  <?php if ($isSignedIn): /* Logged-in Customer interface: Home, Products, Appointments & Orders */ ?>
      <a href="/customer/home" class="has-nav-icon <?= ($curPath === '/customer/home') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path><polyline points="9 22 9 12 15 12 15 22"></polyline></svg>
        <span>Home</span>
      </a>
      <a href="/products" class="has-nav-icon <?= (str_starts_with($curPath, '/products') || str_starts_with($curPath, '/shop')) ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"></path><line x1="3" y1="6" x2="21" y2="6"></line><path d="M16 10a4 4 0 0 1-8 0"></path></svg>
        <span>Shop</span>
      </a>
      <a href="/appointments" class="has-nav-icon <?= str_starts_with($curPath, '/appointments') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
        <span>My Appointments</span>
      </a>
      <a href="/orders" class="has-nav-icon <?= str_starts_with($curPath, '/orders') ? 'is-current' : '' ?>">
        <svg class="nav-item-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
        <span>Orders</span>
      </a>
  <?php else: /* Guest navigation */ ?>
      <a href="/products" class="<?= (str_starts_with($curPath, '/products') || str_starts_with($curPath, '/shop')) ? 'is-current' : '' ?>">Products</a>
      <a href="/services" class="<?= str_starts_with($curPath, '/services') ? 'is-current' : '' ?>">Services</a>
      <a href="/staffs" class="<?= str_starts_with($curPath, '/staffs') ? 'is-current' : '' ?>">Staffs</a>
      <a href="/reviews" class="<?= str_starts_with($curPath, '/reviews') ? 'is-current' : '' ?>">Customer Reviews</a>
  <?php endif; ?>
<?php endif; ?>
    </nav>
  </div>
</header>
<?php if (!$isSignedIn && $curPath === '/' && !$isAuthSignInOrOut && empty($isCalendarView) && empty($isWideWorkspace)): ?>
  <?php require APP_ROOT . '/app/Views/partials/scenic_rails.php'; ?>
<?php endif; ?>
<main id="main">
<?php if (!$isIsolatedChrome && !empty($GLOBALS['_pawcarino_attendance_gate_banner'])): ?>
  <?php $gateBannerMsg = (string)$GLOBALS['_pawcarino_attendance_gate_banner']; ?>
  <dialog id="attendance-gate-modal" class="modal" aria-labelledby="attendance-gate-modal-title">
    <div class="modal-head">
      <h3 id="attendance-gate-modal-title">Operational Actions Restricted</h3>
      <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
    </div>
    <div class="modal-body">
      <p id="attendance-gate-modal-message" style="margin: 0 0 1.25rem; line-height: 1.5;"><?= e($gateBannerMsg) ?></p>
      <div class="row" style="gap: 0.5rem; justify-content: flex-end;">
        <button type="button" class="btn ghost btn-sm" data-modal-close>Close</button>
        <a href="/staff/attendance" class="btn primary btn-sm">Go to Attendance &rarr;</a>
      </div>
    </div>
  </dialog>
  <script>
  (function () {
    var modal = document.getElementById('attendance-gate-modal');
    if (!modal) return;
    var mainEl = document.getElementById('main');
    var lastClickedBtn = null;

    function isExemptAction(actionUrl) {
      if (!actionUrl) return false;
      try {
        var u = new URL(actionUrl, window.location.origin);
        var p = u.pathname;
        return p === '/logout'
          || p === '/switch-interface'
          || p === '/session/context'
          || p === '/profile'
          || p.indexOf('/profile/') === 0
          || p === '/staff/attendance'
          || p.indexOf('/staff/attendance/') === 0;
      } catch (err) {
        return false;
      }
    }

    function shakeAndShow(btn) {
      if (btn && btn.classList) {
        btn.classList.remove('is-gate-shaking');
        void btn.offsetWidth;
        btn.classList.add('is-gate-shaking');
        window.setTimeout(function () {
          btn.classList.remove('is-gate-shaking');
        }, 450);
      }
      window.setTimeout(function () {
        if (typeof modal.showModal === 'function') {
          if (!modal.open) modal.showModal();
        } else {
          modal.setAttribute('open', 'open');
        }
      }, 120);
    }

    if (mainEl) {
      mainEl.addEventListener('click', function (e) {
        var btn = e.target && e.target.closest ? e.target.closest('button, input[type="submit"]') : null;
        if (btn) {
          lastClickedBtn = btn;
        }
      }, true);

      mainEl.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || form.tagName !== 'FORM') return;
        var method = (form.getAttribute('method') || 'get').toLowerCase();
        if (method !== 'post') return;
        if (isExemptAction(form.getAttribute('action') || window.location.pathname)) return;

        e.preventDefault();
        e.stopImmediatePropagation();

        var triggerBtn = e.submitter || lastClickedBtn || form.querySelector('button[type="submit"], button:not([type]), input[type="submit"]');
        shakeAndShow(triggerBtn);
      }, true);
    }
  })();
  </script>
<?php endif; ?>
<?= $content ?>
</main>
<?php
$showCustomerWelcomeToast = false;
if ($isSignedIn && !$inStaffWorkspace && !$isIsolatedChrome && !$isAuthSignInOrOut && \App\Core\Session::get('show_customer_welcome')) {
    \App\Core\Session::forget('show_customer_welcome');
    $showCustomerWelcomeToast = true;
}
?>
<div class="ui-toast-region" data-ui-toast-region aria-live="polite" aria-atomic="false">
<?php if ($showCustomerWelcomeToast): ?>
  <div class="ui-toast is-success" data-server-toast role="status">
    <span class="ui-toast-text">Welcome back, <?= e($customerWelcomeName !== '' ? $customerWelcomeName : 'Customer') ?>!</span>
    <button type="button" class="ui-toast-dismiss" data-toast-dismiss aria-label="Dismiss notification">&times;</button>
  </div>
<?php endif; ?>
<?php foreach ($flashes as [$type, $msg]):
  $toastType = in_array($type, ['success', 'error', 'warn', 'info'], true) ? $type : 'info';
?>
  <div class="ui-toast is-<?= e($toastType) ?>" data-server-toast role="<?= $toastType === 'error' ? 'alert' : 'status' ?>">
    <span class="ui-toast-text"><?= e($msg) ?></span>
    <button type="button" class="ui-toast-dismiss" data-toast-dismiss aria-label="Dismiss notification">&times;</button>
  </div>
<?php endforeach; ?>
</div>
<?php if (!empty($shouldRenderDeliveryAppModal)): ?>
  <?php require __DIR__ . '/partials/_delivery_application_modal.php'; ?>
<?php endif; ?>
<script src="/assets/js/app.js?v=<?= file_exists(APP_ROOT . '/public/assets/js/app.js') ? filemtime(APP_ROOT . '/public/assets/js/app.js') : time() ?>" defer></script>
</body>
</html>
