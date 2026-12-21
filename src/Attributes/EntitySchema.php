<?php

declare(strict_types=1);

namespace Jurager\Eav\Attributes;

use Illuminate\Support\Collection;
use Jurager\Eav\Contracts\Attributable;
use Jurager\Eav\Enums\HeldBy;
use Jurager\Eav\Fields\Field;
use Jurager\Eav\Fields\FieldFactory;
use Jurager\Eav\Models\Attribute;
use Jurager\Eav\Registries\AttributeRegistry;
use Jurager\Eav\Registries\SchemaCache;

/**
 * The attribute definitions available to an entity or entity type.
 */
class EntitySchema
{
    /** @var Collection<int, Attribute>|null */
    private ?Collection $definitions = null;

    /** @var Collection<string, Attribute>|null */
    private ?Collection $byCode = null;

    /** @var array<string, array{list<int|string>|null}> Attributes in scope, by the keys of the scope entities. */
    private array $inScope = [];

    private int $revision = -1;

    /**
     * @param  Attributable|null  $scope  Entity whose scope narrows the schema; null for every attribute of the type.
     */
    public function __construct(
        private readonly AttributeRegistry $registry,
        private readonly SchemaCache $cache,
        private readonly FieldFactory $fields,
        private readonly string $entityType,
        private readonly ?Attributable $scope = null,
    ) {}

    public function entityType(): string
    {
        return $this->entityType;
    }

    /**
     * Get a number that changes when definitions taken earlier may be out of date.
     */
    public function revision(): int
    {
        if ($this->revision !== $this->cache->revision()) {
            $this->definitions = $this->byCode = null;
            $this->inScope = [];
            $this->revision = $this->cache->revision();
        }

        return $this->revision;
    }

    /**
     * Get all definitions in schema order.
     *
     * @return Collection<int, Attribute>
     */
    public function attributes(): Collection
    {
        $this->revision();

        return $this->definitions ??= $this->inScope($this->registry->definitions($this->entityType));
    }

    /**
     * Get the requested definitions in schema order.
     *
     * @param  list<string>  $codes
     * @return Collection<int, Attribute>
     */
    public function only(array $codes): Collection
    {
        $this->revision();

        if ($this->definitions !== null) {
            return $this->definitions->whereIn('code', $codes)->values();
        }

        $attributes = collect($codes)
            ->map(fn (int|string $code): ?Attribute => $this->registry->find($this->entityType, (string) $code))
            ->filter()
            ->unique()
            ->sortBy(static fn (Attribute $attribute): array => $attribute->schemaPosition());

        return $attributes->isEmpty() ? $attributes : $this->inScope($attributes);
    }

    /**
     * Keep fields allowed by the current schema.
     *
     * @param  array<string, Field>  $fields
     * @return array<string, Field>
     */
    public function filterFields(array $fields): array
    {
        $available = $fields === [] ? collect() : $this->only(array_keys($fields))->keyBy('id');

        return array_filter($fields, static fn (Field $field): bool => $available->has($field->attribute()->getKey()));
    }

    /**
     * Create blank fields keyed by attribute code.
     *
     * @return array<string, Field>
     */
    public function fields(): array
    {
        return $this->attributes()
            ->mapWithKeys(fn (Attribute $attribute): array => [$attribute->code => $this->make($attribute)])
            ->all();
    }

    /**
     * Fill valid fields, skipping unknown codes and reporting rejected attributes.
     *
     * @param  array<string, mixed>  $data
     * @param  (callable(string): void)|null  $onRejected  Receives codes the other side of a parent/variant pair holds.
     * @return Collection<string, Field>
     */
    public function fill(array $data, ?Attributable $entity = null, ?callable $onRejected = null): Collection
    {
        $entity ??= $this->scope;
        $side = $entity !== null ? HeldBy::of($entity->isVariant()) : null;
        $attributes = $this->attributes();
        $definitions = $this->byCode ??= $attributes->keyBy('code');
        $filled = collect();

        foreach ($data as $code => $value) {
            $attribute = $definitions->get($code);

            if ($attribute === null) {
                continue;
            }

            if ($side !== null && ! $attribute->isHeldBy($side)) {
                $onRejected !== null && $onRejected((string) $code);

                continue;
            }

            $field = $this->make($attribute, $entity);

            if ($field->fill($value)) {
                $filled->put($code, $field);
            }
        }

        return $filled;
    }

    /**
     * Create a field bound to the entity.
     */
    public function make(Attribute $attribute, ?Attributable $entity = null): Field
    {
        return $this->fields->make($attribute)->forEntity($entity ?? $this->scope);
    }

    /**
     * @param  Collection<int, Attribute>  $attributes
     * @return Collection<int, Attribute>
     */
    private function inScope(Collection $attributes): Collection
    {
        // Asked again only when the entity moves to other scope entities.
        $ids = $this->scope === null ? null : ($this->inScope[implode(',', $this->scope->attributeScopeIds())] ??= [$this->scope->attributeIdsInScope()])[0];

        if ($ids !== null) {
            $ids = array_flip($ids);
            $attributes = $attributes->filter(static fn (Attribute $attribute): bool => isset($ids[$attribute->getKey()]));
        }

        return $attributes->values();
    }
}
