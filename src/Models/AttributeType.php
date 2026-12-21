<?php

declare(strict_types=1);

namespace Jurager\Eav\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Jurager\Eav\Eav;
use Jurager\Eav\Events\AttributeTypeCreated;
use Jurager\Eav\Events\AttributeTypeDeleted;
use Jurager\Eav\Events\AttributeTypeUpdated;

/**
 * @property int $id
 * @property string $code
 * @property bool $localizable
 * @property bool $multiple
 * @property bool $unique
 * @property bool $filterable
 * @property bool $searchable
 * @property bool $sortable
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Attribute> $attributes
 */
class AttributeType extends Model
{
    protected $dispatchesEvents = [
        'created' => AttributeTypeCreated::class,
        'updated' => AttributeTypeUpdated::class,
        'deleted' => AttributeTypeDeleted::class,
    ];

    protected $fillable = ['code', 'localizable', 'multiple', 'unique', 'filterable', 'searchable', 'sortable'];

    /**
     * Force any flags in $data to false for capabilities this type does not support.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function constrain(array $data): array
    {
        foreach (['localizable', 'multiple', 'unique', 'filterable', 'searchable', 'sortable'] as $flag) {
            if (array_key_exists($flag, $data) && ! $this->{$flag}) {
                $data[$flag] = false;
            }
        }

        return $data;
    }

    public function attributes(): HasMany
    {
        return $this->hasMany(Eav::$attributeModel, 'attribute_type_id');
    }

    protected function casts(): array
    {
        return [
            'localizable' => 'boolean',
            'multiple' => 'boolean',
            'unique' => 'boolean',
            'filterable' => 'boolean',
            'searchable' => 'boolean',
            'sortable' => 'boolean',
        ];
    }
}
