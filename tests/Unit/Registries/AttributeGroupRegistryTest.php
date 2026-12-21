<?php

declare(strict_types=1);

namespace Jurager\Eav\Tests\Unit\Registries;

use Illuminate\Support\Facades\DB;
use Jurager\Eav\Models\AttributeGroup;
use Jurager\Eav\Registries\AttributeGroupRegistry;
use Jurager\Eav\Registries\SchemaCache;
use Jurager\Eav\Tests\TestCase;

class AttributeGroupRegistryTest extends TestCase
{
    private AttributeGroupRegistry $registry;

    private AttributeGroup $general;

    private AttributeGroup $dimensions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->general = AttributeGroup::create(['code' => 'general', 'sort' => 0]);
        $this->dimensions = AttributeGroup::create(['code' => 'dimensions', 'sort' => 1]);

        $this->registry = app(AttributeGroupRegistry::class);
        app(SchemaCache::class)->clear();
    }

    public function test_all_returns_collection_keyed_by_id(): void
    {
        $all = $this->registry->all();

        $this->assertTrue($all->has($this->general->id));
        $this->assertTrue($all->has($this->dimensions->id));
    }

    public function test_all_is_cached_after_first_call(): void
    {
        $first = $this->registry->all();
        $second = $this->registry->all();

        $this->assertSame($first, $second);
    }

    public function test_creating_a_group_automatically_invalidates_the_cache(): void
    {
        $first = $this->registry->all();

        AttributeGroup::create(['code' => 'seo', 'sort' => 2]);

        $second = $this->registry->all();

        $this->assertNotSame($first, $second);
        $this->assertCount(3, $second);
    }

    public function test_get_returns_attribute_group_model(): void
    {
        $group = $this->registry->get($this->dimensions->id);

        $this->assertInstanceOf(AttributeGroup::class, $group);
        $this->assertSame('dimensions', $group->code);
    }

    public function test_get_returns_null_for_missing_id(): void
    {
        $this->assertNull($this->registry->get(9999));
    }

    public function test_get_picks_up_an_edit_made_elsewhere_on_the_next_request(): void
    {
        $this->assertSame('dimensions', $this->registry->get($this->dimensions->id)->code);

        // Written straight to the table: the observer that clears the registry runs in the
        // process performing the write, which on a long-running server is not this one.
        DB::table('attribute_groups')->where('id', $this->dimensions->id)->update(['code' => 'renamed', 'updated_at' => now()->addMinute()]);
        $this->changeSchemaElsewhere();

        app()->forgetScopedInstances();
        $registry = app(AttributeGroupRegistry::class);

        $this->assertSame('renamed', $registry->get($this->dimensions->id)->code);
    }
}
