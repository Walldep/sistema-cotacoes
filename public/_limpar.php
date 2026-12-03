<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/estoque_service.php';

header('Content-Type: application/json; charset=utf-8');

$pdo = obterConexao();
$stmt = $pdo->query("SELECT id, cliente_id, veiculo_id, codigo FROM cotacoes WHERE cliente_id IN (SELECT id FROM clientes WHERE nome = 'Teste CORS')");
$cotacoes = $stmt->fetchAll(PDO::FETCH_ASSOC);

$removidas = [];
foreach ($cotacoes as $cotacao) {
    $pdo->prepare('DELETE FROM itens_cotacao WHERE cotacao_id = :id')->execute([':id' => $cotacao['id']]);
    $pdo->prepare('DELETE FROM movimentacoes_estoque WHERE cotacao_id = :id')->execute([':id' => $cotacao['id']]);
    $pdo->prepare('DELETE FROM cotacoes WHERE id = :id')->execute([':id' => $cotacao['id']]);
    $pdo->prepare('DELETE FROM veiculos WHERE id = :id')->execute([':id' => $cotacao['veiculo_id']]);
    $pdo->prepare('DELETE FROM integracao_logs WHERE codigo_cotacao = :c')->execute([':c' => $cotacao['codigo']]);
    $removidas[] = $cotacao['codigo'];
}
$pdo->prepare("DELETE FROM clientes WHERE nome = 'Teste CORS'")->execute();

echo json_encode([
    'ok' => true,
    'removidas' => $removidas,
    'cotacoes_restantes' => (int) $pdo->query('SELECT COUNT(*) FROM cotacoes')->fetchColumn(),
], JSON_UNESCAPED_UNICODE);
