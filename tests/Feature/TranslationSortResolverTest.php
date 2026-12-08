<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Feature;

use Jurager\Eav\Filterable\TranslationSortResolver;
use Jurager\Eav\Models\AttributeGroup;
use Jurager\Eav\Registries\LocaleRegistry;
use Jurager\Eav\Tests\Fixtures\Product;
use Jurager\Eav\Tests\Fixtures\TranslatableEntity;

class TranslationSortResolverTest extends FeatureTestCase
{
    public function test_sorting_by_label_uses_the_current_requests_locale(): void
    {
        $english = $this->createLocale('en');
        $french = $this->createLocale('fr');

        $first = TranslatableEntity::create(['name' => 'first']);
        $second = TranslatableEntity::create(['name' => 'second']);
        $first->translations()->attach([$english->id => ['label' => 'Zulu'], $french->id => ['label' => 'Alpha']]);
        $second->translations()->attach([$english->id => ['label' => 'Alpha'], $french->id => ['label' => 'Zulu']]);

        app(LocaleRegistry::class)->set(['en']);

        $this->assertSame([$second->id, $first->id], $this->sorted('asc'));
        $this->assertSame([$first->id, $second->id], $this->sorted('desc'));

        app(LocaleRegistry::class)->set(['fr']);

        $this->assertSame([$first->id, $second->id], $this->sorted('asc'));
    }

    public function test_a_model_declaring_the_relation_without_the_trait_is_sorted_too(): void
    {
        $english = $this->createLocale('en');

        $first = AttributeGroup::create(['code' => 'first']);
        $second = AttributeGroup::create(['code' => 'second']);
        $first->translations()->attach($english->id, ['label' => 'Zulu']);
        $second->translations()->attach($english->id, ['label' => 'Alpha']);

        app(LocaleRegistry::class)->set(['en']);

        $this->assertSame([$second->id, $first->id], $this->sorted('asc', AttributeGroup::class));
    }

    public function test_other_fields_and_models_without_translations_are_left_alone(): void
    {
        $resolver = app(TranslationSortResolver::class);

        $this->assertFalse($resolver->resolve(TranslatableEntity::query(), 'name', 'asc', new TranslatableEntity()));
        $this->assertFalse($resolver->resolve(Product::query(), 'translations.label', 'asc', new Product()));
    }

    private function sorted(string $direction, string $model = TranslatableEntity::class): array
    {
        $query = $model::query();

        $this->assertTrue(app(TranslationSortResolver::class)->resolve($query, 'translations.label', $direction, $query->getModel()));

        return $query->pluck('id')->all();
    }
}
