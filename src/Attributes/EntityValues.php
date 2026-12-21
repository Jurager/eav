<?php

declare(strict_types=1);

namespace Jurager\Eav\Attributes;

use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Jurager\Eav\Attributes\Persistence\ValueWriter;
use Jurager\Eav\Contracts\Attributable;
use Jurager\Eav\Eav;
use Jurager\Eav\Enums\HeldBy;
use Jurager\Eav\Fields\Field;
use Jurager\Eav\Fields\FieldFactory;
use Jurager\Eav\Models\Attribute;
use Jurager\Eav\Relations\FieldValues;

/**
 * Resolve an entity's stored and inherited attribute values.
 */
class EntityValues
{
    /**
     * Relations a listed value row is rendered with.
     */
    private const array LISTED_WITH = [
        'attribute.type', 'attribute.group.translations', 'attribute.translations', 'attribute.enums.translations', 'translations',
    ];

    /** @var array<int|string, list<Model>|null> Rows read ahead of the fields that need them, by attribute ID; null once taken or stale. */
    private array $prefetched = [];

    /** Writes made when the rows were read ahead. */
    private int $prefetchedAt = 0;

    public function __construct(
        private readonly Attributable $entity,
        private readonly FieldFactory $fields,
    ) {}

    /**
     * Rows of the given attributes.
     *
     * @param  Collection<int, Attribute>  $attributes
     * @return Collection<int, Model>
     */
    public function of(Collection $attributes): Collection
    {
        if ($attributes->isEmpty()) {
            return new EloquentCollection;
        }

        $attributeIds = $attributes->pluck('id')->all();

        if (($loaded = $this->loaded($attributeIds)) !== null) {
            return $loaded->values();
        }

        $translated = $attributes->contains('localizable', true);

        if (($prefetched = $this->prefetched($attributeIds, $translated)) !== null) {
            return $prefetched;
        }

        return $this->query()
            ->whereIn('attribute_id', $attributeIds)
            ->when($translated, FieldValues::withTranslations(...))
            ->get();
    }

    /**
     * Get which of the given attributes were never read ahead for this entity.
     *
     * @param  list<int|string>  $attributeIds
     * @return list<int|string>
     */
    public function unread(array $attributeIds): array
    {
        return array_values(array_filter($attributeIds, fn (int|string $id): bool => ! array_key_exists($id, $this->prefetched)));
    }

    /**
     * Keep rows read together with those of other entities until a field asks for them.
     *
     * @param  list<int|string>  $attributeIds
     * @param  Collection<int, Model>  $own
     * @param  Collection<int, Model>|null  $inherited  Rows of the parent; null for an entity that is not a variant.
     */
    public function prefetch(array $attributeIds, Collection $own, ?Collection $inherited): void
    {
        $rows = ($inherited === null ? $own : $this->inherit($own, $inherited))->groupBy('attribute_id');
        $this->dropStaleRows();

        foreach ($attributeIds as $id) {
            $this->prefetched[$id] = $rows->get($id)?->all() ?? [];
        }
    }

    /**
     * Get stored rows with their resolved field values.
     *
     * @param  list<string>|null  $codes
     * @param  (Closure(Builder): mixed)|null  $constraint
     */
    public function list(?array $codes = null, ?int $perPage = null, ?Closure $constraint = null): Collection|LengthAwarePaginator
    {
        // No codes asked for, no rows — the same whether the relation is loaded or not.
        if ($codes === []) {
            return $perPage === null ? new EloquentCollection : new Paginator([], 0, $perPage);
        }

        $fields = [];
        $field = function (Attribute $attribute) use (&$fields): Field {
            return $fields[spl_object_id($attribute)] ??= $this->fields->make($attribute)->forEntity($this->entity);
        };

        $resolve = static function (Model $row) use ($field): Model {
            $row->setAttribute('value', $field($row->attribute)->read($row));

            return $row;
        };

        if ($perPage === null && $constraint === null && ($loaded = $this->loaded()) !== null) {
            $rows = $codes === null ? $loaded : $this->withAttributes($loaded)->filter(
                static fn (Model $row): bool => in_array($row->attribute?->code, $codes, true),
            );

            $this->loadMissingRowRelations($rows);
            $this->loadOwnerRelations($rows, $field);

            return $rows->map($resolve)->values();
        }

        $query = $this->query();

        if ($constraint !== null) {
            $constraint($query);
        }

        $query
            ->when(
                $codes,
                fn (Builder $query) => $query->whereHas('attribute', fn (Builder $attribute) => $attribute->whereIn('code', $codes)),
                fn (Builder $query) => $query->whereHas('attribute'),
            )
            ->with(self::LISTED_WITH);

        if ($perPage === null) {
            $rows = $query->get();
            $this->loadOwnerRelations($rows, $field);

            return $rows->map($resolve);
        }

        $page = $query->paginate($perPage);
        $this->loadOwnerRelations($page->getCollection(), $field);

        return $page->through($resolve);
    }

    /**
     * Get loaded values, preferring variant values over inherited ones.
     *
     * @param  list<int|string>|null  $attributeIds
     *
     * @return Collection<int, Model>|null
     */
    public function loaded(?array $attributeIds = null): ?Collection
    {
        if (! $this->entity instanceof Model || ! $this->entity->relationLoaded('attribute_values')) {
            return null;
        }

        $own = $this->entity->getRelation('attribute_values');

        if ($attributeIds !== null) {
            $own = $own->whereIn('attribute_id', $attributeIds);
        }
        $parent = $this->entity->attributeParent();

        if (! $parent instanceof Model) {
            return $own;
        }

        if (! $parent->relationLoaded('attribute_values') && ! $this->autoloads($parent, 'attribute_values')) {
            return null;
        }

        $inherited = $parent->getRelation('attribute_values');

        return $this->inherit($own, $attributeIds === null ? $inherited : $inherited->whereIn('attribute_id', $attributeIds));
    }

    /**
     * Take rows read ahead, reading them for every entity loaded together with this one first.
     *
     * Each entity gets an attribute this way once: a field that asks again needs what is stored now.
     *
     * @param  list<int|string>  $attributeIds
     * @param  bool  $translated  Whether any of the attributes keeps its values in translations.
     * @return Collection<int, Model>|null
     */
    private function prefetched(array $attributeIds, bool $translated): ?Collection
    {
        $this->dropStaleRows();
        $unread = $this->unread($attributeIds);

        if ($unread !== []) {
            FieldValues::$requested = $unread;
            FieldValues::$translated = $translated;
            $this->autoloads($this->entity, FieldValues::NAME);
        }

        $rows = [];

        foreach ($attributeIds as $id) {
            if (! isset($this->prefetched[$id])) {
                return null;
            }

            array_push($rows, ...$this->prefetched[$id]);
        }

        $this->prefetched = array_replace($this->prefetched, array_fill_keys($attributeIds, null));

        return new EloquentCollection($rows);
    }

    private function dropStaleRows(): void
    {
        if ($this->prefetchedAt !== ValueWriter::$writes) {
            $this->prefetched = array_fill_keys(array_keys($this->prefetched), null);
            $this->prefetchedAt = ValueWriter::$writes;
        }
    }

    /**
     * Let Laravel load a relation for the entity and every one loaded together with it, if autoloading is on.
     */
    private function autoloads(Attributable $entity, string $relation): bool
    {
        return method_exists($entity, 'autoloadAttributeRelation') && $entity->autoloadAttributeRelation($relation);
    }

    /**
     * Combine the rows a variant holds itself with those it takes from its parent.
     *
     * @param  Collection<int, Model>  $own
     * @param  Collection<int, Model>  $inherited
     * @return Collection<int, Model>
     */
    private function inherit(Collection $own, Collection $inherited): Collection
    {
        $filled = $this->withAttributes($own)->filter(
            static fn (Model $value): bool => $value->hasValue() && $value->attribute?->isHeldBy(HeldBy::Variant),
        );
        $overridden = $filled->pluck('attribute_id')->all();

        return $filled->concat($this->withAttributes($inherited)->filter(
            static fn (Model $value): bool => (bool) $value->attribute?->inherit_from_parent
                && ! in_array($value->attribute_id, $overridden, true),
        ));
    }

    /**
     * Query of the rows the entity reads.
     */
    public function query(): Builder
    {
        return Eav::$entityAttributeModel::query()->forEntity($this->entity);
    }

    /**
     * Load the attributes of the rows, with autoloading for the rows of every entity loaded together.
     *
     * @param  Collection<int, Model>  $rows
     * @return Collection<int, Model>
     */
    private function withAttributes(Collection $rows): Collection
    {
        $missing = $rows->first(static fn (Model $row): bool => ! $row->relationLoaded('attribute'));

        if ($missing?->hasRelationAutoloadCallback()) {
            $missing->attribute;
        }

        return $rows->loadMissing('attribute');
    }

    /**
     * Load the definition and translations of rows that miss them, in one pass for all.
     */
    private function loadMissingRowRelations(Collection $rows): void
    {
        $incomplete = $rows->filter(static fn (Model $row): bool => ! $row->relationLoaded('attribute')
            || ! $row->relationLoaded('translations')
            || ($row->getRelation('attribute') !== null && ! $row->getRelation('attribute')->relationLoaded('type')));

        // Reading a relation loads it for the rows of every entity loaded together, loadMissing() for these rows alone.
        foreach ($incomplete as $row) {
            if ($row->hasRelationAutoloadCallback()) {
                $row->attribute?->type;
            }
        }

        if ($incomplete->isEmpty()) {
            return;
        }

        $rows->loadMissing('attribute.type');

        foreach ($incomplete as $row) {
            if ($row->attribute?->localizable === false) {
                $row->setRelation('translations', new EloquentCollection);
            } elseif ($row->hasRelationAutoloadCallback()) {
                $row->translations;
            }
        }

        $rows->loadMissing('translations');
    }

    /**
     * Set each row's owning entity and load the relations needed by its field.
     *
     * @param  Closure(Attribute): Field  $field
     */
    private function loadOwnerRelations(Collection $rows, Closure $field): void
    {
        $parent = $this->entity->attributeParent();
        $parentKey = $parent !== null ? (string) $parent->getKey() : null;
        $owners = [];
        $relations = [];

        foreach ($rows as $row) {
            $owner = $parentKey !== null && (string) $row->entity_id === $parentKey ? $parent : $this->entity;
            $row->setRelation('entity', $owner);

            if ($owner instanceof Model && $owner->hasRelationAutoloadCallback()) {
                continue;
            }

            $owners[spl_object_id($owner)] = $owner;
            $relations[spl_object_id($row->attribute)] ??= $field($row->attribute)->eagerLoads();
        }

        $relations = array_values(array_unique(array_merge(...array_values($relations))));

        if ($relations !== []) {
            (new EloquentCollection(array_values($owners)))->loadMissing($relations);
        }
    }
}
