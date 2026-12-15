<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Session;
use App\Models\Units;
use App\Services\BookingProposalService;
use App\Services\GroomingWorkflowService;

final class AppointmentController extends Controller
{
    public function index(): void
    {
        [, $cid] = $this->requireCustomer();
        BookingProposalService::reconcileExpiredProposals($this->db);
        $s = $this->db->prepare('SELECT a.appointment_id, a.business_unit_id, a.appointment_type, a.preferred_date, a.preferred_time, a.appointment_begin, a.proposed_start_at, a.proposal_expires_at, a.counter_proposal_count, a.expiration_reason, a.created_at, st.status_name, bu.business_unit_name,
                (SELECT GROUP_CONCAT(DISTINCT p.pet_name ORDER BY p.pet_name SEPARATOR ", ") FROM appointment_pet ap JOIN pet p ON p.pet_id=ap.pet_id WHERE ap.appointment_id=a.appointment_id) AS pets
            FROM appointment a
            JOIN appointment_status st ON st.appointment_status_id=a.appointment_status_id
            JOIN business_unit bu ON bu.business_unit_id=a.business_unit_id
            WHERE a.customer_id=? ORDER BY a.created_at DESC, a.appointment_id DESC');
        $s->execute([$cid]);
        $allRows = $s->fetchAll();

        $clinicRows = [];
        $groomingRows = [];
        foreach ($allRows as $row) {
            $type = strtolower((string)($row['appointment_type'] ?? ''));
            $buId = (int)($row['business_unit_id'] ?? 0);
            if ($type === 'medical' || $buId === 2) {
                $clinicRows[] = $row;
            } else {
                $groomingRows[] = $row;
            }
        }

        $requestedTab = strtolower(trim((string)($_GET['tab'] ?? '')));
        if ($requestedTab === 'grooming') {
            $activeTab = 'grooming';
        } elseif ($requestedTab === 'clinic') {
            $activeTab = 'clinic';
        } else {
            $activeTab = (count($clinicRows) === 0 && count($groomingRows) > 0) ? 'grooming' : 'clinic';
        }

        $perPage = 7;
        $requestedPage = \App\Core\Pagination::parsePage($_GET['page'] ?? 1);
        $clinicPagination = \App\Core\Pagination::resolve(
            count($clinicRows),
            $activeTab === 'clinic' ? $requestedPage : 1,
            $perPage
        );
        $groomingPagination = \App\Core\Pagination::resolve(
            count($groomingRows),
            $activeTab === 'grooming' ? $requestedPage : 1,
            $perPage
        );

        $viewData = [
            'title' => 'My Appointments',
            'activeTab' => $activeTab,
            'clinicRows' => array_slice($clinicRows, $clinicPagination['offset'], $perPage),
            'groomingRows' => array_slice($groomingRows, $groomingPagination['offset'], $perPage),
            'clinicTotal' => count($clinicRows),
            'groomingTotal' => count($groomingRows),
            'clinicPagination' => $clinicPagination,
            'groomingPagination' => $groomingPagination,
        ];

        $asyncRegion = $this->requestedAsyncRegion(['customer-appointments-results']);
        if ($asyncRegion !== null) {
            $this->renderPartialView($asyncRegion, 'appointments/_list_results', $viewData);
        }

        $this->render('appointments/index', $viewData);
    }

    private function normalizeType(?string $raw): string
    {
        $t = strtolower(trim((string)$raw));
        return ($t === 'medical' || $t === 'veterinary' || $t === 'vet') ? 'medical' : 'grooming';
    }

    public function create(): void
    {
        [, $cid] = $this->requireCustomer();
        $type = $this->normalizeType($_GET['type'] ?? 'grooming');
        $preselectServiceId = isset($_GET['service']) && ctype_digit((string)$_GET['service']) ? (int)$_GET['service'] : 0;
        $data = $this->formData($cid, [], [], [], $type);
        if ($preselectServiceId > 0 && count($data['pets']) === 1) {
            $validIds = array_map('intval', array_column($data['services'], 'service_id'));
            if (in_array($preselectServiceId, $validIds, true)) {
                $onlyPetId = (int)$data['pets'][0]['pet_id'];
                $data['selected'][$onlyPetId] = [$preselectServiceId];
            }
        }
        $this->render('appointments/form', $data);
    }

    private function formData(int $cid, array $selected, array $errors, array $old = [], string $type = 'grooming'): array
    {
        $type = $this->normalizeType($type);
        $unitId = $type === 'medical' ? Units::vetClinicId() : Units::groomingId();
        $p = $this->db->prepare('SELECT pet_id, pet_name, species FROM pet WHERE customer_id=? AND pet_status="active" ORDER BY pet_name');
        $p->execute([$cid]);
        $s = $this->db->prepare('SELECT service_id, service_name, description, base_price, estimated_duration_minutes FROM service WHERE service_category=? AND service_status="active" ORDER BY service_name');
        $s->execute(['grooming']);

        $loadOperatingHours = function (int $uId): array {
            $rows = [];
            try {
                $oh = $this->db->prepare('SELECT day_of_week, is_open, open_time, close_time FROM operating_hours WHERE business_unit_id = ? ORDER BY day_of_week');
                $oh->execute([$uId]);
                foreach ($oh->fetchAll() as $row) {
                    $dow = (int)($row['day_of_week'] ?? 0);
                    if ($dow >= 1 && $dow <= 7) {
                        $rows[$dow] = [
                            'is_open' => !empty($row['is_open']),
                            'open_time' => isset($row['open_time']) ? substr((string)$row['open_time'], 0, 5) : '09:00',
                            'close_time' => isset($row['close_time']) ? substr((string)$row['close_time'], 0, 5) : '18:00',
                        ];
                    }
                }
            } catch (\Throwable) {
                $rows = [];
            }
            return $rows;
        };
        $operatingHoursByType = [
            'medical' => $loadOperatingHours(Units::vetClinicId()),
            'grooming' => $loadOperatingHours(Units::groomingId()),
        ];
        $operatingHours = $operatingHoursByType[$type];

        $pets = $p->fetchAll();
        $openVisitsByPet = [];
        if ($pets !== []) {
            $openVisitsByPet = \App\Services\VetClinicalWorkflowService::getActiveOpenVisitsByPetIds(
                $this->db,
                array_map(static fn(array $row): int => (int)$row['pet_id'], $pets)
            );
        }

        $groomingUnitId = Units::groomingId();
        $unitPayService = new \App\Services\Payment\UnitPaymentConfigService($this->db);
        $unitCfg = $unitPayService->getForUnit($groomingUnitId);
        $paymentSettings = [
            'cod_enabled' => !empty($unitCfg['cod_enabled']),
            'gcash_enabled' => !empty($unitCfg['gcash_enabled']),
            'maya_enabled' => !empty($unitCfg['maya_enabled']),
        ];
        $walletStatus = $unitPayService->getWalletVerificationStatus($groomingUnitId, $cid);

        $title = $type === 'medical' ? 'Request a veterinary appointment' : 'Request a grooming appointment';
        return [
            'title' => $title,
            'appointmentType' => $type,
            'pets' => $pets,
            'openVisitsByPet' => $openVisitsByPet,
            'services' => $s->fetchAll(),
            'selected' => $selected,
            'errors' => $errors,
            'old' => $old,
            'operatingHours' => $operatingHours,
            'operatingHoursByType' => $operatingHoursByType,
            'todayDate' => date('Y-m-d'),
            'paymentSettings' => $paymentSettings,
            'walletStatus' => $walletStatus,
        ];
    }

    public function store(): void
    {
        [, $cid] = $this->requireCustomer();
        CSRF::check();
        $type = $this->normalizeType($this->post('appointment_type', 'grooming'));
        $unit = $type === 'medical' ? Units::vetClinicId() : Units::groomingId();
        $errors = [];

        $date = $this->post('preferred_date');
        $time = $this->post('preferred_time');
        $notes = $this->post('notes');
        $paymentMethod = strtolower(trim($this->post('payment_method')));
        if ($paymentMethod === 'cod') {
            $paymentMethod = 'cash';
        }
        $tzRes = \App\Models\AppointmentScheduleValidator::resolveUnitTimezoneStrict($this->db, $unit);
        if (!$tzRes['valid'] || !$tzRes['timezone'] instanceof \DateTimeZone) {
            $errors['preferred_date'] = (string)$tzRes['error'];
        } else {
            $tz = $tzRes['timezone'];
            $todayInTz = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m-d');
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz);
            if (!$d || $d->format('Y-m-d') !== $date || $date < $todayInTz) {
                $errors['preferred_date'] = 'Choose a date today or later.';
            }
        }
        if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) $errors['preferred_time'] = 'Enter a valid time.';
        if (mb_strlen($notes) > 1000) $errors['notes'] = 'Maximum 1000 characters.';

        $selected = [];
        $petReasons = [];
        $prices = [];
        $petNamesById = [];
        $hasOpenVisitConflict = false;

        if ($type === 'medical') {
            // Veterinary appointments collect a per-pet Reason for visit instead of service selection
            $rawSelectedPets = $_POST['selected_pets'] ?? [];
            $rawReasons = $_POST['pet_reasons'] ?? [];
            $selectedPetIds = [];
            if (is_array($rawSelectedPets)) {
                $selectedPetIds = array_values(array_unique(array_filter(array_map('intval', $rawSelectedPets), fn($x) => $x > 0)));
            }
            if ($selectedPetIds === [] && is_array($rawReasons)) {
                foreach ($rawReasons as $pidKey => $reasonVal) {
                    if ((int)$pidKey > 0 && trim((string)$reasonVal) !== '') {
                        $selectedPetIds[] = (int)$pidKey;
                    }
                }
            }
            if ($selectedPetIds === []) {
                $errors['pets'] = 'Choose at least one pet and provide a reason for visit.';
            } else {
                foreach ($selectedPetIds as $pid) {
                    $reason = trim((string)(is_array($rawReasons) ? ($rawReasons[$pid] ?? '') : ''));
                    $petReasons[$pid] = $reason;
                    $selected[$pid] = [];
                    if ($reason === '') {
                        $errors['pets'] = 'Please provide a reason for visit for every selected pet.';
                    } elseif (mb_strlen($reason) > 500) {
                        $errors['pets'] = 'Reason for visit must be 500 characters or fewer.';
                    }
                }
            }
        } else {
            // Grooming: pets[petId][] = serviceId — normalise to unique int ids
            $raw = $_POST['pets'] ?? [];
            if (is_array($raw)) {
                foreach ($raw as $petId => $svcs) {
                    if (!is_array($svcs)) continue;
                    $ids = array_values(array_unique(array_filter(array_map('intval', $svcs), fn($x) => $x > 0)));
                    if ($ids) $selected[(int)$petId] = $ids;
                }
            }
            if (!$selected) $errors['pets'] = 'Choose at least one pet and at least one service for it.';
        }

        if (!$errors) {
            // every pet must belong to this customer and be active
            $ph = implode(',', array_fill(0, count($selected), '?'));
            $c = $this->db->prepare("SELECT pet_id, pet_name FROM pet WHERE customer_id=? AND pet_status='active' AND pet_id IN ($ph)");
            $c->execute([$cid, ...array_keys($selected)]);
            $ownedPets = $c->fetchAll();
            foreach ($ownedPets as $op) {
                $petNamesById[(int)$op['pet_id']] = (string)$op['pet_name'];
            }
            if (count($ownedPets) !== count($selected)) {
                $errors['pets'] = 'One of the selected pets is not available.';
            } elseif ($type === 'medical') {
                // Single-Open-Visit Invariant (Unit-2 Veterinary ONLY; Unit-3 Grooming remains independent)
                foreach (array_keys($selected) as $selectedPetId) {
                    $openVisit = \App\Services\VetClinicalWorkflowService::getActiveOpenVisitForPatient($this->db, (int)$selectedPetId);
                    if ($openVisit !== null) {
                        $errors['pets'] = \App\Services\VetClinicalWorkflowService::OPEN_VISIT_BOOKING_CONFLICT_MSG;
                        $hasOpenVisitConflict = true;
                        break;
                    }
                }
            }

            if (!$errors) {
                if ($type === 'medical') {
                    $durationMinutes = max(30, count($selected) * 30);
                    $ohCheck = \App\Models\AppointmentScheduleValidator::validateOperatingHours(
                        $this->db,
                        $unit,
                        $date,
                        $time !== '' ? $time : null,
                        $durationMinutes
                    );
                    if (!$ohCheck['valid']) {
                        $errKey = in_array($ohCheck['rule'], ['closed_day', 'timezone', 'operating_hours_config'], true)
                            ? 'preferred_date'
                            : 'preferred_time';
                        $errors[$errKey] = (string)$ohCheck['error'];
                    }
                } else {
                    // Grooming: every service must be active and match this appointment's service category (price from DB)
                    $allOccurrenceSvc = array_merge(...array_values($selected));
                    $allSvc = array_values(array_unique($allOccurrenceSvc));
                    $ph2 = implode(',', array_fill(0, count($allSvc), '?'));
                    $q = $this->db->prepare("SELECT service_id, base_price FROM service WHERE service_category=? AND service_status='active' AND service_id IN ($ph2)");
                    $q->execute([$type, ...$allSvc]);
                    $prices = array_column($q->fetchAll(), 'base_price', 'service_id');
                    if (count($prices) !== count($allSvc)) {
                        $errors['pets'] = 'One of the selected services is not available.';
                    } else {
                        // Enforce centralized operating-hours validation using full multi-pet duration
                        $durationMinutes = \App\Models\AppointmentScheduleValidator::calculateServiceDuration($this->db, $allOccurrenceSvc);
                        $ohCheck = \App\Models\AppointmentScheduleValidator::validateOperatingHours(
                            $this->db,
                            $unit,
                            $date,
                            $time !== '' ? $time : null,
                            $durationMinutes
                        );
                        if (!$ohCheck['valid']) {
                            $errKey = in_array($ohCheck['rule'], ['closed_day', 'timezone', 'operating_hours_config'], true)
                                ? 'preferred_date'
                                : 'preferred_time';
                            $errors[$errKey] = (string)$ohCheck['error'];
                        }
                    }

                    // Validate Grooming payment method strictly against Unit 3 BM-configured payment settings
                    $unitPayService = new \App\Services\Payment\UnitPaymentConfigService($this->db);
                    $unitCfg = $unitPayService->getForUnit($unit);
                    if ($paymentMethod === 'cash') {
                        if (empty($unitCfg['cod_enabled'])) {
                            $errors['payment_method'] = 'Cash payment is not enabled for Grooming Services.';
                        }
                    } elseif (in_array($paymentMethod, \App\Services\Payment\UnitPaymentConfigService::SUPPORTED_WALLETS, true)) {
                        $walletLabel = \App\Services\Payment\UnitPaymentConfigService::labelForWallet($paymentMethod);
                        if (empty($unitCfg[$paymentMethod . '_enabled'])) {
                            $errors['payment_method'] = "{$walletLabel} payment is not enabled for Grooming Services.";
                        } else {
                            $walletStatus = $unitPayService->getWalletVerificationStatus($unit, $cid);
                            if (empty($walletStatus[$paymentMethod]['both_verified'])) {
                                $errors['payment_method'] = "No account registered for {$walletLabel}. Both Grooming Services and your account must have a registered and verified {$walletLabel} account.";
                            }
                        }
                    } else {
                        $errors['payment_method'] = 'Please choose a supported payment method.';
                    }
                }
            }
        }

        if ($errors) {
            $statusCode = $hasOpenVisitConflict ? 409 : 422;
            if ($this->isAsyncJsonRequest() || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')) {
                $this->respondJsonPayload([
                    'ok' => false,
                    'code' => $statusCode,
                    'error' => (string)reset($errors),
                    'errors' => $errors,
                ], $statusCode);
            }
            http_response_code($statusCode);
            $this->render('appointments/form', $this->formData($cid, $selected, $errors, ['preferred_date' => $date, 'preferred_time' => $time, 'notes' => $notes, 'pet_reasons' => $petReasons, 'payment_method' => $paymentMethod], $type));
            return;
        }

        $storedNotes = $notes !== '' ? $notes : null;
        if ($type === 'grooming' && $paymentMethod !== '') {
            $groomingPayload = [
                'preferred_payment_method' => $paymentMethod,
            ];
            if ($notes !== '') {
                $groomingPayload['customer_notes'] = $notes;
            }
            $storedNotes = json_encode($groomingPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $storedNotes;
        }
        if ($type === 'medical') {
            $petComplaints = [];
            $summaryParts = [];
            foreach ($petReasons as $pid => $reasonText) {
                $pName = $petNamesById[(int)$pid] ?? ('Pet #' . (int)$pid);
                $petComplaints[] = [
                    'pet_id' => (int)$pid,
                    'pet_name' => $pName,
                    'chief_complaint' => $reasonText,
                ];
                $summaryParts[] = count($petReasons) > 1 ? ($pName . ': ' . $reasonText) : $reasonText;
            }
            $combinedReason = implode(' | ', $summaryParts);
            $notesPayload = [
                'chief_complaint' => $combinedReason,
                'reason_for_visit' => $combinedReason,
                'pet_complaints' => $petComplaints,
            ];
            if ($notes !== '') {
                $notesPayload['customer_notes'] = $notes;
            }
            $storedNotes = json_encode($notesPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $combinedReason;
        }

        if ($type === 'grooming' && in_array($paymentMethod, \App\Services\Payment\UnitPaymentConfigService::SUPPORTED_WALLETS, true)) {
            $totalAmount = 0.0;
            foreach ($selected as $petId => $svcIds) {
                foreach ($svcIds as $sid) {
                    $totalAmount += (float)($prices[$sid] ?? 0.0);
                }
            }
            $totalAmount = round($totalAmount, 2);

            $token = bin2hex(random_bytes(32));
            $attemptRef = 'APPT-SIM-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
            $nowTs = time();
            $expiresAt = $nowTs + 180;

            $simSessions = Session::get('grooming_sim_payments', []);
            if (!is_array($simSessions)) {
                $simSessions = [];
            }
            foreach ($simSessions as $k => $v) {
                if (!is_array($v) || (((int)($v['expires_at'] ?? 0) < $nowTs - 600) && ($v['state'] ?? '') !== 'completed')) {
                    unset($simSessions[$k]);
                }
            }

            $simSessions[$token] = [
                'token' => $token,
                'state' => 'pending',
                'customer_id' => (int)$cid,
                'business_unit_id' => (int)$unit,
                'business_unit_name' => 'Grooming Services',
                'payment_method' => $paymentMethod,
                'method_label' => \App\Services\Payment\SimulatedOrderPaymentService::formatMethodLabel($paymentMethod, 'simulated_' . $paymentMethod),
                'amount' => $totalAmount,
                'attempt_reference' => $attemptRef,
                'provider_payment_id' => '',
                'expires_at' => $expiresAt,
                'appointment_id' => null,
                'preferred_date' => $date,
                'preferred_time' => $time !== '' ? $time : null,
                'notes' => $notes,
                'selected' => $selected,
                'prices' => $prices,
            ];
            Session::set('grooming_sim_payments', $simSessions);

            $simUrl = '/appointments/payments/simulate/' . rawurlencode($token);
            if ($this->isAsyncJsonRequest() || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')) {
                $this->respondJsonPayload([
                    'ok' => true,
                    'redirect_url' => $simUrl,
                    'payment_method' => $paymentMethod,
                    'amount' => $totalAmount,
                ], 200);
            }
            $this->redirect($simUrl);
            return;
        }

        try {
            $this->db->beginTransaction();
            $pending = (int)$this->db->query('SELECT appointment_status_id FROM appointment_status WHERE status_name="Pending"')->fetchColumn();
            $this->db->prepare('INSERT INTO appointment (business_unit_id, branch_id, customer_id, appointment_status_id, appointment_type, preferred_date, preferred_time, notes) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$unit, Units::mainBranchId($unit), $cid, $pending, $type, $date, $time !== '' ? $time : null, $storedNotes]);
            $aid = (int)$this->db->lastInsertId();
            $insPet = $this->db->prepare('INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)');
            $insSvc = $this->db->prepare('INSERT INTO requested_pet_service (appointment_pet_id, service_id, requested_price) VALUES (?, ?, ?)');
            foreach ($selected as $petId => $svcIds) {
                $insPet->execute([$aid, $petId]);
                $apId = (int)$this->db->lastInsertId();
                foreach ($svcIds as $sid) {
                    $insSvc->execute([$apId, $sid, $prices[$sid]]);
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e; // global handler logs it and shows a generic error; nothing was saved
        }
        Session::flash('success', 'Request submitted. It is pending and not yet confirmed.');
        $this->redirect("/appointments/$aid");
    }

    public function show(int $id): void
    {
        [, $cid] = $this->requireCustomer();
        BookingProposalService::reconcileExpiredProposals($this->db);

        $s = $this->db->prepare('SELECT a.*, st.status_name FROM appointment a JOIN appointment_status st ON st.appointment_status_id=a.appointment_status_id WHERE a.appointment_id=? AND a.customer_id=?');
        $s->execute([$id, $cid]);
        $a = $s->fetch() ?: $this->notFound();
        $lines = self::lines($this->db, $id);
        $parsedNotes = GroomingWorkflowService::parseCustomerAppointmentNotes($a['notes'] ?? null);
        $statusName = (string)$a['status_name'];
        $canAcceptProposal = ($statusName === 'Awaiting Customer Response') && empty($a['appointment_begin']);
        $canCounterPropose = $canAcceptProposal && ((int)($a['counter_proposal_count'] ?? 0) < BookingProposalService::MAX_CUSTOMER_COUNTER_PROPOSALS);
        $canCancelBooking = in_array($statusName, ['Pending', 'Awaiting Customer Response'], true) && empty($a['appointment_begin']);
        $deadlineManila = BookingProposalService::formatDeadlineManila($a['proposal_expires_at'] ?? null, 'g:i A');
        $expiresIsoUtc = BookingProposalService::formatIsoUtc($a['proposal_expires_at'] ?? null);

        $totalDuration = 0;
        foreach ($lines as $l) {
            $totalDuration += max(15, (int)($l['estimated_duration_minutes'] ?? 30));
        }
        if ($totalDuration <= 0) {
            $totalDuration = ((int)$a['business_unit_id'] === Units::vetClinicId()) ? 30 : 60;
        }

        $isModal = (($_GET['modal'] ?? '') === '1');
        if ($isModal) {
            header('Content-Type: text/html; charset=UTF-8');
            $staff = false;
            $totalDurationMinutes = $totalDuration;
            require APP_ROOT . '/app/Views/appointments/show.php';
            return;
        }

        $this->render('appointments/show', [
            'title' => 'Appointment request #' . $id,
            'a' => $a,
            'lines' => $lines,
            'staff' => false,
            'parsedNotes' => $parsedNotes,
            'canAcceptProposal' => $canAcceptProposal,
            'canCounterPropose' => $canCounterPropose,
            'canCancelBooking' => $canCancelBooking,
            'deadlineManila' => $deadlineManila,
            'expiresIsoUtc' => $expiresIsoUtc,
            'totalDurationMinutes' => $totalDuration,
        ]);
    }

    public function acceptProposal(int $id): void
    {
        [$uid, $cid] = $this->requireCustomer();
        CSRF::check();

        $res = BookingProposalService::customerAcceptProposal($this->db, $id, $uid, $cid);

        if (!$res['ok']) {
            $code = (int)($res['code'] ?? 422);
            $msg = (string)($res['error'] ?? 'Unable to accept the proposed schedule.');
            if ($code === 404) {
                $this->notFound();
            }
            if ($code === 403) {
                $this->forbidden($msg);
            }
            Session::flash('error', $msg);
            $this->redirect("/appointments/{$id}");
        }

        $dateDisp = date('F j, Y', strtotime((string)$res['preferred_date']));
        $timeDisp = date('g:i A', strtotime((string)$res['preferred_time']));
        Session::flash('success', "Proposed schedule accepted! Your appointment #{$id} is confirmed for {$dateDisp} at {$timeDisp}.");
        $this->redirect("/appointments/{$id}");
    }

    public function proposeSchedule(int $id): void
    {
        [$uid, $cid] = $this->requireCustomer();
        CSRF::check();

        $proposedDate = $this->post('proposed_date');
        $proposedTime = $this->post('proposed_time');
        $proposalNote = $this->post('proposal_note');

        $res = BookingProposalService::customerCounterPropose(
            $this->db,
            $id,
            $uid,
            $cid,
            $proposedDate,
            $proposedTime,
            $proposalNote
        );

        if (!$res['ok']) {
            $code = (int)($res['code'] ?? 422);
            $msg = (string)($res['error'] ?? 'Unable to send your proposed schedule.');
            if ($code === 404) {
                $this->notFound();
            }
            if ($code === 403) {
                $this->forbidden($msg);
            }
            Session::flash('error', $msg);
            $this->redirect("/appointments/{$id}");
        }

        $dateDisp = date('F j, Y', strtotime((string)$res['preferred_date']));
        $timeDisp = date('g:i A', strtotime((string)$res['preferred_time']));
        Session::flash('success', "Your alternative schedule ({$dateDisp} at {$timeDisp}) has been sent to our staff for review.");
        $this->redirect("/appointments/{$id}");
    }

    public function cancel(int $id): void
    {
        [$uid, $cid] = $this->requireCustomer();
        CSRF::check();

        $reason = $this->post('cancellation_reason', 'Cancelled by customer');
        $res = BookingProposalService::customerCancelAppointment($this->db, $id, $uid, $cid, $reason);

        if (!$res['ok']) {
            $code = (int)($res['code'] ?? 422);
            $msg = (string)($res['error'] ?? 'Unable to cancel this booking.');
            if ($code === 404) {
                $this->notFound();
            }
            if ($code === 403) {
                $this->forbidden($msg);
            }
            Session::flash('error', $msg);
            $this->redirect("/appointments/{$id}");
        }

        Session::flash('success', "Booking #{$id} has been cancelled.");
        $this->redirect("/appointments/{$id}");
    }

    public function showSimulatedPayment(string $token): void
    {
        [, $cid] = $this->requireCustomer();
        $simSessions = Session::get('grooming_sim_payments', []);
        if (!is_array($simSessions) || !isset($simSessions[$token]) || !is_array($simSessions[$token])) {
            $this->notFound();
        }
        $entry = $simSessions[$token];
        if ((int)($entry['customer_id'] ?? 0) !== (int)$cid) {
            $this->forbidden('You do not have access to this payment session.');
        }

        if (($entry['state'] ?? '') === 'pending' && time() > (int)($entry['expires_at'] ?? 0)) {
            $entry['state'] = 'expired';
            $simSessions[$token] = $entry;
            Session::set('grooming_sim_payments', $simSessions);
        }

        $this->renderSimulatedAppointmentPaymentView($token, $entry, null, (($_GET['paid'] ?? '') === '1'));
    }

    public function completeSimulatedPayment(string $token): void
    {
        [, $cid] = $this->requireCustomer();
        CSRF::check();

        $simSessions = Session::get('grooming_sim_payments', []);
        if (!is_array($simSessions) || !isset($simSessions[$token]) || !is_array($simSessions[$token])) {
            $this->notFound();
        }
        $entry = $simSessions[$token];
        if ((int)($entry['customer_id'] ?? 0) !== (int)$cid) {
            $this->forbidden('You do not have access to this payment session.');
        }

        if (($entry['state'] ?? '') === 'completed' && !empty($entry['appointment_id'])) {
            $this->redirect('/appointments/payments/simulate/' . rawurlencode($token) . '?paid=1');
        }

        if (($entry['state'] ?? '') !== 'pending' || time() > (int)($entry['expires_at'] ?? 0)) {
            if (($entry['state'] ?? '') === 'pending') {
                $entry['state'] = 'expired';
                $simSessions[$token] = $entry;
                Session::set('grooming_sim_payments', $simSessions);
            }
            http_response_code(409);
            $this->renderSimulatedAppointmentPaymentView($token, $entry, 'This simulated payment session has expired or is no longer active.', false);
            return;
        }

        $unit = (int)($entry['business_unit_id'] ?? Units::groomingId());
        $paymentMethod = (string)($entry['payment_method'] ?? 'gcash');
        $date = (string)($entry['preferred_date'] ?? '');
        $time = $entry['preferred_time'] !== null ? (string)$entry['preferred_time'] : null;
        $notes = (string)($entry['notes'] ?? '');
        $selected = is_array($entry['selected'] ?? null) ? $entry['selected'] : [];
        $prices = is_array($entry['prices'] ?? null) ? $entry['prices'] : [];

        $providerRef = strtoupper($paymentMethod) . '-SIM-' . strtoupper(substr(bin2hex(random_bytes(5)), 0, 10));
        $groomingPayload = [
            'preferred_payment_method' => $paymentMethod,
            'simulated_payment_status' => 'paid',
            'simulated_payment_ref' => $providerRef,
        ];
        if ($notes !== '') {
            $groomingPayload['customer_notes'] = $notes;
        }
        $storedNotes = json_encode($groomingPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ($notes !== '' ? $notes : null);

        try {
            $this->db->beginTransaction();
            $pending = (int)$this->db->query('SELECT appointment_status_id FROM appointment_status WHERE status_name="Pending"')->fetchColumn();
            $this->db->prepare('INSERT INTO appointment (business_unit_id, branch_id, customer_id, appointment_status_id, appointment_type, preferred_date, preferred_time, notes) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$unit, Units::mainBranchId($unit), $cid, $pending, 'grooming', $date, $time, $storedNotes]);
            $aid = (int)$this->db->lastInsertId();
            $insPet = $this->db->prepare('INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)');
            $insSvc = $this->db->prepare('INSERT INTO requested_pet_service (appointment_pet_id, service_id, requested_price) VALUES (?, ?, ?)');
            foreach ($selected as $petId => $svcIds) {
                $insPet->execute([$aid, (int)$petId]);
                $apId = (int)$this->db->lastInsertId();
                foreach ((array)$svcIds as $sid) {
                    $sidInt = (int)$sid;
                    $insSvc->execute([$apId, $sidInt, $prices[$sidInt] ?? 0.0]);
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            http_response_code(500);
            $this->renderSimulatedAppointmentPaymentView($token, $entry, 'Could not finalize your grooming appointment. Please try again.', false);
            return;
        }

        $entry['state'] = 'completed';
        $entry['appointment_id'] = $aid;
        $entry['provider_payment_id'] = $providerRef;
        $simSessions[$token] = $entry;
        Session::set('grooming_sim_payments', $simSessions);

        $label = (string)($entry['method_label'] ?? 'Simulated Online Payment');
        Session::flash('success', "Grooming appointment request #{$aid} submitted via {$label}. Simulation only — no real money was transferred.");
        $this->redirect('/appointments/payments/simulate/' . rawurlencode($token) . '?paid=1');
    }

    public function cancelSimulatedPayment(string $token): void
    {
        [, $cid] = $this->requireCustomer();
        CSRF::check();

        $simSessions = Session::get('grooming_sim_payments', []);
        if (!is_array($simSessions) || !isset($simSessions[$token]) || !is_array($simSessions[$token])) {
            $this->notFound();
        }
        $entry = $simSessions[$token];
        if ((int)($entry['customer_id'] ?? 0) !== (int)$cid) {
            $this->forbidden('You do not have access to this payment session.');
        }

        if (($entry['state'] ?? '') === 'completed' && !empty($entry['appointment_id'])) {
            $aid = (int)$entry['appointment_id'];
            Session::flash('info', "Appointment #{$aid} was already submitted and cannot be cancelled from the payment page.");
            $this->redirect("/appointments/{$aid}");
        }

        $entry['state'] = 'cancelled';
        $simSessions[$token] = $entry;
        Session::set('grooming_sim_payments', $simSessions);

        Session::flash('info', 'Simulated payment cancelled. Your grooming appointment request was not submitted.');
        $this->redirect('/appointments/new?type=grooming');
    }

    private function renderSimulatedAppointmentPaymentView(string $token, array $entry, ?string $errorMessage, bool $justPaid): void
    {
        $aid = !empty($entry['appointment_id']) ? (int)$entry['appointment_id'] : null;
        $methodLabel = (string)($entry['method_label'] ?? 'Simulated Online Payment');
        $this->renderStandalone('payments/simulate', [
            'title' => $methodLabel,
            'token' => $token,
            'state' => (string)($entry['state'] ?? 'failed'),
            'session' => [
                'attempt_id' => 0,
                'business_unit_id' => (int)($entry['business_unit_id'] ?? Units::groomingId()),
                'business_unit_name' => (string)($entry['business_unit_name'] ?? 'Grooming Services'),
                'payment_method' => (string)($entry['payment_method'] ?? 'gcash'),
                'method_label' => $methodLabel,
                'amount' => (float)($entry['amount'] ?? 0.0),
                'attempt_reference' => (string)($entry['attempt_reference'] ?? ''),
                'provider_payment_id' => (string)($entry['provider_payment_id'] ?? ''),
                'expires_at' => (string)($entry['expires_at'] ?? ''),
                'order_id' => null,
                'appointment_id' => $aid,
            ],
            'orderId' => null,
            'appointmentId' => $aid,
            'entityLabel' => 'Appointment',
            'completeActionUrl' => '/appointments/payments/simulate/' . rawurlencode($token) . '/complete',
            'cancelActionUrl' => '/appointments/payments/simulate/' . rawurlencode($token) . '/cancel',
            'customReturnUrl' => $aid !== null ? "/appointments/{$aid}" : '/appointments/new?type=grooming',
            'customCancelReturnUrl' => '/appointments/new?type=grooming',
            'errorMessage' => $errorMessage,
            'justPaid' => $justPaid,
        ]);
    }

    public static function lines(\PDO $db, int $appointmentId): array
    {
        $s = $db->prepare('SELECT p.pet_id, p.pet_name, p.species, sv.service_name, sv.service_status, rps.requested_price, sv.estimated_duration_minutes
            FROM appointment_pet ap JOIN pet p ON p.pet_id=ap.pet_id
            JOIN requested_pet_service rps ON rps.appointment_pet_id=ap.appointment_pet_id
            JOIN service sv ON sv.service_id=rps.service_id
            WHERE ap.appointment_id=? ORDER BY p.pet_name, sv.service_name');
        $s->execute([$appointmentId]);
        return $s->fetchAll();
    }
}

