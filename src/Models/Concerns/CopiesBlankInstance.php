<?php

declare(strict_types=1);

namespace Jurager\Eav\Models\Concerns;

/**
 * Build the rows of a query as copies of one blank model: these models are read by the thousand.
 */
trait CopiesBlankInstance
{
    private ?self $blank = null;

    private ?bool $announcesRows = null;

    /**
     * Create a new model instance that is existing.
     */
    public function newFromBuilder($attributes = [], $connection = null)
    {
        $model = clone ($this->blank ??= $this->newInstance([], true));

        $model->setRawAttributes((array) $attributes, true);

        if ($connection !== null) {
            $model->setConnection($connection);
        }

        if ($this->announcesRows ??= $this->hasRetrievedListeners()) {
            $model->fireModelEvent('retrieved', false);
        }

        return $model;
    }

    private function hasRetrievedListeners(): bool
    {
        return isset($this->dispatchesEvents['retrieved'])
            || (bool) static::getEventDispatcher()?->hasListeners('eloquent.retrieved: '.static::class);
    }
}
