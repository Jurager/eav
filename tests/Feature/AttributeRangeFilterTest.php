<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Feature;

use Illuminate\Database\Eloquent\Relations\Relation;
use Jurager\Eav\Tests\Fixtures\FilterableProduct;
use Jurager\Filterable\Exceptions\InvalidBetweenOperandException;
use PHPUnit\Framework\Attributes\DataProvider;

class AttributeRangeFilterTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Relation::morphMap(['product' => FilterableProduct::class]);

        $this->createAttribute($this->createAttributeType('number'), ['code' => 'weight']);

        foreach ([1, 5, 9] as $weight) {
            FilterableProduct::create(['name' => (string) $weight])->eav()->set('weight', $weight)->save('weight');
        }
    }

    public static function ranges(): array
    {
        return [
            'a string' => [['between' => '2,6'], ['5']],
            'a string with spaces' => [['between' => '2, 6'], ['5']],
            'a list' => [['between' => [2, 6]], ['5']],
            'a string outside' => [['not_between' => '2,6'], ['1', '9']],
        ];
    }

    #[DataProvider('ranges')]
    public function test_a_range_of_an_attribute_is_given_as_a_string_or_a_list(array $condition, array $names): void
    {
        $this->assertSame($names, FilterableProduct::query()->filter(['weight' => $condition])->orderBy('id')->pluck('name')->all());
    }

    public static function brokenRanges(): array
    {
        return [
            'one value' => ['5'],
            'three values' => ['1,2,3'],
            'an empty bound' => [',5'],
            'a list of one' => [[5]],
        ];
    }

    #[DataProvider('brokenRanges')]
    public function test_a_range_without_two_bounds_is_rejected(string|array $range): void
    {
        $this->expectException(InvalidBetweenOperandException::class);

        FilterableProduct::query()->filter(['weight' => ['between' => $range]])->get();
    }
}
