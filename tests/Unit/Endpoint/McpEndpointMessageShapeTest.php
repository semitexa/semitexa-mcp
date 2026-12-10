<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Tests\Unit\Endpoint;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Mcp\Application\Handler\PayloadHandler\McpEndpointHandler;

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
}
