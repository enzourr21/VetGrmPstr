<?php
declare(strict_types=1);

namespace App\Services;

use finfo;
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

    public const MAX_LICENSE_BYTES = 5242880; // 5 MB

    /** @var array<string, string> */
    public const ALLOWED_LICENSE_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    public const ERR_FORBIDDEN = 403;
    public const ERR_NOT_FOUND = 404;
    public const ERR_CONFLICT = 409;
    public const ERR_UNPROCESSABLE = 422;

    /**
     * Resolve the private storage directory for captured Driver's License images.
     */
    public static function getLicenseStorageDir(): string
    {
        $envOverride = getenv('PAWCARINO_LICENSE_UPLOAD_DIR');
        if (is_string($envOverride) && trim($envOverride) !== '') {
            return rtrim(str_replace('\\', '/', trim($envOverride)), '/');
        }
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2);
        return rtrim(str_replace('\\', '/', $root), '/') . '/storage/uploads/licenses';
    }

    /**
     * Resolve a stored relative license filename strictly inside the license storage directory.
     */
    public static function resolveSafeLicensePath(?string $storedName): ?string
    {
        if ($storedName === null) {
            return null;
        }
        $clean = basename(str_replace('\\', '/', trim($storedName)));
        if ($clean === '' || $clean === '.' || $clean === '..' || str_contains($clean, '..')) {
            return null;
        }
        $baseDir = self::getLicenseStorageDir();
        $baseReal = realpath($baseDir);
        if ($baseReal === false) {
            return null;
        }
        $candidate = realpath($baseReal . DIRECTORY_SEPARATOR . $clean);
        if ($candidate === false || !is_file($candidate) || !is_readable($candidate)) {
            return null;
        }
        $normBase = rtrim(str_replace('\\', '/', $baseReal), '/') . '/';
        $normCandidate = str_replace('\\', '/', $candidate);
        if (!str_starts_with($normCandidate, $normBase)) {
            return null;
        }
        return $candidate;
    }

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
     * Check whether the user is an active, email-verified customer account.
     */
    public static function isVerifiedCustomer(PDO $db, int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $stmt = $db->prepare(
            "SELECT ua.email_verified_at
             FROM user_account ua
             JOIN customer c ON c.user_account_id = ua.user_account_id
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
               AND c.customer_status = 'active'
             LIMIT 1"
        );
        $stmt->execute([$userId]);
        $verifiedAt = $stmt->fetchColumn();
        return is_string($verifiedAt) && trim($verifiedAt) !== '';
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
     * Fetch a single rider application by ID.
     *
     * @return array<string, mixed>|null
     */
    public static function getById(PDO $db, int $applicationId): ?array
    {
        if ($applicationId <= 0) {
            return null;
        }
        $stmt = $db->prepare(
            "SELECT ra.*,
                    ua.email,
                    COALESCE(NULLIF(ra.first_name, ''), c.first_name, 'Applicant') AS display_first_name,
                    COALESCE(NULLIF(ra.middle_name, ''), c.middle_name, '') AS display_middle_name,
                    COALESCE(NULLIF(ra.last_name, ''), c.last_name, '') AS display_last_name,
                    COALESCE(NULLIF(ra.phone_number, ''), c.phone, '') AS display_phone
             FROM rider_application ra
             JOIN user_account ua ON ua.user_account_id = ra.user_id
             LEFT JOIN customer c ON c.user_account_id = ra.user_id
             WHERE ra.application_id = ?
             LIMIT 1"
        );
        $stmt->execute([$applicationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Submit a new Delivery Personnel application with live-captured Driver's License photo.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $licenseFile Standard PHP $_FILES['license_photo'] entry
     * @return array{application_id:int, license_image_path:string}
     */
    public static function submit(PDO $db, int $userId, array $input, ?array $licenseFile = null): array
    {
        if ($userId <= 0) {
            throw new RuntimeException('Authentication required.', self::ERR_FORBIDDEN);
        }
        if (self::isUserAlreadyStaffOrAdmin($db, $userId)) {
            throw new RuntimeException('Staff, Delivery Personnel, and Administrator accounts cannot submit a Delivery Personnel application.', self::ERR_FORBIDDEN);
        }
        if (!self::isVerifiedCustomer($db, $userId)) {
            throw new RuntimeException('Only verified customer accounts may apply as Delivery Personnel.', self::ERR_FORBIDDEN);
        }

        $lastName = trim((string)($input['last_name'] ?? ''));
        $firstName = trim((string)($input['first_name'] ?? ''));
        $middleName = trim((string)($input['middle_name'] ?? ''));
        $phoneNumber = trim((string)($input['phone_number'] ?? ''));
        $plateNumber = trim((string)($input['plate_number'] ?? ''));

        if ($lastName === '' || mb_strlen($lastName) > 100) {
            throw new RuntimeException('Please enter a valid Last Name.', self::ERR_UNPROCESSABLE);
        }
        if ($firstName === '' || mb_strlen($firstName) > 100) {
            throw new RuntimeException('Please enter a valid First Name.', self::ERR_UNPROCESSABLE);
        }
        if (mb_strlen($middleName) > 100) {
            throw new RuntimeException('Middle Name must be 100 characters or fewer.', self::ERR_UNPROCESSABLE);
        }
        if ($phoneNumber === '' || mb_strlen($phoneNumber) > 30) {
            throw new RuntimeException('Please enter a valid Phone Number.', self::ERR_UNPROCESSABLE);
        }
        if ($plateNumber === '') {
            throw new RuntimeException('Please enter your Plate Number.', self::ERR_UNPROCESSABLE);
        }
        if (mb_strlen($plateNumber) > 6 || strlen($plateNumber) > 6) {
            throw new RuntimeException('Plate number must not exceed 6 characters.', self::ERR_UNPROCESSABLE);
        }

        // Validate live-captured license photo blob
        if (!is_array($licenseFile) || !isset($licenseFile['tmp_name'])) {
            throw new RuntimeException('Please capture a live photo of your Driver\'s License.', self::ERR_UNPROCESSABLE);
        }
        $uploadErr = (int)($licenseFile['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadErr !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Driver\'s License photo capture failed. Please retake the photo.', self::ERR_UNPROCESSABLE);
        }
        $tmpPath = (string)$licenseFile['tmp_name'];
        if ($tmpPath === '' || !is_file($tmpPath) || !is_readable($tmpPath)) {
            throw new RuntimeException('Captured Driver\'s License photo could not be read.', self::ERR_UNPROCESSABLE);
        }
        $fileSize = filesize($tmpPath);
        if ($fileSize === false || $fileSize <= 0) {
            throw new RuntimeException('Captured Driver\'s License photo is empty.', self::ERR_UNPROCESSABLE);
        }
        if ($fileSize > self::MAX_LICENSE_BYTES) {
            throw new RuntimeException('Driver\'s License photo exceeds the 5 MB maximum size.', self::ERR_UNPROCESSABLE);
        }

        $detectedMime = null;
        if (class_exists(finfo::class)) {
            $fi = new finfo(FILEINFO_MIME_TYPE);
            $res = $fi->file($tmpPath);
            if (is_string($res) && $res !== '') {
                $detectedMime = strtolower(trim($res));
            }
        }
        if ($detectedMime === null || !isset(self::ALLOWED_LICENSE_MIMES[$detectedMime])) {
            throw new RuntimeException('Driver\'s License photo must be a valid JPEG or PNG image.', self::ERR_UNPROCESSABLE);
        }
        $ext = self::ALLOWED_LICENSE_MIMES[$detectedMime];

        $savedAbsolutePath = null;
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
                throw new RuntimeException('You already have a pending Delivery Personnel application under review.', self::ERR_UNPROCESSABLE);
            }

            $storageDir = self::getLicenseStorageDir();
            if (!is_dir($storageDir) && !@mkdir($storageDir, 0770, true) && !is_dir($storageDir)) {
                throw new RuntimeException('Unable to initialize license upload storage directory.', 500);
            }

            $storedFilename = gmdate('YmdHis') . '_' . bin2hex(random_bytes(12)) . '.' . $ext;
            $savedAbsolutePath = $storageDir . '/' . $storedFilename;

            $moved = is_uploaded_file($tmpPath)
                ? @move_uploaded_file($tmpPath, $savedAbsolutePath)
                : @copy($tmpPath, $savedAbsolutePath);
            if (!$moved || !is_file($savedAbsolutePath)) {
                $savedAbsolutePath = null;
                throw new RuntimeException('Failed to save captured Driver\'s License photo.', 500);
            }

            $ins = $db->prepare(
                "INSERT INTO rider_application
                    (user_id, first_name, middle_name, last_name, phone_number, plate_number, license_image_path, status, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'PENDING', UTC_TIMESTAMP())"
            );
            $ins->execute([
                $userId,
                $firstName,
                $middleName !== '' ? $middleName : null,
                $lastName,
                $phoneNumber,
                strtoupper($plateNumber),
                $storedFilename,
            ]);
            $appId = (int)$db->lastInsertId();

            $fullName = trim($firstName . ($middleName !== '' ? ' ' . $middleName : '') . ' ' . $lastName);
            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $audit = $db->prepare(
                "INSERT INTO audit_log (actor_user_id, business_unit_id, action_code, target_type, target_id, summary, new_value, ip_address)
                 VALUES (?, NULL, 'rider_application.submitted', 'rider_application', ?, ?, ?, ?)"
            );
            $audit->execute([
                $userId,
                $appId,
                mb_substr("Customer #{$userId} ({$fullName}) submitted a Delivery Personnel application (Plate: " . strtoupper($plateNumber) . ").", 0, 255),
                mb_substr("Plate: " . strtoupper($plateNumber), 0, 255),
                is_string($ip) ? substr($ip, 0, 45) : null,
            ]);

            if ($startedTx) {
                $db->commit();
            }
            return [
                'application_id' => $appId,
                'license_image_path' => $storedFilename,
            ];
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            if ($savedAbsolutePath !== null && is_file($savedAbsolutePath)) {
                @unlink($savedAbsolutePath);
            }
            throw $e;
        }
    }

    /**
     * List all PENDING rider applications for System Administrator review.
     *
     * @return list<array<string, mixed>>
     */
    public static function listPending(PDO $db): array
    {
        try {
            $stmt = $db->query(
                "SELECT ra.*,
                        ua.email,
                        COALESCE(NULLIF(ra.first_name, ''), c.first_name, 'Applicant') AS first_name,
                        COALESCE(NULLIF(ra.middle_name, ''), c.middle_name, '') AS middle_name,
                        COALESCE(NULLIF(ra.last_name, ''), c.last_name, '') AS last_name,
                        COALESCE(NULLIF(ra.phone_number, ''), c.phone, '') AS phone_number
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
     * List all active Delivery Personnel across the platform for the System Admin Delivery Fleet panel.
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
            $firstName = trim((string)($app['first_name'] ?? ''));
            if ($firstName === '') {
                $firstName = trim((string)($app['cust_first'] ?? ''));
            }
            $lastName = trim((string)($app['last_name'] ?? ''));
            if ($lastName === '') {
                $lastName = trim((string)($app['cust_last'] ?? ''));
            }
            if ($firstName === '') {
                $emailLocal = explode('@', (string)$app['email'])[0] ?? 'Rider';
                $firstName = ucfirst(preg_replace('/[^a-zA-Z0-9]+/', ' ', $emailLocal) ?: 'Rider');
            }
            if ($lastName === '') {
                $lastName = 'Rider';
            }
            $phone = trim((string)($app['phone_number'] ?? ''));
            if ($phone === '') {
                $phone = trim((string)($app['cust_phone'] ?? ''));
            }
            $plateNumber = trim((string)($app['plate_number'] ?? ''));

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
                         first_name = ?,
                         last_name = ?,
                         phone = COALESCE(?, phone),
                         position = 'Delivery Personnel',
                         business_unit_id = COALESCE(business_unit_id, 1),
                         updated_at = NOW()
                     WHERE employee_id = ?"
                );
                $updEmp->execute([
                    mb_substr($firstName, 0, 100),
                    mb_substr($lastName, 0, 100),
                    $phone !== '' ? mb_substr($phone, 0, 30) : null,
                    $existingEmpId,
                ]);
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
            $plateNote = $plateNumber !== '' ? " (Plate: {$plateNumber})" : '';
            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $audit = $db->prepare(
                "INSERT INTO audit_log (actor_user_id, business_unit_id, action_code, target_type, target_id, affected_employee_id, summary, old_value, new_value, ip_address)
                 VALUES (?, 1, 'rider_application.approved', 'rider_application', ?, ?, ?, 'PENDING', 'APPROVED', ?)"
            );
            $audit->execute([
                $reviewerUserId,
                $applicationId,
                $employeeId,
                mb_substr("Approved rider application #{$applicationId} and promoted {$firstName} {$lastName} to Delivery Personnel{$plateNote}.", 0, 255),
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
                mb_substr("Rejected rider application #{$applicationId}" . ($reviewNotes !== '' ? ": {$reviewNotes}" : '.'), 0, 255),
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
