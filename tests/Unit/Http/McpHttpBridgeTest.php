<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Tests\Unit\Http;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Mcp\Application\Service\McpServer;

/**
 * Some MCP clients connect only over HTTP. bin/mcp-http.php serves the
 * stdio server to them on this machine: a request reaches the server only
 * with the right token, from a client that is not a web page, and every
 * call gets an answer, even when the server never gives one.
 */
final class McpHttpBridgeTest extends TestCase
{
    private const BRIDGE = __DIR__ . '/../../../bin/mcp-http.php';

    /** @var resource|null */
    private $proc = null;
    /** @var array<int, resource> */
    private array $pipes = [];
    private string $dir;
    private string $log;
    private string $tokenFile;
    private string $token = '';
    private int $port = 0;
    private string $stderr = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mcp-http-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->log = $this->dir . '/server.log';
        touch($this->log);
        $this->tokenFile = $this->dir . '/mcp-http.token';
    }

    protected function tearDown(): void
    {
        if ($this->proc !== null) {
            @proc_terminate($this->proc);
            @proc_close($this->proc);
        }
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    #[Test]
    public function a_client_with_the_token_talks_to_the_server_under_its_own_ids(): void
    {
        $this->start();

        $init = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']]);
        self::assertSame(200, $init['status']);
        self::assertStringContainsString('content-type: application/json', strtolower($init['head']));
        self::assertSame(1, $init['json']['id'], 'the client gets its own id back');
        self::assertSame('initialize', $init['json']['result']['method']);

        $initialized = $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], ['MCP-Protocol-Version: 2025-06-18']);
        self::assertSame(202, $initialized['status']);
        self::assertSame('', $initialized['body']);

        $call = $this->post(['jsonrpc' => '2.0', 'id' => 'abc', 'method' => 'tools/call', 'params' => ['name' => 'semitexa_orient']], ['MCP-Protocol-Version: 2025-06-18']);
        self::assertSame(200, $call['status']);
        self::assertSame('abc', $call['json']['id']);
        self::assertSame(['name' => 'semitexa_orient'], $call['json']['result']['params']);

        $seen = $this->serverSaw();
        self::assertSame(['initialize', 'notifications/initialized', 'tools/call'], array_column($seen, 'method'));
        self::assertSame(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $seen[1], 'a notification goes through as one, with no id');
    }

    #[Test]
    public function two_clients_that_send_the_same_id_each_get_their_own_answer(): void
    {
        $this->start();
        $a = $this->open(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'test/hang']);
        $b = $this->open(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $c = $this->open(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'prompts/list']);

        $answerB = $this->read($b)['json'];
        $answerC = $this->read($c)['json'];
        self::assertSame([1, 'tools/list'], [$answerB['id'], $answerB['result']['method']]);
        self::assertSame([1, 'prompts/list'], [$answerC['id'], $answerC['result']['method']]);
        fclose($a);

        $ids = array_column($this->serverSaw(), 'id');
        self::assertCount(3, array_unique($ids), 'the server saw three distinct ids: ' . json_encode($ids));
    }

    #[Test]
    public function a_request_without_the_right_token_never_reaches_the_server(): void
    {
        $this->start();
        $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];

        $none = $this->post($message, [], token: null);
        self::assertSame(401, $none['status']);
        self::assertStringContainsString('www-authenticate: bearer', strtolower($none['head']));
        self::assertSame(401, $this->post($message, [], token: 'x' . substr($this->token, 1))['status']);
        self::assertSame(401, $this->post($message, ['Authorization: Basic ' . base64_encode('a:' . $this->token)], token: null)['status']);

        self::assertSame([], $this->serverSaw());
        self::assertSame(200, $this->post($message, [], token: null, extra: ['authorization: bearer ' . $this->token])['status'], 'the scheme is case-insensitive');
    }

    #[Test]
    public function a_web_page_cannot_reach_the_server(): void
    {
        $this->start();
        $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];

        // A page in the developer's browser sends an Origin, even with the token stolen.
        $fromPage = $this->post($message, ['Origin: https://evil.example']);
        self::assertSame(403, $fromPage['status']);
        // DNS rebinding: a name that resolves to 127.0.0.1 carries that name as its Host.
        $rebound = $this->post($message, [], host: 'evil.example:' . $this->port);
        self::assertSame(403, $rebound['status']);
        self::assertSame(403, $this->post($message, [], host: '127.0.0.1:' . ($this->port + 1))['status']);

        self::assertSame([], $this->serverSaw());
        self::assertSame(200, $this->post($message, [], host: 'localhost:' . $this->port)['status']);
    }

    #[Test]
    public function what_is_not_one_json_rpc_message_posted_to_mcp_is_refused(): void
    {
        $this->start();
        $message = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

        self::assertSame(405, $this->raw('GET', '/mcp', '', [])['status']);
        self::assertSame(405, $this->raw('DELETE', '/mcp', '', [])['status']);
        self::assertSame(404, $this->raw('POST', '/other', $message)['status']);
        self::assertSame(415, $this->raw('POST', '/mcp', $message, ['Content-Type: text/plain'])['status']);
        self::assertSame(400, $this->raw('POST', '/mcp', $message, ['MCP-Protocol-Version: 1999-01-01'])['status']);
        self::assertSame(413, $this->raw('POST', '/mcp', '', ['Content-Length: ' . (5 * 1024 * 1024)], length: false)['status']);
        self::assertSame(411, $this->raw('POST', '/mcp', '', ['Transfer-Encoding: chunked'], length: false)['status']);
        self::assertSame(400, $this->raw('POST', '/mcp', $message, ['Host: 127.0.0.1:' . $this->port])['status'], 'a second Host header');

        $batch = $this->raw('POST', '/mcp', '[' . $message . ']');
        self::assertSame(400, $batch['status']);
        self::assertSame(-32600, $batch['json']['error']['code']);
        $garbage = $this->raw('POST', '/mcp', '{not json');
        self::assertSame(-32700, $garbage['json']['error']['code']);

        self::assertSame([], $this->serverSaw());
    }

    #[Test]
    public function a_request_whose_id_is_not_a_string_or_an_integer_is_refused(): void
    {
        $this->start();
        foreach ([[], ['a' => 1], true, 1.5] as $id) {
            $answer = $this->post(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/list']);
            self::assertSame(400, $answer['status'], json_encode($id) ?: '');
            self::assertSame(-32600, $answer['json']['error']['code']);
        }
        self::assertSame([], $this->serverSaw());
    }

    #[Test]
    public function a_server_that_stops_reading_does_not_stop_the_bridge(): void
    {
        $this->start(['SEMITEXA_MCP_HTTP_TIMEOUT' => '1']);
        $stall = $this->open(['jsonrpc' => '2.0', 'id' => 's', 'method' => 'test/stall']);
        usleep(200_000);
        $started = microtime(true);
        // Far more than a pipe holds: a blocking write would wait for the server.
        $big = [];
        foreach ([1, 2, 3] as $id) {
            $big[$id] = $this->open(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/list', 'params' => ['pad' => str_repeat('x', 1024 * 1024)]]);
        }

        self::assertSame(405, $this->raw('GET', '/mcp', '', [])['status'], 'another client is answered meanwhile');
        $first = $this->read($big[1]);
        self::assertSame(504, $first['status']);
        self::assertSame(1, $first['json']['id']);
        self::assertLessThan(5.0, microtime(true) - $started, 'the timeout fired while the server was not reading');
        fclose($stall);
        fclose($big[2]);
        fclose($big[3]);
    }

    #[Test]
    public function notifications_to_a_server_that_stops_reading_do_not_grow_the_queue_without_end(): void
    {
        $this->start();
        // Long enough that the server never reads again during the test: with
        // 6 seconds, seven 3.5 MiB posts on a loaded machine outlasted the
        // stall, the server drained the queue and no 503 came (review, mcp#8).
        $stall = $this->open(['jsonrpc' => '2.0', 'id' => 's', 'method' => 'test/stall', 'params' => ['seconds' => 30]]);
        usleep(200_000);
        $statuses = [];
        // 3.5 MiB each, under the 4 MiB body cap: the sixth passes the 16 MiB queue cap.
        for ($i = 0; $i < 7; $i++) {
            $statuses[] = $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/test', 'params' => ['pad' => str_repeat('x', 3584 * 1024)]])['status'];
        }

        self::assertSame(202, $statuses[0]);
        self::assertSame(503, $statuses[6], 'statuses: ' . implode(',', $statuses));
        fclose($stall);
    }

    #[Test]
    public function a_call_the_server_never_answers_gets_an_error_answer(): void
    {
        $this->start(['SEMITEXA_MCP_HTTP_TIMEOUT' => '1']);
        $hang = $this->post(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'test/hang']);

        self::assertSame(504, $hang['status']);
        self::assertSame(7, $hang['json']['id']);
        self::assertSame(-32603, $hang['json']['error']['code']);
        self::assertSame(200, $this->post(['jsonrpc' => '2.0', 'id' => 8, 'method' => 'tools/list'])['status'], 'the bridge keeps serving');
    }

    #[Test]
    public function when_the_server_ends_the_waiting_call_is_answered_and_the_bridge_exits(): void
    {
        $this->start();
        $waiting = $this->open(['jsonrpc' => '2.0', 'id' => 'w', 'method' => 'test/hang']);
        $die = $this->post(['jsonrpc' => '2.0', 'id' => 'd', 'method' => 'test/die']);

        self::assertSame(502, $die['status']);
        self::assertSame('d', $die['json']['id']);
        $answer = $this->read($waiting);
        self::assertSame(502, $answer['status']);
        self::assertSame('w', $answer['json']['id']);

        $deadline = microtime(true) + 5;
        while (proc_get_status($this->proc)['running'] && microtime(true) < $deadline) {
            usleep(50_000);
        }
        self::assertFalse(proc_get_status($this->proc)['running'], 'the bridge exited');
    }

    #[Test]
    public function the_token_file_is_created_private_and_a_readable_one_is_refused(): void
    {
        $this->start();
        self::assertSame(0o600, fileperms($this->tokenFile) & 0o777);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->token);
        self::assertStringContainsString('listening on', $this->stderr);
        self::assertStringNotContainsString($this->token, $this->stderr, 'the token is never printed');

        chmod($this->tokenFile, 0o644);
        [$code, $err] = $this->runToEnd(['127.0.0.1:0', $this->tokenFile, PHP_BINARY, '-r', '']);
        self::assertSame(2, $code);
        self::assertStringContainsString('chmod 600', $err);
    }

    #[Test]
    public function it_listens_on_this_machine_only(): void
    {
        foreach (['0.0.0.0:8765', '192.168.1.10:8765', '[::]:8765', 'example.com:8765', '8765'] as $listen) {
            [$code, $err] = $this->runToEnd([$listen, $this->tokenFile, PHP_BINARY, '-r', '']);
            self::assertSame(2, $code, $listen);
            self::assertStringContainsString('not a loopback address', $err, $listen);
        }
        self::assertFileDoesNotExist($this->tokenFile, 'nothing is written before the address is accepted');
    }

    #[Test]
    public function it_speaks_the_protocol_versions_the_server_speaks(): void
    {
        $source = (string) file_get_contents(self::BRIDGE);
        self::assertSame(1, preg_match("/PROTOCOL_VERSIONS = (\[[^\]]*\])/", $source, $m));
        self::assertSame(McpServer::PROTOCOL_VERSIONS, json_decode(str_replace("'", '"', $m[1]), true));
    }

    /** @param array<string, string> $env */
    private function start(array $env = []): void
    {
        $this->proc = proc_open(
            [PHP_BINARY, self::BRIDGE, '127.0.0.1:0', $this->tokenFile, PHP_BINARY, __DIR__ . '/fake-server.php', $this->log],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->pipes,
            null,
            $env + getenv(),
        );
        stream_set_blocking($this->pipes[2], false);
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $this->stderr .= (string) fread($this->pipes[2], 8192);
            if (preg_match('~listening on http://127\.0\.0\.1:(\d+)/mcp~', $this->stderr, $m) === 1) {
                $this->port = (int) $m[1];
                $this->token = trim((string) file_get_contents($this->tokenFile));

                return;
            }
            usleep(20_000);
        }
        self::fail('the bridge did not start: ' . $this->stderr);
    }

    /**
     * @param list<string> $args
     * @return array{0: int, 1: string}
     */
    private function runToEnd(array $args): array
    {
        $proc = proc_open([PHP_BINARY, self::BRIDGE, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        $err = (string) stream_get_contents($pipes[2]);

        return [proc_close($proc), $err];
    }

    /**
     * @param array<string, mixed> $message
     * @param list<string> $headers
     * @param list<string> $extra headers sent as written, after the others
     * @return array{status: int, head: string, body: string, json: mixed}
     */
    private function post(array $message, array $headers = [], ?string $token = '', ?string $host = null, array $extra = []): array
    {
        $sock = $this->open($message, $headers, $token, $host, $extra);

        return $this->read($sock);
    }

    /**
     * @param array<string, mixed> $message
     * @param list<string> $headers
     * @param list<string> $extra
     * @return resource
     */
    private function open(array $message, array $headers = [], ?string $token = '', ?string $host = null, array $extra = [])
    {
        $body = (string) json_encode($message);
        $lines = ['POST /mcp HTTP/1.1', 'Host: ' . ($host ?? '127.0.0.1:' . $this->port), 'Content-Type: application/json', 'Accept: application/json, text/event-stream', 'Content-Length: ' . strlen($body)];
        if ($token !== null) {
            $lines[] = 'Authorization: Bearer ' . ($token === '' ? $this->token : $token);
        }

        return $this->send([...$lines, ...$headers, ...$extra], $body);
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, head: string, body: string, json: mixed}
     */
    private function raw(string $method, string $path, string $body, array $headers = ['Content-Type: application/json'], bool $length = true): array
    {
        $lines = ["{$method} {$path} HTTP/1.1", 'Host: 127.0.0.1:' . $this->port, 'Authorization: Bearer ' . $this->token];
        if (!array_filter($headers, static fn (string $h): bool => stripos($h, 'content-type:') === 0)) {
            $lines[] = 'Content-Type: application/json';
        }
        if ($length) {
            $lines[] = 'Content-Length: ' . strlen($body);
        }

        return $this->read($this->send([...$lines, ...$headers], $body));
    }

    /**
     * @param list<string> $lines
     * @return resource
     */
    private function send(array $lines, string $body)
    {
        $sock = stream_socket_client('tcp://127.0.0.1:' . $this->port, $errno, $errstr, 5);
        self::assertIsResource($sock, $errstr);
        fwrite($sock, implode("\r\n", $lines) . "\r\n\r\n" . $body);

        return $sock;
    }

    /**
     * @param resource $sock
     * @return array{status: int, head: string, body: string, json: mixed}
     */
    private function read($sock): array
    {
        stream_set_timeout($sock, 10);
        $response = (string) stream_get_contents($sock);
        fclose($sock);
        [$head, $body] = array_pad(explode("\r\n\r\n", $response, 2), 2, '');
        preg_match('~^HTTP/1\.1 (\d{3})~', $head, $m);

        return ['status' => (int) ($m[1] ?? 0), 'head' => $head, 'body' => $body, 'json' => json_decode($body, true)];
    }

    /** @return list<array<string, mixed>> */
    private function serverSaw(): array
    {
        usleep(100_000);
        $raw = file_get_contents($this->log);
        // An unreadable log must not read as "the server saw nothing" (review of #8).
        self::assertIsString($raw, 'the server log could not be read');
        $lines = array_filter(explode("\n", $raw));

        return array_values(array_map(static fn (string $l): array => (array) json_decode($l, true), $lines));
    }
}
