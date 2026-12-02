<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Feature\Translator;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Jurager\Eav\Facades\Schema;
use Jurager\Eav\Facades\Translator;
use Jurager\Eav\Tests\Feature\FeatureTestCase;

class LangLabelsTest extends FeatureTestCase
{
    public function test_only_locales_whose_lang_files_have_the_key_get_a_label(): void
    {
        $this->createAttributeType('text');
        $this->createLocale('en');
        $this->createLocale('ru');
        $this->createLocale('kk');
        Lang::addLines(['base.attributes.name' => 'Name'], 'en');
        Lang::addLines(['base.attributes.name' => 'Имя'], 'ru');

        $attribute = Schema::attribute('name', 'product')->type('text')->labels('base.attributes.name')->create();
        $labels = $attribute->translations->pluck('pivot.label', 'code')->all();

        $this->assertSame('Name', $labels['en']);
        $this->assertSame('Имя', $labels['ru']);
        $this->assertArrayNotHasKey('kk', $labels);
    }

    public function test_an_array_value_gives_the_label_and_its_params(): void
    {
        $type = $this->createAttributeType('number');
        $attribute = $this->createAttribute($type, ['code' => 'weight']);
        $this->createLocale('en');
        Lang::addLines(['base.units.kg' => ['label' => 'Kilogram', 'short_name' => 'kg', 'note' => 'ignored']], 'en');

        Translator::for($attribute)->labels('base.units.kg')->save();
        $row = DB::table('entity_translations')->where('entity_id', $attribute->id)->sole();

        $this->assertSame('Kilogram', $row->label);
        $this->assertSame(['short_name' => 'kg'], json_decode($row->params, true));
    }

    public function test_group_and_enum_builders_take_labels_from_lang(): void
    {
        $type = $this->createAttributeType('select');
        $attribute = $this->createAttribute($type, ['code' => 'color']);
        $this->createLocale('en');
        Lang::addLines(['base.groups.default' => 'Main', 'base.options.color.red' => 'Red'], 'en');

        $group = Schema::group('default')->labels('base.groups.default')->create();
        $enum = Schema::enum($attribute, 'red')->labels('base.options.color.red')->create();

        $this->assertSame(['en' => 'Main'], $group->translations->pluck('pivot.label', 'code')->all());
        $this->assertSame(['en' => 'Red'], $enum->translations->pluck('pivot.label', 'code')->all());
    }

    public function test_a_key_missing_everywhere_queues_no_label(): void
    {
        $this->createAttributeType('text');
        $this->createLocale('en');

        $attribute = Schema::attribute('name', 'product')->type('text')->labels('base.attributes.missing')->create();

        $this->assertCount(0, $attribute->translations);
    }
}
