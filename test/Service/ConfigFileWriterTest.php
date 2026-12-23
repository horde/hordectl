<?php

declare(strict_types=1);

namespace Horde\Hordectl\Test\Service;

use Horde\Hordectl\Service\ConfigFileWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConfigFileWriter::class)]
class ConfigFileWriterTest extends TestCase
{
    private string $directory;
    private string $configFile;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/hordectl-writer-' . uniqid();
        mkdir($this->directory, 0o755, true);
        $this->configFile = $this->directory . '/conf.php';
        file_put_contents($this->configFile, <<<'PHP'
<?php
/* CONFIG START */
$conf['server']['name'] = $_SERVER['SERVER_NAME'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost';
$conf['admin_api']['enabled'] = false;
/* CONFIG END */
PHP);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testWritesSecretWithoutEvaluatingExpressions(): void
    {
        $writer = new ConfigFileWriter();
        $secret = 'test-secret';

        $this->assertTrue($writer->writeAdminSecret($this->configFile, $secret));
        $this->assertTrue($writer->enableAdminApi($this->configFile));

        $content = file_get_contents($this->configFile);
        $this->assertStringContainsString(
            "\$_SERVER['SERVER_NAME'] ?? \$_SERVER['HTTP_HOST'] ?? 'localhost'",
            $content
        );
        $this->assertSame($secret, $writer->readAdminSecret($this->configFile));
        $this->assertStringContainsString("\$conf['admin_api']['enabled'] = true;", $content);
    }
}
