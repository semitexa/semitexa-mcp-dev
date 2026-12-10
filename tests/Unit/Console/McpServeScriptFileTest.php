<?php

declare(strict_types=1);

namespace Semitexa\McpDev\Tests\Unit\Console;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\McpDev\Application\Console\Command\McpServeCommand;

final class McpServeScriptFileTest extends TestCase
{
    #[Test]
    public function only_an_existing_file_is_a_console_script(): void
    {
        self::assertNull(McpServeCommand::scriptFile(''), 'realpath(\'\') is the working directory');
        self::assertNull(McpServeCommand::scriptFile(__DIR__), 'a directory runs as nothing');
        self::assertNull(McpServeCommand::scriptFile(__DIR__ . '/no-such-script'));
        self::assertSame(realpath(__FILE__), McpServeCommand::scriptFile(__DIR__ . '/../Console/' . basename(__FILE__)));
    }
}
