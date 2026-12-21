<?php

declare(strict_types=1);

namespace Jurager\Eav\Relations;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Jurager\Eav\Registries\AttributeRegistry;

/**
 * Take the definitions of values from the registry instead of the database.
 */
class BelongsToAttribute extends BelongsTo
{
    /** @var array<int, string> Entity types of the eagerly loaded values, by attribute ID. */
    private array $wanted = [];

    public function getResults()
    {
        $id = $this->getForeignKeyFrom($this->child);

        if ($id === null || $this->child->entity_type === null) {
            return parent::getResults();
        }

        return app(AttributeRegistry::class)->get($this->child->entity_type, (int) $id) ?? parent::getResults();
    }

    public function addEagerConstraints(array $models)
    {
        foreach ($models as $value) {
            if ($value->attribute_id !== null) {
                $this->wanted[$value->attribute_id] = (string) $value->entity_type;
            }
        }

        parent::addEagerConstraints($models);
    }

    public function getEager()
    {
        return $this->fromRegistry() ?? parent::getEager();
    }

    /**
     * Get copies of the wanted definitions, or null when the query asks for more than them or one is not in the registry.
     */
    private function fromRegistry(): ?Collection
    {
        $query = $this->query->getQuery();

        // The keys looked for are the only condition of a query nothing was added to.
        if (count($query->wheres) !== 1 || $query->columns !== null || $query->joins !== null || $query->limit !== null || $this->query->removedScopes() !== []) {
            return null;
        }

        $registry = app(AttributeRegistry::class);
        $attributes = [];

        foreach ($this->wanted as $id => $entityType) {
            $attribute = $registry->all($entityType)->get($id);

            if ($attribute === null) {
                return null;
            }

            // Loaded relations differ from query to query, so each works with copies of its own.
            $attributes[] = $registry->copy($attribute);
        }

        // Copies come with these relations.
        $this->query->setEagerLoads(array_diff_key($this->query->getEagerLoads(), array_flip(array_filter(
            ['type', 'entityTypes'],
            fn (string $relation): bool => ! array_any(array_keys($this->query->getEagerLoads()), static fn (string $name): bool => str_starts_with($name, "$relation.")),
        ))));

        return $this->related->newCollection($this->query->eagerLoadRelations($attributes));
    }
}
