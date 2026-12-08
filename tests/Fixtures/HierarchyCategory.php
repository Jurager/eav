<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;

/** Category answering the `tree` filter for itself alone. */
class HierarchyCategory extends Category
{
    public function scopeWhereDescendantOrSelf(Builder $query, int $id, string $boolean = 'and'): void
    {
        $query->where($this->getQualifiedKeyName(), '=', $id, $boolean);
    }
}
