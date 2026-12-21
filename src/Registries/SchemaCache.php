<?php

declare(strict_types=1);

namespace Jurager\Eav\Registries;

use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Jurager\Eav\Eav;
use Throwable;

/**
 * Holds what the registries read: rows between requests, until the schema changes in any process, and models of the current request.
 */
class SchemaCache
{
    private const string KEY = 'eav:schema-version';

    /** @var array<string, mixed> Rows shared by every request of this process. */
    private static array $shared = [];

    /** The schema version the shared rows were read under. */
    private static ?string $sharedVersion = null;

    /** The schema version of this request or job. */
    private ?string $version = null;

    /** @var array<string, mixed> What only this request may use. */
    private array $own = [];

    private int $revision = 0;

    public function __construct(private readonly Cache $cache) {}

    /**
     * Get rows by key, reading them once per schema version.
     *
     * They outlive the request: load nothing on them.
     */
    public function shared(string $key, Closure $read): mixed
    {
        $this->follow();

        return self::$shared[$key] ??= $read();
    }

    /**
     * Get a model or a list by key, made once per request.
     */
    public function own(string $key, Closure $make): mixed
    {
        $this->follow();

        return $this->own[$key] ??= $make();
    }

    /**
     * Strip a model of everything but its columns, for keeping between requests.
     *
     * A model in use carries labels in the language of its request and, with relationship autoloading, every model loaded with it.
     *
     * @template TModel of Model
     *
     * @param  TModel  $model
     * @return TModel
     */
    public static function bare(Model $model): Model
    {
        return $model->newInstance([], true)->setRawAttributes($model->getAttributes(), true);
    }

    /**
     * Get the schema version of the current request or job.
     */
    public function version(): string
    {
        return $this->version ??= rescue(fn (): string => (string) $this->cache->get(self::KEY, ''), '', false);
    }

    /**
     * Get a number that changes whenever something taken from here is no longer valid.
     */
    public function revision(): int
    {
        return $this->revision;
    }

    /**
     * Drop what this request holds, e.g. when attributes were assigned to another scope.
     */
    public function refresh(): void
    {
        $this->own = [];
        $this->revision++;
    }

    /**
     * Drop everything in every process, again after the open transaction: until then others read the old rows.
     */
    public function clear(): void
    {
        $this->renew();

        $connection = (new Eav::$attributeModel)->getConnection();

        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($this->renew(...));
        }
    }

    /**
     * Drop the rows this process shares between requests.
     */
    public static function flush(): void
    {
        self::$shared = [];
        self::$sharedVersion = null;
    }

    private function renew(): void
    {
        $this->version = (string) Str::uuid();
        $this->refresh();

        try {
            $this->cache->forever(self::KEY, $this->version);
        } catch (Throwable) {
            // Unreachable cache: this process moves on, the others catch up with the next change.
        }
    }

    private function follow(): void
    {
        if (self::$sharedVersion !== ($version = $this->version ?? $this->version())) {
            self::$shared = [];
            self::$sharedVersion = $version;
        }
    }
}
