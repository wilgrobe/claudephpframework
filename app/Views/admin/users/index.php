<?php $pageTitle = 'Users';
/**
 * All Users. Sort by any column (click a heading; again to reverse) and filter by role, status, sign-up dates and last
 * sign-in, plus the name/email search. The sort and the filters live in the address, so paging keeps them.
 * @var \Core\Http\ListQuery $list   sort + filters (UserController::index)
 * @var array $roles  id, name — for the Role filter
 */
$__lq = $list ?? null;
// A sortable heading: a link that flips the direction, an arrow on the current column, aria-sort for screen readers.
$__th = static function (string $key, string $label) use ($__lq): string {
    if (!$__lq) { return '<th>' . e($label) . '</th>'; }
    return '<th aria-sort="' . e($__lq->ariaSort($key)) . '"><a href="' . e($__lq->sortUrl($key)) . '" style="color:inherit;text-decoration:none">'
         . e($label) . e($__lq->arrow($key)) . '</a></th>';
};
$__f = static fn (string $k): string => $__lq ? $__lq->filter($k) : '';
$__any = $__lq && $__lq->filters() !== [];
?>
<?php include BASE_PATH . '/app/Views/layout/header.php'; ?>

<div class="card">
    <div class="card-header">
        <h2>All Users</h2>
        <a href="/admin/users/create" class="btn btn-primary btn-sm">+ New User</a>
    </div>
    <?php if ($__lq): ?>
    <form method="get" action="/admin/users" class="users-filter" style="display:flex;flex-wrap:wrap;gap:.5rem;align-items:flex-end;padding:.75rem 1.25rem;border-bottom:1px solid var(--border-default,#e5e7eb)">
        <input type="hidden" name="sort" value="<?= e($__lq->sort()) ?>"><input type="hidden" name="dir" value="<?= e($__lq->dir()) ?>">
        <label style="font-size:12px">Search<br><input type="search" name="q" value="<?= e($__f('q')) ?>" placeholder="Name or email" class="form-control" style="min-width:12rem"></label>
        <label style="font-size:12px">Role<br><select name="role" class="form-control">
            <option value="">Any</option>
            <?php foreach (($roles ?? []) as $r): ?><option value="<?= (int) $r['id'] ?>"<?= $__f('role') === (string) $r['id'] ? ' selected' : '' ?>><?= e($r['name']) ?></option><?php endforeach; ?>
        </select></label>
        <label style="font-size:12px">Status<br><select name="status" class="form-control">
            <option value="">Any</option>
            <?php foreach (\App\Controllers\UserController::STATUSES as $k => $v): ?><option value="<?= e($k) ?>"<?= $__f('status') === $k ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?>
        </select></label>
        <label style="font-size:12px">Signed up from<br><input type="date" name="joined_from" value="<?= e($__f('joined_from')) ?>" class="form-control"></label>
        <label style="font-size:12px">to<br><input type="date" name="joined_to" value="<?= e($__f('joined_to')) ?>" class="form-control"></label>
        <label style="font-size:12px">Last sign-in<br><select name="login" class="form-control">
            <option value="">Any time</option>
            <?php foreach (\App\Controllers\UserController::LOGIN as $k => $v): ?><option value="<?= e((string) $k) ?>"<?= $__f('login') === (string) $k ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?>
        </select></label>
        <button class="btn btn-sm btn-primary">Filter</button>
        <?php if ($__any): ?><a class="btn btn-sm btn-secondary" href="/admin/users?<?= e(http_build_query(['sort' => $__lq->sort(), 'dir' => $__lq->dir()])) ?>">Clear</a><?php endif; ?>
    </form>
    <?php endif; ?>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <?= $__th('name', 'User') ?>
                    <?= $__th('roles', 'Roles') ?>
                    <?= $__th('status', 'Status') ?>
                    <?= $__th('last_login', 'Last Login') ?>
                    <?= $__th('joined', 'Joined') ?>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($users as $u): ?>
            <tr>
                <td>
                    <div style="display:flex;align-items:center;gap:.6rem">
                        <span class="avatar"><?= e(strtoupper(substr($u['first_name']??'?',0,1))) ?></span>
                        <div>
                            <div style="font-weight:500"><?= e(($u['first_name']??'').' '.($u['last_name']??'')) ?></div>
                            <div style="font-size:12px;color:var(--color-gray-500)"><?= e($u['email']) ?></div>
                        </div>
                    </div>
                    <?php if ($u['is_superadmin']): ?><span class="badge badge-danger" style="margin-top:.25rem">Superadmin</span><?php endif; ?>
                </td>
                <td>
                    <?php foreach (($u['roles_list'] ?? []) as $r): ?>
                    <span class="badge badge-primary"><?= e($r['name']) ?></span>
                    <?php endforeach; ?>
                </td>
                <td>
                    <?php if ($u['is_active']): ?>
                    <span class="badge badge-success">Active</span>
                    <?php else: ?>
                    <span class="badge badge-danger">Inactive</span>
                    <?php endif; ?>
                </td>
                <td style="color:var(--color-gray-500);font-size:13px">
                    <?= $u['last_login_at'] ? date('M j, Y', strtotime($u['last_login_at'])) : 'Never' ?>
                </td>
                <td style="color:var(--color-gray-500);font-size:13px">
                    <?= !empty($u['created_at']) ? date('M j, Y', strtotime($u['created_at'])) : '' ?>
                </td>
                <td>
                    <div style="display:flex;gap:.35rem;flex-wrap:wrap">
                        <a href="/admin/users/<?= $u['id'] ?>" class="btn btn-xs btn-secondary">View</a>
                        <a href="/admin/users/<?= $u['id'] ?>/edit" class="btn btn-xs btn-secondary">Edit</a>
                        <?php if (auth()->isSuperadminModeOn()): ?>
                        <form method="POST" action="/admin/users/<?= $u['id'] ?>/emulate">
                            <?= csrf_field() ?><button class="btn btn-xs btn-secondary">Emulate</button>
                        </form>
                        <?php endif; ?>
                        <?php if ($u['id'] !== auth()->id()): ?>
                        <form method="POST" action="/admin/users/<?= $u['id'] ?>/delete"
                              data-confirm="Delete user <?= e(($u['first_name']??'').' '.($u['last_name']??'')) ?>?">
                            <?= csrf_field() ?><button class="btn btn-xs btn-danger">Delete</button>
                        </form>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($users)): ?>
            <tr><td colspan="6" style="color:var(--color-gray-500);padding:1.25rem"><?= $__any ? 'No users match these filters.' : 'No users yet.' ?></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if (!empty($pagination)): ?>
    <div style="padding:1rem 1.25rem">
        <?php include BASE_PATH . '/app/Views/layout/pagination.php'; ?>
    </div>
    <?php endif; ?>
</div>

<?php include BASE_PATH . '/app/Views/layout/footer.php'; ?>
