<?php

declare(strict_types=1);

namespace Jurager\Eav\Schema\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Jurager\Eav\Eav;
use Jurager\Eav\Events\AttributeEnumCreated;
use Jurager\Eav\Events\AttributeEnumDeleted;
use Jurager\Eav\Events\AttributeEnumUpdated;
use Jurager\Eav\Models\AttributeEnum;

/** @extends Repository<AttributeEnum> */
class EnumRepository extends Repository
{
    protected const string CREATED = AttributeEnumCreated::class;

    protected const string UPDATED = AttributeEnumUpdated::class;

    protected const string DELETED = AttributeEnumDeleted::class;

    /**
     * Create the options an attribute does not have by code, and update the sort of the rest.
     *
     * @return Collection<string, AttributeEnum> Keyed by "attribute_id:code".
     */
    public function batch(array $optionsData, bool $fireEvents = true): Collection
    {
        if ($optionsData === []) {
            return collect();
        }

        $now = now();
        $key = static fn (array|AttributeEnum $option): string => "{$option['attribute_id']}:{$option['code']}";
        $options = collect($optionsData)->keyBy($key);
        $stored = $this->query()->whereIn('attribute_id', $options->pluck('attribute_id')->unique()->values());

        // Read before the upsert to tell created options from updated ones afterwards.
        $existing = $fireEvents ? (clone $stored)->get(['attribute_id', 'code'])->toBase()->keyBy($key) : null;

        $saved = $this->transaction(function () use ($options, $stored, $key, $now): Collection {
            foreach ($options->chunk(1000) as $chunk) {
                $this->query()->upsert($chunk->map(static fn (array $option): array => [
                    'attribute_id' => $option['attribute_id'],
                    'code' => $option['code'],
                    'sort' => $option['sort'] ?? 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all(), ['attribute_id', 'code'], ['sort', 'updated_at']);
            }

            $saved = $stored->get()->toBase()->keyBy($key)->intersectByKeys($options);

            // Clears the cached schema, too: an upsert fires no model events.
            $this->translations->batch($saved->map(static fn (AttributeEnum $enum, string $key): array => [$enum, $options[$key]['translations'] ?? []]), $now);

            return $saved;
        });

        if ($fireEvents) {
            $saved->each(fn (AttributeEnum $enum, string $key) => $this->events->dispatch(
                $existing->has($key) ? new AttributeEnumUpdated($enum) : new AttributeEnumCreated($enum)
            ));
        }

        return $saved;
    }

    protected function query(): Builder
    {
        return Eav::$attributeEnumModel::query();
    }

    protected function siblings(Model $model): Builder
    {
        return $this->query()->where('attribute_id', $model->getAttribute('attribute_id'));
    }
}
