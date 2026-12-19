<?php

declare(strict_types=1);

namespace Jurager\Eav\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Jurager\Eav\Models\Concerns\CopiesBlankInstance;
use Jurager\Eav\Models\Concerns\ReadsStoredColumns;
use Jurager\Eav\Models\Scopes\ActiveLocaleScope;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Locale extends Model
{
    use CopiesBlankInstance;
    use ReadsStoredColumns;

    protected $fillable = ['code', 'name'];

    protected static function booted(): void
    {
        static::addGlobalScope(new ActiveLocaleScope);
    }
}
