<?php

declare(strict_types=1);

/**
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @category  Horde
 * @package   Hordectl
 */

namespace Horde\Hordectl\Test\Service\WebserverConfig;

use Horde\Hordectl\Service\WebserverConfig\AppEntry;
use Horde\Hordectl\Service\WebserverConfig\FrankenPhpEmitter;
use Horde\Hordectl\Service\WebserverConfig\MapBuildResult;
use Horde\Hordectl\Service\WebserverConfig\RenderHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FrankenPhpEmitter::class)]
class FrankenPhpEmitterTest extends TestCase
{
    public function testEmitsClassicModeRoutingForRootAndPrefixedApps(): void
    {
        $map = MapBuildResult::success([
            new AppEntry('horde', '/srv/horde/web/horde', 'http://localhost/'),
            new AppEntry('imp', '/srv/horde/web/imp', 'http://localhost/imp/'),
        ], 'localhost', false, [], '/srv/horde/web');

        $entries = (new FrankenPhpEmitter(new RenderHelper()))->emit($map, '/tmp/output');
        self::assertCount(1, $entries);
        $content = $entries[0]->content;

        self::assertStringContainsString('http://localhost {', $content);
        self::assertStringContainsString('env SERVER_NAME localhost', $content);
        self::assertStringContainsString('root * /srv/horde/web/horde', $content);
        self::assertStringContainsString('handle_path /imp/* {', $content);
        self::assertStringContainsString(
            'try_files {path}/index.php {path}/index.html {path} /rampage.php',
            $content,
        );
        self::assertStringContainsString('php_server {', $content);
    }

    public function testUsesDispatcherWhenItIsTheAvailableFrontController(): void
    {
        $root = sys_get_temp_dir() . '/hordectl-frankenphp-emitter-' . getmypid();
        mkdir($root, 0o777, true);
        file_put_contents($root . '/dispatcher.php', '<?php');

        try {
            $map = MapBuildResult::success([
                new AppEntry('horde', $root, 'http://localhost/'),
            ], 'localhost', false);
            $entries = (new FrankenPhpEmitter(new RenderHelper()))->emit($map, '/tmp/output');

            self::assertStringContainsString(
                'try_files {path}/index.php {path}/index.html {path} /dispatcher.php',
                $entries[0]->content,
            );
        } finally {
            unlink($root . '/dispatcher.php');
            rmdir($root);
        }
    }

    public function testUsesHordeControllerForBundleRootFallback(): void
    {
        $map = MapBuildResult::success([
            new AppEntry('horde', '/srv/horde/web/horde', 'http://localhost/horde/'),
        ], 'localhost', false, [], '/srv/horde/web');

        $entries = (new FrankenPhpEmitter(new RenderHelper()))->emit($map, '/tmp/output');

        self::assertStringContainsString(
            'try_files {path}/index.php {path}/index.html {path} /horde/rampage.php',
            $entries[0]->content,
        );
    }

    public function testEmitsAccessAndPhpErrorLogsUnderInstallationLogDir(): void
    {
        $map = MapBuildResult::success([
            new AppEntry('horde', '/srv/horde/web/horde', 'http://localhost/'),
        ], 'localhost', false);

        $entries = (new FrankenPhpEmitter(new RenderHelper()))->emit(
            $map,
            '/tmp/output',
            '/srv/horde/var/log',
        );

        self::assertCount(2, $entries);
        self::assertStringContainsString(
            'php_ini error_log /srv/horde/var/log/php-error.log',
            $entries[0]->content,
        );
        self::assertStringContainsString(
            'output file /srv/horde/var/log/caddy-access.log',
            $entries[1]->content,
        );
    }
}
