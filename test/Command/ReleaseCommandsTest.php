<?php

declare(strict_types=1);

namespace Horde\Hordectl\Test\Command;

use Horde\Cli\Cli as HordeCli;
use Horde\Hordectl\Command\Install;
use Horde\Hordectl\Command\Pin;
use Horde\Hordectl\Command\Update;
use Horde\Hordectl\Dependencies;
use Horde\Hordectl\Service\Release\ReleaseManager;
use Horde\Hordectl\Service\Release\ReleasePolicy;
use Horde\Injector\TopLevel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Install::class)]
#[CoversClass(Update::class)]
#[CoversClass(Pin::class)]
class ReleaseCommandsTest extends TestCase
{
    private function dependencies(ReleaseManager $manager): Dependencies
    {
        $dependencies = new Dependencies(new TopLevel());
        $dependencies->setInstance(HordeCli::class, $this->createStub(HordeCli::class));
        $dependencies->setInstance(ReleaseManager::class, $manager);
        return $dependencies;
    }

    public function testInstallPassesPolicyAndCreatesTargetAfterSuccess(): void
    {
        $manager = $this->createMock(ReleaseManager::class);
        $manager->expects(self::once())->method('install')->with(
            '/example',
            self::callback(fn(ReleasePolicy $policy): bool => $policy->strategy === 'FRAMEWORK_6_1' && $policy->stability === 'dev'),
            self::isCallable(),
        );
        $manager->expects(self::once())->method('registerTarget')->with('/example')->willReturn(true);
        self::assertTrue((new Install($this->dependencies($manager)))->handle(['install', '--install-dir=/example', '--bundle-version=FRAMEWORK_6_1', '--stability=dev']));
    }

    public function testUpdatePassesAbsentOverridesAsNull(): void
    {
        $manager = $this->createMock(ReleaseManager::class);
        $manager->expects(self::once())->method('update')->with(
            '/example',
            null,
            null,
            null,
            self::isCallable(),
            " --install-dir='/example'",
        );
        self::assertTrue((new Update($this->dependencies($manager)))->handle(['update', '--install-dir=/example']));
    }

    public function testPinUsesExplicitDirectoryWithoutRequiringCurrentTarget(): void
    {
        $manager = $this->createMock(ReleaseManager::class);
        $manager->expects(self::once())->method('pin')->with('/example', self::isCallable());
        self::assertTrue((new Pin($this->dependencies($manager)))->handle(['pin', '--install-dir=/example']));
    }
}
