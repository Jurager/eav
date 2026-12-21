<?php

declare(strict_types=1);

namespace Jurager\Eav\Relations;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Jurager\Eav\Attributes\EntityValues;
use Jurager\Eav\Contracts\Attributable;
use Jurager\Eav\Eav;
use Jurager\Eav\Models\EntityAttribute;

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
    private static array $attributeIds = [];

    /** Whether the values of any of these attributes are kept in translations. */
    private static bool $translated = true;

    /** @var array{list<int|string>, bool} What was asked for when the relation was created. */
    private readonly array $asked;

    /** @var list<Model&Attributable> Entities of one type that were not given these attributes yet. */
    private array $entities = [];

    public function __construct(Model $entity)
    {
        $this->asked = [self::$attributeIds, self::$translated];

        parent::__construct(Eav::$entityAttributeModel::query(), $entity);
    }

    /**
     * Read the attributes for the entity and every one loaded together with it, if autoloading is on.
     *
     * @param  list<int|string>  $attributeIds
     */
    public static function autoload(Attributable $entity, array $attributeIds, bool $translated): void
    {
        [self::$attributeIds, self::$translated] = [$attributeIds, $translated];

        EntityValues::autoloads($entity, self::NAME);
    }

    public function addConstraints(): void {}

    /** @param  array<int, Model&Attributable>  $models */
    public function addEagerConstraints(array $models): void
    {
        // Models reached through other relations come keyed as Laravel gathered them.
        $entityType = reset($models)->getEntityType();

        $this->entities = array_values(array_filter($models, fn (Attributable $entity): bool => $entity->getEntityType() === $entityType
            && $entity->eav()->stored()->misses($this->asked[0])));
    }

    /** @return Collection<int, EntityAttribute> */
    public function getEager(): Collection
    {
        if ($this->entities !== []) {
            EntityValues::readAhead($this->entities, ...$this->asked);
        }

        return $this->getResults();
    }

    public function initRelation(array $models, $relation): array
    {
        return $models;
    }

    public function match(array $models, Collection $results, $relation): array
    {
        return $models;
    }

    /** @return Collection<int, EntityAttribute> */
    public function getResults(): Collection
    {
        return $this->related->newCollection();
    }
}
