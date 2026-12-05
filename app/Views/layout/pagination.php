<?php /* app/Views/layout/pagination.php */
/** @var array $log - paginated data: items, total, per_page, current_page, last_page */
$pag = $log ?? $pagination ?? [];
if (empty($pag) || ($pag['last_page'] ?? 1) <= 1) return;
// Page links keep everything else in the address (search, sort, filters) — "?page=2" alone dropped them, so page 2 of a
// filtered or sorted list was page 2 of the whole list (Dec 2026). Only scalar values are carried over.
$__pq = array_filter((array) ($_GET ?? []), static fn ($v, $k) => $k !== 'page' && is_scalar($v), ARRAY_FILTER_USE_BOTH);
$__pageUrl = static fn (int $p): string => e('?' . http_build_query($__pq + ['page' => $p]));
?>
<div class="pagination">
    <?php if ($pag['current_page'] > 1): ?>
    <a href="<?= $__pageUrl($pag['current_page'] - 1) ?>">‹ Prev</a>
    <?php endif; ?>

    <?php
    $start = max(1, $pag['current_page'] - 2);
    $end   = min($pag['last_page'], $pag['current_page'] + 2);
    if ($start > 1): ?><a href="<?= $__pageUrl(1) ?>">1</a><?php if ($start > 2): ?><span>…</span><?php endif; endif;
    for ($p = $start; $p <= $end; $p++):
    ?>
    <?php if ($p === $pag['current_page']): ?>
    <span class="current"><?= $p ?></span>
    <?php else: ?>
    <a href="<?= $__pageUrl($p) ?>"><?= $p ?></a>
    <?php endif; ?>
    <?php endfor;
    if ($end < $pag['last_page']): if ($end < $pag['last_page'] - 1): ?><span>…</span><?php endif; ?>
    <a href="<?= $__pageUrl($pag['last_page']) ?>"><?= $pag['last_page'] ?></a>
    <?php endif; ?>

    <?php if ($pag['current_page'] < $pag['last_page']): ?>
    <a href="<?= $__pageUrl($pag['current_page'] + 1) ?>">Next ›</a>
    <?php endif; ?>
</div>
<div style="font-size:12px;color:var(--color-gray-400);margin-top:.35rem">
    Showing <?= (($pag['current_page']-1)*$pag['per_page'])+1 ?>–<?= min($pag['current_page']*$pag['per_page'], $pag['total']) ?> of <?= number_format($pag['total']) ?>
</div>
