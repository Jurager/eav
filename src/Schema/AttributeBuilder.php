<?php

declare(strict_types=1);

namespace Jurager\Eav\Schema;

use Jurager\Eav\Eav;
use Jurager\Eav\Enums\HeldBy;
use Jurager\Eav\Exceptions\FluentBuilderException;
use Jurager\Eav\Models\Attribute;
use Jurager\Eav\Registries\AttributeTypeRegistry;
use Jurager\Eav\Registries\LocaleRegistry;
use Jurager\Eav\Schema\Repositories\AttributeRepository;

/**
 * Fluent builder for a single attribute definition.
 *
 * @extends SchemaBuilder<Attribute>
 *
 * @method $this required(bool $value = true)
 * @method $this unique(bool $value = true)
 * @method $this localizable(bool $value = true)
 * @method $this multiple(bool $value = true)
 * @method $this filterable(bool $value = true)
 * @method $this searchable(bool $value = true)
 * @method $this sortable(bool $value = true)
 * @method $this system(bool $value = true)
 * @method $this held_by(HeldBy $side)
 * @method $this inherit_from_parent(bool $value = true)
 * @method $this sort(int $position)
 * @method $this validations(array $rules)
 * @method $this meta(array $meta)
 */
class AttributeBuilder extends SchemaBuilder
{
    public function __construct(
        private readonly AttributeRepository $definitions,
        private readonly AttributeTypeRegistry $types,
        LocaleRegistry $locales,
        Attribute|string $subject,
        string|array|null $entityTypes = null,
    ) {
        $entityTypes = array_values(array_unique((array) $entityTypes));

        if (is_string($subject) && $entityTypes === []) {
            throw FluentBuilderException::missingEntityType($subject);
        }

        parent::__construct($definitions, $locales, is_string($subject) ? null : $subject, ['entity_types' => $entityTypes, 'code' => $subject]);
    }

    /**
     * Set the attribute type by its code (e.g. "text", "select").
     */
    public function type(string $code): static
    {
        $type = $this->types->find($code) ?? throw FluentBuilderException::unknownType($code);

        return $this->set('attribute_type_id', $type->id);
    }

    /**
     * Assign the attribute to a group by its code.
     */
    public function group(string $code): static
    {
        $group = Eav::$attributeGroupModel::query()->where('code', $code)->first();

        return $this->set('attribute_group_id', $group?->id ?? throw FluentBuilderException::unknownGroup($code));
    }

    public function build(): array
    {
        $data = parent::build();

        return isset($data['attribute_type_id']) ? $data : throw FluentBuilderException::missingType($data['code']);
    }

    /**
     * Creates an attribute or attaches the entity types to the existing attribute.
     */
    public function firstOrCreate(): Attribute
    {
        return $this->definitions->findOrCreate($this->build());
    }
}
