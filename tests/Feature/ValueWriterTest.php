<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Jurager\Eav\Attributes\ValueWriter;
use Jurager\Eav\Facades\Attributes;
use Jurager\Eav\Fields\Text;
use Jurager\Eav\Models\Attribute;
use Jurager\Eav\Models\AttributeType;
use Jurager\Eav\Registries\EnumRegistry;
use Jurager\Eav\Registries\LocaleRegistry;

class ValueWriterTest extends FeatureTestCase
{
    private AttributeType $textType;

    private Attribute $titleAttr;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createLocale('en');
        $this->textType = $this->createAttributeType('text');
        $this->titleAttr = $this->createAttribute($this->textType, ['code' => 'title']);
    }

    private function makeTextField(Attribute $attribute, string $value): Text
    {
        $registry = app(LocaleRegistry::class);
        $field = new Text($attribute, $registry, app(EnumRegistry::class));
        $field->fill($value);

        return $field;
    }

    private function writer(): ValueWriter
    {
        return app(ValueWriter::class);
    }

    // -----------------------------------------------------------------------
    // write()
    // -----------------------------------------------------------------------

    public function test_write_inserts_a_new_row(): void
    {
        $product = $this->createProduct();

        $this->writer()->write('product', [$product->id => [$this->makeTextField($this->titleAttr, 'Hello')]]);

        $row = DB::table('entity_attribute')
            ->where('entity_type', 'product')
            ->where('entity_id', $product->id)
            ->where('attribute_id', $this->titleAttr->id)
            ->first();

        $this->assertNotNull($row);
        $this->assertSame('Hello', $row->value_text);
    }

    public function test_write_updates_existing_row(): void
    {
        $product = $this->createProduct();

        $this->writer()->write('product', [$product->id => [$this->makeTextField($this->titleAttr, 'First')]]);
        $this->writer()->write('product', [$product->id => [$this->makeTextField($this->titleAttr, 'Second')]]);

        $count = DB::table('entity_attribute')
            ->where('entity_type', 'product')
            ->where('entity_id', $product->id)
            ->count();

        $this->assertSame(1, $count);

        $row = DB::table('entity_attribute')
            ->where('entity_type', 'product')
            ->where('entity_id', $product->id)
            ->first();

        $this->assertSame('Second', $row->value_text);
    }

    public function test_write_does_nothing_without_fields(): void
    {
        $product = $this->createProduct();

        $this->writer()->write('product', []);
        $this->writer()->write('product', [$product->id => []]);

        $this->assertSame(0, DB::table('entity_attribute')->count());
    }

    // -----------------------------------------------------------------------
    // save() through the manager
    // -----------------------------------------------------------------------

    public function test_save_persists_single_field(): void
    {
        $product = $this->createProduct();

        $product->eav()->set('title', 'Saved')->save('title');

        $row = DB::table('entity_attribute')
            ->where('entity_type', 'product')
            ->where('entity_id', $product->id)
            ->first();

        $this->assertNotNull($row);
        $this->assertSame('Saved', $row->value_text);
    }

    // -----------------------------------------------------------------------
    // replace() — atomic swap
    // -----------------------------------------------------------------------

    public function test_replace_removes_rows_not_in_the_new_set(): void
    {
        $priceAttr = $this->createAttribute($this->textType, ['code' => 'price']);
        $product = $this->createProduct();

        $this->writer()->write('product', [$product->id => [
            $this->makeTextField($this->titleAttr, 'Widget'),
            $this->makeTextField($priceAttr, '9.99'),
        ]]);

        // Replace with only title
        $this->writer()->replace($product, [$this->makeTextField($this->titleAttr, 'New Widget')]);

        $rows = DB::table('entity_attribute')
            ->where('entity_type', 'product')
            ->where('entity_id', $product->id)
            ->get();

        $this->assertCount(1, $rows);
        $this->assertSame((string) $this->titleAttr->id, (string) $rows->first()->attribute_id);
        $this->assertSame('New Widget', $rows->first()->value_text);
    }

    // -----------------------------------------------------------------------
    // detach() — remove by attribute IDs
    // -----------------------------------------------------------------------

    public function test_detach_removes_rows_for_given_attribute_ids(): void
    {
        $product = $this->createProduct();

        $this->writer()->write('product', [$product->id => [$this->makeTextField($this->titleAttr, 'To Delete')]]);
        $this->writer()->detach($product, [$this->titleAttr->id]);

        $this->assertSame(0, DB::table('entity_attribute')
            ->where('entity_type', 'product')
            ->where('entity_id', $product->id)
            ->count());
    }

    public function test_detach_does_nothing_when_no_rows_exist(): void
    {
        $product = $this->createProduct();

        $this->writer()->detach($product, [$this->titleAttr->id]);

        $this->assertSame(0, DB::table('entity_attribute')->count());
    }

    // -----------------------------------------------------------------------
    // Many entities at once
    // -----------------------------------------------------------------------

    public function test_write_persists_multiple_entities(): void
    {
        $p1 = $this->createProduct('P1');
        $p2 = $this->createProduct('P2');

        $this->writer()->write('product', [
            $p1->id => [$this->makeTextField($this->titleAttr, 'First')],
            $p2->id => [$this->makeTextField($this->titleAttr, 'Second')],
        ]);

        $rows = DB::table('entity_attribute')
            ->where('entity_type', 'product')
            ->orderBy('entity_id')
            ->get();

        $this->assertCount(2, $rows);
        $this->assertSame('First', $rows[0]->value_text);
        $this->assertSame('Second', $rows[1]->value_text);
    }

    // -----------------------------------------------------------------------
    // Multiple values (multiple=true)
    // -----------------------------------------------------------------------

    // -----------------------------------------------------------------------
    // sync(onError) — per-entity retry must not poison a surrounding transaction
    // -----------------------------------------------------------------------

    public function test_sync_with_on_error_keeps_the_connection_usable_after_a_failure(): void
    {
        $p1 = $this->createProduct('P1');
        $p2 = $this->createProduct('P2');

        // An attribute referenced by a field but no longer present in the DB: its
        // entity_attribute row will fail the attribute_id foreign key at insert time,
        // forcing the chunk-wide persist to fail and fall back to the per-entity retry.
        $danglingAttr = $this->createAttribute($this->textType, ['code' => 'temp']);

        // The schema read now still holds the attribute deleted below.
        $schema = Attributes::schema('product');
        $schema->attributes();

        // The test connection doesn't enable FK enforcement by default; turn it on so the
        // dangling attribute_id below actually fails at insert time, as it would on the
        // production pgsql driver. forceDelete() is required — Attribute uses SoftDeletes,
        // so a plain delete() would leave the row in place and the FK intact.
        $this->enforceForeignKeys();
        Attribute::query()->whereKey($danglingAttr->id)->forceDelete();

        $batch = collect([
            ['entity' => $p1, 'data' => ['title' => 'Good']],
            ['entity' => $p2, 'data' => ['temp' => 'Orphan']],
        ]);

        $failed = [];

        // Mirrors how ProductImporter now wraps a whole import batch in one transaction:
        // sync() runs nested inside it, so its internal retry must use savepoints, not
        // raw autocommit statements, or a real failure here would abort everything above it.
        //
        // Note: SQLite (this suite's driver) doesn't poison a transaction after a failed
        // statement the way pgsql does, so this assertion passes even without the fix —
        // it documents the intended behavior but can't catch a regression on its own. The
        // fix was verified directly against pgsql (production driver) via a manual repro.
        DB::transaction(function () use ($batch, $schema, $p1, &$failed): void {
            Attributes::sync($batch, $schema, onError: function (\Throwable $e, $entity) use (&$failed): void {
                $failed[] = $entity->id;
            });

            // If the failed retry above left the transaction poisoned, this query throws.
            $this->assertSame(1, DB::table('entity_attribute')
                ->where('entity_type', 'product')
                ->where('entity_id', $p1->id)
                ->count());
        });

        $this->assertSame([$p2->id], $failed);
        $this->assertSame('Good', DB::table('entity_attribute')
            ->where('entity_type', 'product')->where('entity_id', $p1->id)->first()->value_text);
        $this->assertSame(0, DB::table('entity_attribute')
            ->where('entity_type', 'product')->where('entity_id', $p2->id)->count());
    }

    public function test_persist_multiple_values_inserts_multiple_rows(): void
    {
        $multiAttr = $this->createAttribute($this->textType, [
            'code' => 'tags',
            'multiple' => true,
        ]);

        $product = $this->createProduct();

        $field = new Text($multiAttr, app(LocaleRegistry::class), app(EnumRegistry::class));
        $field->fill(['tag1', 'tag2', 'tag3']);

        $this->writer()->write('product', [$product->id => [$field]]);

        $count = DB::table('entity_attribute')
            ->where('entity_type', 'product')
            ->where('entity_id', $product->id)
            ->where('attribute_id', $multiAttr->id)
            ->count();

        $this->assertSame(3, $count);
    }

    public function test_sync_reports_the_failing_entity_when_another_type_shares_its_key(): void
    {
        \Illuminate\Support\Facades\Schema::create('services', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        $product = $this->createProduct('P1');
        $service = \Jurager\Eav\Tests\Fixtures\Service::query()->create(['name' => 'S1']);
        $this->assertSame($product->getKey(), $service->getKey());

        $dangling = $this->createAttribute($this->textType, ['code' => 'temp', 'entity_types' => ['service']]);

        $services = Attributes::schema('service');
        $services->attributes();

        $this->enforceForeignKeys();
        Attribute::query()->whereKey($dangling->id)->forceDelete();

        $failed = [];
        $onError = function (\Throwable $e, $entity) use (&$failed): void {
            $failed[] = $entity;
        };

        Attributes::sync(collect([['entity' => $service, 'data' => ['temp' => 'Orphan']]]), $services, onError: $onError);
        Attributes::sync(collect([['entity' => $product, 'data' => ['title' => 'Good']]]), onError: $onError);

        $this->assertCount(1, $failed);
        $this->assertInstanceOf(\Jurager\Eav\Tests\Fixtures\Service::class, $failed[0]);

        \Illuminate\Support\Facades\Schema::drop('services');
    }

    /** SQLite checks foreign keys only when asked to; other drivers always do. */
    private function enforceForeignKeys(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = ON');
        }
    }
}
