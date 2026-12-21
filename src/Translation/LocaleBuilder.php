<?php

declare(strict_types=1);

namespace Jurager\Eav\Translation;

use Illuminate\Support\Fluent;
use Jurager\Eav\Eav;
use Jurager\Eav\Exceptions\FluentBuilderException;
use Jurager\Eav\Models\Locale;

/**
 * Fluent builder for a single locale definition.
 *
 * @method $this name(string $name)
 */
class LocaleBuilder extends Fluent
{
    public function __construct(private readonly Locale|string $subject)
    {
        parent::__construct();
    }

    /**
     * Persist a new locale. Requires the builder to have been constructed with a code.
     */
    public function create(): Locale
    {
        if (! is_string($this->subject)) {
            throw FluentBuilderException::cannotCreateFromExisting();
        }

        return Eav::$localeModel::query()->create(['code' => $this->subject, ...$this->toArray()]);
    }

    /**
     * Apply the queued changes to an existing locale.
     */
    public function update(): Locale
    {
        $locale = $this->existing();
        $locale->update($this->toArray());

        return $locale;
    }

    /**
     * Delete the locale.
     */
    public function delete(): void
    {
        $this->existing()->delete();
    }

    /**
     * Get the locale the builder was constructed with, or fail.
     */
    private function existing(): Locale
    {
        return $this->subject instanceof Locale
            ? $this->subject
            : throw FluentBuilderException::cannotUpdateWithoutExisting();
    }
}
