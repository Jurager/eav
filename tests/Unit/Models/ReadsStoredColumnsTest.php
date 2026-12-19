<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Unit\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Jurager\Eav\Models\Concerns\ReadsStoredColumns;
use Jurager\Eav\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Skipping Eloquent's own reading must not show in what is read. */
class ReadsStoredColumnsTest extends TestCase
{
    private const array ROW = [
        'id' => '5', 'code' => 'color', 'empty' => null, 'price' => '10.50', 'meta' => '{"a":1}',
        'title' => 'red', 'slug' => 'Red', 'created_at' => '2026-12-19 10:00:00',
        'active' => true, 'flag' => 1, 'unset' => null, 'count' => 3, 'amount' => 3, 'tags' => null,
    ];

    /** @return array<string, array{0: string}> */
    public static function columns(): array
    {
        $columns = [...array_keys(self::ROW), 'missing'];

        return array_combine($columns, array_map(static fn (string $column): array => [$column], $columns));
    }

    #[DataProvider('columns')]
    public function test_a_column_is_read_as_eloquent_reads_it(string $column): void
    {
        [$quick, $plain] = [$this->stored(new QuickRow), $this->stored(new PlainRow)];

        foreach (range(1, 2) as $ignored) {
            $this->assertEquals($plain->{$column}, $quick->{$column});
            $this->assertSame(get_debug_type($plain->{$column}), get_debug_type($quick->{$column}));
        }
    }

    public function test_a_changed_column_is_read_at_once(): void
    {
        $row = $this->stored(new QuickRow);
        $this->assertSame('color', $row->code);

        $row->code = 'size';

        $this->assertSame('size', $row->code);
        $this->assertTrue($row->isDirty('code'));
    }

    public function test_a_cast_added_to_one_model_is_honoured(): void
    {
        $row = $this->stored(new QuickRow);
        $this->assertSame('color', $row->code);

        $row->mergeCasts(['code' => 'array']);
        $row->setRawAttributes(['code' => '["color"]']);

        $this->assertSame(['color'], $row->code);
        $this->assertSame('color', $this->stored(new QuickRow)->code);
    }

    public function test_dates_first_read_without_timestamps_stay_dates(): void
    {
        $read = fn (): mixed => $this->stored(new class extends QuickRow {})->created_at;

        Model::withoutTimestamps($read);

        $this->assertInstanceOf(CarbonInterface::class, $read());
    }

    #[DataProvider('keys')]
    public function test_a_key_is_read_as_eloquent_reads_it(string $type, int|string $key): void
    {
        $rows = [];

        foreach ([new class extends QuickRow {}, new class extends PlainRow {}] as $row) {
            $rows[] = $row->setKeyType($type)->setRawAttributes(['id' => $key], true)->id;
        }

        $this->assertSame($rows[1], $rows[0]);
    }

    /** @return array<string, array{0: string, 1: int|string}> */
    public static function keys(): array
    {
        return ['as its type' => ['int', 5], 'as text' => ['int', '5'], 'a text key' => ['string', 'a1'], 'a text key as a number' => ['string', 5]];
    }

    public function test_an_accessor_of_the_key_is_honoured(): void
    {
        $row = new class extends QuickRow
        {
            public function getIdAttribute(int $value): string
            {
                return "#{$value}";
            }
        };

        $this->assertSame('#5', $row->setRawAttributes(['id' => 5], true)->id);
    }

    public function test_a_model_with_its_own_way_of_reading_keeps_it(): void
    {
        $row = new class extends QuickRow
        {
            public function getAttributeValue($key)
            {
                return strtoupper((string) parent::getAttributeValue($key));
            }
        };

        $this->assertSame('COLOR', $this->stored($row)->code);
    }

    private function stored(Model $row): Model
    {
        return $row->setRawAttributes(self::ROW, true);
    }
}

class PlainRow extends Model
{
    protected $casts = [
        'price' => 'float', 'meta' => 'array', 'tags' => AsCollection::class,
        'active' => 'boolean', 'flag' => 'bool', 'unset' => 'boolean', 'count' => 'integer', 'amount' => 'float',
    ];

    public function getTitleAttribute(?string $value): string
    {
        return "[{$value}]";
    }

    protected function slug(): Attribute
    {
        return Attribute::get(static fn (?string $value): string => strtolower((string) $value));
    }
}

class QuickRow extends PlainRow
{
    use ReadsStoredColumns;
}
