<?php

// A stand-in MCP server for McpHttpBridgeTest: logs every line it receives,
// answers a request with the method it was asked and its params, says nothing
// to `test/hang`, answers `test/slow` after params.seconds (1), stops reading its stdin on `test/stall` (6 seconds, or params.seconds), and
// exits without answering on `test/die`. A request whose params carry `reply`
// is answered with that reply (`result` or `error`), `__ROOT__` in it read as
// the directory of the log. tools/list also lists three tools.
$log = $argv[1];
$root = (string) realpath(dirname($log));
while (($line = fgets(STDIN)) !== false) {
    file_put_contents($log, $line, FILE_APPEND);
    $message = json_decode($line, true);
    if (!is_array($message) || !array_key_exists('id', $message)) {
        continue;
    }
    $method = $message['method'] ?? null;
    if ($method === 'test/die') {
        exit(0);
    }
    if ($method === 'test/stall') {
        sleep((int) ($message['params']['seconds'] ?? 6));
        continue;
    }
    if ($method === 'test/slow') {
        sleep((int) ($message['params']['seconds'] ?? 1));
    }
    if ($method === 'test/hang') {
        continue;
    }
    if ($method === 'test/notify') {
        echo json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed']), "\n";
    }
    if (isset($message['params']['reply'])) {
        $reply = json_decode(str_replace('__ROOT__', $root, (string) json_encode($message['params']['reply'], JSON_UNESCAPED_SLASHES)), true);
        echo json_encode(['jsonrpc' => '2.0', 'id' => $message['id']] + $reply, JSON_UNESCAPED_SLASHES), "\n";
        fflush(STDOUT);
        continue;
    }
    $result = ['method' => $method, 'params' => $message['params'] ?? null];
    if ($method === 'tools/list') {
        $result['tools'] = [['name' => 'semitexa_orient'], ['name' => 'semitexa_invoke'], ['name' => 'semitexa_verify']];
    }
    echo json_encode(['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => $result]), "\n";
    fflush(STDOUT);
}
