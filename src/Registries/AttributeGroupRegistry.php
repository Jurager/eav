<?php

declare(strict_types=1);

namespace Jurager\Eav\Registries;

use Illuminate\Support\Collection;
use Jurager\Eav\Eav;
use Jurager\Eav\Models\AttributeGroup;

class AttributeGroupRegistry
{
    public function __construct(private readonly SchemaCache $cache) {}

    /**
     * Get all attribute groups in display order, keyed by ID.
     *
     * @return Collection<int, AttributeGroup>
     */
    public function all(): Collection
    {
        return $this->cache->shared('groups', static fn (): Collection => Eav::$attributeGroupModel::query()->ordered()->get()->toBase()->map(SchemaCache::bare(...))->keyBy('id'));
    }

    /**
     * Get this request's copy of an attribute group.
     */
    public function get(int $id): ?AttributeGroup
    {
        return $this->cache->own("group:$id", function () use ($id): ?AttributeGroup {
            $group = $this->all()->get($id);

            return $group === null ? null : clone $group;
        });
    }
}
