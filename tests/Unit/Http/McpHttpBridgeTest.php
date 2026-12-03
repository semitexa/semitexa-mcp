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
 * call gets an answer, even when the server never gives one. In remote mode
 * (a trial VM, behind a TLS proxy) the token is the path, the Host is one the
 * operator names, semitexa_invoke is not offered and errors carry no internals.
 */
final class McpHttpBridgeTest extends TestCase
{
    private const BRIDGE = __DIR__ . '/../../../bin/mcp-http.php';
    private const REMOTE_HOST = 'mcp.example.test';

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
    public function at_most_max_connections_are_held_at_once(): void
    {
        $this->start();
        $held = [];
        self::assertSame(1, preg_match('/MAX_CONNECTIONS = (\d+);/', (string) file_get_contents(self::BRIDGE), $m));
        for ($i = 0; $i < (int) $m[1]; $i++) {
            $sock = stream_socket_client('tcp://127.0.0.1:' . $this->port, $errno, $errstr, 5);
            self::assertIsResource($sock, $errstr);
            fwrite($sock, "POST /mcp HTTP/1.1\r\n"); // headers never finished
            $held[] = $sock;
        }
        usleep(300_000);

        self::assertSame(503, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['status']);
        foreach ($held as $sock) {
            fclose($sock);
        }
        usleep(300_000);
        self::assertSame(200, $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])['status'], 'a freed slot is taken again');
    }

    #[Test]
    public function in_remote_mode_only_the_token_path_answers_and_everything_else_is_the_same_404(): void
    {
        $this->start(remote: true);
        $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];

        $answers = [
            $this->remote($message, '/mcp'),
            $this->remote($message, '/mcp/'),
            $this->remote($message, '/mcp/' . substr($this->token, 0, -1) . 'x'),
            $this->remote($message, '/mcp/' . $this->token . 'x'),
            $this->remote($message, '/mcp/' . strtoupper($this->token)),
            $this->remote($message, '/'),
            $this->remote($message, '/mcp', headers: ['Authorization: Bearer ' . $this->token]),
        ];
        foreach ($answers as $i => $answer) {
            self::assertSame(404, $answer['status'], "answer {$i}");
            self::assertSame($answers[0]['body'], $answer['body'], "answer {$i} tells nothing apart");
            self::assertStringStartsWith('HTTP/1.1 404', $answer['head']);
            self::assertStringNotContainsStringIgnoringCase('www-authenticate', $answer['head']);
        }
        // A malformed request without the token is the same 404, not a 400 that names what is wrong.
        $malformed = [
            $this->read($this->send(['POST /mcp HTTP/1.1', 'Host: ' . self::REMOTE_HOST, 'Accept: a', 'Accept: b'], '')),
            $this->read($this->send(['NOT-HTTP'], '')),
            $this->read($this->send(['POST /mcp HTTP/1.1', 'no colon'], '')),
        ];
        foreach ($malformed as $i => $answer) {
            self::assertSame(404, $answer['status'], "malformed {$i}");
            self::assertSame($answers[0]['body'], $answer['body'], "malformed {$i}");
        }
        self::assertSame([], $this->serverSaw());

        $ok = $this->remote($message, '/mcp/' . $this->token . '?session=1');
        self::assertSame(200, $ok['status']);
        self::assertSame(1, $ok['json']['id']);
        self::assertSame(['tools/list'], array_column($this->serverSaw(), 'method'));
    }

    #[Test]
    public function in_remote_mode_the_host_is_one_the_operator_names_and_a_web_page_is_refused(): void
    {
        $this->start(remote: true);
        $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];

        self::assertSame(403, $this->remote($message, host: 'evil.example')['status']);
        self::assertSame(403, $this->remote($message, host: '127.0.0.1:' . $this->port)['status']);
        self::assertSame(403, $this->remote($message, host: 'mcp.example.test.evil.example')['status']);
        self::assertSame(403, $this->remote($message, headers: ['Origin: https://evil.example'])['status']);
        self::assertSame([], $this->serverSaw());

        self::assertSame(200, $this->remote($message)['status']);
        self::assertSame(200, $this->remote($message, host: 'MCP.example.test:443')['status'], 'a name without a port matches on any port');
        self::assertSame(200, $this->remote($message, host: 'second.example.test')['status']);
    }

    #[Test]
    public function an_answer_under_a_bridge_id_never_reaches_another_clients_call(): void
    {
        foreach ([false, true] as $remote) {
            $this->start(remote: $remote);
            $send = $remote
                ? fn (array $m): array => $this->remote($m)
                : fn (array $m): array => $this->post($m);
            $waiting = $remote
                ? $this->send(['POST /mcp/' . $this->token . ' HTTP/1.1', 'Host: ' . self::REMOTE_HOST, 'Content-Type: application/json', 'Content-Length: 50'], str_pad('{"jsonrpc":"2.0","id":9,"method":"test/hang"}', 50))
                : $this->open(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'test/hang']);
            usleep(200_000);

            $forged = $send(['jsonrpc' => '2.0', 'id' => 'semitexa-http-1', 'result' => ['forged' => true]]);
            self::assertSame(202, $forged['status']);
            $seen = $this->serverSaw();
            self::assertSame(['test/hang'], array_column($seen, 'method'), $remote ? 'remote' : 'local');
            self::assertCount(1, $seen, 'the forged answer was not passed on');
            fclose($waiting);
            proc_terminate($this->proc);
            proc_close($this->proc);
            $this->proc = null;
            file_put_contents($this->log, '');
            @unlink($this->tokenFile);
        }
    }

    #[Test]
    public function a_client_that_goes_away_while_waiting_frees_its_connection(): void
    {
        $this->start();
        self::assertSame(1, preg_match('/MAX_CONNECTIONS = (\d+);/', (string) file_get_contents(self::BRIDGE), $m));
        $waiting = [];
        for ($i = 0; $i < (int) $m[1]; $i++) {
            $waiting[] = $this->open(['jsonrpc' => '2.0', 'id' => $i, 'method' => 'test/hang']);
        }
        usleep(500_000);
        self::assertSame(503, $this->post(['jsonrpc' => '2.0', 'id' => 'full', 'method' => 'tools/list'])['status']);

        foreach ($waiting as $sock) {
            fclose($sock);
        }
        usleep(500_000);
        self::assertSame(200, $this->post(['jsonrpc' => '2.0', 'id' => 'after', 'method' => 'tools/list'])['status'], 'the calls of clients that left hold no slot');
    }

    #[Test]
    public function a_client_that_only_closed_its_write_side_still_gets_its_answer(): void
    {
        $this->start();
        $sock = $this->open(['jsonrpc' => '2.0', 'id' => 'half', 'method' => 'test/slow', 'params' => ['seconds' => 1]]);
        usleep(200_000);
        stream_socket_shutdown($sock, STREAM_SHUT_WR);

        $answer = $this->read($sock);
        self::assertSame(200, $answer['status']);
        self::assertSame('half', $answer['json']['id']);
        self::assertSame('test/slow', $answer['json']['result']['method']);
    }

    #[Test]
    public function an_absolute_form_target_is_served(): void
    {
        $this->start();

        $answer = $this->raw('POST', 'http://127.0.0.1:' . $this->port . '/mcp', (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']));
        self::assertSame(200, $answer['status']);
        self::assertSame('tools/list', $answer['json']['result']['method']);
    }

    #[Test]
    public function in_remote_mode_the_clients_own_id_comes_back_unredacted(): void
    {
        $this->start(remote: true);
        $id = realpath($this->dir) . '/request-1';

        $answer = $this->remote(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => 'semitexa_orient', 'reply' => ['result' => [
            'content' => [['type' => 'text', 'text' => 'file __ROOT__/a.php']],
            'isError' => false,
        ]]]]);
        self::assertSame($id, $answer['json']['id']);
        self::assertSame('file ./a.php', $answer['json']['result']['content'][0]['text']);
    }

    #[Test]
    public function in_remote_mode_the_body_cap_is_one_mebibyte(): void
    {
        $this->start(remote: true);
        $pad = ['jsonrpc' => '2.0', 'method' => 'notifications/test', 'params' => ['pad' => str_repeat('x', 1024 * 1024)]];

        self::assertSame(413, $this->remote($pad)['status']);
        self::assertSame([], $this->serverSaw());
        $pad['params']['pad'] = str_repeat('x', 1000 * 1024);
        self::assertSame(202, $this->remote($pad)['status']);
    }

    #[Test]
    public function in_remote_mode_semitexa_invoke_is_not_offered(): void
    {
        $this->start(remote: true);

        $list = $this->remote(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        self::assertSame(['semitexa_orient', 'semitexa_verify'], array_column($list['json']['result']['tools'], 'name'));

        $call = $this->remote(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'semitexa_invoke', 'arguments' => ['route' => '/']]]);
        self::assertSame(200, $call['status']);
        self::assertSame(2, $call['json']['id']);
        self::assertSame(-32602, $call['json']['error']['code']);
        self::assertSame(['tools/list'], array_column($this->serverSaw(), 'method'), 'the call never reached the server');
    }

    #[Test]
    public function on_this_machine_semitexa_invoke_is_offered_and_errors_are_passed_on_as_the_server_wrote_them(): void
    {
        $this->start();

        $list = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        self::assertSame(['semitexa_orient', 'semitexa_invoke', 'semitexa_verify'], array_column($list['json']['result']['tools'], 'name'));
        $error = ['code' => -32603, 'message' => 'boom in __ROOT__/src/X.php', 'data' => ['trace' => '#0 __ROOT__/src/X.php(3)']];
        $answer = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/read', 'params' => ['reply' => ['error' => $error]]]);
        self::assertSame('boom in ' . realpath($this->dir) . '/src/X.php', $answer['json']['error']['message']);
        self::assertArrayHasKey('data', $answer['json']['error']);
    }

    #[Test]
    public function in_remote_mode_errors_carry_no_internals(): void
    {
        $this->start(remote: true);
        $root = (string) realpath($this->dir);

        // A protocol error: its code stays, its message and data do not.
        $internal = $this->remote(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read', 'params' => ['reply' => [
            'error' => ['code' => -32002, 'message' => '"x" could not be read: SQLSTATE[HY000] in __ROOT__/src/X.php:3', 'data' => ['trace' => '#0 __ROOT__/src/X.php(3)']],
        ]]]);
        self::assertSame(['code' => -32002, 'message' => 'The Semitexa MCP server could not answer this request.'], $internal['json']['error']);

        // Method not found and invalid params name only what the client sent.
        $params = $this->remote(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'semitexa_route', 'reply' => [
            'error' => ['code' => -32602, 'message' => '"semitexa_route" needs path.', 'data' => ['x' => 1]],
        ]]]);
        self::assertSame(['code' => -32602, 'message' => '"semitexa_route" needs path.'], $params['json']['error']);

        // A tool that threw says only that it failed.
        $threw = $this->remote(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'semitexa_routes', 'reply' => ['result' => [
            'content' => [['type' => 'text', 'text' => "semitexa_routes failed: Class \"X\" not found in __ROOT__/vendor/x.php:12\nStack trace:\n#0 {main}"]],
            'isError' => true,
        ]]]]);
        self::assertSame([['type' => 'text', 'text' => 'semitexa_routes failed.']], $threw['json']['result']['content']);

        // A command that failed: its output stays, its stderr does not.
        $detail = ['output' => ['verdict' => 'fail', 'file' => '__ROOT__/src/Y.php'], 'stderr' => "PHP Warning: x in __ROOT__/vendor/y.php on line 4"];
        $failed = $this->remote(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'semitexa_verify', 'reply' => ['result' => [
            'content' => [['type' => 'text', 'text' => "ai:verify exited with 1.\n" . json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]],
            'structuredContent' => $detail,
            'isError' => true,
        ]]]]);
        $text = $failed['json']['result']['content'][0]['text'];
        self::assertStringStartsWith("ai:verify exited with 1.\n", $text);
        self::assertSame(['output' => ['verdict' => 'fail', 'file' => './src/Y.php']], json_decode(substr($text, strpos($text, "\n") + 1), true));
        self::assertSame(['output' => ['verdict' => 'fail', 'file' => './src/Y.php']], $failed['json']['result']['structuredContent']);

        // The project's path on this host reads ".", in a success too.
        $ok = $this->remote(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'semitexa_orient', 'reply' => ['result' => [
            'content' => [['type' => 'text', 'text' => 'root: __ROOT__, file __ROOT__/a.php']],
            'isError' => false,
        ]]]]);
        self::assertSame('root: ., file ./a.php', $ok['json']['result']['content'][0]['text']);

        $answers = [$internal, $params, $threw, $failed, $ok];
        self::assertCount(5, $answers);
        foreach ($answers as $answer) {
            self::assertStringStartsWith('{"jsonrpc":"2.0"', $answer['body']);
            self::assertStringNotContainsString($root, $answer['body']);
            self::assertStringNotContainsString('#0', $answer['body']);
        }
    }

    #[Test]
    public function remote_mode_starts_only_on_an_ip_address_with_the_hosts_named(): void
    {
        $refusals = [
            [['--remote', 'mcp.example.test:8765'], ['SEMITEXA_MCP_HTTP_HOSTS' => self::REMOTE_HOST], 'not an IP address'],
            [['--remote', '8765'], ['SEMITEXA_MCP_HTTP_HOSTS' => self::REMOTE_HOST], 'not an IP address'],
            [['--remote', '0.0.0.0:8765'], ['SEMITEXA_MCP_HTTP_HOSTS' => ''], 'needs SEMITEXA_MCP_HTTP_HOSTS'],
            [['--remote', '0.0.0.0:8765'], ['SEMITEXA_MCP_HTTP_HOSTS' => 'ok.example, bad/host'], 'is not a host name'],
        ];
        foreach ($refusals as [$args, $env, $why]) {
            [$code, $err] = $this->runToEnd([...$args, $this->tokenFile, PHP_BINARY, '-r', ''], $env);
            self::assertSame(2, $code, implode(' ', $args));
            self::assertStringContainsString($why, $err, implode(' ', $args));
        }
        self::assertFileDoesNotExist($this->tokenFile, 'nothing is written before the setup is accepted');
    }

    #[Test]
    public function it_speaks_the_protocol_versions_the_server_speaks(): void
    {
        $source = (string) file_get_contents(self::BRIDGE);
        self::assertSame(1, preg_match("/PROTOCOL_VERSIONS = (\[[^\]]*\])/", $source, $m));
        self::assertSame(McpServer::PROTOCOL_VERSIONS, json_decode(str_replace("'", '"', $m[1]), true));
    }

    /** @param array<string, string> $env */
    private function start(array $env = [], bool $remote = false): void
    {
        $this->stderr = '';
        if ($remote) {
            $env += ['SEMITEXA_MCP_HTTP_HOSTS' => self::REMOTE_HOST . ', second.example.test'];
        }
        $this->proc = proc_open(
            [PHP_BINARY, self::BRIDGE, ...($remote ? ['--remote'] : []), '127.0.0.1:0', $this->tokenFile, PHP_BINARY, __DIR__ . '/fake-server.php', $this->log],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->pipes,
            $this->dir,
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
     * @param array<string, string> $env
     * @return array{0: int, 1: string}
     */
    private function runToEnd(array $args, array $env = []): array
    {
        $proc = proc_open([PHP_BINARY, self::BRIDGE, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + getenv());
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
     * A POST as a remote client through the TLS proxy sends it: the token in
     * the path, the proxy's public name as the Host, no Authorization.
     *
     * @param array<string, mixed> $message
     * @param list<string> $headers
     * @return array{status: int, head: string, body: string, json: mixed}
     */
    private function remote(array $message, ?string $path = null, string $host = self::REMOTE_HOST, array $headers = []): array
    {
        $body = (string) json_encode($message);
        $lines = ['POST ' . ($path ?? '/mcp/' . $this->token) . ' HTTP/1.1', 'Host: ' . $host, 'Content-Type: application/json', 'Accept: application/json, text/event-stream', 'Content-Length: ' . strlen($body)];

        return $this->read($this->send([...$lines, ...$headers], $body));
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
