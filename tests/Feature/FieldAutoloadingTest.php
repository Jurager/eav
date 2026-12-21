<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Feature;

use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Jurager\Eav\Enums\HeldBy;
use Jurager\Eav\Models\Attribute;
use Jurager\Eav\Models\AttributeType;
use Jurager\Eav\Models\EntityAttribute;
use Jurager\Eav\Registries\AttributeRegistry;
use Jurager\Eav\Registries\LocaleRegistry;
use Jurager\Eav\Registries\SchemaCache;
use Jurager\Eav\Tests\Fixtures\Product;

/** With Laravel's relationship autoloading, a field reads its values for every entity loaded together. */
class FieldAutoloadingTest extends FeatureTestCase
{
    private AttributeType $type;

    private Attribute $color;

    private Attribute $size;

    protected function setUp(): void
    {
        parent::setUp();

        $this->type = $this->createAttributeType('text');
        $this->color = $this->createAttribute($this->type, ['code' => 'color', 'inherit_from_parent' => true, 'held_by' => HeldBy::Both]);
        $this->size = $this->createAttribute($this->type, ['code' => 'size']);
    }

    public function test_a_field_is_read_for_every_entity_loaded_together(): void
    {
        $products = $this->products(['red', 'green', 'blue']);

        $queries = $this->valueQueries(fn () => $this->assertSame(['red', 'green', 'blue'], $products->map->color->all()));

        $this->assertCount(1, $queries);
    }

    public function test_entities_gathered_by_laravel_with_other_keys_are_read_together(): void
    {
        $this->products(['red', 'green', 'blue']);
        // Laravel hands over the models of a nested relation keyed as it gathered them.
        $gathered = Product::query()->orderBy('id')->get()->keyBy(static fn (Product $product): int => $product->id * 2 + 1)->withRelationshipAutoloading();

        $queries = $this->valueQueries(fn () => $this->assertSame(['red', 'green', 'blue'], $gathered->map->color->values()->all()));

        $this->assertCount(1, $queries);
    }

    public function test_only_the_attribute_a_field_needs_is_read(): void
    {
        $products = $this->products(['red', 'green']);
        $products->each(fn (Product $product) => $this->store($product, $this->size, 'XL'));

        [$query] = $this->valueQueries(fn () => $products->first()->color);

        $this->assertStringContainsString('"attribute_id" in (?)', $query['query']);
        $this->assertSame(['product', 1, 2, $this->color->id], $query['bindings']);
    }

    public function test_each_entity_reads_for_itself_without_relationship_autoloading(): void
    {
        $this->products(['red', 'green']);
        $products = Product::query()->orderBy('id')->get();

        $queries = $this->valueQueries(fn () => $this->assertSame(['red', 'green'], $products->map->color->all()));

        $this->assertCount(2, $queries);
    }

    public function test_an_entity_without_a_value_does_not_ask_for_it_again(): void
    {
        $products = $this->products(['red', null]);

        $queries = $this->valueQueries(function () use ($products): void {
            $this->assertSame(['red', null], $products->map->color->all());
            $this->assertNull($products->last()->color);
        });

        $this->assertCount(1, $queries);
    }

    public function test_values_loaded_with_the_entities_are_not_read_again(): void
    {
        $products = $this->products(['red', 'green'])->load('attribute_values');

        $this->assertSame([], $this->valueQueries(fn () => $this->assertSame(['red', 'green'], $products->map->color->all())));
    }

    public function test_translations_of_listed_values_are_read_for_every_entity_loaded_together(): void
    {
        $en = $this->createLocale('en');
        $title = $this->createAttribute($this->type, ['code' => 'title', 'localizable' => true]);

        foreach (['First', 'Second', 'Third'] as $label) {
            $this->store($this->createProduct(), $title, null)->translations()->attach($en->id, ['label' => $label]);
        }

        app(LocaleRegistry::class)->set(['en']);
        $products = Product::query()->orderBy('id')->get()->withRelationshipAutoloading()->load('attribute_values');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $listed = $products->map(static fn (Product $product): array => $product->eav()->values()->map(static fn (EntityAttribute $row): string => $row->translations->sole()->pivot->label)->all())->all();
        $queries = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, '"entity_translations"'));
        DB::disableQueryLog();

        $this->assertSame([['First'], ['Second'], ['Third']], $listed);
        $this->assertCount(1, $queries);
    }

    public function test_a_listed_value_without_a_translation_is_taken_from_the_parent(): void
    {
        $en = $this->createLocale('en');
        $ru = $this->createLocale('ru');
        $title = $this->createAttribute($this->type, ['code' => 'title', 'localizable' => true, 'inherit_from_parent' => true, 'held_by' => HeldBy::Both]);
        $parent = $this->createProduct();
        $this->store($parent, $title, null)->translations()->attach($en->id, ['label' => 'Parent']);

        foreach (['Свой', 'Другой'] as $label) {
            $variant = Product::create(['name' => 'Variant', 'parent_id' => $parent->id]);
            $this->store($variant, $title, null)->translations()->attach($ru->id, ['label' => $label]);
        }

        $listed = function (string $locale): array {
            app(LocaleRegistry::class)->set([$locale]);
            $variants = Product::query()->whereNotNull('parent_id')->orderBy('id')->get()->withRelationshipAutoloading()->load('attribute_values');

            DB::flushQueryLog();
            DB::enableQueryLog();
            $owners = $variants->map(static fn (Product $variant): array => $variant->eav()->values()->map(static fn (EntityAttribute $row): bool => $row->entity_id === $variant->id)->all())->all();
            $queries = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, '"entity_translations"'));
            DB::disableQueryLog();
            $this->assertLessThanOrEqual(2, count($queries), 'One query for the variants and one for their parents at most.');

            return $owners;
        };

        $this->assertSame([[false], [false]], $listed('en'));
        $this->assertSame([[true], [true]], $listed('ru'));
    }

    public function test_variants_loaded_together_inherit_from_their_parents(): void
    {
        $parents = $this->products(['red', 'green']);

        foreach ([[$parents[0], null], [$parents[0], 'blue'], [$parents[1], null]] as [$parent, $own]) {
            $variant = Product::create(['name' => 'Variant', 'parent_id' => $parent->id]);

            if ($own !== null) {
                $this->store($variant, $this->color, $own);
            }
        }

        $variants = Product::query()->whereNotNull('parent_id')->orderBy('id')->get()->withRelationshipAutoloading();

        $queries = $this->valueQueries(fn () => $this->assertSame(['red', 'blue', 'green'], $variants->map->color->all()));

        $this->assertCount(1, $queries);
    }

    public function test_attributes_of_inherited_values_are_read_for_every_parent_at_once(): void
    {
        foreach (['first', 'second', 'third'] as $code) {
            $parent = $this->createProduct();
            $this->store($parent, $this->createAttribute($this->type, ['code' => $code, 'inherit_from_parent' => true]), $code);
            Product::create(['name' => 'Variant', 'parent_id' => $parent->id]);
        }

        app(SchemaCache::class)->clear();
        $variants = Product::query()->whereNotNull('parent_id')->orderBy('id')->get()->withRelationshipAutoloading()->load('attribute_values');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $listed = $variants->map(static fn (Product $variant): array => $variant->eav()->values(['first', 'third'])->pluck('value')->all())->all();
        $queries = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, 'from "attributes"'));
        DB::disableQueryLog();

        $this->assertSame([['first'], [], ['third']], $listed);
        $this->assertCount(1, $queries);
    }

    public function test_related_entities_are_read_together_too(): void
    {
        foreach ($this->products(['red', 'green']) as $parent) {
            Product::create(['name' => 'Variant', 'parent_id' => $parent->id]);
        }

        $variants = Product::query()->whereNotNull('parent_id')->orderBy('id')->get()->withRelationshipAutoloading();

        $queries = $this->valueQueries(fn () => $this->assertSame(['red', 'green'], $variants->map(fn (Product $variant) => $variant->parent->color)->all()));

        $this->assertCount(1, $queries);
    }

    public function test_a_value_written_after_reading_ahead_is_seen(): void
    {
        $products = $this->products(['red', 'green']);
        $products->first()->color;

        $same = Product::query()->find($products->last()->id);
        $same->eav()->set('color', 'blue');
        $same->save();

        $this->assertSame('blue', $products->last()->color);
    }

    public function test_a_value_removed_after_reading_ahead_is_not_seen(): void
    {
        $products = $this->products(['red', 'green']);
        $products->first()->color;

        Product::query()->find($products->last()->id)->eav()->detach([$this->color->id]);

        $this->assertNull($products->last()->color);
    }

    public function test_reading_and_writing_in_turn_reads_every_entity_together_once(): void
    {
        $products = $this->products(['red', 'green', 'blue', 'white']);

        $queries = $this->valueQueries(function () use ($products): void {
            foreach ($products as $product) {
                $product->eav()->set('size', "for {$product->color}")->save();
            }
        });

        $together = array_filter($queries, static fn (array $query): bool => array_slice($query['bindings'], 1, 4) === [1, 2, 3, 4]);

        $this->assertCount(2, $together, 'One for each attribute, however many entities are written.');
        $this->assertSame(['for red', 'for green', 'for blue', 'for white'], Product::query()->orderBy('id')->get()->map->size->all());
    }

    public function test_a_reloaded_entity_reads_again(): void
    {
        $products = $this->products(['red', 'green']);
        $products->first()->color;

        DB::table('entity_attribute')->where('entity_id', $products->first()->id)->update(['value_text' => 'blue']);

        $this->assertSame('blue', $products->first()->refresh()->color);
    }

    public function test_copies_of_entities_do_not_read_the_whole_collection_each(): void
    {
        $products = $this->products(['red', 'green', 'blue']);

        $queries = $this->valueQueries(function () use ($products): void {
            $this->assertSame(['red', 'green', 'blue'], $products->map(static fn (Product $product) => (clone $product)->color)->all());
        });

        $this->assertCount(4, $queries, 'The collection once, then each copy for itself.');
    }

    public function test_values_in_every_language_are_read_at_once(): void
    {
        $en = $this->createLocale('en');
        $ru = $this->createLocale('ru');
        $title = $this->createAttribute($this->type, ['code' => 'title', 'localizable' => true]);
        $products = $this->products([null, null]);

        foreach ($products as $i => $product) {
            $this->store($product, $title, null)->translations()->attach([$en->id => ['label' => "Title {$i}"], $ru->id => ['label' => "Название {$i}"]]);
        }

        app(LocaleRegistry::class)->set(['en']);

        $queries = $this->valueQueries(function () use ($products, $ru): void {
            $this->assertSame(['Title 0', 'Title 1'], $products->map->title->all());
            $this->assertSame(['Название 0', 'Название 1'], $products->map(fn (Product $product) => $product->eav()->value('title', $ru->id))->all());
        });

        $this->assertCount(1, $queries);
    }

    public function test_several_values_keep_the_order_they_were_written_in(): void
    {
        $tags = $this->createAttribute($this->type, ['code' => 'tags', 'multiple' => true]);
        $products = $this->products([null, null]);

        foreach (['b', 'a', 'c'] as $tag) {
            $products->each(fn (Product $product) => $this->store($product, $tags, "{$tag}{$product->id}"));
        }

        $this->assertSame([['b1', 'a1', 'c1'], ['b2', 'a2', 'c2']], $products->map->tags->all());
    }

    public function test_entities_of_different_types_in_one_class_do_not_mix_up_their_values(): void
    {
        $class = new class extends Product
        {
            public function getEntityType(): string
            {
                return $this->name === 'Service' ? 'service' : 'product';
            }
        };

        $duration = $this->createAttribute($this->type, ['code' => 'duration', 'entity_types' => ['product', 'service']]);

        foreach (['Product', 'Service', 'Service'] as $name) {
            $entity = $class::create(['name' => $name]);
            $this->store($entity, $duration, "{$name} {$entity->id}");
        }

        // A value another type holds under the same key.
        EntityAttribute::create(['entity_type' => 'product', 'entity_id' => 2, 'attribute_id' => $duration->id, 'value_text' => 'Product 2']);

        $entities = $class::query()->orderBy('id')->get()->withRelationshipAutoloading();

        $this->assertSame(['Product 1', 'Service 2', 'Service 3'], $entities->map->duration->all());
    }

    public function test_an_entity_that_has_read_a_field_can_be_queued(): void
    {
        $products = $this->products(['red', 'green']);
        $products->first()->color;

        $this->assertSame('red', unserialize(serialize($products->first()))->color);
    }

    /**
     * @param  list<string|null>  $colors
     * @return Collection<int, Product>
     */
    private function products(array $colors): Collection
    {
        foreach ($colors as $color) {
            $product = $this->createProduct();

            if ($color !== null) {
                $this->store($product, $this->color, $color);
            }
        }

        // Definitions are read once per process, values are what is counted here.
        app(AttributeRegistry::class)->all('product');

        return Product::query()->orderBy('id')->get()->withRelationshipAutoloading();
    }

    private function store(Product $product, Attribute $attribute, ?string $value): EntityAttribute
    {
        return EntityAttribute::create(['entity_type' => $product->getEntityType(), 'entity_id' => $product->id, 'attribute_id' => $attribute->id, 'value_text' => $value]);
    }

    /** @return list<array{query: string, bindings: list<mixed>}> */
    private function valueQueries(Closure $work): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $work();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return array_values(array_filter($queries, static fn (array $query): bool => str_starts_with($query['query'], 'select * from "entity_attribute"')));
    }
}
