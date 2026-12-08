<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Feature;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Jurager\Eav\Filterable\AttributeEnumUsageResolver;
use Jurager\Eav\Models\Attribute;
use Jurager\Eav\Tests\Fixtures\HierarchyCategory;
use Jurager\Eav\Tests\Fixtures\HierarchyProduct;

class AttributeEnumUsageTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Relation::morphMap(['product' => HierarchyProduct::class]);

        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('category_product', function (Blueprint $table): void {
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('category_id');
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('category_product');
        Schema::dropIfExists('categories');

        parent::tearDown();
    }

    public function test_options_used_in_a_branch_include_those_chosen_only_on_variants(): void
    {
        $color = $this->createAttribute($this->createAttributeType('select'), ['code' => 'color']);
        $shoes = HierarchyCategory::create(['name' => 'Shoes']);
        $hats = HierarchyCategory::create(['name' => 'Hats']);

        $boot = HierarchyProduct::create(['name' => 'Boot']);
        $sneaker = HierarchyProduct::create(['name' => 'Sneaker']);
        $variant = HierarchyProduct::create(['name' => 'Sneaker 42', 'parent_id' => $sneaker->id]);
        $cap = HierarchyProduct::create(['name' => 'Cap']);

        $boot->categories()->attach($shoes);
        $sneaker->categories()->attach($shoes);
        $cap->categories()->attach($hats);

        foreach ([[$boot, 'red'], [$variant, 'blue'], [$cap, 'green']] as [$holder, $code]) {
            DB::table('entity_attribute')->insert([
                'entity_type' => 'product',
                'entity_id' => $holder->id,
                'attribute_id' => $color->id,
                'value_integer' => $this->createEnum($color, $code)->id,
            ]);
        }

        $query = Attribute::query()->whereKey($color->id);
        $resolved = app(AttributeEnumUsageResolver::class)->resolveRelation($query, 'enums.used_by.product', ['tree' => (string) $shoes->id], new Attribute);

        $this->assertTrue($resolved);
        $this->assertEqualsCanonicalizing(['red', 'blue'], $query->sole()->enums->pluck('code')->all());
    }
}
