<?php

declare(strict_types=1);

// verify:accept-test-change moved unchanged from semitexa/mcp (tests/Unit), with the class it checks, when the dev server split into semitexa/mcp-dev

namespace Semitexa\McpDev\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\McpDev\Application\Service\ProjectDocs;
use Semitexa\Mcp\Domain\Model\McpResourceEntry;

/**
 * What an agent reads before it writes: the project's AGENTS.md and the
 * installed docs pages, each by its id, and nothing a uri could name besides.
 */
final class ProjectDocsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-mcp-docs-' . uniqid();
        mkdir($this->root . '/vendor/semitexa/docs/docs/en/events', 0o755, true);
        file_put_contents($this->root . '/AGENTS.md', '# Agents');
        file_put_contents($this->root . '/.env', 'DB_PASSWORD=secret');
        file_put_contents($this->root . '/vendor/semitexa/docs/docs/en/events/deferred.md', "---\nid: events/deferred\ntitle: Deferred Handler\nsummary: Heavy work after the response.\nstatus: published\n---\n# Deferred");
        file_put_contents($this->root . '/vendor/semitexa/docs/docs/en/events/draft.md', "---\nid: events/draft\ntitle: Draft\nstatus: draft\n---\n# Draft");
        file_put_contents($this->root . '/vendor/semitexa/docs/docs/en/events/no-front-matter.md', '# Loose');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function it_lists_agents_md_and_each_published_page_by_its_id(): void
    {
        $listed = array_map(static fn (McpResourceEntry $r): array => $r->toArray(), $this->docs()->resources());

        self::assertSame([
            ['uri' => 'semitexa://project/AGENTS.md', 'name' => 'AGENTS.md', 'mimeType' => 'text/markdown', 'description' => 'How work is done in this project: read it first.'],
            ['uri' => 'semitexa://docs/events/deferred', 'name' => 'Deferred Handler', 'mimeType' => 'text/markdown', 'description' => 'Heavy work after the response.'],
        ], $listed);
    }

    /** Without /u, \R takes the second byte of «х» for the end of a line. */
    #[Test]
    public function a_pages_name_keeps_its_letters(): void
    {
        file_put_contents($this->root . '/vendor/semitexa/docs/docs/en/events/deferred.md', "---\r\nsummary: Дах---\r\nid: events/deferred\r\ntitle: Рух подій\r\n---\r\n# Рух");

        $page = $this->docs()->resources()[1]->toArray();

        self::assertSame(['Рух подій', 'Дах---'], [$page['name'], $page['description']]);
    }

    #[Test]
    public function a_listed_page_is_read_and_a_uri_outside_the_index_is_not(): void
    {
        $docs = $this->docs();

        self::assertSame(['mimeType' => 'text/markdown', 'text' => '# Agents'], $docs->read('semitexa://project/AGENTS.md'));
        self::assertStringEndsWith('# Deferred', $docs->read('semitexa://docs/events/deferred')['text'] ?? '');
        self::assertNull($docs->read('semitexa://docs/events/draft'));
        self::assertNull($docs->read('semitexa://docs/../../../../.env'));
        self::assertNull($docs->read('semitexa://project/.env'));
    }

    /** A listed file that cannot be read went out as an empty page, read successfully. */
    #[Test]
    public function a_listed_file_that_cannot_be_read_is_an_error_not_an_empty_page(): void
    {
        // A stream wrapper that says the file is there and then refuses to
        // open it: chmod 000 is no failure at all to a test run as root.
        stream_wrapper_register('mcp-unreadable', UnreadableFileStream::class);
        try {
            self::assertTrue(is_file('mcp-unreadable://project/AGENTS.md'), 'listed: the file is there');

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('AGENTS.md is listed but cannot be read.');

            (new ProjectDocs())->inProject('mcp-unreadable://project')->read('semitexa://project/AGENTS.md');
        } finally {
            stream_wrapper_unregister('mcp-unreadable');
        }
    }

    /**
     * id-mcp-project-docs-unreadable-cached: an unreadable page was read as
     * '', had no id, and was left out of an index the worker then kept.
     */
    #[Test]
    public function an_unreadable_docs_page_is_an_error_and_the_index_without_it_is_not_kept(): void
    {
        $readableBefore = UnreadablePageTree::$readable;
        stream_wrapper_register('mcp-docs-tree', UnreadablePageTree::class);
        try {
            $docs = (new ProjectDocs())->inProject('mcp-docs-tree://project');
            UnreadablePageTree::$readable = false;
            $refusal = null;
            try {
                $docs->resources();
            } catch (\RuntimeException $e) {
                $refusal = $e->getMessage();
            }
            self::assertSame('The docs page events/locked.md cannot be read.', $refusal, 'not left out in silence');

            UnreadablePageTree::$readable = true;
            $uris = array_map(static fn (McpResourceEntry $r): string => $r->uri, $docs->resources());
            self::assertSame(['semitexa://docs/events/locked'], $uris, 'readable now, and listed: nothing was kept');
        } finally {
            stream_wrapper_unregister('mcp-docs-tree');
            UnreadablePageTree::$readable = $readableBefore;
        }
    }

    private function docs(): ProjectDocs
    {
        return (new ProjectDocs())->inProject($this->root);
    }
}

/** A docs tree of one page, events/locked.md, that opens only while $readable. */
final class UnreadablePageTree
{
    public static bool $readable = true;

    /** @var resource|null */
    public $context;

    /** @var list<string> */
    private array $entries = [];

    private string $content = '';

    private int $position = 0;

    /** @return array<string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        $rest = substr($path, strlen('mcp-docs-tree://project'));
        if ($rest === '/vendor/semitexa/docs/docs/en/events/locked.md') {
            return ['mode' => 0o100644, 'size' => 64];
        }
        if (in_array($rest, ['', '/vendor', '/vendor/semitexa', '/vendor/semitexa/docs', '/vendor/semitexa/docs/docs', '/vendor/semitexa/docs/docs/en', '/vendor/semitexa/docs/docs/en/events'], true)) {
            return ['mode' => 0o040755];
        }

        return false;
    }

    private string $dir = '';

    public function dir_opendir(string $path, int $options): bool
    {
        $this->dir = rtrim(substr($path, strlen('mcp-docs-tree://project')), '/');

        return $this->dir_rewinddir();
    }

    public function dir_readdir(): string|false
    {
        return array_shift($this->entries) ?? false;
    }

    public function dir_rewinddir(): bool
    {
        $this->entries = match ($this->dir) {
            '/vendor/semitexa/docs/docs/en' => ['events'],
            '/vendor/semitexa/docs/docs/en/events' => ['locked.md'],
            default => [],
        };

        return true;
    }

    public function dir_closedir(): bool
    {
        return true;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->content = "---\nid: events/locked\ntitle: Locked\n---\n# Locked";
        $this->position = 0;

        return self::$readable;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr($this->content, $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen($this->content);
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return ['mode' => 0o100644, 'size' => strlen($this->content)];
    }
}

/** Every path is a regular file that cannot be opened. */
final class UnreadableFileStream
{
    /** @var resource|null */
    public $context;

    /** @return array<string, int> */
    public function url_stat(string $path, int $flags): array
    {
        return ['mode' => 0o100644, 'size' => 8];
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return false;
    }
}
