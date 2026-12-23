<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Mcp\Application\Service\McpServer;
use Semitexa\Mcp\Domain\Contract\McpPromptProviderInterface;
use Semitexa\Mcp\Domain\Contract\McpResourceProviderInterface;
use Semitexa\Mcp\Domain\Contract\McpToolProviderInterface;
use Semitexa\Mcp\Domain\Model\McpResourceEntry;
use Semitexa\Mcp\Domain\Model\McpPrompt;
use Semitexa\Mcp\Domain\Model\McpTool;
use Semitexa\Mcp\Domain\Model\McpToolResult;

/**
 * The protocol as a client sees it (tk-mcp-core-server): what initialize
 * answers, how tools from several providers are listed and called, and that a
 * tool's failure reaches the agent as a result it can read.
 */
final class McpServerTest extends TestCase
{
    /** @var list<string> */
    private array $said = [];

    #[Test]
    public function initialize_answers_the_version_asked_when_spoken_and_the_newest_otherwise(): void
    {
        $asked = $this->server([new ProbeTools()])->handle($this->request('initialize', ['protocolVersion' => '2025-03-26']));
        $unknown = $this->server([new ProbeTools()])->handle($this->request('initialize', ['protocolVersion' => '1999-01-01']));

        self::assertSame('2025-03-26', $asked['result']['protocolVersion']);
        self::assertSame('2025-11-25', $unknown['result']['protocolVersion']);
        self::assertSame(['name' => 'semitexa', 'version' => '1'], $asked['result']['serverInfo']);
        self::assertSame('Check before you report.', $asked['result']['instructions']);
    }

    /** A client offers resources and prompts only when the server says it has them. */
    #[Test]
    public function initialize_names_only_the_capabilities_some_provider_gives(): void
    {
        $toolsOnly = $this->server([new ProbeTools()])->handle($this->request('initialize'));
        $all = $this->server([new ProbeTools(), new ProbeDocs()])->handle($this->request('initialize'));

        self::assertSame(['tools'], array_keys($toolsOnly['result']['capabilities']));
        self::assertSame(['tools', 'resources', 'prompts'], array_keys($all['result']['capabilities']));
    }

    #[Test]
    public function tools_of_every_provider_are_listed_with_their_hints_and_a_duplicate_name_is_said(): void
    {
        $response = $this->server([new ProbeTools(), new ProbeDuplicateTools()])->handle($this->request('tools/list'));

        self::assertSame(['echo', 'fail', 'throw', 'other'], array_column($response['result']['tools'], 'name'));
        self::assertSame(
            ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            $response['result']['tools'][0]['annotations'],
        );
        self::assertEquals(new \stdClass(), $response['result']['tools'][3]['inputSchema']['properties'], 'an empty object, not a list');
        self::assertSame(['Tool "echo" of ' . ProbeDuplicateTools::class . ' is dropped: ' . ProbeTools::class . ' has it.'], $this->said);
    }

    #[Test]
    public function a_tool_is_called_with_its_arguments_and_answers_text_and_structured_content(): void
    {
        $response = $this->server([new ProbeTools()])->handle($this->request('tools/call', ['name' => 'echo', 'arguments' => ['word' => 'hi']]));

        self::assertSame(['said' => 'hi'], $response['result']['structuredContent']);
        self::assertFalse($response['result']['isError']);
        self::assertSame("{\n    \"said\": \"hi\"\n}", $response['result']['content'][0]['text']);
    }

    /** The agent must see why, so it can try otherwise: a result, not a protocol error. */
    #[Test]
    public function a_failing_or_throwing_tool_answers_a_result_the_agent_reads(): void
    {
        $server = $this->server([new ProbeTools()]);

        $failed = $server->handle($this->request('tools/call', ['name' => 'fail', 'arguments' => []]));
        $threw = $server->handle($this->request('tools/call', ['name' => 'throw']));

        self::assertSame(['content' => [['type' => 'text', 'text' => 'verify did not pass']], 'isError' => true], $failed['result']);
        self::assertSame(['content' => [['type' => 'text', 'text' => 'throw failed: disk on fire']], 'isError' => true], $threw['result']);
    }

    /** idea-mcp-missing-argument-error-shows-example: the error shows the shape of a call, from the schema. */
    #[Test]
    public function a_missing_argument_error_shows_a_call_built_from_the_schema(): void
    {
        $tool = new McpTool('plan', 'Plans.', ['type' => 'object', 'properties' => [
            'goal' => ['type' => 'string', 'examples' => ['add a blog']],
            'phase' => ['type' => 'string', 'enum' => ['work', 'right']],
            'limit' => ['type' => 'integer'],
            'dry' => ['type' => 'boolean', 'default' => false],
            'files' => ['type' => 'array'],
            'meta' => ['type' => 'object'],
            'note' => ['type' => 'string'],
            'optional' => ['type' => 'string'],
        ], 'required' => ['goal', 'phase', 'limit', 'dry', 'files', 'meta', 'note', 'bare']]);

        self::assertSame(
            '{"goal":"add a blog","phase":"work","limit":1,"dry":false,"files":[],"meta":{},"note":"<note>","bare":"<bare>"}',
            json_encode($tool->exampleArguments()),
            'only what is required, each from its example, its first allowed value, its default or its type',
        );
    }

    /** tk-mcp-numeric-argument-names-decode-as-list: the transports keep {"0":…} an object, so its example is shown, as one. */
    #[Test]
    public function an_example_whose_keys_read_as_numbers_is_shown_as_an_object(): void
    {
        $server = $this->server([new class implements McpToolProviderInterface {
            public function tools(): array
            {
                return [new McpTool('numbered', 'Needs an input named 0.', ['type' => 'object', 'properties' => ['0' => ['type' => 'string'], 'word' => ['type' => 'string']], 'required' => ['0']])];
            }

            public function call(string $name, array $arguments): McpToolResult
            {
                return McpToolResult::json([]);
            }
        }]);

        self::assertSame(
            self::told('"numbered" needs 0. Call it with arguments like {"0":"<0>"}.'),
            $server->handle($this->request('tools/call', ['name' => 'numbered', 'arguments' => ['word' => 'x']]))['result'] ?? null,
        );
    }

    /** Review, mcp#16: a direct caller sends the shown example back as an object, and the schema of tools/list is one. */
    #[Test]
    public function a_direct_caller_sends_numeric_names_back_as_an_object_and_the_schema_lists_them_as_one(): void
    {
        $seen = new \ArrayObject();
        $server = $this->server([new class ($seen) implements McpToolProviderInterface {
            public function __construct(private \ArrayObject $seen)
            {
            }

            public function tools(): array
            {
                return [new McpTool('numbered', 'Needs an input named 0.', ['type' => 'object', 'properties' => ['0' => ['type' => 'string']], 'required' => ['0']])];
            }

            public function call(string $name, array $arguments): McpToolResult
            {
                $this->seen->append($arguments);

                return McpToolResult::json(['ok' => true]);
            }
        }]);

        $example = json_decode('{"0":"<0>"}', false);
        $response = $server->handle($this->request('tools/call', ['name' => 'numbered', 'arguments' => $example]));
        self::assertSame(true, $response['result']['structuredContent']['ok'] ?? $response, 'the example, sent back as the object it decodes to');
        self::assertSame([[0 => '<0>']], $seen->getArrayCopy());
        self::assertSame(
            self::told('The arguments of "numbered" are an object.'),
            $server->handle($this->request('tools/call', ['name' => 'numbered', 'arguments' => ['<0>']]))['result'] ?? null,
            'a plain list is still a JSON array',
        );
        self::assertStringContainsString(
            '"inputSchema":{"type":"object","properties":{"0":{"type":"string"}}',
            (string) json_encode($server->handle($this->request('tools/list', []))),
        );
    }

    /** Review, mcp#15: an example JSON cannot hold leaves the hint out; one with broken UTF-8 has it replaced. */
    #[Test]
    public function an_example_json_cannot_hold_leaves_only_the_names(): void
    {
        $server = $this->server([new class implements McpToolProviderInterface {
            public function tools(): array
            {
                return [
                    new McpTool('ratio', 'Needs a ratio.', ['type' => 'object', 'properties' => ['ratio' => ['type' => 'number', 'default' => \INF]], 'required' => ['ratio']]),
                    new McpTool('label', 'Needs a label.', ['type' => 'object', 'properties' => ['label' => ['type' => 'string', 'examples' => ["caf\xE9"]]], 'required' => ['label']]),
                ];
            }

            public function call(string $name, array $arguments): McpToolResult
            {
                return McpToolResult::json([]);
            }
        }]);

        self::assertSame(self::told('"ratio" needs ratio.'), $server->handle($this->request('tools/call', ['name' => 'ratio', 'arguments' => ['x' => 1]]))['result'] ?? null);
        self::assertSame(self::told("\"label\" needs label. Call it with arguments like {\"label\":\"caf\u{FFFD}\"}."), $server->handle($this->request('tools/call', ['name' => 'label', 'arguments' => ['x' => 1]]))['result'] ?? null);
    }

    /** Review, mcp#15: the example, sent back as a transport decodes it, is a call the server takes. */
    #[Test]
    public function the_example_sent_back_is_taken(): void
    {
        $server = $this->server([new ProbeTools()]);
        $message = (string) $server->handle($this->request('tools/call', ['name' => 'echo', 'arguments' => []]))['result']['content'][0]['text'];
        self::assertSame(1, preg_match('/like (\{.*\})\.$/', $message, $m), $message);

        $retry = $server->handle($this->request('tools/call', ['name' => 'echo', 'arguments' => json_decode($m[1], true)]));

        self::assertArrayNotHasKey('error', $retry);
        self::assertArrayHasKey('result', $retry);
        self::assertFalse($retry['result']['isError'] ?? null);
    }

    #[Test]
    public function an_unknown_tool_is_a_protocol_error_and_arguments_it_cannot_take_are_told_to_the_agent(): void
    {
        $server = $this->server([new ProbeTools()]);

        self::assertSame(['code' => -32602, 'message' => 'No tool "nope".'], $server->handle($this->request('tools/call', ['name' => 'nope']))['error']);
        self::assertSame(self::told('"echo" needs word. Call it with arguments like {"word":"<word>"}.'), $server->handle($this->request('tools/call', ['name' => 'echo', 'arguments' => []]))['result'] ?? null);
        self::assertSame(self::told('The arguments of "echo" are an object.'), $server->handle($this->request('tools/call', ['name' => 'echo', 'arguments' => ['hi']]))['result'] ?? null);
    }

    #[Test]
    public function resources_are_listed_and_read_and_an_unknown_one_is_not_found(): void
    {
        $server = $this->server([new ProbeDocs()]);

        self::assertSame([['uri' => 'semitexa://docs/intro', 'name' => 'intro', 'mimeType' => 'text/markdown']], $server->handle($this->request('resources/list'))['result']['resources']);
        self::assertSame(
            [['uri' => 'semitexa://docs/intro', 'mimeType' => 'text/markdown', 'text' => '# Intro']],
            $server->handle($this->request('resources/read', ['uri' => 'semitexa://docs/intro']))['result']['contents'],
        );
        self::assertSame(['code' => -32002, 'message' => 'No resource "semitexa://docs/none".'], $server->handle($this->request('resources/read', ['uri' => 'semitexa://docs/none']))['error']);
    }

    #[Test]
    public function prompts_are_listed_and_got_with_their_arguments(): void
    {
        $server = $this->server([new ProbeDocs()]);

        self::assertSame('add_html_page', $server->handle($this->request('prompts/list'))['result']['prompts'][0]['name']);
        self::assertSame(
            [['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Add an HTML page at /pricing.']]],
            $server->handle($this->request('prompts/get', ['name' => 'add_html_page', 'arguments' => ['path' => '/pricing']]))['result']['messages'],
        );
        self::assertSame(-32602, $server->handle($this->request('prompts/get', ['name' => 'nope']))['error']['code']);
    }

    #[Test]
    public function a_notification_gets_no_answer_and_a_bad_message_or_method_an_error(): void
    {
        $server = $this->server([new ProbeTools()]);

        self::assertNull($server->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));
        self::assertSame(-32600, $server->handle(['method' => 'ping', 'id' => 1])['error']['code']);
        self::assertSame(-32600, $server->handle(['jsonrpc' => '2.0', 'method' => 'ping', 'id' => ['x']])['error']['code']);
        self::assertSame(['code' => -32601, 'message' => 'No method "tools/delete".'], $server->handle($this->request('tools/delete'))['error']);
        self::assertEquals(['jsonrpc' => '2.0', 'id' => 7, 'result' => new \stdClass()], $server->handle($this->request('ping')));
    }

    /** @param list<object> $providers */
    private function server(array $providers): McpServer
    {
        $said = &$this->said;

        return new McpServer($providers, 'semitexa', '1', 'Check before you report.', static function (string $line) use (&$said): void {
            $said[] = $line;
        });
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function request(string $method, array $params = []): array
    {
        return ['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => $params];
    }

    /** @return array<string, mixed> a failed call as the agent reads it */
    private static function told(string $text): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => true];
    }
}

final class ProbeTools implements McpToolProviderInterface
{
    public function tools(): array
    {
        return [
            new McpTool('echo', 'Says the word back.', ['type' => 'object', 'properties' => ['word' => ['type' => 'string']], 'required' => ['word']], readOnly: true, idempotent: true),
            new McpTool('fail', 'Always fails.'),
            new McpTool('throw', 'Always throws.'),
        ];
    }

    public function call(string $name, array $arguments): McpToolResult
    {
        return match ($name) {
            'echo' => McpToolResult::json(['said' => $arguments['word']]),
            'fail' => McpToolResult::error('verify did not pass'),
            default => throw new \RuntimeException('disk on fire'),
        };
    }
}

final class ProbeDuplicateTools implements McpToolProviderInterface
{
    public function tools(): array
    {
        return [new McpTool('echo', 'A second echo.'), new McpTool('other', 'Another tool.')];
    }

    public function call(string $name, array $arguments): McpToolResult
    {
        return McpToolResult::text($name);
    }
}

final class ProbeDocs implements McpResourceProviderInterface, McpPromptProviderInterface
{
    public function resources(): array
    {
        return [new McpResourceEntry('semitexa://docs/intro', 'intro')];
    }

    public function read(string $uri): ?array
    {
        return $uri === 'semitexa://docs/intro' ? ['mimeType' => 'text/markdown', 'text' => '# Intro'] : null;
    }

    public function prompts(): array
    {
        return [new McpPrompt('add_html_page', 'Add an HTML page.', [['name' => 'path', 'description' => 'Its path', 'required' => true]])];
    }

    public function get(string $name, array $arguments): ?array
    {
        return $name === 'add_html_page' ? [['role' => 'user', 'text' => 'Add an HTML page at ' . ($arguments['path'] ?? '/') . '.']] : null;
    }
}
