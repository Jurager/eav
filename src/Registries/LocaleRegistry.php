<?php

declare(strict_types=1);

namespace Jurager\Eav\Registries;

use Illuminate\Support\Collection;
use Jurager\Eav\Eav;
use Jurager\Eav\Exceptions\InvalidConfigurationException;
use Jurager\Eav\Models\Scopes\ActiveLocaleScope;

class LocaleRegistry
{
    /** @var list<string>|null Locales the current request is narrowed to. */
    private ?array $active = null;

    public function __construct(private readonly SchemaCache $cache) {}

    /**
     * Get the codes of all locales, keyed by ID.
     *
     * @return Collection<int, string>
     */
    public function all(): Collection
    {
        return $this->cache->shared('locales', static fn (): Collection => Eav::$localeModel::query()
            ->withoutGlobalScope(ActiveLocaleScope::class)
            ->pluck('code', 'id'));
    }

    /**
     * Get the IDs of all locales.
     *
     * @return list<int>
     */
    public function ids(): array
    {
        return $this->all()->keys()->all();
    }

    /**
     * Get the codes of all locales.
     *
     * @return list<string>
     */
    public function codes(): array
    {
        return $this->all()->values()->all();
    }

    /**
     * Determine if the locale exists by ID.
     */
    public function has(int $id): bool
    {
        return $this->all()->has($id);
    }

    /**
     * Get the locale code by ID.
     */
    public function code(int $id): ?string
    {
        return $this->all()->get($id);
    }

    /**
     * Find a locale ID by its code.
     */
    public function find(string $code): ?int
    {
        $id = $this->all()->search($code);

        return $id === false ? null : $id;
    }

    /**
     * Find a locale ID by its code, falling back to the application locale.
     */
    public function resolve(?string $code = null): int
    {
        return ($code !== null ? $this->find($code) : null) ?? $this->default();
    }

    /**
     * Get the ID of the first known active locale, falling back to the current and the configured application locale.
     */
    public function current(): int
    {
        foreach ($this->active ?? [] as $code) {
            if (($id = $this->find($code)) !== null) {
                return $id;
            }
        }

        return $this->resolve(app()->getLocale());
    }

    /**
     * Get the ID of the application locale (`app.locale`).
     */
    public function default(): int
    {
        $code = (string) config('app.locale', 'en');

        return $this->find($code) ?? throw InvalidConfigurationException::localeNotFound($code);
    }

    /**
     * Get the ID labels are sorted by: the first active locale, or null for any.
     */
    public function preferred(): ?int
    {
        return empty($this->active) ? null : $this->find($this->active[0]);
    }

    /**
     * Narrow translations and attribute values to the given locales.
     *
     * @param  list<string>  $codes
     */
    public function set(array $codes): void
    {
        $this->active = $codes;
    }

    /**
     * Get the locales the request is narrowed to.
     *
     * @return list<string>|null
     */
    public function get(): ?array
    {
        return $this->active;
    }
}
