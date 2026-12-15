<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Session;
use App\Services\VetClinicalAuthService;
use App\Services\VetClinicalSettingsService;
use App\Services\VetClinicalWorkflowService;

/**
 * Veterinary Clinic (Unit 2) Stage 3 Customer-Facing Clinical Controller.
 *
 * Provides:
 * - Pet medical history list (strictly scoped to owning active customer & business_unit_id = 2).
 * - Read-only 6-section customer consultation view (omits empty sections, hides staff-only/DRAFT
 *   details, always displays Section 05 Digital Referral Slip, gates report downloads & interpretations
 *   on COMPLETED tests via VetClinicalWorkflowService::getConsultationDetail(..., true)).
 * - Printable Digital Prescription & Discharge Instructions sheet (accessible by owning customer
 *   once finalized or explicitly issued, and by authorized Unit-2 staff for handoff).
 */
final class CustomerClinicalController extends Controller
{
    private const UNIT_ID = VetClinicalWorkflowService::UNIT_ID;

    /**
     * Eligibility rule for customer Digital Rx & Discharge export:
     * Customers may retrieve the Digital Rx / Discharge sheet ONLY when the consultation is
     * FINALIZED / REVISED, OR when discharge instructions have been explicitly issued
     * (discharge_issued_at IS NOT NULL) or at least one ACTIVE prescription exists.
     * Unissued/draft consultations without discharge or prescriptions are strictly denied.
     */
    public static function isCustomerDischargeSummaryEligible(array $detail): bool
    {
        $rec = $detail['record'] ?? [];
        $status = (string)($rec['record_status'] ?? '');
        if ($status === 'CLOSED_INCOMPLETE') {
            return false;
        }

        $hasDischarge = !empty($rec['discharge_issued_at'])
            || trim((string)($rec['home_care_instructions'] ?? '')) !== ''
            || trim((string)($rec['warning_signs'] ?? '')) !== ''
            || trim((string)($rec['follow_up_instructions'] ?? '')) !== '';

        $hasActiveRx = false;
        foreach ($detail['prescriptions'] ?? [] as $rx) {
            if ((string)($rx['rx_status'] ?? '') === 'ACTIVE') {
                $hasActiveRx = true;
                break;
            }
        }

        if (in_array($status, VetClinicalWorkflowService::SIGNED_RECORD_STATUSES, true)) {
            return true;
        }

        return $hasDischarge || $hasActiveRx;
    }

    /**
     * GET /pets/{id}/consultations — Pet Medical History list for the owning customer.
     */
    public function petConsultations(int $id): void
    {
        [, $cid] = $this->requireCustomer();

        $pStmt = $this->db->prepare("SELECT * FROM pet WHERE pet_id = ? LIMIT 1");
        $pStmt->execute([$id]);
        $pet = $pStmt->fetch();
        if (!$pet || (int)$pet['customer_id'] !== $cid) {
            $this->notFound();
        }

        $settings = VetClinicalSettingsService::getSettings($this->db);

        $rStmt = $this->db->prepare(
            "SELECT mr.medical_record_id, mr.record_number,
                    COALESCE(ce_latest.visit_status, mr.record_status) AS record_status,
                    COALESCE(ce_latest.assessment_stage, mr.assessment_stage) AS assessment_stage,
                    COALESCE(ce_latest.finalization_type, mr.finalization_type) AS finalization_type,
                    mr.has_post_finalization_addendum,
                    COALESCE(ce_latest.encounter_started_at, mr.encounter_started_at) AS encounter_started_at,
                    mr.initial_assessment_completed_at,
                    COALESCE(ce_latest.intake_completed_at, ce_latest.encounter_started_at, mr.initial_assessment_completed_at, mr.encounter_started_at) AS header_display_at,
                    COALESCE(
                        NULLIF(TRIM(CONCAT(att_ce.first_name, ' ', att_ce.last_name)), ''),
                        NULLIF(TRIM(CONCAT(att_fin.first_name, ' ', att_fin.last_name)), ''),
                        NULLIF(TRIM(CONCAT(att.first_name, ' ', att.last_name)), '')
                    ) AS attending_name,
                    (SELECT COUNT(*) FROM clinical_encounter ce
                      WHERE ce.medical_record_id = mr.medical_record_id
                        AND ce.business_unit_id = mr.business_unit_id) AS encounter_count
             FROM medical_record mr
             LEFT JOIN clinical_encounter ce_latest
               ON ce_latest.encounter_id = (
                   SELECT ce_sub.encounter_id
                   FROM clinical_encounter ce_sub
                   WHERE ce_sub.medical_record_id = mr.medical_record_id
                     AND ce_sub.business_unit_id = mr.business_unit_id
                   ORDER BY ce_sub.visit_number DESC, ce_sub.encounter_id DESC
                   LIMIT 1
               )
             LEFT JOIN employee att ON att.employee_id = mr.attending_employee_id
             LEFT JOIN employee att_ce ON att_ce.employee_id = ce_latest.attending_employee_id
             LEFT JOIN employee att_fin ON att_fin.employee_id = ce_latest.finalized_by_employee_id
             WHERE mr.pet_id = ? AND mr.customer_id = ? AND mr.business_unit_id = ?
             ORDER BY COALESCE(ce_latest.intake_completed_at, ce_latest.encounter_started_at, mr.initial_assessment_completed_at, mr.encounter_started_at) DESC, mr.medical_record_id DESC"
        );
        $rStmt->execute([$id, $cid, self::UNIT_ID]);
        $consultations = $rStmt->fetchAll();

        $this->render('customer_clinical/pet_consultations', [
            'title' => $pet['pet_name'] . ' — Medical History',
            'pet' => $pet,
            'consultations' => $consultations,
            'settings' => $settings,
        ]);
    }

    /**
     * GET /customer/consultations/{id} — Read-only 6-section customer consultation view.
     */
    public function showConsultation(int $id): void
    {
        [, $cid] = $this->requireCustomer();

        $requestedVisitId = isset($_GET['visit_id']) ? (int)$_GET['visit_id'] : (isset($_GET['encounter_id']) ? (int)$_GET['encounter_id'] : 0);
        $detail = VetClinicalWorkflowService::getConsultationDetail($this->db, $id, true, $requestedVisitId > 0 ? $requestedVisitId : null);
        if (!$detail || (int)$detail['record']['customer_id'] !== $cid) {
            $this->notFound();
        }

        // Filter out staff-only DRAFT encounters (keep COMPLETED/SKIPPED or encounters with Vet Exam findings)
        $visibleEncounters = array_values(array_filter(
            $detail['encounters'],
            static function (array $enc): bool {
                return (string)($enc['intake_status'] ?? '') !== 'DRAFT'
                    || trim((string)($enc['vet_exam_findings'] ?? '')) !== '';
            }
        ));

        // Default to newest visible encounter tab
        $requestedEncId = isset($_GET['encounter_id']) ? (int)$_GET['encounter_id'] : 0;
        $activeEncounter = null;
        if ($visibleEncounters !== []) {
            foreach ($visibleEncounters as $enc) {
                if ((int)$enc['encounter_id'] === $requestedEncId) {
                    $activeEncounter = $enc;
                    break;
                }
            }
            if ($activeEncounter === null) {
                $activeEncounter = $visibleEncounters[count($visibleEncounters) - 1];
            }
        }

        $canPrintDischarge = self::isCustomerDischargeSummaryEligible($detail);
        $branch = $this->getUnit2MainBranch();

        $this->render('customer_clinical/consultation', [
            'title' => 'Consultation ' . $detail['record']['record_number'] . ' — ' . $detail['record']['pet_name'],
            'detail' => $detail,
            'branch' => $branch,
            'visibleEncounters' => $visibleEncounters,
            'activeEncounter' => $activeEncounter,
            'canPrintDischarge' => $canPrintDischarge,
        ]);
    }

    /**
     * GET /customer/consultations/{id}/digital-rx/download
     *
     * Customer-only Digital Rx & Discharge PDF download endpoint.
     * Enforces customer authentication BEFORE any clinical data lookup, normalizes
     * missing/non-owned records to 404, and enforces discharge/Rx eligibility (403).
     */
    public function customerDigitalRxPdf(int $id): void
    {
        [, $cid] = $this->requireCustomer();

        $requestedVisitId = isset($_GET['visit_id']) ? (int)$_GET['visit_id'] : (isset($_GET['encounter_id']) ? (int)$_GET['encounter_id'] : 0);
        $detail = VetClinicalWorkflowService::getConsultationDetail($this->db, $id, true, $requestedVisitId > 0 ? $requestedVisitId : null);
        if (!$detail || (int)$detail['record']['customer_id'] !== $cid) {
            $this->notFound();
        }
        if (!self::isCustomerDischargeSummaryEligible($detail)) {
            $this->forbidden('Digital prescription and discharge instructions are not yet available for this consultation.');
        }

        // TODO: replace mock PDF with dynamic generator
        $pdfPath = dirname(__DIR__, 2) . '/storage/templates/mock_digital_rx_discharge.pdf';
        if (!is_file($pdfPath) || !is_readable($pdfPath)) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Digital Rx PDF template is unavailable.';
            exit;
        }

        $safeRecordNumber = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)($detail['record']['record_number'] ?? $id));
        if ($safeRecordNumber === null || $safeRecordNumber === '') {
            $safeRecordNumber = (string)$id;
        }
        $activeRxList = array_filter(
            $detail['prescriptions'] ?? [],
            static function (array $rx): bool {
                $st = strtoupper((string)($rx['rx_status'] ?? 'ACTIVE'));
                return $st !== 'DISCONTINUED' && $st !== 'CANCELLED';
            }
        );
        $filePrefix = $activeRxList !== [] ? 'Medical-Record-Digital-Rx-' : 'Medical-Record-';
        $bytes = (int)filesize($pdfPath);

        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . $filePrefix . $safeRecordNumber . '.pdf"');
            header('Content-Length: ' . $bytes);
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store');
        }

        readfile($pdfPath);
        exit;
    }

    /**
     * GET /customer/consultations/{id}/discharge-summary
     *
     * Customer-only Digital Prescription & Discharge Instructions sheet.
     * Enforces customer authentication BEFORE any clinical data lookup.
     */
    public function customerDischargeSummary(int $id): void
    {
        [, $cid] = $this->requireCustomer();

        $requestedVisitId = isset($_GET['visit_id']) ? (int)$_GET['visit_id'] : (isset($_GET['encounter_id']) ? (int)$_GET['encounter_id'] : 0);
        $detail = VetClinicalWorkflowService::getConsultationDetail($this->db, $id, true, $requestedVisitId > 0 ? $requestedVisitId : null);
        if (!$detail || (int)$detail['record']['customer_id'] !== $cid) {
            $this->notFound();
        }
        if (!self::isCustomerDischargeSummaryEligible($detail)) {
            $this->forbidden('Digital prescription and discharge instructions are not yet available for this consultation.');
        }

        $this->renderDischargeSummary($detail, false);
    }

    /**
     * GET /vet/clinical/consultations/{id}/discharge-summary
     *
     * Unit-2 staff-only Digital Prescription & Discharge Instructions sheet for handoff.
     * Enforces active email-authenticated employee session, accepted invitation, and Unit-2
     * clinical read role BEFORE any clinical data lookup (returns 403, never 404, for unauthorized callers).
     */
    public function staffDischargeSummary(int $id): void
    {
        $userId = Session::get('user_id');
        if (!$userId) {
            Session::set('return_to', $_SERVER['REQUEST_URI'] ?? "/vet/clinical/consultations/{$id}/discharge-summary");
            $this->redirect('/login');
        }

        $baseContext = Session::get('base_context', Session::get('employee_id') ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');
        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            $this->forbidden('An email-authenticated Veterinary Clinic staff session is required.');
        }

        $uid = (int)$userId;
        $acctStmt = $this->db->prepare("SELECT account_status FROM user_account WHERE user_account_id = ? LIMIT 1");
        $acctStmt->execute([$uid]);
        if ((string)$acctStmt->fetchColumn() !== 'active') {
            $this->forbidden('Your account is not active.');
        }

        $this->requireInvitationAcceptedForSession(
            $uid,
            'Your employee account must complete invitation activation before viewing clinical discharge documents.'
        );

        $empStmt = $this->db->prepare(
            "SELECT employee_id FROM employee WHERE user_account_id = ? AND business_unit_id = ? AND employee_status = 'active' LIMIT 1"
        );
        $empStmt->execute([$uid, self::UNIT_ID]);
        $empId = $empStmt->fetchColumn();

        $auth = VetClinicalAuthService::assertUnit2Role(
            $this->db,
            $uid,
            $empId !== false ? (int)$empId : null,
            VetClinicalAuthService::ROLES_CLINICAL_STAFF_READ,
            'view clinical discharge summaries'
        );
        if (!$auth['ok']) {
            $this->forbidden((string)$auth['error']);
        }

        $requestedVisitId = isset($_GET['visit_id']) ? (int)$_GET['visit_id'] : (isset($_GET['encounter_id']) ? (int)$_GET['encounter_id'] : 0);
        $detail = VetClinicalWorkflowService::getConsultationDetail($this->db, $id, true, $requestedVisitId > 0 ? $requestedVisitId : null);
        if (!$detail) {
            $this->notFound();
        }

        $this->renderDischargeSummary($detail, true);
    }

    private function getUnit2MainBranch(): ?array
    {
        $branchStmt = $this->db->prepare(
            "SELECT branch_name, city, phone FROM branch WHERE business_unit_id = ? AND branch_status = 'active' ORDER BY branch_id ASC LIMIT 1"
        );
        $branchStmt->execute([self::UNIT_ID]);
        return $branchStmt->fetch() ?: null;
    }

    private function renderDischargeSummary(array $detail, bool $isStaffViewer): never
    {
        $branch = $this->getUnit2MainBranch();

        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: text/html; charset=UTF-8');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store');
        }

        require dirname(__DIR__) . '/Views/customer_clinical/discharge_summary.php';
        exit;
    }
}
