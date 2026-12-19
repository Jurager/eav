<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Jurager\Eav\Models\Attribute;
use Jurager\Eav\Models\AttributeGroup;
use Jurager\Eav\Models\EntityAttribute;
use Jurager\Eav\Registries\LocaleRegistry;
use Jurager\Eav\Tests\Fixtures\Product;
use Jurager\Eav\Translation\TranslationRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use WeakReference;

/** A worker keeps definitions from one request to the next, but not the labels read in the language of a request. */
class RequestLanguageTest extends FeatureTestCase
{
    private EntityAttribute $value;

    protected function setUp(): void
    {
        parent::setUp();

        Relation::morphMap(['attribute' => Attribute::class, 'attribute_group' => AttributeGroup::class]);

        $locales = [$this->createLocale('en')->id, $this->createLocale('ru')->id];
        $group = AttributeGroup::create(['code' => 'main']);
        $attribute = $this->createAttribute($this->createAttributeType('text'), ['code' => 'color', 'attribute_group_id' => $group->id]);

        foreach ([[$group, ['Main', 'Основное']], [$attribute, ['Color', 'Цвет']]] as [$model, $labels]) {
            app(TranslationRepository::class)->save($model, array_map(static fn (int $id, string $label): array => ['locale_id' => $id, 'label' => $label], $locales, $labels));
        }

        $this->value = EntityAttribute::create(['entity_type' => 'product', 'entity_id' => $this->createProduct()->id, 'attribute_id' => $attribute->id, 'value_text' => 'red']);
    }

    public function test_labels_come_in_the_language_of_each_request(): void
    {
        $this->assertSame(['Цвет', 'Основное'], $this->labels('ru'));
        $this->assertSame(['Color', 'Main'], $this->labels('en'));
        $this->assertSame(['Цвет', 'Основное'], $this->labels('ru'));
    }

    public function test_labels_read_on_demand_come_in_the_language_of_each_request(): void
    {
        $this->assertSame(['Цвет', 'Основное'], $this->labels('ru', eager: false));
        $this->assertSame(['Color', 'Main'], $this->labels('en', eager: false));
    }

    /** @return array<string, array{bool}> */
    public static function reads(): array
    {
        return ['with the values' => [true], 'on demand' => [false]];
    }

    #[DataProvider('reads')]
    public function test_definitions_do_not_hold_on_to_the_models_of_a_request(bool $eager): void
    {
        app()->forgetScopedInstances();

        $products = Product::query()->get()->withRelationshipAutoloading();
        $eager && $products->load(['attribute_values.attribute.translations', 'attribute_values.attribute.group.translations']);
        $attribute = $products->first()->attribute_values->first()->attribute;
        $attribute->type;
        $attribute->group->translations;
        $product = WeakReference::create($products->first());

        unset($products, $attribute);
        app()->forgetScopedInstances();
        gc_collect_cycles();

        $this->assertNull($product->get());
        $this->assertSame('color', EntityAttribute::query()->find($this->value->id)->attribute->code);
    }

    public function test_definitions_read_in_one_request_share_their_relations(): void
    {
        app()->forgetScopedInstances();

        $first = EntityAttribute::query()->find($this->value->id)->attribute;
        $first->translations;

        $this->assertTrue(EntityAttribute::query()->find($this->value->id)->attribute->relationLoaded('translations'));
    }

    /** @return list<string> Labels of the attribute and its group as the next request reads them. */
    private function labels(string $locale, bool $eager = true): array
    {
        app()->forgetScopedInstances();
        app(LocaleRegistry::class)->set([$locale]);

        $attribute = EntityAttribute::query()
            ->when($eager, static fn ($query) => $query->with(['attribute.translations', 'attribute.group.translations']))
            ->find($this->value->id)
            ->attribute;

        return array_map(static fn (Model $model): string => $model->translations->sole()->pivot->label, [$attribute, $attribute->group]);
    }
}
