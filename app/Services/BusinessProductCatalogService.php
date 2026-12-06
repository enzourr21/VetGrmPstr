<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Audit;
use PDO;
use PDOException;

/**
 * Business Manager Digital Store Catalog Management Service.
 *
 * Manages per-Business-Unit associations (`business_product`) against the shared
 * global `product` catalog and per-unit storefront availability (`product_status`:
 * 'active' = Available for customer purchase, 'inactive' = Unavailable).
 *
 * Explicitly excluded:
 *  - Never creates, updates, or deletes global `product` records.
 *  - Never creates, updates, or reads stock/inventory balances or movements.
 *  - Never modifies orders, reservations, or transaction history.
 */
final class BusinessProductCatalogService
{
    public const STATUS_AVAILABLE = 'active';
    public const STATUS_UNAVAILABLE = 'inactive';

    public function __construct(private PDO $db)
    {
    }

    /**
     * Normalize user-facing availability filter or target value to canonical DB enum.
     *
     * @return 'active'|'inactive'|''
     */
    public static function normalizeAvailability(string $raw): string
    {
        $val = strtolower(trim($raw));
        return match ($val) {
            'available', 'active' => self::STATUS_AVAILABLE,
            'unavailable', 'inactive' => self::STATUS_UNAVAILABLE,
            default => '',
        };
    }

    /**
     * List paginated products belonging to a Business Unit's digital store.
     *
     * @param array{q?:string,category?:string,availability?:string,status?:string} $filters
     * @return array{
     *   rows: array<int,array<string,mixed>>,
     *   total: int,
     *   page: int,
     *   pages: int,
     *   per_page: int,
     *   range_start: int,
     *   range_end: int,
     *   categories: array<int,string>,
     *   counts: array{total:int,available:int,unavailable:int}
     * }
     */
    public function listUnitProducts(int $unitId, array $filters = [], int $page = 1, int $perPage = 12): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(50, $perPage));

        $q = trim((string)($filters['q'] ?? ''));
        $category = trim((string)($filters['category'] ?? ''));
        $rawAvail = (string)($filters['availability'] ?? ($filters['status'] ?? ''));
        $statusEnum = self::normalizeAvailability($rawAvail);

        $where = ['bp.business_unit_id = ?'];
        $params = [$unitId];

        if ($q !== '') {
            $where[] = '(p.product_name LIKE ? OR p.sku LIKE ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
        }
        if ($category !== '') {
            $where[] = 'p.product_category = ?';
            $params[] = $category;
        }
        if ($statusEnum !== '') {
            $where[] = 'bp.product_status = ?';
            $params[] = $statusEnum;
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $this->db->prepare(
            "SELECT COUNT(*)
             FROM business_product bp
             JOIN product p ON p.product_id = bp.product_id
             WHERE {$whereSql}"
        );
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        $pages = max(1, (int)ceil($total / $perPage));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * $perPage;

        $listStmt = $this->db->prepare(
            "SELECT bp.business_product_id, bp.business_unit_id, bp.product_id,
                    bp.selling_price, bp.product_status,
                    p.product_name, p.description, p.product_category, p.sku, p.image_url
             FROM business_product bp
             JOIN product p ON p.product_id = bp.product_id
             WHERE {$whereSql}
             ORDER BY p.product_name ASC, bp.business_product_id ASC
             LIMIT {$perPage} OFFSET {$offset}"
        );
        $listStmt->execute($params);
        $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);

        $catStmt = $this->db->prepare(
            "SELECT DISTINCT p.product_category
             FROM business_product bp
             JOIN product p ON p.product_id = bp.product_id
             WHERE bp.business_unit_id = ?
               AND p.product_category IS NOT NULL
               AND p.product_category <> ''
             ORDER BY p.product_category ASC"
        );
        $catStmt->execute([$unitId]);
        $categories = $catStmt->fetchAll(PDO::FETCH_COLUMN);

        $summaryStmt = $this->db->prepare(
            "SELECT COUNT(*) AS total_cnt,
                    COALESCE(SUM(CASE WHEN product_status = 'active' THEN 1 ELSE 0 END), 0) AS avail_cnt,
                    COALESCE(SUM(CASE WHEN product_status = 'inactive' THEN 1 ELSE 0 END), 0) AS unavail_cnt
             FROM business_product
             WHERE business_unit_id = ?"
        );
        $summaryStmt->execute([$unitId]);
        $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: ['total_cnt' => 0, 'avail_cnt' => 0, 'unavail_cnt' => 0];

        $rowCount = count($rows);
        $rangeStart = $total > 0 && $rowCount > 0 ? ($offset + 1) : 0;
        $rangeEnd = $total > 0 && $rowCount > 0 ? ($offset + $rowCount) : 0;

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'per_page' => $perPage,
            'range_start' => $rangeStart,
            'range_end' => $rangeEnd,
            'categories' => $categories,
            'counts' => [
                'total' => (int)$summary['total_cnt'],
                'available' => (int)$summary['avail_cnt'],
                'unavailable' => (int)$summary['unavail_cnt'],
            ],
        ];
    }

    /**
     * Browse the shared global product catalog for adding products to a Business Unit.
     * Clearly marks products already associated with `$unitId`.
     *
     * @param array{q?:string,category?:string} $filters
     * @return array{
     *   rows: array<int,array<string,mixed>>,
     *   total: int,
     *   page: int,
     *   pages: int,
     *   per_page: int,
     *   range_start: int,
     *   range_end: int,
     *   categories: array<int,string>
     * }
     */
    public function browseGlobalCatalog(int $unitId, array $filters = [], int $page = 1, int $perPage = 10): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(50, $perPage));

        $q = trim((string)($filters['q'] ?? ''));
        $category = trim((string)($filters['category'] ?? ''));

        $where = ['1 = 1'];
        $filterParams = [];

        if ($q !== '') {
            $where[] = '(p.product_name LIKE ? OR p.sku LIKE ?)';
            $like = '%' . $q . '%';
            $filterParams[] = $like;
            $filterParams[] = $like;
        }
        if ($category !== '') {
            $where[] = 'p.product_category = ?';
            $filterParams[] = $category;
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM product p WHERE {$whereSql}");
        $countStmt->execute($filterParams);
        $total = (int)$countStmt->fetchColumn();

        $pages = max(1, (int)ceil($total / $perPage));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * $perPage;

        $listStmt = $this->db->prepare(
            "SELECT p.product_id, p.product_name, p.description, p.product_category, p.sku, p.image_url,
                    bp.business_product_id, bp.product_status AS unit_product_status,
                    COALESCE(
                        bp.selling_price,
                        (SELECT bp2.selling_price
                         FROM business_product bp2
                         WHERE bp2.product_id = p.product_id
                         ORDER BY bp2.business_product_id ASC
                         LIMIT 1),
                        0.00
                    ) AS reference_price
             FROM product p
             LEFT JOIN business_product bp
               ON bp.product_id = p.product_id
              AND bp.business_unit_id = ?
             WHERE {$whereSql}
             ORDER BY (bp.business_product_id IS NOT NULL) ASC, p.product_name ASC, p.product_id ASC
             LIMIT {$perPage} OFFSET {$offset}"
        );
        $listStmt->execute(array_merge([$unitId], $filterParams));
        $rawRows = $listStmt->fetchAll(PDO::FETCH_ASSOC);

        $rows = [];
        foreach ($rawRows as $r) {
            $isAdded = $r['business_product_id'] !== null;
            $rows[] = [
                'product_id' => (int)$r['product_id'],
                'product_name' => (string)$r['product_name'],
                'description' => (string)($r['description'] ?? ''),
                'product_category' => (string)($r['product_category'] ?? ''),
                'sku' => (string)($r['sku'] ?? ''),
                'image_url' => $r['image_url'] !== null ? (string)$r['image_url'] : null,
                'reference_price' => (float)$r['reference_price'],
                'is_added' => $isAdded,
                'business_product_id' => $isAdded ? (int)$r['business_product_id'] : null,
                'unit_product_status' => $isAdded ? (string)$r['unit_product_status'] : null,
            ];
        }

        $catStmt = $this->db->query(
            "SELECT DISTINCT product_category
             FROM product
             WHERE product_category IS NOT NULL
               AND product_category <> ''
             ORDER BY product_category ASC"
        );
        $categories = $catStmt ? $catStmt->fetchAll(PDO::FETCH_COLUMN) : [];

        $rowCount = count($rows);
        $rangeStart = $total > 0 && $rowCount > 0 ? ($offset + 1) : 0;
        $rangeEnd = $total > 0 && $rowCount > 0 ? ($offset + $rowCount) : 0;

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'per_page' => $perPage,
            'range_start' => $rangeStart,
            'range_end' => $rangeEnd,
            'categories' => $categories,
        ];
    }

    /**
     * Associate an existing shared global catalog product with a Business Unit's digital store.
     *
     * Safe explicit initial state: newly added products start as `inactive` (Unavailable)
     * so they are not immediately purchasable until the Business Manager explicitly marks
     * them Available. Never creates/edits global `product` rows or touches `inventory`.
     *
     * @return array{ok:bool,status:int,message:string,business_product_id?:int,product_status?:string,selling_price?:float}
     */
    public function addProductToUnit(int $unitId, int $productId, int $actorUserId): array
    {
        if ($unitId <= 0 || $productId <= 0) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Select a valid catalog product to add.',
            ];
        }

        $pStmt = $this->db->prepare(
            'SELECT product_id, product_name, sku FROM product WHERE product_id = ?'
        );
        $pStmt->execute([$productId]);
        $product = $pStmt->fetch(PDO::FETCH_ASSOC);
        if (!$product) {
            return [
                'ok' => false,
                'status' => 404,
                'message' => 'The selected catalog product does not exist.',
            ];
        }

        $dupStmt = $this->db->prepare(
            'SELECT business_product_id FROM business_product WHERE business_unit_id = ? AND product_id = ?'
        );
        $dupStmt->execute([$unitId, $productId]);
        if ($dupStmt->fetchColumn()) {
            return [
                'ok' => false,
                'status' => 409,
                'message' => "'{$product['product_name']}' is already in this Business Unit's digital store catalog.",
            ];
        }

        // Reuse existing configured selling price if present on another unit; otherwise 0.00.
        $priceStmt = $this->db->prepare(
            'SELECT selling_price FROM business_product WHERE product_id = ? ORDER BY business_product_id ASC LIMIT 1'
        );
        $priceStmt->execute([$productId]);
        $refPrice = $priceStmt->fetchColumn();
        $sellingPrice = ($refPrice !== false && is_numeric($refPrice) && (float)$refPrice >= 0)
            ? round((float)$refPrice, 2)
            : 0.00;

        try {
            $ins = $this->db->prepare(
                "INSERT INTO business_product (business_unit_id, product_id, selling_price, product_status, requires_batch_tracking)
                 VALUES (?, ?, ?, 'inactive', 0)"
            );
            $ins->execute([$unitId, $productId, $sellingPrice]);
            $bpId = (int)$this->db->lastInsertId();
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                return [
                    'ok' => false,
                    'status' => 409,
                    'message' => "'{$product['product_name']}' is already in this Business Unit's digital store catalog.",
                ];
            }
            throw $e;
        }

        $skuLabel = trim((string)($product['sku'] ?? ''));
        $skuSuffix = $skuLabel !== '' ? " ({$skuLabel})" : '';
        Audit::record(
            $this->db,
            'product.catalog_add',
            "Added catalog product '{$product['product_name']}'{$skuSuffix} to Business Unit digital store as Unavailable",
            $unitId,
            $actorUserId,
            null,
            null,
            self::STATUS_UNAVAILABLE,
            'business_product',
            $bpId
        );

        return [
            'ok' => true,
            'status' => 201,
            'message' => "Added '{$product['product_name']}' to the digital store catalog as Unavailable. Mark it Available when ready for customer purchase.",
            'business_product_id' => $bpId,
            'product_status' => self::STATUS_UNAVAILABLE,
            'selling_price' => $sellingPrice,
        ];
    }

    /**
     * Mark a Business Unit's catalog product Available ('active') or Unavailable ('inactive').
     * Strictly scoped to `$unitId`; never touches global `product` or `inventory` records.
     *
     * @return array{ok:bool,status:int,message:string,product_status?:string}
     */
    public function setAvailability(int $unitId, int $businessProductId, string $targetAvailability, int $actorUserId): array
    {
        $newStatus = self::normalizeAvailability($targetAvailability);
        if ($newStatus === '') {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Invalid availability state requested.',
            ];
        }

        $stmt = $this->db->prepare(
            'SELECT bp.business_product_id, bp.business_unit_id, bp.product_status, p.product_name
             FROM business_product bp
             JOIN product p ON p.product_id = bp.product_id
             WHERE bp.business_product_id = ? AND bp.business_unit_id = ?'
        );
        $stmt->execute([$businessProductId, $unitId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return [
                'ok' => false,
                'status' => 404,
                'message' => 'Product not found in this Business Unit catalog.',
            ];
        }

        $upd = $this->db->prepare(
            'UPDATE business_product SET product_status = ? WHERE business_product_id = ? AND business_unit_id = ?'
        );
        $upd->execute([$newStatus, $businessProductId, $unitId]);

        $label = $newStatus === self::STATUS_AVAILABLE ? 'Available' : 'Unavailable';
        Audit::record(
            $this->db,
            'product.availability_change',
            "Marked '{$row['product_name']}' as {$label} in Business Unit digital store (historical records preserved)",
            $unitId,
            $actorUserId,
            null,
            (string)$row['product_status'],
            $newStatus,
            'business_product',
            $businessProductId
        );

        return [
            'ok' => true,
            'status' => 200,
            'message' => "'{$row['product_name']}' is now marked {$label}.",
            'product_status' => $newStatus,
        ];
    }
}
