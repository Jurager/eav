<?php

declare(strict_types=1);

namespace Jurager\Eav\Attributes;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Jurager\Eav\Contracts\Attributable;
use Jurager\Eav\Exceptions\InvalidConfigurationException;
use Jurager\Eav\Fields\Field;
use Jurager\Eav\Fields\FieldFactory;
use Jurager\Eav\Registries\AttributeRegistry;
use Jurager\Eav\Registries\EnumRegistry;
use Jurager\Eav\Registries\LocaleRegistry;
use Jurager\Eav\Registries\SchemaCache;
use Throwable;
use WeakMap;

/**
 * Create attribute managers, schemas, and queries.
 */
class AttributesFactory
{
    /** @var WeakMap<Attributable, EntitySchema> Schemas of the entities seen in this request. */
    private WeakMap $schemas;

    public function __construct(
        private readonly AttributeRegistry $attributes,
        private readonly EnumRegistry $enums,
        private readonly LocaleRegistry $locales,
        private readonly SchemaCache $cache,
        private readonly FieldFactory $fields,
        private readonly ValueWriter $writer,
    ) {
        $this->schemas = new WeakMap;
    }

    /**
     * Get the attribute manager for an entity.
     */
    public function for(Attributable $entity): AttributeManager
    {
        return new AttributeManager($entity, $this->schema($entity), new EntityValues($entity, $this->fields), $this->writer, $this->locales);
    }

    /**
     * The attribute definitions of an entity's scope, or of a whole entity type.
     *
     * @param  Attributable|class-string<Attributable>|string  $entity  An entity, its class, or its morph alias.
     */
    public function schema(Attributable|string $entity): EntitySchema
    {
        if ($entity instanceof Attributable) {
            return $this->schemas[$entity] ??= new EntitySchema($this->attributes, $this->cache, $this->fields, $entity->getEntityType(), $entity);
        }

        return new EntitySchema($this->attributes, $this->cache, $this->fields, $this->entityType($entity));
    }

    /**
     * Create a query for entities matching attribute values.
     *
     * @param  class-string<Attributable>|string  $entity  The entity class or its morph alias.
     */
    public function query(string $entity): AttributeQueryBuilder
    {
        $model = class_exists($entity) ? $entity : Relation::getMorphedModel($entity);

        return new AttributeQueryBuilder($this->attributes, $this->enums, $this->fields, $this->entityType($entity), $model);
    }

    /**
     * Persist attribute values for many entities in chunked batches.
     *
     * @param  Collection<int, array{entity: Attributable, data: array<string, mixed>}>  $batch
     * @param  EntitySchema|null  $schema  Definitions shared by every entity of the batch; each entity's own scope otherwise.
     * @param  (callable(Throwable, Attributable): void)|null  $onError  Invoked when an entity fails to persist; the rest continue.
     * @param  (callable(Attributable, string): void)|null  $onRejected  Invoked for codes the other side of a parent/variant pair holds.
     */
    public function sync(
        Collection $batch,
        ?EntitySchema $schema = null,
        int $chunkSize = 500,
        ?callable $onError = null,
        ?callable $onRejected = null,
    ): void {
        foreach ($batch->chunk(max(1, $chunkSize)) as $chunk) {
            $entities = $values = [];

            foreach ($chunk as ['entity' => $entity, 'data' => $data]) {
                // Only filled fields are written; an explicitly blank value is the field's own concern.
                $fields = ($schema ?? $this->schema($entity))
                    ->fill($data, $entity, $onRejected !== null ? static fn (string $code) => $onRejected($entity, $code) : null)
                    ->filter(static fn (Field $field): bool => $field->isFilled());

                if ($fields->isNotEmpty()) {
                    [$type, $key] = [$entity->getEntityType(), $entity->getKey()];

                    $entities[$type][$key] = $entity;
                    // Values given again for an entity replace the earlier ones.
                    $values[$type][$key] = array_replace($values[$type][$key] ?? [], $fields->all());
                }
            }

            foreach ($values as $type => $byEntity) {
                $this->write($type, $byEntity, $entities[$type], $onError);
            }
        }
    }

    /**
     * Write the values of many entities at once, or one by one when that fails and failures are handled.
     *
     * @param  array<int|string, array<string, Field>>  $values
     * @param  array<int|string, Attributable>  $entities
     */
    private function write(string $entityType, array $values, array $entities, ?callable $onError): void
    {
        try {
            $this->writer->write($entityType, $values);
        } catch (Throwable $exception) {
            if ($onError === null) {
                throw $exception;
            }

            foreach ($values as $key => $fields) {
                try {
                    $this->writer->write($entityType, [$key => $fields]);
                } catch (Throwable $failure) {
                    $onError($failure, $entities[$key]);
                }
            }
        }
    }

    /**
     * The entity type of an entity class, or the morph alias given as is.
     */
    private function entityType(string $entity): string
    {
        if (! class_exists($entity)) {
            return $entity;
        }

        if (! is_subclass_of($entity, Attributable::class)) {
            throw InvalidConfigurationException::missingAttributableContract($entity);
        }

        return (new $entity)->getEntityType();
    }
}
