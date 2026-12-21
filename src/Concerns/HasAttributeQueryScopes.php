<?php

declare(strict_types=1);

namespace Jurager\Eav\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Jurager\Eav\Attributes\AttributesFactory;
use Jurager\Eav\Contracts\ShouldUseNestedSet;
use Jurager\Eav\Models\Attribute;
use Jurager\Filterable\Support\FilterOperator;

trait HasAttributeQueryScopes
{
    /** @var array<int|string, true>|null Attributes the query may be filtered and sorted by, keyed by id; null when it is not limited. */
    private ?array $filterableAttributeIds = null;

    /**
     * Limit filtering and sorting by attribute code to the given attributes; system attributes stay available.
     *
     * @param  list<int|string>|null  $attributeIds  Null lifts the limit.
     */
    public function scopeFilterableBy(Builder $query, ?array $attributeIds): Builder
    {
        $this->filterableAttributeIds = $attributeIds === null ? null : array_fill_keys($attributeIds, true);

        return $query;
    }

    /**
     * Determine if the query on this model may be filtered and sorted by the attribute.
     */
    public function isFilterableBy(Attribute $attribute): bool
    {
        return $this->filterableAttributeIds === null
            || isset($this->filterableAttributeIds[$attribute->getKey()])
            || $attribute->getAttribute('system');
    }

    /**
     * Filter by an attribute value.
     */
    public function scopeWhereAttribute(Builder $query, string $code, mixed $value, FilterOperator|string $operator = FilterOperator::Eq): Builder
    {
        $matching = app(AttributesFactory::class)->query(static::class)->subquery($code, $value, $operator);

        if ($matching === null) {
            return $query;
        }

        $key = $query->getModel()->getQualifiedKeyName();

        return $this instanceof ShouldUseNestedSet && in_array($operator, [FilterOperator::Tree, FilterOperator::Tree->value], true)
            ? $this->whereWithinTree($query, static fn (Builder $roots) => $roots->whereIn($roots->getModel()->getQualifiedKeyName(), $matching))
            : $query->whereIn($key, $matching);
    }

    /**
     * Filter by a substring of an attribute value.
     */
    public function scopeWhereAttributeLike(Builder $query, string $code, string $value): Builder
    {
        return $this->scopeWhereAttribute($query, $code, $value, FilterOperator::Like);
    }

    /**
     * Filter by attribute value range (inclusive).
     */
    public function scopeWhereAttributeBetween(Builder $query, string $code, float|int $min, float|int $max): Builder
    {
        return $this->scopeWhereAttribute($query, $code, [$min, $max], FilterOperator::Between);
    }

    /**
     * Filter by attribute value IN a set.
     */
    public function scopeWhereAttributeIn(Builder $query, string $code, array $values): Builder
    {
        return $this->scopeWhereAttribute($query, $code, $values, FilterOperator::In);
    }

    /**
     * Filter by multiple attribute conditions.
     *
     * @param  list<array{code: string, value: mixed, operator?: string}>  $conditions
     */
    public function scopeWhereAttributes(Builder $query, array $conditions): Builder
    {
        foreach ($conditions as $condition) {
            $this->scopeWhereAttribute($query, $condition['code'], $condition['value'], $condition['operator'] ?? FilterOperator::Eq);
        }

        return $query;
    }

    /**
     * Filter by attribute value and expand to the descendants in the nested set.
     */
    public function scopeWhereAttributeTree(Builder $query, string $code, mixed $value): Builder
    {
        return $this->scopeWhereAttribute($query, $code, $value, FilterOperator::Tree);
    }

    /**
     * Keep the nodes the callback matches and their descendants.
     *
     * @param  callable(Builder): mixed  $matching
     */
    private function whereWithinTree(Builder $query, callable $matching): Builder
    {
        $table = $this->getTable();
        $roots = (new static)->setTable('eav_roots')->newQuery()->from("$table as eav_roots");

        $matching($roots);

        return $query->whereExists($roots->toBase()
            ->selectRaw('1')
            ->whereColumn("$table.{$this->getLftName()}", '>=', "eav_roots.{$this->getLftName()}")
            ->whereColumn("$table.{$this->getLftName()}", '<=', "eav_roots.{$this->getRgtName()}"));
    }
}
