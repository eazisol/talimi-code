<?php

namespace App\Support;

use Illuminate\Contracts\Database\Eloquent\Builder as EloquentContract;
use Illuminate\Contracts\Database\Query\Builder as QueryContract;
use Illuminate\Http\Request;

/**
 * Backward-compatible safety cap for student list endpoints (AUD-P2-003).
 *
 * Without parameters a list returns up to `app.list_max_items` rows (default 2000, env
 * API_LIST_MAX_ITEMS), far above what a normal account holds, so existing clients see no
 * change. Clients may opt into paging with ?limit=N (clamped to the cap) and ?offset=M.
 */
class ListCap
{
    public static function max(): int
    {
        return max(1, (int) config('app.list_max_items', 2000));
    }

    /**
     * @template T of EloquentContract|QueryContract
     *
     * @param  T  $query
     * @return T
     */
    public static function apply($query, Request $request)
    {
        $cap = self::max();
        $limit = $request->query('limit');
        $limit = is_numeric($limit) ? min($cap, max(1, (int) $limit)) : $cap;
        $offset = max(0, (int) $request->query('offset', 0));

        $query->limit($limit);
        if ($offset > 0) {
            $query->offset($offset);
        }

        return $query;
    }
}
