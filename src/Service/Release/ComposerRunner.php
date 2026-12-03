<?php

declare(strict_types=1);

namespace Horde\Hordectl\Service\Release;

use RuntimeException;

class ComposerRunner
{
    public function run(string $directory, array $arguments, ?string $manifest = null): void
    {
        $binary = $this->findComposerBinary();
        if ($binary === null) {
            throw new RuntimeException('Composer not found in PATH.');
        }
        $command = 'cd ' . escapeshellarg($directory) . ' && COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 ';
        $command .= 'COMPOSER=' . escapeshellarg($manifest ?? 'composer.json') . ' ';
        $command .= escapeshellarg($binary) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';
        $output = [];
        $status = 0;
        $this->process->exec($command, $output, $status);
        if ($status !== 0) {
            throw new RuntimeException('Composer failed (' . $status . "):\n" . implode("\n", $output));
        }
    }

    public function __construct(private ProcessRunner $process) {}

    /**
     * Find composer binary
     *
     * @return string|null Path to composer binary or null if not found
     */
    public function findComposerBinary(): ?string
    {
        // Check common locations
        $candidates = [
            '/usr/local/bin/composer',
            '/usr/bin/composer',
        ];

        foreach ($candidates as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        // Try to find in PATH
        $which = trim((string) $this->process->output('which composer 2>/dev/null'));
        if ($which && is_executable($which)) {
            return $which;
        }

        return null;
    }

}
