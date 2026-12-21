<?php

declare(strict_types=1);

namespace Jurager\Eav\Fields;

use Illuminate\Container\Attributes\Config;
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
    /** @param  array<string, class-string<Field>>  $types  Field classes by attribute type code. */
    public function __construct(
        #[Config('eav.types', [])] private array $types,
        private readonly LocaleRegistry $localeRegistry,
        private readonly EnumRegistry $enumRegistry,
        private readonly AttributeRegistry $attributes,
    ) {
        foreach ($types as $class) {
            self::assertField($class);
        }
    }

    /**
     * Register a field type class.
     *
     * @param  class-string<Field>  $class
     */
    public function register(FieldType|string $type, string $class): void
    {
        self::assertField($class);

        $this->types[self::code($type)] = $class;

        // This factory lasts for one request, the configuration for all of them.
        config(['eav.types' => $this->types]);
    }

    /**
     * Check if a field type is registered.
     */
    public function has(FieldType|string $type): bool
    {
        return isset($this->types[self::code($type)]);
    }

    /**
     * Resolve the class name for a given field type.
     *
     * @return class-string<Field>
     */
    public function resolve(FieldType|string $type): string
    {
        return $this->types[self::code($type)] ?? throw InvalidFieldTypeException::notRegistered(self::code($type));
    }

    /**
     * Make a field instance from an attribute model.
     */
    public function make(Attribute $attribute): Field
    {
        // Read straight from the loaded models: fields are made for every row of a page.
        $type = ($attribute->relationLoaded('type') ? $attribute->getRelation('type') : $attribute->type)
            ?? throw InvalidFieldTypeException::typeNotLoaded($attribute->getAttribute('code'));

        $class = $this->resolve($type->getAttributes()['code'] ?? $type->getAttribute('code'));

        $field = new $class($attribute, $this->localeRegistry, $this->enumRegistry);

        if ($field->isEnum()) {
            $this->enumRegistry->expect($attribute->getKey());
        }

        return $field;
    }

    /**
     * Get all registered field types.
     *
     * @return array<string, class-string<Field>>
     */
    public function all(): array
    {
        return $this->types;
    }

    /**
     * Get attributes using the field class or its subclasses, ignoring entity scope, keyed by ID.
     *
     * @param  class-string<Field>  $fieldClass
     * @return Collection<int, Attribute>
     */
    public function using(string $fieldClass, string $entityType): Collection
    {
        $types = array_filter($this->types, static fn (string $class): bool => is_a($class, $fieldClass, true));

        return $types === [] ? collect() : $this->attributes->all($entityType)->filter(static fn (Attribute $attribute): bool => isset($types[$attribute->type?->code]));
    }

    private static function assertField(string $class): void
    {
        if (! is_subclass_of($class, Field::class)) {
            throw InvalidFieldTypeException::notAField($class);
        }
    }

    private static function code(FieldType|string $type): string
    {
        return $type instanceof FieldType ? $type->value : $type;
    }
}
