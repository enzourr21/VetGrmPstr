<?php
declare(strict_types=1);

namespace App\Core;

final class Pagination
{
    public const DEFAULT_PER_PAGE = 15;

    /**
     * Parse a raw page query parameter safely into a 1-based positive integer.
     */
    public static function parsePage(mixed $raw): int
    {
        if (!is_scalar($raw)) {
            return 1;
        }
        $str = trim((string)$raw);
        if ($str === '' || !ctype_digit($str)) {
            return 1;
        }
        return max(1, (int)$str);
    }

    /**
     * Resolve deterministic pagination metadata with clamped page bounds.
     *
     * @return array{
     *   total: int,
     *   page: int,
     *   pages: int,
     *   per_page: int,
     *   offset: int,
     *   range_start: int,
     *   range_end: int,
     *   has_prev: bool,
     *   has_next: bool
     * }
     */
    public static function resolve(int $total, int $requestedPage, int $perPage = self::DEFAULT_PER_PAGE): array
    {
        $safeTotal = max(0, $total);
        $safePerPage = max(1, min(100, $perPage));
        $pages = max(1, (int)ceil($safeTotal / $safePerPage));
        $page = max(1, min($pages, max(1, $requestedPage)));
        $offset = ($page - 1) * $safePerPage;

        $pageItemCount = $safeTotal > 0 ? min($safePerPage, max(0, $safeTotal - $offset)) : 0;
        $rangeStart = $pageItemCount > 0 ? ($offset + 1) : 0;
        $rangeEnd = $pageItemCount > 0 ? ($offset + $pageItemCount) : 0;

        return [
            'total' => $safeTotal,
            'page' => $page,
            'pages' => $pages,
            'per_page' => $safePerPage,
            'offset' => $offset,
            'range_start' => $rangeStart,
            'range_end' => $rangeEnd,
            'has_prev' => $page > 1,
            'has_next' => $page < $pages,
        ];
    }

    /**
     * Build a canonical URL for $targetPage, preserving active query parameters
     * and omitting the page parameter on Page 1.
     *
     * @param array<string, mixed> $queryParams
     */
    public static function buildPageUrl(
        string $basePath,
        array $queryParams,
        int $targetPage,
        string $pageParam = 'page'
    ): string {
        $clean = [];
        foreach ($queryParams as $key => $val) {
            if (!is_string($key) || $key === '' || $key === $pageParam) {
                continue;
            }
            if ($val === null || $val === '') {
                continue;
            }
            if (is_scalar($val)) {
                $clean[$key] = (string)$val;
            }
        }

        if ($targetPage > 1) {
            $clean[$pageParam] = (string)$targetPage;
        }

        return $basePath . ($clean ? ('?' . http_build_query($clean)) : '');
    }
}
