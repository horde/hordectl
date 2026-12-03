<?php

declare(strict_types=1);

namespace Horde\Hordectl\Test\Command;

use Horde\Cli\Cli as HordeCli;
use Horde\Hordectl\Command\Query\Resource;
use Horde\Hordectl\Dependencies;
use Horde\Injector\TopLevel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Resource::class)]
class QueryResourceTest extends TestCase
{
    public function testInitializesSharedCommandlineParser(): void
    {
        $dependencies = new Dependencies(new TopLevel());
        $dependencies->setInstance(HordeCli::class, $this->createStub(HordeCli::class));
        $command = new Resource($dependencies);

        [, $arguments] = $command->handleCommandline(['resource', 'mnemo.notepad']);

        self::assertSame(['mnemo.notepad'], $arguments);
    }
}
