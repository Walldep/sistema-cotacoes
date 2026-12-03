<?php

declare(strict_types=1);

require_once __DIR__ . '/../../src/estoque_service.php';

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-FunilPro-Token');

// A API sempre devolve JSON puro: avisos do PHP não podem quebrar o corpo da resposta.
ini_set('display_errors', '0');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$pdo = obterConexao();
$config = obterConfigFunilPro($pdo);

// Valida token apenas se um token de API tiver sido configurado no painel do Sistema 2
$tokenConfigurado = trim((string) ($config['api_token'] ?? ''));
if ($tokenConfigurado !== '') {
    $tokenRecebido = $_SERVER['HTTP_X_FUNILPRO_TOKEN']
        ?? ($_GET['token'] ?? '')
        ?: (preg_match('/Bearer\s+(\S+)/i', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $m) ? $m[1] : '');

    if (!hash_equals($tokenConfigurado, trim((string) $tokenRecebido))) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'erro' => 'Token de integração inválido.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $acao = trim((string) ($_GET['acao'] ?? 'cotacao'));

        if ($acao === 'alertas') {
            $alertas = listarAlertasEstoqueMinimo($pdo);
            echo json_encode([
                'ok' => true,
                'total_alertas' => count($alertas),
                'alertas' => $alertas,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($acao === 'estoque') {
            $codigoPeca = trim((string) ($_GET['codigo_peca'] ?? ''));
            $produtos = listarProdutosEstoque($pdo, $codigoPeca !== '' ? $codigoPeca : null, false);
            echo json_encode([
                'ok' => true,
                'produtos' => $produtos,
                'alertas_estoque_baixo' => listarAlertasEstoqueMinimo($pdo),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // Consulta de cotação por código ou telefone do WhatsApp
        $codigo = trim((string) ($_GET['codigo'] ?? ''));
        $telefone = trim((string) ($_GET['telefone'] ?? ''));

        if ($codigo !== '') {
            $stmt = $pdo->prepare('SELECT id FROM cotacoes WHERE codigo = :codigo LIMIT 1');
            $stmt->execute([':codigo' => $codigo]);
            $cotacaoId = $stmt->fetchColumn();
        } elseif ($telefone !== '') {
            $digitos = preg_replace('/\D+/', '', $telefone);
            $stmt = $pdo->prepare(
                "SELECT c.id
                 FROM cotacoes c
                 INNER JOIN clientes cl ON cl.id = c.cliente_id
                 WHERE REPLACE(REPLACE(REPLACE(REPLACE(cl.telefone, '(', ''), ')', ''), '-', ''), ' ', '') LIKE :tel
                 ORDER BY c.id DESC
                 LIMIT 1"
            );
            $stmt->execute([':tel' => '%' . $digitos . '%']);
            $cotacaoId = $stmt->fetchColumn();
        } else {
            $lista = listarCotacoes($pdo);
            echo json_encode([
                'ok' => true,
                'cotacoes' => $lista,
                'alertas_estoque_baixo' => listarAlertasEstoqueMinimo($pdo),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($cotacaoId === false) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'erro' => 'Cotação não encontrada.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $cotacao = buscarCotacaoPorId($pdo, (int) $cotacaoId);
        $itens = buscarItensCotacao($pdo, (int) $cotacaoId);

        echo json_encode([
            'ok' => true,
            'cotacao' => $cotacao,
            'status_label' => labelStatus((string) $cotacao['status']),
            'itens' => $itens,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $raw = file_get_contents('php://input');
        $json = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
        $dados = is_array($json) ? $json : $_POST;

        $acao = trim((string) ($dados['acao'] ?? ''));
        if ($acao === '') {
            $acao = isset($dados['status']) && (isset($dados['codigo']) || isset($dados['cotacao_id'])) && !isset($dados['itens'])
                ? 'atualizar_status'
                : 'nova_cotacao';
        }

        if ($acao === 'atualizar_status') {
            $cotacaoId = (int) ($dados['cotacao_id'] ?? 0);
            $codigo = trim((string) ($dados['codigo'] ?? ''));

            if ($cotacaoId <= 0 && $codigo !== '') {
                $stmt = $pdo->prepare('SELECT id FROM cotacoes WHERE codigo = :codigo LIMIT 1');
                $stmt->execute([':codigo' => $codigo]);
                $cotacaoId = (int) ($stmt->fetchColumn() ?: 0);
            }

            if ($cotacaoId <= 0) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'erro' => 'Cotação não informada ou não encontrada.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $novoStatus = normalizarStatusExterno((string) ($dados['status'] ?? ''));
            if (!statusValido($novoStatus)) {
                http_response_code(422);
                echo json_encode(['ok' => false, 'erro' => 'Status inválido.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $resultado = alterarStatusCotacaoComIntegracao($pdo, $cotacaoId, $novoStatus);
            $cotacaoAtualizada = buscarCotacaoPorId($pdo, $cotacaoId);

            registrarLogIntegracao(
                $pdo,
                'entrada_funilpro',
                'atualizar_status',
                $cotacaoAtualizada['codigo'] ?? null,
                $dados,
                200,
                'Status atualizado para ' . $novoStatus
            );

            echo json_encode([
                'ok' => true,
                'codigo' => $cotacaoAtualizada['codigo'] ?? null,
                'status' => $novoStatus,
                'status_label' => labelStatus($novoStatus),
                'itens_baixados' => $resultado['itens_baixados'],
                'alertas_estoque_baixo' => $resultado['alertas_estoque_baixo'],
                'url' => obterUrlBasePublica() . '/cotacao.php?id=' . $cotacaoId,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // Criação de cotação vinda da página ou fluxo WhatsApp do FunilPro
        $resultadoCriacao = criarCotacaoDeIntegracao($pdo, $dados);

        registrarLogIntegracao(
            $pdo,
            'entrada_funilpro',
            'nova_cotacao',
            $resultadoCriacao['codigo'],
            $dados,
            201,
            'Cotação criada com sucesso'
        );

        http_response_code(201);
        echo json_encode([
            'ok' => true,
            'cotacao_id' => $resultadoCriacao['cotacao_id'],
            'codigo' => $resultadoCriacao['codigo'],
            'status' => $resultadoCriacao['status'],
            'status_label' => $resultadoCriacao['status_label'],
            'valor_total' => $resultadoCriacao['valor_total'],
            'alertas_estoque_baixo' => $resultadoCriacao['alertas_estoque_baixo'],
            'url' => $resultadoCriacao['url'],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(405);
    echo json_encode(['ok' => false, 'erro' => 'Método HTTP não suportado.'], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $erro) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'erro' => $erro->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $erro) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'erro' => $erro->getMessage()], JSON_UNESCAPED_UNICODE);
}
