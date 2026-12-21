<?php

declare(strict_types=1);

namespace Jurager\Eav\Translation\Concerns;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;
use Jurager\Eav\Exceptions\FluentBuilderException;

/**
 * Queue translated labels on a builder that has the locale registry in `$locales`.
 */
trait QueuesLabels
{
    /** @var list<array{locale_id: int, label: string, short_name?: string, hint?: string, placeholder?: string}> */
    protected array $translations = [];

    /**
     * Queue a translated label for the given locale code.
     */
    public function label(string $label, string $locale): static
    {
        $localeId = $this->locales->find($locale) ?? throw FluentBuilderException::unknownLocale($locale);

        $this->translations[] = ['locale_id' => $localeId, 'label' => $label];

        return $this;
    }

    /**
     * Queue the label of every locale whose lang files have the key, without falling back to another locale.
     *
     * The value is the label, or an array of `label` with optional `short_name`, `hint` and `placeholder`.
     */
    public function labels(string $key): static
    {
        foreach ($this->locales->all() as $localeId => $locale) {
            if (! Lang::hasForLocale($key, $locale)) {
                continue;
            }

            $value = Lang::get($key, [], $locale);
            $translation = is_array($value) ? Arr::only($value, ['label', 'short_name', 'hint', 'placeholder']) : ['label' => $value];

            $this->translations[] = ['locale_id' => $localeId, ...$translation];
        }

        return $this;
    }
}
