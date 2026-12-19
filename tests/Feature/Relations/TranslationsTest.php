<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Feature\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Jurager\Eav\Models\EntityTranslation;
use Jurager\Eav\Models\Locale;
use Jurager\Eav\Relations\Translations;
use Jurager\Eav\Tests\Feature\FeatureTestCase;
use Jurager\Eav\Tests\Fixtures\TranslatableEntity;

/** Labels of a model are built in bulk, and are the ones Laravel's own relation gives. */
class TranslationsTest extends FeatureTestCase
{
    private Locale $en;

    private Locale $ru;

    protected function setUp(): void
    {
        parent::setUp();

        Relation::morphMap(['translatable' => TranslatableEntity::class]);

        $this->en = $this->createLocale('en');
        $this->ru = $this->createLocale('ru');

        TranslatableEntity::create(['name' => 'first'])->translations()->attach([
            $this->en->id => ['label' => 'First', 'params' => ['hint' => 'One']],
            $this->ru->id => ['label' => 'Первый', 'params' => null],
        ]);
        TranslatableEntity::create(['name' => 'second'])->translations()->attach($this->en->id, ['label' => 'Second']);
    }

    public function test_labels_are_the_ones_laravel_reads(): void
    {
        $model = new class extends TranslatableEntity
        {
            public function getMorphClass(): string
            {
                return 'translatable';
            }

            public function native(): MorphToMany
            {
                return $this->morphToMany(Locale::class, 'entity', 'entity_translations', 'entity_id', 'locale_id')
                    ->using(EntityTranslation::class)
                    ->withPivot(['id', 'label', 'params'])
                    ->withTimestamps();
            }
        };

        $entities = $model::query()->with(['translations', 'native'])->orderBy('id')->get();

        $this->assertInstanceOf(Translations::class, $model->translations());
        $this->assertSame([2, 1], $entities->map->translations->map->count()->all());

        foreach ($entities as $entity) {
            foreach ([$entity->translations, $entity->translations()->get()] as $translations) {
                $this->assertEquals($entity->native->toArray(), $translations->toArray());

                foreach ($translations as $i => $locale) {
                    $native = $entity->native[$i];

                    $this->assertSame($native->getAttributes(), $locale->getAttributes());
                    $this->assertSame($native->pivot::class, $locale->pivot::class);
                    $this->assertEquals($native->pivot->getAttributes(), $locale->pivot->getAttributes());
                    $this->assertSame($native->pivot->getTable(), $locale->pivot->getTable());
                    $this->assertSame($native->pivot->timestamps, $locale->pivot->timestamps);
                    $this->assertFalse($locale->pivot->isDirty());
                    $this->assertTrue($locale->pivot->exists);
                }
            }
        }
    }

    public function test_labels_are_cast_and_do_not_share_state(): void
    {
        [$en, $ru] = TranslatableEntity::query()->first()->translations->sortBy('id')->values()->all();

        $this->assertSame(['hint' => 'One'], $en->pivot->params);
        $this->assertNull($ru->pivot->params);
        $this->assertInstanceOf(Carbon::class, $en->pivot->created_at);

        $en->pivot->label = 'Changed';

        $this->assertTrue($en->pivot->isDirty());
        $this->assertSame('Первый', $ru->pivot->label);
        $this->assertFalse($ru->pivot->isDirty());
    }

    public function test_labels_can_be_changed_through_the_relation(): void
    {
        $entity = TranslatableEntity::query()->first();

        $entity->translations()->updateExistingPivot($this->en->id, ['label' => 'Updated']);
        $entity->translations->firstWhere('code', 'ru')->pivot->update(['label' => 'Обновлён']);
        $this->assertSame(['Updated', 'Обновлён'], $this->labels($entity));

        $entity->translations()->sync([$this->ru->id => ['label' => 'Один']]);
        $this->assertSame(['Один'], $this->labels($entity));

        $entity->translations->sole()->pivot->delete();
        $this->assertSame([], $this->labels($entity));
        $this->assertSame(['Second'], $this->labels(TranslatableEntity::query()->latest('id')->first()));
    }

    public function test_entities_are_found_by_their_labels(): void
    {
        $this->assertSame(['second'], TranslatableEntity::query()->whereHas('translations', static fn ($query) => $query->where('entity_translations.label', 'Second'))->pluck('name')->all());
    }

    public function test_labels_are_linked_back_to_their_models_when_laravel_is_asked_to(): void
    {
        $pivot = new class extends EntityTranslation
        {
            public function locale(): BelongsTo
            {
                return $this->belongsTo(Locale::class);
            }
        };

        $locale = TranslatableEntity::query()->first()->translations()->using($pivot::class)->chaperone(related: 'locale')->first();

        $this->assertSame($locale, $locale->pivot->getRelation('locale'));
        $this->assertSame('First', $locale->pivot->label);
    }

    /** @return list<string> */
    private function labels(Model $entity): array
    {
        return $entity->load('translations')->translations->sortBy('id')->pluck('pivot.label')->values()->all();
    }
}
