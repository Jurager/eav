<?php

declare(strict_types=1);

namespace Jurager\Eav\Schema;

use Illuminate\Support\Fluent;
use Jurager\Eav\Eav;
use Jurager\Eav\Enums\HeldBy;
use Jurager\Eav\Exceptions\FluentBuilderException;
use Jurager\Eav\Models\Attribute;
use Jurager\Eav\Registries\AttributeTypeRegistry;
use Jurager\Eav\Registries\LocaleRegistry;
use Jurager\Eav\Schema\Repositories\AttributeRepository;
use Jurager\Eav\Translation\Concerns\QueuesLabelsFromLang;

/**
 * Fluent builder for a single attribute definition.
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
class AttributeBuilder extends Fluent
{
    use QueuesLabelsFromLang;

    /** @var list<array{locale_id: int, label: string, short_name?: string, hint?: string, placeholder?: string}> */
    private array $translations = [];

    /** @var list<string> */
    private readonly array $entityTypes;

    public function __construct(
        private readonly AttributeRepository $schema,
        private readonly AttributeTypeRegistry $types,
        private readonly LocaleRegistry $locales,
        private readonly Attribute|string $subject,
        string|array|null $entityTypes = null,
    ) {
        $this->entityTypes = array_values(array_unique((array) ($entityTypes ?? [])));

        if (is_string($subject) && $this->entityTypes === []) {
            throw FluentBuilderException::missingEntityType($subject);
        }

        parent::__construct();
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
     * Export the queued attribute as a data array, without persisting it.
     */
    public function build(): array
    {
        if (! is_string($this->subject)) {
            throw FluentBuilderException::cannotCreateFromExisting();
        }

        if ($this->get('attribute_type_id') === null) {
            throw FluentBuilderException::missingType($this->subject);
        }

        return [
            'entity_types' => $this->entityTypes,
            'code' => $this->subject,
            'translations' => $this->translations,
            ...$this->toArray(),
        ];
    }

    /**
     * Persist a new attribute. Requires the builder to have been constructed with a code and entity type.
     */
    public function create(): Attribute
    {
        return $this->schema->create($this->build())->refresh();
    }

    /**
     * Creates an attribute or attaches the entity types to the existing attribute.
     */
    public function firstOrCreate(): Attribute
    {
        $data = $this->build();

        return $this->schema->findOrCreate($this->entityTypes, $data['code'], $data);
    }

    /**
     * Apply the queued changes to an existing attribute.
     */
    public function update(): Attribute
    {
        $attribute = $this->schema->update($this->existing(), [
            'translations' => $this->translations,
            ...$this->toArray(),
        ]);

        return $attribute->refresh();
    }

    /**
     * Delete the attribute.
     */
    public function delete(): void
    {
        $this->schema->delete($this->existing());
    }

    /**
     * Move the attribute to a zero-based position within its group, renumbering its siblings.
     */
    public function moveTo(int $position): Attribute
    {
        return $this->schema->sort($this->existing(), $position);
    }

    /**
     * Resolve the builder's subject as an existing attribute, or fail.
     */
    private function existing(): Attribute
    {
        return $this->subject instanceof Attribute
            ? $this->subject
            : throw FluentBuilderException::cannotUpdateWithoutExisting();
    }
}
