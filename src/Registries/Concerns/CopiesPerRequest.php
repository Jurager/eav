<?php

declare(strict_types=1);

namespace Jurager\Eav\Registries\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * Keep bare models between requests and give each request copies of its own.
 *
 * A model in use carries labels in the language of its request and, with relationship autoloading, every model loaded with it.
 */
trait CopiesPerRequest
{
    /** @var array<int|string, Model|null> Copies given out in this request, by key. */
    private array $copies = [];

    /**
     * Strip a model of everything but its columns.
     *
     * @template TModel of Model
     *
     * @param  TModel|null  $model
     * @return TModel|null
     */
    private static function bare(?Model $model): ?Model
    {
        return $model?->newInstance([], true)->setRawAttributes($model->getAttributes(), true);
    }
}
