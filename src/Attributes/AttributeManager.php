<?php

declare(strict_types=1);

namespace Jurager\Eav\Attributes;

use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Jurager\Eav\Contracts\Attributable;
use Jurager\Eav\Exceptions\UnknownAttributeException;
use Jurager\Eav\Fields\Field;
use Jurager\Eav\Registries\LocaleRegistry;

/**
 * Read and write an entity's attribute values.
 */
class AttributeManager
{
    /** @var array<string, Field> Fields holding the entity's values, by attribute code. */
    private array $fields = [];

    /** @var array<string, Field> Unsaved fields keyed by code. */
    private array $dirty = [];

    /** Whether every field of the schema has been loaded. */
    private bool $complete = false;

    private int $revision = -1;

    public function __construct(
        private readonly Attributable $entity,
        private readonly EntitySchema $schema,
        private readonly EntityValues $values,
        private readonly ValueWriter $writer,
        private readonly LocaleRegistry $locales,
    ) {}

    public function entity(): Attributable
    {
        return $this->entity;
    }

    /**
     * Get the attribute schema for the entity.
     */
    public function schema(): EntitySchema
    {
        return $this->schema;
    }

    /**
     * Get the reader of the entity's stored rows.
     *
     * @internal
     */
    public function stored(): EntityValues
    {
        return $this->values;
    }

    /**
     * Load every field of the schema not loaded yet.
     */
    public function ensureSchema(): static
    {
        $this->follow();

        if (! $this->complete) {
            $this->load($this->schema->attributes()->reject(fn ($attribute) => isset($this->fields[$attribute->code])));
            $this->complete = true;
        }

        return $this;
    }

    /**
     * Load the fields of the given codes not loaded yet.
     *
     * @param  list<string>  $codes
     */
    public function ensureFields(array $codes): static
    {
        $this->follow();

        $missing = array_diff($codes, array_keys($this->fields));

        if ($missing !== [] && ! $this->complete) {
            $this->load($this->schema->only($missing));
        }

        return $this;
    }

    /**
     * Get the loaded fields keyed by attribute code.
     *
     * @return array<string, Field>
     */
    public function fields(): array
    {
        $this->follow();

        return $this->fields;
    }

    /**
     * Get a field by code, or null if it is unavailable.
     */
    public function field(string $code): ?Field
    {
        $this->follow();

        if (! isset($this->fields[$code]) && ! $this->complete) {
            $this->load($this->schema->only([$code]));
        }

        return $this->fields[$code] ?? null;
    }

    /**
     * Get an attribute value in the given or current locale.
     */
    public function value(string $code, ?int $localeId = null): mixed
    {
        $field = $this->field($code);

        return $field?->value($localeId ?? ($field->isLocalizable() ? $this->locales->current() : null));
    }

    /**
     * Set an attribute value in memory; null removes the value on save.
     *
     * @throws UnknownAttributeException
     */
    public function set(string $code, mixed $value, ?int $localeId = null): static
    {
        $field = $this->fieldOrFail($code);

        if ($localeId === null && $field->isLocalizable() && ! $field->isTranslationList($value)) {
            $localeId = $this->locales->current();
        }

        $field->set($value, $localeId);
        $this->dirty[$code] = $field;

        return $this;
    }

    /**
     * Append to a multi-value attribute in memory, keeping its current values.
     *
     * @throws UnknownAttributeException
     */
    public function add(string $code, mixed $value, ?int $localeId = null): static
    {
        $field = $this->fieldOrFail($code);

        $field->add($value, $localeId ?? ($field->isLocalizable() ? $this->locales->current() : null));
        $this->dirty[$code] = $field;

        return $this;
    }

    /**
     * Determine if any attribute, or the given attribute, has unsaved changes.
     */
    public function isDirty(?string $code = null): bool
    {
        return $code === null ? $this->dirty !== [] : isset($this->dirty[$code]);
    }

    /**
     * Get the fields with unsaved changes.
     *
     * @return array<string, Field>
     */
    public function getDirty(): array
    {
        return $this->dirty;
    }

    /**
     * Save dirty attributes, removing values set to null.
     *
     * @throws UnknownAttributeException
     */
    public function save(?string $code = null): void
    {
        $fields = $code !== null ? [$code => $this->fieldOrFail($code)] : $this->dirty;

        if ($fields === []) {
            return;
        }

        $this->assertAvailable($fields);

        $filled = $this->write($fields);
        $emptied = array_diff_key($fields, $filled);

        if ($emptied !== []) {
            $this->detach(array_values(array_map(static fn (Field $field): int => $field->attribute()->getKey(), $emptied)));
        }

        $this->dirty = array_diff_key($this->dirty, $fields);
    }

    /**
     * Persist the given fields, keeping every other stored value.
     *
     * @param  array<string, Field>  $fields
     */
    public function attach(array $fields): void
    {
        $this->assertAvailable($fields);

        $changed = array_filter($fields, $this->differsFromStored(...), ARRAY_FILTER_USE_BOTH);

        $this->fields = array_replace($this->fields, $fields);
        $this->dirty = array_diff_key($this->dirty, $fields);

        $this->write($changed);
    }

    /**
     * Persist the given fields and delete every other stored value.
     *
     * @param  array<string, Field>  $fields
     */
    public function replace(array $fields): void
    {
        $this->assertAvailable($fields);

        $this->fields = $fields;
        $this->complete = false;
        $this->dirty = [];

        $this->writer->replace($this->entity, self::filled($fields));
    }

    /**
     * Delete the stored values of the given attributes.
     *
     * @param  list<int>  $attributeIds
     */
    public function detach(array $attributeIds): void
    {
        $this->writer->detach($this->entity, $attributeIds);
    }

    /**
     * Build filled fields from raw data, without touching the entity's own fields.
     *
     * @param  array<string, mixed>  $data
     * @param  (callable(string): void)|null  $onRejected  Receives codes the other side of a parent/variant pair holds.
     * @return Collection<string, Field>
     */
    public function fill(array $data, ?callable $onRejected = null): Collection
    {
        return $this->schema->fill($data, $this->entity, $onRejected);
    }

    /**
     * Get stored rows with their resolved field values.
     *
     * @param  list<string>|null  $codes
     * @param  (Closure(Builder): mixed)|null  $query  Narrows the query, e.g. `fn ($query) => $query->filter($request->input('filter'))`.
     */
    public function values(?array $codes = null, ?int $paginated = null, ?Closure $query = null): Collection|LengthAwarePaginator
    {
        return $this->values->list($codes, $paginated, $query);
    }

    /** @throws UnknownAttributeException */
    private function fieldOrFail(string $code): Field
    {
        return $this->field($code) ?? throw UnknownAttributeException::code($code, $this->entity->getEntityType());
    }

    /**
     * Drop the fields that left the schema since they were loaded.
     */
    private function follow(): void
    {
        $revision = $this->schema->revision();

        if ($this->revision === $revision) {
            return;
        }

        $this->fields = $this->schema->filterFields(array_replace($this->fields, $this->dirty));
        $this->complete = false;
        $this->revision = $revision;
    }

    /** @param array<string, Field> $fields */
    private function assertAvailable(array $fields): void
    {
        $this->follow();

        foreach (array_diff_key($fields, $this->schema->filterFields($fields)) as $field) {
            throw UnknownAttributeException::code($field->attribute()->code, $this->entity->getEntityType());
        }
    }

    /**
     * Load fields for the given definitions with the entity's stored values.
     */
    private function load(Collection $attributes): void
    {
        if ($attributes->isEmpty()) {
            return;
        }

        $rows = $this->values->of($attributes)->groupBy('attribute_id');

        foreach ($attributes as $attribute) {
            $field = $this->schema->make($attribute, $this->entity);
            $field->hydrate($rows->get($attribute->id, collect()));

            $this->fields[$attribute->code] = $field;
        }
    }

    /**
     * Determine if a field holds anything but the value this manager read from storage.
     */
    private function differsFromStored(Field $field, string $code): bool
    {
        $stored = $this->fields[$code] ?? null;

        return $stored === null
            || $stored === $field
            || $this->isDirty($code)
            || $stored->toStorage() !== $field->toStorage();
    }

    /**
     * Write the fields that hold a value.
     *
     * @param  array<string, Field>  $fields
     * @return array<string, Field> The written fields.
     */
    private function write(array $fields): array
    {
        $filled = self::filled($fields);

        if ($filled !== []) {
            $this->writer->write($this->entity->getEntityType(), [$this->entity->getKey() => $filled]);
        }

        return $filled;
    }

    /**
     * @param  array<string, Field>  $fields
     * @return array<string, Field>
     */
    private static function filled(array $fields): array
    {
        return array_filter($fields, static fn (Field $field): bool => $field->isFilled());
    }
}
