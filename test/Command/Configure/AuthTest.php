<?php

declare(strict_types=1);

namespace Horde\Hordectl\Test\Command\Configure;

use Horde\Cli\Cli as HordeCli;
use Horde\Hordectl\Command\Configure\Auth;
use Horde\Hordectl\ConfigHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

#[CoversClass(Auth::class)]
class AuthTest extends TestCase
{
    private string $installDir;

    protected function setUp(): void
    {
        $this->installDir = sys_get_temp_dir() . '/hordectl-auth-' . uniqid();
        mkdir($this->installDir . '/var/config/horde', 0o755, true);
        file_put_contents(
            $this->installDir . '/var/config/horde/conf.php',
            "<?php\n/* CONFIG START. DO NOT CHANGE ANYTHING IN OR AFTER THIS LINE. */\n"
            . "\$conf = [];\n"
            . "/* CONFIG END. DO NOT CHANGE ANYTHING IN OR BEFORE THIS LINE. */\n"
        );
    }

    protected function tearDown(): void
    {
        unlink($this->installDir . '/var/config/horde/conf.php');
        rmdir($this->installDir . '/var/config/horde');
        rmdir($this->installDir . '/var/config');
        rmdir($this->installDir . '/var');
        rmdir($this->installDir);
    }

    #[DataProvider('configurationModes')]
    public function testChangingDriverClearsOldParameters(bool $interactive): void
    {
        $helper = new ConfigHelper('horde', $this->installDir);
        $helper->setValue('auth.driver', 'auto');
        $helper->setValue('auth.params', ['username' => 'administrator', 'password' => 'old']);
        $helper->setValue('auth.admins', ['administrator']);
        $helper->setValue('auth.jwt.enabled', true);
        $helper->setValue('sql.username', 'horde');

        $this->configure($helper, $interactive);

        self::assertNull($helper->getValue('auth.params.username'));
        self::assertNull($helper->getValue('auth.params.password'));
        self::assertSame('sql', $helper->getValue('auth.driver'));
        self::assertSame('horde', $helper->getValue('auth.params.driverconfig'));
        self::assertSame('horde_users', $helper->getValue('auth.params.table'));
        self::assertSame('ssha', $helper->getValue('auth.params.encryption'));
        self::assertSame(['administrator'], $helper->getValue('auth.admins'));
        self::assertTrue($helper->getValue('auth.jwt.enabled'));
        self::assertSame('horde', $helper->getValue('sql.username'));
    }

    #[DataProvider('configurationModes')]
    public function testKeepingDriverPreservesCustomParameters(bool $interactive): void
    {
        $helper = new ConfigHelper('horde', $this->installDir);
        $helper->setValue('auth.driver', 'sql');
        $helper->setValue('auth.params', ['username' => 'custom-db-user']);

        $this->configure($helper, $interactive);

        self::assertSame('custom-db-user', $helper->getValue('auth.params.username'));
    }

    public static function configurationModes(): array
    {
        return ['CLI' => [false], 'interactive' => [true]];
    }

    private function configure(ConfigHelper $helper, bool $interactive): void
    {
        $cli = $interactive ? $this->createMock(HordeCli::class) : $this->createStub(HordeCli::class);
        if ($interactive) {
            $cli->expects(self::exactly(2))->method('prompt')->willReturnOnConsecutiveCalls('sql', 'ssha');
        }
        $reflection = new ReflectionClass(Auth::class);
        $command = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('cli')->setValue($command, $cli);
        $method = new ReflectionMethod(Auth::class, $interactive ? 'interactiveMode' : 'cliMode');
        $method->invoke($command, $helper, (object) ['driver' => 'sql', 'encryption' => 'ssha']);
    }
}
