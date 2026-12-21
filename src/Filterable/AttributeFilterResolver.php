<?php

declare(strict_types=1);

namespace Jurager\Eav\Filterable;

use Illuminate\Database\Eloquent\Builder;
use Jurager\Eav\Contracts\Attributable;
use Jurager\Eav\Registries\AttributeRegistry;
use Jurager\Filterable\Contracts\FilterResolver;
use Jurager\Filterable\Exceptions\InvalidBetweenOperandException;
use Jurager\Filterable\Support\FilterOperator;

class AttributeFilterResolver implements FilterResolver
{
    public function __construct(private readonly AttributeRegistry $attributes) {}

    /**
     * Filter by an attribute of the queried entity (`color`) or of a related one (`parent.color`).
     */
    public function filter(Builder $query, string $field, mixed $value): bool
    {
        $model = $query->getModel();

        [$relation, $code] = str_contains($field, '.') ? explode('.', $field, 2) : [null, $field];

        if ($relation !== null && ! $model->isRelation($relation)) {
            return false;
        }

        $entity = $relation === null ? $model : $model->{$relation}()->getRelated();
        $attribute = $entity instanceof Attributable ? $this->attributes->find($entity->getEntityType(), $code) : null;

        if ($attribute === null || (method_exists($model, 'isFilterableBy') && ! $model->isFilterableBy($attribute))) {
            return false;
        }

        $conditions = self::conditions($value);

        if ($conditions === []) {
            return false;
        }

        $apply = static function (Builder $entities) use ($code, $conditions): void {
            foreach ($conditions as [$operator, $operand]) {
                $entities->whereAttribute($code, $operand, $operator);
            }
        };

        $relation === null ? $apply($query) : $query->whereHas($relation, $apply);

        return true;
    }

    /** @return list<array{FilterOperator, mixed}> */
    private static function conditions(mixed $value): array
    {
        if (! is_array($value)) {
            return [[FilterOperator::Eq, $value]];
        }

        if (array_is_list($value)) {
            return [[FilterOperator::In, $value]];
        }

        $conditions = [];

        foreach ($value as $alias => $operand) {
            $operator = FilterOperator::fromAlias((string) $alias);

            if ($operator !== null) {
                $conditions[] = [$operator, match ($operator) {
                    FilterOperator::In, FilterOperator::Nin => is_array($operand) ? $operand : array_values(array_filter(explode(',', (string) $operand), static fn (string $item): bool => $item !== '')),
                    FilterOperator::Between, FilterOperator::NotBetween => self::range($operator, $operand),
                    default => $operand,
                }];
            }
        }

        return $conditions;
    }

    /** @return array{mixed, mixed} */
    private static function range(FilterOperator $operator, mixed $operand): array
    {
        $range = is_array($operand) ? array_values($operand) : array_map(trim(...), explode(',', (string) $operand));

        return count($range) === 2 && ! in_array('', $range, true) ? $range : throw new InvalidBetweenOperandException($operator->value);
    }
}
