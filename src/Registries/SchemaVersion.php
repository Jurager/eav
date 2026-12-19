<?php

declare(strict_types=1);

namespace Jurager\Eav\Registries;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Str;
use Jurager\Eav\Eav;
use Throwable;

/**
 * Track schema changes across processes using the shared cache.
 */
class SchemaVersion
{
    private const string KEY = 'eav:schema-version';

    private ?string $current = null;

    public function __construct(private readonly Cache $cache) {}

    /**
     * Get the schema version for the current request or job.
     */
    public function current(): string
    {
        if ($this->current === null) {
            try {
                $this->current = (string) $this->cache->get(self::KEY, '');
            } catch (Throwable) {
                $this->current = '';
            }
        }

        return $this->current;
    }

    /**
     * Invalidate the schema across processes, again after the open transaction: until then others read the old rows.
     */
    public function bump(): void
    {
        $this->renew();

        $connection = (new Eav::$attributeModel)->getConnection();

        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($this->renew(...));
        }
    }

    private function renew(): void
    {
        $this->current = (string) Str::uuid();

        try {
            $this->cache->forever(self::KEY, $this->current);
        } catch (Throwable) {
            // Unreachable cache: this process moves on, the others catch up with the next change.
        }
    }
}
