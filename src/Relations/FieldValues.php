<?php

declare(strict_types=1);

namespace Jurager\Eav\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Jurager\Eav\Contracts\Attributable;
use Jurager\Eav\Eav;
use Jurager\Eav\Models\EntityAttribute;
use Jurager\Eav\Models\Scopes\ActiveLocaleScope;

/**
 * Let Laravel's relationship autoloading read field values of every entity loaded together, not one by one.
 *
 * The values go to the fields of the entities, the relation itself is never set on them.
 *
 * @extends Relation<EntityAttribute, Model, Collection<int, EntityAttribute>>
 */
class FieldValues extends Relation
{
    public const string NAME = 'eav_field_values';

    /** @var list<int|string> Attributes the next load reads: Laravel creates the relation itself, by name. */
    public static array $requested = [];

    /** Whether the values of any requested attribute are kept in translations. */
    public static bool $translated = true;

    /** @var list<int|string> */
    private readonly array $attributeIds;

    /** @var list<Model&Attributable> Entities of one type that were not given these attributes yet. */
    private array $entities = [];

    public function __construct(Model $entity)
    {
        $this->attributeIds = self::$requested;

        parent::__construct(Eav::$entityAttributeModel::query(), $entity);
    }

    public function addConstraints(): void {}

    /** @param  array<int, Model&Attributable>  $models */
    public function addEagerConstraints(array $models): void
    {
        $entityType = null;
        $keys = [];

        foreach ($models as $entity) {
            if ($entity->eav()->unread($this->attributeIds) === [] || $entity->getEntityType() !== ($entityType ??= $entity->getEntityType())) {
                continue;
            }

            $this->entities[] = $entity;
            $keys[$entity->getKey()] = true;

            if (($parent = $entity->attributeParent()) !== null) {
                $keys[$parent->getKey()] = true;
            }
        }

        $this->whereInEager($this->whereInMethod($this->parent, $this->parent->getKeyName()), 'entity_id', array_keys($keys));

        $this->query
            ->where('entity_type', $entityType)
            ->whereIn('attribute_id', $this->attributeIds)
            ->orderBy($this->related->getKeyName())
            ->when(self::$translated, self::withTranslations(...));
    }

    /**
     * Load the labels of the rows in every language, active or not.
     */
    public static function withTranslations(Builder $query): Builder
    {
        return $query->with(['translations' => static fn ($translations) => $translations->withoutGlobalScope(ActiveLocaleScope::class)]);
    }

    public function initRelation(array $models, $relation): array
    {
        return $models;
    }

    /** @param  array<int, Model&Attributable>  $models */
    public function match(array $models, Collection $results, $relation): array
    {
        $rows = $results->groupBy('entity_id');

        foreach ($this->entities as $entity) {
            $parent = $entity->attributeParent();

            $entity->eav()->prefetch(
                $this->attributeIds,
                $rows->get($entity->getKey()) ?? $this->related->newCollection(),
                $parent === null ? null : ($rows->get($parent->getKey()) ?? $this->related->newCollection()),
            );
        }

        return $models;
    }

    /** @return Collection<int, EntityAttribute> */
    public function getResults(): Collection
    {
        return $this->related->newCollection();
    }
}
