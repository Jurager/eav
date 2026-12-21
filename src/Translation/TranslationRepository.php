<?php

declare(strict_types=1);

namespace Jurager\Eav\Translation;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Jurager\Eav\Eav;
use Jurager\Eav\Registries\SchemaCache;

/**
 * Writes the `entity_translations` rows holding the labels of any model.
 */
class TranslationRepository
{
    public function __construct(private readonly SchemaCache $cache) {}

    /**
     * Save the labels of a model, removing those of the other locales unless partial.
     */
    public function save(Model $model, array $translations, bool $partial = false): void
    {
        $labels = self::labels($translations);

        if (! $partial) {
            Eav::$entityTranslationModel::query()
                ->where('entity_type', $model->getMorphClass())
                ->where('entity_id', $model->getKey())
                ->whereNotIn('locale_id', array_keys($labels))
                ->delete();
        }

        $this->batch([[$model, $labels]]);
    }

    /**
     * Save the labels of many models, keeping those of the other locales.
     *
     * @param  iterable<array{Model, array}>  $modelsWithTranslations
     */
    public function batch(iterable $modelsWithTranslations, ?Carbon $timestamp = null): void
    {
        $timestamp ??= now();
        $rows = [];

        foreach ($modelsWithTranslations as [$model, $translations]) {
            foreach (self::labels($translations) as $localeId => $translation) {
                $params = array_filter([
                    'short_name' => $translation['short_name'] ?? null,
                    'hint' => $translation['hint'] ?? null,
                    'placeholder' => $translation['placeholder'] ?? null,
                ], static fn (mixed $value): bool => $value !== null);

                $rows[] = [
                    'entity_type' => $model->getMorphClass(),
                    'entity_id' => $model->getKey(),
                    'locale_id' => $localeId,
                    'label' => $translation['label'],
                    'params' => $params !== [] ? json_encode($params, JSON_THROW_ON_ERROR) : null,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
            }
        }

        foreach (array_chunk($rows, 1000) as $chunk) {
            Eav::$entityTranslationModel::query()
                ->upsert($chunk, ['entity_type', 'entity_id', 'locale_id'], ['label', 'params', 'updated_at']);
        }

        // Labels belong to the schema: every process reads them again.
        $this->cache->clear();
    }

    /**
     * Key the translations that have a label by locale ID.
     */
    private static function labels(array $translations): array
    {
        return array_filter(
            array_column($translations, null, 'locale_id'),
            static fn (array $translation): bool => isset($translation['label']),
        );
    }
}
