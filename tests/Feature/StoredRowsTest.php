<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Jurager\Eav\Models\EntityAttribute;
use Jurager\Eav\Models\Locale;

/** Values and locales are built as copies of one blank model, which must not show. */
class StoredRowsTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $attribute = $this->createAttribute($this->createAttributeType('text'), ['code' => 'color']);

        foreach (['red', 'green'] as $i => $color) {
            EntityAttribute::create([
                'entity_type' => 'product', 'entity_id' => $i + 1, 'attribute_id' => $attribute->id,
                'value_text' => $color, 'value_boolean' => $i === 0, 'value_date' => '2026-12-19',
            ]);
        }
    }

    public function test_rows_do_not_share_state(): void
    {
        [$red, $green] = EntityAttribute::query()->orderBy('id')->get()->all();

        $red->value_text = 'blue';
        $red->setRelation('entity', $this->createProduct());
        $red->makeHidden('value_text');

        $this->assertSame('green', $green->value_text);
        $this->assertFalse($green->isDirty());
        $this->assertFalse($green->relationLoaded('entity'));
        $this->assertArrayHasKey('value_text', $green->toArray());
    }

    public function test_rows_are_ordinary_stored_models(): void
    {
        $value = EntityAttribute::query()->orderBy('id')->first();

        $this->assertTrue($value->exists);
        $this->assertFalse($value->wasRecentlyCreated);
        $this->assertTrue($value->value_boolean);
        $this->assertInstanceOf(Carbon::class, $value->value_date);

        $value->update(['value_text' => 'blue']);

        $this->assertSame('blue', $value->fresh()->value_text);
        $this->assertSame('blue', $value->refresh()->value_text);
        $this->assertFalse($value->replicate()->exists);
        $this->assertSame('green', EntityAttribute::query()->latest('id')->first()->value_text);
    }

    public function test_rows_keep_the_connection_they_were_read_from(): void
    {
        $primary = DB::connection();
        config(['database.connections.replica' => ['driver' => 'replica']]);
        DB::extend('replica', static fn () => new ($primary::class)($primary->getPdo(), $primary->getDatabaseName(), '', ['name' => 'replica']));

        $this->assertSame('replica', EntityAttribute::on('replica')->first()->getConnectionName());
        $this->assertSame('testing', EntityAttribute::query()->first()->getConnectionName());
    }

    public function test_listeners_hear_of_every_row(): void
    {
        $heard = [];
        EntityAttribute::retrieved(static function (EntityAttribute $value) use (&$heard): void {
            $heard[] = $value->value_text;
        });
        Event::listen('eloquent.retrieved: *', static function (string $event, array $models) use (&$heard): void {
            if ($models[0] instanceof Locale) {
                $heard[] = $models[0]->code;
            }
        });

        $this->createLocale('en');
        EntityAttribute::query()->orderBy('id')->get();
        Locale::query()->get();

        $this->assertSame(['red', 'green', 'en'], $heard);
    }
}
