<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Unit-2 (Veterinary Clinic) Role-Based Access Control matrix enforcement.
 *
 * Enforces strict business_unit_id = 2 isolation, active account/employee checks,
 * pending-invitation blocks, and per-action role gates across Business Manager,
 * Receptionist, Vet Nurse, Veterinarian, and Customer viewers.
 */
final class VetClinicalAuthService
{
    public const UNIT_ID = 2;

    public const ROLES_BUSINESS_MANAGER = ['BUSINESS_MANAGER'];
    public const ROLES_RECEPTIONIST = ['RECEPTIONIST'];
    public const ROLES_NURSE = ['VETERINARY_NURSE_WORKSPACE', 'NURSE'];
    public const ROLES_VETERINARIAN = ['VETERINARIAN_WORKSPACE', 'VETERINARIAN'];
    public const ROLES_ASSISTANT = ['VETERINARY_TECHNICIAN_WORKSPACE', 'TECHNICIAN'];
    public const ROLES_ATTENDING_CLINICIANS = ['VETERINARIAN_WORKSPACE', 'VETERINARIAN', 'VETERINARY_NURSE_WORKSPACE', 'NURSE'];

    public const ROLES_CHECKIN_OR_LINK = ['RECEPTIONIST', 'VETERINARY_NURSE_WORKSPACE', 'NURSE'];
    public const ROLES_INTAKE_WRITERS = ['VETERINARY_TECHNICIAN_WORKSPACE', 'TECHNICIAN', 'VETERINARY_NURSE_WORKSPACE', 'NURSE', 'VETERINARIAN_WORKSPACE', 'VETERINARIAN'];
    public const ROLES_TREATMENT_WRITERS = ['VETERINARY_TECHNICIAN_WORKSPACE', 'TECHNICIAN', 'VETERINARY_NURSE_WORKSPACE', 'NURSE', 'VETERINARIAN_WORKSPACE', 'VETERINARIAN'];
    public const ROLES_REPORT_UPLOADERS = ['VETERINARY_NURSE_WORKSPACE', 'NURSE', 'VETERINARIAN_WORKSPACE', 'VETERINARIAN'];
    public const ROLES_FINALIZERS = ['VETERINARY_NURSE_WORKSPACE', 'NURSE', 'VETERINARIAN_WORKSPACE', 'VETERINARIAN'];
    public const ROLES_ADDENDUM_WRITERS = ['VETERINARY_NURSE_WORKSPACE', 'NURSE', 'VETERINARIAN_WORKSPACE', 'VETERINARIAN'];
    public const ROLES_COLLECTION_UPDATERS = ['RECEPTIONIST', 'VETERINARY_NURSE_WORKSPACE', 'NURSE', 'VETERINARIAN_WORKSPACE', 'VETERINARIAN'];
    public const ROLES_CLINICAL_STAFF_READ = ['BUSINESS_MANAGER', 'RECEPTIONIST', 'VETERINARY_NURSE_WORKSPACE', 'NURSE', 'VETERINARIAN_WORKSPACE', 'VETERINARIAN'];

    /**
     * Assert that the actor is an active Unit-2 employee holding at least one of $allowedRoles
     * (or an active Super Administrator).
     *
     * @param string[] $allowedRoles
     * @return array{ok:bool, code:int, error:?string, is_super_admin:bool, employee_id:?int}
     */
    public static function assertUnit2Role(
        PDO $db,
        int $actorUserId,
        ?int $actorEmployeeId,
        array $allowedRoles,
        string $actionDescription = 'perform this clinical action'
    ): array {
        if ($actorUserId <= 0) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => "Active Veterinary Clinic authorization is required to {$actionDescription}.",
                'is_super_admin' => false,
                'employee_id' => null,
            ];
        }

        // Active Super Administrator override
        $saStmt = $db->prepare(
            "SELECT 1 FROM user_account WHERE user_account_id = ? AND account_status = 'active' AND is_super_admin = 1 LIMIT 1"
        );
        $saStmt->execute([$actorUserId]);
        if ($saStmt->fetchColumn() !== false) {
            // If an employee ID is provided, verify it belongs to Unit 2 (so composite FKs never receive a cross-unit ID)
            $verifiedEmpId = null;
            if ($actorEmployeeId !== null && $actorEmployeeId > 0) {
                $eStmt = $db->prepare("SELECT employee_id FROM employee WHERE employee_id = ? AND business_unit_id = ? LIMIT 1");
                $eStmt->execute([$actorEmployeeId, self::UNIT_ID]);
                if ($eStmt->fetchColumn() !== false) {
                    $verifiedEmpId = $actorEmployeeId;
                }
            }
            return [
                'ok' => true,
                'code' => 200,
                'error' => null,
                'is_super_admin' => true,
                'employee_id' => $verifiedEmpId,
            ];
        }

        if ($actorEmployeeId === null || $actorEmployeeId <= 0) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => "Active Veterinary Clinic employee profile is required to {$actionDescription}.",
                'is_super_admin' => false,
                'employee_id' => null,
            ];
        }

        if (EmployeeInvitationService::isAccountBlockedByUnacceptedInvitation($db, $actorUserId)) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'Employee invitation activation must be completed before performing clinical actions.',
                'is_super_admin' => false,
                'employee_id' => null,
            ];
        }

        if ($allowedRoles === []) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => "Authorization denied to {$actionDescription}.",
                'is_super_admin' => false,
                'employee_id' => null,
            ];
        }

        $placeholders = implode(', ', array_fill(0, count($allowedRoles), '?'));
        $sql = "SELECT e.employee_id
                FROM user_account ua
                JOIN employee e
                  ON e.user_account_id = ua.user_account_id
                 AND e.employee_id = ?
                 AND e.business_unit_id = ?
                 AND e.employee_status = 'active'
                JOIN account_role ar
                  ON ar.user_account_id = ua.user_account_id
                 AND ar.business_unit_id = ?
                JOIN role r
                  ON r.role_id = ar.role_id
                 AND r.role_name IN ({$placeholders})
                WHERE ua.user_account_id = ?
                  AND ua.account_status = 'active'
                LIMIT 1";
        $params = array_merge([$actorEmployeeId, self::UNIT_ID, self::UNIT_ID], array_values($allowedRoles), [$actorUserId]);
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        if ($stmt->fetchColumn() === false) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => "You do not have permission in the Veterinary Clinic to {$actionDescription}.",
                'is_super_admin' => false,
                'employee_id' => null,
            ];
        }

        return [
            'ok' => true,
            'code' => 200,
            'error' => null,
            'is_super_admin' => false,
            'employee_id' => $actorEmployeeId,
        ];
    }

    public static function assertBusinessManager(PDO $db, int $userId, ?int $empId, string $action = 'update clinic settings'): array
    {
        return self::assertUnit2Role($db, $userId, $empId, self::ROLES_BUSINESS_MANAGER, $action);
    }

    public static function assertVeterinarian(PDO $db, int $userId, ?int $empId, string $action = 'perform veterinarian clinical actions'): array
    {
        return self::assertUnit2Role($db, $userId, $empId, self::ROLES_VETERINARIAN, $action);
    }

    public static function assertCheckInOrLinkActor(PDO $db, int $userId, ?int $empId): array
    {
        return self::assertUnit2Role($db, $userId, $empId, self::ROLES_CHECKIN_OR_LINK, 'check in a visit or link a revisit');
    }

    public static function assertIntakeWriter(PDO $db, int $userId, ?int $empId): array
    {
        return self::assertUnit2Role($db, $userId, $empId, self::ROLES_INTAKE_WRITERS, 'record Section 01 intake');
    }

    public static function assertTreatmentWriter(PDO $db, int $userId, ?int $empId): array
    {
        return self::assertUnit2Role($db, $userId, $empId, self::ROLES_TREATMENT_WRITERS, 'record administered treatments');
    }

    public static function assertReportUploader(PDO $db, int $userId, ?int $empId): array
    {
        return self::assertUnit2Role($db, $userId, $empId, self::ROLES_REPORT_UPLOADERS, 'upload or supersede diagnostic reports');
    }

    public static function assertFinalizer(PDO $db, int $userId, ?int $empId, string $action = 'finalize a consultation'): array
    {
        return self::assertUnit2Role($db, $userId, $empId, self::ROLES_FINALIZERS, $action);
    }

    public static function assertAddendumWriter(PDO $db, int $userId, ?int $empId): array
    {
        return self::assertUnit2Role($db, $userId, $empId, self::ROLES_ADDENDUM_WRITERS, 'append a post-finalization addendum');
    }

    public static function assertCollectionUpdater(PDO $db, int $userId, ?int $empId): array
    {
        return self::assertUnit2Role($db, $userId, $empId, self::ROLES_COLLECTION_UPDATERS, 'update medication collection status');
    }

    public static function assertAttendingClinician(PDO $db, int $userId, ?int $empId, string $action = 'claim or attend a clinical consultation'): array
    {
        return self::assertUnit2Role($db, $userId, $empId, self::ROLES_ATTENDING_CLINICIANS, $action);
    }

    public static function assertWalkInIntakeStarter(PDO $db, int $userId, ?int $empId): array
    {
        return self::assertUnit2Role($db, $userId, $empId, self::ROLES_ASSISTANT, 'start walk-in intake');
    }

    /**
     * Resolve the highest clinical role tier of an active Unit-2 employee_id.
     *
     * @return 'vet'|'nurse'|'assistant'|'other'|'none'
     */
    public static function resolveClinicianRoleType(PDO $db, ?int $employeeId): string
    {
        if ($employeeId === null || $employeeId <= 0) {
            return 'none';
        }
        $stmt = $db->prepare(
            "SELECT r.role_name
             FROM employee e
             JOIN user_account ua
               ON ua.user_account_id = e.user_account_id
              AND ua.account_status = 'active'
             JOIN account_role ar
               ON ar.user_account_id = ua.user_account_id
              AND ar.business_unit_id = ?
             JOIN role r
               ON r.role_id = ar.role_id
             WHERE e.employee_id = ?
               AND e.business_unit_id = ?
               AND e.employee_status = 'active'"
        );
        $stmt->execute([self::UNIT_ID, $employeeId, self::UNIT_ID]);
        $roles = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if ($roles === []) {
            return 'other';
        }
        if (count(array_intersect($roles, self::ROLES_VETERINARIAN)) > 0) {
            return 'vet';
        }
        if (count(array_intersect($roles, self::ROLES_NURSE)) > 0) {
            return 'nurse';
        }
        if (count(array_intersect($roles, self::ROLES_ASSISTANT)) > 0) {
            return 'assistant';
        }
        return 'other';
    }

    /**
     * Verify whether an employee_id is eligible to hold medical_record.attending_employee_id.
     * Strictly limited to active Unit-2 Veterinarians and Veterinary Nurses.
     */
    public static function isAttendingEligibleEmployee(PDO $db, int $employeeId): bool
    {
        $tier = self::resolveClinicianRoleType($db, $employeeId);
        return $tier === 'vet' || $tier === 'nurse';
    }

    /**
     * Authorize downloading/viewing a diagnostic_report_file.
     *
     * - Authorized Unit-2 clinical staff (Vet, Nurse, Business Manager, Super Admin) can access any Unit-2 file.
     * - A Customer can access a file ONLY if they own the medical_record's pet AND at least one
     *   linked medical_diagnostic_test has status = 'COMPLETED' (and the file is active).
     *
     * @param array{type:'staff'|'customer', user_id:int, employee_id?:?int, customer_id?:?int} $viewer
     * @return array{ok:bool, code:int, error:?string, file:?array}
     */
    public static function authorizeDiagnosticReportAccess(PDO $db, int $reportFileId, array $viewer): array
    {
        if ($reportFileId <= 0) {
            return ['ok' => false, 'code' => 404, 'error' => 'Diagnostic report file not found.', 'file' => null];
        }

        $stmt = $db->prepare(
            "SELECT drf.*, mr.customer_id
             FROM diagnostic_report_file drf
             JOIN medical_record mr
               ON mr.medical_record_id = drf.medical_record_id
              AND mr.business_unit_id = drf.business_unit_id
             WHERE drf.report_file_id = ?
               AND drf.business_unit_id = ?
             LIMIT 1"
        );
        $stmt->execute([$reportFileId, self::UNIT_ID]);
        $file = $stmt->fetch();
        if (!$file) {
            return ['ok' => false, 'code' => 404, 'error' => 'Diagnostic report file not found.', 'file' => null];
        }

        $viewerType = (string)($viewer['type'] ?? '');
        $userId = (int)($viewer['user_id'] ?? 0);

        if ($viewerType === 'staff') {
            $empId = isset($viewer['employee_id']) ? (int)$viewer['employee_id'] : null;
            $auth = self::assertUnit2Role(
                $db,
                $userId,
                $empId,
                ['VETERINARIAN_WORKSPACE', 'VETERINARIAN', 'VETERINARY_NURSE_WORKSPACE', 'NURSE', 'BUSINESS_MANAGER'],
                'view diagnostic report files'
            );
            if (!$auth['ok']) {
                return ['ok' => false, 'code' => 403, 'error' => $auth['error'], 'file' => null];
            }
            return ['ok' => true, 'code' => 200, 'error' => null, 'file' => $file];
        }

        if ($viewerType === 'customer') {
            $customerId = (int)($viewer['customer_id'] ?? 0);
            if ($customerId <= 0 || $customerId !== (int)$file['customer_id']) {
                return ['ok' => false, 'code' => 404, 'error' => 'Diagnostic report file not found.', 'file' => null];
            }
            if ((int)$file['is_active'] !== 1) {
                return ['ok' => false, 'code' => 403, 'error' => 'This diagnostic report version has been superseded.', 'file' => null];
            }

            // Customer visibility rule: at least one linked test must be COMPLETED (Vet-interpreted)
            $linkStmt = $db->prepare(
                "SELECT 1
                 FROM diagnostic_test_report_file dtrf
                 JOIN medical_diagnostic_test mdt
                   ON mdt.diagnostic_test_id = dtrf.diagnostic_test_id
                  AND mdt.medical_record_id = dtrf.medical_record_id
                  AND mdt.business_unit_id = dtrf.business_unit_id
                 WHERE dtrf.report_file_id = ?
                   AND dtrf.medical_record_id = ?
                   AND dtrf.business_unit_id = ?
                   AND mdt.status = 'COMPLETED'
                 LIMIT 1"
            );
            $linkStmt->execute([$reportFileId, (int)$file['medical_record_id'], self::UNIT_ID]);
            if ($linkStmt->fetchColumn() === false) {
                return [
                    'ok' => false,
                    'code' => 403,
                    'error' => 'Diagnostic report files become available once the attending Veterinarian completes interpretation.',
                    'file' => null,
                ];
            }

            return ['ok' => true, 'code' => 200, 'error' => null, 'file' => $file];
        }

        return ['ok' => false, 'code' => 403, 'error' => 'Unauthorized file access.', 'file' => null];
    }
}
