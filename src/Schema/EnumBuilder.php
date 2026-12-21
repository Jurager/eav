<?php

declare(strict_types=1);

namespace Jurager\Eav\Schema;

use Jurager\Eav\Exceptions\FluentBuilderException;
use Jurager\Eav\Models\Attribute;
use Jurager\Eav\Models\AttributeEnum;
use Jurager\Eav\Registries\LocaleRegistry;
use Jurager\Eav\Schema\Repositories\EnumRepository;

/**
 * Fluent builder for a single attribute enum (select option) definition.
 *
 * @extends SchemaBuilder<AttributeEnum>
 *
 * @method $this sort(int $position)
 */
class EnumBuilder extends SchemaBuilder
{
    public function __construct(EnumRepository $enums, LocaleRegistry $locales, AttributeEnum|Attribute $subject, ?string $code = null)
    {
        if ($subject instanceof Attribute && $code === null) {
            throw FluentBuilderException::missingCode();
        }

        parent::__construct($enums, $locales, $subject instanceof AttributeEnum ? $subject : null, ['attribute_id' => $subject->getKey(), 'code' => $code]);
    }
}
