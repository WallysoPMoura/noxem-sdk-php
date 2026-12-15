<?php
// Servidor de teste no papel da API de ingestão: `php -S 127.0.0.1:<porta> ingest-router.php`.
// Guarda cada lote em NOXEM_TEST_DIR. A resposta pode ser forçada com o arquivo `reply.json`
// ({"status": 429, "headers": {"Retry-After": "120"}, "sleep": 3}).
$dir = getenv('NOXEM_TEST_DIR') ?: sys_get_temp_dir();
$reply = is_file("$dir/reply.json") ? json_decode((string) file_get_contents("$dir/reply.json"), true) : null;
$body = (string) file_get_contents('php://input');
if (($_SERVER['HTTP_CONTENT_ENCODING'] ?? '') === 'gzip') {
    $body = (string) gzdecode($body);
}
$headers = [];
foreach ($_SERVER as $k => $v) {
    if (str_starts_with($k, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
    }
}
file_put_contents(sprintf('%s/batch-%s.json', $dir, str_replace('.', '', (string) microtime(true)) . random_int(0, 999)), json_encode(['uri' => $_SERVER['REQUEST_URI'], 'headers' => $headers, 'body' => json_decode($body, true)]));
if (isset($reply['sleep'])) {
    sleep((int) $reply['sleep']);
}
http_response_code((int) ($reply['status'] ?? 200));
foreach ($reply['headers'] ?? [] as $name => $value) {
    header("$name: $value");
}
header('Content-Type: application/json');
echo '{"accepted":[],"rejected":[]}';
