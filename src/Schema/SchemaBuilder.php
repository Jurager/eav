<?php

declare(strict_types=1);

namespace Jurager\Eav\Schema;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Fluent;
use Jurager\Eav\Exceptions\FluentBuilderException;
use Jurager\Eav\Registries\LocaleRegistry;
use Jurager\Eav\Schema\Repositories\Repository;
use Jurager\Eav\Translation\Concerns\QueuesLabels;

/**
 * Fluent builder for a single record of the schema.
 *
 * @template TModel of Model
 */
abstract class SchemaBuilder extends Fluent
{
    use QueuesLabels;

    /**
     * @param  Repository<TModel>  $schema
     * @param  TModel|null  $existing  The record to change; null builds a new one.
     * @param  array<string, mixed>  $identity  What a new record is created with, whatever is queued.
     */
    public function __construct(
        protected readonly Repository $schema,
        protected readonly LocaleRegistry $locales,
        private readonly ?Model $existing,
        private readonly array $identity,
    ) {
        parent::__construct();
    }

    /**
     * Export the queued record as a data array, without persisting it.
     */
    public function build(): array
    {
        if ($this->existing !== null) {
            throw FluentBuilderException::cannotCreateFromExisting();
        }

        return [...$this->identity, ...$this->queued()];
    }

    /**
     * Persist a new record. Requires the builder to have been constructed with a code.
     *
     * @return TModel
     */
    public function create(): Model
    {
        return $this->schema->create($this->build())->refresh();
    }

    /**
     * Apply the queued changes to an existing record.
     *
     * @return TModel
     */
    public function update(): Model
    {
        return $this->schema->update($this->existing(), $this->queued())->refresh();
    }

    /**
     * Delete the record.
     */
    public function delete(): void
    {
        $this->schema->delete($this->existing());
    }

    /**
     * Move the record to a zero-based position, renumbering its siblings.
     *
     * @return TModel
     */
    public function moveTo(int $position): Model
    {
        return $this->schema->sort($this->existing(), $position);
    }

    /**
     * Get the record the builder was constructed with, or fail.
     *
     * @return TModel
     */
    protected function existing(): Model
    {
        return $this->existing ?? throw FluentBuilderException::cannotUpdateWithoutExisting();
    }

    private function queued(): array
    {
        return ['translations' => $this->translations, ...$this->toArray()];
    }
}
