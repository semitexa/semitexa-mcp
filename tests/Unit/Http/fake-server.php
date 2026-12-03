<?php

// A stand-in MCP server for McpHttpBridgeTest: logs every line it receives,
// answers a request with the method it was asked and its params, says nothing
// to `test/hang`, stops reading its stdin on `test/stall` (6 seconds, or params.seconds), and
// exits without answering on `test/die`.
$log = $argv[1];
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
    if ($method === 'test/hang') {
        continue;
    }
    if ($method === 'test/notify') {
        echo json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed']), "\n";
    }
    echo json_encode(['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => ['method' => $method, 'params' => $message['params'] ?? null]]), "\n";
    fflush(STDOUT);
}
