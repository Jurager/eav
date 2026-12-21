<?php

declare(strict_types=1);

namespace Jurager\Eav\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use Jurager\Eav\Registries\SchemaCache;

class AttributeScope extends Pivot
{
    protected static function booted(): void
    {
        static::saved(static fn () => app(SchemaCache::class)->refresh());
        static::deleted(static fn () => app(SchemaCache::class)->refresh());
    }
}
