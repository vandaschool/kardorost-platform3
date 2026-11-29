<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

class PublicContentDirectory
{
    /** Count and paginate only valid public snapshots, without collecting the whole catalogue. */
    public function paginate(Builder $query, int $page, string $path, array $parameters = [], string $title = ''): LengthAwarePaginator
    {
        $items = [];
        $count = 0;
        foreach ($query->with('currentPublication')->orderBy('id')->lazy(200) as $row) {
            $definition = app(ContentPublishing::class)->publicDefinition($row);
            if ($definition === null || ($title !== '' && ! str_contains($definition['title'], $title))) {
                continue;
            }
            if ($count >= ($page - 1) * 12 && count($items) < 12) {
                $items[] = $row;
            }
            $count++;
        }

        return new LengthAwarePaginator($items, $count, 12, $page, ['path' => $path, 'query' => $parameters]);
    }
}
