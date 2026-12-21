<?php

declare(strict_types=1);

namespace Jurager\Eav\Concerns;

use Illuminate\Database\Eloquent\Collection;
use Jurager\Eav\Attributes\EntityValues;
use Jurager\Eav\Contracts\Attributable;
use Jurager\Eav\Fields\Field;
use Jurager\Eav\Registries\LocaleRegistry;
use Jurager\Eav\Search\Builder;
use Jurager\Eav\Search\Index\Document;
use Jurager\Eav\Search\Index\Index;
use Jurager\Eav\Search\Index\IndexFactory;
use Jurager\Eav\Search\SearchManager;
use Laravel\Scout\Engines\Engine;
use Laravel\Scout\Searchable;

/**
 * Index and search the entity with Scout: the fields it declares in `searchIndex()` and its indexed attributes.
 *
 * @mixin Searchable
 */
trait HasSearchableAttributes
{
    use Searchable;

    /**
     * The builder `search()` returns: Scout's own, taught the entity's index definition.
     *
     * @var class-string<Builder>
     */
    public static string $scoutBuilder = Builder::class;

    /**
     * Whether the save in progress writes attribute values, which reindexes the entity by itself.
     */
    private bool $savesAttributeValues = false;

    public static function bootHasSearchableAttributes(): void
    {
        static::saving(static function (self $model): void {
            // Only a value being written is sure to raise the change that reindexes; clearing one may find nothing to drop.
            $model->savesAttributeValues = array_any(
                $model->attributeManager?->getDirty() ?? [],
                static fn (Field $field): bool => $field->isFilled(),
            );
        });
    }

    /**
     * Declare the model's own index fields; indexed attributes are added on top.
     */
    public function searchIndex(Index $index): void {}

    /**
     * Index and search with the engine Scout is configured with, in its extended form where there is one.
     *
     * @return Engine
     */
    public function searchableUsing()
    {
        return app(SearchManager::class)->engine();
    }

    /**
     * An indexed field as the last search returned it, with the matched words highlighted where the search
     * asked for highlighting; the plain value otherwise.
     */
    public function highlighted(string $name, ?string $locale = null): mixed
    {
        $field = app(IndexFactory::class)->for($this)->find($name);
        $path = $field?->pathFor($locale ?? app(LocaleRegistry::class)->code(app(LocaleRegistry::class)->current())) ?? $name;

        return data_get($this->scoutMetadata()['_formatted'] ?? [], $path) ?? data_get($this->toSearchableArray(), $path);
    }

    public function toSearchableArray(): array
    {
        return app(Document::class)->build($this);
    }

    /**
     * Skip reindexing a save that cannot have changed the document, or that is reindexed anyway.
     */
    public function searchIndexShouldBeUpdated(): bool
    {
        // The values written with this save queue the reindex once they are committed: not twice.
        if ($this->savesAttributeValues) {
            return false;
        }

        if ($this->wasRecentlyCreated) {
            return true;
        }

        $columns = app(IndexFactory::class)->for($this)->watched();

        return $columns !== [] && $this->wasChanged($columns);
    }

    /**
     * Load everything the index document is built from, for the whole batch at once.
     *
     * @param  Collection<int, static>  $models
     * @return Collection<int, static>
     */
    public function makeSearchableUsing(Collection $models): Collection
    {
        $index = app(IndexFactory::class)->for($this);
        $relations = $index->relations();

        if (($parent = $this->attributeParentRelationName()) !== null) {
            $scope = $this->attributeScopeRelationName();
            $relations[] = $scope === null ? $parent : "{$parent}.{$scope}";
        }

        $models->load($relations);

        if ($this instanceof Attributable && $models->isNotEmpty() && $index->attributes->isNotEmpty()) {
            EntityValues::readAhead($models->values()->all(), $index->attributes->keys()->all(), true);
        }

        return $models;
    }
}
