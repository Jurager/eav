<?php

declare(strict_types=1);

namespace Jurager\Eav\Relations;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Jurager\Eav\Registries\AttributeRegistry;

/**
 * Read the definition of a value from the registry, and teach the registry what eager loading brings.
 */
class BelongsToAttribute extends BelongsTo
{
    /** @var array<string, array<int, true>> Attribute ids of the eagerly loaded values, by entity type. */
    private array $wanted = [];

    public function getResults()
    {
        if ($this->child->entity_type === null) {
            return parent::getResults();
        }

        $id = $this->getForeignKeyFrom($this->child);

        return ($id === null ? null : app(AttributeRegistry::class)->get($this->child->entity_type, (int) $id))
            ?? $this->getDefaultFor($this->parent);
    }

    public function addEagerConstraints(array $models)
    {
        foreach ($models as $value) {
            if ($value->entity_type !== null && $value->attribute_id !== null) {
                $this->wanted[$value->entity_type][$value->attribute_id] = true;
            }
        }

        parent::addEagerConstraints($models);
    }

    public function match(array $models, Collection $results, $relation)
    {
        // A query narrowed to some columns brings no whole definitions.
        if ($this->query->getQuery()->columns === null) {
            foreach ($this->wanted as $entityType => $ids) {
                app(AttributeRegistry::class)->learn($entityType, $results->only(array_keys($ids)));
            }
        }

        return parent::match($models, $results, $relation);
    }
}
