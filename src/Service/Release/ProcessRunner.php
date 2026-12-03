<?php

declare(strict_types=1);

namespace Horde\Hordectl\Service\Release;

class ProcessRunner
{
    public function exec(string $command, array &$output, int &$status): void
    {
        exec($command, $output, $status);
    }

    public function output(string $command): string
    {
        return (string) shell_exec($command);
    }
}
