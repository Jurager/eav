<?php

declare(strict_types=1);

namespace Jurager\Eav\Fields;

use Illuminate\Support\Collection;
use Jurager\Eav\Enums\FieldType;
use Jurager\Eav\Exceptions\InvalidFieldTypeException;
use Jurager\Eav\Models\Attribute;
use Jurager\Eav\Registries\AttributeRegistry;
use Jurager\Eav\Registries\EnumRegistry;
use Jurager\Eav\Registries\LocaleRegistry;

/**
 * Builds Field instances for attribute definitions.
 */
class FieldFactory
{
    public function __construct(
        private readonly FieldTypes $types,
        private readonly LocaleRegistry $localeRegistry,
        private readonly EnumRegistry $enumRegistry,
        private readonly AttributeRegistry $attributes,
    ) {}

    /**
     * Register a field type class.
     *
     * @param  class-string<Field>  $class
     */
    public function register(FieldType|string $type, string $class): void
    {
        $this->types->register($type, $class);
    }

    /**
     * Check if a field type is registered.
     */
    public function has(FieldType|string $type): bool
    {
        return $this->types->has($type);
    }

    /**
     * Resolve the class name for a given field type.
     *
     * @return class-string<Field>
     */
    public function resolve(FieldType|string $type): string
    {
        return $this->types->resolve($type);
    }

    /**
     * Make a field instance from an attribute model.
     */
    public function make(Attribute $attribute): Field
    {
        $type = $attribute->relationLoaded('type') ? $attribute->getRelation('type') : $attribute->type;

        if ($type === null) {
            throw InvalidFieldTypeException::typeNotLoaded($attribute->getAttribute('code'));
        }

        $class = $this->resolve($type->getAttributes()['code'] ?? $type->getAttribute('code'));

        return new $class($attribute, $this->localeRegistry, $this->enumRegistry);
    }

    /**
     * Get all registered field types.
     *
     * @return array<string, class-string<Field>>
     */
    public function all(): array
    {
        return $this->types->all();
    }

    /**
     * Get attributes using the field class or its subclasses, ignoring entity scope.
     *
     * @param  class-string<Field>  $fieldClass
     */
    public function using(string $fieldClass, string $entityType): Collection
    {
        $codes = $this->types->using($fieldClass);

        return $codes === [] ? collect() : $this->attributes->forTypes($entityType, $codes);
    }
}
