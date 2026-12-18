<?php

declare(strict_types=1);

namespace Jurager\Eav\Schema\Repositories;

use Jurager\Eav\Eav;
use Jurager\Eav\Events\AttributeGroupCreated;
use Jurager\Eav\Events\AttributeGroupDeleted;
use Jurager\Eav\Events\AttributeGroupUpdated;
use Jurager\Eav\Models\AttributeGroup;

class GroupRepository extends Repository
{
    /**
     * Find an attribute group by ID.
     */
    public function find(int $id): AttributeGroup
    {
        /** @var AttributeGroup */
        return $this->query()->findOrFail($id);
    }

    /**
     * Create a new attribute group.
     */
    public function create(array $data): AttributeGroup
    {
        $translations = $this->extractTranslations($data);
        $data['sort'] ??= (int) $this->query()->max('sort') + 1;

        /** @var AttributeGroup $group */
        $group = $this->createRecord(fn () => $this->query()->create($data), $translations);

        $this->events->dispatch(new AttributeGroupCreated($group));

        return $group;
    }

    /**
     * Update an existing attribute group.
     */
    public function update(AttributeGroup $group, array $data): AttributeGroup
    {
        $translations = $this->extractTranslations($data);

        /** @var AttributeGroup $group */
        $group = $this->updateRecord($group, $data, $translations);

        $this->events->dispatch(new AttributeGroupUpdated($group->fresh()));

        return $group;
    }

    /**
     * Delete an attribute group.
     */
    public function delete(AttributeGroup $group): void
    {
        $this->events->dispatch(new AttributeGroupDeleted($this->deleteRecord($group)));
    }

    /**
     * Sort a group within the collection.
     */
    public function sort(AttributeGroup $group, int $position): AttributeGroup
    {
        $all = $this->query()
            ->orderBy('sort')
            ->orderBy('id')
            ->get();

        $this->applySort($this->reorder($all, $group->id, $position));

        $group = $group->fresh();

        $this->events->dispatch(new AttributeGroupUpdated($group));

        return $group;
    }

    /**
     * Assign attributes to a group.
     */
    public function attach(AttributeGroup $group, array $attributeIds): void
    {
        $attributes = Eav::$attributeModel::query()->whereKey($attributeIds)->get();

        // A bulk update fires no model events, so the cached definitions are refreshed here.
        Eav::$attributeModel::query()->whereKey($attributeIds)->update(['attribute_group_id' => $group->id]);

        $this->sync->forget($attributes->flatMap(fn ($attribute) => $attribute->applicableEntityTypes())->all());

        $this->events->dispatch(new AttributeGroupUpdated($group));
    }

    /**
     * Get the model class.
     */
    protected function modelClass(): string
    {
        return Eav::$attributeGroupModel;
    }
}
