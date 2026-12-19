<?php

declare(strict_types=1);

namespace Jurager\Eav\Registries;

use Illuminate\Support\Collection;
use Jurager\Eav\Eav;
use Jurager\Eav\Models\AttributeGroup;
use Jurager\Eav\Registries\Concerns\CachesResolvedItems;
use Jurager\Eav\Registries\Concerns\CopiesPerRequest;
use Jurager\Eav\Registries\Concerns\FollowsSchemaVersion;

class AttributeGroupRegistry
{
    use CachesResolvedItems;
    use CopiesPerRequest;
    use FollowsSchemaVersion;

    /** @var Collection<int, AttributeGroup>|null */
    private static ?Collection $groups = null;

    /**
     * Get all cached attribute groups, keyed by ID.
     */
    public function all(): Collection
    {
        $this->dropStaleCaches();

        if (self::$groups === null) {
            $this->load();
        }

        return self::$groups;
    }

    /**
     * Determine if the registry has the given group.
     */
    public function has(int $id): bool
    {
        return $this->get($id) !== null;
    }

    /**
     * Get an attribute group by its ID.
     */
    public function get(int $id): ?AttributeGroup
    {
        $this->dropStaleCaches();

        if (self::$groups !== null && self::$groups->has($id)) {
            return self::$groups->get($id);
        }

        return $this->resolved('', $id, fn () => self::bare(Eav::$attributeGroupModel::query()->find($id)));
    }

    /**
     * Get a request-scoped group clone for locale-specific relations.
     */
    public function own(int $groupId): ?AttributeGroup
    {
        return $this->copies[$groupId] ??= ($group = $this->get($groupId)) === null ? null : clone $group;
    }

    /**
     * Invalidate the cache across processes.
     */
    public function forget(): void
    {
        self::$groups = null;
        $this->forgetResolved();
        $this->copies = [];
        $this->schemaChanged();
    }

    /**
     * Clear cached data in this process.
     */
    public static function flush(): void
    {
        self::$groups = null;
        static::forgetSchemaVersion();
        static::flushResolved();
    }

    /**
     * Clear cached data when the schema changes.
     */
    private function dropStaleCaches(): void
    {
        if ($this->schemaMoved()) {
            self::$groups = null;
            $this->forgetResolved();
            $this->copies = [];
        }
    }

    /**
     * Reload cached records.
     */
    private function load(): void
    {
        self::$groups = Eav::$attributeGroupModel::query()->ordered()->get()->map(self::bare(...))->keyBy('id');
        $this->forgetResolved();
    }
}
