<?php

declare(strict_types=1);

namespace Jurager\Eav\Concerns;

use Illuminate\Database\Eloquent\Model;
use ReflectionMethod;

/**
 * Give columns that nothing converts as they are stored, without looking for an accessor, a cast, and a date on every read.
 */
trait ReadsStoredColumns
{
    /** @var array<class-string, array<string, bool>> Whether a column is given as stored, by model class. */
    private static array $givenAsStored = [];

    /**
     * Get an attribute from the model.
     */
    public function getAttribute($key)
    {
        return $this->isReadAsStored($key) ? $this->attributes[$key] : parent::getAttribute($key);
    }

    /**
     * Whether the model holds the column and nothing converts it.
     */
    private function isReadAsStored(mixed $key): bool
    {
        if (! is_string($key) || ! array_key_exists($key, $this->attributes) || isset($this->casts[$key])) {
            return false;
        }

        // The key is cast to its type, which drivers may have done already.
        return (self::$givenAsStored[static::class][$key] ??= $this->isGivenAsStored($key))
            && ($key !== $this->primaryKey || ($this->keyType === 'int' && is_int($this->attributes[$key])));
    }

    private function isGivenAsStored(string $key): bool
    {
        // Timestamps may be off just now, as within withoutTimestamps(), while the answer is kept for good.
        $dates = [...$this->getDates(), $this->getCreatedAtColumn(), $this->getUpdatedAtColumn()];

        return ! $this->hasGetMutator($key)
            && ! $this->hasAttributeMutator($key)
            && ! in_array($key, $dates, true)
            && ($key === $this->primaryKey || ! $this->hasCast($key))
            && (new ReflectionMethod($this, 'getAttributeValue'))->getDeclaringClass()->getName() === Model::class;
    }
}
