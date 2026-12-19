<?php

declare(strict_types=1);

namespace Jurager\Eav\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Support\Carbon;
use Jurager\Eav\Eav;
use Jurager\Eav\Models\Concerns\ReadsStoredColumns;

/**
 * @property int $id
 * @property int $entity_id
 * @property string $entity_type
 * @property int $locale_id
 * @property string $label
 * @property array $params
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Locale|null $locale
 */
class EntityTranslation extends MorphPivot
{
    use ReadsStoredColumns;

    public $incrementing = true;

    protected $table = 'entity_translations';

    protected $fillable = [
        'entity_id', 'entity_type', 'locale_id', 'label', 'params',
    ];

    public function locale(): BelongsTo
    {
        return $this->belongsTo(Eav::$localeModel, 'locale_id');
    }

    protected function casts(): array
    {
        return [
            'params' => 'array',
        ];
    }
}
