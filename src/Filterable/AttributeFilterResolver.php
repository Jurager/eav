<?php

declare(strict_types=1);

namespace Jurager\Eav\Filterable;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Jurager\Eav\Contracts\Attributable;
use Jurager\Eav\Registries\AttributeRegistry;
use Jurager\Filterable\Contracts\FieldResolver;
use Jurager\Filterable\Contracts\RelationResolver;
use Jurager\Filterable\Exceptions\InvalidBetweenOperandException;
use Jurager\Filterable\Support\FilterOperator;

class AttributeFilterResolver implements FieldResolver, RelationResolver
{
    public function __construct(private readonly AttributeRegistry $attributes) {}

    /**
     * Resolve a field filter for EAV attributes.
     */
    public function resolve(Builder $query, string $name, mixed $value, Model $model): bool
    {
        if (! $model instanceof Attributable || ! preg_match('/^[\w\-]+$/', $name)) {
            return false;
        }

        if (! $this->hasAttribute($model, $name, $model)) {
            return false;
        }

        $conditions = $this->parseConditions($value);

        if (empty($conditions)) {
            return false;
        }

        $this->applyConditions($query, $name, $conditions);

        return true;
    }

    /**
     * Resolve a relation filter for EAV attributes.
     */
    public function resolveRelation(Builder $query, string $name, mixed $value, Model $model): bool
    {
        [$relation, $attribute] = array_pad(explode('.', $name, 2), 2, null);

        if (
            $attribute === null ||
            ! preg_match('/^\w+$/', $relation) ||
            ! preg_match('/^[\w\-]+$/', $attribute) ||
            ! $model->isRelation($relation)
        ) {
            return false;
        }

        $related = $model->{$relation}()->getRelated();

        if (! $related instanceof Attributable || ! $this->hasAttribute($related, $attribute, $model)) {
            return false;
        }

        $conditions = $this->parseConditions($value);

        if (empty($conditions)) {
            return false;
        }

        $query->whereHas($relation, function (Builder $q) use ($attribute, $conditions): void {
            $this->applyConditions($q, $attribute, $conditions);
        });

        return true;
    }

    /**
     * Determine whether the entity declares the given attribute and the queried model may be filtered by it.
     */
    private function hasAttribute(Attributable $entity, string $code, Model $queried): bool
    {
        $attribute = $this->attributes->forCodes($entity->getEntityType(), [$code])->first();

        return $attribute !== null && (! method_exists($queried, 'isFilterableBy') || $queried->isFilterableBy($attribute));
    }

    /** @param array<int, array{0: string, 1: mixed}> $conditions */
    private function applyConditions(Builder $query, string $attribute, array $conditions): void
    {
        foreach ($conditions as [$operator, $operand]) {
            if ($operator === FilterOperator::Like->value && is_array($operand)) {
                $query->where(function (Builder $sub) use ($attribute, $operand): void {
                    foreach ($operand as $value) {
                        $sub->orWhere(fn (Builder $q) => $q->whereAttribute($attribute, $value, FilterOperator::Like->value));
                    }
                });

                continue;
            }

            $query->whereAttribute($attribute, $operand, $operator);
        }
    }

    /** @return array<int, array{0: string, 1: mixed}> */
    private function parseConditions(mixed $value): array
    {
        if (! is_array($value)) {
            return [[FilterOperator::Eq->value, $value]];
        }

        if (array_is_list($value)) {
            return [[FilterOperator::In->value, $value]];
        }

        $conditions = [];

        foreach ($value as $alias => $operand) {
            $op = FilterOperator::fromAlias((string) $alias);

            if ($op === null) {
                continue;
            }

            if (in_array($op, [FilterOperator::In, FilterOperator::Nin], true) && ! is_array($operand)) {
                $operand = array_values(array_filter(explode(',', (string) $operand), static fn ($v): bool => $v !== ''));
            }

            if (in_array($op, [FilterOperator::Between, FilterOperator::NotBetween], true)) {
                $operand = is_array($operand) ? array_values($operand) : array_map('trim', explode(',', (string) $operand));

                if (count($operand) !== 2 || in_array('', $operand, true)) {
                    throw new InvalidBetweenOperandException($op->value);
                }
            }

            $conditions[] = [$op->value, $operand];
        }

        return $conditions;
    }
}
