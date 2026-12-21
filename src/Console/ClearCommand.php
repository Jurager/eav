<?php

declare(strict_types=1);

namespace Jurager\Eav\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Jurager\Eav\Registries\SchemaCache;

/**
 * Invalidate the cached schema across processes.
 */
#[Signature('eav:clear')]
#[Description('Drop the attribute schema every process holds in memory.')]
class ClearCommand extends Command
{
    public function handle(SchemaCache $cache): void
    {
        $cache->clear();

        $this->components->info('Attribute schema cleared — every process reads it again.');
    }
}
