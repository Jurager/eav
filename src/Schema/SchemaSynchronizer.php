<?php

declare(strict_types=1);

namespace Jurager\Eav\Schema;

use Jurager\Eav\Models\Attribute;
use Jurager\Eav\Registries\SchemaCache;
use Jurager\Eav\Search\Index\Synchronizer;

/**
 * Synchronize cached schemas and search indexes with attribute definitions.
 */
class SchemaSynchronizer
{
    public function __construct(
        private readonly SchemaCache $cache,
        private readonly Synchronizer $indexes,
    ) {
    }

    /**
     * Refresh an attribute's cached schemas and the search indexes it is part of.
     *
     * @param  bool|null  $indexed  Whether the indexes are affected; null when the attribute being indexed decides.
     * @param  list<string>|null  $entityTypes  Entity types to refresh; those currently using the attribute when null.
     */
    public function refresh(Attribute $attribute, ?bool $indexed = null, ?array $entityTypes = null): void
    {
        $entityTypes ??= $this->entityTypes($attribute);

        $this->clear();
        $this->index($attribute, $entityTypes, $indexed);
    }

    /**
     * Refresh the search indexes an attribute is part of.
     *
     * @param  list<string>  $entityTypes
     */
    public function index(Attribute $attribute, array $entityTypes, ?bool $indexed = null): void
    {
        $this->indexes->attribute($attribute, $entityTypes, $indexed);
    }

    /**
     * Get current entity types, falling back to loaded types after deletion.
     *
     * @return list<string>
     */
    public function entityTypes(Attribute $attribute): array
    {
        return $attribute->exists
            ? $attribute->entityTypes()->pluck('entity_type')->all()
            : $attribute->applicableEntityTypes();
    }

    /**
     * Have every process read the schema again, after a change that fired no model events.
     */
    public function clear(): void
    {
        $this->cache->clear();
    }
}
