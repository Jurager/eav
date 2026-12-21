<?php

declare(strict_types=1);

namespace Jurager\Eav\Filterable;

use Illuminate\Database\Eloquent\Builder;
use Jurager\Eav\Contracts\Attributable;
use Jurager\Eav\Eav;
use Jurager\Eav\Fields\FieldFactory;
use Jurager\Eav\Registries\AttributeRegistry;
use Jurager\Filterable\Contracts\SortResolver;

class AttributeSortResolver implements SortResolver
{
    public function __construct(
        private readonly AttributeRegistry $attributes,
        private readonly FieldFactory $fields,
        private readonly TranslationSortResolver $translations,
    ) {}

    /**
     * Sort by an attribute of the queried entity.
     */
    public function sort(Builder $query, string $field, string $direction, array $context): bool
    {
        $model = $query->getModel();
        $attribute = $model instanceof Attributable ? $this->attributes->find($model->getEntityType(), $field) : null;

        // Not an attribute of this entity, or one the query may not be sorted by — leave the field to the remaining resolvers.
        if ($attribute === null || (method_exists($model, 'isFilterableBy') && ! $model->isFilterableBy($attribute))) {
            return false;
        }

        $values = new Eav::$entityAttributeModel;
        $table = $values->getTable().' as _ea';
        $ofEntity = static fn (Builder $rows): Builder => $rows
            ->whereColumn('_ea.entity_id', $model->getQualifiedKeyName())
            ->where('_ea.entity_type', $model->getEntityType())
            ->where('_ea.attribute_id', $attribute->getKey());

        $field = $this->fields->make($attribute);

        $query->orderBy($field->isLocalizable()
            ? $this->translations->labels($values->getMorphClass())->join($table, '_ea.id', '=', '_et.entity_id')->reorder('_ea.id')->orderBy('_et.locale_id')->where($ofEntity)
            : $values->newQuery()->from($table)->select('_ea.'.$field->column()->value)->orderBy('_ea.id')->limit(1)->where($ofEntity), $direction);

        return true;
    }
}
