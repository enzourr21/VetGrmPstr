<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Audit;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Veterinary Clinic (Unit 2) settings & clinic-timezone presentation helpers.
 *
 * Manages business_settings.vet_lab_receiving_email, vet_lost_to_followup_days,
 * and clinic-timezone conversion (all DB writes remain UTC).
 */
final class VetClinicalSettingsService
{
    public const UNIT_ID = 2;
    public const DEFAULT_TIMEZONE = 'Asia/Manila';
    public const DEFAULT_LOST_TO_FOLLOWUP_DAYS = 14;

    public static function utcNow(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /**
     * Load Veterinary Clinic (Unit 2) settings from business_settings.
     *
     * @return array{
     *   business_unit_id:int,
     *   business_name:string,
     *   business_email:string,
     *   contact_number:string,
     *   timezone:string,
     *   vet_lab_receiving_email:?string,
     *   vet_lost_to_followup_days:int
     * }
     */
    public static function getSettings(PDO $db): array
    {
        $stmt = $db->prepare(
            "SELECT business_unit_id, business_name, business_email, contact_number,
                    timezone, vet_lab_receiving_email, vet_lost_to_followup_days
             FROM business_settings
             WHERE business_unit_id = ?
             LIMIT 1"
        );
        $stmt->execute([self::UNIT_ID]);
        $row = $stmt->fetch();

        $tz = trim((string)($row['timezone'] ?? self::DEFAULT_TIMEZONE));
        try {
            new DateTimeZone($tz !== '' ? $tz : self::DEFAULT_TIMEZONE);
        } catch (\Throwable) {
            $tz = self::DEFAULT_TIMEZONE;
        }

        $days = isset($row['vet_lost_to_followup_days']) ? (int)$row['vet_lost_to_followup_days'] : self::DEFAULT_LOST_TO_FOLLOWUP_DAYS;
        if ($days < 1) {
            $days = self::DEFAULT_LOST_TO_FOLLOWUP_DAYS;
        }

        $email = isset($row['vet_lab_receiving_email']) && trim((string)$row['vet_lab_receiving_email']) !== ''
            ? trim((string)$row['vet_lab_receiving_email'])
            : null;

        return [
            'business_unit_id' => self::UNIT_ID,
            'business_name' => (string)($row['business_name'] ?? 'PawCariño Veterinary Clinic'),
            'business_email' => (string)($row['business_email'] ?? ''),
            'contact_number' => (string)($row['contact_number'] ?? ''),
            'timezone' => $tz,
            'vet_lab_receiving_email' => $email,
            'vet_lost_to_followup_days' => $days,
        ];
    }

    /**
     * Business Manager-only update for vet_lab_receiving_email and vet_lost_to_followup_days.
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>, settings?:array}
     */
    public static function updateClinicalSettings(
        PDO $db,
        array $input,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $auth = VetClinicalAuthService::assertBusinessManager($db, $actorUserId, $actorEmployeeId, 'update Veterinary Clinic clinical settings');
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $errors = [];
        $emailRaw = trim((string)($input['vet_lab_receiving_email'] ?? ''));
        $email = $emailRaw !== '' ? $emailRaw : null;
        if ($email !== null) {
            if (strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors['vet_lab_receiving_email'] = 'Please enter a valid lab receiving email address.';
            }
        }

        $daysRaw = $input['vet_lost_to_followup_days'] ?? null;
        if ($daysRaw === null || $daysRaw === '' || !is_numeric($daysRaw) || (int)$daysRaw != $daysRaw) {
            $errors['vet_lost_to_followup_days'] = 'Lost-to-follow-up threshold must be a whole number of days.';
            $days = self::DEFAULT_LOST_TO_FOLLOWUP_DAYS;
        } else {
            $days = (int)$daysRaw;
            if ($days < 1 || $days > 365) {
                $errors['vet_lost_to_followup_days'] = 'Lost-to-follow-up threshold must be between 1 and 365 days.';
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'code' => 422, 'errors' => $errors];
        }

        $before = self::getSettings($db);

        $ownedTx = !$db->inTransaction();
        if ($ownedTx) {
            $db->beginTransaction();
        }
        try {
            $upd = $db->prepare(
                "UPDATE business_settings
                 SET vet_lab_receiving_email = ?,
                     vet_lost_to_followup_days = ?
                 WHERE business_unit_id = ?"
            );
            $upd->execute([$email, $days, self::UNIT_ID]);

            Audit::record(
                $db,
                'vetclinic.settings.clinical_updated',
                'Updated Veterinary Clinic lab receiving email and lost-to-follow-up threshold.',
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                json_encode([
                    'vet_lab_receiving_email' => $before['vet_lab_receiving_email'],
                    'vet_lost_to_followup_days' => $before['vet_lost_to_followup_days'],
                ]),
                json_encode([
                    'vet_lab_receiving_email' => $email,
                    'vet_lost_to_followup_days' => $days,
                ]),
                'business_settings',
                self::UNIT_ID
            );

            if ($ownedTx) {
                $db->commit();
            }
            return ['ok' => true, 'code' => 200, 'settings' => self::getSettings($db)];
        } catch (\Throwable $e) {
            if ($ownedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to save clinical settings.']];
        }
    }

    /**
     * Convert a UTC datetime string ('Y-m-d H:i:s') to a clinic-timezone calendar date ('Y-m-d').
     */
    public static function clinicDateFromUtc(string $utcDatetime, string $timezone = self::DEFAULT_TIMEZONE): string
    {
        $dt = new DateTimeImmutable($utcDatetime, new DateTimeZone('UTC'));
        return $dt->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
    }

    /**
     * Format a UTC datetime string ('Y-m-d H:i:s') for display in the clinic timezone.
     */
    public static function formatForClinic(
        ?string $utcDatetime,
        string $timezone = self::DEFAULT_TIMEZONE,
        string $format = 'M j, Y g:i A'
    ): string {
        if ($utcDatetime === null || trim($utcDatetime) === '') {
            return '';
        }
        $dt = new DateTimeImmutable($utcDatetime, new DateTimeZone('UTC'));
        return $dt->setTimezone(new DateTimeZone($timezone))->format($format);
    }
}
