<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;

/** Category answering the `tree` filter for itself alone: its ID stands for both bounds of the node. */
class HierarchyCategory extends Category
{
    public function getLftName(): string
    {
        return 'id';
    }

    public function getRgtName(): string
    {
        return 'id';
    }

    public function newNestedSetQuery(): Builder
    {
        return $this->newQuery();
    }
}
