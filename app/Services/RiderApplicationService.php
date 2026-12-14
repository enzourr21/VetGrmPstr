<?php
declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;
use Throwable;

final class RiderApplicationService
{
    public const ALLOWED_VEHICLE_TYPES = [
        'Motorcycle',
        'Scooter',
        'Bicycle',
        'E-Bike',
        'Car / Van',
    ];

    public const ERR_FORBIDDEN = 403;
    public const ERR_NOT_FOUND = 404;
    public const ERR_CONFLICT = 409;
    public const ERR_UNPROCESSABLE = 422;

    /**
     * Check whether a user account already holds staff, Delivery Personnel, or Super Admin status.
     */
    public static function isUserAlreadyStaffOrAdmin(PDO $db, int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $stmt = $db->prepare(
            "SELECT ua.is_super_admin,
                    EXISTS(SELECT 1 FROM employee e WHERE e.user_account_id = ua.user_account_id AND e.employee_status = 'active') AS has_active_emp,
                    EXISTS(SELECT 1 FROM account_role ar WHERE ar.user_account_id = ua.user_account_id) AS has_role
             FROM user_account ua
             WHERE ua.user_account_id = ?
             LIMIT 1"
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        return !empty($row['is_super_admin']) || !empty($row['has_active_emp']) || !empty($row['has_role']);
    }

    /**
     * Fetch the latest rider application submitted by a user, or null if none exists.
     *
     * @return array<string, mixed>|null
     */
    public static function getLatestForUser(PDO $db, int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }
        try {
            $stmt = $db->prepare(
                "SELECT ra.*,
                        COALESCE(CONCAT(re.first_name, ' ', re.last_name), rua.email) AS reviewer_name
                 FROM rider_application ra
                 LEFT JOIN user_account rua ON rua.user_account_id = ra.reviewed_by_user_id
                 LEFT JOIN employee re ON re.user_account_id = ra.reviewed_by_user_id
                 WHERE ra.user_id = ?
                 ORDER BY ra.application_id DESC
                 LIMIT 1"
            );
            $stmt->execute([$userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Submit a new self-service rider application for a non-staff user.
     *
     * @param array<string, mixed> $input
     * @return array{application_id:int}
     */
    public static function submit(PDO $db, int $userId, array $input): array
    {
        if ($userId <= 0) {
            throw new RuntimeException('Authentication required.', self::ERR_FORBIDDEN);
        }
        if (self::isUserAlreadyStaffOrAdmin($db, $userId)) {
            throw new RuntimeException('Staff, Delivery Personnel, and Administrator accounts cannot submit a rider application.', self::ERR_FORBIDDEN);
        }

        $license = trim((string)($input['license_number'] ?? ''));
        $vehicleType = trim((string)($input['vehicle_type'] ?? ''));
        $plate = trim((string)($input['plate_number'] ?? ''));
        $notes = trim((string)($input['notes'] ?? ''));

        if ($license === '' || mb_strlen($license) > 60) {
            throw new RuntimeException('Please enter a valid driver\'s license number (1–60 characters).', self::ERR_UNPROCESSABLE);
        }
        if (!in_array($vehicleType, self::ALLOWED_VEHICLE_TYPES, true)) {
            throw new RuntimeException('Please select a valid vehicle type.', self::ERR_UNPROCESSABLE);
        }
        if (mb_strlen($plate) > 30) {
            throw new RuntimeException('Plate number must be 30 characters or fewer.', self::ERR_UNPROCESSABLE);
        }
        if (mb_strlen($notes) > 1000) {
            throw new RuntimeException('Notes must be 1,000 characters or fewer.', self::ERR_UNPROCESSABLE);
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $dupStmt = $db->prepare(
                "SELECT application_id FROM rider_application WHERE user_id = ? AND status = 'PENDING' LIMIT 1 FOR UPDATE"
            );
            $dupStmt->execute([$userId]);
            if ($dupStmt->fetchColumn()) {
                throw new RuntimeException('You already have a pending rider application under review.', self::ERR_CONFLICT);
            }

            $ins = $db->prepare(
                "INSERT INTO rider_application (user_id, license_number, vehicle_type, plate_number, notes, status, created_at)
                 VALUES (?, ?, ?, ?, ?, 'PENDING', UTC_TIMESTAMP())"
            );
            $ins->execute([
                $userId,
                $license,
                $vehicleType,
                $plate !== '' ? $plate : null,
                $notes !== '' ? $notes : null,
            ]);
            $appId = (int)$db->lastInsertId();

            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $audit = $db->prepare(
                "INSERT INTO audit_log (actor_user_id, business_unit_id, action_code, target_type, target_id, summary, new_value, ip_address)
                 VALUES (?, NULL, 'rider_application.submitted', 'rider_application', ?, ?, ?, ?)"
            );
            $audit->execute([
                $userId,
                $appId,
                "User #{$userId} submitted a Delivery Rider application ({$vehicleType}).",
                mb_substr("{$vehicleType} | License: {$license}", 0, 255),
                is_string($ip) ? substr($ip, 0, 45) : null,
            ]);

            if ($startedTx) {
                $db->commit();
            }
            return ['application_id' => $appId];
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * List all PENDING rider applications for Super Admin review.
     *
     * @return list<array<string, mixed>>
     */
    public static function listPending(PDO $db): array
    {
        try {
            $stmt = $db->query(
                "SELECT ra.*,
                        ua.email,
                        COALESCE(c.first_name, 'Applicant') AS first_name,
                        COALESCE(c.last_name, '') AS last_name,
                        c.phone
                 FROM rider_application ra
                 JOIN user_account ua ON ua.user_account_id = ra.user_id
                 LEFT JOIN customer c ON c.user_account_id = ra.user_id
                 WHERE ra.status = 'PENDING'
                 ORDER BY ra.created_at ASC, ra.application_id ASC"
            );
            return $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * List all active Delivery Personnel across the platform for the Super Admin Delivery Fleet panel.
     *
     * @return list<array<string, mixed>>
     */
    public static function listActiveDeliveryPersonnel(PDO $db): array
    {
        try {
            $stmt = $db->query(
                "SELECT e.employee_id,
                        e.first_name,
                        e.last_name,
                        e.phone,
                        e.position,
                        e.employee_status,
                        e.created_at,
                        ua.user_account_id,
                        ua.email,
                        ra.vehicle_type,
                        ra.plate_number,
                        ra.license_number
                 FROM employee e
                 JOIN user_account ua ON ua.user_account_id = e.user_account_id
                 JOIN account_role ar ON ar.user_account_id = ua.user_account_id
                 JOIN role r ON r.role_id = ar.role_id AND r.role_name = 'DELIVERY_PERSONNEL'
                 LEFT JOIN rider_application ra ON ra.application_id = (
                     SELECT ra2.application_id
                     FROM rider_application ra2
                     WHERE ra2.user_id = ua.user_account_id AND ra2.status = 'APPROVED'
                     ORDER BY ra2.application_id DESC
                     LIMIT 1
                 )
                 WHERE e.employee_status = 'active'
                   AND ua.account_status = 'active'
                 GROUP BY e.employee_id, e.first_name, e.last_name, e.phone, e.position, e.employee_status, e.created_at,
                          ua.user_account_id, ua.email, ra.vehicle_type, ra.plate_number, ra.license_number
                 ORDER BY e.employee_id DESC"
            );
            return $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Atomically approve a pending rider application and promote the user to cross-unit Delivery Personnel.
     *
     * @return array{application_id:int, user_id:int, employee_id:int}
     */
    public static function approve(PDO $db, int $applicationId, int $reviewerUserId, string $reviewNotes = ''): array
    {
        $reviewNotes = trim($reviewNotes);
        if (mb_strlen($reviewNotes) > 1000) {
            throw new RuntimeException('Review notes must be 1,000 characters or fewer.', self::ERR_UNPROCESSABLE);
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $appStmt = $db->prepare(
                "SELECT ra.*, ua.email, ua.account_status, c.first_name AS cust_first, c.last_name AS cust_last, c.phone AS cust_phone
                 FROM rider_application ra
                 JOIN user_account ua ON ua.user_account_id = ra.user_id
                 LEFT JOIN customer c ON c.user_account_id = ra.user_id
                 WHERE ra.application_id = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $appStmt->execute([$applicationId]);
            $app = $appStmt->fetch(PDO::FETCH_ASSOC);
            if (!$app) {
                throw new RuntimeException('Rider application not found.', self::ERR_NOT_FOUND);
            }
            if ((string)$app['status'] !== 'PENDING') {
                throw new RuntimeException('This rider application has already been reviewed.', self::ERR_CONFLICT);
            }
            if ((string)$app['account_status'] !== 'active') {
                throw new RuntimeException('Applicant user account is not active.', self::ERR_UNPROCESSABLE);
            }

            $applicantUserId = (int)$app['user_id'];
            $firstName = trim((string)($app['cust_first'] ?? ''));
            $lastName = trim((string)($app['cust_last'] ?? ''));
            if ($firstName === '') {
                $emailLocal = explode('@', (string)$app['email'])[0] ?? 'Rider';
                $firstName = ucfirst(preg_replace('/[^a-zA-Z0-9]+/', ' ', $emailLocal) ?: 'Rider');
            }
            if ($lastName === '') {
                $lastName = 'Rider';
            }
            $phone = trim((string)($app['cust_phone'] ?? ''));

            // 1. Update rider_application status
            $updApp = $db->prepare(
                "UPDATE rider_application
                 SET status = 'APPROVED',
                     reviewed_by_user_id = ?,
                     review_notes = ?,
                     reviewed_at = UTC_TIMESTAMP()
                 WHERE application_id = ?"
            );
            $updApp->execute([
                $reviewerUserId,
                $reviewNotes !== '' ? $reviewNotes : null,
                $applicationId,
            ]);

            // 2. Create or reactivate employee row (home unit 1 = Pet Store; DP operates cross-unit across Units 1–3)
            $empStmt = $db->prepare('SELECT employee_id FROM employee WHERE user_account_id = ? LIMIT 1 FOR UPDATE');
            $empStmt->execute([$applicantUserId]);
            $existingEmpId = (int)$empStmt->fetchColumn();

            if ($existingEmpId > 0) {
                $updEmp = $db->prepare(
                    "UPDATE employee
                     SET employee_status = 'active',
                         position = 'Delivery Personnel',
                         business_unit_id = COALESCE(business_unit_id, 1),
                         updated_at = NOW()
                     WHERE employee_id = ?"
                );
                $updEmp->execute([$existingEmpId]);
                $employeeId = $existingEmpId;
            } else {
                $insEmp = $db->prepare(
                    "INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, phone, employee_status)
                     VALUES (?, 1, ?, ?, 'Delivery Personnel', ?, 'active')"
                );
                $insEmp->execute([
                    $applicantUserId,
                    mb_substr($firstName, 0, 100),
                    mb_substr($lastName, 0, 100),
                    $phone !== '' ? mb_substr($phone, 0, 30) : null,
                ]);
                $employeeId = (int)$db->lastInsertId();
            }

            // 3. Assign DELIVERY_PERSONNEL role (business_unit_id = 1 grants cross-unit DP access across Units 1–3)
            $roleStmt = $db->prepare("SELECT role_id FROM role WHERE role_name = 'DELIVERY_PERSONNEL' LIMIT 1");
            $roleStmt->execute();
            $roleId = (int)$roleStmt->fetchColumn();
            if ($roleId <= 0) {
                $insRole = $db->prepare("INSERT INTO role (role_name, description) VALUES ('DELIVERY_PERSONNEL', 'Cross-unit Delivery Personnel')");
                $insRole->execute();
                $roleId = (int)$db->lastInsertId();
            }

            $insAr = $db->prepare(
                "INSERT IGNORE INTO account_role (user_account_id, role_id, business_unit_id)
                 VALUES (?, ?, 1)"
            );
            $insAr->execute([$applicantUserId, $roleId]);

            // 4. Audit trail
            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $audit = $db->prepare(
                "INSERT INTO audit_log (actor_user_id, business_unit_id, action_code, target_type, target_id, affected_employee_id, summary, old_value, new_value, ip_address)
                 VALUES (?, 1, 'rider_application.approved', 'rider_application', ?, ?, ?, 'PENDING', 'APPROVED', ?)"
            );
            $audit->execute([
                $reviewerUserId,
                $applicationId,
                $employeeId,
                "Approved rider application #{$applicationId} and promoted {$firstName} {$lastName} to Delivery Personnel.",
                is_string($ip) ? substr($ip, 0, 45) : null,
            ]);

            if ($startedTx) {
                $db->commit();
            }
            return [
                'application_id' => $applicationId,
                'user_id' => $applicantUserId,
                'employee_id' => $employeeId,
            ];
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Atomically reject a pending rider application with an optional reason.
     *
     * @return array{application_id:int, user_id:int}
     */
    public static function reject(PDO $db, int $applicationId, int $reviewerUserId, string $reviewNotes = ''): array
    {
        $reviewNotes = trim($reviewNotes);
        if (mb_strlen($reviewNotes) > 1000) {
            throw new RuntimeException('Rejection reason must be 1,000 characters or fewer.', self::ERR_UNPROCESSABLE);
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $appStmt = $db->prepare(
                "SELECT application_id, user_id, status FROM rider_application WHERE application_id = ? LIMIT 1 FOR UPDATE"
            );
            $appStmt->execute([$applicationId]);
            $app = $appStmt->fetch(PDO::FETCH_ASSOC);
            if (!$app) {
                throw new RuntimeException('Rider application not found.', self::ERR_NOT_FOUND);
            }
            if ((string)$app['status'] !== 'PENDING') {
                throw new RuntimeException('This rider application has already been reviewed.', self::ERR_CONFLICT);
            }

            $updApp = $db->prepare(
                "UPDATE rider_application
                 SET status = 'REJECTED',
                     reviewed_by_user_id = ?,
                     review_notes = ?,
                     reviewed_at = UTC_TIMESTAMP()
                 WHERE application_id = ?"
            );
            $updApp->execute([
                $reviewerUserId,
                $reviewNotes !== '' ? $reviewNotes : null,
                $applicationId,
            ]);

            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $audit = $db->prepare(
                "INSERT INTO audit_log (actor_user_id, business_unit_id, action_code, target_type, target_id, summary, old_value, new_value, ip_address)
                 VALUES (?, NULL, 'rider_application.rejected', 'rider_application', ?, ?, 'PENDING', 'REJECTED', ?)"
            );
            $audit->execute([
                $reviewerUserId,
                $applicationId,
                "Rejected rider application #{$applicationId}" . ($reviewNotes !== '' ? ": {$reviewNotes}" : '.'),
                is_string($ip) ? substr($ip, 0, 45) : null,
            ]);

            if ($startedTx) {
                $db->commit();
            }
            return [
                'application_id' => $applicationId,
                'user_id' => (int)$app['user_id'],
            ];
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
}
