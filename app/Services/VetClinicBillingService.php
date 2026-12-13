<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Audit;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Unit-2 Veterinary Clinic Hybrid Receptionist Billing Service.
 *
 * Enforces:
 * - Strictly read-only Consultation Reference (Visit header + Sections 04, 05, 06)
 * - Server-locked pricing for `SERVICE` items from the active Medical Services Catalog
 * - Manual pricing validation for `MEDICATION` items (`service_id = NULL`)
 * - Server-recomputed `line_total`, `services_subtotal`, `medications_subtotal`, `total_amount`
 * - Immutability after `PAID` (`409 Conflict`)
 * - Zero-total settlement guardrail requiring `is_waived = 1` and non-empty `waiver_reason`
 * - Atomic transactions with row locking (`FOR UPDATE`) and `Audit::record()`
 */
final class VetClinicBillingService
{
    public const VET_CLINIC_UNIT_ID = 2;

    public const ITEM_TYPE_SERVICE = 'SERVICE';
    public const ITEM_TYPE_MEDICATION = 'MEDICATION';

    public const ALLOWED_PAYMENT_METHODS = ['cash', 'gcash', 'maya', 'other'];

    /**
     * List all active Unit-2 Medical Services from the catalog.
     *
     * @return array<int, array{service_id:int, service_name:string, base_price:float, description:string}>
     */
    public static function listActiveMedicalServices(PDO $db): array
    {
        $stmt = $db->query(
            "SELECT service_id, service_name, base_price, COALESCE(description, '') AS description
             FROM service
             WHERE service_category = 'medical'
               AND service_status = 'active'
             ORDER BY service_name ASC, service_id ASC"
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'service_id' => (int)$r['service_id'],
                'service_name' => (string)$r['service_name'],
                'base_price' => round((float)$r['base_price'], 2),
                'description' => (string)$r['description'],
            ];
        }
        return $out;
    }

    /**
     * Load strictly READ-ONLY Consultation Reference for a Unit-2 appointment.
     * Exposes only billing-relevant visit metadata and Sections 04, 05, 06.
     *
     * @return array<string, mixed>
     */
    public static function loadConsultationReference(PDO $db, int $appointmentId): array
    {
        $encStmt = $db->prepare(
            "SELECT ce.encounter_id,
                    ce.medical_record_id,
                    ce.pet_id,
                    ce.visit_number,
                    ce.visit_status,
                    ce.care_track,
                    ce.finalized_at,
                    ce.finalized_by_role,
                    ce.attending_employee_id,
                    ce.finalized_by_employee_id,
                    ce.examined_by_employee_id,
                    ce.intake_recorded_by_employee_id,
                    p.pet_name,
                    CONCAT(ef.first_name, ' ', ef.last_name) AS finalized_by_name,
                    ef.position AS finalized_by_position,
                    CONCAT(ea.first_name, ' ', ea.last_name) AS attending_name,
                    ea.position AS attending_position,
                    CONCAT(ee.first_name, ' ', ee.last_name) AS examined_by_name,
                    ee.position AS examined_by_position,
                    CONCAT(ei.first_name, ' ', ei.last_name) AS intake_by_name,
                    ei.position AS intake_by_position
             FROM clinical_encounter ce
             JOIN pet p ON p.pet_id = ce.pet_id
             LEFT JOIN employee ef ON ef.employee_id = ce.finalized_by_employee_id
             LEFT JOIN employee ea ON ea.employee_id = ce.attending_employee_id
             LEFT JOIN employee ee ON ee.employee_id = ce.examined_by_employee_id
             LEFT JOIN employee ei ON ei.employee_id = ce.intake_recorded_by_employee_id
             WHERE ce.appointment_id = ?
               AND ce.business_unit_id = ?
             ORDER BY ce.encounter_id ASC"
        );
        $encStmt->execute([$appointmentId, self::VET_CLINIC_UNIT_ID]);
        $encounters = $encStmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($encounters)) {
            return [
                'has_visit' => false,
                'visit_status' => 'NONE',
                'visit_status_label' => 'No Visit Started',
                'is_unfinalized' => true,
                'care_track' => 'STANDARD_CONSULTATION',
                'care_track_label' => 'Standard Consultation',
                'clinician_name' => 'Unassigned',
                'visit_count' => 0,
                'visits' => [],
                'treatments' => [],
                'diagnostics' => [],
                'prescriptions' => [],
            ];
        }

        $multiPet = count($encounters) > 1;
        $anyUnfinalized = false;
        $primaryEnc = $encounters[0];
        $visitsSummary = [];
        $treatments = [];
        $diagnostics = [];
        $prescriptions = [];

        $trStmt = $db->prepare(
            "SELECT treatment_id, treatment_type, treatment_name, dosage_or_details, route, status
             FROM medical_treatment
             WHERE encounter_id = ?
               AND business_unit_id = ?
               AND status <> 'DISCONTINUED'
             ORDER BY treatment_id ASC"
        );
        $diagStmt = $db->prepare(
            "SELECT diagnostic_test_id, test_name, test_category, testing_location, status
             FROM medical_diagnostic_test
             WHERE encounter_id = ?
               AND business_unit_id = ?
               AND status <> 'CANCELLED'
             ORDER BY diagnostic_test_id ASC"
        );
        $rxStmt = $db->prepare(
            "SELECT prescription_id, medication_name, strength, dosage, route, frequency, duration, quantity, rx_status
             FROM medical_prescription
             WHERE encounter_id = ?
               AND business_unit_id = ?
               AND rx_status <> 'DISCONTINUED'
             ORDER BY prescription_id ASC"
        );

        foreach ($encounters as $enc) {
            $encId = (int)$enc['encounter_id'];
            $vStatus = strtoupper((string)($enc['visit_status'] ?? 'IN_PROGRESS'));
            if ($vStatus !== 'FINALIZED') {
                $anyUnfinalized = true;
            }

            $careTrack = strtoupper((string)($enc['care_track'] ?? 'STANDARD_CONSULTATION'));
            $careTrackLabel = $careTrack === 'NURSE_LED_PROCEDURE' ? 'Nurse-Led' : 'Standard Consultation';

            $clinicianName = trim((string)($enc['finalized_by_name'] ?? ''));
            $clinicianRole = trim((string)($enc['finalized_by_role'] ?? ($enc['finalized_by_position'] ?? '')));
            if ($clinicianName === '') {
                $clinicianName = trim((string)($enc['attending_name'] ?? ''));
                $clinicianRole = trim((string)($enc['attending_position'] ?? ''));
            }
            if ($clinicianName === '') {
                $clinicianName = trim((string)($enc['examined_by_name'] ?? ''));
                $clinicianRole = trim((string)($enc['examined_by_position'] ?? ''));
            }
            if ($clinicianName === '') {
                $clinicianName = trim((string)($enc['intake_by_name'] ?? ''));
                $clinicianRole = trim((string)($enc['intake_by_position'] ?? ''));
            }
            if ($clinicianName === '') {
                $clinicianName = 'Unassigned';
            }

            $petName = (string)$enc['pet_name'];
            $visitsSummary[] = [
                'encounter_id' => $encId,
                'visit_number' => (int)($enc['visit_number'] ?? 1),
                'pet_name' => $petName,
                'visit_status' => $vStatus,
                'care_track' => $careTrack,
                'care_track_label' => $careTrackLabel,
                'clinician_name' => $clinicianName,
                'clinician_role' => $clinicianRole,
            ];

            // Section 04: In-Clinic Treatments
            $trStmt->execute([$encId, self::VET_CLINIC_UNIT_ID]);
            foreach ($trStmt->fetchAll(PDO::FETCH_ASSOC) as $tr) {
                $tName = trim((string)$tr['treatment_name']);
                $tDetail = trim((string)($tr['dosage_or_details'] ?? ''));
                $tRoute = trim((string)($tr['route'] ?? ''));
                $labelParts = [$tName];
                if ($tDetail !== '') {
                    $labelParts[] = $tDetail;
                }
                $suggested = implode(' — ', $labelParts);
                if ($multiPet) {
                    $suggested .= " ({$petName})";
                }
                $treatments[] = [
                    'treatment_id' => (int)$tr['treatment_id'],
                    'pet_name' => $petName,
                    'treatment_type' => (string)$tr['treatment_type'],
                    'treatment_name' => $tName,
                    'dosage_or_details' => $tDetail,
                    'route' => $tRoute,
                    'status' => (string)$tr['status'],
                    'copy_label' => mb_substr($suggested, 0, 255),
                ];
            }

            // Section 05: Diagnostic Tests (read-only checklist)
            $diagStmt->execute([$encId, self::VET_CLINIC_UNIT_ID]);
            foreach ($diagStmt->fetchAll(PDO::FETCH_ASSOC) as $dg) {
                $diagnostics[] = [
                    'diagnostic_test_id' => (int)$dg['diagnostic_test_id'],
                    'pet_name' => $petName,
                    'test_name' => trim((string)$dg['test_name']),
                    'test_category' => (string)$dg['test_category'],
                    'testing_location' => (string)($dg['testing_location'] ?? 'IN_HOUSE'),
                    'status' => (string)$dg['status'],
                ];
            }

            // Section 06: Prescriptions
            $rxStmt->execute([$encId, self::VET_CLINIC_UNIT_ID]);
            foreach ($rxStmt->fetchAll(PDO::FETCH_ASSOC) as $rx) {
                $mName = trim((string)$rx['medication_name']);
                $strength = trim((string)($rx['strength'] ?? ''));
                $qty = trim((string)($rx['quantity'] ?? ''));
                $dosage = trim((string)($rx['dosage'] ?? ''));
                $duration = trim((string)($rx['duration'] ?? ''));

                $suggested = $mName;
                if ($strength !== '') {
                    $suggested .= ' ' . $strength;
                }
                if ($qty !== '') {
                    $suggested .= ' (' . $qty . ')';
                }
                if ($multiPet) {
                    $suggested .= " [{$petName}]";
                }

                $prescriptions[] = [
                    'prescription_id' => (int)$rx['prescription_id'],
                    'pet_name' => $petName,
                    'medication_name' => $mName,
                    'strength' => $strength,
                    'dosage' => $dosage,
                    'quantity' => $qty,
                    'duration' => $duration,
                    'rx_status' => (string)$rx['rx_status'],
                    'copy_label' => mb_substr($suggested, 0, 255),
                ];
            }
        }

        $primarySummary = $visitsSummary[0];
        $overallStatus = $anyUnfinalized
            ? ($primarySummary['visit_status'] === 'FINALIZED' ? 'IN_PROGRESS' : $primarySummary['visit_status'])
            : 'FINALIZED';

        $statusLabels = [
            'FINALIZED' => 'FINALIZED',
            'IN_PROGRESS' => 'IN_PROGRESS',
            'AWAITING_TEST_RESULTS' => 'AWAITING_TEST_RESULTS',
            'CLOSED_INCOMPLETE' => 'CLOSED_INCOMPLETE',
        ];

        return [
            'has_visit' => true,
            'visit_status' => $overallStatus,
            'visit_status_label' => $statusLabels[$overallStatus] ?? $overallStatus,
            'is_unfinalized' => $anyUnfinalized,
            'care_track' => $primarySummary['care_track'],
            'care_track_label' => $primarySummary['care_track_label'],
            'clinician_name' => $primarySummary['clinician_name'],
            'clinician_role' => $primarySummary['clinician_role'],
            'visit_count' => count($visitsSummary),
            'visits' => $visitsSummary,
            'treatments' => $treatments,
            'diagnostics' => $diagnostics,
            'prescriptions' => $prescriptions,
        ];
    }

    /**
     * Load the persisted invoice & itemized breakdown for a Unit-2 appointment.
     *
     * @return array<string, mixed>
     */
    public static function loadInvoiceState(PDO $db, int $appointmentId): array
    {
        $invStmt = $db->prepare(
            "SELECT si.invoice_id,
                    si.appointment_id,
                    si.invoice_date,
                    si.invoice_status,
                    si.billed_by_employee_id,
                    si.is_waived,
                    si.waiver_reason,
                    si.services_subtotal,
                    si.medications_subtotal,
                    si.total_amount,
                    si.updated_at,
                    CONCAT(eb.first_name, ' ', eb.last_name) AS billed_by_name,
                    eb.position AS billed_by_position,
                    p.payment_method,
                    p.amount AS paid_amount,
                    p.payment_date
             FROM service_invoice si
             JOIN appointment a ON a.appointment_id = si.appointment_id
             LEFT JOIN employee eb ON eb.employee_id = si.billed_by_employee_id
             LEFT JOIN payment p ON p.invoice_id = si.invoice_id
                                AND p.payment_type = 'payment'
                                AND p.payment_status = 'completed'
             WHERE si.appointment_id = ?
               AND a.business_unit_id = ?
             ORDER BY p.payment_id DESC
             LIMIT 1"
        );
        $invStmt->execute([$appointmentId, self::VET_CLINIC_UNIT_ID]);
        $inv = $invStmt->fetch(PDO::FETCH_ASSOC);

        if (!$inv) {
            return [
                'invoice_id' => null,
                'appointment_id' => $appointmentId,
                'invoice_status' => 'draft',
                'is_paid' => false,
                'is_waived' => false,
                'waiver_reason' => '',
                'billed_by_employee_id' => null,
                'billed_by_name' => '',
                'payment_method' => '',
                'paid_amount' => 0.0,
                'settled_at_utc' => null,
                'settled_at_manila' => null,
                'services_subtotal' => 0.0,
                'medications_subtotal' => 0.0,
                'total_amount' => 0.0,
                'service_items' => [],
                'medication_items' => [],
                'items' => [],
            ];
        }

        $invoiceId = (int)$inv['invoice_id'];
        $itemsStmt = $db->prepare(
            "SELECT ii.invoice_item_id,
                    ii.item_type,
                    ii.service_id,
                    ii.description,
                    ii.quantity,
                    ii.unit_price,
                    ii.line_total,
                    s.service_name AS catalog_service_name
             FROM invoice_item ii
             LEFT JOIN service s ON s.service_id = ii.service_id
             WHERE ii.invoice_id = ?
             ORDER BY CASE WHEN ii.item_type = 'SERVICE' THEN 1 ELSE 2 END, ii.invoice_item_id ASC"
        );
        $itemsStmt->execute([$invoiceId]);
        $rawItems = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        $serviceItems = [];
        $medicationItems = [];
        $allItems = [];
        $calcServices = 0.0;
        $calcMeds = 0.0;

        foreach ($rawItems as $row) {
            $type = strtoupper((string)($row['item_type'] ?? self::ITEM_TYPE_SERVICE));
            $qty = max(1, (int)$row['quantity']);
            $unitPrice = round((float)$row['unit_price'], 2);
            $lineTotal = round((float)$row['line_total'], 2);
            if ($lineTotal === 0.0 && $unitPrice > 0.0) {
                $lineTotal = round($qty * $unitPrice, 2);
            }
            $desc = trim((string)($row['description'] ?? ''));
            if ($desc === '' && !empty($row['catalog_service_name'])) {
                $desc = (string)$row['catalog_service_name'];
            }

            $entry = [
                'invoice_item_id' => (int)$row['invoice_item_id'],
                'item_type' => $type,
                'service_id' => $row['service_id'] !== null ? (int)$row['service_id'] : null,
                'description' => $desc,
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
            ];

            if ($type === self::ITEM_TYPE_MEDICATION) {
                $medicationItems[] = $entry;
                $calcMeds += $lineTotal;
            } else {
                $serviceItems[] = $entry;
                $calcServices += $lineTotal;
            }
            $allItems[] = $entry;
        }

        $servicesSubtotal = round((float)$inv['services_subtotal'], 2);
        $medicationsSubtotal = round((float)$inv['medications_subtotal'], 2);
        $totalAmount = round((float)$inv['total_amount'], 2);

        if (!empty($allItems)) {
            $servicesSubtotal = round($calcServices, 2);
            $medicationsSubtotal = round($calcMeds, 2);
            $totalAmount = round($servicesSubtotal + $medicationsSubtotal, 2);
        }

        $isPaid = strtolower((string)$inv['invoice_status']) === 'paid';
        $settledUtc = $isPaid
            ? (string)($inv['payment_date'] ?? $inv['invoice_date'] ?? $inv['updated_at'] ?? '')
            : null;
        $settledManila = $settledUtc !== null && $settledUtc !== ''
            ? self::formatUtcToManila($settledUtc)
            : null;

        return [
            'invoice_id' => $invoiceId,
            'appointment_id' => $appointmentId,
            'invoice_status' => (string)$inv['invoice_status'],
            'is_paid' => $isPaid,
            'is_waived' => (int)($inv['is_waived'] ?? 0) === 1,
            'waiver_reason' => (string)($inv['waiver_reason'] ?? ''),
            'billed_by_employee_id' => $inv['billed_by_employee_id'] !== null ? (int)$inv['billed_by_employee_id'] : null,
            'billed_by_name' => trim((string)($inv['billed_by_name'] ?? '')),
            'payment_method' => (string)($inv['payment_method'] ?? ((int)($inv['is_waived'] ?? 0) === 1 ? 'waived' : '')),
            'paid_amount' => round((float)($inv['paid_amount'] ?? 0), 2),
            'settled_at_utc' => $settledUtc,
            'settled_at_manila' => $settledManila,
            'services_subtotal' => $servicesSubtotal,
            'medications_subtotal' => $medicationsSubtotal,
            'total_amount' => $totalAmount,
            'service_items' => $serviceItems,
            'medication_items' => $medicationItems,
            'items' => $allItems,
        ];
    }

    /**
     * Validate and normalize client-submitted hybrid line items strictly on the server.
     * - SERVICE items: accept ONLY `service_id` and `quantity >= 1`; ALWAYS look up active catalog name & price.
     * - MEDICATION items: accept `description` (trimmed, 1..255), `quantity >= 1`, `unit_price >= 0.00`; force `service_id = null`.
     * - Recomputes every `line_total`, `services_subtotal`, `medications_subtotal`, `total_amount`.
     *
     * @param array<int, mixed> $rawItems
     * @return array{
     *   ok:bool,
     *   error?:string,
     *   items?:array<int, array{item_type:string, service_id:?int, description:string, quantity:int, unit_price:float, line_total:float}>,
     *   services_subtotal?:float,
     *   medications_subtotal?:float,
     *   total_amount?:float
     * }
     */
    public static function validateAndPriceItems(PDO $db, array $rawItems): array
    {
        // Load active medical services map indexed by service_id
        $catalogStmt = $db->query(
            "SELECT service_id, service_name, base_price
             FROM service
             WHERE service_category = 'medical'
               AND service_status = 'active'"
        );
        $catalogMap = [];
        foreach ($catalogStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $catalogMap[(int)$row['service_id']] = [
                'service_name' => (string)$row['service_name'],
                'base_price' => round((float)$row['base_price'], 2),
            ];
        }

        $validated = [];
        $servicesSubtotal = 0.0;
        $medicationsSubtotal = 0.0;

        foreach ($rawItems as $idx => $raw) {
            if (!is_array($raw)) {
                return ['ok' => false, 'error' => 'Invalid line item format at position #' . ($idx + 1) . '.'];
            }

            $type = strtoupper(trim((string)($raw['item_type'] ?? '')));
            if (!in_array($type, [self::ITEM_TYPE_SERVICE, self::ITEM_TYPE_MEDICATION], true)) {
                return ['ok' => false, 'error' => 'Invalid item_type at line #' . ($idx + 1) . '. Must be SERVICE or MEDICATION.'];
            }

            $qtyRaw = $raw['quantity'] ?? null;
            if ($qtyRaw === null || $qtyRaw === '' || !is_numeric($qtyRaw) || (int)$qtyRaw != (float)$qtyRaw) {
                return ['ok' => false, 'error' => 'Quantity must be a whole number >= 1 at line #' . ($idx + 1) . '.'];
            }
            $qty = (int)$qtyRaw;
            if ($qty < 1 || $qty > 9999) {
                return ['ok' => false, 'error' => 'Quantity must be between 1 and 9,999 at line #' . ($idx + 1) . '.'];
            }

            if ($type === self::ITEM_TYPE_SERVICE) {
                $sidRaw = $raw['service_id'] ?? null;
                if ($sidRaw === null || $sidRaw === '' || !is_numeric($sidRaw) || (int)$sidRaw <= 0) {
                    return ['ok' => false, 'error' => 'A valid medical service must be selected at line #' . ($idx + 1) . '.'];
                }
                $serviceId = (int)$sidRaw;
                if (!isset($catalogMap[$serviceId])) {
                    return ['ok' => false, 'error' => "Medical service #{$serviceId} is not active or not found in the Medical Services Catalog."];
                }

                // Strictly ignore any client-submitted unit_price or description
                $catalog = $catalogMap[$serviceId];
                $unitPrice = $catalog['base_price'];
                $description = mb_substr(trim($catalog['service_name']), 0, 255);
                $lineTotal = round($qty * $unitPrice, 2);

                $servicesSubtotal += $lineTotal;
                $validated[] = [
                    'item_type' => self::ITEM_TYPE_SERVICE,
                    'service_id' => $serviceId,
                    'description' => $description,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                ];
            } else {
                // MEDICATION: manual description + manual unit_price >= 0.00, service_id = NULL
                $description = trim((string)($raw['description'] ?? ''));
                if ($description === '') {
                    return ['ok' => false, 'error' => 'Medication / treatment description is required at line #' . ($idx + 1) . '.'];
                }
                if (mb_strlen($description) > 255) {
                    return ['ok' => false, 'error' => 'Medication / treatment description must be 255 characters or fewer at line #' . ($idx + 1) . '.'];
                }

                $priceRaw = $raw['unit_price'] ?? null;
                if ($priceRaw === null || $priceRaw === '' || !is_numeric($priceRaw)) {
                    return ['ok' => false, 'error' => 'A valid numeric Unit Price (>= 0.00) is required for "' . $description . '".'];
                }
                $unitPrice = round((float)$priceRaw, 2);
                if (!is_finite($unitPrice) || $unitPrice < 0.0 || $unitPrice > 9999999.99) {
                    return ['ok' => false, 'error' => 'Unit Price must be between ₱0.00 and ₱9,999,999.99 for "' . $description . '".'];
                }

                $lineTotal = round($qty * $unitPrice, 2);
                $medicationsSubtotal += $lineTotal;
                $validated[] = [
                    'item_type' => self::ITEM_TYPE_MEDICATION,
                    'service_id' => null,
                    'description' => $description,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                ];
            }
        }

        $servicesSubtotal = round($servicesSubtotal, 2);
        $medicationsSubtotal = round($medicationsSubtotal, 2);
        $totalAmount = round($servicesSubtotal + $medicationsSubtotal, 2);

        return [
            'ok' => true,
            'items' => $validated,
            'services_subtotal' => $servicesSubtotal,
            'medications_subtotal' => $medicationsSubtotal,
            'total_amount' => $totalAmount,
        ];
    }

    /**
     * Save draft line items for an unpaid Unit-2 invoice.
     * Rejects PAID invoices with 409 Conflict.
     *
     * @param array<int, mixed> $rawItems
     * @return array<string, mixed>
     */
    public static function saveDraft(
        PDO $db,
        int $appointmentId,
        array $rawItems,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $priced = self::validateAndPriceItems($db, $rawItems);
        if (!$priced['ok']) {
            return ['ok' => false, 'code' => 422, 'error' => (string)$priced['error']];
        }

        $db->beginTransaction();
        try {
            $apptStmt = $db->prepare(
                "SELECT a.appointment_id, a.business_unit_id, st.status_name
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 WHERE a.appointment_id = ? AND a.business_unit_id = ?
                 FOR UPDATE"
            );
            $apptStmt->execute([$appointmentId, self::VET_CLINIC_UNIT_ID]);
            $appt = $apptStmt->fetch(PDO::FETCH_ASSOC);
            if (!$appt) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'error' => 'Appointment not found in Veterinary Clinic.'];
            }

            if (in_array((string)$appt['status_name'], ['Cancelled', 'Rejected'], true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => 'Cannot edit billing for a cancelled or rejected appointment.'];
            }

            $invStmt = $db->prepare(
                "SELECT invoice_id, invoice_status
                 FROM service_invoice
                 WHERE appointment_id = ?
                 FOR UPDATE"
            );
            $invStmt->execute([$appointmentId]);
            $inv = $invStmt->fetch(PDO::FETCH_ASSOC);

            if ($inv && strtolower((string)$inv['invoice_status']) === 'paid') {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'error' => 'This invoice has already been PAID and is locked from further edits.'];
            }

            $servicesSub = (float)$priced['services_subtotal'];
            $medsSub = (float)$priced['medications_subtotal'];
            $totalAmt = (float)$priced['total_amount'];

            if ($inv) {
                $invoiceId = (int)$inv['invoice_id'];
                $db->prepare(
                    "UPDATE service_invoice
                     SET services_subtotal = ?,
                         medications_subtotal = ?,
                         total_amount = ?,
                         invoice_status = 'draft',
                         updated_at = NOW()
                     WHERE invoice_id = ?"
                )->execute([$servicesSub, $medsSub, $totalAmt, $invoiceId]);
            } else {
                $db->prepare(
                    "INSERT INTO service_invoice (
                         appointment_id, invoice_date, total_amount, invoice_status,
                         services_subtotal, medications_subtotal
                     ) VALUES (?, NOW(), ?, 'draft', ?, ?)"
                )->execute([$appointmentId, $totalAmt, $servicesSub, $medsSub]);
                $invoiceId = (int)$db->lastInsertId();
            }

            // Replace draft line items atomically
            $db->prepare("DELETE FROM invoice_item WHERE invoice_id = ?")->execute([$invoiceId]);
            $insItem = $db->prepare(
                "INSERT INTO invoice_item (
                     invoice_id, item_type, performed_service_id, service_id,
                     description, unit_price, quantity, line_total
                 ) VALUES (?, ?, NULL, ?, ?, ?, ?, ?)"
            );
            foreach ($priced['items'] as $item) {
                $insItem->execute([
                    $invoiceId,
                    $item['item_type'],
                    $item['service_id'],
                    $item['description'],
                    $item['unit_price'],
                    $item['quantity'],
                    $item['line_total'],
                ]);
            }

            Audit::record(
                $db,
                'vetclinic.billing.draft_saved',
                sprintf(
                    'Saved draft invoice #%d for Unit-2 appointment #%d (Services: %.2f, Medications: %.2f, Total: %.2f).',
                    $invoiceId,
                    $appointmentId,
                    $servicesSub,
                    $medsSub,
                    $totalAmt
                ),
                self::VET_CLINIC_UNIT_ID,
                $actorUserId,
                $actorEmployeeId,
                null,
                'draft',
                'service_invoice',
                $invoiceId
            );

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'error' => 'Failed to save draft invoice: ' . $e->getMessage()];
        }

        return [
            'ok' => true,
            'code' => 200,
            'invoice' => self::loadInvoiceState($db, $appointmentId),
        ];
    }

    /**
     * Atomically validate, lock, persist, and settle a Unit-2 invoice as PAID.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function settleInvoice(
        PDO $db,
        int $appointmentId,
        array $payload,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $hasSubmittedItems = array_key_exists('items', $payload) && is_array($payload['items']);
        $paymentMethod = strtolower(trim((string)($payload['payment_method'] ?? 'cash')));
        $paymentReceivedRaw = $payload['payment_received'] ?? 0;
        $paymentReceived = is_numeric($paymentReceivedRaw) ? round((float)$paymentReceivedRaw, 2) : -1.0;
        $isWaivedInput = !empty($payload['is_waived']) && (string)$payload['is_waived'] !== '0' && $payload['is_waived'] !== false;
        $waiverReasonInput = trim((string)($payload['waiver_reason'] ?? ''));

        if (mb_strlen($waiverReasonInput) > 255) {
            return ['ok' => false, 'code' => 422, 'error' => 'Waiver reason must be 255 characters or fewer.'];
        }

        $db->beginTransaction();
        try {
            $apptStmt = $db->prepare(
                "SELECT a.*, st.status_name
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 WHERE a.appointment_id = ? AND a.business_unit_id = ?
                 FOR UPDATE"
            );
            $apptStmt->execute([$appointmentId, self::VET_CLINIC_UNIT_ID]);
            $appt = $apptStmt->fetch(PDO::FETCH_ASSOC);

            if (!$appt) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'error' => 'Appointment not found in Veterinary Clinic.'];
            }

            if (in_array((string)$appt['status_name'], ['Cancelled', 'Rejected'], true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => 'Cannot settle billing for a cancelled or rejected appointment.'];
            }

            $invStmt = $db->prepare(
                "SELECT invoice_id, invoice_status
                 FROM service_invoice
                 WHERE appointment_id = ?
                 FOR UPDATE"
            );
            $invStmt->execute([$appointmentId]);
            $inv = $invStmt->fetch(PDO::FETCH_ASSOC);

            if ($inv && strtolower((string)$inv['invoice_status']) === 'paid') {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'error' => 'This invoice has already been settled and paid. Further edits are prohibited.'];
            }

            // Determine items to price: either submitted items or existing draft items
            if ($hasSubmittedItems) {
                $rawItems = $payload['items'];
            } elseif ($inv) {
                $existingStmt = $db->prepare(
                    "SELECT item_type, service_id, description, quantity, unit_price
                     FROM invoice_item
                     WHERE invoice_id = ?
                     ORDER BY invoice_item_id ASC"
                );
                $existingStmt->execute([(int)$inv['invoice_id']]);
                $rawItems = $existingStmt->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $rawItems = [];
            }

            $priced = self::validateAndPriceItems($db, $rawItems);
            if (!$priced['ok']) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => (string)$priced['error']];
            }

            $servicesSub = (float)$priced['services_subtotal'];
            $medsSub = (float)$priced['medications_subtotal'];
            $totalAmount = (float)$priced['total_amount'];

            // Zero-Total Settlement Guardrail
            if ($totalAmount <= 0.00) {
                if (!$isWaivedInput || $waiverReasonInput === '') {
                    $db->rollBack();
                    return [
                        'ok' => false,
                        'code' => 422,
                        'error' => 'Cannot mark a ₱0.00 invoice as PAID unless "Waive Fee / No Charge Follow-Up" is checked and a waiver reason is provided.',
                    ];
                }
                $finalIsWaived = 1;
                $finalWaiverReason = $waiverReasonInput;
                $finalPaymentMethod = 'waived';
                $finalPaymentReceived = 0.00;
                $changeDue = 0.00;
            } else {
                // Non-zero total: force is_waived = 0 and waiver_reason = NULL
                $finalIsWaived = 0;
                $finalWaiverReason = null;

                if (!in_array($paymentMethod, self::ALLOWED_PAYMENT_METHODS, true)) {
                    $db->rollBack();
                    return ['ok' => false, 'code' => 422, 'error' => 'Please choose a valid payment method (Cash, GCash, Maya, Other).'];
                }
                if ($paymentReceived < $totalAmount) {
                    $db->rollBack();
                    return [
                        'ok' => false,
                        'code' => 422,
                        'error' => sprintf(
                            'Payment Received (₱%s) cannot be less than Grand Total (₱%s).',
                            number_format(max(0.0, $paymentReceived), 2),
                            number_format($totalAmount, 2)
                        ),
                    ];
                }
                $finalPaymentMethod = $paymentMethod;
                $finalPaymentReceived = $paymentReceived;
                $changeDue = round($paymentReceived - $totalAmount, 2);
            }

            // Upsert parent service_invoice as PAID
            if ($inv) {
                $invoiceId = (int)$inv['invoice_id'];
                $db->prepare(
                    "UPDATE service_invoice
                     SET invoice_date = NOW(),
                         total_amount = ?,
                         invoice_status = 'paid',
                         billed_by_employee_id = ?,
                         is_waived = ?,
                         waiver_reason = ?,
                         services_subtotal = ?,
                         medications_subtotal = ?,
                         updated_at = NOW()
                     WHERE invoice_id = ?"
                )->execute([
                    $totalAmount,
                    $actorEmployeeId,
                    $finalIsWaived,
                    $finalWaiverReason,
                    $servicesSub,
                    $medsSub,
                    $invoiceId,
                ]);
            } else {
                $db->prepare(
                    "INSERT INTO service_invoice (
                         appointment_id, invoice_date, total_amount, invoice_status,
                         billed_by_employee_id, is_waived, waiver_reason,
                         services_subtotal, medications_subtotal
                     ) VALUES (?, NOW(), ?, 'paid', ?, ?, ?, ?, ?)"
                )->execute([
                    $appointmentId,
                    $totalAmount,
                    $actorEmployeeId,
                    $finalIsWaived,
                    $finalWaiverReason,
                    $servicesSub,
                    $medsSub,
                ]);
                $invoiceId = (int)$db->lastInsertId();
            }

            // Persist server-validated invoice_item rows
            $db->prepare("DELETE FROM invoice_item WHERE invoice_id = ?")->execute([$invoiceId]);
            $insItem = $db->prepare(
                "INSERT INTO invoice_item (
                     invoice_id, item_type, performed_service_id, service_id,
                     description, unit_price, quantity, line_total
                 ) VALUES (?, ?, NULL, ?, ?, ?, ?, ?)"
            );
            foreach ($priced['items'] as $item) {
                $insItem->execute([
                    $invoiceId,
                    $item['item_type'],
                    $item['service_id'],
                    $item['description'],
                    $item['unit_price'],
                    $item['quantity'],
                    $item['line_total'],
                ]);
            }

            // Record payment row when total > 0.00
            if ($totalAmount > 0.00) {
                $db->prepare(
                    "INSERT INTO payment (invoice_id, payment_type, amount, payment_method, payment_status, payment_date)
                     VALUES (?, 'payment', ?, ?, 'completed', NOW())"
                )->execute([$invoiceId, $totalAmount, $finalPaymentMethod]);
            }

            // Mark any legacy performed_service rows as completed
            $db->prepare(
                "UPDATE performed_service ps
                 JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
                 SET ps.performed_status = 'completed', ps.updated_at = NOW()
                 WHERE ap.appointment_id = ? AND ps.performed_status != 'completed'"
            )->execute([$appointmentId]);

            // Update appointment status to Completed
            $completedStatusId = (int)$db->query(
                "SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Completed' LIMIT 1"
            )->fetchColumn();

            if ($completedStatusId > 0) {
                $db->prepare(
                    "UPDATE appointment
                     SET appointment_status_id = ?,
                         appointment_end = COALESCE(appointment_end, NOW()),
                         updated_at = NOW()
                     WHERE appointment_id = ?"
                )->execute([$completedStatusId, $appointmentId]);
            }

            // Append concise billing settlement metadata to appointment notes for legacy compatibility
            $rawNotes = (string)($appt['notes'] ?? '');
            $meta = [
                'billed_by_employee_id' => $actorEmployeeId,
                'payment_method' => strtoupper($finalPaymentMethod),
                'services_subtotal' => $servicesSub,
                'medications_subtotal' => $medsSub,
                'total_cost' => $totalAmount,
                'payment_received' => $finalPaymentReceived,
                'change' => $changeDue,
                'is_waived' => $finalIsWaived === 1,
                'waiver_reason' => $finalWaiverReason,
                'settled_at' => gmdate('Y-m-d H:i:s'),
            ];
            $appendNote = "\n[Billing Settled: " . self::formatUtcToManila(gmdate('Y-m-d H:i:s'))
                . ' | Method: ' . strtoupper($finalPaymentMethod)
                . ' | Total: ₱' . number_format($totalAmount, 2)
                . ($finalIsWaived === 1 ? ' | WAIVED: ' . $finalWaiverReason : ' | Paid: ₱' . number_format($finalPaymentReceived, 2) . ' | Change: ₱' . number_format($changeDue, 2))
                . ' | Meta: ' . json_encode($meta, JSON_UNESCAPED_SLASHES) . ']';
            $db->prepare("UPDATE appointment SET notes = ? WHERE appointment_id = ?")
                ->execute([$rawNotes . $appendNote, $appointmentId]);

            Audit::record(
                $db,
                'vetclinic.billing.settle',
                sprintf(
                    'Settled Unit-2 invoice #%d for appointment #%d (Services: %.2f, Medications: %.2f, Total: %.2f, Method: %s%s).',
                    $invoiceId,
                    $appointmentId,
                    $servicesSub,
                    $medsSub,
                    $totalAmount,
                    $finalPaymentMethod,
                    $finalIsWaived === 1 ? ', WAIVED: ' . $finalWaiverReason : ''
                ),
                self::VET_CLINIC_UNIT_ID,
                $actorUserId,
                $actorEmployeeId,
                'draft',
                'paid',
                'service_invoice',
                $invoiceId
            );

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'error' => 'Failed to settle invoice: ' . $e->getMessage()];
        }

        return [
            'ok' => true,
            'code' => 200,
            'invoice' => self::loadInvoiceState($db, $appointmentId),
            'receipt' => self::loadReceipt($db, $appointmentId),
        ];
    }

    /**
     * Load printable/viewable receipt payload with separated Medical Services and Medications sections.
     *
     * @return array<string, mixed>|null
     */
    public static function loadReceipt(PDO $db, int $appointmentId): ?array
    {
        $apptStmt = $db->prepare(
            "SELECT a.appointment_id, a.preferred_date, a.notes,
                    c.customer_id, c.first_name, c.last_name, c.phone
             FROM appointment a
             JOIN customer c ON c.customer_id = a.customer_id
             WHERE a.appointment_id = ? AND a.business_unit_id = ?
             LIMIT 1"
        );
        $apptStmt->execute([$appointmentId, self::VET_CLINIC_UNIT_ID]);
        $appt = $apptStmt->fetch(PDO::FETCH_ASSOC);
        if (!$appt) {
            return null;
        }

        $invoice = self::loadInvoiceState($db, $appointmentId);
        if ($invoice['invoice_id'] === null) {
            return null;
        }

        // Resolve customer display name (supporting guest walk-ins)
        $notesRaw = (string)($appt['notes'] ?? '');
        $firstLine = trim((string)(preg_split('/\R/', $notesRaw)[0] ?? ''));
        $notesData = json_decode($firstLine, true);
        if (is_array($notesData) && !empty($notesData['walk_in']) && ($notesData['customer_type'] ?? '') === 'guest') {
            $customerName = trim((string)($notesData['customer_name'] ?? 'Walk-in Guest'));
            $customerPhone = trim((string)($notesData['customer_phone'] ?? ''));
        } else {
            $customerName = trim((string)$appt['first_name'] . ' ' . (string)$appt['last_name']);
            $customerPhone = trim((string)($appt['phone'] ?? ''));
        }

        // Load pet names
        $petStmt = $db->prepare(
            "SELECT p.pet_name, p.species, p.breed
             FROM appointment_pet ap
             JOIN pet p ON p.pet_id = ap.pet_id
             WHERE ap.appointment_id = ?
             ORDER BY ap.appointment_pet_id ASC"
        );
        $petStmt->execute([$appointmentId]);
        $pets = array_map(
            static fn(array $p): string => (string)$p['pet_name'] . ' (' . (trim((string)($p['breed'] ?? '')) ?: (string)$p['species']) . ')',
            $petStmt->fetchAll(PDO::FETCH_ASSOC)
        );

        // Extract payment_received & change from settlement metadata if present
        $paymentReceived = $invoice['paid_amount'];
        $changeDue = 0.0;
        if (preg_match('/"payment_received":([\d.]+)/', $notesRaw, $m)) {
            $paymentReceived = round((float)$m[1], 2);
        }
        if (preg_match('/"change":([\d.]+)/', $notesRaw, $m)) {
            $changeDue = round((float)$m[1], 2);
        }

        return [
            'invoice_id' => $invoice['invoice_id'],
            'invoice_number' => 'INV-' . str_pad((string)$invoice['invoice_id'], 6, '0', STR_PAD_LEFT),
            'appointment_id' => $appointmentId,
            'invoice_status' => strtoupper($invoice['invoice_status']),
            'is_paid' => $invoice['is_paid'],
            'is_waived' => $invoice['is_waived'],
            'waiver_reason' => $invoice['waiver_reason'],
            'customer_name' => $customerName,
            'customer_phone' => $customerPhone,
            'pets_summary' => !empty($pets) ? implode(', ', $pets) : '—',
            'service_items' => $invoice['service_items'],
            'medication_items' => $invoice['medication_items'],
            'services_subtotal' => $invoice['services_subtotal'],
            'medications_subtotal' => $invoice['medications_subtotal'],
            'total_amount' => $invoice['total_amount'],
            'payment_method' => strtoupper($invoice['payment_method'] ?: ($invoice['is_waived'] ? 'WAIVED' : 'CASH')),
            'payment_received' => $paymentReceived,
            'change_due' => $changeDue,
            'settled_at_manila' => $invoice['settled_at_manila'] ?? self::formatUtcToManila(gmdate('Y-m-d H:i:s')),
            'processed_by' => $invoice['billed_by_name'] !== '' ? $invoice['billed_by_name'] : 'Veterinary Clinic Staff',
        ];
    }

    /**
     * Format a UTC DATETIME/TIMESTAMP string into Asia/Manila human-readable timestamp.
     */
    public static function formatUtcToManila(string $utcDateTime): string
    {
        try {
            $dt = new DateTimeImmutable($utcDateTime, new DateTimeZone('UTC'));
            return $dt->setTimezone(new DateTimeZone('Asia/Manila'))->format('M j, Y g:i A') . ' (PHT)';
        } catch (\Throwable $e) {
            return $utcDateTime;
        }
    }
}
