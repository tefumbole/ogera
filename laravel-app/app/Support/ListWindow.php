<?php

namespace App\Support;

/**
 * Default date window for the sale and booking lists.
 *
 * The screens used to open on the last 12 months. When the saved rows are
 * all older than that, the list looks empty even though the records are there.
 */
class ListWindow
{
    public static function start($modelClass, $requested = null)
    {
        if ($requested) {
            return $requested;
        }

        $starting = date('Y-m-d', strtotime('-1 year'));
        $oldest = $modelClass::query()->min('created_at');
        if (! $oldest) {
            return $starting;
        }

        $oldestDay = substr((string) $oldest, 0, 10);
        if ($oldestDay !== '' && $oldestDay < $starting) {
            return $oldestDay;
        }

        return $starting;
    }
}
