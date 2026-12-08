<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Feature;

use Illuminate\Database\Eloquent\Relations\Relation;
use Jurager\Eav\Tests\Fixtures\FilterableProduct;
use PHPUnit\Framework\Attributes\DataProvider;

class AttributeEnumFilterTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Relation::morphMap(['product' => FilterableProduct::class]);

        $colour = $this->createAttribute($this->createAttributeType('select'), ['code' => 'colour']);

        foreach (['red', 'blue'] as $code) {
            $option = $this->createEnum($colour, $code);

            FilterableProduct::create(['name' => $code])->eav()->set('colour', $option->id)->save('colour');
        }

        FilterableProduct::create(['name' => 'plain']);
    }

    public static function conditions(): array
    {
        return [
            'an unknown option' => ['purple', []],
            'unknown options in a list' => [['in' => 'purple,black'], []],
            'a known option among unknown ones' => [['in' => 'purple,red'], ['red']],
            'a comparison with an unknown option' => [['gt' => 'purple'], []],
            'excluding an unknown option' => [['ne' => 'purple'], ['red', 'blue', 'plain']],
            'excluding unknown options in a list' => [['nin' => 'purple'], ['red', 'blue', 'plain']],
        ];
    }

    #[DataProvider('conditions')]
    public function test_an_option_that_does_not_exist_is_held_by_nothing(string|array $condition, array $names): void
    {
        $this->assertSame($names, FilterableProduct::query()->filter(['colour' => $condition])->orderBy('id')->pluck('name')->all());
    }

    public function test_an_option_that_does_not_exist_matches_no_related_entity(): void
    {
        FilterableProduct::create(['name' => 'child', 'parent_id' => FilterableProduct::query()->where('name', 'red')->value('id')]);

        $this->assertSame([], FilterableProduct::query()->filter(['parent.colour' => 'purple'])->pluck('name')->all());
    }
}
