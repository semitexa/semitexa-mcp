<?php

declare(strict_types=1);

/*
 * Serves a stdio MCP server over Streamable HTTP: on this machine, or in
 * remote mode behind a TLS proxy (a trial VM).
 *
 * Some MCP clients connect only over HTTP. This bridge runs on the HOST, next
 * to mcp-relay.php, and starts the server command as a child (`bin/semitexa
 * mcp`, which brings the relay and its reconnects with it). Each POST to /mcp
 * carries one JSON-RPC message, which goes to the child as one line. A request
 * is answered with the child's answer as application/json. A notification or a
 * response is answered 202.
 *
 * It listens on a loopback address only, and a request has to pass every gate
 * before anything reaches the server:
 * - a Host naming that loopback address. A DNS name that resolves to 127.0.0.1
 *   lets a web page reach the port (DNS rebinding), and its requests carry that
 *   name.
 * - no Origin header. A browser sends one, and an MCP client on this machine
 *   does not.
 * - `Authorization: Bearer <token>`, with the token compared in constant time.
 *   The token is read from the token file, or created there (0600) on the first
 *   start, and is never printed.
 * - POST to /mcp only. GET is 405: this bridge opens no server-to-client
 *   stream, so a server's own notifications are dropped.
 * - JSON content, a supported MCP-Protocol-Version when one is sent, a
 *   Content-Length within the cap, one message per request (no batches).
 *
 * Remote mode (`--remote`) is for a trial VM whose TLS proxy forwards to the
 * bridge. The address may be any IP the proxy reaches. Instead of the bearer
 * token and the loopback Host:
 * - the token is the path: /mcp/<token>, compared in constant time. A wrong or
 *   missing one is a 404, the same answer as any other path, so a scanner
 *   learns nothing. No Authorization header is read.
 * - the Host must be one of SEMITEXA_MCP_HTTP_HOSTS (the names the proxy is
 *   reached by; a name without a port matches it on any port).
 * - the body cap is 1 MiB.
 * - semitexa_invoke is not offered: tools/list leaves it out and a call to it
 *   is answered "unknown tool" without reaching the server.
 * - errors carry no internals: a protocol error keeps its code and gets a
 *   fixed message (but "method not found" and "invalid params", which name
 *   only what the client sent), a tool that threw says only that it failed, a
 *   failed command's stderr is dropped (its output stays: it is what the
 *   agent acts on), and the project's path on this host reads ".".
 * Both modes take at most MAX_CONNECTIONS connections at once; past it, 503.
 *
 * Request ids are rewritten on the way in and restored on the way out, so two
 * clients that both send id 1 each get their own answer. A call the server has
 * not answered in SEMITEXA_MCP_HTTP_TIMEOUT seconds (960 by default: ai:verify
 * may take 900) gets an error answer. If the server ends, every waiting call
 * gets an error answer and the bridge exits. Plain PHP, no autoloader.
 *
 *     php mcp-http.php <127.0.0.1:port> <token file> <server command> [args...]
 *     SEMITEXA_MCP_HTTP_HOSTS=mcp.example.com \
 *       php mcp-http.php --remote <ip:port> <token file> <server command> [args...]
 */

final class SemitexaMcpHttpBridge
{
    /**
     * The versions McpServer::PROTOCOL_VERSIONS speaks. Kept equal by
     * McpHttpBridgeTest: this file loads no class to ask.
     */
    public const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    private const MAX_HEADER_BYTES = 16384;
    private const MAX_BODY_BYTES = 4 * 1024 * 1024;
    private const REMOTE_MAX_BODY_BYTES = 1024 * 1024;
    /** Connections being read or waiting for an answer; past it, a new one gets 503. */
    public const MAX_CONNECTIONS = 64;
    /** Tools a remote client is not offered. */
    public const REMOTE_HIDDEN_TOOLS = ['semitexa_invoke'];
    /** What a remote client reads for a protocol error that might carry internals. */
    private const REMOTE_ERROR = 'The Semitexa MCP server could not answer this request.';
    /** How long a client may take to send its request. */
    private const READ_SECONDS = 30;
    /** Bytes waiting to go to a server that is not reading; past it, a new call gets 503. */
    private const MAX_QUEUED_BYTES = 16 * 1024 * 1024;

    /** @var resource */
    private $server;

    /** @var array{proc: resource, in: resource, out: resource}|null */
    private ?array $child = null;

    /** @var array<int, array{sock: resource, buf: string, since: float, passed: bool}> connections still sending their request; passed once its headers passed the gate */
    private array $reading = [];

    /** @var array<string, array{sock: resource, id: mixed, since: float, method: string, tool: ?string, eof: bool}> bridge id => the call waiting for it; eof once its client stopped sending */
    private array $waiting = [];

    private int $nextId = 0;
    private string $childBuffer = '';

    /**
     * Lines for the server that its stdin has not taken yet. The pipe is
     * non-blocking: a server that stops reading must not stop the loop,
     * or no timeout fires and no other client is answered (review of #8).
     */
    private string $toServer = '';

    /** @var list<string> the Host values a request may carry */
    private array $hosts;

    /**
     * @param list<string> $command
     * @param list<string>|null $remoteHosts the Host values remote mode allows; null on this machine only
     * @param string $root the project's path on this host, which a remote client reads as "."
     */
    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $token,
        private readonly array $command,
        private readonly int $timeout,
        private readonly ?array $remoteHosts = null,
        private readonly string $root = '',
    ) {
    }

    public function run(): int
    {
        $address = str_contains($this->host, ':') ? "[{$this->host}]" : $this->host;
        $server = @stream_socket_server("tcp://{$address}:{$this->port}", $errno, $errstr);
        if ($server === false) {
            fwrite(STDERR, "semitexa mcp http: cannot listen on {$address}:{$this->port}: {$errstr}\n");

            return 1;
        }
        $this->server = $server;
        $name = (string) stream_socket_get_name($server, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->hosts = ["{$address}:{$port}", "localhost:{$port}"];

        $this->child = $this->start();
        if ($this->child === null) {
            fwrite(STDERR, "semitexa mcp http: could not start the server\n");

            return 1;
        }
        fwrite(STDERR, $this->remoteHosts === null
            ? "semitexa mcp http: listening on http://{$address}:{$port}/mcp\n"
            : "semitexa mcp http: listening on http://{$address}:{$port}/mcp/<token> (remote mode, Host: " . implode(', ', $this->remoteHosts) . ")\n");

        while ($this->child !== null) {
            $out = $this->child['out'];
            $read = [$this->server, $out];
            foreach ($this->reading as $connection) {
                $read[] = $connection['sock'];
            }
            // Watched for the client going away: its slot is freed then, not
            // when the server answers or the call times out (review of #9).
            $waitingFor = [];
            foreach ($this->waiting as $bridgeId => $call) {
                if (!$call['eof']) {
                    $read[] = $call['sock'];
                    $waitingFor[(int) $call['sock']] = $bridgeId;
                }
            }
            $in = $this->child['in'];
            $write = $this->toServer !== '' && is_resource($in) ? [$in] : null;
            $except = null;
            if (@stream_select($read, $write, $except, 1) === false) {
                continue; // interrupted by a signal
            }
            if ($write !== null) {
                $this->flush();
            }
            foreach ($read as $stream) {
                if ($stream === $this->server) {
                    $this->accept();
                } elseif ($stream === $out) {
                    if (!$this->fromChild()) {
                        return 1;
                    }
                } elseif (isset($waitingFor[(int) $stream])) {
                    $this->fromWaiting($waitingFor[(int) $stream]);
                } else {
                    $this->fromClient((int) $stream);
                }
            }
            $this->expire();
        }

        return 1;
    }

    /**
     * A waiting client sent more, or stopped sending. One request per
     * connection: what it sends now is dropped. At its EOF the client may
     * have gone, or only closed its write side and still read (review of #9):
     * the call is kept and still answered, but no longer counts against
     * MAX_CONNECTIONS. Past MAX_CONNECTIONS such calls, the oldest is dropped.
     */
    private function fromWaiting(string $bridgeId): void
    {
        $call = $this->waiting[$bridgeId] ?? null;
        if ($call === null) {
            return; // answered earlier in this pass
        }
        $chunk = @fread($call['sock'], 65536);
        if (($chunk !== '' && $chunk !== false) || !feof($call['sock'])) {
            return;
        }
        $this->waiting[$bridgeId]['eof'] = true;
        $ended = array_keys(array_filter($this->waiting, static fn (array $c): bool => $c['eof']));
        if (count($ended) > self::MAX_CONNECTIONS) {
            $oldest = $ended[0]; // insertion order is the order the calls came in
            @fclose($this->waiting[$oldest]['sock']);
            unset($this->waiting[$oldest]);
        }
    }

    /** Connections that count against MAX_CONNECTIONS: being read, or waiting with the client still sending. */
    private function held(): int
    {
        return count($this->reading) + count(array_filter($this->waiting, static fn (array $c): bool => !$c['eof']));
    }

    private function accept(): void
    {
        $sock = @stream_socket_accept($this->server, 0);
        if ($sock === false) {
            return;
        }
        if ($this->held() >= self::MAX_CONNECTIONS) {
            $this->respond($sock, 503, self::encode(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32000, 'message' => 'Too many connections. Try again later.']]));

            return;
        }
        stream_set_blocking($sock, false);
        $this->reading[(int) $sock] = ['sock' => $sock, 'buf' => '', 'since' => microtime(true), 'passed' => false];
    }

    private function fromClient(int $key): void
    {
        $connection = $this->reading[$key];
        $chunk = fread($connection['sock'], 65536);
        if ($chunk === '' || $chunk === false) {
            if (feof($connection['sock'])) {
                unset($this->reading[$key]);
                @fclose($connection['sock']);
            }

            return;
        }
        $connection['buf'] .= $chunk;
        $this->reading[$key] = $connection;

        $end = strpos($connection['buf'], "\r\n\r\n");
        if ($end === false) {
            if (strlen($connection['buf']) > self::MAX_HEADER_BYTES) {
                $this->refuse($key, 431, 'Request headers too large.');
            }

            return;
        }
        if ($end > self::MAX_HEADER_BYTES) {
            $this->refuse($key, 431, 'Request headers too large.');

            return;
        }
        $lines = explode("\r\n", substr($connection['buf'], 0, $end));
        $requestLine = explode(' ', (string) array_shift($lines));
        if (count($requestLine) !== 3 || !str_starts_with($requestLine[2], 'HTTP/1.')) {
            $this->refuse($key, 400, 'Not an HTTP/1.x request.');

            return;
        }
        [$method, $target] = $requestLine;
        $headers = [];
        foreach ($lines as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                $this->refuse($key, 400, 'Malformed header.');

                return;
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            if (isset($headers[$name])) {
                // Two Host or Authorization headers: which one counts is
                // where a smuggled request hides.
                $this->refuse($key, 400, 'Repeated header: ' . $name . '.');

                return;
            }
            $headers[$name] = trim(substr($line, $colon + 1));
        }

        $refusal = $this->gate($method, $target, $headers);
        if ($refusal !== null) {
            // In remote mode a gate's 404 is the token's; what it refuses after that is said as it is.
            $this->refuse($key, $refusal[0], $refusal[1], $refusal[0] === 401 ? ['WWW-Authenticate: Bearer'] : [], afterToken: $refusal[0] !== 404);

            return;
        }
        $this->reading[$key]['passed'] = true;

        $length = (int) $headers['content-length'];
        $body = substr($connection['buf'], $end + 4);
        if (strlen($body) < $length) {
            return; // more to come
        }
        unset($this->reading[$key]);
        $this->dispatch($connection['sock'], substr($body, 0, $length));
    }

    /**
     * Why this request is refused, before its body is read; null to let it through.
     *
     * @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: string}|null
     */
    private function gate(string $method, string $target, array $headers): ?array
    {
        // An absolute-form target (http://host/mcp) is one HTTP/1.1 servers accept (review of #9).
        $path = explode('?', (string) preg_replace('~^https?://[^/?#]*~i', '', $target), 2)[0];
        if ($this->remoteHosts !== null) {
            if (!hash_equals('/mcp/' . $this->token, $path)) {
                return [404, 'Not found.'];
            }
            if (!$this->remoteHostAllowed(strtolower($headers['host'] ?? ''))) {
                return [403, 'Host not allowed.'];
            }
            if (isset($headers['origin'])) {
                return [403, 'Requests from a web page are not allowed.'];
            }
        } else {
            if ($path !== '/mcp') {
                return [404, 'Not found. The MCP endpoint is /mcp.'];
            }
            if (!in_array(strtolower($headers['host'] ?? ''), $this->hosts, true)) {
                return [403, 'Host not allowed.'];
            }
            if (isset($headers['origin'])) {
                return [403, 'Requests from a web page are not allowed.'];
            }
            $authorization = $headers['authorization'] ?? '';
            if (strncasecmp($authorization, 'Bearer ', 7) !== 0 || !hash_equals($this->token, substr($authorization, 7))) {
                return [401, 'Missing or wrong bearer token.'];
            }
        }
        if ($method !== 'POST') {
            return [405, 'Only POST is served: this bridge opens no server-to-client stream.'];
        }
        if (strtolower(trim(explode(';', $headers['content-type'] ?? '')[0])) !== 'application/json') {
            return [415, 'Content-Type must be application/json.'];
        }
        if (isset($headers['mcp-protocol-version']) && !in_array($headers['mcp-protocol-version'], self::PROTOCOL_VERSIONS, true)) {
            return [400, 'Unsupported MCP-Protocol-Version.'];
        }
        if (isset($headers['transfer-encoding'])) {
            return [411, 'Send the body with a Content-Length.'];
        }
        if (!isset($headers['content-length']) || !ctype_digit($headers['content-length'])) {
            return [411, 'Content-Length required.'];
        }
        if ((int) $headers['content-length'] > ($this->remoteHosts === null ? self::MAX_BODY_BYTES : self::REMOTE_MAX_BODY_BYTES)) {
            return [413, 'Request body too large.'];
        }

        return null;
    }

    /** A Host remote mode serves: one listed, or a listed name without a port, on any port. */
    private function remoteHostAllowed(string $host): bool
    {
        if (in_array($host, $this->remoteHosts ?? [], true)) {
            return true;
        }

        return preg_match('/^(.+):\d{1,5}$/', $host, $m) === 1 && in_array($m[1], $this->remoteHosts ?? [], true);
    }

    /** @param resource $sock */
    private function dispatch($sock, string $body): void
    {
        $message = json_decode($body);
        if (!$message instanceof \stdClass) {
            $error = is_array($message)
                ? [-32600, 'Batches are not supported: send one JSON-RPC message per request.']
                : [-32700, 'Parse error: the body is not one JSON-RPC message.'];
            $this->respond($sock, 400, self::encode(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => $error[0], 'message' => $error[1]]]));

            return;
        }
        if (strlen($this->toServer) > self::MAX_QUEUED_BYTES) {
            // Whatever the message: a server that is not reading must not grow
            // the queue until the bridge runs out of memory (review of #8).
            $id = isset($message->method) && property_exists($message, 'id') && (is_string($message->id) || is_int($message->id)) ? $message->id : null;
            $this->respond($sock, 503, self::encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32603, 'message' => 'The Semitexa MCP server is not taking requests. Try again later.']]));

            return;
        }
        if (!isset($message->method) && ($this->remoteHosts !== null || (is_string($message->id ?? null) && str_starts_with($message->id, 'semitexa-http-')))) {
            // An answer to a server request: the bridge passes no server
            // request on, so there is none to answer, and one under a bridge
            // id would be delivered to another client's waiting call.
            $this->respond($sock, 202, '');

            return;
        }
        if (!isset($message->method) || !property_exists($message, 'id')) {
            // A notification, or the client's answer to the server: nothing comes back.
            $this->toChild(self::encode($message));
            $this->respond($sock, 202, '');

            return;
        }
        if (!is_string($message->id) && !is_int($message->id)) {
            // Rewritten to a string, an array id would reach the server as a valid request.
            $this->respond($sock, 400, self::encode(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid request: the id must be a string or an integer.']]));

            return;
        }
        $method = is_string($message->method) ? $message->method : '';
        $tool = $method === 'tools/call' && ($message->params ?? null) instanceof \stdClass && is_string($message->params->name ?? null) ? $message->params->name : null;
        if ($this->remoteHosts !== null && $tool !== null && in_array($tool, self::REMOTE_HIDDEN_TOOLS, true)) {
            $this->respond($sock, 200, self::encode(['jsonrpc' => '2.0', 'id' => $message->id, 'error' => ['code' => -32602, 'message' => "Unknown tool: {$tool}"]]));

            return;
        }
        $bridgeId = 'semitexa-http-' . (++$this->nextId);
        $this->waiting[$bridgeId] = ['sock' => $sock, 'id' => $message->id, 'since' => microtime(true), 'method' => $method, 'tool' => $tool, 'eof' => false];
        $message->id = $bridgeId;
        $this->toChild(self::encode($message));
    }

    /** @return bool false once the server has ended */
    private function fromChild(): bool
    {
        $out = $this->child['out'] ?? null;
        if (!is_resource($out)) {
            return false;
        }
        $chunk = fread($out, 65536);
        if ($chunk !== '' && $chunk !== false) {
            $this->childBuffer .= $chunk;
            while (($nl = strpos($this->childBuffer, "\n")) !== false) {
                $line = substr($this->childBuffer, 0, $nl);
                $this->childBuffer = substr($this->childBuffer, $nl + 1);
                $this->deliver($line);
            }
        }
        if (!feof($out)) {
            return true;
        }
        foreach ($this->waiting as $call) {
            $this->respond($call['sock'], 502, self::encode(['jsonrpc' => '2.0', 'id' => $call['id'], 'error' => ['code' => -32603, 'message' => 'The Semitexa MCP server ended. Start the HTTP bridge again.']]));
        }
        $this->waiting = [];
        fwrite(STDERR, "semitexa mcp http: the server ended\n");
        $this->stop();

        return false;
    }

    private function deliver(string $line): void
    {
        $message = json_decode($line);
        if (!$message instanceof \stdClass || isset($message->method) || !property_exists($message, 'id') || !is_string($message->id)) {
            // A server notification or request: there is no stream to send it on.
            return;
        }
        $call = $this->waiting[$message->id] ?? null;
        if ($call === null) {
            return; // the call timed out, or the client is gone
        }
        unset($this->waiting[$message->id]);
        if ($this->remoteHosts !== null) {
            // Redacted under the bridge's id, which holds no path: the
            // client's own id goes back as it sent it (review of #9).
            $redacted = json_decode($this->withoutRoot(self::encode($this->sanitized($message, $call['method'], $call['tool']))));
            $message = $redacted instanceof \stdClass ? $redacted : $message;
        }
        $message->id = $call['id'];
        $this->respond($call['sock'], 200, self::encode($message));
    }

    /**
     * The server's answer as a remote client may read it: see the class
     * comment, "errors carry no internals".
     */
    private function sanitized(\stdClass $message, string $method, ?string $tool): \stdClass
    {
        if (property_exists($message, 'error')) {
            $error = $message->error instanceof \stdClass ? $message->error : new \stdClass();
            $code = is_int($error->code ?? null) ? $error->code : -32603;
            $plain = in_array($code, [-32601, -32602], true) && is_string($error->message ?? null);
            $message->error = (object) ['code' => $code, 'message' => $plain ? $error->message : self::REMOTE_ERROR];

            return $message;
        }
        $result = $message->result ?? null;
        if (!$result instanceof \stdClass) {
            return $message;
        }
        if ($method === 'tools/list' && is_array($result->tools ?? null)) {
            $result->tools = array_values(array_filter(
                $result->tools,
                static fn (mixed $t): bool => !($t instanceof \stdClass && in_array($t->name ?? null, self::REMOTE_HIDDEN_TOOLS, true)),
            ));
        }
        if ($method === 'tools/call' && ($result->isError ?? false) === true) {
            if (($result->structuredContent ?? null) instanceof \stdClass) {
                unset($result->structuredContent->stderr);
            }
            foreach (is_array($result->content ?? null) ? $result->content : [] as $block) {
                if ($block instanceof \stdClass && is_string($block->text ?? null)) {
                    $block->text = self::failureText($block->text, $tool);
                }
            }
        }

        return $message;
    }

    /**
     * A failed tool's text without internals: "<tool> failed: <exception
     * message>" (McpServer::callTool) is cut to "<tool> failed.", and the
     * JSON detail of a failed command (CommandTools::answer) loses its stderr.
     */
    public static function failureText(string $text, ?string $tool): string
    {
        if ($tool !== null && str_starts_with($text, "{$tool} failed: ")) {
            return "{$tool} failed.";
        }
        $nl = strpos($text, "\n");
        if ($nl === false) {
            return $text;
        }
        $detail = json_decode(substr($text, $nl + 1));
        if (!$detail instanceof \stdClass || !property_exists($detail, 'stderr')) {
            return $text;
        }
        unset($detail->stderr);

        return substr($text, 0, $nl + 1) . json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** The project's path on this host, as "." in what a remote client reads. */
    private function withoutRoot(string $encoded): string
    {
        if (strlen($this->root) < 2) {
            return $encoded;
        }
        // As the answer carries it: JSON-escaped, slashes unescaped (self::encode).
        $root = substr((string) json_encode($this->root, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1, -1);

        return (string) preg_replace('~' . preg_quote($root, '~') . '(?![\w.-])~', '.', $encoded);
    }

    private function expire(): void
    {
        $now = microtime(true);
        foreach ($this->reading as $key => $connection) {
            if ($now - $connection['since'] > self::READ_SECONDS) {
                $this->refuse($key, 408, 'Request not received in time.');
            }
        }
        foreach ($this->waiting as $bridgeId => $call) {
            if ($now - $call['since'] > $this->timeout) {
                unset($this->waiting[$bridgeId]);
                $this->respond($call['sock'], 504, self::encode(['jsonrpc' => '2.0', 'id' => $call['id'], 'error' => ['code' => -32603, 'message' => "The Semitexa MCP server did not answer within {$this->timeout}s."]]));
            }
        }
    }

    /**
     * In remote mode a request that has not shown the token is refused with
     * the same 404 as a wrong path, whatever is wrong with it: a malformed or
     * slow request must not tell a scanner what answers here.
     *
     * @param list<string> $extraHeaders
     */
    private function refuse(int $key, int $status, string $reason, array $extraHeaders = [], bool $afterToken = false): void
    {
        if ($this->remoteHosts !== null && !$afterToken && !$this->reading[$key]['passed']) {
            [$status, $reason, $extraHeaders] = [404, 'Not found.', []];
        }
        $sock = $this->reading[$key]['sock'];
        unset($this->reading[$key]);
        $this->respond($sock, $status, self::encode(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32000, 'message' => $reason]]), $extraHeaders);
    }

    /**
     * One answer, then the connection closes: HTTP/1.1 clients reconnect for
     * the next request.
     *
     * @param resource $sock
     * @param list<string> $extraHeaders
     */
    private function respond($sock, int $status, string $body, array $extraHeaders = []): void
    {
        $reasons = [503 => 'Service Unavailable', 200 => 'OK', 202 => 'Accepted', 400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed', 408 => 'Request Timeout', 411 => 'Length Required', 413 => 'Content Too Large', 415 => 'Unsupported Media Type', 431 => 'Request Header Fields Too Large', 502 => 'Bad Gateway', 504 => 'Gateway Timeout'];
        $head = ["HTTP/1.1 {$status} " . ($reasons[$status] ?? ''), 'Content-Length: ' . strlen($body), 'Cache-Control: no-store', 'Connection: close'];
        if ($body !== '') {
            $head[] = 'Content-Type: application/json';
        }
        if ($status === 405) {
            $head[] = 'Allow: POST';
        }
        $response = implode("\r\n", [...$head, ...$extraHeaders]) . "\r\n\r\n" . $body;
        // A client that stops reading must not hold up everyone else for long.
        stream_set_blocking($sock, true);
        stream_set_timeout($sock, 5);
        try {
            for ($sent = 0; $sent < strlen($response);) {
                $n = @fwrite($sock, substr($response, $sent));
                if ($n === false || $n === 0) {
                    break;
                }
                $sent += $n;
            }
        } catch (\Throwable) {
            // The client went away.
        }
        @fclose($sock);
    }

    /** A line to the server: queued, and sent as far as its stdin takes it now. */
    private function toChild(string $line): void
    {
        $this->toServer .= $line;
        $this->flush();
    }

    /**
     * What the server's stdin takes without blocking. Its stdin may be
     * closed already: fwrite then throws a TypeError, which `@` does not
     * silence (see mcp-relay.php).
     */
    private function flush(): void
    {
        $in = $this->child['in'] ?? null;
        if (!is_resource($in)) {
            $this->toServer = '';

            return;
        }
        try {
            while ($this->toServer !== '') {
                $n = @fwrite($in, substr($this->toServer, 0, 65536));
                if ($n === false) {
                    $this->toServer = ''; // gone: the read loop sees it end

                    return;
                }
                if ($n === 0) {
                    return; // full: stream_select says when it takes more
                }
                $this->toServer = substr($this->toServer, $n);
            }
        } catch (\Throwable) {
            $this->toServer = '';
        }
    }

    /** @return array{proc: resource, in: resource, out: resource}|null */
    private function start(): ?array
    {
        $pipes = [];
        $proc = proc_open($this->command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        if (!is_resource($proc)) {
            return null;
        }
        stream_set_blocking($pipes[0], false);
        stream_set_blocking($pipes[1], false);

        return ['proc' => $proc, 'in' => $pipes[0], 'out' => $pipes[1]];
    }

    private function stop(): void
    {
        if ($this->child === null) {
            return;
        }
        foreach ([$this->child['in'], $this->child['out']] as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        @proc_terminate($this->child['proc']);
        @proc_close($this->child['proc']);
        $this->child = null;
    }

    private static function encode(mixed $message): string
    {
        return json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    }

    /**
     * The token in $file, which is created (0600) when missing. Null, with
     * the reason on stderr, for a token that cannot be trusted: one too short
     * to guess at, or in a file others on this machine may read.
     */
    public static function token(string $file): ?string
    {
        if (!is_file($file)) {
            // Written aside, then linked into place: link() fails when another
            // start created the file first, and both then use that one's token.
            // Written in place, a second start could read it half-written or
            // overwrite it, and so could rename(): with no hard links, the
            // bridge does not start (review of #8).
            $aside = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
            $old = umask(0o077);
            $written = @file_put_contents($aside, bin2hex(random_bytes(32)) . "\n");
            umask($old);
            if ($written !== false) {
                @chmod($aside, 0o600);
                @link($aside, $file);
            }
            @unlink($aside);
            if (!is_file($file)) {
                fwrite(STDERR, "semitexa mcp http: cannot create the token file {$file} (its directory must be writable and support hard links); create it yourself, mode 0600, with 64 random hex characters\n");

                return null;
            }
        }
        clearstatcache(true, $file);
        if (((int) @fileperms($file) & 0o077) !== 0) {
            fwrite(STDERR, "semitexa mcp http: {$file} may be read by other users; chmod 600 it\n");

            return null;
        }
        $token = trim((string) @file_get_contents($file));
        if (strlen($token) < 32) {
            fwrite(STDERR, "semitexa mcp http: the token in {$file} is shorter than 32 characters\n");

            return null;
        }

        return $token;
    }

    /**
     * Host and port of an IP address, for remote mode; null for anything
     * else (a name would be resolved who knows where).
     *
     * @return array{0: string, 1: int}|null
     */
    public static function ipAddress(string $listen): ?array
    {
        if (preg_match('/^(?:\[([0-9a-f:]+)\]|([0-9.]+)):(\d{1,5})$/i', $listen, $m) !== 1 || (int) $m[3] > 65535) {
            return null;
        }
        $host = $m[1] !== '' ? $m[1] : $m[2];

        return filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host, (int) $m[3]] : null;
    }

    /**
     * The Host values remote mode allows, from SEMITEXA_MCP_HTTP_HOSTS
     * (comma- or space-separated); null, with the reason on stderr, when
     * there are none or one is not a host name.
     *
     * @return list<string>|null
     */
    public static function remoteHosts(string $setting): ?array
    {
        $hosts = array_values(array_filter(preg_split('/[\s,]+/', strtolower($setting)) ?: [], static fn (string $h): bool => $h !== ''));
        if ($hosts === []) {
            fwrite(STDERR, "semitexa mcp http: remote mode needs SEMITEXA_MCP_HTTP_HOSTS, the names the TLS proxy is reached by (e.g. mcp.example.com)\n");

            return null;
        }
        foreach ($hosts as $host) {
            if (preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:\d{1,5})?$/', $host) !== 1) {
                fwrite(STDERR, "semitexa mcp http: {$host} in SEMITEXA_MCP_HTTP_HOSTS is not a host name\n");

                return null;
            }
        }

        return $hosts;
    }

    /**
     * Host and port of a loopback address; null for any other. Reaching
     * past this machine needs more than a bearer token in plain HTTP.
     *
     * @return array{0: string, 1: int}|null
     */
    public static function loopback(string $listen): ?array
    {
        if (preg_match('/^(?:\[([0-9a-f:]+)\]|([^:]+)):(\d{1,5})$/i', $listen, $m) !== 1 || (int) $m[3] > 65535) {
            return null;
        }
        $host = $m[1] !== '' ? $m[1] : ($m[2] === 'localhost' ? '127.0.0.1' : $m[2]);
        if ($host === '::1' || (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && str_starts_with($host, '127.'))) {
            return [$host, (int) $m[3]];
        }

        return null;
    }
}

// A warning on stdout is nobody's business; the operator reads stderr.
ini_set('display_errors', 'stderr');

$remote = ($argv[1] ?? '') === '--remote';
$args = array_slice($argv, $remote ? 2 : 1);
if (PHP_SAPI !== 'cli' || count($args) < 3) {
    fwrite(STDERR, "usage: php mcp-http.php [--remote] <address:port> <token file> <server command> [args...]\n"
        . "  without --remote: a loopback address, and clients send Authorization: Bearer <token>\n"
        . "  with --remote: an IP address a TLS proxy forwards to, the token is the path /mcp/<token>,\n"
        . "  and SEMITEXA_MCP_HTTP_HOSTS names the Host values allowed\n");
    exit(2);
}
if ($remote) {
    $listen = SemitexaMcpHttpBridge::ipAddress($args[0]);
    if ($listen === null) {
        fwrite(STDERR, "semitexa mcp http: {$args[0]} is not an IP address and port (10.0.0.5:8765, [fd00::5]:8765)\n");
        exit(2);
    }
    $remoteHosts = SemitexaMcpHttpBridge::remoteHosts((string) getenv('SEMITEXA_MCP_HTTP_HOSTS'));
    if ($remoteHosts === null) {
        exit(2);
    }
    if (SemitexaMcpHttpBridge::loopback($args[0]) === null) {
        fwrite(STDERR, "semitexa mcp http: {$args[0]} is not loopback: let only the TLS proxy reach this port (a firewall), "
            . "or anyone can hold its " . SemitexaMcpHttpBridge::MAX_CONNECTIONS . " connections without the token\n");
    }
} else {
    $listen = SemitexaMcpHttpBridge::loopback($args[0]);
    if ($listen === null) {
        fwrite(STDERR, "semitexa mcp http: {$args[0]} is not a loopback address (127.0.0.1:PORT, [::1]:PORT or localhost:PORT); this bridge serves this machine only (--remote serves a TLS proxy)\n");
        exit(2);
    }
    $remoteHosts = null;
}
$token = SemitexaMcpHttpBridge::token($args[1]);
if ($token === null) {
    exit(2);
}

exit((new SemitexaMcpHttpBridge(
    $listen[0],
    $listen[1],
    $token,
    array_slice($args, 2),
    max(1, (int) (getenv('SEMITEXA_MCP_HTTP_TIMEOUT') ?: 960)),
    $remoteHosts,
    (string) realpath('.'),
))->run());
