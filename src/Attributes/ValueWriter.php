<?php

declare(strict_types=1);

namespace Jurager\Eav\Attributes;

use Closure;
use Illuminate\Container\Attributes\Config;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Jurager\Eav\Contracts\Attributable;
use Jurager\Eav\Eav;
use Jurager\Eav\Enums\AttributeStorage;
use Jurager\Eav\Events\EntityValuesChanged;
use Jurager\Eav\Fields\Field;

/**
 * Write and delete stored attribute values with their translations, announcing the entities that changed.
 */
class ValueWriter
{
    /**
     * The default parameter limit for each database driver.
     */
    private const array BIND_LIMITS = ['sqlsrv' => 2100, 'sqlite' => 32766];

    private const int DEFAULT_BIND_LIMIT = 65535;

    private const int PRUNE_CHUNK = 1000;

    /** Writes made by this process: rows read ahead of one are stale after it. */
    public static int $writes = 0;

    /** @param  int|null  $bindLimit  Most bound parameters a single statement may carry; the driver's limit when null. */
    public function __construct(
        #[Config('eav.bind_limit')] private readonly ?int $bindLimit = null,
    ) {}

    /**
     * Write fields of entities of one type, keeping the other stored values.
     *
     * @param  array<int|string, iterable<Field>>  $fieldsByEntity  Fields keyed by entity key.
     */
    public function write(string $entityType, array $fieldsByEntity): void
    {
        if ($fieldsByEntity === []) {
            return;
        }

        $this->transaction(fn () => $this->store($entityType, $fieldsByEntity));

        EntityValuesChanged::dispatch($entityType, array_keys($fieldsByEntity));
    }

    /**
     * Write the fields of an entity and delete its other stored values.
     *
     * @param  array<array-key, Field>  $fields
     */
    public function replace(Attributable $entity, array $fields): void
    {
        $changed = $this->transaction(function () use ($entity, $fields): bool {
            $kept = array_map(static fn (Field $field) => $field->attribute()->getKey(), $fields);
            $dropped = $this->drop($this->rowsOf($entity)->whereNotIn('attribute_id', $kept));

            if ($fields !== []) {
                $this->store($entity->getEntityType(), [$entity->getKey() => $fields]);
            }

            return $dropped || $fields !== [];
        });

        if ($changed) {
            EntityValuesChanged::dispatch($entity->getEntityType(), [$entity->getKey()]);
        }
    }

    /**
     * Delete the stored values of the given attributes of an entity.
     *
     * @param  list<int>  $attributeIds
     */
    public function detach(Attributable $entity, array $attributeIds): void
    {
        if ($this->drop($this->rowsOf($entity)->whereIn('attribute_id', $attributeIds))) {
            // Losing a value changes the search document just as writing one does.
            EntityValuesChanged::dispatch($entity->getEntityType(), [$entity->getKey()]);
        }
    }

    /**
     * Delete the stored values of an attribute in every entity.
     *
     * @param  list<string>|null  $entityTypes  Only the values of these entity types; every value when null.
     */
    public function prune(int $attributeId, ?array $entityTypes = null): void
    {
        Eav::$entityAttributeModel::query()
            ->where('attribute_id', $attributeId)
            ->when($entityTypes !== null, static fn (Builder $query) => $query->whereIn('entity_type', $entityTypes))
            ->select(['id', 'entity_type', 'entity_id'])
            ->toBase()
            ->chunkById(self::PRUNE_CHUNK, function (Collection $rows): void {
                $this->delete($rows->pluck('id')->all());

                foreach ($rows->groupBy('entity_type') as $entityType => $values) {
                    EntityValuesChanged::dispatch((string) $entityType, $values->pluck('entity_id')->unique()->values()->all());
                }
            });
    }

    /** @param  array<int|string, iterable<Field>>  $fieldsByEntity */
    private function store(string $entityType, array $fieldsByEntity): void
    {
        $this->lockEntities($entityType, array_keys($fieldsByEntity));

        $stored = $this->storedRows($entityType, $fieldsByEntity);
        $updates = $inserts = $deletes = $translations = [];
        $now = Carbon::now();
        $blank = ['entity_type' => $entityType, ...array_fill_keys(self::valueColumns(), null), 'created_at' => $now, 'updated_at' => $now];

        foreach ($fieldsByEntity as $entityId => $fields) {
            foreach ($fields as $field) {
                $attributeId = $field->attribute()->getKey();
                $values = $field->toStorage();
                $rowIds = $stored["$entityId:$attributeId"] ?? [];

                foreach ($values as $position => $value) {
                    $row = [...$blank, 'entity_id' => $entityId, 'attribute_id' => $attributeId, $field->column()->value => $value['value'] ?? null];

                    isset($rowIds[$position]) ? $updates[] = ['id' => $rowIds[$position], ...$row] : $inserts[] = $row;
                }

                if ($field->isLocalizable()) {
                    $translations["$entityId:$attributeId"] = array_column($values, 'translations');
                }

                array_push($deletes, ...array_slice($rowIds, count($values)));
            }
        }

        $this->delete($deletes);
        $this->chunked($updates, static fn (array $rows) => Eav::$entityAttributeModel::query()->upsert($rows, ['id'], [...self::valueColumns(), 'updated_at']));
        $this->chunked($inserts, static fn (array $rows) => Eav::$entityAttributeModel::query()->insert($rows));

        if ($translations !== []) {
            // Rows were inserted in order, so their new ids follow the positions of the values.
            $this->translate($translations, $stored, $inserts === [] ? $stored : $this->storedRows($entityType, $fieldsByEntity));
        }
    }

    /**
     * Replace the translations of the written rows.
     *
     * @param  array<string, list<list<array{locale_id: int, value: mixed}>>>  $translations  Labels of each value, by entity and attribute.
     * @param  array<string, list<int>>  $before  Row ids there were, by entity and attribute.
     * @param  array<string, list<int>>  $after  Row ids there are now.
     */
    private function translate(array $translations, array $before, array $after): void
    {
        $type = (new (Eav::$entityAttributeModel))->getMorphClass();
        $now = Carbon::now();
        $rows = $updated = [];

        foreach ($translations as $key => $values) {
            foreach ($values as $position => $labels) {
                $rowId = $after[$key][$position];
                $locales = [];

                foreach ($labels as ['locale_id' => $locale, 'value' => $label]) {
                    $locales[] = $locale;
                    $rows[] = ['entity_type' => $type, 'entity_id' => $rowId, 'locale_id' => $locale, 'label' => $label, 'created_at' => $now, 'updated_at' => $now];
                }

                if (isset($before[$key][$position])) {
                    sort($locales);
                    $updated[implode(',', $locales)][] = $rowId;
                }
            }
        }

        // One delete per set of kept locales, instead of one per row.
        foreach ($updated as $locales => $rowIds) {
            $this->translationsOf($rowIds)
                ->when($locales !== '', static fn (Builder $query) => $query->whereNotIn('locale_id', explode(',', (string) $locales)))
                ->delete();
        }

        $this->chunked($rows, static fn (array $chunk) => Eav::$entityTranslationModel::query()
            ->upsert($chunk, ['entity_type', 'entity_id', 'locale_id'], ['label', 'updated_at']));
    }

    /**
     * Delete the rows of a query.
     *
     * @return bool Whether there were any.
     */
    private function drop(Builder $rows): bool
    {
        $rowIds = $rows->toBase()->pluck('id')->all();

        $this->delete($rowIds);

        return $rowIds !== [];
    }

    /**
     * Delete value rows together with their translations.
     *
     * @param  list<int>  $rowIds
     */
    private function delete(array $rowIds): void
    {
        if ($rowIds === []) {
            return;
        }

        $this->transaction(function () use ($rowIds): void {
            foreach (array_chunk($rowIds, max(1, $this->bindLimit() - 1)) as $chunk) {
                $this->translationsOf($chunk)->delete();

                Eav::$entityAttributeModel::query()->whereKey($chunk)->delete();
            }
        });
    }

    /**
     * Run work in a transaction on the connection the value rows are stored on.
     */
    private function transaction(Closure $work): mixed
    {
        try {
            return $this->connection()->transaction($work);
        } finally {
            self::$writes++;
        }
    }

    private function connection(): ConnectionInterface
    {
        return (new (Eav::$entityAttributeModel))->getConnection();
    }

    /**
     * Lock entity rows until the transaction completes.
     *
     * @param  list<int|string>  $entityIds
     */
    private function lockEntities(string $entityType, array $entityIds): void
    {
        $model = Relation::getMorphedModel($entityType) ?? $entityType;

        if (! is_subclass_of($model, Model::class)) {
            return;
        }

        $entity = new $model;

        // A lock on another connection would guard nothing of this transaction.
        if ($entity->getConnectionName() !== (new (Eav::$entityAttributeModel))->getConnectionName()) {
            return;
        }

        $entity->newQueryWithoutScopes()
            ->whereKey($entityIds)
            ->lockForUpdate()
            ->toBase()
            ->get([$entity->getKeyName()]);
    }

    /**
     * Get the ids of the rows the fields are stored in, oldest first.
     *
     * @param  array<int|string, iterable<Field>>  $fieldsByEntity
     * @return array<string, list<int>> By entity and attribute.
     */
    private function storedRows(string $entityType, array $fieldsByEntity): array
    {
        $attributeIds = [];

        foreach ($fieldsByEntity as $fields) {
            foreach ($fields as $field) {
                $attributeIds[$field->attribute()->getKey()] = true;
            }
        }

        $stored = [];

        $rows = Eav::$entityAttributeModel::query()
            ->where('entity_type', $entityType)
            ->whereIn('entity_id', array_keys($fieldsByEntity))
            ->whereIn('attribute_id', array_keys($attributeIds))
            ->orderBy('id')
            ->toBase()
            ->get(['id', 'entity_id', 'attribute_id']);

        foreach ($rows as $row) {
            $stored["$row->entity_id:$row->attribute_id"][] = (int) $row->id;
        }

        return $stored;
    }

    /** @return Builder The rows an entity holds itself. */
    private function rowsOf(Attributable $entity): Builder
    {
        return Eav::$entityAttributeModel::query()
            ->where('entity_type', $entity->getEntityType())
            ->where('entity_id', $entity->getKey());
    }

    /** @param  list<int>  $rowIds */
    private function translationsOf(array $rowIds): Builder
    {
        return Eav::$entityTranslationModel::query()
            ->where('entity_type', (new (Eav::$entityAttributeModel))->getMorphClass())
            ->whereIn('entity_id', $rowIds);
    }

    /**
     * Run a bulk statement per chunk small enough for the bind limit.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  callable(list<array<string, mixed>>): mixed  $statement
     */
    private function chunked(array $rows, callable $statement): void
    {
        if ($rows === []) {
            return;
        }

        foreach (array_chunk($rows, max(1, intdiv($this->bindLimit(), count($rows[0])))) as $chunk) {
            $statement($chunk);
        }
    }

    /**
     * The configured bind limit, or the limit of the driver the values are stored with.
     */
    private function bindLimit(): int
    {
        return $this->bindLimit ?? self::BIND_LIMITS[$this->connection()->getDriverName()] ?? self::DEFAULT_BIND_LIMIT;
    }

    /** @return list<string> */
    private static function valueColumns(): array
    {
        return array_column(AttributeStorage::cases(), 'value');
    }
}
