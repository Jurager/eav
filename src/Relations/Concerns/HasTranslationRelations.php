<?php

declare(strict_types=1);

namespace Jurager\Eav\Relations\Concerns;

use Jurager\Eav\Eav;
use Jurager\Eav\Relations\Translations;

trait HasTranslationRelations
{
    /**
     * Define the relation to the locales a model has labels in.
     *
     * @param  list<string>  $columns  Pivot columns read besides the keys.
     */
    protected function morphToTranslations(array $columns = ['id', 'label', 'params']): Translations
    {
        $locale = $this->newRelatedInstance(Eav::$localeModel);

        return (new Translations(
            $locale->newQuery(),
            $this,
            'entity',
            'entity_translations',
            'entity_id',
            $locale->getForeignKey(),
            $this->getKeyName(),
            $locale->getKeyName(),
            'translations',
        ))->using(Eav::$entityTranslationModel)->withPivot($columns);
    }
}
