<?php

declare(strict_types=1);

namespace Jurager\Eav\Filterable;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Jurager\Eav\Eav;
use Jurager\Eav\Registries\LocaleRegistry;
use Jurager\Filterable\Contracts\SortResolver;

class TranslationSortResolver implements SortResolver
{
    public function __construct(private readonly LocaleRegistry $locales) {}

    /**
     * Sort by the translated label of the queried model.
     */
    public function sort(Builder $query, string $field, string $direction, array $context): bool
    {
        $model = $query->getModel();

        if ($field !== 'translations.label' || ! $model->isRelation('translations')) {
            return false;
        }

        $relation = $model->translations();

        if (! $relation instanceof MorphToMany || $relation->getTable() !== (new Eav::$entityTranslationModel)->getTable()) {
            return false;
        }

        $query->orderBy($this->labels($model->getMorphClass())->whereColumn('_et.entity_id', $model->getQualifiedKeyName()), $direction);

        return true;
    }

    /**
     * Query of one label per translated model of a type, in the active locale when there is one.
     */
    public function labels(string $entityType): Builder
    {
        return Eav::$entityTranslationModel::query()
            ->from((new Eav::$entityTranslationModel)->getTable().' as _et')
            ->where('_et.entity_type', $entityType)
            ->when($this->locales->preferred(), static fn (Builder $query, int $localeId) => $query->where('_et.locale_id', $localeId))
            ->orderBy('_et.locale_id')
            ->limit(1)
            ->select('_et.label');
    }
}
