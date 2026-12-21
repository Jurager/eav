<?php

declare(strict_types=1);

namespace Jurager\Eav\Observers;

use Jurager\Eav\Registries\SchemaCache;

/**
 * Read attribute types and groups again whenever one of them changes. Domain events of groups come from the Schema API.
 */
class SchemaObserver
{
    public function __construct(protected SchemaCache $cache) {}

    public function saved(): void
    {
        $this->cache->clear();
    }

    public function deleted(): void
    {
        $this->cache->clear();
    }
}
