<?php

declare(strict_types=1);

namespace Jurager\Eav\Registries;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Jurager\Eav\Eav;
use Jurager\Eav\Models\Attribute;

/**
 * The attribute definitions of every entity type.
 */
class AttributeRegistry
{
    public function __construct(
        private readonly SchemaCache $cache,
        private readonly AttributeTypeRegistry $types,
        private readonly AttributeGroupRegistry $groups,
    ) {}

    /**
     * Get the definitions of an entity type in schema order, keyed by ID.
     *
     * They are shared between requests: read them, but load nothing on them.
     *
     * @return Collection<int, Attribute>
     */
    public function all(string $entityType): Collection
    {
        return $this->cache->shared("attributes:$entityType", static fn (): Collection => Eav::$attributeModel::query()
            ->forEntity($entityType)
            ->ordered()
            ->get()
            ->toBase()
            ->map(static fn (Attribute $attribute): Attribute => SchemaCache::bare($attribute)->setRelations([
                'type' => $attribute->type === null ? null : SchemaCache::bare($attribute->type),
                'entityTypes' => $attribute->entityTypes->map(SchemaCache::bare(...)),
            ]))
            ->keyBy('id'));
    }

    /**
     * Get this request's copies of the definitions of an entity type, in schema order.
     *
     * @return EloquentCollection<int, Attribute>
     */
    public function definitions(string $entityType): EloquentCollection
    {
        // A collection of the model loads what is read on one copy for all of them.
        return $this->cache->own("attributes:$entityType", fn (): EloquentCollection => (new Eav::$attributeModel)->newCollection(
            $this->all($entityType)->map($this->own(...))->values()->all(),
        ));
    }

    /**
     * Get this request's copy of a definition by its ID.
     */
    public function get(string $entityType, int $id): ?Attribute
    {
        $attribute = $this->all($entityType)->get($id);

        return $attribute === null ? null : $this->own($attribute);
    }

    /**
     * Get this request's copy of a definition by its code.
     */
    public function find(string $entityType, string $code): ?Attribute
    {
        $attribute = $this->cache->shared("attributes by code:$entityType", fn (): Collection => $this->all($entityType)->keyBy('code'))->get($code);

        return $attribute === null ? null : $this->own($attribute);
    }

    /**
     * Make a copy of a shared definition that relations may be loaded on.
     */
    public function copy(Attribute $attribute): Attribute
    {
        return (clone $attribute)->setRelations([
            'type' => $attribute->attribute_type_id === null ? null : $this->types->get($attribute->attribute_type_id),
            'group' => $attribute->attribute_group_id === null ? null : $this->groups->get($attribute->attribute_group_id),
            'entityTypes' => $attribute->getRelation('entityTypes'),
        ]);
    }

    private function own(Attribute $attribute): Attribute
    {
        return $this->cache->own("attribute:{$attribute->getKey()}", fn (): Attribute => $this->copy($attribute));
    }
}
