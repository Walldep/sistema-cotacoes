<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/estoque_service.php';

header('Content-Type: application/json; charset=utf-8');

$pdo = obterConexao();
$dbList = $pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);
$arquivo = (string) ($dbList[0]['file'] ?? '');

$seq = null;
try {
    $linha = $pdo->query("SELECT seq FROM sqlite_sequence WHERE name = 'cotacoes'")->fetch(PDO::FETCH_ASSOC);
    $seq = $linha !== false ? (int) $linha['seq'] : null;
} catch (Throwable $erro) {
    $seq = null;
}

$volumes = [];
if (is_dir('/data')) {
    foreach (scandir('/data') ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $caminho = '/data/' . $item;
        $volumes[] = [
            'nome' => $item,
            'arquivo' => is_file($caminho),
            'bytes' => is_file($caminho) ? (int) filesize($caminho) : null,
        ];
    }
}

echo json_encode([
    'ok' => true,
    'env' => [
        'DB_PATH' => getenv('DB_PATH') ?: null,
        'RAILWAY_VOLUME_MOUNT_PATH' => getenv('RAILWAY_VOLUME_MOUNT_PATH') ?: null,
        'RAILWAY_VOLUME_NAME' => getenv('RAILWAY_VOLUME_NAME') ?: null,
        'RAILWAY_DEPLOYMENT_ID' => getenv('RAILWAY_DEPLOYMENT_ID') ?: null,
        'RAILWAY_GIT_COMMIT_SHA' => getenv('RAILWAY_GIT_COMMIT_SHA') ?: null,
    ],
    'db_file' => $arquivo,
    'db_exists' => $arquivo !== '' && is_file($arquivo),
    'db_bytes' => $arquivo !== '' && is_file($arquivo) ? (int) filesize($arquivo) : null,
    'db_mtime' => $arquivo !== '' && is_file($arquivo) ? date('c', (int) filemtime($arquivo)) : null,
    'max_id' => (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM cotacoes')->fetchColumn(),
    'sqlite_sequence' => $seq,
    'cotacoes' => (int) $pdo->query('SELECT COUNT(*) FROM cotacoes')->fetchColumn(),
    'ultima_cotacao' => $pdo->query('SELECT codigo, criado_em FROM cotacoes ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: null,
    'data_dir' => is_dir('/data'),
    'data_itens' => $volumes,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
