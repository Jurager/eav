<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Fixtures;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Product placed in categories, whose variants belong to them through the parent. */
class HierarchyProduct extends FilterableProduct
{
    protected array $filterable = [
        'categories.id' => ['tree'],
        'parent.categories.id' => ['tree'],
    ];

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(HierarchyCategory::class, 'category_product', 'product_id', 'category_id');
    }
}
