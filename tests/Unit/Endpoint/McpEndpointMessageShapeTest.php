<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Tests\Unit\Endpoint;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Mcp\Application\Handler\PayloadHandler\McpEndpointHandler;
use Semitexa\Mcp\Application\Service\McpServer;

/**
 * What POST /mcp takes for the client's answer to a request of ours: it is
 * accepted with 202, not dispatched as a request without a method.
 */
final class McpEndpointMessageShapeTest extends TestCase
{
    #[Test]
    public function a_result_or_an_error_with_an_id_is_a_response(): void
    {
        self::assertTrue(McpEndpointHandler::isResponse(['jsonrpc' => '2.0', 'id' => 1, 'result' => []]));
        self::assertTrue(McpEndpointHandler::isResponse(['jsonrpc' => '2.0', 'id' => 'a', 'error' => ['code' => -1, 'message' => 'no']]));
        self::assertTrue(McpEndpointHandler::isResponse(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'parse']]));
    }

    #[Test]
    public function a_response_with_a_bad_id_or_error_is_not_accepted(): void
    {
        self::assertFalse(McpEndpointHandler::isResponse(['jsonrpc' => '2.0', 'id' => true, 'result' => []]));
        self::assertFalse(McpEndpointHandler::isResponse(['jsonrpc' => '2.0', 'id' => 1.5, 'result' => []]));
        self::assertFalse(McpEndpointHandler::isResponse(['jsonrpc' => '2.0', 'id' => null, 'result' => []]));
        self::assertFalse(McpEndpointHandler::isResponse(['jsonrpc' => '2.0', 'id' => 1, 'error' => 42]));
        self::assertFalse(McpEndpointHandler::isResponse(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => '1', 'message' => 'no']]));
        self::assertFalse(McpEndpointHandler::isResponse(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => 1]]));
        self::assertFalse(McpEndpointHandler::isResponse(['jsonrpc' => '2.0', 'id' => [1], 'error' => ['code' => 1, 'message' => 'no']]));
    }

    #[Test]
    public function a_request_a_notification_or_a_malformed_message_is_not(): void
    {
        self::assertFalse(McpEndpointHandler::isResponse(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']));
        self::assertFalse(McpEndpointHandler::isResponse(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));
        self::assertFalse(McpEndpointHandler::isResponse(['jsonrpc' => '2.0', 'id' => 1, 'result' => [], 'error' => []]));
        self::assertFalse(McpEndpointHandler::isResponse(['jsonrpc' => '2.0', 'result' => []]));
        self::assertFalse(McpEndpointHandler::isResponse(['id' => 1, 'result' => []]));
        self::assertFalse(McpEndpointHandler::isResponse([]));
    }

    #[Test]
    public function a_body_that_is_not_json_is_a_parse_error(): void
    {
        self::assertSame(McpServer::PARSE_ERROR, McpEndpointHandler::message('not json'));
        self::assertSame(McpServer::PARSE_ERROR, McpEndpointHandler::message('{"jsonrpc":'));
    }

    #[Test]
    public function json_that_is_not_one_message_object_is_an_invalid_request(): void
    {
        foreach (['{}', '[]', '5', 'null', '"x"', '[{"jsonrpc":"2.0","id":1,"method":"ping"}]', '{"0":{"jsonrpc":"2.0"}}', ' {"0":1}'] as $body) {
            self::assertSame(McpServer::INVALID_REQUEST, McpEndpointHandler::message($body), $body);
        }
    }

    #[Test]
    public function an_object_with_a_property_name_php_objects_refuse_is_still_json(): void
    {
        // json_decode to objects throws on "\u0000x"; it is valid JSON all the same.
        self::assertSame(["\0x" => 1], McpEndpointHandler::message('{"\u0000x":1}'));
    }

    #[Test]
    public function a_message_object_comes_back_as_it_was_sent(): void
    {
        self::assertSame(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'],
            McpEndpointHandler::message("\n  {\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/list\"}"),
        );
    }

    #[Test]
    public function a_member_named_by_a_number_is_dropped_not_refused(): void
    {
        self::assertSame(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'],
            McpEndpointHandler::message('{"jsonrpc":"2.0","id":1,"method":"ping","1":"x"}'),
        );
    }

    /** CodeRabbit on #12: a failure's data with a non-UTF-8 file name emptied the body. */
    #[Test]
    public function an_answer_with_bytes_that_are_not_utf8_is_still_json(): void
    {
        $answer = ['jsonrpc' => '2.0', 'id' => 3, 'result' => ['isError' => true, 'structuredContent' => ['failing' => ["src/\xFF.php"]]]];

        $decoded = json_decode(McpEndpointHandler::encode($answer), true);

        self::assertIsArray($decoded);
        self::assertSame(3, $decoded['id'] ?? null);
        $result = $decoded['result'] ?? null;
        self::assertIsArray($result);
        $structured = $result['structuredContent'] ?? null;
        self::assertIsArray($structured);
        self::assertSame(["src/\u{FFFD}.php"], $structured['failing'] ?? null);
    }

    #[Test]
    public function an_answer_that_cannot_be_encoded_is_an_internal_error_for_its_id(): void
    {
        $decoded = json_decode(McpEndpointHandler::encode(['jsonrpc' => '2.0', 'id' => 4, 'result' => ['n' => NAN]]), true);

        self::assertIsArray($decoded);
        self::assertSame(4, $decoded['id'] ?? null);
        $error = $decoded['error'] ?? null;
        self::assertIsArray($error);
        self::assertSame(-32603, $error['code'] ?? null);
    }

    /** tk-mcp-numeric-argument-names-decode-as-list: the endpoint keeps an arguments object one, and a JSON array a list. */
    #[Test]
    public function arguments_whose_names_read_as_numbers_stay_an_object(): void
    {
        $object = McpEndpointHandler::message('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"n","arguments":{"0":"x"}}}');
        $list = McpEndpointHandler::message('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"n","arguments":["x"]}}');

        self::assertIsArray($object);
        self::assertIsArray($object['params'] ?? null);
        self::assertEquals(new \ArrayObject([0 => 'x']), $object['params']['arguments'] ?? null);
        self::assertIsArray($list);
        self::assertSame(['name' => 'n', 'arguments' => ['x']], $list['params'] ?? null);
    }

    /** Review, mcp#16: prompts/get gets its arguments as they were; a member named with a leading NUL keeps the object. */
    #[Test]
    public function only_tools_call_arguments_are_kept_an_object_and_a_nul_named_member_does_not_stop_it(): void
    {
        $prompt = McpEndpointHandler::message('{"jsonrpc":"2.0","id":1,"method":"prompts/get","params":{"name":"p","arguments":{"0":"x"}}}');
        $nul = McpEndpointHandler::message('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"n","arguments":{"0":"x"},"_meta":{"\\u0000k":1}}}');

        self::assertIsArray($prompt);
        self::assertSame(['name' => 'p', 'arguments' => ['x']], $prompt['params'] ?? null);
        self::assertIsArray($nul);
        self::assertIsArray($nul['params'] ?? null);
        self::assertEquals(new \ArrayObject([0 => 'x']), $nul['params']['arguments'] ?? null);
    }
}
