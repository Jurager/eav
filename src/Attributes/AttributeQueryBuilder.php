<?php

declare(strict_types=1);

namespace Jurager\Eav\Attributes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Jurager\Eav\Eav;
use Jurager\Eav\Exceptions\InvalidFilterValueException;
use Jurager\Eav\Fields\Field;
use Jurager\Eav\Fields\FieldFactory;
use Jurager\Eav\Registries\AttributeRegistry;
use Jurager\Eav\Registries\EnumRegistry;
use Jurager\Filterable\Exceptions\OperatorNotAllowedException;
use Jurager\Filterable\Support\FilterOperator;

/**
 * Build queries that match entities by attribute value.
 */
class AttributeQueryBuilder
{
    /**
     * @param  class-string<Model>|null  $model  Entity class the lookups return.
     */
    public function __construct(
        private readonly AttributeRegistry $attributes,
        private readonly EnumRegistry $enums,
        private readonly FieldFactory $fields,
        private readonly string $entityType,
        private readonly ?string $model = null,
    ) {}

    /**
     * Build a matching entity ID query, or null when there is nothing to constrain by.
     */
    public function subquery(string $code, mixed $value = null, FilterOperator|string $operator = FilterOperator::Eq, ?int $localeId = null): ?Builder
    {
        $field = $this->field($code);

        if ($field === null) {
            return null;
        }

        $operator = $operator instanceof FilterOperator
            ? $operator
            : FilterOperator::fromAlias($operator) ?? throw new OperatorNotAllowedException($operator);

        $values = $this->operands($field, $operator, $value);

        if ($field->isEnum() && $values === [] && ! self::ignoresOperand($operator)) {
            // Excluding unknown options excludes nothing, asking for them matches nothing.
            return in_array($operator, [FilterOperator::Ne, FilterOperator::Nin, FilterOperator::NotBetween], true)
                ? null
                : Eav::$entityAttributeModel::query()->select('entity_id')->whereKey([]);
        }

        $query = $this->rows($field)->select('entity_id');

        if (! $field->isLocalizable()) {
            self::compare($query, $field->column()->value, $operator, $values);

            return $query;
        }

        return $query->whereHas('translations', static function (Builder $translations) use ($operator, $values, $localeId): void {
            self::compare($translations, 'entity_translations.label', $operator, $values);

            $translations->when($localeId, static fn (Builder $query) => $query->where('entity_translations.locale_id', $localeId));
        });
    }

    /**
     * Query of the entities whose attribute matches, or null when nothing can match.
     */
    public function attributeQuery(string $code, mixed $value, FilterOperator|string $operator = FilterOperator::Eq, ?int $localeId = null): ?Builder
    {
        $matching = $this->model !== null ? $this->subquery($code, $value, $operator, $localeId) : null;

        if ($matching === null) {
            return null;
        }

        $query = $this->model::query();

        return $query->whereIn($query->getModel()->getQualifiedKeyName(), $matching);
    }

    /**
     * The first entity whose attribute matches.
     */
    public function findBy(string $code, mixed $value, FilterOperator|string $operator = FilterOperator::Eq, ?int $localeId = null): ?Model
    {
        return $this->attributeQuery($code, $value, $operator, $localeId)?->first();
    }

    /**
     * Every entity whose attribute matches.
     */
    public function findAllBy(string $code, mixed $value, FilterOperator|string $operator = FilterOperator::Eq, ?int $localeId = null): Collection
    {
        return $this->attributeQuery($code, $value, $operator, $localeId)?->get() ?? collect();
    }

    /**
     * Get matching entities keyed by their stored attribute value.
     *
     * @param  list<mixed>  $values
     * @return Collection<string, Model>
     */
    public function findWhereIn(string $code, array $values): Collection
    {
        $field = $this->field($code);

        if ($field === null || $this->model === null) {
            return collect();
        }

        $column = $field->column()->value;
        $keys = $this->rows($field)->whereIn($column, $values)->toBase()->get(['entity_id', $column])
            ->mapWithKeys(static fn (object $row): array => [(string) $row->{$column} => $row->entity_id]);
        $entities = $this->model::query()->findMany($keys->unique()->values())->getDictionary();

        return $keys->map(static fn (int|string $key): ?Model => $entities[$key] ?? null)->filter();
    }

    /**
     * The field of an attribute of this entity type, or null when there is none.
     */
    private function field(string $code): ?Field
    {
        $attribute = $this->attributes->find($this->entityType, $code);

        return $attribute !== null ? $this->fields->make($attribute) : null;
    }

    /**
     * Query of the rows holding the values of a field.
     */
    private function rows(Field $field): Builder
    {
        return Eav::$entityAttributeModel::query()
            ->where('entity_type', $this->entityType)
            ->where('attribute_id', $field->attribute()->getKey());
    }

    /**
     * Read the operands as values the column holds, without the options an enum does not have.
     *
     * @return list<mixed>
     */
    private function operands(Field $field, FilterOperator $operator, mixed $value): array
    {
        if (self::ignoresOperand($operator)) {
            return [];
        }

        $values = array_map(fn (mixed $item): mixed => match (true) {
            // `like` matches the stored text, so it takes any string.
            $operator === FilterOperator::Like => $field->isEnum() ? $item : $field->cast($item),
            $field->isEnum() => $this->enums->coerce($field->attribute()->getKey(), $item),
            $item === null => $field->cast(null),
            default => $field->comparable($item) ?? throw InvalidFilterValueException::for($field->attribute()->code),
        }, is_array($value) ? array_values($value) : [$value]);

        if (! $field->isEnum()) {
            return $values;
        }

        $known = array_values(array_filter($values, static fn (mixed $id): bool => $id !== null));

        // A list goes without the unknown options, any other comparison is lost without its operand.
        return in_array($operator, [FilterOperator::In, FilterOperator::Nin], true) || $known === $values ? $known : [];
    }

    private static function ignoresOperand(FilterOperator $operator): bool
    {
        return $operator === FilterOperator::IsNull || $operator === FilterOperator::IsNotNull;
    }

    /** @param  list<mixed>  $values */
    private static function compare(Builder $query, string $column, FilterOperator $operator, array $values): void
    {
        $value = $values[0] ?? null;

        match ($operator) {
            FilterOperator::Eq, FilterOperator::Tree => $query->where($column, '=', $value),
            FilterOperator::Ne => $query->where($column, '!=', $value),
            FilterOperator::Gt => $query->where($column, '>', $value),
            FilterOperator::Gte => $query->where($column, '>=', $value),
            FilterOperator::Lt => $query->where($column, '<', $value),
            FilterOperator::Lte => $query->where($column, '<=', $value),
            FilterOperator::In => $query->whereIn($column, $values),
            FilterOperator::Nin => $query->whereNotIn($column, $values),
            FilterOperator::IsNull => $query->whereNull($column),
            FilterOperator::IsNotNull => $query->whereNotNull($column),
            FilterOperator::Between => $query->whereBetween($column, $values),
            FilterOperator::NotBetween => $query->whereNotBetween($column, $values),
            FilterOperator::Like => self::like($query, $column, $values),
        };
    }

    /**
     * Match any of the case-insensitive substrings, treating % and _ literally.
     *
     * @param  list<mixed>  $values
     */
    private static function like(Builder $query, string $column, array $values): void
    {
        $wrapped = $query->getQuery()->getGrammar()->wrap($column);
        $condition = $query->getConnection()->getDriverName() === 'pgsql' ? "$wrapped::text ILIKE ? ESCAPE '!'" : "$wrapped LIKE ? ESCAPE '!'";

        $query->where(static function (Builder $any) use ($condition, $values): void {
            foreach ($values as $value) {
                $any->orWhereRaw($condition, ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $value).'%']);
            }
        });
    }
}
