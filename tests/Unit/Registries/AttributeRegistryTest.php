<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Unit\Registries;

use Illuminate\Support\Facades\DB;
use Jurager\Eav\Models\Attribute;
use Jurager\Eav\Models\AttributeType;
use Jurager\Eav\Registries\AttributeRegistry;
use Jurager\Eav\Registries\SchemaCache;
use Jurager\Eav\Tests\TestCase;

class AttributeRegistryTest extends TestCase
{
    private AttributeRegistry $registry;

    private Attribute $name;

    private Attribute $price;

    private Attribute $categoryCode;

    protected function setUp(): void
    {
        parent::setUp();

        $type = AttributeType::create(['code' => 'text']);

        $this->name = $this->createAttribute($type, 'name', 0, ['product']);
        $this->price = $this->createAttribute($type, 'price', 1, ['product']);
        $this->categoryCode = $this->createAttribute($type, 'code', 0, ['category']);

        $this->registry = app(AttributeRegistry::class);
        app(SchemaCache::class)->clear();
    }

    private function createAttribute(AttributeType $type, string $code, int $sort, array $entityTypes): Attribute
    {
        $attribute = Attribute::create([
            'attribute_type_id' => $type->id,
            'code' => $code,
            'sort' => $sort,
            'required' => false,
            'localizable' => false,
            'multiple' => false,
            'unique' => false,
            'filterable' => false,
            'searchable' => false,
        ]);

        $attribute->entityTypes()->createMany(
            array_map(fn (string $entityType) => ['entity_type' => $entityType], $entityTypes)
        );
        $attribute->unsetRelation('entityTypes');

        // The `created` hook fired before the pivot rows existed.
        app(SchemaCache::class)->clear();

        return $attribute;
    }

    /** Insert a row straight into the tables, bypassing the model — simulates a write from another process. */
    private function insertRawAttribute(string $code, array $entityTypes): int
    {
        $id = DB::table('attributes')->insertGetId([
            'attribute_type_id' => $this->name->attribute_type_id,
            'code' => $code,
            'sort' => 2,
            'required' => false,
            'localizable' => false,
            'multiple' => false,
            'unique' => false,
            'filterable' => false,
            'searchable' => false,
        ]);

        DB::table('attribute_entity_types')->insert(array_map(
            fn (string $entityType) => ['attribute_id' => $id, 'entity_type' => $entityType],
            $entityTypes
        ));

        return $id;
    }

    /** Queries against the attributes table, ignoring the ones other registries warm themselves with. */
    private function queriesOnAttributes(): int
    {
        return count(array_filter(
            DB::getQueryLog(),
            static fn (array $query): bool => str_contains($query['query'], '"attributes"')
        ));
    }

    /** Start a fresh request: the container drops the instance, the sets it holds outlive it. */
    private function nextRequest(): void
    {
        app()->forgetScopedInstances();

        $this->registry = app(AttributeRegistry::class);

        DB::flushQueryLog();
        DB::disableQueryLog();
    }

    public function test_for_entity_type_returns_collection_keyed_by_id(): void
    {
        $products = $this->registry->all('product');

        $this->assertTrue($products->has($this->name->id));
        $this->assertTrue($products->has($this->price->id));
    }

    public function test_for_entity_type_excludes_attributes_of_other_entity_types(): void
    {
        $products = $this->registry->all('product');

        $this->assertFalse($products->has($this->categoryCode->id));
    }

    public function test_for_entity_type_caches_are_kept_separate_per_entity_type(): void
    {
        $products = $this->registry->all('product');
        $categories = $this->registry->all('category');

        $this->assertCount(2, $products);
        $this->assertCount(1, $categories);
    }

    public function test_for_entity_type_is_cached_after_first_call(): void
    {
        $first = $this->registry->all('product');
        $second = $this->registry->all('product');

        $this->assertSame($first, $second);
    }

    public function test_warming_one_entity_type_does_not_warm_another(): void
    {
        $this->registry->all('product');

        $this->createAttribute($this->categoryCode->type, 'seo_title', 1, ['category']);

        // Not yet cached for 'category', so the freshly created row is visible.
        $this->assertCount(2, $this->registry->all('category'));
    }

    public function test_creating_an_attribute_automatically_invalidates_the_cache(): void
    {
        $first = $this->registry->all('product');

        $this->createAttribute($this->name->type, 'weight', 2, ['product']);

        $second = $this->registry->all('product');

        $this->assertNotSame($first, $second);
        $this->assertCount(3, $second);
    }

    public function test_get_returns_attribute_model(): void
    {
        $attribute = $this->registry->get('product', $this->price->id);

        $this->assertInstanceOf(Attribute::class, $attribute);
        $this->assertSame('price', $attribute->code);
    }

    public function test_find_returns_the_attribute_of_the_entity_type_by_code(): void
    {
        $this->assertSame($this->price->id, $this->registry->find('product', 'price')->id);
        $this->assertSame($this->categoryCode->id, $this->registry->find('category', 'code')->id);
        $this->assertNull($this->registry->find('product', 'code'));
        $this->assertNull($this->registry->find('product', 'missing'));
    }

    public function test_a_request_works_with_copies_of_its_own(): void
    {
        $copy = $this->registry->get('product', $this->price->id);

        $this->assertSame($copy, $this->registry->find('product', 'price'), 'one copy per request');
        $this->assertSame($copy, $this->registry->definitions('product')->firstWhere('code', 'price'));
        $this->assertNotSame($this->registry->all('product')->get($this->price->id), $copy, 'the shared definition stays untouched');
        $this->assertSame('text', $copy->type->code);

        $this->nextRequest();

        $this->assertNotSame($copy, $this->registry->get('product', $this->price->id));
    }

    public function test_definitions_are_served_from_memory_on_the_next_request(): void
    {
        $this->registry->all('product');

        $this->nextRequest();
        DB::flushQueryLog();

        $this->registry->definitions('product');

        $this->assertSame(0, $this->queriesOnAttributes());
    }

    public function test_get_returns_null_for_missing_id(): void
    {
        $this->assertNull($this->registry->get('product', 9999));
    }

    public function test_get_does_not_leak_an_attribute_of_another_entity_type(): void
    {
        $this->assertNull($this->registry->get('product', $this->categoryCode->id));
    }

    public function test_an_edit_made_elsewhere_is_picked_up_on_the_next_request(): void
    {
        $this->assertSame('price', $this->registry->get('product', $this->price->id)->code);

        // Written straight to the table: the observer clearing the registry runs in the process
        // performing the write, which on a long-running server is not this one.
        DB::table('attributes')->where('id', $this->price->id)->update(['code' => 'cost', 'updated_at' => now()->addMinute()]);
        $this->changeSchemaElsewhere();

        $this->nextRequest();

        $this->assertSame('cost', $this->registry->get('product', $this->price->id)->code);
    }

    public function test_a_deletion_made_elsewhere_is_picked_up_on_the_next_request(): void
    {
        $this->assertCount(2, $this->registry->all('product'));

        DB::table('attributes')->where('id', $this->price->id)->delete();
        $this->changeSchemaElsewhere();

        $this->nextRequest();

        $this->assertCount(1, $this->registry->all('product'));
    }
}
