<?php
// tests/Unit/Http/ListQueryTest.php
namespace Tests\Unit\Http;

use App\Controllers\UserController as U;
use Core\Http\ListQuery as L;
use PHPUnit\Framework\TestCase;

/**
 * Sorting and filtering an admin list (Dec 2026) — first used by All Users. What matters most: nothing from the
 * request reaches the SQL text, and the sort and filters survive every link (headings, paging, "Clear").
 */
final class ListQueryTest extends TestCase
{
    private const SORT = ['name' => 'u.last_name', 'joined' => 'u.created_at'];

    private static function lq(array $q): L
    {
        return new L($q, self::SORT, 'joined', 'desc', ['q', 'role']);
    }

    // ── the helper ───────────────────────────────────────────────────────

    public function test_a_known_sort_is_used_and_anything_else_falls_back(): void
    {
        $this->assertSame('u.last_name ASC, u.id ASC', self::lq(['sort' => 'name', 'dir' => 'asc'])->orderBy('u.id'));
        $this->assertSame('u.last_name DESC', self::lq(['sort' => 'name', 'dir' => 'DESC'])->orderBy());
        foreach ([['sort' => 'u.password'], ['sort' => 'name; DROP TABLE users'], ['sort' => ['name']], ['dir' => 'sideways'], []] as $q) {
            $o = self::lq($q)->orderBy();
            $this->assertMatchesRegularExpression('/^u\.(last_name|created_at) (ASC|DESC)$/', $o, json_encode($q));
        }
        $this->assertSame('u.created_at DESC', self::lq(['sort' => 'nope', 'dir' => 'nope'])->orderBy(), 'the default, both ways');
    }

    public function test_the_default_must_itself_be_sortable(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new L([], self::SORT, 'email');
    }

    public function test_only_listed_filters_are_kept_trimmed_and_capped(): void
    {
        $l = self::lq(['q' => '  mira ', 'role' => '3', 'evil' => 'x', 'sort' => 'name']);
        $this->assertSame(['q' => 'mira', 'role' => '3'], $l->filters());
        $this->assertSame('', $l->filter('evil'));
        $this->assertSame('', self::lq(['q' => ['a']])->filter('q'), 'an array is no filter');
        $this->assertSame(200, mb_strlen(self::lq(['q' => str_repeat('x', 500)])->filter('q')));
    }

    public function test_links_keep_the_sort_and_filters_and_a_heading_flips_or_starts_ascending(): void
    {
        $l = self::lq(['sort' => 'name', 'dir' => 'asc', 'q' => 'mira', 'page' => '3']);
        parse_str(ltrim($l->sortUrl('name'), '?'), $a);
        $this->assertSame(['sort' => 'name', 'dir' => 'desc', 'q' => 'mira'], $a, 'same column: flips; back to page 1; keeps the search');
        parse_str(ltrim($l->sortUrl('joined'), '?'), $b);
        $this->assertSame(['sort' => 'joined', 'dir' => 'asc', 'q' => 'mira'], $b, 'another column starts ascending');
        parse_str(ltrim($l->url(['page' => 2, 'q' => null]), '?'), $c);
        $this->assertSame(['sort' => 'name', 'dir' => 'asc', 'page' => '2'], $c, 'null removes a parameter');
        $this->assertSame(' ▲', $l->arrow('name'));
        $this->assertSame('', $l->arrow('joined'));
        $this->assertSame('ascending', $l->ariaSort('name'));
        $this->assertSame('none', $l->ariaSort('joined'));
        $this->expectException(\InvalidArgumentException::class);
        $l->sortUrl('password');
    }

    public function test_dates_must_be_real(): void
    {
        $this->assertSame('2026-12-04', L::date('2026-12-04'));
        foreach (['2026-02-30', '2026-13-01', '04/12/2026', '2026-12-04 00:00', '', 'x'] as $bad) { $this->assertSame('', L::date($bad), $bad); }
    }

    // ── All Users ────────────────────────────────────────────────────────

    private static function users(array $q): L
    {
        return new L($q, U::SORTABLE, 'joined', 'desc', U::FILTERS);
    }

    public function test_every_users_column_sorts_by_its_own_expression(): void
    {
        foreach (array_keys(U::SORTABLE) as $k) {
            $this->assertStringStartsWith(U::SORTABLE[$k] . ' ', self::users(['sort' => $k])->orderBy('u.id'), $k);
        }
        $this->assertSame(['name', 'email', 'roles', 'status', 'last_login', 'joined'], array_keys(U::SORTABLE));
        $this->assertSame('u.created_at DESC, u.id DESC', self::users([])->orderBy('u.id'), 'newest first, as before');
    }

    public function test_the_filters_build_bound_sql_and_ignore_what_they_cannot_read(): void
    {
        $now = strtotime('2026-12-04 12:00:00');
        [$sql, $b] = U::filterSql(self::users(['q' => '50%_off', 'role' => '4', 'status' => 'unverified', 'joined_from' => '2026-11-01', 'joined_to' => '2026-11-30', 'login' => '7']), $now);
        $this->assertSame(' AND (u.email LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ?)'
            . ' AND EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id = u.id AND ur.role_id = ?)'
            . ' AND u.email_verified_at IS NULL AND u.created_at >= ? AND u.created_at <= ? AND u.last_login_at >= ?', $sql);
        $this->assertSame(['%50\\%\\_off%', '%50\\%\\_off%', '%50\\%\\_off%', 4, '2026-11-01 00:00:00', '2026-11-30 23:59:59', '2026-11-27 12:00:00'], $b);

        [$sql, $b] = U::filterSql(self::users(['role' => '1 OR 1=1', 'status' => 'everyone', 'joined_from' => '2026-02-30', 'login' => '9999']), $now);
        $this->assertSame('', $sql, 'nothing it cannot read');
        $this->assertSame([], $b);

        $this->assertSame([' AND u.is_active = 1', []], U::filterSql(self::users(['status' => 'active'])));
        $this->assertSame([' AND u.is_active = 0', []], U::filterSql(self::users(['status' => 'disabled'])));
        $this->assertSame([' AND u.last_login_at IS NULL', []], U::filterSql(self::users(['login' => 'never'])));
        $this->assertSame([' AND (u.last_login_at IS NULL OR u.last_login_at < ?)', ['2026-09-05 12:00:00']], U::filterSql(self::users(['login' => 'over90']), $now));
        $this->assertSame([' AND u.last_login_at >= ?', ['2026-11-04 12:00:00']], U::filterSql(self::users(['login' => '30']), $now));
        $this->assertSame(['', []], U::filterSql(self::users(['role' => '0'])));
    }

    public function test_the_page_uses_it_and_paging_keeps_the_address(): void
    {
        $c = str_replace("\r\n", "\n", (string) file_get_contents(BASE_PATH . '/app/Controllers/UserController.php'));
        // Request::query() takes ONE key — calling it with none was a fatal error (found in the local check, Dec 2026).
        $this->assertStringContainsString("foreach (array_merge(['sort', 'dir'], self::FILTERS) as \$k) { \$q[\$k] = \$request->query(\$k); }", $c);
        $this->assertStringContainsString("\$lq = new \\Core\\Http\\ListQuery(\$q, self::SORTABLE, 'joined', 'desc', self::FILTERS);", $c);
        $this->assertStringNotContainsString('$request->query()', $c);
        $this->assertStringContainsString('ORDER BY " . $lq->orderBy(\'u.id\'), $b, $page, 25);', $c, 'still 25 a page');
        $this->assertStringNotContainsString('ORDER BY u.created_at DESC"', $c);
        $v = (string) file_get_contents(BASE_PATH . '/app/Views/admin/users/index.php');
        foreach (['name', 'roles', 'status', 'last_login', 'joined'] as $k) { $this->assertStringContainsString("\$__th('$k',", $v, $k); }
        foreach (['name="q"', 'name="role"', 'name="status"', 'name="joined_from"', 'name="joined_to"', 'name="login"'] as $f) { $this->assertStringContainsString($f, $v); }
        $p = (string) file_get_contents(BASE_PATH . '/app/Views/layout/pagination.php');
        $this->assertStringNotContainsString('href="?page=', $p, 'a page link that drops the rest of the address');
        $this->assertStringContainsString("\$k !== 'page' && is_scalar(\$v)", $p);
        $this->assertStringContainsString("e('?' . http_build_query(\$__pq + ['page' => \$p]))", $p, 'escaped');
    }
}
