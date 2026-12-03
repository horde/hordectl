<?php

declare(strict_types=1);

namespace Horde\Hordectl\Command;

use Horde\Cli\Modular\Module;
use Horde\Cli\Modular\ModuleUsage;
use Horde\Hordectl\ReleaseCommandTrait;

class Update implements Module, ModuleUsage
{
    use ReleaseCommandTrait;

    public function getSummary(): string
    {
        return 'Update a local installation using its saved bundle release policy.';
    }
}
