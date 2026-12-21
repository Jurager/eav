<?php

declare(strict_types=1);

namespace Jurager\Eav\Schema\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Jurager\Eav\Eav;
use Jurager\Eav\Events\AttributeGroupCreated;
use Jurager\Eav\Events\AttributeGroupDeleted;
use Jurager\Eav\Events\AttributeGroupUpdated;
use Jurager\Eav\Models\AttributeGroup;

/** @extends Repository<AttributeGroup> */
class GroupRepository extends Repository
{
    protected const string CREATED = AttributeGroupCreated::class;

    protected const string UPDATED = AttributeGroupUpdated::class;

    protected const string DELETED = AttributeGroupDeleted::class;

    public function create(array $data): Model
    {
        $data['sort'] ??= (int) $this->query()->max('sort') + 1;

        return parent::create($data);
    }

    /**
     * Assign attributes to a group.
     */
    public function attach(AttributeGroup $group, array $attributeIds): void
    {
        Eav::$attributeModel::query()->whereKey($attributeIds)->update(['attribute_group_id' => $group->id]);

        // A bulk update fires no model events.
        $this->sync->clear();

        $this->events->dispatch(new AttributeGroupUpdated($group));
    }

    protected function query(): Builder
    {
        return Eav::$attributeGroupModel::query();
    }

    protected function siblings(Model $model): Builder
    {
        return $this->query();
    }
}
