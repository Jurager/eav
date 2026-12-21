<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Jurager\Eav\Filterable\AttributeFilterResolver;
use Jurager\Eav\Filterable\AttributeSortResolver;
use Jurager\Eav\Models\Attribute;
use Jurager\Eav\Models\EntityAttribute;
use Jurager\Eav\Registries\SchemaCache;
use Jurager\Eav\Tests\Fixtures\Product;

class SchemaLoadingTest extends FeatureTestCase
{
    public function test_reading_multiple_fields_preserves_schema_order(): void
    {
        $this->seedSchema();
        $product = $this->createProduct();

        $product->eav()->ensureFields(['field_2', 'field_1']);

        $this->assertSame(['field_1', 'field_2'], array_keys($product->eav()->fields()));
    }

    public function test_the_definitions_are_read_once_for_every_request_until_the_schema_changes(): void
    {
        $this->seedSchema();
        $retrieved = 0;
        Attribute::retrieved(function () use (&$retrieved): void {
            $retrieved++;
        });

        $this->createProduct()->eav()->field('field_1');
        $this->assertSame(2000, $retrieved);

        $this->app->forgetScopedInstances();
        $this->createProduct()->eav()->field('field_2');
        Product::query()->whereAttribute('field_3', 'value')->toSql();
        $this->assertSame(2000, $retrieved);

        app(SchemaCache::class)->clear();
        $this->createProduct()->eav()->field('field_1');
        $this->assertSame(4000, $retrieved);
    }

    public function test_validating_reads_the_definitions_once_for_every_request(): void
    {
        $this->seedSchema();
        $product = $this->createProduct();
        $product->validate([['code' => 'field_1', 'values' => 'first']]);
        $this->app->forgetScopedInstances();
        $retrieved = 0;
        Attribute::retrieved(function () use (&$retrieved): void {
            $retrieved++;
        });

        $fields = Product::query()->findOrFail($product->id)->validate([['code' => 'field_2', 'values' => 'second']]);

        $this->assertSame(['field_2'], array_keys($fields));
        $this->assertSame(0, $retrieved);
    }

    public function test_values_that_are_not_localizable_are_read_without_translations(): void
    {
        $this->seedSchema();
        $product = $this->createProduct();
        EntityAttribute::create(['entity_id' => $product->id, 'entity_type' => 'product', 'attribute_id' => 1, 'value_text' => 'stored']);
        $products = Product::query()->with('attribute_values')->get();
        $tables = [];
        DB::listen(function ($query) use (&$tables): void {
            $tables[] = str_contains($query->sql, 'entity_translations');
        });

        $values = $products->first()->eav()->values();
        $value = Product::query()->findOrFail($product->id)->eav()->value('field_1');

        $this->assertSame('stored', $values->sole()->value);
        $this->assertCount(0, $values->sole()->translations);
        $this->assertSame('stored', $value);
        $this->assertNotContains(true, $tables);
    }

    public function test_filter_and_sort_resolvers_constrain_by_the_attributes_they_use(): void
    {
        $this->seedSchema();
        $query = Product::query();
        $filter = app(AttributeFilterResolver::class);
        $sort = app(AttributeSortResolver::class);

        $this->assertTrue($filter->filter($query, 'field_1', 'red'));
        $this->assertTrue($sort->sort($query, 'field_2', 'asc', []));
        $this->assertFalse($filter->filter($query, 'missing', 'value'));
        $this->assertFalse($sort->sort($query, 'missing', 'asc', []));
        $this->assertStringContainsString('value_text', $query->toSql());
        $this->assertSame(['product', 1, 'red', 'product', 2], $query->getBindings());
    }

    private function seedSchema(): void
    {
        $type = $this->createAttributeType('text');
        DB::table('attributes')->insert(array_map(
            fn (int $i): array => ['code' => 'field_'.$i, 'attribute_type_id' => $type->id],
            range(1, 2000),
        ));
        DB::table('attribute_entity_types')->insert(array_map(
            fn (int $id): array => ['attribute_id' => $id, 'entity_type' => 'product'],
            DB::table('attributes')->orderBy('id')->pluck('id')->all(),
        ));
        app(SchemaCache::class)->clear();
    }
}
