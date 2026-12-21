<?php

declare(strict_types=1);

namespace Jurager\Eav\Attributes;

use Closure;
use Illuminate\Container\Attributes\Config;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Jurager\Eav\Contracts\ShouldUseNestedSet;
use Jurager\Eav\Exceptions\CircularInheritanceException;
use Jurager\Eav\Registries\SchemaCache;

/**
 * Find the attributes assigned to scope entities, such as categories, and to the ancestors they inherit from.
 */
class ScopeResolver
{
    /**
     * Maximum number of entities whose ancestors are read with one query.
     */
    private const int BATCH_SIZE = 500;

    /** @var array<class-string, array<int|string, list<int|string>>> Keys of each entity and its ancestors, by entity key. */
    private array $lineages = [];

    /** @var array<class-string, array<int|string, array<int|string, int|string>>> Attributes assigned to each entity itself, by entity key. */
    private array $assigned = [];

    private int $revision = -1;

    /** @param  int  $maxDepth  Most parent levels walked before a chain is taken for circular. */
    public function __construct(
        private readonly SchemaCache $cache,
        #[Config('eav.max_inheritance_depth', 10)] private readonly int $maxDepth = 10,
    ) {}

    /**
     * Get the attributes available through any of the given entities, reading each of them once per request.
     *
     * @param  class-string<Model>  $model
     * @param  Collection<int, Model>  $entities
     * @param  Closure(): list<Model>  $alongside  Entities to read together with those not known yet.
     * @return list<int|string>
     *
     * @throws CircularInheritanceException
     */
    public function attributeIds(string $model, Collection $entities, Closure $alongside): array
    {
        $keys = $entities->map(static fn (Model $entity) => $entity->getKey())->all();

        $this->read($model, $keys, static fn (): array => [...$entities, ...$alongside()]);

        $available = [];

        foreach ($keys as $key) {
            foreach ($this->lineages[$model][$key] as $source) {
                $available += $this->assigned[$model][$source] ?? [];
            }
        }

        return array_values($available);
    }

    /**
     * Get the keys of the given entities and of the ancestors they inherit attributes from, reading each of them once per request.
     *
     * @param  class-string<Model>  $model
     * @param  list<int|string>  $ids
     * @return list<int|string>
     *
     * @throws CircularInheritanceException
     */
    public function sources(string $model, array $ids): array
    {
        $this->read($model, $ids, static fn (): array => []);

        return array_values(array_unique(array_merge([], ...array_map(fn (int|string $id): array => $this->lineages[$model][$id], $ids))));
    }

    /**
     * Read the lineages and assigned attributes of the entities not known yet in this request.
     *
     * @param  list<int|string>  $keys
     * @param  Closure(): list<Model>  $alongside  Entities at hand, read too when any key is not known yet.
     */
    private function read(string $model, array $keys, Closure $alongside): void
    {
        if ($this->revision !== $this->cache->revision()) {
            $this->lineages = $this->assigned = [];
            $this->revision = $this->cache->revision();
        }

        $this->lineages[$model] ??= [];
        $this->assigned[$model] ??= [];
        $missing = array_diff_key(array_flip($keys), $this->lineages[$model]);

        if ($missing === []) {
            return;
        }

        $loaded = [];

        foreach ($alongside() as $entity) {
            isset($this->lineages[$model][$entity->getKey()]) || $loaded[$entity->getKey()] = $entity;
        }

        $keys = array_keys($missing + $loaded);
        [$lineages, $assigned] = $this->lineages($model, $this->entities($model, $keys, $loaded));

        // An entity gone from the database has no attributes.
        $this->lineages[$model] += $lineages + array_fill_keys($keys, []);
        $this->assigned[$model] += $assigned;
    }

    /**
     * Get entities by key with the columns inheritance is resolved with.
     *
     * @param  class-string<Model>  $model
     * @param  list<int|string>  $ids
     * @param  array<int|string, Model>  $loaded  Entities at hand by key, taken instead of a query when they carry those columns.
     * @return Collection<int|string, Model>
     */
    private function entities(string $model, array $ids, array $loaded = []): Collection
    {
        $columns = array_flip(self::columns($model));

        $loaded = array_filter($loaded, static fn (Model $entity): bool => $entity instanceof $model && array_diff_key($columns, $entity->getAttributes()) === []);
        $missing = array_diff($ids, array_keys($loaded));

        return collect($loaded)->union($missing === [] ? [] : $this->query($model)->whereKey($missing)->get()->getDictionary());
    }

    /**
     * Follow each entity to the ancestors it inherits from, nearest first.
     *
     * @param  class-string<Model>  $model
     * @param  Collection<int|string, Model>  $entities  Keyed by entity key.
     * @return array{0: array<int|string, list<int|string>>, 1: array<int|string, array<int|string, int|string>>} Lineages and assigned attributes, by entity key.
     *
     * @throws CircularInheritanceException
     */
    private function lineages(string $model, Collection $entities): array
    {
        $lineages = $attributes = [];

        foreach ($entities->chunk(self::BATCH_SIZE) as $chunk) {
            $inheriting = $chunk->filter(static fn (Model $entity): bool => $entity->shouldInheritAttributes() && self::hasBounds($entity));

            // The entities themselves are read along for their attributes.
            $own = $chunk->keys()->all();

            [$nodes, $assigned] = match (true) {
                $inheriting->isEmpty() => $this->nodes($model, $own),
                is_a($model, ShouldUseNestedSet::class, true) => $this->enclosing($model, $own, $inheriting),
                default => $this->parents($model, $own, $inheriting),
            };

            $attributes += $assigned;

            foreach ($chunk as $key => $entity) {
                $lineages[$key] = $inheriting->has($key) ? $this->walk($entity, $nodes) : [$key];
            }
        }

        return [$lineages, $attributes];
    }

    /**
     * Read every node of the nested set around at least one of the entities.
     *
     * @param  list<int|string>  $own
     * @param  Collection<int|string, Model&ShouldUseNestedSet>  $entities
     * @return array{0: array<int|string, Model>, 1: array<int|string, array<int|string, int|string>>}
     */
    private function enclosing(string $model, array $own, Collection $entities): array
    {
        return $this->nodes($model, $own, static function (Builder $any) use ($entities): void {
            foreach ($entities as $entity) {
                $any->orWhere(static fn (Builder $around) => $around
                    ->where($around->qualifyColumn($entity->getLftName()), '<', $entity->getAttribute($entity->getLftName()))
                    ->where($around->qualifyColumn($entity->getRgtName()), '>', $entity->getAttribute($entity->getRgtName())));
            }
        });
    }

    /**
     * Read the parents of the entities, then theirs, one query per level.
     *
     * @param  list<int|string>  $own
     * @param  Collection<int|string, Model>  $entities
     * @return array{0: array<int|string, Model>, 1: array<int|string, array<int|string, int|string>>}
     *
     * @throws CircularInheritanceException
     */
    private function parents(string $model, array $own, Collection $entities): array
    {
        $parentKey = (new $model)->inheritanceParentKey();
        $nodes = $assigned = [];
        $level = $entities;

        for ($depth = 0; ; $depth++) {
            $ids = $level->filter->shouldInheritAttributes()->pluck($parentKey)->filter()->unique()->diff(array_keys($nodes))->values()->all();

            if ($ids === [] && $depth > 0) {
                return [$nodes, $assigned];
            }

            if ($ids !== [] && $depth === $this->maxDepth) {
                throw CircularInheritanceException::maxDepthExceeded($model, $ids, $this->maxDepth);
            }

            [$read, $attributes] = $this->nodes($model, $depth === 0 ? $own : [], static fn (Builder $any) => $any->orWhereKey($ids));
            $nodes += $read;
            $assigned += $attributes;
            $level = new Collection($read);
        }
    }

    /**
     * Read nodes with the columns inheritance is resolved with and the attributes assigned to them.
     *
     * @param  list<int|string>  $own  Keys of nodes read in any case.
     * @param  (Closure(Builder): mixed)|null  $constraint  Adds the conditions of the other nodes, joined with or.
     * @return array{0: array<int|string, Model>, 1: array<int|string, array<int|string, int|string>>} Nodes and the attributes assigned to each, by key.
     */
    private function nodes(string $model, array $own, ?Closure $constraint = null): array
    {
        $query = $this->query($model);
        $relation = $query->getModel()->attributeScopeRelation();

        if ($relation === null && $constraint === null) {
            return [[], []];
        }

        if ($relation !== null) {
            $query->leftJoin($relation->getTable(), $relation->getQualifiedForeignPivotKeyName(), '=', $query->getModel()->getQualifiedKeyName())
                ->addSelect($relation->getQualifiedRelatedPivotKeyName().' as eav_scope_attribute');
        }

        $query->where(static function (Builder $any) use ($own, $constraint): void {
            $own === [] || $any->orWhereKey($own);
            $constraint === null || $constraint($any);
        });

        // Each assigned attribute makes a row of its own: models are made once per node.
        $nodes = $assigned = [];
        $keyName = $query->getModel()->getKeyName();

        foreach ($query->toBase()->get() as $row) {
            $row = (array) $row;
            $key = $row[$keyName];
            $attribute = $row['eav_scope_attribute'] ?? null;
            unset($row['eav_scope_attribute']);

            $nodes[$key] ??= $query->getModel()->newFromBuilder($row);
            $assigned[$key] ??= [];
            $attribute === null || $assigned[$key][$attribute] = $attribute;
        }

        return [$nodes, $assigned];
    }

    /**
     * Follow the parents until one is missing or inherits nothing itself.
     *
     * @param  array<int|string, Model>  $ancestors
     * @return list<int|string>
     *
     * @throws CircularInheritanceException
     */
    private function walk(Model $entity, array $ancestors): array
    {
        $lineage = [$entity->getKey()];

        for ($node = $entity; $node->shouldInheritAttributes(); $node = $parent) {
            $parent = $ancestors[$node->getAttribute($entity->inheritanceParentKey())] ?? null;

            if ($parent === null || ($entity instanceof ShouldUseNestedSet && ! self::encloses($parent, $entity))) {
                break;
            }

            if (in_array($parent->getKey(), $lineage, true)) {
                throw CircularInheritanceException::maxDepthExceeded($entity::class, [$parent->getKey()], $this->maxDepth);
            }

            $lineage[] = $parent->getKey();
        }

        return $lineage;
    }

    private static function encloses(Model&ShouldUseNestedSet $node, Model $entity): bool
    {
        return $node->getAttribute($node->getLftName()) < $entity->getAttribute($node->getLftName())
            && $node->getAttribute($node->getRgtName()) > $entity->getAttribute($node->getRgtName());
    }

    private static function hasBounds(Model $entity): bool
    {
        return ! $entity instanceof ShouldUseNestedSet
            || ($entity->getAttribute($entity->getLftName()) !== null && $entity->getAttribute($entity->getRgtName()) !== null);
    }

    private function query(string $model): Builder
    {
        $query = $model::query();

        return $query->select(array_map($query->qualifyColumn(...), self::columns($model)));
    }

    /** @return list<string> The columns inheritance is resolved with, bounds included for a nested set. */
    private static function columns(string $model): array
    {
        $instance = new $model;
        $bounds = $instance instanceof ShouldUseNestedSet ? [$instance->getLftName(), $instance->getRgtName()] : [];

        return array_values(array_unique([...$instance->getInheritanceColumns(), ...$bounds]));
    }
}
