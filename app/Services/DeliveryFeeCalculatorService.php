<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Audit;
use PDO;
use RuntimeException;

/**
 * Zamboanga City 35-Barangay Centroid Delivery Coverage & Maxim Tiered Fee Calculator.
 *
 * Deterministic offline delivery fee calculation:
 * 1. Same Barangay (`origin_barangay_id === destination_barangay_id`):
 *      estimated_km = 0.00
 *      delivery_fee = same_barangay_delivery_fee (default ₱25.00)
 * 2. Different Supported Barangay:
 *      d_straight = Haversine(origin_lat, origin_lng, dest_lat, dest_lng) with R = 6371 km
 *      d_est = d_straight * road_detour_factor (default 1.25)
 *      Maxim tiered tariff (editable per business unit in business_settings):
 *        - d_est <= base_distance_km (0.13) -> base_fee (₱10.00)
 *        - d_est <= 1.00                    -> base_fee + (d_est - base_distance_km) * tier1_rate (₱30/km)
 *        - d_est <= 5.00                    -> base_fee + (1.00 - base_distance_km) * tier1_rate + (d_est - 1.00) * tier2_rate (₱9/km)
 *        - d_est >  5.00                    -> base_fee + (1.00 - base_distance_km) * tier1_rate + 4.00 * tier2_rate + (d_est - 5.00) * tier3_rate (₱14/km)
 *      Rounded to 2 decimal places (`round($fee, 2)`).
 */
final class DeliveryFeeCalculatorService
{
    public const EARTH_RADIUS_KM = 6371.0;

    public const DEFAULT_ORIGIN_BARANGAY_NAME = 'Tetuan';
    public const DEFAULT_CITY = 'Zamboanga City';
    public const DEFAULT_PROVINCE = 'Zamboanga del Sur';

    public const DEFAULT_ROAD_DETOUR_FACTOR = 1.25;
    public const DEFAULT_SAME_BARANGAY_FEE = 25.00;
    public const DEFAULT_BASE_FEE = 10.00;
    public const DEFAULT_BASE_DISTANCE_KM = 0.13;
    public const DEFAULT_TIER1_RATE_PER_KM = 30.00;
    public const DEFAULT_TIER2_RATE_PER_KM = 9.00;
    public const DEFAULT_TIER3_RATE_PER_KM = 14.00;

    public const OUTSIDE_BARANGAY_VALUE = 'OUTSIDE';

    /**
     * Compute Haversine straight-line distance in kilometers (R = 6371 km).
     */
    public static function haversineKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $radLat1 = deg2rad($lat1);
        $radLat2 = deg2rad($lat2);
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);

        $a = sin($dLat / 2.0) * sin($dLat / 2.0)
            + cos($radLat1) * cos($radLat2) * sin($dLon / 2.0) * sin($dLon / 2.0);
        $c = 2.0 * atan2(sqrt(max(0.0, $a)), sqrt(max(0.0, 1.0 - $a)));

        return self::EARTH_RADIUS_KM * $c;
    }

    /**
     * Apply the piecewise Maxim Zamboanga City bike delivery tariff.
     *
     * @param array{
     *   same_barangay_delivery_fee?:float,
     *   delivery_base_fee?:float,
     *   delivery_base_distance_km?:float,
     *   delivery_rate_tier1_per_km?:float,
     *   delivery_rate_tier2_per_km?:float,
     *   delivery_rate_tier3_per_km?:float
     * } $tariff
     */
    public static function calculateFeeFromTariff(float $estimatedKm, array $tariff, bool $sameBarangay = false): float
    {
        if ($sameBarangay) {
            return round(max(0.0, (float)($tariff['same_barangay_delivery_fee'] ?? self::DEFAULT_SAME_BARANGAY_FEE)), 2);
        }

        $baseFee = max(0.0, (float)($tariff['delivery_base_fee'] ?? self::DEFAULT_BASE_FEE));
        $baseDist = max(0.0, min(1.0, (float)($tariff['delivery_base_distance_km'] ?? self::DEFAULT_BASE_DISTANCE_KM)));
        $tier1Rate = max(0.0, (float)($tariff['delivery_rate_tier1_per_km'] ?? self::DEFAULT_TIER1_RATE_PER_KM));
        $tier2Rate = max(0.0, (float)($tariff['delivery_rate_tier2_per_km'] ?? self::DEFAULT_TIER2_RATE_PER_KM));
        $tier3Rate = max(0.0, (float)($tariff['delivery_rate_tier3_per_km'] ?? self::DEFAULT_TIER3_RATE_PER_KM));

        $d = max(0.0, $estimatedKm);
        $tier1Span = max(0.0, 1.00 - $baseDist);

        if ($d <= $baseDist) {
            $fee = $baseFee;
        } elseif ($d <= 1.00) {
            $fee = $baseFee + (($d - $baseDist) * $tier1Rate);
        } elseif ($d <= 5.00) {
            $fee = $baseFee + ($tier1Span * $tier1Rate) + (($d - 1.00) * $tier2Rate);
        } else {
            $fee = $baseFee + ($tier1Span * $tier1Rate) + (4.00 * $tier2Rate) + (($d - 5.00) * $tier3Rate);
        }

        return round($fee, 2);
    }

    /**
     * Load the unit's origin barangay and tariff settings from business_settings,
     * falling back to Tetuan + Maxim defaults when columns are NULL.
     *
     * @return array{
     *   origin_barangay_id:int,
     *   origin_barangay_name:string,
     *   origin_district:string,
     *   origin_latitude:float,
     *   origin_longitude:float,
     *   road_detour_factor:float,
     *   same_barangay_delivery_fee:float,
     *   delivery_base_fee:float,
     *   delivery_base_distance_km:float,
     *   delivery_rate_tier1_per_km:float,
     *   delivery_rate_tier2_per_km:float,
     *   delivery_rate_tier3_per_km:float,
     *   configured:bool
     * }
     */
    public static function getUnitDeliveryConfig(PDO $db, int $businessUnitId): array
    {
        $stmt = $db->prepare(
            "SELECT bs.origin_barangay_id,
                    bs.road_detour_factor,
                    bs.same_barangay_delivery_fee,
                    bs.delivery_base_fee,
                    bs.delivery_base_distance_km,
                    bs.delivery_rate_tier1_per_km,
                    bs.delivery_rate_tier2_per_km,
                    bs.delivery_rate_tier3_per_km,
                    zb.barangay_id AS resolved_origin_id,
                    zb.barangay_name AS resolved_origin_name,
                    zb.district AS resolved_origin_district,
                    zb.latitude AS resolved_origin_lat,
                    zb.longitude AS resolved_origin_lng
             FROM business_settings bs
             LEFT JOIN zamboanga_barangay zb ON zb.barangay_id = bs.origin_barangay_id
             WHERE bs.business_unit_id = ?
             LIMIT 1"
        );
        $stmt->execute([$businessUnitId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $originId = isset($row['resolved_origin_id']) ? (int)$row['resolved_origin_id'] : 0;
        $originName = (string)($row['resolved_origin_name'] ?? '');
        $originDistrict = (string)($row['resolved_origin_district'] ?? 'District II');
        $originLat = isset($row['resolved_origin_lat']) ? (float)$row['resolved_origin_lat'] : 0.0;
        $originLng = isset($row['resolved_origin_lng']) ? (float)$row['resolved_origin_lng'] : 0.0;

        if ($originId <= 0) {
            $defStmt = $db->prepare(
                "SELECT barangay_id, barangay_name, district, latitude, longitude
                 FROM zamboanga_barangay
                 WHERE barangay_name = ?
                 LIMIT 1"
            );
            $defStmt->execute([self::DEFAULT_ORIGIN_BARANGAY_NAME]);
            $def = $defStmt->fetch(PDO::FETCH_ASSOC);
            if (!$def) {
                $def = $db->query(
                    "SELECT barangay_id, barangay_name, district, latitude, longitude
                     FROM zamboanga_barangay
                     WHERE is_active = 1
                     ORDER BY barangay_id ASC
                     LIMIT 1"
                )->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            if ($def) {
                $originId = (int)$def['barangay_id'];
                $originName = (string)$def['barangay_name'];
                $originDistrict = (string)$def['district'];
                $originLat = (float)$def['latitude'];
                $originLng = (float)$def['longitude'];
            }
        }

        return [
            'origin_barangay_id' => $originId,
            'origin_barangay_name' => $originName,
            'origin_district' => $originDistrict,
            'origin_latitude' => $originLat,
            'origin_longitude' => $originLng,
            'road_detour_factor' => isset($row['road_detour_factor']) && is_numeric($row['road_detour_factor'])
                ? round(max(1.00, (float)$row['road_detour_factor']), 2)
                : self::DEFAULT_ROAD_DETOUR_FACTOR,
            'same_barangay_delivery_fee' => isset($row['same_barangay_delivery_fee']) && is_numeric($row['same_barangay_delivery_fee'])
                ? round(max(0.0, (float)$row['same_barangay_delivery_fee']), 2)
                : self::DEFAULT_SAME_BARANGAY_FEE,
            'delivery_base_fee' => isset($row['delivery_base_fee']) && is_numeric($row['delivery_base_fee'])
                ? round(max(0.0, (float)$row['delivery_base_fee']), 2)
                : self::DEFAULT_BASE_FEE,
            'delivery_base_distance_km' => isset($row['delivery_base_distance_km']) && is_numeric($row['delivery_base_distance_km'])
                ? round(max(0.0, min(1.0, (float)$row['delivery_base_distance_km'])), 2)
                : self::DEFAULT_BASE_DISTANCE_KM,
            'delivery_rate_tier1_per_km' => isset($row['delivery_rate_tier1_per_km']) && is_numeric($row['delivery_rate_tier1_per_km'])
                ? round(max(0.0, (float)$row['delivery_rate_tier1_per_km']), 2)
                : self::DEFAULT_TIER1_RATE_PER_KM,
            'delivery_rate_tier2_per_km' => isset($row['delivery_rate_tier2_per_km']) && is_numeric($row['delivery_rate_tier2_per_km'])
                ? round(max(0.0, (float)$row['delivery_rate_tier2_per_km']), 2)
                : self::DEFAULT_TIER2_RATE_PER_KM,
            'delivery_rate_tier3_per_km' => isset($row['delivery_rate_tier3_per_km']) && is_numeric($row['delivery_rate_tier3_per_km'])
                ? round(max(0.0, (float)$row['delivery_rate_tier3_per_km']), 2)
                : self::DEFAULT_TIER3_RATE_PER_KM,
            'configured' => $originId > 0,
        ];
    }

    /**
     * List all Zamboanga City barangays for a business unit with per-unit active status,
     * estimated road distance (km), and exact calculated delivery fee (PHP).
     *
     * @return array<int, array{
     *   barangay_id:int,
     *   barangay_name:string,
     *   district:string,
     *   latitude:float,
     *   longitude:float,
     *   is_active:bool,
     *   is_same_barangay:bool,
     *   straight_km:float,
     *   estimated_km:float,
     *   delivery_fee:float
     * }>
     */
    public static function listBarangaysForUnit(PDO $db, int $businessUnitId, bool $activeOnly = true): array
    {
        $cfg = self::getUnitDeliveryConfig($db, $businessUnitId);
        $stmt = $db->prepare(
            "SELECT zb.barangay_id,
                    zb.barangay_name,
                    zb.district,
                    zb.latitude,
                    zb.longitude,
                    zb.is_active AS global_active,
                    COALESCE(budb.is_active, 1) AS unit_active
             FROM zamboanga_barangay zb
             LEFT JOIN business_unit_delivery_barangay budb
               ON budb.barangay_id = zb.barangay_id
              AND budb.business_unit_id = ?
             ORDER BY zb.district ASC, zb.barangay_name ASC"
        );
        $stmt->execute([$businessUnitId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $out = [];
        foreach ($rows as $r) {
            $bId = (int)$r['barangay_id'];
            $isActive = ((int)$r['global_active'] === 1) && ((int)$r['unit_active'] === 1);
            if ($activeOnly && !$isActive) {
                continue;
            }
            $lat = (float)$r['latitude'];
            $lng = (float)$r['longitude'];
            $same = ($cfg['origin_barangay_id'] > 0 && $bId === $cfg['origin_barangay_id']);
            if ($same) {
                $straightKm = 0.0;
                $estKm = 0.0;
            } else {
                $straightKm = self::haversineKm($cfg['origin_latitude'], $cfg['origin_longitude'], $lat, $lng);
                $estKm = $straightKm * $cfg['road_detour_factor'];
            }
            $fee = self::calculateFeeFromTariff($estKm, $cfg, $same);

            $out[] = [
                'barangay_id' => $bId,
                'barangay_name' => (string)$r['barangay_name'],
                'district' => (string)$r['district'],
                'latitude' => $lat,
                'longitude' => $lng,
                'is_active' => $isActive,
                'is_same_barangay' => $same,
                'straight_km' => round($straightKm, 2),
                'estimated_km' => round($estKm, 2),
                'delivery_fee' => $fee,
            ];
        }

        return $out;
    }

    /**
     * Authoritative server-side delivery quote for a business unit and destination barangay_id.
     * Fails closed (`deliverable: false`) whenever barangay_id is missing, invalid, or inactive.
     *
     * @return array{
     *   deliverable:bool,
     *   error:?string,
     *   barangay_id:?int,
     *   barangay_name:?string,
     *   district:?string,
     *   is_same_barangay:bool,
     *   estimated_km:?float,
     *   delivery_fee:?float,
     *   origin_barangay_name:string
     * }
     */
    public static function quoteForUnitAndBarangay(PDO $db, int $businessUnitId, ?int $destinationBarangayId): array
    {
        $cfg = self::getUnitDeliveryConfig($db, $businessUnitId);
        if (!$cfg['configured']) {
            return [
                'deliverable' => false,
                'error' => 'Delivery origin barangay is not configured for this shop. Please select Store Pickup.',
                'barangay_id' => null,
                'barangay_name' => null,
                'district' => null,
                'is_same_barangay' => false,
                'estimated_km' => null,
                'delivery_fee' => null,
                'origin_barangay_name' => '',
            ];
        }

        if ($destinationBarangayId === null || $destinationBarangayId <= 0) {
            return [
                'deliverable' => false,
                'error' => 'Delivery is only available within our 35 supported Zamboanga City barangays. Please select a supported barangay or choose Store Pickup.',
                'barangay_id' => null,
                'barangay_name' => null,
                'district' => null,
                'is_same_barangay' => false,
                'estimated_km' => null,
                'delivery_fee' => null,
                'origin_barangay_name' => $cfg['origin_barangay_name'],
            ];
        }

        $stmt = $db->prepare(
            "SELECT zb.barangay_id,
                    zb.barangay_name,
                    zb.district,
                    zb.latitude,
                    zb.longitude,
                    zb.is_active AS global_active,
                    COALESCE(budb.is_active, 1) AS unit_active
             FROM zamboanga_barangay zb
             LEFT JOIN business_unit_delivery_barangay budb
               ON budb.barangay_id = zb.barangay_id
              AND budb.business_unit_id = ?
             WHERE zb.barangay_id = ?
             LIMIT 1"
        );
        $stmt->execute([$businessUnitId, $destinationBarangayId]);
        $dest = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$dest || (int)$dest['global_active'] !== 1 || (int)$dest['unit_active'] !== 1) {
            return [
                'deliverable' => false,
                'error' => 'Delivery is not available for the selected barangay. Please choose Store Pickup instead.',
                'barangay_id' => null,
                'barangay_name' => null,
                'district' => null,
                'is_same_barangay' => false,
                'estimated_km' => null,
                'delivery_fee' => null,
                'origin_barangay_name' => $cfg['origin_barangay_name'],
            ];
        }

        $destId = (int)$dest['barangay_id'];
        $same = ($destId === $cfg['origin_barangay_id']);
        if ($same) {
            $estKm = 0.00;
        } else {
            $straightKm = self::haversineKm(
                $cfg['origin_latitude'],
                $cfg['origin_longitude'],
                (float)$dest['latitude'],
                (float)$dest['longitude']
            );
            $estKm = $straightKm * $cfg['road_detour_factor'];
        }

        $fee = self::calculateFeeFromTariff($estKm, $cfg, $same);

        return [
            'deliverable' => true,
            'error' => null,
            'barangay_id' => $destId,
            'barangay_name' => (string)$dest['barangay_name'],
            'district' => (string)$dest['district'],
            'is_same_barangay' => $same,
            'estimated_km' => round($estKm, 2),
            'delivery_fee' => $fee,
            'origin_barangay_name' => $cfg['origin_barangay_name'],
        ];
    }

    /**
     * Persist BM delivery origin, Maxim tariff rates, and optional per-unit barangay availability toggles.
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool, error?:string}
     */
    public static function updateUnitDeliverySettings(
        PDO $db,
        int $businessUnitId,
        array $input,
        int $actorUserId
    ): array {
        $originId = isset($input['origin_barangay_id']) && is_numeric($input['origin_barangay_id'])
            ? (int)$input['origin_barangay_id']
            : 0;
        if ($originId <= 0) {
            return ['ok' => false, 'error' => 'Please select a valid origin barangay in Zamboanga City.'];
        }

        $chkOrigin = $db->prepare('SELECT barangay_id, barangay_name FROM zamboanga_barangay WHERE barangay_id = ? LIMIT 1');
        $chkOrigin->execute([$originId]);
        $originRow = $chkOrigin->fetch(PDO::FETCH_ASSOC);
        if (!$originRow) {
            return ['ok' => false, 'error' => 'Selected origin barangay was not found.'];
        }

        $existingCfg = self::getUnitDeliveryConfig($db, $businessUnitId);

        $hasDetour = array_key_exists('road_detour_factor', $input) && trim((string)$input['road_detour_factor']) !== '';
        $detour = $hasDetour
            ? (is_numeric($input['road_detour_factor']) ? round((float)$input['road_detour_factor'], 2) : -1.0)
            : $existingCfg['road_detour_factor'];
        if ($detour < 1.00 || $detour > 3.00) {
            return ['ok' => false, 'error' => 'Road detour factor must be between 1.00 and 3.00.'];
        }

        $sameFee = isset($input['same_barangay_delivery_fee']) && is_numeric($input['same_barangay_delivery_fee'])
            ? round((float)$input['same_barangay_delivery_fee'], 2)
            : -1.0;

        $hasBaseFee = array_key_exists('delivery_base_fee', $input) && trim((string)$input['delivery_base_fee']) !== '';
        $baseFee = $hasBaseFee
            ? (is_numeric($input['delivery_base_fee']) ? round((float)$input['delivery_base_fee'], 2) : -1.0)
            : $existingCfg['delivery_base_fee'];

        $hasBaseDist = array_key_exists('delivery_base_distance_km', $input) && trim((string)$input['delivery_base_distance_km']) !== '';
        $baseDist = $hasBaseDist
            ? (is_numeric($input['delivery_base_distance_km']) ? round((float)$input['delivery_base_distance_km'], 2) : -1.0)
            : $existingCfg['delivery_base_distance_km'];

        $hasTier1 = array_key_exists('delivery_rate_tier1_per_km', $input) && trim((string)$input['delivery_rate_tier1_per_km']) !== '';
        $tier1 = $hasTier1
            ? (is_numeric($input['delivery_rate_tier1_per_km']) ? round((float)$input['delivery_rate_tier1_per_km'], 2) : -1.0)
            : $existingCfg['delivery_rate_tier1_per_km'];

        $hasTier2 = array_key_exists('delivery_rate_tier2_per_km', $input) && trim((string)$input['delivery_rate_tier2_per_km']) !== '';
        $tier2 = $hasTier2
            ? (is_numeric($input['delivery_rate_tier2_per_km']) ? round((float)$input['delivery_rate_tier2_per_km'], 2) : -1.0)
            : $existingCfg['delivery_rate_tier2_per_km'];

        $hasTier3 = array_key_exists('delivery_rate_tier3_per_km', $input) && trim((string)$input['delivery_rate_tier3_per_km']) !== '';
        $tier3 = $hasTier3
            ? (is_numeric($input['delivery_rate_tier3_per_km']) ? round((float)$input['delivery_rate_tier3_per_km'], 2) : -1.0)
            : $existingCfg['delivery_rate_tier3_per_km'];

        if ($sameFee < 0.0 || $baseFee < 0.0 || $tier1 < 0.0 || $tier2 < 0.0 || $tier3 < 0.0) {
            return ['ok' => false, 'error' => 'Delivery fee and rate fields must be non-negative numbers.'];
        }
        if ($baseDist < 0.0 || $baseDist > 1.00) {
            return ['ok' => false, 'error' => 'Base distance must be between 0.00 and 1.00 km.'];
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }

        try {
            $upd = $db->prepare(
                "UPDATE business_settings
                 SET origin_barangay_id = ?,
                     road_detour_factor = ?,
                     same_barangay_delivery_fee = ?,
                     delivery_base_fee = ?,
                     delivery_base_distance_km = ?,
                     delivery_rate_tier1_per_km = ?,
                     delivery_rate_tier2_per_km = ?,
                     delivery_rate_tier3_per_km = ?,
                     updated_at = NOW()
                 WHERE business_unit_id = ?"
            );
            $upd->execute([
                $originId,
                $detour,
                $sameFee,
                $baseFee,
                $baseDist,
                $tier1,
                $tier2,
                $tier3,
                $businessUnitId,
            ]);

            if (!empty($input['manage_barangay_toggles'])) {
                $enabledIds = [];
                if (isset($input['enabled_barangay_ids']) && is_array($input['enabled_barangay_ids'])) {
                    foreach ($input['enabled_barangay_ids'] as $rawId) {
                        if (is_numeric($rawId) && (int)$rawId > 0) {
                            $enabledIds[(int)$rawId] = true;
                        }
                    }
                }
                $allIds = $db->query('SELECT barangay_id FROM zamboanga_barangay')->fetchAll(PDO::FETCH_COLUMN);
                $upsert = $db->prepare(
                    "INSERT INTO business_unit_delivery_barangay (business_unit_id, barangay_id, is_active)
                     VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE is_active = VALUES(is_active)"
                );
                foreach ($allIds as $bid) {
                    $bInt = (int)$bid;
                    $upsert->execute([$businessUnitId, $bInt, isset($enabledIds[$bInt]) ? 1 : 0]);
                }
            }

            Audit::record(
                $db,
                'delivery_settings.update',
                sprintf(
                    'Updated Zamboanga City delivery settings (Origin: %s, Detour: %.2f, Same-Brgy: %.2f, Base: %.2f / %.2f km, Tiers: %.2f / %.2f / %.2f).',
                    (string)$originRow['barangay_name'],
                    $detour,
                    $sameFee,
                    $baseFee,
                    $baseDist,
                    $tier1,
                    $tier2,
                    $tier3
                ),
                $businessUnitId,
                $actorUserId > 0 ? $actorUserId : null,
                null,
                null,
                "origin_barangay_id:{$originId}; detour:{$detour}",
                'business_settings',
                $businessUnitId
            );

            if ($startedTx) {
                $db->commit();
            }

            return ['ok' => true];
        } catch (\Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'error' => 'Failed to save delivery settings: ' . $e->getMessage()];
        }
    }
}
