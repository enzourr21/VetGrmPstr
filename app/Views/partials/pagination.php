<?php
/**
 * Shared progressive-enhancement pagination partial.
 *
 * Expected variables:
 * - array $pagination (from App\Core\Pagination::resolve())
 * - string $paginationBasePath (e.g., '/manager/refunds')
 * - array $paginationQuery (active query parameters to preserve)
 * - string $paginationAriaLabel (optional, default 'Pagination')
 * - string $paginationPageParam (optional, default 'page')
 */
$pg = $pagination ?? null;
$pgAlwaysShow = !empty($paginationAlwaysShow);
if (!is_array($pg) || (!$pgAlwaysShow && (int)($pg['pages'] ?? 1) <= 1) || (int)($pg['total'] ?? 0) <= 0) {
    return;
}

$pgBasePath = (string)($paginationBasePath ?? '/');
$pgQuery = is_array($paginationQuery ?? null) ? $paginationQuery : [];
$pgAriaLabel = (string)($paginationAriaLabel ?? 'Pagination');
$pgParam = (string)($paginationPageParam ?? 'page');
$pgPage = max(1, (int)($pg['page'] ?? 1));
$pgPages = max(1, (int)($pg['pages'] ?? 1));
$pgTotal = max(0, (int)($pg['total'] ?? 0));
$pgPerPage = max(1, (int)($pg['per_page'] ?? 12));
$pgOffset = isset($pg['offset']) ? max(0, (int)$pg['offset']) : (($pgPage - 1) * $pgPerPage);
$pgStart = isset($pg['range_start']) ? (int)$pg['range_start'] : ($pgTotal > 0 ? ($pgOffset + 1) : 0);
$pgEnd = isset($pg['range_end']) ? (int)$pg['range_end'] : ($pgTotal > 0 ? min($pgTotal, $pgOffset + $pgPerPage) : 0);
$pgHasPrev = array_key_exists('has_prev', $pg) ? !empty($pg['has_prev']) : ($pgPage > 1);
$pgHasNext = array_key_exists('has_next', $pg) ? !empty($pg['has_next']) : ($pgPage < $pgPages);

$prevUrl = \App\Core\Pagination::buildPageUrl($pgBasePath, $pgQuery, max(1, $pgPage - 1), $pgParam);
$nextUrl = \App\Core\Pagination::buildPageUrl($pgBasePath, $pgQuery, min($pgPages, $pgPage + 1), $pgParam);
?>
<div class="pagination-bar" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; margin-top: 1rem; padding-top: 0.9rem; border-top: 1px solid var(--line);">
  <span class="caption tabular">Showing <?= $pgStart ?>&ndash;<?= $pgEnd ?> of <?= $pgTotal ?></span>
  <nav class="pagination-centered" aria-label="<?= e($pgAriaLabel) ?>" style="margin: 0;">
    <?php if ($pgHasPrev): ?>
      <a href="<?= e($prevUrl) ?>" class="btn ghost btn-sm pagination-prev" data-async-link>&larr; Previous</a>
    <?php else: ?>
      <span class="btn ghost btn-sm pagination-prev is-disabled" aria-disabled="true" style="opacity: 0.5; pointer-events: none;">&larr; Previous</span>
    <?php endif; ?>

    <span class="pagination-sep">&middot;</span>
    <span class="pagination-status tabular">Page <?= $pgPage ?> of <?= $pgPages ?></span>
    <span class="pagination-sep">&middot;</span>

    <?php if ($pgHasNext): ?>
      <a href="<?= e($nextUrl) ?>" class="btn ghost btn-sm pagination-next" data-async-link>Next &rarr;</a>
    <?php else: ?>
      <span class="btn ghost btn-sm pagination-next is-disabled" aria-disabled="true" style="opacity: 0.5; pointer-events: none;">Next &rarr;</span>
    <?php endif; ?>
  </nav>
</div>
