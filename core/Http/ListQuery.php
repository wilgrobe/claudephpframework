<?php
namespace Core\Http;

/**
 * Sorting and filtering for an admin list, read from the query string — one place, so every list does it the same
 * way and none of them puts a request value into SQL.
 *
 *   $lq = new ListQuery($request->query(), [
 *       'name'   => 'u.last_name',          // sort key => the SQL expression it orders by
 *       'joined' => 'u.created_at',
 *   ], 'joined', 'desc', ['q', 'role', 'status']);   // default sort, default direction, the filter keys to keep
 *   $sql .= ' ORDER BY ' . $lq->orderBy('u.id');
 *   <a href="<?= e($lq->sortUrl('name')) ?>">Name<?= $lq->arrow('name') ?></a>
 *
 * ⚠ ONLY THE SORT KEYS GIVEN HERE EVER REACH ORDER BY, and only by the expression the caller wrote. A sort key or a
 *   direction from the request is matched against the list; anything else falls back to the default. Filter VALUES
 *   are returned as strings for the caller to bind — this class never builds a WHERE clause.
 * Links keep the sort, the direction and the listed filters, so paging never loses them; a change of sort or filter
 * goes back to page 1.
 */
final class ListQuery
{
    private string $sort;
    private string $dir;
    /** @var array<string,string> */
    private array $filters = [];

    /**
     * @param array<string,mixed>  $query        the request's query string
     * @param array<string,string> $sortable     sort key => SQL expression (written by the caller, never from input)
     * @param list<string>         $filterKeys   the query keys that are filters, kept in every link
     */
    public function __construct(array $query, private readonly array $sortable, string $defaultSort, string $defaultDir = 'asc', private readonly array $filterKeys = [])
    {
        if (!isset($this->sortable[$defaultSort])) { throw new \InvalidArgumentException("Default sort '$defaultSort' is not sortable."); }
        $s = is_string($query['sort'] ?? null) ? $query['sort'] : '';
        $this->sort = isset($this->sortable[$s]) ? $s : $defaultSort;
        $d = is_string($query['dir'] ?? null) ? strtolower($query['dir']) : '';
        $this->dir = in_array($d, ['asc', 'desc'], true) ? $d : (strtolower($defaultDir) === 'desc' ? 'desc' : 'asc');
        foreach ($this->filterKeys as $k) {
            $v = $query[$k] ?? '';
            $v = is_scalar($v) ? trim((string) $v) : '';
            if ($v !== '') { $this->filters[$k] = mb_substr($v, 0, 200); }
        }
    }

    public function sort(): string { return $this->sort; }
    public function dir(): string { return $this->dir; }

    /** A filter's value ('' when not set). */
    public function filter(string $key): string { return $this->filters[$key] ?? ''; }

    /** @return array<string,string> the filters that are set */
    public function filters(): array { return $this->filters; }

    /** "expr ASC, tiebreak ASC" — the tiebreak keeps paging stable when many rows share a value. */
    public function orderBy(?string $tiebreak = null): string
    {
        $o = $this->sortable[$this->sort] . ' ' . strtoupper($this->dir);
        return $tiebreak !== null ? $o . ', ' . $tiebreak . ' ' . strtoupper($this->dir) : $o;
    }

    /** The current state as query parameters (no page). */
    public function params(): array
    {
        return ['sort' => $this->sort, 'dir' => $this->dir] + $this->filters;
    }

    /** "?…" for this list with some parameters changed (null removes one). */
    public function url(array $change = []): string
    {
        $p = array_merge($this->params(), $change);
        $p = array_filter($p, static fn ($v) => $v !== null && $v !== '');
        return '?' . http_build_query($p);
    }

    /** Clicking a heading: the same column flips direction; another column starts ascending. Always page 1. */
    public function sortUrl(string $key): string
    {
        if (!isset($this->sortable[$key])) { throw new \InvalidArgumentException("'$key' is not sortable."); }
        $dir = $key === $this->sort ? ($this->dir === 'asc' ? 'desc' : 'asc') : 'asc';
        return $this->url(['sort' => $key, 'dir' => $dir, 'page' => null]);
    }

    /** ' ▲' / ' ▼' beside the column the list is sorted by, '' beside the others. */
    public function arrow(string $key): string
    {
        return $key === $this->sort ? ($this->dir === 'asc' ? ' ▲' : ' ▼') : '';
    }

    /** For a heading's aria-sort: ascending / descending / none. */
    public function ariaSort(string $key): string
    {
        return $key === $this->sort ? ($this->dir === 'asc' ? 'ascending' : 'descending') : 'none';
    }

    /** A Y-m-d date that is real ('2026-02-30' is not), else ''. For "between" filters. */
    public static function date(string $v): string
    {
        $d = \DateTime::createFromFormat('!Y-m-d', $v);
        return $d && $d->format('Y-m-d') === $v ? $v : '';
    }
}
