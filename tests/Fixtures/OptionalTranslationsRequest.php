<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Fixtures;

use Illuminate\Foundation\Http\FormRequest;
use Jurager\Eav\Concerns\HasTranslationRules;

/**
 * A form request whose translations may be left out.
 */
class OptionalTranslationsRequest extends FormRequest
{
    use HasTranslationRules;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->translationRules(required: false);
    }
}
