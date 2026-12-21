<?php

declare(strict_types=1);

namespace Jurager\Eav\Registries;

use Illuminate\Support\Collection;
use Jurager\Eav\Eav;
use Jurager\Eav\Models\AttributeType;

class AttributeTypeRegistry
{
    public function __construct(private readonly SchemaCache $cache) {}

    /**
     * Get all attribute types, keyed by code.
     *
     * @return Collection<string, AttributeType>
     */
    public function all(): Collection
    {
        return $this->cache->shared('types', static fn (): Collection => Eav::$attributeTypeModel::query()->get()->toBase()->map(SchemaCache::bare(...))->keyBy('code'));
    }

    /**
     * Get the codes of all attribute types.
     *
     * @return list<string>
     */
    public function codes(): array
    {
        return $this->all()->keys()->all();
    }

    /**
     * Find an attribute type by its code.
     */
    public function find(string $code): ?AttributeType
    {
        return $this->all()->get($code);
    }

    /**
     * Get this request's copy of an attribute type.
     */
    public function get(int $id): ?AttributeType
    {
        return $this->cache->own("type:$id", function () use ($id): ?AttributeType {
            $type = $this->cache->shared('types by id', fn (): Collection => $this->all()->keyBy('id'))->get($id);

            return $type === null ? null : clone $type;
        });
    }
}
