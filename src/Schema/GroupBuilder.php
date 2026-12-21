<?php

declare(strict_types=1);

namespace Jurager\Eav\Schema;

use Jurager\Eav\Models\AttributeGroup;
use Jurager\Eav\Registries\LocaleRegistry;
use Jurager\Eav\Schema\Repositories\GroupRepository;

/**
 * Fluent builder for a single attribute group definition.
 *
 * @extends SchemaBuilder<AttributeGroup>
 *
 * @method $this sort(int $position)
 */
class GroupBuilder extends SchemaBuilder
{
    public function __construct(private readonly GroupRepository $groups, LocaleRegistry $locales, AttributeGroup|string $subject)
    {
        parent::__construct($groups, $locales, is_string($subject) ? null : $subject, ['code' => $subject]);
    }

    /**
     * Assign attribute IDs to the group without affecting other rows.
     */
    public function attach(array $attributeIds): void
    {
        $this->groups->attach($this->existing(), $attributeIds);
    }
}
