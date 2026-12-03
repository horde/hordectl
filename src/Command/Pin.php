<?php

declare(strict_types=1);

namespace Horde\Hordectl\Command;

use Horde\Cli\Modular\Module;
use Horde\Cli\Modular\ModuleUsage;
use Horde\Hordectl\ReleaseCommandTrait;

class Pin implements Module, ModuleUsage
{
    use ReleaseCommandTrait;

    public function getSummary(): string
    {
        return 'Freeze package requirements to installed versions and hold ordinary updates.';
    }
}
