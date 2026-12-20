<?php

declare(strict_types=1);

namespace Horde\Hordectl\Command;

use Horde\Yaml\Yaml;
use Horde\Cli\Cli as HordeCli;
use Horde\Cli\Modular\Module;
use Horde\Cli\Modular\ModuleUsage;
use Horde\Hordectl\HordectlModuleTrait as ModuleTrait;
use Horde\Hordectl\McpClientTrait;
use Horde\Hordectl\Output;
use Horde\Hordectl\TargetCapabilityTrait;
use Horde\Injector\Injector;
use RuntimeException;

/**
 * Schema driven configuration commands backed by the target MCP API.
 *
 * Originally we built individual plumbing for the minimum subsystems to get an installation running.
 * This is now a more generic approach relying on the Admin MCP backend already working.
 */
final class Config implements Module, ModuleUsage
{
    use ModuleTrait;
    use McpClientTrait;
    use TargetCapabilityTrait;

    public function __construct(Injector $dependencies)
    {
        $this->dependencies = $dependencies;
        $this->cli = $dependencies->get(HordeCli::class);
        $this->output = $dependencies->createOutput($this->cli);
    }

    private HordeCli $cli;
    private Output $output;

    public function getPositionalArgs(): array
    {
        return ['config', 'configure'];
    }

    public function handle(array $argv = []): bool
    {
        if (!in_array($argv[0] ?? null, ['config', 'configure'], true)) {
            return false;
        }
        array_shift($argv);
        $command = array_shift($argv);
        if (!is_string($command)) {
            $this->showUsage();
            return true;
        }
        if (!in_array($command, ['get', 'schema', 'validate', 'set', 'apply', 'patch', 'activate'], true)) {
            if (in_array($command, [
                'auth',
                'database',
                'groups',
                'ldap',
                'permissions',
                'session',
                'sessionhandler',
                'tokens',
            ], true)) {
                return false;
            }
            $this->showUsage();
            return true;
        }

        try {
            $options = $this->parseOptions($argv);
            $target = $this->requireApiCapability();
            $client = $this->createMcpClientFromTarget($target);
            $app = $options['app'] ?? 'horde';

            $value = match ($command) {
                'get' => $client->callToolValue("{$app}.config.get"),
                'schema' => $client->callToolValue("{$app}.configschema.get"),
                'validate' => $client->callToolValue("{$app}.config.validate", [
                    'config' => $this->readStructuredFile($options['file'] ?? null),
                ]),
                'set' => $client->callToolValue("{$app}.config.patch", [
                    'operations' => [[
                        'op' => $options['op'] ?? 'replace',
                        'path' => $this->required($argv, 0, 'path'),
                        'value' => isset($options['file'])
                            ? $this->readStructuredFile($options['file'])
                            : $this->decodeValue($this->required($argv, 1, 'value')),
                    ]],
                ]),
                'apply', 'patch' => $client->callToolValue("{$app}.config.patch", [
                    'operations' => $this->readStructuredFile($options['file'] ?? null),
                ]),
                'activate' => $client->callToolValue('horde.config.activate', [
                    'app' => $app,
                    'force' => ($options['force'] ?? 'false') === 'true',
                ]),
            };
            $this->cli->writeln(json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (RuntimeException $e) {
            $this->cli->fatal($e->getMessage());
        }

        return true;
    }

    /** @return array<string, string> */
    private function parseOptions(array &$argv): array
    {
        $options = [];
        $positionals = [];
        while ($argv !== []) {
            $argument = array_shift($argv);
            if (!is_string($argument)) {
                continue;
            }
            if (str_starts_with($argument, '--')) {
                [$name, $value] = array_pad(explode('=', substr($argument, 2), 2), 2, null);
                if ($value === null && $argv !== [] && !str_starts_with((string) $argv[0], '--')) {
                    $value = array_shift($argv);
                }
                $options[str_replace('-', '_', $name)] = $value ?? 'true';
                continue;
            }
            $positionals[] = $argument;
        }
        $argv = $positionals;
        return $options;
    }

    private function required(array $arguments, int $index, string $name): string
    {
        if (!isset($arguments[$index])) {
            throw new RuntimeException("Missing {$name}.");
        }
        return (string) $arguments[$index];
    }

    private function decodeValue(string $value): mixed
    {
        $decoded = json_decode($value, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
    }

    /** @return array<mixed> */
    private function readStructuredFile(?string $path): array
    {
        if ($path === null || $path === '') {
            throw new RuntimeException('Use --file=FILE for JSON or YAML input.');
        }
        $content = file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException("Unable to read configuration file: {$path}");
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $value = in_array($extension, ['yaml', 'yml'], true)
            ? Yaml::loadFile($path)
            : json_decode($content, true);
        if (!is_array($value)) {
            throw new RuntimeException("Configuration file must contain an object or array: {$path}");
        }
        return $value;
    }

    private function showUsage(): void
    {
        $this->cli->writeln('Usage: hordectl configure {get|schema|validate|set|apply|patch|activate} [OPTIONS]');
        $this->cli->writeln('       hordectl config ...         (alias)');
        $this->cli->writeln('  get --app APP                   Read configuration');
        $this->cli->writeln('  schema --app APP                Read configuration schema');
        $this->cli->writeln('  validate --app APP --file FILE  Validate JSON or YAML configuration');
        $this->cli->writeln('  set PATH VALUE --app APP        Set one JSON Pointer path');
        $this->cli->writeln('  set PATH --file FILE --app APP  Set a complete JSON/YAML tree');
        $this->cli->writeln('  apply --app APP --file FILE      Apply JSON/YAML Patch operations');
        $this->cli->writeln('  activate --app APP [--force]    Activate application configuration');
        $this->cli->writeln('  --app APP                       Application name (default: horde)');
        $this->cli->writeln('  --op add|replace|remove         Operation for set (default: replace)');
    }
}
