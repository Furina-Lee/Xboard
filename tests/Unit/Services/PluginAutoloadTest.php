<?php

namespace Tests\Unit\Services;

use PHPUnit\Framework\TestCase;
use Plugin\AlipayF2f\library\AlipayF2F;
use ReflectionClass;

final class PluginAutoloadTest extends TestCase
{
    public function test_composer_resolves_core_helpers_without_loading_a_plugin_entry_point(): void
    {
        $root = dirname(__DIR__, 3);
        $loader = require $root . '/vendor/autoload.php';

        $this->assertSame(
            [realpath($root . '/plugins-core'), realpath($root . '/plugins')],
            array_map('realpath', $loader->getPrefixesPsr4()['Plugin\\'])
        );
        $this->assertTrue(class_exists(AlipayF2F::class));
        $this->assertSame(
            realpath($root . '/plugins-core/AlipayF2f/library/AlipayF2F.php'),
            (new ReflectionClass(AlipayF2F::class))->getFileName()
        );
    }
}
