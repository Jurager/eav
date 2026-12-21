<?php

declare(strict_types=1);

namespace Jurager\Eav\Registries;

use ArrayObject;
use Illuminate\Support\Collection;
use Jurager\Eav\Eav;
use Jurager\Eav\Models\AttributeEnum;
use Jurager\Eav\Models\Scopes\ActiveLocaleScope;

/**
 * Options of select attributes with their labels in every locale.
 */
class EnumRegistry
{
    /** @var array<int, true> Attributes whose options were announced but not read yet, by ID. */
    private array $expected = [];

    public function __construct(private readonly SchemaCache $cache) {}

    /**
     * Announce that the options of an attribute may be needed: the next read takes them along.
     */
    public function expect(int $attributeId): void
    {
        $this->expected[$attributeId] = true;
    }

    /**
     * Get the options of an attribute in display order, keyed by ID.
     *
     * @return Collection<int, AttributeEnum>
     */
    public function all(int $attributeId): Collection
    {
        return $this->options($attributeId)['all'];
    }

    /**
     * Find an option of an attribute by its ID.
     */
    public function find(int $attributeId, int $id): ?AttributeEnum
    {
        return $this->all($attributeId)->get($id);
    }

    /**
     * Find an option of an attribute by its code.
     */
    public function findByCode(int $attributeId, string $code): ?AttributeEnum
    {
        return $this->options($attributeId)['codes']->get($code);
    }

    /**
     * Turn the code of an option into its ID, leaving numbers and blank values as they are; null for an unknown code.
     */
    public function coerce(int $attributeId, mixed $value): mixed
    {
        if ($value === null || $value === '' || is_numeric($value)) {
            return $value;
        }

        return is_string($value) ? $this->findByCode($attributeId, $value)?->id : null;
    }

    /** @return array{all: Collection<int, AttributeEnum>, codes: Collection<string, AttributeEnum>} */
    private function options(int $attributeId): array
    {
        /** @var ArrayObject<int, array{all: Collection, codes: Collection}> $known */
        $known = $this->cache->shared('enums', static fn (): ArrayObject => new ArrayObject);

        if (! isset($known[$attributeId])) {
            $ids = array_keys(array_diff_key($this->expected + [$attributeId => true], $known->getArrayCopy()));

            $enums = Eav::$attributeEnumModel::query()
                ->ordered()
                ->whereIn('attribute_id', $ids)
                // Held across requests, so in every locale: the active one differs from request to request.
                ->with(['translations' => static fn ($query) => $query->withoutGlobalScope(ActiveLocaleScope::class)])
                ->get()
                ->toBase()
                ->groupBy('attribute_id');

            foreach ($ids as $id) {
                $options = $enums->get($id) ?? new Collection;
                $known[$id] = ['all' => $options->keyBy('id'), 'codes' => $options->keyBy('code')];
            }

            $this->expected = [];
        }

        return $known[$attributeId];
    }
}
