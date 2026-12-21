<?php

declare(strict_types=1);

namespace Jurager\Eav\Schema\Repositories;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Jurager\Eav\Schema\SchemaSynchronizer;
use Jurager\Eav\Translation\TranslationRepository;

/**
 * Writes one kind of schema records together with their labels, and announces the changes.
 *
 * @template TModel of Model
 */
abstract class Repository
{
    /** @var class-string Event of a created record. */
    protected const string CREATED = '';

    /** @var class-string Event of an updated record. */
    protected const string UPDATED = '';

    /** @var class-string Event of a deleted record. */
    protected const string DELETED = '';

    public function __construct(
        protected TranslationRepository $translations,
        protected Dispatcher $events,
        protected SchemaSynchronizer $sync,
    ) {}

    /**
     * Start a query for the records.
     *
     * @return Builder<TModel>
     */
    abstract protected function query(): Builder;

    /**
     * Query of the records sorted together with the given one.
     *
     * @return Builder<TModel>
     */
    abstract protected function siblings(Model $model): Builder;

    /**
     * Find a record by ID.
     *
     * @return TModel
     */
    public function find(int $id): Model
    {
        return $this->query()->findOrFail($id);
    }

    /**
     * Create a record with its labels.
     *
     * @return TModel
     */
    public function create(array $data): Model
    {
        $model = $this->transaction(function () use ($data): Model {
            $model = $this->query()->create($data);
            $this->saveTranslations($model, $data);

            return $model;
        });

        $this->events->dispatch(new (static::CREATED)($model));

        return $model;
    }

    /**
     * Update a record, replacing its labels when some are given.
     *
     * @param  TModel  $model
     * @return TModel
     */
    public function update(Model $model, array $data): Model
    {
        $this->transaction(function () use ($model, $data): void {
            $model->update($data);
            $this->saveTranslations($model, $data);
        });

        $this->events->dispatch(new (static::UPDATED)($model->fresh()));

        return $model;
    }

    /**
     * Delete a record.
     *
     * @param  TModel  $model
     */
    public function delete(Model $model): void
    {
        $snapshot = clone $model;

        $model->delete();

        $this->events->dispatch(new (static::DELETED)($snapshot));
    }

    /**
     * Move a record to a zero-based position among its siblings.
     *
     * @param  TModel  $model
     * @return TModel
     */
    public function sort(Model $model, int $position): Model
    {
        $this->transaction(function () use ($model, $position): void {
            [$moved, $others] = $this->siblings($model)->orderBy('sort')->orderBy('id')->get()
                ->partition(static fn (Model $sibling): bool => $sibling->is($model));

            $others = $others->values();
            $others->splice(max(0, min($position, $others->count())), 0, $moved->all());

            foreach ($others as $index => $sibling) {
                $sibling->sort = $index;
                $sibling->saveQuietly();
            }
        });

        // Nothing but this event tells about the new order.
        $this->sync->clear();
        $this->events->dispatch(new (static::UPDATED)($model = $model->fresh()));

        return $model;
    }

    /**
     * Run a callback within a transaction on the connection the records are stored on.
     */
    protected function transaction(Closure $callback): mixed
    {
        return $this->query()->getConnection()->transaction($callback);
    }

    protected function saveTranslations(Model $model, array $data): void
    {
        if (($data['translations'] ?? []) !== []) {
            $this->translations->save($model, $data['translations']);
        }
    }
}
