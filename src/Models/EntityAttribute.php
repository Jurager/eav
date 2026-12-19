<?php

declare(strict_types=1);

namespace Jurager\Eav\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Carbon;
use Jurager\Eav\Contracts\Attributable;
use Jurager\Eav\Eav;
use Jurager\Eav\Enums\AttributeStorage;
use Jurager\Eav\Enums\HeldBy;
use Jurager\Eav\Fields\Field;
use Jurager\Eav\Fields\FieldFactory;
use Jurager\Eav\Models\Concerns\CopiesBlankInstance;
use Jurager\Eav\Models\Concerns\ReadsStoredColumns;
use Jurager\Eav\Registries\AttributeRegistry;
use Jurager\Eav\Relations\BelongsToAttribute;
use Jurager\Eav\Relations\BelongsToScoped;
use Jurager\Eav\Relations\Concerns\HasScopedRelations;
use Jurager\Eav\Relations\Concerns\HasTranslationRelations;

/**
 * @property int $id
 * @property int $entity_id
 * @property string $entity_type
 * @property int $attribute_id
 * @property string|null $value_text
 * @property string|null $value_long
 * @property int|null $value_integer
 * @property float|null $value_float
 * @property bool|null $value_boolean
 * @property string|null $value_date
 * @property string|null $value_datetime
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $entity
 * @property-read Attribute|null $attribute
 * @property-read AttributeEnum|null $enum
 * @property-read Collection<int, Locale> $translations
 */
class EntityAttribute extends Model
{
    use CopiesBlankInstance {
        newFromBuilder as private copyBlank;
    }
    use HasScopedRelations;
    use HasTranslationRelations;
    use ReadsStoredColumns;

    protected $table = 'entity_attribute';

    protected $hidden = ['entity'];

    protected $fillable = [
        'entity_id', 'entity_type', 'attribute_id',
        'value_text', 'value_long', 'value_integer', 'value_float',
        'value_boolean', 'value_date', 'value_datetime',
    ];

    protected function casts(): array
    {
        return [
            'value_boolean' => 'boolean',
            'value_date' => 'date',
            'value_datetime' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (EntityAttribute $entityAttribute) {
            $entityAttribute->translations()->detach();
        });
    }

    /**
     * Give a stored row its definition when the registry knows it.
     */
    public function newFromBuilder($attributes = [], $connection = null)
    {
        $value = $this->copyBlank($attributes, $connection);
        $entityType = $value->attributes['entity_type'] ?? null;
        $attributeId = $value->attributes['attribute_id'] ?? null;

        if ($entityType !== null && $attributeId !== null && ($attribute = app(AttributeRegistry::class)->cached($entityType, (int) $attributeId)) !== null) {
            $value->setRelation('attribute', $attribute);
        }

        return $value;
    }

    /**
     * Scope the rows an entity reads: its own values, plus the ones a variant inherits.
     */
    public function scopeForEntity(Builder $query, Attributable $entity): Builder
    {
        $query->where('entity_type', $entity->getEntityType());

        $parent = $entity->attributeParent();

        if ($parent === null) {
            return $query->where('entity_id', $entity->getKey());
        }

        $heldByVariant = static fn (Builder $attribute) => $attribute->whereHeldBy(HeldBy::Variant);

        $own = static::query()
            ->select('attribute_id')
            ->where('entity_type', $entity->getEntityType())
            ->where('entity_id', $entity->getKey())
            ->whereHasValue()
            ->whereHas('attribute', $heldByVariant);

        return $query->where(fn (Builder $rows) => $rows
            ->where(fn (Builder $ownRow) => $ownRow->where('entity_id', $entity->getKey())
                ->whereHasValue()
                ->whereHas('attribute', $heldByVariant))
            ->orWhere(fn (Builder $inherited) => $inherited
                ->where('entity_id', $parent->getKey())
                ->whereNotIn('attribute_id', $own)
                ->whereHas('attribute', static fn (Builder $attribute) => $attribute->whereInheritable())));
    }

    /**
     * Scope to rows that carry a real stored value — a scalar column, or at least one translation.
     */
    public function scopeWhereHasValue(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereAny(array_column(AttributeStorage::cases(), 'value'), '!=', null)
            ->orWhereHas('translations'));
    }

    /**
     * Whether this row carries a real stored value — a scalar column, or at least one translation.
     */
    public function hasValue(): bool
    {
        foreach (AttributeStorage::cases() as $column) {
            if ($this->getAttribute($column->value) !== null) {
                return true;
            }
        }

        // Without autoloading, translations that are not loaded would cost a query per row: assume filled.
        if (! $this->relationLoaded('translations') && ! $this->hasRelationAutoloadCallback()) {
            return true;
        }

        return $this->translations->isNotEmpty();
    }

    public function attribute(): BelongsTo
    {
        $related = $this->newRelatedInstance(Eav::$attributeModel);

        return new BelongsToAttribute($related->newQuery(), $this, 'attribute_id', $related->getKeyName(), 'attribute');
    }

    public function entity(): MorphTo
    {
        return $this->morphTo();
    }

    public function field(): Field
    {
        return app(FieldFactory::class)->make($this->attribute);
    }

    /**
     * Resolve a stored value through its field type and actual owning entity.
     */
    public function resolveValue(): mixed
    {
        $field = $this->field();
        $raw = $field->read($this);

        if ($raw === null) {
            return null;
        }

        $owner = $this->entity;

        return $field->resolve($raw, $owner instanceof Attributable ? $owner : null);
    }

    public function enum(): BelongsToScoped
    {
        return $this->belongsToScoped(Eav::$attributeEnumModel, 'value_integer', 'attribute_id');
    }

    public function translations(): MorphToMany
    {
        return $this->morphToTranslations(['id', 'label', 'created_at', 'updated_at']);
    }
}
