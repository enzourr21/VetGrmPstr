<?php
declare(strict_types=1);

// PHP built-in server: let it serve existing static files (CSS, JS, images) directly.
if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if ($file !== __DIR__ . '/' && is_file($file)) {
        return false;
    }
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Router;

$r = new Router();

$r->get('/', 'HomeController', 'index');
$r->get('/search', 'HomeController', 'search');
$r->get('/search/suggestions', 'HomeController', 'searchSuggestions');
$r->get('/products', 'ShopController', 'index');
$r->get('/services', 'HomeController', 'services');
$r->get('/staffs', 'HomeController', 'staffs');
$r->get('/reviews', 'HomeController', 'reviews');
$r->post('/reviews', 'HomeController', 'storeReview');

// Authentication & Session Context Switching
$r->get('/login', 'AuthController', 'loginEmailForm');
$r->post('/login', 'AuthController', 'loginPassword');
$r->post('/login/email', 'AuthController', 'loginEmail');
$r->get('/login/password', 'AuthController', 'loginPasswordForm');
$r->post('/login/password', 'AuthController', 'loginPassword');
$r->get('/register', 'AuthController', 'registerEmailForm');
$r->post('/register', 'AuthController', 'registerDetails');
$r->post('/register/email', 'AuthController', 'registerEmail');
$r->get('/register/details', 'AuthController', 'registerDetailsForm');
$r->post('/register/details', 'AuthController', 'registerDetails');
$r->post('/register/otp/send', 'AuthController', 'registerSendOtp');
$r->post('/register/otp/resend', 'AuthController', 'registerResendOtp');
$r->post('/register/otp/verify', 'AuthController', 'registerVerifyOtp');
$r->post('/logout', 'AuthController', 'logout');
$r->get('/invitations/accept', 'InvitationController', 'showAcceptForm');
$r->post('/invitations/accept', 'InvitationController', 'accept');
$r->post('/demo/system-admin', 'AuthController', 'demoSystemAdmin');
$r->post('/demo/super-admin', 'AuthController', 'demoSuperAdmin');
$r->get('/customer-interface', 'AuthController', 'enterCustomerInterface');
$r->get('/workspace', 'AuthController', 'returnToWorkspace');
$r->get('/switch-interface', 'AuthController', 'switchInterface');
$r->post('/switch-interface', 'AuthController', 'switchInterface');
$r->post('/session/context', 'AuthController', 'switchContext');

// Profile + pets
$r->get('/profile', 'ProfileController', 'show');
$r->post('/profile', 'ProfileController', 'update');
$r->post('/profile/wallets', 'ProfileController', 'updateWallets');
$r->get('/pets', 'PetController', 'index');
$r->get('/pets/new', 'PetController', 'create');
$r->post('/pets', 'PetController', 'store');
$r->get('/pets/{id}/edit', 'PetController', 'edit');
$r->post('/pets/{id}', 'PetController', 'update');

// Customer Veterinary Clinic Consultations & Digital Rx / Discharge (Stage 3)
$r->get('/pets/{id}/consultations', 'CustomerClinicalController', 'petConsultations');
$r->get('/customer/consultations/{id}', 'CustomerClinicalController', 'showConsultation');
$r->get('/customer/consultations/{id}/discharge-summary', 'CustomerClinicalController', 'customerDischargeSummary');
$r->get('/customer/consultations/{id}/digital-rx/download', 'CustomerClinicalController', 'customerDigitalRxPdf');

// Grooming appointments (customer)
$r->get('/appointments', 'AppointmentController', 'index');
$r->get('/appointments/new', 'AppointmentController', 'create');
$r->post('/appointments', 'AppointmentController', 'store');
$r->get('/appointments/{id}', 'AppointmentController', 'show');
$r->post('/appointments/{id}/accept-proposal', 'AppointmentController', 'acceptProposal');
$r->post('/appointments/{id}/propose-schedule', 'AppointmentController', 'proposeSchedule');
$r->post('/appointments/{id}/cancel', 'AppointmentController', 'cancel');

// Shop, carts, orders
$r->get('/shop', 'ShopController', 'index');
$r->get('/shop/{bu}', 'ShopController', 'catalog');
$r->get('/shop/{bu}/product/{id}', 'ShopController', 'product');
$r->get('/cart', 'CartController', 'index');
$r->post('/cart/{bu}/add', 'CartController', 'add');
$r->post('/cart/{bu}/save', 'CartController', 'save');
$r->post('/cart/{bu}/clear', 'CartController', 'clear');
$r->post('/cart/{bu}/update', 'CartController', 'update');
$r->post('/cart/{bu}/remove', 'CartController', 'remove');
$r->get('/checkout/{bu}', 'OrderController', 'checkout');
$r->post('/checkout/{bu}', 'OrderController', 'place');
$r->get('/checkout/attempts/{id}', 'OrderController', 'checkoutSession');
$r->post('/checkout/attempts/{id}/resume', 'OrderController', 'resumeSimulatedPayment');
$r->post('/checkout/attempts/{id}/cancel', 'OrderController', 'cancelCheckoutHold');
$r->get('/orders', 'OrderController', 'index');
$r->get('/orders/{id}', 'OrderController', 'show');
$r->get('/payments/simulate/{token}', 'PaymentSimulationController', 'show');
$r->post('/payments/simulate/{token}/complete', 'PaymentSimulationController', 'complete');
$r->post('/payments/simulate/{token}/cancel', 'PaymentSimulationController', 'cancel');

// Staff & Employee Workspace
$r->get('/staff/login', 'StaffController', 'loginForm');
$r->post('/staff/login', 'StaffController', 'login');
$r->get('/staff/workspace', 'StaffController', 'workspace');
$r->get('/staff/overview', 'StaffController', 'workspace');
$r->get('/staff/attendance', 'AttendanceController', 'myAttendance');
$r->post('/staff/attendance/request', 'AttendanceController', 'submitRequest');
$r->post('/staff/attendance/checkout', 'AttendanceController', 'blockSelfCheckOut');
$r->post('/staff/attendance/check-out', 'AttendanceController', 'blockSelfCheckOut');
$r->post('/staff/inventory-access', 'StaffController', 'redeemInventoryKey');
$r->post('/staff/inventory-access/exit', 'StaffController', 'exitInventoryAccess');
$r->get('/staff/appointments', 'StaffController', 'appointments');
$r->get('/staff/appointments/{id}', 'StaffController', 'appointment');
$r->post('/staff/appointments/{id}/status', 'StaffController', 'setStatus');
$r->post('/staff/appointments/{id}/start', 'StaffController', 'startAppointment');
$r->post('/staff/appointments/{id}/complete', 'StaffController', 'completeAppointment');
$r->post('/staff/appointments/{id}/cancel', 'StaffController', 'cancelAppointment');
$r->post('/staff/appointments/{id}/reassign', 'StaffController', 'reassignAppointment');

// Business Manager Interface
$r->get('/manager', 'ManagerController', 'dashboard');
$r->get('/manager/overview', 'ManagerController', 'dashboard');
$r->get('/manager/units/{id}', 'ManagerController', 'dashboard');
$r->get('/manager/units/{id}/overview', 'ManagerController', 'dashboard');
$r->get('/manager/appointments', 'ManagerController', 'appointments');
$r->get('/manager/units/{id}/appointments', 'ManagerController', 'appointments');
$r->post('/manager/appointments/{id}/reassign', 'ManagerController', 'reassignAppointment');
$r->post('/manager/appointments/{id}/cancel', 'ManagerController', 'cancelAppointment');
$r->post('/manager/appointments/{id}/status', 'ManagerController', 'updateAppointmentStatus');
$r->post('/manager/appointments/{id}/complete', 'ManagerController', 'completeAppointment');
$r->get('/manager/services', 'ManagerController', 'services');
$r->get('/manager/units/{id}/services', 'ManagerController', 'services');
$r->get('/manager/services/suggestions', 'ManagerController', 'serviceSuggestions');
$r->get('/manager/units/{id}/services/suggestions', 'ManagerController', 'serviceSuggestions');
$r->post('/manager/services', 'ManagerController', 'storeService');
$r->post('/manager/units/{id}/services', 'ManagerController', 'storeService');
$r->post('/manager/services/{id}/update', 'ManagerController', 'updateService');
$r->post('/manager/services/{id}', 'ManagerController', 'updateService');
$r->post('/manager/units/{unit_id}/services/{id}/update', 'ManagerController', 'updateServiceUnit');
$r->post('/manager/units/{unit_id}/services/{id}', 'ManagerController', 'updateServiceUnit');
$r->post('/manager/services/{id}/status', 'ManagerController', 'toggleServiceStatus');
$r->post('/manager/services/{id}/toggle-status', 'ManagerController', 'toggleServiceStatus');
$r->post('/manager/services/{id}/delete', 'ManagerController', 'blockHardDelete');
$r->post('/manager/units/{unit_id}/services/{id}/status', 'ManagerController', 'toggleServiceStatusUnit');
$r->post('/manager/units/{unit_id}/services/{id}/toggle-status', 'ManagerController', 'toggleServiceStatusUnit');
$r->post('/manager/units/{unit_id}/services/{id}/delete', 'ManagerController', 'blockHardDelete');
$r->get('/manager/sales', 'ManagerController', 'sales');
$r->get('/manager/units/{id}/sales', 'ManagerController', 'sales');
$r->get('/manager/refunds', 'ManagerController', 'refunds');
$r->get('/manager/units/{id}/refunds', 'ManagerController', 'refunds');
$r->get('/manager/remittances', 'ManagerController', 'remittances');
$r->get('/manager/units/{id}/remittances', 'ManagerController', 'remittances');
$r->post('/manager/remittances/allocations/{id}/receive', 'ManagerController', 'receiveRemittanceAllocation');
$r->post('/manager/units/{unit_id}/remittances/allocations/{id}/receive', 'ManagerController', 'receiveRemittanceAllocationUnit');
$r->post('/manager/remittances/orders/{id}/receive', 'ManagerController', 'receiveOnlineOrderRemittance');
$r->post('/manager/units/{unit_id}/remittances/orders/{id}/receive', 'ManagerController', 'receiveOnlineOrderRemittanceUnit');
$r->get('/manager/orders', 'ManagerController', 'orders');
$r->get('/manager/units/{id}/orders', 'ManagerController', 'orders');
$r->post('/manager/orders/{id}/remove-void', 'ManagerController', 'removeVoidedOrder');
$r->post('/manager/units/{unit_id}/orders/{id}/remove-void', 'ManagerController', 'removeVoidedOrderUnit');
$r->post('/manager/refunds/{id}/approve', 'ManagerController', 'approveRefund');
$r->post('/manager/refunds/{id}/reject', 'ManagerController', 'rejectRefund');
$r->post('/manager/sales/refunds/{id}/approve', 'ManagerController', 'approveRefund');
$r->post('/manager/sales/refunds/{id}/reject', 'ManagerController', 'rejectRefund');
$r->post('/manager/units/{id}/sales/refunds/{ref_id}/approve', 'ManagerController', 'approveRefundUnit');
$r->post('/manager/units/{id}/sales/refunds/{ref_id}/reject', 'ManagerController', 'rejectRefundUnit');
$r->get('/manager/products', 'ManagerController', 'products');
$r->get('/manager/units/{id}/products', 'ManagerController', 'products');
$r->get('/manager/products/catalog', 'ManagerController', 'browseGlobalCatalog');
$r->get('/manager/units/{id}/products/catalog', 'ManagerController', 'browseGlobalCatalog');
$r->get('/manager/products/suggestions', 'ManagerController', 'productSuggestions');
$r->get('/manager/units/{id}/products/suggestions', 'ManagerController', 'productSuggestions');
$r->post('/manager/products', 'ManagerController', 'storeProduct');
$r->post('/manager/units/{id}/products', 'ManagerController', 'storeProduct');
$r->post('/manager/products/{id}/update', 'ManagerController', 'updateProduct');
$r->post('/manager/products/{id}/status', 'ManagerController', 'toggleProductStatus');
$r->post('/manager/products/{id}/delete', 'ManagerController', 'blockHardDelete');
$r->post('/manager/units/{id}/products/{bp_id}/status', 'ManagerController', 'toggleProductStatusUnit');
$r->post('/manager/units/{id}/products/{bp_id}/delete', 'ManagerController', 'blockHardDelete');
$r->get('/manager/inventory', 'ManagerController', 'inventory');
$r->get('/manager/units/{id}/inventory', 'ManagerController', 'inventory');
$r->post('/manager/inventory/generate-key', 'ManagerController', 'generateInventoryKey');
$r->post('/manager/units/{id}/inventory/generate-key', 'ManagerController', 'generateInventoryKey');
$r->post('/manager/inventory/revoke-key', 'ManagerController', 'revokeInventoryKey');
$r->post('/manager/units/{id}/inventory/revoke-key', 'ManagerController', 'revokeInventoryKey');
$r->post('/manager/inventory/adjust', 'ManagerController', 'adjustStock');
$r->post('/manager/units/{id}/inventory/adjust', 'ManagerController', 'adjustStock');
$r->post('/manager/inventory/purchase-orders', 'ManagerController', 'storePurchaseOrder');
$r->post('/manager/units/{id}/inventory/purchase-orders', 'ManagerController', 'storePurchaseOrder');
$r->post('/manager/inventory/purchase-orders/{id}/receive', 'ManagerController', 'receiveStock');
$r->post('/manager/inventory/purchase-order-requests', 'ManagerController', 'storePurchaseOrderRequest');
$r->post('/manager/units/{id}/inventory/purchase-order-requests', 'ManagerController', 'storePurchaseOrderRequest');
$r->post('/manager/inventory/purchase-order-requests/{id}/review', 'ManagerController', 'reviewPurchaseOrderRequest');
$r->post('/manager/units/{unit_id}/inventory/purchase-order-requests/{id}/review', 'ManagerController', 'reviewPurchaseOrderRequest');
$r->get('/manager/employees', 'ManagerController', 'employees');
$r->get('/manager/units/{id}/employees', 'ManagerController', 'employees');
$r->post('/manager/employees', 'ManagerController', 'storeEmployee');
$r->post('/manager/units/{id}/employees', 'ManagerController', 'storeEmployee');
$r->post('/manager/employees/{id}/status', 'ManagerController', 'updateEmployeeStatus');
$r->post('/manager/units/{unit_id}/employees/{id}/status', 'ManagerController', 'updateEmployeeStatusUnit');
$r->post('/manager/employees/{id}/delete', 'ManagerController', 'blockHardDelete');
$r->post('/manager/units/{unit_id}/employees/{id}/delete', 'ManagerController', 'blockHardDelete');
$r->get('/manager/employees/eligible-customers', 'ManagerController', 'searchEligibleCustomers');
$r->get('/manager/units/{id}/employees/eligible-customers', 'ManagerController', 'searchEligibleCustomers');
$r->post('/manager/employees/assign-existing', 'ManagerController', 'assignExistingCustomer');
$r->post('/manager/units/{id}/employees/assign-existing', 'ManagerController', 'assignExistingCustomer');
$r->post('/manager/invitations/{id}/resend', 'ManagerController', 'resendEmployeeInvitation');
$r->post('/manager/units/{unit_id}/invitations/{id}/resend', 'ManagerController', 'resendEmployeeInvitationUnit');
$r->post('/manager/invitations/{id}/revoke', 'ManagerController', 'revokeEmployeeInvitation');
$r->post('/manager/units/{unit_id}/invitations/{id}/revoke', 'ManagerController', 'revokeEmployeeInvitationUnit');
$r->get('/manager/employees/suggestions', 'ManagerController', 'employeeSuggestions');
$r->get('/manager/units/{id}/employees/suggestions', 'ManagerController', 'employeeSuggestions');
$r->get('/manager/attendance', 'AttendanceController', 'managerDashboard');
$r->get('/manager/units/{id}/attendance', 'AttendanceController', 'managerDashboard');
$r->post('/manager/attendance/requests/{id}/approve', 'AttendanceController', 'approveRequest');
$r->post('/manager/units/{unit_id}/attendance/requests/{id}/approve', 'AttendanceController', 'approveRequestUnit');
$r->post('/manager/attendance/requests/{id}/reject', 'AttendanceController', 'rejectRequest');
$r->post('/manager/units/{unit_id}/attendance/requests/{id}/reject', 'AttendanceController', 'rejectRequestUnit');
$r->post('/manager/attendance/self-confirm', 'AttendanceController', 'confirmOwnAttendance');
$r->post('/manager/units/{unit_id}/attendance/self-confirm', 'AttendanceController', 'confirmOwnAttendanceUnit');
$r->post('/manager/attendance/{id}/early-checkout', 'AttendanceController', 'earlyCheckOut');
$r->post('/manager/units/{unit_id}/attendance/{id}/early-checkout', 'AttendanceController', 'earlyCheckOutUnit');
$r->post('/manager/attendance/{id}/undo-checkout', 'AttendanceController', 'undoCheckOut');
$r->post('/manager/units/{unit_id}/attendance/{id}/undo-checkout', 'AttendanceController', 'undoCheckOutUnit');
$r->get('/manager/medical-records', 'ManagerController', 'medicalRecords');
$r->get('/manager/units/{id}/medical-records', 'ManagerController', 'medicalRecords');
$r->get('/manager/medical-records/{id}', 'ManagerController', 'showMedicalRecord');
$r->get('/manager/units/{id}/medical-records/{rec_id}', 'ManagerController', 'showMedicalRecord');
$r->get('/manager/settings', 'ManagerController', 'settings');
$r->get('/manager/units/{id}/settings', 'ManagerController', 'settings');
$r->post('/manager/settings/profile', 'ManagerController', 'updateProfile');
$r->post('/manager/units/{id}/settings/profile', 'ManagerController', 'updateProfile');
$r->post('/manager/settings/hours', 'ManagerController', 'updateOperatingHours');
$r->post('/manager/units/{id}/settings/hours', 'ManagerController', 'updateOperatingHours');
$r->post('/manager/settings/send-otp', 'ManagerController', 'sendOtp');
$r->post('/manager/units/{id}/settings/send-otp', 'ManagerController', 'sendOtp');
$r->post('/manager/settings/verify-otp', 'ManagerController', 'verifyOtp');
$r->post('/manager/units/{id}/settings/verify-otp', 'ManagerController', 'verifyOtp');
$r->post('/manager/settings/payment', 'ManagerController', 'updatePaymentSettings');
$r->post('/manager/units/{id}/settings/payment', 'ManagerController', 'updatePaymentSettings');
$r->post('/manager/settings/overlap', 'ManagerController', 'updateOverlapSettings');
$r->post('/manager/units/{id}/settings/overlap', 'ManagerController', 'updateOverlapSettings');

// Pet Store Receptionist Interface
$r->get('/petstore/receptionist', 'PetStoreReceptionistController', 'sales');
$r->get('/petstore/receptionist/overview', 'PetStoreReceptionistController', 'sales');
$r->post('/petstore/receptionist/overview', 'PetStoreReceptionistController', 'createSale');
$r->get('/petstore/receptionist/sales', 'PetStoreReceptionistController', 'sales');
$r->post('/petstore/receptionist/sales', 'PetStoreReceptionistController', 'createSale');
$r->get('/petstore/receptionist/customers/search', 'PetStoreReceptionistController', 'searchCustomers');
$r->get('/petstore/receptionist/products/search', 'PetStoreReceptionistController', 'searchProducts');
$r->get('/petstore/receptionist/orders', 'PetStoreReceptionistController', 'orders');
$r->get('/petstore/receptionist/orders/{id}', 'PetStoreReceptionistController', 'showOrder');
$r->post('/petstore/receptionist/orders/{id}/status', 'PetStoreReceptionistController', 'updatePickupStatus');
$r->post('/petstore/receptionist/orders/{id}/collect-cod', 'PetStoreReceptionistController', 'collectPickupCod');
$r->post('/petstore/receptionist/orders/{id}/delivery-status', 'PetStoreReceptionistController', 'updateDeliveryStatus');
$r->post('/petstore/receptionist/orders/{id}/reschedule', 'PetStoreReceptionistController', 'rescheduleDelivery');
$r->post('/petstore/receptionist/orders/{id}/remove-void', 'PetStoreReceptionistController', 'removeVoidedOrder');
$r->post('/petstore/receptionist/orders/{id}/cancel', 'PetStoreReceptionistController', 'cancelOrder');
$r->post('/petstore/receptionist/orders/{id}/cancel-refund-request', 'PetStoreReceptionistController', 'requestPaidOrderCancellation');
$r->get('/petstore/receptionist/remittances', 'PetStoreReceptionistController', 'remittances');
$r->post('/petstore/receptionist/remittances/allocations/{id}/receive', 'PetStoreReceptionistController', 'receiveRemittanceAllocation');
$r->get('/petstore/receptionist/employees', 'PetStoreReceptionistController', 'employees');
$r->get('/petstore/receptionist/employees/suggestions', 'PetStoreReceptionistController', 'employeeSuggestions');

// Pet Store Delivery Personnel Interface
$r->get('/delivery/orders', 'DeliveryController', 'orders');
$r->get('/delivery/remittances', 'DeliveryController', 'remittances');
$r->get('/delivery/employees', 'DeliveryController', 'employees');
$r->get('/delivery/employees/suggestions', 'DeliveryController', 'employeeSuggestions');
$r->post('/delivery/orders/{id}/dispatch', 'DeliveryController', 'dispatch');
$r->post('/delivery/orders/{id}/redispatch', 'DeliveryController', 'redispatch');
$r->post('/delivery/orders/{id}/complete', 'DeliveryController', 'complete');
$r->post('/delivery/orders/{id}/collect-cod', 'DeliveryController', 'collectCod');
$r->post('/delivery/orders/{id}/fail', 'DeliveryController', 'fail');
$r->post('/delivery/remittances', 'DeliveryController', 'submitRemittance');

// Grooming Services Receptionist Interface
$r->get('/grooming/receptionist', 'GroomingReceptionistController', 'overview');
$r->get('/grooming/receptionist/overview', 'GroomingReceptionistController', 'overview');
$r->get('/grooming/receptionist/appointments', 'GroomingReceptionistController', 'appointments');
$r->post('/grooming/receptionist/appointments/requests/{id}/accept', 'GroomingReceptionistController', 'acceptRequest');
$r->post('/grooming/receptionist/appointments/requests/{id}/propose', 'GroomingReceptionistController', 'proposeSchedule');
$r->post('/grooming/receptionist/appointments/requests/{id}/reject', 'GroomingReceptionistController', 'rejectRequest');
$r->post('/grooming/receptionist/appointments/{id}/cancel', 'GroomingReceptionistController', 'cancelAppointment');
$r->post('/grooming/receptionist/appointments/walk-in', 'GroomingReceptionistController', 'createWalkIn');
$r->get('/grooming/receptionist/customers/search', 'GroomingReceptionistController', 'searchCustomers');
$r->get('/grooming/receptionist/customers/{id}/pets', 'GroomingReceptionistController', 'customerPets');
$r->get('/grooming/receptionist/billing', 'GroomingReceptionistController', 'billing');
$r->get('/grooming/receptionist/billing/search-appointments', 'GroomingReceptionistController', 'searchBillingAppointments');
$r->get('/grooming/receptionist/billing/appointments/{id}', 'GroomingReceptionistController', 'billingAppointmentDetails');
$r->get('/grooming/receptionist/billing/appointments/{id}/receipt', 'GroomingReceptionistController', 'receipt');
$r->get('/grooming/receptionist/billing/appointments/{id}/invoice', 'GroomingReceptionistController', 'receipt');
$r->post('/grooming/receptionist/billing/settle', 'GroomingReceptionistController', 'settleBilling');
$r->get('/grooming/receptionist/records', 'GroomingReceptionistController', 'records');
$r->get('/grooming/receptionist/records/{id}', 'GroomingReceptionistController', 'recordDetails');
$r->get('/grooming/receptionist/employees', 'GroomingReceptionistController', 'employees');

// Veterinary Clinic Receptionist Interface
$r->get('/vetclinic/receptionist', 'VetClinicReceptionistController', 'overview');
$r->get('/vetclinic/receptionist/overview', 'VetClinicReceptionistController', 'overview');
$r->get('/vetclinic/receptionist/appointments', 'VetClinicReceptionistController', 'appointments');
$r->post('/vetclinic/receptionist/appointments/requests/{id}/accept', 'VetClinicReceptionistController', 'acceptRequest');
$r->post('/vetclinic/receptionist/appointments/requests/{id}/propose', 'VetClinicReceptionistController', 'proposeSchedule');
$r->post('/vetclinic/receptionist/appointments/requests/{id}/reject', 'VetClinicReceptionistController', 'rejectRequest');
$r->post('/vetclinic/receptionist/appointments/walk-in', 'VetClinicReceptionistController', 'createWalkIn');
$r->post('/vetclinic/receptionist/appointments/walk-ins/{id}/cancel', 'VetClinicReceptionistController', 'cancelWalkIn');
$r->get('/vetclinic/receptionist/customers/search', 'VetClinicReceptionistController', 'searchCustomers');
$r->get('/vetclinic/receptionist/customers/{id}/pets', 'VetClinicReceptionistController', 'customerPets');
$r->get('/vetclinic/receptionist/billing', 'VetClinicReceptionistController', 'billing');
$r->get('/vetclinic/receptionist/billing/search-appointments', 'VetClinicReceptionistController', 'searchBillingAppointments');
$r->get('/vetclinic/receptionist/billing/appointments/{id}', 'VetClinicReceptionistController', 'billingAppointmentDetails');
$r->post('/vetclinic/receptionist/billing/appointments/{id}/draft', 'VetClinicReceptionistController', 'saveBillingDraft');
$r->get('/vetclinic/receptionist/billing/appointments/{id}/receipt', 'VetClinicReceptionistController', 'billingReceipt');
$r->post('/vetclinic/receptionist/billing/settle', 'VetClinicReceptionistController', 'settleBilling');
$r->get('/vetclinic/receptionist/records', 'VetClinicReceptionistController', 'records');
$r->get('/vetclinic/receptionist/records/{id}', 'VetClinicReceptionistController', 'recordDetails');
$r->get('/vetclinic/receptionist/employees', 'VetClinicReceptionistController', 'employees');

// Veterinary Clinic Veterinarian Workspace (shared identically by Lead Vet & Associate Vet)
$r->get('/vetclinic/vet', 'VeterinarianController', 'overview');
$r->get('/vetclinic/vet/overview', 'VeterinarianController', 'overview');
$r->get('/vetclinic/vet/appointments', 'VeterinarianController', 'appointments');
$r->get('/vetclinic/vet/appointments/{id}/modal-data', 'VeterinarianController', 'appointmentModalData');
$r->post('/vetclinic/vet/appointments/{id}/start-consultation', 'VeterinarianController', 'startConsultationFromModal');
$r->get('/vetclinic/vet/appointments/{id}', 'VeterinarianController', 'appointmentDetail');
$r->post('/vetclinic/vet/appointments/{id}/status', 'VeterinarianController', 'updateAppointmentStatus');
$r->get('/vetclinic/vet/patients', 'VeterinarianController', 'patients');
$r->get('/vetclinic/vet/patients/search', 'VeterinarianController', 'searchPatients');
$r->get('/vetclinic/vet/patients/{id}', 'VeterinarianController', 'patientDetail');
$r->get('/vetclinic/vet/medical-records', 'VeterinarianController', 'medicalRecords');
$r->get('/vetclinic/vet/medical-records/new', 'VeterinarianController', 'newMedicalRecord');
$r->post('/vetclinic/vet/medical-records', 'VeterinarianController', 'createMedicalRecord');
$r->get('/vetclinic/vet/medical-records/{id}', 'VeterinarianController', 'medicalRecordDetail');
$r->post('/vetclinic/vet/medical-records/{id}/save', 'VeterinarianController', 'saveMedicalRecord');
$r->post('/vetclinic/vet/medical-records/{id}/finalize', 'VeterinarianController', 'finalizeMedicalRecord');
$r->post('/vetclinic/vet/medical-records/{id}/revise', 'VeterinarianController', 'reviseMedicalRecord');
$r->post('/vetclinic/vet/medical-records/{id}/diagnostics', 'VeterinarianController', 'orderDiagnostic');
$r->post('/vetclinic/vet/medical-records/{id}/treatments', 'VeterinarianController', 'addTreatment');
$r->post('/vetclinic/vet/medical-records/{id}/prescriptions', 'VeterinarianController', 'issuePrescription');
$r->get('/vetclinic/vet/diagnostics', 'VeterinarianController', 'diagnostics');
$r->post('/vetclinic/vet/diagnostics/{id}/result', 'VeterinarianController', 'saveDiagnosticResult');
$r->get('/vetclinic/vet/prescriptions', 'VeterinarianController', 'prescriptions');
$r->post('/vetclinic/vet/prescriptions/{id}/status', 'VeterinarianController', 'updatePrescriptionStatus');
$r->get('/vetclinic/vet/employees', 'VeterinarianController', 'employees');
$r->post('/vetclinic/vet/open-active-chart', 'VeterinarianController', 'openActiveChart');

// Veterinary Clinic 6-Section Clinical Workflow (Stage 2 Staff Routes — Unit 2)
$r->get('/vet/clinical/settings', 'VetClinicalWorkflowController', 'settings');
$r->post('/vet/clinical/settings', 'VetClinicalWorkflowController', 'updateSettings');
$r->get('/vet/clinical/pending-followup', 'VetClinicalWorkflowController', 'pendingFollowUp');
$r->get('/vet/clinical/walk-ins', 'VetClinicalWorkflowController', 'walkInQueue');
$r->post('/vet/clinical/walk-ins/{id}/start-intake', 'VetClinicalWorkflowController', 'startWalkInIntake');
$r->post('/vet/clinical/walk-ins/{id}/claim', 'VetClinicalWorkflowController', 'claimWalkIn');
$r->post('/vet/clinical/consultations/start', 'VetClinicalWorkflowController', 'startConsultation');
$r->get('/vet/clinical/consultations/{id}', 'VetClinicalWorkflowController', 'showConsultation');
$r->post('/vet/clinical/encounters/{id}/intake', 'VetClinicalWorkflowController', 'saveIntake');
$r->post('/vet/clinical/encounters/{id}/exam', 'VetClinicalWorkflowController', 'saveVetExam');
$r->post('/vet/clinical/consultations/{id}/assessment', 'VetClinicalWorkflowController', 'recordAssessment');
$r->post('/vet/clinical/consultations/{id}/treatments', 'VetClinicalWorkflowController', 'addTreatment');
$r->post('/vet/clinical/consultations/{id}/diagnostics', 'VetClinicalWorkflowController', 'orderDiagnostic');
$r->post('/vet/clinical/consultations/{id}/reports/upload', 'VetClinicalWorkflowController', 'uploadReport');
$r->post('/vet/clinical/reports/{id}/supersede', 'VetClinicalWorkflowController', 'supersedeReport');
$r->get('/vet/clinical/reports/{id}/download', 'VetClinicalWorkflowController', 'downloadReport');
$r->post('/vet/clinical/diagnostics/{id}/interpret', 'VetClinicalWorkflowController', 'interpretDiagnostic');
$r->post('/vet/clinical/diagnostics/{id}/cancel', 'VetClinicalWorkflowController', 'cancelDiagnostic');
$r->post('/vet/clinical/diagnostics/{id}/abnormal', 'VetClinicalWorkflowController', 'toggleDiagnosticAbnormal');
$r->post('/vet/clinical/consultations/{id}/discharge', 'VetClinicalWorkflowController', 'saveDischarge');
$r->post('/vet/clinical/consultations/{id}/prescriptions', 'VetClinicalWorkflowController', 'issuePrescription');
$r->post('/vet/clinical/consultations/{id}/prescriptions/{rxId}/update', 'VetClinicalWorkflowController', 'updatePrescription');
$r->post('/vet/clinical/consultations/{id}/prescriptions/{rxId}/delete', 'VetClinicalWorkflowController', 'deletePrescription');
$r->post('/vet/clinical/prescriptions/{id}/collection', 'VetClinicalWorkflowController', 'updatePrescriptionCollection');
$r->post('/vet/clinical/consultations/{id}/care-track', 'VetClinicalWorkflowController', 'switchCareTrack');
$r->post('/vet/clinical/consultations/{id}/hold', 'VetClinicalWorkflowController', 'holdForLabResults');
$r->post('/vet/clinical/consultations/{id}/finalize', 'VetClinicalWorkflowController', 'finalizeConsultation');
$r->post('/vet/clinical/consultations/{id}/addendum', 'VetClinicalWorkflowController', 'addPostFinalizationAddendum');
$r->post('/vet/clinical/consultations/{id}/close-incomplete', 'VetClinicalWorkflowController', 'closeIncomplete');
$r->post('/vet/clinical/consultations/{id}/reopen', 'VetClinicalWorkflowController', 'reopenClosedIncomplete');
$r->get('/vet/clinical/consultations/{id}/discharge-summary', 'CustomerClinicalController', 'staffDischargeSummary');

// System Administrator Interface (Business-Unit Scoped)
$r->get('/sysadmin', 'SysAdminController', 'dashboard');
$r->get('/sysadmin/units/{id}', 'SysAdminController', 'dashboard');
$r->get('/sysadmin/employees', 'SysAdminController', 'employees');
$r->post('/sysadmin/employees', 'SysAdminController', 'storeEmployee');
$r->get('/sysadmin/employees/eligible-customers', 'SysAdminController', 'searchEligibleCustomers');
$r->post('/sysadmin/employees/assign-existing', 'SysAdminController', 'assignExistingCustomer');
$r->get('/sysadmin/units/{id}/employees', 'SysAdminController', 'employees');
$r->post('/sysadmin/units/{id}/employees', 'SysAdminController', 'storeEmployee');
$r->get('/sysadmin/units/{id}/employees/eligible-customers', 'SysAdminController', 'searchEligibleCustomers');
$r->post('/sysadmin/units/{id}/employees/assign-existing', 'SysAdminController', 'assignExistingCustomer');
$r->post('/sysadmin/employees/{id}/roles', 'SysAdminController', 'updateEmployeeRoles');
$r->post('/sysadmin/employees/{id}/status', 'SysAdminController', 'updateEmployeeStatus');
$r->post('/sysadmin/employees/{id}/position', 'SysAdminController', 'updateEmployeePosition');
$r->post('/sysadmin/invitations/{id}/resend', 'SysAdminController', 'resendEmployeeInvitation');
$r->post('/sysadmin/invitations/{id}/revoke', 'SysAdminController', 'revokeEmployeeInvitation');
$r->get('/sysadmin/activity', 'SysAdminController', 'activity');
$r->get('/sysadmin/units/{id}/activity', 'SysAdminController', 'activity');
$r->get('/sysadmin/positions', 'SysAdminController', 'positions');
$r->post('/sysadmin/positions', 'SysAdminController', 'storePosition');
$r->get('/sysadmin/units/{id}/positions', 'SysAdminController', 'positions');
$r->post('/sysadmin/units/{id}/positions', 'SysAdminController', 'storePosition');
$r->post('/sysadmin/positions/{id}/toggle', 'SysAdminController', 'togglePosition');
$r->get('/sysadmin/roles', 'SysAdminController', 'roles');
$r->get('/sysadmin/units/{id}/roles', 'SysAdminController', 'roles');

// Global System Administrator Interface (System-Wide)
$r->get('/system-admin', 'SuperAdminController', 'dashboard');
$r->get('/system-admin/business-units', 'SuperAdminController', 'businessUnits');
$r->get('/system-admin/administrators', 'SuperAdminController', 'systemAdmins');
$r->post('/system-admin/administrators', 'SuperAdminController', 'storeSystemAdmin');
$r->get('/system-admin/system-admins', 'SuperAdminController', 'systemAdmins');
$r->post('/system-admin/system-admins', 'SuperAdminController', 'storeSystemAdmin');
$r->get('/system-admin/employees', 'SuperAdminController', 'employees');
$r->post('/system-admin/employees', 'SuperAdminController', 'storeEmployee');
$r->post('/system-admin/accounts/{id}/status', 'SuperAdminController', 'updateAccountStatus');
$r->get('/system-admin/roles', 'SuperAdminController', 'roles');
$r->get('/system-admin/activity', 'SuperAdminController', 'activity');

// Legacy route aliases for Global System Administrator Portal
$r->get('/super-admin', 'SuperAdminController', 'dashboard');
$r->get('/super-admin/business-units', 'SuperAdminController', 'businessUnits');
$r->get('/super-admin/system-admins', 'SuperAdminController', 'systemAdmins');
$r->post('/super-admin/system-admins', 'SuperAdminController', 'storeSystemAdmin');
$r->get('/super-admin/employees', 'SuperAdminController', 'employees');
$r->post('/super-admin/employees', 'SuperAdminController', 'storeEmployee');
$r->post('/super-admin/accounts/{id}/status', 'SuperAdminController', 'updateAccountStatus');
$r->get('/super-admin/roles', 'SuperAdminController', 'roles');
$r->get('/super-admin/activity', 'SuperAdminController', 'activity');

$r->dispatch($_SERVER['REQUEST_URI'] ?? '/', $_SERVER['REQUEST_METHOD'] ?? 'GET');
