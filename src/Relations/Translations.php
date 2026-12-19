<?php

declare(strict_types=1);

namespace Jurager\Eav\Relations;

use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * Locales of a model with its labels in the pivot.
 */
class Translations extends MorphToMany
{
    /**
     * Move the pivot columns of each locale to a copy of one blank pivot.
     */
    protected function hydratePivotRelation(array $models)
    {
        // Laravel itself links the models back to each pivot when asked to.
        if (isset($this->declaringInverseRelationship) || isset($this->relatedInverseRelationship)) {
            parent::hydratePivotRelation($models);

            return;
        }

        $blank = null;
        $columns = [];

        foreach ($models as $locale) {
            $attributes = $locale->getAttributes();

            if ($blank === null) {
                foreach (array_keys($attributes) as $column) {
                    if (str_starts_with($column, 'pivot_')) {
                        $columns[$column] = substr($column, 6);
                    }
                }
            }

            $label = [$this->morphType => $this->morphClass];

            foreach ($columns as $column => $name) {
                $label[$name] = $attributes[$column];
            }

            $pivot = clone ($blank ??= $this->newExistingPivot($label));
            $pivot->setRawAttributes($label, true);

            $locale->setRawAttributes(array_diff_key($attributes, $columns), true);
            $locale->setRelation($this->accessor, $pivot);
        }
    }
}
