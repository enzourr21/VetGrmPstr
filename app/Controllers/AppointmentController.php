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
        $s = $this->db->prepare('SELECT a.appointment_id, a.appointment_type, a.preferred_date, a.preferred_time, a.appointment_begin, a.proposed_start_at, a.proposal_expires_at, a.counter_proposal_count, a.expiration_reason, a.created_at, st.status_name, bu.business_unit_name,
                (SELECT GROUP_CONCAT(DISTINCT p.pet_name ORDER BY p.pet_name SEPARATOR ", ") FROM appointment_pet ap JOIN pet p ON p.pet_id=ap.pet_id WHERE ap.appointment_id=a.appointment_id) AS pets
            FROM appointment a
            JOIN appointment_status st ON st.appointment_status_id=a.appointment_status_id
            JOIN business_unit bu ON bu.business_unit_id=a.business_unit_id
            WHERE a.customer_id=? ORDER BY a.created_at DESC');
        $s->execute([$cid]);
        $this->render('appointments/index', ['title' => 'My appointment requests', 'rows' => $s->fetchAll()]);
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
        $s->execute([$type]);

        $operatingHours = [];
        try {
            $oh = $this->db->prepare('SELECT day_of_week, is_open, open_time, close_time FROM operating_hours WHERE business_unit_id = ? ORDER BY day_of_week');
            $oh->execute([$unitId]);
            foreach ($oh->fetchAll() as $row) {
                $dow = (int)($row['day_of_week'] ?? 0);
                if ($dow >= 1 && $dow <= 7) {
                    $operatingHours[$dow] = [
                        'is_open' => !empty($row['is_open']),
                        'open_time' => isset($row['open_time']) ? substr((string)$row['open_time'], 0, 5) : '09:00',
                        'close_time' => isset($row['close_time']) ? substr((string)$row['close_time'], 0, 5) : '18:00',
                    ];
                }
            }
        } catch (\Throwable) {
            $operatingHours = [];
        }

        $pets = $p->fetchAll();
        $openVisitsByPet = [];
        if ($type === 'medical' && $pets !== []) {
            $openVisitsByPet = \App\Services\VetClinicalWorkflowService::getActiveOpenVisitsByPetIds(
                $this->db,
                array_map(static fn(array $row): int => (int)$row['pet_id'], $pets)
            );
        }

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
            'todayDate' => date('Y-m-d'),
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
            $this->render('appointments/form', $this->formData($cid, $selected, $errors, ['preferred_date' => $date, 'preferred_time' => $time, 'notes' => $notes, 'pet_reasons' => $petReasons], $type));
            return;
        }

        $storedNotes = $notes !== '' ? $notes : null;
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

