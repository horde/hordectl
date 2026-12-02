<?php

namespace Horde\Hordectl\Test;

use Horde\Hordectl\YamlWriter;
use Horde\Yaml\Dumper;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
#[AllowMockObjectsWithoutExpectations]
class YamlWriterTest extends TestCase
{
    public function testNewYamlWriter()
    {
        $mockDumper = $this->createMock(Dumper::class);
        $this->assertInstanceOf(YamlWriter::class, new YamlWriter($mockDumper));
    }
}
