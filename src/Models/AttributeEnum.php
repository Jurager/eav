<?php

declare(strict_types=1);

namespace Jurager\Eav\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Carbon;
use Jurager\Eav\Eav;
use Jurager\Eav\Models\Concerns\ReadsStoredColumns;
use Jurager\Eav\Relations\Concerns\HasTranslationRelations;

/**
 * @property int $id
 * @property int $attribute_id
 * @property string $code
 * @property int $sort
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Attribute|null $attribute
 * @property-read Collection<int, Locale> $translations
 */
class AttributeEnum extends Model
{
    use HasTranslationRelations;
    use ReadsStoredColumns;

    protected $fillable = ['attribute_id', 'code', 'sort'];

    protected static function booted(): void
    {
        static::deleting(static function (AttributeEnum $enum) {
            $enum->translations()->detach();
        });
    }

    /**
     * Scope a query to display order: by position, then creation.
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy($this->qualifyColumn('sort'))->orderBy($this->getQualifiedKeyName());
    }

    public function translations(): MorphToMany
    {
        return $this->morphToTranslations()->withTimestamps();
    }

    public function attribute(): BelongsTo
    {
        return $this->belongsTo(Eav::$attributeModel, 'attribute_id');
    }

    public function label(int $localeId): ?string
    {
        // Cast: drivers without native types (MySQL with emulated prepares) return the id as a string.
        return $this->translations
            ->first(fn ($t) => (int) $t->pivot->getAttribute('locale_id') === $localeId)
            ?->pivot
            ?->label;
    }

    /**
     * Restrict enum options to those actually selected by the given entities.
     *
     * @param  Builder  $entities  Entity query, kept as a subquery so ids are never materialised.
     */
    public function scopeUsedBy(Builder $query, Builder $entities): Builder
    {
        $enum = $query->getModel();
        $valuesClass = Eav::$entityAttributeModel;
        $values = new $valuesClass;

        return $query->whereExists(
            fn ($sub) => $sub
                ->from($values->getTable())
                ->whereColumn($values->qualifyColumn('value_integer'), $enum->getQualifiedKeyName())
                ->whereColumn($values->qualifyColumn('attribute_id'), $enum->qualifyColumn('attribute_id'))
                ->where($values->qualifyColumn('entity_type'), $entities->getModel()->getMorphClass())
                ->whereIn(
                    $values->qualifyColumn('entity_id'),
                    // Cloned because the select would otherwise narrow the caller's own query
                    $entities->clone()->select($entities->getModel()->getQualifiedKeyName())
                )
        );
    }
}
