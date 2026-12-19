<?php

declare(strict_types=1);

namespace Jurager\Eav\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use ReflectionMethod;

/**
 * Give columns that nothing converts as they are stored, without looking for an accessor, a cast, and a date on every read.
 */
trait ReadsStoredColumns
{
    /** Types a cast gives back as they are, by cast. */
    private const array CAST_TYPES = [
        'bool' => 'bool', 'boolean' => 'bool',
        'int' => 'int', 'integer' => 'int',
        'float' => 'float', 'double' => 'float', 'real' => 'float',
        'string' => 'string',
    ];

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
        if (! is_string($key) || ! array_key_exists($key, $this->attributes)) {
            return false;
        }

        $cast = $this->casts[$key] ?? ($key === $this->primaryKey ? $this->keyType : null);

        // Drivers give most values in the type they are cast to.
        if ($cast !== null && (self::CAST_TYPES[$cast] ?? null) !== get_debug_type($this->attributes[$key])) {
            return false;
        }

        return self::$givenAsStored[static::class][$key] ??= $this->isGivenAsStored($key);
    }

    private function isGivenAsStored(string $key): bool
    {
        // Timestamps may be off just now, as within withoutTimestamps(), while the answer is kept for good.
        $dates = [...$this->getDates(), $this->getCreatedAtColumn(), $this->getUpdatedAtColumn()];

        return ! $this->hasGetMutator($key)
            && ! $this->hasAttributeMutator($key)
            && ! in_array($key, $dates, true)
            && (new ReflectionMethod($this, 'getAttributeValue'))->getDeclaringClass()->getName() === Model::class;
    }
}
