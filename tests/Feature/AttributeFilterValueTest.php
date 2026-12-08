<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Feature;

use Illuminate\Database\Eloquent\Relations\Relation;
use Jurager\Eav\Exceptions\InvalidFilterValueException;
use Jurager\Eav\Tests\Fixtures\FilterableProduct;
use PHPUnit\Framework\Attributes\DataProvider;

class AttributeFilterValueTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Relation::morphMap(['product' => FilterableProduct::class]);

        $product = FilterableProduct::create(['name' => 'Boot']);

        foreach (['weight' => ['number', 5], 'released' => ['date', '2026-01-13'], 'flag' => ['boolean', true]] as $code => [$type, $value]) {
            $this->createAttribute($this->createAttributeType($type), ['code' => $code]);

            $product->eav()->set($code, $value)->save($code);
        }
    }

    public static function foreignValues(): array
    {
        return [
            'a word for a number' => ['weight', 'abc'],
            'a comparison with a word' => ['weight', ['gte' => 'abc']],
            'a word among numbers' => ['weight', ['in' => '5,abc']],
            'words as bounds' => ['weight', ['between' => 'a,b']],
            'a word for a date' => ['released', 'abc'],
            'a word as a bound of dates' => ['released', ['between' => '2026-01-01,abc']],
        ];
    }

    #[DataProvider('foreignValues')]
    public function test_a_value_the_type_cannot_hold_is_rejected(string $code, string|array $condition): void
    {
        $this->expectException(InvalidFilterValueException::class);

        FilterableProduct::query()->filter([$code => $condition])->get();
    }

    public static function fittingValues(): array
    {
        return [
            'a list of numbers' => ['weight', ['in' => '5,6']],
            'a part of a number' => ['weight', ['like' => '5']],
            'a date written day first' => ['released', '13.01.2026'],
            'a part of a date' => ['released', ['like' => '2026-01']],
            'a range of booleans' => ['flag', ['between' => '0,1']],
        ];
    }

    #[DataProvider('fittingValues')]
    public function test_a_value_the_type_can_hold_finds_the_entity(string $code, string|array $condition): void
    {
        $this->assertSame(['Boot'], FilterableProduct::query()->filter([$code => $condition])->pluck('name')->all());
    }
}
