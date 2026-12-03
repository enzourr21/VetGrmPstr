<?php
declare(strict_types=1);

namespace App\Services\Payment;

use App\Models\Audit;
use App\Models\Units;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Per-unit payment configuration service.
 *
 * Enforces strict business-unit isolation on business_settings:
 *  - GCash and Maya online payment toggles (simulated until a real provider is integrated)
 *    are stored and evaluated independently per business unit, defaulting to OFF (0).
 *  - Cash on Delivery (COD) is strictly Pet Store-only (Unit 1).
 */
final class UnitPaymentConfigService
{
    public const WALLET_GCASH = 'gcash';
    public const WALLET_MAYA = 'maya';

    /** @var array<int, string> */
    public const SUPPORTED_WALLETS = [
        self::WALLET_GCASH,
        self::WALLET_MAYA,
    ];

    /** @var array<string, string> */
    public const SIMULATED_PROVIDERS = [
        self::WALLET_GCASH => 'simulated_gcash',
        self::WALLET_MAYA => 'simulated_maya',
    ];

    /** @var array<string, string> */
    public const WALLET_LABELS = [
        self::WALLET_GCASH => 'GCash',
        self::WALLET_MAYA => 'Maya',
    ];

    public function __construct(private PDO $db) {}

    public static function isSupportedWallet(string $wallet): bool
    {
        return in_array(strtolower(trim($wallet)), self::SUPPORTED_WALLETS, true);
    }

    public static function normalizeWallet(string $wallet): string
    {
        $normalized = strtolower(trim($wallet));
        if (!in_array($normalized, self::SUPPORTED_WALLETS, true)) {
            throw new InvalidArgumentException("Unsupported online wallet '{$wallet}'.");
        }
        return $normalized;
    }

    public static function simulatedProviderForWallet(string $wallet): string
    {
        $normalized = self::normalizeWallet($wallet);
        return self::SIMULATED_PROVIDERS[$normalized];
    }

    public static function labelForWallet(string $wallet): string
    {
        $normalized = self::normalizeWallet($wallet);
        return self::WALLET_LABELS[$normalized];
    }

    /**
     * Authoritative default display name for a PawCariño business unit.
     */
    public static function defaultBusinessName(string $unitName): string
    {
        $cleanUnit = trim($unitName);
        return $cleanUnit !== '' ? ('PawCariño ' . $cleanUnit) : 'PawCariño';
    }

    /**
     * Resolve the business display name from business_settings while gracefully normalizing
     * untouched legacy auto-seeded 'VETGRPET <Unit>' defaults to 'PawCariño <Unit>'.
     * Any manager-customized business name is preserved verbatim.
     */
    public static function resolveBusinessDisplayName(?string $configuredName, string $unitName): string
    {
        $cleanUnit = trim($unitName);
        $cleanConfigured = trim((string)($configuredName ?? ''));
        if ($cleanConfigured === '') {
            return self::defaultBusinessName($cleanUnit);
        }

        if ($cleanUnit !== '' && strcasecmp($cleanConfigured, 'VETGRPET ' . $cleanUnit) === 0) {
            return self::defaultBusinessName($cleanUnit);
        }

        return $cleanConfigured;
    }

    /**
     * Ensure a business_settings row exists for $businessUnitId without overwriting existing settings.
     * Online payment toggles always initialize to 0 (disabled).
     * COD initializes to 1 only for Pet Store and 0 for service units.
     */
    public function ensureUnitSettingsRow(int $businessUnitId, ?string $unitName = null): void
    {
        if ($businessUnitId <= 0) {
            throw new InvalidArgumentException('Invalid business unit ID.');
        }

        if ($unitName === null || trim($unitName) === '') {
            $uStmt = $this->db->prepare(
                "SELECT business_unit_name
                 FROM business_unit
                 WHERE business_unit_id = ? AND business_unit_status = 'active'
                 LIMIT 1"
            );
            $uStmt->execute([$businessUnitId]);
            $foundName = $uStmt->fetchColumn();
            if ($foundName === false || trim((string)$foundName) === '') {
                throw new RuntimeException("Active business unit #{$businessUnitId} not found.");
            }
            $unitName = trim((string)$foundName);
        }

        $isPetStore = ($businessUnitId === Units::petStoreId());
        $defaultEmail = strtolower(str_replace(' ', '', $unitName)) . '@vetgrpet.local';
        $ins = $this->db->prepare(
            'INSERT IGNORE INTO business_settings (
                business_unit_id,
                business_name,
                business_email,
                contact_number,
                cod_enabled,
                gcash_enabled,
                maya_enabled
             ) VALUES (?, ?, ?, ?, ?, 0, 0)'
        );
        $ins->execute([
            $businessUnitId,
            self::defaultBusinessName($unitName),
            $defaultEmail,
            '09175550100',
            $isPetStore ? 1 : 0,
        ]);
    }

    /**
     * Retrieve normalized payment configuration strictly for $businessUnitId.
     * Never falls back to another business unit's configuration.
     *
     * @return array{
     *   business_unit_id:int,
     *   cod_supported:bool,
     *   cod_enabled:bool,
     *   delivery_fee:?float,
     *   gcash_enabled:bool,
     *   maya_enabled:bool,
     *   online_enabled:bool,
     *   enabled_wallets:array<int, string>,
     *   gcash_mobile:?string,
     *   gcash_verified:bool,
     *   maya_mobile:?string,
     *   maya_verified:bool
     * }
     */
    public function getForUnit(int $businessUnitId): array
    {
        $isPetStore = ($businessUnitId === Units::petStoreId());
        $row = null;

        if ($businessUnitId > 0) {
            $stmt = $this->db->prepare(
                'SELECT business_unit_id,
                        cod_enabled,
                        delivery_fee,
                        gcash_mobile,
                        gcash_verified,
                        gcash_enabled,
                        maya_mobile,
                        maya_verified,
                        maya_enabled
                 FROM business_settings
                 WHERE business_unit_id = ?
                 LIMIT 1'
            );
            $stmt->execute([$businessUnitId]);
            $fetched = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($fetched)) {
                $row = $fetched;
            }
        }

        $gcashEnabled = $row !== null && (int)($row['gcash_enabled'] ?? 0) === 1;
        $mayaEnabled = $row !== null && (int)($row['maya_enabled'] ?? 0) === 1;
        $codEnabled = $isPetStore && ($row === null ? true : (int)($row['cod_enabled'] ?? 0) === 1);

        $enabledWallets = [];
        if ($gcashEnabled) {
            $enabledWallets[] = self::WALLET_GCASH;
        }
        if ($mayaEnabled) {
            $enabledWallets[] = self::WALLET_MAYA;
        }

        return [
            'business_unit_id' => $businessUnitId,
            'cod_supported' => $isPetStore,
            'cod_enabled' => $codEnabled,
            'delivery_fee' => ($row !== null && $row['delivery_fee'] !== null) ? round((float)$row['delivery_fee'], 2) : null,
            'gcash_enabled' => $gcashEnabled,
            'maya_enabled' => $mayaEnabled,
            'online_enabled' => $gcashEnabled || $mayaEnabled,
            'enabled_wallets' => $enabledWallets,
            'gcash_mobile' => ($row !== null && $row['gcash_mobile'] !== null) ? (string)$row['gcash_mobile'] : null,
            'gcash_verified' => $row !== null && (int)($row['gcash_verified'] ?? 0) === 1,
            'maya_mobile' => ($row !== null && $row['maya_mobile'] !== null) ? (string)$row['maya_mobile'] : null,
            'maya_verified' => $row !== null && (int)($row['maya_verified'] ?? 0) === 1,
        ];
    }

    public function isWalletEnabled(int $businessUnitId, string $wallet): bool
    {
        if (!self::isSupportedWallet($wallet)) {
            return false;
        }
        $normalized = self::normalizeWallet($wallet);
        $cfg = $this->getForUnit($businessUnitId);
        return $normalized === self::WALLET_GCASH ? $cfg['gcash_enabled'] : $cfg['maya_enabled'];
    }

    public function isOnlinePaymentEnabled(int $businessUnitId): bool
    {
        return $this->getForUnit($businessUnitId)['online_enabled'];
    }

    /**
     * Check whether BOTH the business unit (business_settings) AND the customer (customer)
     * have a registered & verified GCash / Maya account.
     *
     * @return array<string, array{unit_registered: bool, customer_registered: bool, both_verified: bool, unit_mobile: ?string, customer_mobile: ?string}>
     */
    public function getWalletVerificationStatus(int $businessUnitId, ?int $customerId): array
    {
        $unitCfg = $this->getForUnit($businessUnitId);
        $unitGcashMobile = trim((string)($unitCfg['gcash_mobile'] ?? ''));
        $unitGcashVerified = $unitGcashMobile !== '' && !empty($unitCfg['gcash_verified']);
        $unitMayaMobile = trim((string)($unitCfg['maya_mobile'] ?? ''));
        $unitMayaVerified = $unitMayaMobile !== '' && !empty($unitCfg['maya_verified']);

        $custGcashMobile = '';
        $custGcashVerified = false;
        $custMayaMobile = '';
        $custMayaVerified = false;

        if ($customerId !== null && $customerId > 0) {
            try {
                $cStmt = $this->db->prepare(
                    'SELECT gcash_mobile, gcash_verified, maya_mobile, maya_verified
                     FROM customer
                     WHERE customer_id = ?
                     LIMIT 1'
                );
                $cStmt->execute([$customerId]);
                $cRow = $cStmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($cRow)) {
                    $custGcashMobile = trim((string)($cRow['gcash_mobile'] ?? ''));
                    $custGcashVerified = $custGcashMobile !== '' && (int)($cRow['gcash_verified'] ?? 0) === 1;
                    $custMayaMobile = trim((string)($cRow['maya_mobile'] ?? ''));
                    $custMayaVerified = $custMayaMobile !== '' && (int)($cRow['maya_verified'] ?? 0) === 1;
                }
            } catch (Throwable $e) {
                // Leave defaults (false) if schema does not expose customer wallet columns
            }
        }

        return [
            self::WALLET_GCASH => [
                'unit_registered' => $unitGcashVerified,
                'customer_registered' => $custGcashVerified,
                'both_verified' => ($unitGcashVerified && $custGcashVerified),
                'unit_mobile' => $unitGcashMobile !== '' ? $unitGcashMobile : null,
                'customer_mobile' => $custGcashMobile !== '' ? $custGcashMobile : null,
            ],
            self::WALLET_MAYA => [
                'unit_registered' => $unitMayaVerified,
                'customer_registered' => $custMayaVerified,
                'both_verified' => ($unitMayaVerified && $custMayaVerified),
                'unit_mobile' => $unitMayaMobile !== '' ? $unitMayaMobile : null,
                'customer_mobile' => $custMayaMobile !== '' ? $custMayaMobile : null,
            ],
        ];
    }

    /**
     * Atomically enable or disable a single simulated online wallet (gcash or maya)
     * strictly for $businessUnitId, leaving other wallets and other business units untouched.
     *
     * @return array{ok:bool, status:int, error?:string, wallet?:string, enabled?:bool, previous?:bool, changed?:bool}
     */
    public function updateOnlineWalletToggle(
        int $businessUnitId,
        string $wallet,
        bool $enabled,
        int $actorUserId,
        ?string $unitName = null
    ): array {
        if ($businessUnitId <= 0) {
            return ['ok' => false, 'status' => 422, 'error' => 'Invalid business unit.'];
        }
        if (!self::isSupportedWallet($wallet)) {
            return ['ok' => false, 'status' => 422, 'error' => 'Unsupported online payment method. Choose GCash or Maya.'];
        }

        $normalized = self::normalizeWallet($wallet);
        $column = $normalized === self::WALLET_GCASH ? 'gcash_enabled' : 'maya_enabled';
        $label = self::WALLET_LABELS[$normalized];
        $newVal = $enabled ? 1 : 0;

        $startedTx = !$this->db->inTransaction();
        if ($startedTx) {
            $this->db->beginTransaction();
        }

        try {
            $this->ensureUnitSettingsRow($businessUnitId, $unitName);

            $lockStmt = $this->db->prepare(
                "SELECT setting_id, {$column} AS current_val
                 FROM business_settings
                 WHERE business_unit_id = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $lockStmt->execute([$businessUnitId]);
            $locked = $lockStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($locked)) {
                throw new RuntimeException("Could not initialize business settings row for unit #{$businessUnitId}.");
            }

            $prevVal = (int)($locked['current_val'] ?? 0) === 1;
            $changed = ($prevVal !== $enabled);

            if ($changed) {
                $upd = $this->db->prepare(
                    "UPDATE business_settings SET {$column} = ? WHERE business_unit_id = ?"
                );
                $upd->execute([$newVal, $businessUnitId]);

                Audit::record(
                    $this->db,
                    'payment_setting.online_toggle',
                    sprintf(
                        'Updated %s (Simulated) online payment to %s.',
                        $label,
                        $enabled ? 'enabled' : 'disabled'
                    ),
                    $businessUnitId,
                    $actorUserId > 0 ? $actorUserId : null,
                    null,
                    $prevVal ? 'enabled' : 'disabled',
                    $enabled ? 'enabled' : 'disabled',
                    'business_settings',
                    (int)$locked['setting_id']
                );
            }

            if ($startedTx) {
                $this->db->commit();
            }

            return [
                'ok' => true,
                'status' => 200,
                'wallet' => $normalized,
                'enabled' => $enabled,
                'previous' => $prevVal,
                'changed' => $changed,
            ];
        } catch (Throwable $e) {
            if ($startedTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Atomically enable or disable Cash on Delivery (COD).
     * Strictly Pet Store-only (Unit 1).
     *
     * @return array{ok:bool, status:int, error?:string, enabled?:bool, previous?:bool, changed?:bool}
     */
    public function updateCodEnabled(
        int $businessUnitId,
        bool $enabled,
        int $actorUserId,
        ?string $unitName = null
    ): array {
        if ($businessUnitId !== Units::petStoreId()) {
            return [
                'ok' => false,
                'status' => 403,
                'error' => 'Cash on Delivery configuration is only available for Pet Store.',
            ];
        }

        $newVal = $enabled ? 1 : 0;
        $startedTx = !$this->db->inTransaction();
        if ($startedTx) {
            $this->db->beginTransaction();
        }

        try {
            $this->ensureUnitSettingsRow($businessUnitId, $unitName ?? Units::PET_STORE);

            $lockStmt = $this->db->prepare(
                'SELECT setting_id, cod_enabled
                 FROM business_settings
                 WHERE business_unit_id = ?
                 LIMIT 1
                 FOR UPDATE'
            );
            $lockStmt->execute([$businessUnitId]);
            $locked = $lockStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($locked)) {
                throw new RuntimeException("Could not initialize business settings row for unit #{$businessUnitId}.");
            }

            $prevVal = (int)($locked['cod_enabled'] ?? 0) === 1;
            $changed = ($prevVal !== $enabled);

            if ($changed) {
                $upd = $this->db->prepare('UPDATE business_settings SET cod_enabled = ? WHERE business_unit_id = ?');
                $upd->execute([$newVal, $businessUnitId]);

                Audit::record(
                    $this->db,
                    'payment_setting.update',
                    'Updated Cash on Delivery to ' . ($enabled ? 'enabled' : 'disabled') . '.',
                    $businessUnitId,
                    $actorUserId > 0 ? $actorUserId : null,
                    null,
                    $prevVal ? 'enabled' : 'disabled',
                    $enabled ? 'enabled' : 'disabled',
                    'business_settings',
                    (int)$locked['setting_id']
                );
            }

            if ($startedTx) {
                $this->db->commit();
            }

            return [
                'ok' => true,
                'status' => 200,
                'enabled' => $enabled,
                'previous' => $prevVal,
                'changed' => $changed,
            ];
        } catch (Throwable $e) {
            if ($startedTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }
}
