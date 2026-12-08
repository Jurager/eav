<?php

declare(strict_types=1);

namespace Jurager\Eav\Exceptions;

use Jurager\Filterable\Exceptions\FilterableException;

/**
 * A filter compares an attribute with a value its type cannot hold; rendered as 400.
 */
class InvalidFilterValueException extends FilterableException
{
    public static function for(string $attributeCode): self
    {
        return new self(sprintf('Value of [%s] does not match the attribute type.', $attributeCode));
    }
}
