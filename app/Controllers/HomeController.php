<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Session;
use App\Models\Units;
use App\Services\CheckoutHoldService;

final class HomeController extends Controller
{
    public function index(): void
    {
        $staffs = $this->fetchPublicStaff();
        $reviews = $this->fetchReviews(3);

        $this->render('home', [
            'title' => 'PawCariño',
            'staffs' => $staffs,
            'reviews' => $reviews,
        ]);
    }

    public function search(): void
    {
        $q = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
        $products = [];
        $groomingServices = [];
        $vetServices = [];

        if ($q !== '') {
            $like = '%' . $q . '%';

            $availSql = CheckoutHoldService::availableStockSql('i', 'bp');
            $pStmt = $this->db->prepare(
                "SELECT bp.business_product_id, bp.business_unit_id, bp.selling_price,
                        bu.business_unit_name, p.product_name, p.description, p.product_category,
                        {$availSql} AS available
                 FROM business_product bp
                 JOIN product p ON p.product_id = bp.product_id
                 JOIN business_unit bu ON bu.business_unit_id = bp.business_unit_id
                 LEFT JOIN inventory i ON i.business_product_id = bp.business_product_id
                 WHERE bp.product_status='active' AND bu.business_unit_status='active'
                   AND (p.product_name LIKE ? OR p.description LIKE ? OR p.product_category LIKE ? OR bu.business_unit_name LIKE ?)
                 ORDER BY bu.business_unit_id, p.product_name"
            );
            $pStmt->execute([$like, $like, $like, $like]);
            $products = $pStmt->fetchAll();

            $sStmt = $this->db->prepare(
                "SELECT service_id, service_name, service_category, description, base_price, estimated_duration_minutes
                 FROM service
                 WHERE service_status='active'
                   AND (service_name LIKE ? OR description LIKE ? OR service_category LIKE ?)
                 ORDER BY service_name"
            );
            $sStmt->execute([$like, $like, $like]);
            foreach ($sStmt->fetchAll() as $row) {
                if ($row['service_category'] === 'grooming') {
                    $groomingServices[] = $row;
                } else {
                    $vetServices[] = $row;
                }
            }
        }

        $this->render('public/search', [
            'title' => $q !== '' ? 'Search: ' . $q : 'Search Catalog & Services',
            'q' => $q,
            'products' => $products,
            'groomingServices' => $groomingServices,
            'vetServices' => $vetServices,
        ]);
    }

    /**
     * Public combobox suggestions for the landing page search bar (strictly up to 3 rows).
     */
    public function searchSuggestions(): void
    {
        $q = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
        if (mb_strlen($q) > 120) {
            $q = mb_substr($q, 0, 120);
        }

        $availSql = CheckoutHoldService::availableStockSql('i', 'bp');
        $candidates = [];

        if ($q === '') {
            // Balanced default suggestions on focus: 1 active product, 1 vet service, 1 grooming treatment.
            $pStmt = $this->db->query(
                "SELECT bp.business_product_id, bp.business_unit_id, bp.selling_price,
                        bu.business_unit_name, p.product_name,
                        {$availSql} AS available
                 FROM business_product bp
                 JOIN product p ON p.product_id = bp.product_id
                 JOIN business_unit bu ON bu.business_unit_id = bp.business_unit_id
                 LEFT JOIN inventory i ON i.business_product_id = bp.business_product_id
                 WHERE bp.product_status='active' AND bu.business_unit_status='active'
                 ORDER BY ({$availSql} > 0) DESC, p.product_name ASC
                 LIMIT 3"
            );
            $prodRows = $pStmt->fetchAll();

            $vetRows = $this->db->query(
                "SELECT service_id, service_name, service_category, base_price, estimated_duration_minutes
                 FROM service
                 WHERE service_status='active' AND service_category='medical'
                 ORDER BY service_name ASC
                 LIMIT 3"
            )->fetchAll();

            $groomRows = $this->db->query(
                "SELECT service_id, service_name, service_category, base_price, estimated_duration_minutes
                 FROM service
                 WHERE service_status='active' AND service_category='grooming'
                 ORDER BY service_name ASC
                 LIMIT 3"
            )->fetchAll();

            // Interleave 1 from each bucket so up to 3 rows span products, veterinary, and grooming.
            for ($i = 0; $i < 3 && count($candidates) < 3; $i++) {
                if (isset($prodRows[$i]) && count($candidates) < 3) {
                    $candidates[] = $this->formatProductSuggestion($prodRows[$i]);
                }
                if (isset($vetRows[$i]) && count($candidates) < 3) {
                    $candidates[] = $this->formatServiceSuggestion($vetRows[$i]);
                }
                if (isset($groomRows[$i]) && count($candidates) < 3) {
                    $candidates[] = $this->formatServiceSuggestion($groomRows[$i]);
                }
            }
        } else {
            $prefix = $q . '%';
            $like = '%' . $q . '%';

            $pStmt = $this->db->prepare(
                "SELECT bp.business_product_id, bp.business_unit_id, bp.selling_price,
                        bu.business_unit_name, p.product_name,
                        {$availSql} AS available,
                        CASE
                            WHEN p.product_name LIKE ? THEN 0
                            WHEN p.product_name LIKE ? THEN 1
                            ELSE 2
                        END AS match_rank
                 FROM business_product bp
                 JOIN product p ON p.product_id = bp.product_id
                 JOIN business_unit bu ON bu.business_unit_id = bp.business_unit_id
                 LEFT JOIN inventory i ON i.business_product_id = bp.business_product_id
                 WHERE bp.product_status='active' AND bu.business_unit_status='active'
                   AND (p.product_name LIKE ? OR p.description LIKE ? OR p.product_category LIKE ? OR bu.business_unit_name LIKE ?)
                 ORDER BY match_rank ASC, ({$availSql} > 0) DESC, p.product_name ASC
                 LIMIT 3"
            );
            $pStmt->execute([$prefix, $like, $like, $like, $like, $like]);

            $ranked = [];
            foreach ($pStmt->fetchAll() as $row) {
                $ranked[] = [
                    'rank' => (int)$row['match_rank'],
                    'name' => mb_strtolower((string)$row['product_name']),
                    'item' => $this->formatProductSuggestion($row),
                ];
            }

            $sStmt = $this->db->prepare(
                "SELECT service_id, service_name, service_category, base_price, estimated_duration_minutes,
                        CASE
                            WHEN service_name LIKE ? THEN 0
                            WHEN service_name LIKE ? THEN 1
                            ELSE 2
                        END AS match_rank
                 FROM service
                 WHERE service_status='active'
                   AND (service_name LIKE ? OR description LIKE ? OR service_category LIKE ?)
                 ORDER BY match_rank ASC, service_name ASC
                 LIMIT 3"
            );
            $sStmt->execute([$prefix, $like, $like, $like, $like]);

            foreach ($sStmt->fetchAll() as $row) {
                $ranked[] = [
                    'rank' => (int)$row['match_rank'],
                    'name' => mb_strtolower((string)$row['service_name']),
                    'item' => $this->formatServiceSuggestion($row),
                ];
            }

            usort($ranked, static function (array $a, array $b): int {
                if ($a['rank'] !== $b['rank']) {
                    return $a['rank'] <=> $b['rank'];
                }
                return strcmp($a['name'], $b['name']);
            });

            foreach (array_slice($ranked, 0, 3) as $entry) {
                $candidates[] = $entry['item'];
            }
        }

        $this->respondJsonPayload([
            'ok' => true,
            'q' => $q,
            'suggestions' => array_slice($candidates, 0, 3),
        ], 200);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private function formatProductSuggestion(array $row): array
    {
        $buId = (int)$row['business_unit_id'];
        $bpId = (int)$row['business_product_id'];
        $name = (string)$row['product_name'];
        $avail = (int)($row['available'] ?? 0);
        $stockText = $avail > 0 ? ($avail . ' in stock') : 'Out of stock';

        return [
            'type' => 'product',
            'badge' => (string)($row['business_unit_name'] ?: 'Pet Store'),
            'label' => $name,
            'value' => $name,
            'meta' => money($row['selling_price']) . ' · ' . $stockText,
            'url' => '/shop/' . $buId . '/product/' . $bpId,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private function formatServiceSuggestion(array $row): array
    {
        $name = (string)$row['service_name'];
        $isGrooming = (string)($row['service_category'] ?? '') === 'grooming';
        $mins = (int)($row['estimated_duration_minutes'] ?? 0);
        $meta = money($row['base_price']) . ($mins > 0 ? (' · ' . $mins . ' mins') : '');

        return [
            'type' => $isGrooming ? 'grooming' : 'medical',
            'badge' => $isGrooming ? 'Grooming' : 'Veterinary',
            'label' => $name,
            'value' => $name,
            'meta' => $meta,
            'url' => '/search?q=' . rawurlencode($name),
        ];
    }

    public function services(): void
    {
        $groomingServices = $this->db->query(
            "SELECT service_id, service_name, description, base_price, estimated_duration_minutes
             FROM service WHERE service_category='grooming' AND service_status='active' ORDER BY service_name"
        )->fetchAll();

        $vetServices = $this->db->query(
            "SELECT service_id, service_name, description, base_price, estimated_duration_minutes
             FROM service WHERE service_category='medical' AND service_status='active' ORDER BY service_name"
        )->fetchAll();

        $this->render('public/services', [
            'title' => 'Veterinary & Grooming Services',
            'groomingServices' => $groomingServices,
            'vetServices' => $vetServices,
        ]);
    }

    public function staffs(): void
    {
        $this->render('public/staffs', [
            'title' => 'Our Team & Business Managers',
            'staffs' => $this->fetchPublicStaff(),
            'units' => Units::all(),
        ]);
    }

    public function reviews(): void
    {
        $this->render('public/reviews', [
            'title' => 'Customer Reviews',
            'reviews' => $this->buildReviewsList(),
            'units' => Units::all(),
            'errors' => [],
            'old' => [],
        ]);
    }

    public function storeReview(): void
    {
        [, $cid] = $this->requireCustomer();
        CSRF::check();

        $rating = (int)$this->post('rating', '5');
        $unitIdRaw = $this->post('business_unit_id');
        $unitId = ($unitIdRaw !== '' && ctype_digit($unitIdRaw)) ? (int)$unitIdRaw : null;
        $title = $this->post('review_title');
        $comment = $this->post('comment');

        $errors = [];
        if ($rating < 1 || $rating > 5) {
            $errors['rating'] = 'Choose a rating between 1 and 5 stars.';
        }
        if ($unitId !== null && Units::find($unitId) === null) {
            $errors['business_unit_id'] = 'Choose a valid business unit.';
        }
        if ($title === '' || mb_strlen($title) > 150) {
            $errors['review_title'] = 'Enter a short headline for your review (max 150 characters).';
        }
        if ($comment === '' || mb_strlen($comment) < 5 || mb_strlen($comment) > 1500) {
            $errors['comment'] = 'Share a few words about your experience (5 to 1500 characters).';
        }

        if ($errors) {
            http_response_code(422);
            $this->render('public/reviews', [
                'title' => 'Customer Reviews',
                'reviews' => $this->buildReviewsList(),
                'units' => Units::all(),
                'errors' => $errors,
                'old' => [
                    'rating' => $rating,
                    'business_unit_id' => $unitId,
                    'review_title' => $title,
                    'comment' => $comment,
                ],
            ]);
            return;
        }

        $stmt = $this->db->prepare(
            'INSERT INTO customer_review (customer_id, business_unit_id, rating, review_title, comment) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$cid, $unitId, $rating, $title, $comment]);

        Session::flash('success', 'Thank you for sharing your review!');
        $this->redirect('/reviews');
    }

    /**
     * Public-safe employee directory query: exposes ONLY first_name, last_name, position,
     * public role name, and business unit name. Never exposes email, phone, or account IDs.
     * Excludes purely internal system/super administrator accounts.
     */
    private function fetchPublicStaff(): array
    {
        return $this->db->query(
            "SELECT e.first_name, e.last_name, e.position,
                    GROUP_CONCAT(DISTINCT r.role_name ORDER BY r.role_name SEPARATOR ', ') AS roles,
                    COALESCE(
                      NULLIF(GROUP_CONCAT(DISTINCT bu.business_unit_name ORDER BY bu.business_unit_name SEPARATOR ' · '), ''),
                      bu_emp.business_unit_name
                    ) AS units
             FROM employee e
             JOIN user_account ua ON ua.user_account_id = e.user_account_id AND ua.is_super_admin = 0
             LEFT JOIN business_unit bu_emp ON bu_emp.business_unit_id = e.business_unit_id
             LEFT JOIN account_role ar ON ar.user_account_id = e.user_account_id
             LEFT JOIN role r ON r.role_id = ar.role_id
             LEFT JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id
             WHERE e.employee_status = 'active'
               AND e.position NOT IN ('Super Administrator', 'System Administrator')
             GROUP BY e.employee_id, e.first_name, e.last_name, e.position, bu_emp.business_unit_name
             ORDER BY FIELD( MIN(r.role_name), 'BUSINESS_MANAGER', 'VETERINARIAN_WORKSPACE', 'VETERINARIAN', 'VETERINARY_NURSE_WORKSPACE', 'NURSE', 'VETERINARY_TECHNICIAN_WORKSPACE', 'TECHNICIAN', 'RECEPTIONIST' ), e.last_name"
        )->fetchAll();
    }

    private function buildReviewsList(): array
    {
        $reviews = $this->fetchReviews(50);
        if (AuthController::isDemoEnvironmentAllowed()) {
            $reviews = array_merge($reviews, $this->sampleDevReviews());
        }
        return $reviews;
    }

    /**
     * Development-only sample review fixtures (never written to customer_review or customer tables).
     *
     * @return array<int, array<string, mixed>>
     */
    private function sampleDevReviews(): array
    {
        return [
            [
                'review_id' => 0,
                'rating' => 5,
                'review_title' => 'Fresh kibble stock and fast pickup',
                'comment' => '[SAMPLE] Ordered a 2kg bag of Adult Dog Kibble online and picked it up the same afternoon. Pricing matched the catalog and the staff had our order ready at the counter.',
                'created_at' => '2026-11-12 10:15:00',
                'first_name' => 'Demo Owner',
                'last_initial' => 'A',
                'business_unit_name' => Units::PET_STORE,
                'is_sample' => true,
            ],
            [
                'review_id' => 0,
                'rating' => 5,
                'review_title' => 'Gentle full grooming for an anxious terrier',
                'comment' => '[SAMPLE] Our wire-haired terrier usually gets nervous around clippers, so we added handling notes when requesting the appointment. The stylist took extra time letting him settle in, used the oatmeal bath, and checked his paws and ears thoroughly. His coat came back soft, evenly trimmed, and completely tangle-free without any rushing.',
                'created_at' => '2026-11-10 15:40:00',
                'first_name' => 'Demo Owner',
                'last_initial' => 'M',
                'business_unit_name' => Units::GROOMING,
                'is_sample' => true,
            ],
            [
                'review_id' => 0,
                'rating' => 4,
                'review_title' => 'Clear wellness checkup',
                'comment' => '[SAMPLE] Dr. Vance explained every step of the vaccination visit clearly.',
                'created_at' => '2026-11-08 09:30:00',
                'first_name' => 'Demo Owner',
                'last_initial' => 'C',
                'business_unit_name' => Units::VET_CLINIC,
                'is_sample' => true,
            ],
            [
                'review_id' => 0,
                'rating' => 3,
                'review_title' => 'Good toys, one item was out of stock',
                'comment' => '[SAMPLE] The feather wand toy has held up well with two cats. The leave-in conditioner spray was out of stock during our visit, though availability was clearly marked beforehand.',
                'created_at' => '2026-11-05 14:20:00',
                'first_name' => 'Demo Owner',
                'last_initial' => 'L',
                'business_unit_name' => Units::PET_STORE,
                'is_sample' => true,
            ],
            [
                'review_id' => 0,
                'rating' => 5,
                'review_title' => 'Convenient having clinic, grooming, and supplies together',
                'comment' => '[SAMPLE] Being able to check service rates and durations before booking saved us multiple calls. Everything across the clinic and grooming studio felt organized and transparent.',
                'created_at' => '2026-11-02 11:05:00',
                'first_name' => 'Demo Owner',
                'last_initial' => 'J',
                'business_unit_name' => null,
                'is_sample' => true,
            ],
        ];
    }

    private function fetchReviews(int $limit): array
    {
        $limit = max(1, min(100, $limit));
        return $this->db->query(
            "SELECT cr.review_id, cr.rating, cr.review_title, cr.comment, cr.created_at,
                    c.first_name, LEFT(c.last_name, 1) AS last_initial,
                    bu.business_unit_name
             FROM customer_review cr
             JOIN customer c ON c.customer_id = cr.customer_id
             LEFT JOIN business_unit bu ON bu.business_unit_id = cr.business_unit_id
             ORDER BY cr.created_at DESC, cr.review_id DESC
             LIMIT $limit"
        )->fetchAll();
    }
}
