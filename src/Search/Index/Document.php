<?php

declare(strict_types=1);

namespace Jurager\Eav\Search\Index;

use BackedEnum;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Jurager\Eav\Contracts\Attributable;
use Jurager\Eav\Enums\IndexType;
use Jurager\Eav\Fields\Field;
use Jurager\Eav\Fields\FieldFactory;

/**
 * Build the search document of an entity from its index definition.
 */
class Document
{
    public function __construct(
        private readonly IndexFactory $indexes,
        private readonly FieldFactory $fields,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Model $entity): array
    {
        $index = $this->indexes->for($entity);
        $document = [];

        foreach ($index->declared() as $field) {
            $value = $field->value !== null ? ($field->value)($entity) : $entity->getAttribute($field->path);

            self::put($document, $field->path, self::normalize($value, $field->type));
        }

        if ($entity instanceof Attributable && $index->attributes->isNotEmpty()) {
            // The index holds every locale, whichever one the request runs in.
            $values = $entity->eav()->stored()->take($index->attributes)->groupBy('attribute_id');
            $attributes = $values->map(fn (Collection $rows, int $id): Field => $this->fields->make($index->attributes[$id])->forEntity($entity));

            foreach ($attributes as $id => $attribute) {
                $attribute->hydrate($values[$id]);

                foreach ($attribute->indexFields() as $field) {
                    self::put($document, $field->path, ($field->value)($entity));
                }
            }
        }

        return $document;
    }

    /**
     * Set a value in the document unless there is none.
     *
     * @param  array<string, mixed>  $document
     */
    private static function put(array &$document, string $path, mixed $value): void
    {
        if ($value !== null && $value !== '' && $value !== []) {
            Arr::set($document, $path, $value);
        }
    }

    /**
     * Bring a declared field's value to what the index stores for its type.
     */
    private static function normalize(mixed $value, IndexType $type): mixed
    {
        if ($value instanceof Arrayable) {
            $value = $value->toArray();
        }

        if (is_array($value)) {
            // Lists are cast item by item; maps (e.g. per-locale values) are kept as they are.
            return array_is_list($value)
                ? array_values(array_filter(array_map(static fn (mixed $item) => is_array($item) ? $item : $type->cast($item), $value), static fn (mixed $item): bool => $item !== null))
                : $value;
        }

        return $type->cast($value instanceof BackedEnum ? $value->value : $value);
    }
}
