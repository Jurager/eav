<?php

declare(strict_types=1);

namespace Jurager\Eav\Schema\Repositories;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Jurager\Eav\Attributes\ValueWriter;
use Jurager\Eav\Eav;
use Jurager\Eav\Events\AttributeCreated;
use Jurager\Eav\Events\AttributeDeleted;
use Jurager\Eav\Events\AttributeUpdated;
use Jurager\Eav\Exceptions\FluentBuilderException;
use Jurager\Eav\Models\Attribute;
use Jurager\Eav\Schema\SchemaSynchronizer;
use Jurager\Eav\Translation\TranslationRepository;

/** @extends Repository<Attribute> */
class AttributeRepository extends Repository
{
    protected const string CREATED = AttributeCreated::class;

    protected const string UPDATED = AttributeUpdated::class;

    protected const string DELETED = AttributeDeleted::class;

    public function __construct(
        TranslationRepository $translations,
        Dispatcher $events,
        SchemaSynchronizer $sync,
        private readonly ValueWriter $values,
    ) {
        parent::__construct($translations, $events, $sync);
    }

    /**
     * Find the attribute by code and add the entity types to it, or create it.
     */
    public function findOrCreate(array $data): Attribute
    {
        $attribute = $this->query()->where('code', $data['code'])->first();

        if ($attribute === null) {
            return $this->create($data);
        }

        $this->saveTranslations($attribute, $data);

        $missing = array_diff($data['entity_types'], $this->sync->entityTypes($attribute));

        if ($missing !== []) {
            $this->addEntityTypes([[$attribute, $missing]]);
            $this->sync->refresh($attribute->unsetRelation('entityTypes'));
        }

        return $attribute;
    }

    /**
     * Create an attribute applicable to the given entity types.
     */
    public function create(array $data): Model
    {
        if (($data['entity_types'] ?? []) === []) {
            throw FluentBuilderException::missingEntityType((string) ($data['code'] ?? ''));
        }

        $data = $this->constrain($data, $data['attribute_type_id'] ?? null);
        $data['sort'] ??= $this->maxSort($data['attribute_group_id'] ?? null) + 1;

        $attribute = $this->transaction(function () use ($data): Attribute {
            $attribute = $this->query()->create($data);
            $this->addEntityTypes([[$attribute, $data['entity_types']]]);
            $this->saveTranslations($attribute, $data);

            return $attribute->unsetRelation('entityTypes');
        });

        // The observer ran before the entity types were there to refresh.
        $this->sync->refresh($attribute);

        $this->events->dispatch(new AttributeCreated($attribute));

        return $attribute;
    }

    /**
     * Update an attribute, replacing its entity types when some are given; types left out lose their values.
     */
    public function update(Model $model, array $data): Model
    {
        $entityTypes = array_key_exists('entity_types', $data) ? array_unique($data['entity_types']) : null;

        if ($entityTypes === []) {
            throw FluentBuilderException::missingEntityType($model->code);
        }

        $data = $this->constrain($data, $data['attribute_type_id'] ?? $model->attribute_type_id);

        // Read from the database: the given instance may predate types attached elsewhere.
        $previous = $entityTypes !== null ? $this->sync->entityTypes($model) : [];

        $this->transaction(function () use ($model, $data, $entityTypes, $previous): void {
            $model->update($data);
            $this->saveTranslations($model, $data);

            if ($entityTypes === null) {
                return;
            }

            $removed = array_values(array_diff($previous, $entityTypes));

            if ($removed !== []) {
                $model->entityTypes()->whereIn('entity_type', $removed)->delete();
                $this->values->prune($model->getKey(), $removed);
            }

            $this->addEntityTypes([[$model, array_diff($entityTypes, $previous)]]);
            $model->unsetRelation('entityTypes');
        });

        if ($entityTypes !== null) {
            // A type that stopped using the attribute drops it from its index, too.
            $this->sync->refresh($model, entityTypes: [...$previous, ...$entityTypes]);
        }

        $this->events->dispatch(new AttributeUpdated($model->fresh()));

        return $model;
    }

    /**
     * Create many attributes in a single batch — for imports, not one-off seeding.
     *
     * @return Collection<string, Attribute> Keyed by code.
     */
    public function batch(array $attributesData, bool $fireEvents = true): Collection
    {
        if ($attributesData === []) {
            return collect();
        }

        $types = Eav::$attributeTypeModel::query()->findMany(array_unique(array_column($attributesData, 'attribute_type_id')))->getDictionary();
        $now = now();
        $sort = [];
        $rows = [];

        foreach ($attributesData as $data) {
            $data = isset($types[$data['attribute_type_id']]) ? $types[$data['attribute_type_id']]->constrain($data) : $data;

            if (! isset($data['sort'])) {
                $groupId = $data['attribute_group_id'] ?? null;
                $data['sort'] = $sort[(string) $groupId] = ($sort[(string) $groupId] ?? $this->maxSort($groupId)) + 1;
            }

            unset($data['translations'], $data['entity_types']);

            $row = $this->query()->newModelInstance()->forceFill([...$data, 'created_at' => $now, 'updated_at' => $now])->getAttributes();

            // One statement inserts the same columns for every row.
            $rows[implode(',', array_keys($row))][] = $row;
        }

        $given = array_column($attributesData, null, 'code');

        $created = $this->transaction(function () use ($rows, $given, $now): Collection {
            foreach ($rows as $alike) {
                foreach (array_chunk($alike, 500) as $chunk) {
                    $this->query()->insert($chunk);
                }
            }

            // Codes are unique, so they name exactly the rows just inserted.
            $created = $this->query()->without('entityTypes')->whereIn('code', array_keys($given))->get()->keyBy('code');

            $this->addEntityTypes($created->map(static fn (Attribute $attribute): array => [$attribute, $given[$attribute->code]['entity_types'] ?? []]));
            $this->translations->batch($created->map(static fn (Attribute $attribute): array => [$attribute, $given[$attribute->code]['translations'] ?? []]), $now);

            return $created->load('entityTypes');
        });

        // The rows were inserted without model events.
        $this->sync->clear();

        foreach ($created as $attribute) {
            if ($fireEvents) {
                $this->events->dispatch(new AttributeCreated($attribute));
            }

            $this->sync->index($attribute, $attribute->applicableEntityTypes());
        }

        return $created;
    }

    protected function query(): Builder
    {
        return Eav::$attributeModel::query();
    }

    /**
     * Attributes are sorted within their group, or among the ungrouped; entity types play no part.
     */
    protected function siblings(Model $model): Builder
    {
        return $this->query()->where('attribute_group_id', $model->getAttribute('attribute_group_id'));
    }

    /**
     * Turn off the features the attribute type does not support.
     */
    private function constrain(array $data, int|string|null $typeId): array
    {
        return Eav::$attributeTypeModel::query()->findOrFail($typeId)->constrain($data);
    }

    private function maxSort(int|string|null $groupId): int
    {
        return (int) $this->query()->where('attribute_group_id', $groupId)->max('sort');
    }

    /**
     * Make attributes applicable to entity types they are not applicable to yet.
     *
     * @param  iterable<array{Attribute, array<string>}>  $added
     */
    private function addEntityTypes(iterable $added): void
    {
        $now = now();
        $rows = [];

        foreach ($added as [$attribute, $entityTypes]) {
            foreach (array_unique($entityTypes) as $entityType) {
                $rows[] = ['attribute_id' => $attribute->getKey(), 'entity_type' => $entityType, 'created_at' => $now, 'updated_at' => $now];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            Eav::$attributeEntityTypeModel::query()->insert($chunk);
        }
    }
}
