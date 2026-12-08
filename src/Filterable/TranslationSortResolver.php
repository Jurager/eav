<?php

declare(strict_types=1);

namespace Jurager\Eav\Filterable;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Jurager\Eav\Eav;
use Jurager\Eav\Registries\LocaleRegistry;
use Jurager\Filterable\Contracts\SortResolver;

class TranslationSortResolver implements SortResolver
{
    public function __construct(private readonly LocaleRegistry $locales) {}

    /**
     * Resolve sort order by the translated label of a model.
     */
    public function resolve(object $query, string $field, string $direction, Model $model, array $context = []): bool
    {
        if (! $query instanceof Builder || $field !== 'translations.label' || ! $model->isRelation('translations')) {
            return false;
        }

        $translationsClass = Eav::$entityTranslationModel;
        $translations = new $translationsClass;
        $relation = $model->translations();

        if (! $relation instanceof MorphToMany || $relation->getTable() !== $translations->getTable()) {
            return false;
        }

        $codes = $this->locales->get();
        $localeId = empty($codes) ? null : $this->locales->find($codes[0]);

        $subquery = $translations->newQuery()
            ->whereColumn($translations->qualifyColumn('entity_id'), $model->getQualifiedKeyName())
            ->where($translations->qualifyColumn('entity_type'), $model->getMorphClass())
            ->when($localeId !== null, fn (Builder $q) => $q->where('locale_id', $localeId))
            ->orderBy('locale_id')
            ->limit(1)
            ->select('label');

        $query->orderBy($subquery, $direction);

        return true;
    }
}
