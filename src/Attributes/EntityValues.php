<?php

declare(strict_types=1);

namespace Jurager\Eav\Attributes;

use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Jurager\Eav\Contracts\Attributable;
use Jurager\Eav\Eav;
use Jurager\Eav\Enums\HeldBy;
use Jurager\Eav\Fields\Field;
use Jurager\Eav\Fields\FieldFactory;
use Jurager\Eav\Models\Attribute;
use Jurager\Eav\Models\EntityAttribute;
use Jurager\Eav\Models\Scopes\ActiveLocaleScope;
use Jurager\Eav\Relations\FieldValues;

/**
 * Read the attribute values an entity stores and, for a variant, the ones it takes from its parent.
 */
class EntityValues
{
    /** @var array<int|string, list<EntityAttribute>|null> Rows read ahead of the fields that need them, by attribute ID; null once taken or stale. */
    private array $ahead = [];

    /** Writes made when the rows were read ahead. */
    private int $aheadOf = 0;

    public function __construct(
        private readonly Attributable $entity,
        private readonly FieldFactory $fields,
    ) {}

    /**
     * Get the rows of the given attributes for their fields, with translations in every language.
     *
     * @param  Collection<int, Attribute>  $attributes
     * @return Collection<int, EntityAttribute>
     */
    public function of(Collection $attributes): Collection
    {
        return $this->loaded($attributes->map(static fn (Attribute $attribute) => $attribute->getKey())->all()) ?? $this->take($attributes);
    }

    /**
     * Get stored rows with their resolved field values.
     *
     * @param  list<string>|null  $codes
     * @param  (Closure(Builder): mixed)|null  $constraint
     * @return Collection<int, EntityAttribute>|LengthAwarePaginator<int, EntityAttribute>
     */
    public function list(?array $codes = null, ?int $perPage = null, ?Closure $constraint = null): Collection|LengthAwarePaginator
    {
        if ($perPage === null && $constraint === null) {
            $rows = self::load($this->loaded() ?? self::read([$this->entity])[0], 'attribute')->filter(
                static fn (EntityAttribute $row): bool => $row->attribute !== null && ($codes === null || in_array($row->attribute->code, $codes, true)),
            );

            return $this->resolve($rows->values());
        }

        $query = Eav::$entityAttributeModel::query()
            ->forEntity($this->entity)
            ->whereHas('attribute', static fn (Builder $attribute) => $attribute->when($codes !== null, static fn (Builder $query) => $query->whereIn('code', $codes)));

        if ($constraint !== null) {
            $constraint($query);
        }

        if ($perPage === null) {
            return $this->resolve($query->get());
        }

        $page = $query->paginate($perPage);

        return $page->setCollection($this->resolve($page->getCollection()));
    }

    /**
     * Read the rows of the given attributes for entities of one type with one query, for each entity to take later.
     *
     * @param  list<Attributable>  $entities
     * @param  list<int|string>  $attributeIds
     * @param  bool  $translated  Whether any of the attributes keeps its values in translations.
     */
    public static function readAhead(array $entities, array $attributeIds, bool $translated): void
    {
        foreach (self::read($entities, $attributeIds, $translated) as $index => $rows) {
            $values = $entities[$index]->eav()->stored();
            $values->dropStale();
            $values->keep($attributeIds, $rows);
        }
    }

    /**
     * Keep rows read for the given attributes until they are taken.
     *
     * @param  list<int|string>  $attributeIds
     * @param  iterable<EntityAttribute>  $rows
     */
    private function keep(array $attributeIds, iterable $rows): void
    {
        $this->ahead = array_replace($this->ahead, array_fill_keys($attributeIds, []));

        foreach ($rows as $row) {
            $this->ahead[$row->attribute_id][] = $row;
        }
    }

    /**
     * Determine if any of the given attributes was never read ahead for the entity.
     *
     * @param  list<int|string>  $attributeIds
     */
    public function misses(array $attributeIds): bool
    {
        return array_diff_key(array_flip($attributeIds), $this->ahead) !== [];
    }

    /**
     * Take rows read ahead, reading them first for every entity loaded together with this one.
     *
     * Each entity gets an attribute this way once: whoever asks again needs what is stored now. Unlike a loaded
     * relation, which may hold the active locale only, the rows come with translations in every language.
     *
     * @param  Collection<int, Attribute>  $attributes
     * @return Collection<int, EntityAttribute>
     */
    public function take(Collection $attributes): Collection
    {
        $attributeIds = $attributes->map(static fn (Attribute $attribute) => $attribute->getKey())->values()->all();
        $translated = $attributes->contains(static fn (Attribute $attribute): bool => $attribute->localizable);

        $this->dropStale();

        // Rows read ahead for the entity go to the reader of its own manager.
        if ($this->misses($attributeIds) && $this->entity->eav()->stored() === $this) {
            FieldValues::autoload($this->entity, array_keys(array_diff_key(array_flip($attributeIds), $this->ahead)), $translated);
        }

        $absent = array_values(array_filter($attributeIds, fn (int|string $id): bool => ! isset($this->ahead[$id])));

        if ($absent !== []) {
            $this->keep($absent, self::read([$this->entity], $absent, $translated)[0]);
        }

        $rows = array_merge(...array_map(fn (int|string $id): array => $this->ahead[$id], $attributeIds));

        $this->ahead = array_replace($this->ahead, array_fill_keys($attributeIds, null));

        return new EloquentCollection($rows);
    }

    private function dropStale(): void
    {
        if ($this->aheadOf !== ValueWriter::$writes) {
            $this->ahead = array_fill_keys(array_keys($this->ahead), null);
            $this->aheadOf = ValueWriter::$writes;
        }
    }

    /**
     * Load a relation of the entity and every one loaded together with it, if autoloading is on.
     */
    public static function autoloads(Attributable $entity, string $relation): bool
    {
        return method_exists($entity, 'autoloadAttributeRelation') && $entity->autoloadAttributeRelation($relation);
    }

    /**
     * Get the rows of the loaded `attribute_values` relation, or null when it is not loaded.
     *
     * @param  list<int|string>|null  $attributeIds  Rows of these attributes alone; every row when null.
     * @return EloquentCollection<int, EntityAttribute>|null
     */
    private function loaded(?array $attributeIds = null): ?EloquentCollection
    {
        if (! $this->entity instanceof Model || ! $this->entity->relationLoaded('attribute_values')) {
            return null;
        }

        $only = static fn (EloquentCollection $rows): EloquentCollection => $attributeIds === null ? $rows : $rows->whereIn('attribute_id', $attributeIds);
        $own = $only($this->entity->getRelation('attribute_values'));
        $parent = $this->entity->attributeParent();

        if (! $parent instanceof Model) {
            return $own;
        }

        if (! $parent->relationLoaded('attribute_values') && ! self::autoloads($parent, 'attribute_values')) {
            return null;
        }

        return self::inherit($own, $only($parent->getRelation('attribute_values')));
    }

    /**
     * Read stored rows of entities of one type with one query.
     *
     * @param  list<Attributable>  $entities
     * @param  list<int|string>|null  $attributeIds  Every attribute when null.
     * @param  bool  $translated  Whether to read translations in every language.
     * @return list<EloquentCollection<int, EntityAttribute>> Rows of each entity, in the order of the entities.
     */
    private static function read(array $entities, ?array $attributeIds = null, bool $translated = false): array
    {
        $keys = $parents = [];

        foreach ($entities as $index => $entity) {
            $parents[$index] = $entity->attributeParent()?->getKey();
            $keys[$entity->getKey()] = true;
            $parents[$index] !== null && $keys[$parents[$index]] = true;
        }

        $rows = Eav::$entityAttributeModel::query()
            ->where('entity_type', $entities[0]->getEntityType())
            ->whereIn('entity_id', array_keys($keys))
            ->when($attributeIds !== null, static fn (Builder $query) => $query->whereIn('attribute_id', $attributeIds))
            ->when($translated, static fn (Builder $query) => $query->with(['translations' => static fn ($translations) => $translations->withoutGlobalScope(ActiveLocaleScope::class)]))
            ->orderBy('id')
            ->get()
            ->groupBy('entity_id');

        $none = new EloquentCollection;

        return array_map(static function (Attributable $entity, int|string|null $parent) use ($rows, $none): EloquentCollection {
            $own = $rows->get($entity->getKey(), $none);

            return $parent === null ? $own : self::inherit($own, $rows->get($parent, $none));
        }, $entities, $parents);
    }

    /**
     * Combine the rows a variant holds itself with those it takes from its parent.
     *
     * @param  EloquentCollection<int, EntityAttribute>  $own
     * @param  EloquentCollection<int, EntityAttribute>  $inherited
     * @return EloquentCollection<int, EntityAttribute>
     */
    private static function inherit(EloquentCollection $own, EloquentCollection $inherited): EloquentCollection
    {
        $filled = self::load($own, 'attribute')->filter(
            static fn (EntityAttribute $row): bool => $row->attribute?->isHeldBy(HeldBy::Variant) && $row->hasValue(),
        );

        $overridden = array_flip($filled->pluck('attribute_id')->all());

        return $filled->concat(self::load($inherited, 'attribute')->filter(
            static fn (EntityAttribute $row): bool => $row->attribute?->inherit_from_parent && ! isset($overridden[$row->attribute_id]),
        ));
    }

    /**
     * Give each row its owning entity, its translations and the value its field reads.
     *
     * @param  EloquentCollection<int, EntityAttribute>  $rows
     * @return EloquentCollection<int, EntityAttribute>
     */
    private function resolve(EloquentCollection $rows): EloquentCollection
    {
        /** @var array<int|string, Field> $fields */
        $fields = [];
        $parent = $this->entity->attributeParent();

        foreach ($rows as $row) {
            if (! $row->attribute->localizable && ! $row->relationLoaded('translations')) {
                $row->setRelation('translations', new EloquentCollection);
            }

            $row->setRelation('entity', $parent !== null && (string) $row->entity_id === (string) $parent->getKey() ? $parent : $this->entity);

            $fields[$row->attribute_id] ??= $this->fields->make($row->attribute)->forEntity($this->entity);
        }

        self::load($rows, 'translations');
        $this->loadOwners($fields, $parent);

        foreach ($rows as $row) {
            $row->setAttribute('value', $fields[$row->attribute_id]->read($row));
        }

        return $rows;
    }

    /**
     * Load a relation the rows miss, with autoloading for the rows of every entity loaded together.
     *
     * @param  EloquentCollection<int, EntityAttribute>  $rows
     * @return EloquentCollection<int, EntityAttribute>
     */
    private static function load(EloquentCollection $rows, string $relation): EloquentCollection
    {
        $row = $rows->first(static fn (EntityAttribute $row): bool => ! $row->relationLoaded($relation));

        if ($row === null) {
            return $rows;
        }

        if ($row->hasRelationAutoloadCallback()) {
            $row->{$relation};
        }

        return $rows->loadMissing($relation);
    }

    /**
     * Load what the fields need of the entity and its parent, unless Laravel loads it when it is read.
     *
     * @param  array<int|string, Field>  $fields
     */
    private function loadOwners(array $fields, ?Attributable $parent): void
    {
        $relations = array_values(array_unique(array_merge(...array_map(static fn (Field $field): array => $field->eagerLoads(), array_values($fields)))));

        if ($relations !== []) {
            EloquentCollection::make([$this->entity, $parent])
                ->filter(static fn (?Attributable $owner): bool => $owner instanceof Model && ! $owner->hasRelationAutoloadCallback())
                ->loadMissing($relations);
        }
    }
}
