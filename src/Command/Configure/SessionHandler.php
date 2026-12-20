<?php

declare(strict_types=1);

/**
 * Copyright 2013-2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 */

namespace Horde\Hordectl\Command\Configure;

use Horde\Cli\Modular\Module;
use Horde\Cli\Modular\ModuleUsage;
use Horde\Hordectl\HordectlModuleTrait as ModuleTrait;
use Horde\Hordectl\Output;
use Horde\Hordectl\ConfigHelper;
use Horde\Hordectl\ConfigManager;
use Horde\Hordectl\McpClientTrait;
use Horde\Hordectl\TargetCapabilityTrait;
use Horde\Injector\Injector;
use Horde\Argv\Parser;
use Horde\Argv\Option;
use RuntimeException;
use Horde\Cli\Cli as HordeCli;

/**
 * Configure session handler settings
 *
 * Provides interactive and command-line modes for configuring Horde session
 * handler settings. Supports multiple backends (file, SQL, Memcache, etc.)
 * and allows testing session storage.
 *
 * Usage:
 *   hordectl configure sessionhandler                    # Interactive mode
 *   hordectl configure session --show                    # Show current config
 *   hordectl configure session --type file ...           # CLI mode
 *
 * @author Ralf Lang <ralf.lang@ralf-lang.de>
 */
class SessionHandler implements Module, ModuleUsage
{
    use ModuleTrait;
    use ConfigureHelperTrait;
    use TargetCapabilityTrait;
    use McpClientTrait;

    protected HordeCli $cli;
    protected Output $output;
    private ConfigManager $configManager;

    public function __construct(Injector $dependencies)
    {
        $this->dependencies = $dependencies;
        $this->cli = $dependencies->get(HordeCli::class);
        $this->output = $dependencies->createOutput($this->cli);
        $this->configManager = $dependencies->get(ConfigManager::class);
        $this->_parser = $dependencies->get(Parser::class);
        $this->_parser->allowInterspersedArgs = false;
    }

    public function getPositionalArgs(): array
    {
        return ['sessionhandler', 'session'];
    }

    public function getBaseOptions(): array
    {
        return [
            new Option(
                '--type',
                [
                    'action' => 'store',
                    'type' => 'string',
                    'help' => 'Session handler type (builtin, file, sql, memcache, memcached, external)',
                ]
            ),
            new Option(
                '--path',
                [
                    'action' => 'store',
                    'type' => 'string',
                    'help' => 'Session save path (for file and builtin types)',
                ]
            ),
            new Option(
                '--memcache',
                [
                    'action' => 'store',
                    'type' => 'string',
                    'help' => 'Memcache server list (comma-separated host:port)',
                ]
            ),
            new Option(
                '--timeout',
                [
                    'action' => 'store',
                    'type' => 'int',
                    'help' => 'Session timeout in seconds',
                ]
            ),
            new Option(
                '--gc-maxlifetime',
                [
                    'action' => 'store',
                    'type' => 'int',
                    'help' => 'Garbage collection maximum lifetime in seconds',
                ]
            ),
            new Option(
                '--gc-probability',
                [
                    'action' => 'store',
                    'type' => 'int',
                    'help' => 'Garbage collection probability (0-100)',
                ]
            ),
            new Option(
                '--use-cookies',
                [
                    'action' => 'store',
                    'type' => 'string',
                    'help' => 'Use cookies for session ID (true/false)',
                ]
            ),
            new Option(
                '--cookie-secure',
                [
                    'action' => 'store',
                    'type' => 'string',
                    'help' => 'Send cookie only over secure connections (true/false)',
                ]
            ),
            new Option(
                '--cookie-httponly',
                [
                    'action' => 'store',
                    'type' => 'string',
                    'help' => 'Set HttpOnly flag on cookies (true/false)',
                ]
            ),
            new Option(
                '--cookie-domain',
                [
                    'action' => 'store',
                    'type' => 'string',
                    'help' => 'Cookie domain (empty string for localhost)',
                ]
            ),
            new Option(
                '--interactive',
                [
                    'action' => 'store_true',
                    'help' => 'Interactive mode with prompts',
                ]
            ),
            new Option(
                '--show',
                [
                    'action' => 'store_true',
                    'help' => 'Show current session configuration',
                ]
            ),
            new Option(
                '--ensure-session-secret',
                [
                    'action' => 'store_true',
                    'help' => 'If $conf[secret_key] is empty after the run, autogenerate one and write it. Session HKDF key derivation refuses an empty master.',
                ]
            ),
            new Option(
                '--mcp',
                [
                    'action' => 'store_true',
                    'help' => 'Apply the configuration through the target admin MCP API',
                ]
            ),
        ];
    }

    /**
     * Handle the session handler configuration command
     *
     * @param array $argv Command arguments
     * @return bool True if handled
     */
    public function handle(array $argv = []): bool
    {
        // Check if this is our command
        if (empty($argv) || ($argv[0] !== 'sessionhandler' && $argv[0] !== 'session')) {
            return false;
        }

        [$opts, $args] = $this->handleCommandline($argv);

        try {
            if ($opts->mcp ?? false) {
                return $this->handleMcp($opts);
            }

            // Check target capability
            $target = $this->requireConfigureCapability();

            // Get installation directory from target
            $installDir = $target->hordeInstallDir;
            if (!$installDir) {
                $this->cli->fatal("Target '{$target->name}' has no installation directory configured.");
            }

            // Create ConfigHelper
            $helper = new ConfigHelper('horde', $installDir);

            // Show current configuration
            if ($opts->show ?? false) {
                $this->showCurrentConfig($helper);
                return true;
            }

            // Determine mode: interactive or CLI arguments
            if (($opts->interactive ?? false) || !$this->hasConfigOptions($opts)) {
                $this->interactiveMode($helper);
            } else {
                $this->cliMode($helper, $opts);
            }

            // Optional post-processing: session HKDF derivation refuses an
            // empty master ($conf['secret_key']). When the caller asks for
            // it, ensure one exists before we save. Existing values are
            // preserved untouched so we never rotate an operator's key
            // by accident.
            if ($opts->ensure_session_secret ?? false) {
                $this->ensureSessionSecret($helper);
            }

            // Save configuration
            $this->cli->writeln();
            $helper->save();
            $this->output->ok('Session handler configuration saved');
            $this->output->info('  Backup created: ' . basename($helper->getBackupFile()));
            $this->cli->writeln();

            return true;
        } catch (RuntimeException $e) {
            $this->cli->fatal($e->getMessage());
            return false;
        }
    }

    private function handleMcp(object $opts): bool
    {
        if ($opts->ensure_session_secret ?? false) {
            throw new RuntimeException('--ensure-session-secret is not supported through the MCP configuration API.');
        }

        $target = $this->requireApiCapability();
        $client = $this->createMcpClientFromTarget($target);

        if ($opts->show ?? false) {
            $value = $client->callToolValue('horde.config.get');
            $this->cli->writeln(json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return true;
        }

        $current = $client->callToolValue('horde.config.get');
        $currentSession = is_array($current['sessionhandler'] ?? null)
            ? $current['sessionhandler']
            : [];
        $type = strtolower((string) ($opts->type ?? $currentSession['type'] ?? 'builtin'));
        $params = is_array($currentSession['params'] ?? null) ? $currentSession['params'] : [];

        if (isset($opts->path)) {
            $params['path'] = $opts->path;
        }
        if (isset($opts->memcache)) {
            $params['memcache'] = $opts->memcache;
        }
        if (isset($opts->timeout)) {
            $params['timeout'] = (int) $opts->timeout;
        }
        if (isset($opts->gc_maxlifetime)) {
            $params['gc_maxlifetime'] = (int) $opts->gc_maxlifetime;
        }
        if (isset($opts->gc_probability)) {
            $params['gc_probability'] = (int) $opts->gc_probability;
        }

        if (isset($opts->type) || $params !== []) {
            $result = $client->callToolValue('horde.config.set_sessionhandler', [
                'type' => $type,
                'params' => $params,
                'hashtable' => false,
            ]);
            $this->output->ok('Session handler configuration saved through MCP');
            $this->cli->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        if (isset($opts->cookie_domain)) {
            $result = $client->callToolValue('horde.config.set_cookie_domain', [
                'domain' => $opts->cookie_domain,
            ]);
            $this->output->ok('Cookie domain saved through MCP');
            $this->cli->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        return true;
    }

    /**
     * Check if any configuration options were provided
     *
     * @param object $opts Parsed options
     * @return bool True if configuration options present
     */
    private function hasConfigOptions(object $opts): bool
    {
        return isset($opts->type) || isset($opts->path) || isset($opts->memcache)
               || isset($opts->timeout) || isset($opts->gc_maxlifetime) || isset($opts->gc_probability)
               || isset($opts->use_cookies) || isset($opts->cookie_secure) || isset($opts->cookie_httponly)
               || isset($opts->cookie_domain)
               || ($opts->ensure_session_secret ?? false);
    }

    /**
     * Interactive mode with prompts
     *
     * @param ConfigHelper $helper Configuration helper
     */
    private function interactiveMode(ConfigHelper $helper): void
    {
        $this->cli->writeln();
        $this->cli->writeln('Session Handler Configuration (Interactive Mode)');
        $this->cli->writeln('================================================');
        $this->cli->writeln();

        // Session handler type
        $currentType = $helper->getValue('sessionhandler.type') ?? 'builtin';
        $this->cli->writeln('Available session handler types:');
        $this->cli->writeln('  builtin   - PHP built-in session handler');
        $this->cli->writeln('  file      - File-based session handler');
        $this->cli->writeln('  sql       - Database session handler (uses main database)');
        $this->cli->writeln('  memcache  - Memcache session handler');
        $this->cli->writeln('  memcached - Memcached session handler (different extension)');
        $this->cli->writeln('  external  - External session handler');
        $this->cli->writeln();

        $type = $this->cli->prompt(
            'Session handler type:',
            $currentType
        );
        $helper->setValue('sessionhandler.type', $type);

        // Type-specific configuration
        if ($type === 'file' || $type === 'builtin') {
            $defaultPath = $helper->getValue('sessionhandler.path') ?? '/tmp';
            $path = $this->cli->prompt(
                'Session save path:',
                $defaultPath
            );
            $helper->setValue('sessionhandler.path', $path);
        } elseif ($type === 'memcache' || $type === 'memcached') {
            $this->cli->writeln();
            $this->cli->writeln('Memcache server configuration:');
            $this->cli->writeln('Format: host:port (comma-separated for multiple servers)');
            $this->cli->writeln('Example: localhost:11211,cache2.example.com:11211');
            $this->cli->writeln();

            $currentMemcache = $this->formatMemcacheForDisplay($helper);
            $memcache = $this->cli->prompt(
                'Memcache servers:',
                $currentMemcache
            );
            $this->parseMemcacheServers($helper, $memcache);
        }

        $this->cli->writeln();
        $this->cli->writeln('Session timeout settings:');
        $this->cli->writeln();

        // Timeout
        $currentTimeout = $helper->getValue('sessionhandler.timeout') ?? 0;
        $timeout = $this->cli->prompt(
            'Session timeout in seconds (0 for default):',
            (string) $currentTimeout
        );
        if ($timeout !== '0') {
            $helper->setValue('sessionhandler.timeout', (int) $timeout);
        } else {
            $helper->unsetValue('sessionhandler.timeout');
        }

        // GC maxlifetime
        $currentMaxlifetime = $helper->getValue('sessionhandler.gc_maxlifetime') ?? 1440;
        $maxlifetime = $this->cli->prompt(
            'Garbage collection max lifetime in seconds:',
            (string) $currentMaxlifetime
        );
        $helper->setValue('sessionhandler.gc_maxlifetime', (int) $maxlifetime);

        // GC probability
        $currentProbability = $helper->getValue('sessionhandler.gc_probability') ?? 1;
        $probability = $this->cli->prompt(
            'Garbage collection probability (0-100):',
            (string) $currentProbability
        );
        $helper->setValue('sessionhandler.gc_probability', (int) $probability);

        $this->cli->writeln();
        $this->cli->writeln('Cookie settings:');
        $this->cli->writeln();

        // Use cookies
        $useCookies = $this->promptBoolean(
            'Use cookies for session ID?',
            $helper->getValue('sessionhandler.use_only_cookies') ?? true
        );
        $helper->setValue('sessionhandler.use_only_cookies', $useCookies);

        // Cookie secure
        $cookieSecure = $this->promptBoolean(
            'Send cookies only over HTTPS?',
            $helper->getValue('sessionhandler.cookie_secure') ?? false
        );
        $helper->setValue('sessionhandler.cookie_secure', $cookieSecure);

        // Cookie httponly
        $cookieHttponly = $this->promptBoolean(
            'Set HttpOnly flag on cookies?',
            $helper->getValue('sessionhandler.cookie_httponly') ?? true
        );
        $helper->setValue('sessionhandler.cookie_httponly', $cookieHttponly);
    }

    /**
     * CLI mode with command-line arguments
     *
     * @param ConfigHelper $helper Configuration helper
     * @param object $opts Parsed options
     */
    private function cliMode(ConfigHelper $helper, object $opts): void
    {
        $this->cli->writeln();
        $this->cli->writeln('Updating session handler configuration...');
        $this->cli->writeln();

        if (isset($opts->type)) {
            $helper->setValue('sessionhandler.type', $opts->type);
            $this->cli->writeln("  Session handler type: {$opts->type}");
        }

        if (isset($opts->path)) {
            $helper->setValue('sessionhandler.path', $opts->path);
            $this->cli->writeln("  Session save path: {$opts->path}");
        }

        if (isset($opts->memcache)) {
            $this->parseMemcacheServers($helper, $opts->memcache);
            $this->cli->writeln("  Memcache servers: {$opts->memcache}");
        }

        if (isset($opts->timeout)) {
            $helper->setValue('sessionhandler.timeout', $opts->timeout);
            $this->cli->writeln("  Timeout: {$opts->timeout} seconds");
        }

        if (isset($opts->gc_maxlifetime)) {
            $helper->setValue('sessionhandler.gc_maxlifetime', $opts->gc_maxlifetime);
            $this->cli->writeln("  GC max lifetime: {$opts->gc_maxlifetime} seconds");
        }

        if (isset($opts->gc_probability)) {
            $helper->setValue('sessionhandler.gc_probability', $opts->gc_probability);
            $this->cli->writeln("  GC probability: {$opts->gc_probability}");
        }

        if (isset($opts->use_cookies)) {
            $value = $this->parseBoolean($opts->use_cookies);
            $helper->setValue('sessionhandler.use_only_cookies', $value);
            $this->cli->writeln("  Use cookies: " . ($value ? 'yes' : 'no'));
        }

        if (isset($opts->cookie_secure)) {
            $value = $this->parseBoolean($opts->cookie_secure);
            $helper->setValue('sessionhandler.cookie_secure', $value);
            $this->cli->writeln("  Secure cookies: " . ($value ? 'yes' : 'no'));
        }

        if (isset($opts->cookie_httponly)) {
            $value = $this->parseBoolean($opts->cookie_httponly);
            $helper->setValue('sessionhandler.cookie_httponly', $value);
            $this->cli->writeln("  HttpOnly cookies: " . ($value ? 'yes' : 'no'));
        }

        if (isset($opts->cookie_domain)) {
            $helper->setValue('cookie.domain', $opts->cookie_domain);
            $displayValue = $opts->cookie_domain === '' ? '(empty - for localhost)' : $opts->cookie_domain;
            $this->cli->writeln("  Cookie domain: " . $displayValue);
        }
    }

    /**
     * Ensure $conf['secret_key'] carries a non-empty value.
     *
     * Session HKDF derivation (see Horde_Core_Secret_Cbc's
     * `hkdf-with-legacy-fallback` mode) refuses to run with an empty
     * master. On a headless hordectl-driven install nothing else
     * seeds this key, so this method fills the gap when the caller
     * passes --ensure-session-secret.
     *
     * Existing non-empty values are preserved verbatim. This method
     * never rotates a key an operator already installed.
     */
    private function ensureSessionSecret(ConfigHelper $helper): void
    {
        $current = (string) ($helper->getValue('secret_key') ?? '');
        if ($current !== '') {
            $this->output->info('  secret_key: already set, leaving untouched.');
            return;
        }
        // 64 raw bytes → 88 base64 characters. Well above what any
        // sane HKDF derivation would consider low-entropy.
        $secret = base64_encode(random_bytes(64));
        $helper->setValue('secret_key', $secret);
        $this->output->ok('  secret_key: generated and injected (session HKDF master).');
    }

    /**
     * Show current session configuration
     *
     * @param ConfigHelper $helper Configuration helper
     */
    private function showCurrentConfig(ConfigHelper $helper): void
    {
        $this->cli->writeln();
        $this->cli->writeln('Current Session Handler Configuration');
        $this->cli->writeln('=====================================');
        $this->cli->writeln();

        $session = $helper->getValue('sessionhandler');

        if (empty($session)) {
            $this->output->warn('No session handler configuration found.');
            $this->cli->writeln();
            return;
        }

        $this->cli->writeln('Handler:');
        $this->cli->writeln('  Type:              ' . ($session['type'] ?? '(not set)'));

        if (isset($session['path'])) {
            $this->cli->writeln('  Path:              ' . $session['path']);
        }

        if (isset($session['memcache'])) {
            $this->cli->writeln('  Memcache servers:  ' . $this->formatMemcacheForDisplay($helper));
        }

        $this->cli->writeln();
        $this->cli->writeln('Timeout Settings:');
        $this->cli->writeln('  Timeout:           ' . ($session['timeout'] ?? '(default)') . ' seconds');
        $this->cli->writeln('  GC max lifetime:   ' . ($session['gc_maxlifetime'] ?? 1440) . ' seconds');
        $this->cli->writeln('  GC probability:    ' . ($session['gc_probability'] ?? 1));

        $this->cli->writeln();
        $this->cli->writeln('Cookie Settings:');
        $this->cli->writeln('  Use only cookies:  ' . $this->formatBoolean($session['use_only_cookies'] ?? true));
        $this->cli->writeln('  Secure cookies:    ' . $this->formatBoolean($session['cookie_secure'] ?? false));
        $this->cli->writeln('  HttpOnly cookies:  ' . $this->formatBoolean($session['cookie_httponly'] ?? true));

        $this->cli->writeln();
    }

    /**
     * Parse memcache server list
     *
     * @param ConfigHelper $helper Configuration helper
     * @param string $servers Comma-separated list of host:port
     */
    private function parseMemcacheServers(ConfigHelper $helper, string $servers): void
    {
        $serverList = [];
        $parts = array_map('trim', explode(',', $servers));

        foreach ($parts as $server) {
            if (empty($server)) {
                continue;
            }

            // Parse host:port
            if (strpos($server, ':') !== false) {
                [$host, $port] = explode(':', $server, 2);
                $serverList[] = [
                    'hostspec' => trim($host),
                    'port' => (int) trim($port),
                ];
            } else {
                $serverList[] = [
                    'hostspec' => trim($server),
                    'port' => 11211,  // Default memcache port
                ];
            }
        }

        $helper->setValue('sessionhandler.memcache', $serverList);
    }

    /**
     * Format memcache servers for display
     *
     * @param ConfigHelper $helper Configuration helper
     * @return string Formatted server list
     */
    private function formatMemcacheForDisplay(ConfigHelper $helper): string
    {
        $memcache = $helper->getValue('sessionhandler.memcache');
        if (empty($memcache) || !is_array($memcache)) {
            return 'localhost:11211';
        }

        $servers = [];
        foreach ($memcache as $server) {
            if (is_array($server)) {
                $host = $server['hostspec'] ?? 'localhost';
                $port = $server['port'] ?? 11211;
                $servers[] = "{$host}:{$port}";
            }
        }

        return implode(', ', $servers) ?: 'localhost:11211';
    }
}
