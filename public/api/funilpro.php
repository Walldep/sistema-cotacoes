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
        $clienteDados = is_array($dados['cliente'] ?? null) ? $dados['cliente'] : [];
        $veiculoDados = is_array($dados['veiculo'] ?? null) ? $dados['veiculo'] : [];

        $nomeCliente = trim((string) ($clienteDados['nome'] ?? $dados['nome'] ?? $dados['cliente_nome'] ?? ''));
        $telefoneCliente = trim((string) ($clienteDados['telefone'] ?? $dados['whatsapp'] ?? $dados['telefone'] ?? ''));
        $emailCliente = trim((string) ($clienteDados['email'] ?? $dados['email'] ?? ''));
        $cpfCnpj = trim((string) ($clienteDados['cpf_cnpj'] ?? $dados['cpf_cnpj'] ?? ''));

        if ($nomeCliente === '') {
            http_response_code(422);
            echo json_encode(['ok' => false, 'erro' => 'Nome do cliente é obrigatório.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $marca = trim((string) ($veiculoDados['marca'] ?? $dados['veiculo_marca'] ?? $dados['marca'] ?? 'Não informado'));
        $modelo = trim((string) ($veiculoDados['modelo'] ?? $dados['veiculo_modelo'] ?? $dados['modelo'] ?? 'Veículo do cliente'));
        $ano = (int) ($veiculoDados['ano'] ?? $dados['veiculo_ano'] ?? $dados['ano'] ?? 0);
        $placa = trim((string) ($veiculoDados['placa'] ?? $dados['veiculo_placa'] ?? $dados['placa'] ?? ''));
        $chassi = trim((string) ($veiculoDados['chassi'] ?? $dados['veiculo_chassi'] ?? ''));
        $observacoes = trim((string) ($dados['observacoes'] ?? 'Cotação recebida via FunilPro (WhatsApp / Página).'));

        $statusInicial = normalizarStatusExterno((string) ($dados['status'] ?? 'cotando'));
        if (!statusValido($statusInicial)) {
            $statusInicial = 'cotando';
        }

        $itensEntrada = $dados['itens'] ?? [];
        if (is_string($itensEntrada)) {
            $decodificado = json_decode($itensEntrada, true);
            $itensEntrada = is_array($decodificado) ? $decodificado : [];
        }
        if (!is_array($itensEntrada) || $itensEntrada === []) {
            $codigoPecaUnica = trim((string) ($dados['codigo_peca'] ?? ''));
            $descUnica = trim((string) ($dados['descricao'] ?? $dados['peca'] ?? 'Solicitação de orçamento via WhatsApp'));
            $itensEntrada = [[
                'codigo_peca' => $codigoPecaUnica,
                'descricao' => $descUnica,
                'quantidade' => max(1, (int) ($dados['quantidade'] ?? 1)),
                'valor_unitario' => (float) ($dados['valor_unitario'] ?? 0),
            ]];
        }

        $agora = date('Y-m-d H:i:s');
        $pdo->beginTransaction();

        try {
            $clienteId = 0;
            if ($telefoneCliente !== '') {
                $digitos = preg_replace('/\D+/', '', $telefoneCliente);
                if ($digitos !== '') {
                    $stmtCli = $pdo->prepare(
                        "SELECT id FROM clientes
                         WHERE REPLACE(REPLACE(REPLACE(REPLACE(telefone, '(', ''), ')', ''), '-', ''), ' ', '') = :tel
                         LIMIT 1"
                    );
                    $stmtCli->execute([':tel' => $digitos]);
                    $clienteId = (int) ($stmtCli->fetchColumn() ?: 0);
                }
            }

            if ($clienteId === 0) {
                $stmtInsCli = $pdo->prepare(
                    'INSERT INTO clientes (nome, telefone, email, cpf_cnpj, criado_em)
                     VALUES (:nome, :telefone, :email, :cpf_cnpj, :criado_em)'
                );
                $stmtInsCli->execute([
                    ':nome' => $nomeCliente,
                    ':telefone' => $telefoneCliente !== '' ? $telefoneCliente : null,
                    ':email' => $emailCliente !== '' ? $emailCliente : null,
                    ':cpf_cnpj' => $cpfCnpj !== '' ? $cpfCnpj : null,
                    ':criado_em' => $agora,
                ]);
                $clienteId = (int) $pdo->lastInsertId();
            }

            $stmtInsVei = $pdo->prepare(
                'INSERT INTO veiculos (cliente_id, placa, marca, modelo, ano, chassi, criado_em)
                 VALUES (:cliente_id, :placa, :marca, :modelo, :ano, :chassi, :criado_em)'
            );
            $stmtInsVei->execute([
                ':cliente_id' => $clienteId,
                ':placa' => $placa !== '' ? $placa : null,
                ':marca' => $marca !== '' ? $marca : 'Não informado',
                ':modelo' => $modelo !== '' ? $modelo : 'Veículo do cliente',
                ':ano' => $ano > 0 ? $ano : null,
                ':chassi' => $chassi !== '' ? $chassi : null,
                ':criado_em' => $agora,
            ]);
            $veiculoId = (int) $pdo->lastInsertId();

            $proximoSeq = ((int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM cotacoes')->fetchColumn()) + 1;
            $codigoCotacao = sprintf('COT-%s-%04d', date('Y'), $proximoSeq);

            $stmtProd = $pdo->prepare('SELECT descricao, preco_unitario FROM produtos WHERE codigo_peca = :codigo LIMIT 1');
            $itensPreparados = [];
            $valorTotal = 0.0;

            foreach ($itensEntrada as $item) {
                $codigoPeca = trim((string) ($item['codigo_peca'] ?? ''));
                $descricao = trim((string) ($item['descricao'] ?? ''));
                $quantidade = max(1, (int) ($item['quantidade'] ?? 1));
                $valorUnitario = (float) ($item['valor_unitario'] ?? 0);

                if ($codigoPeca !== '') {
                    $stmtProd->execute([':codigo' => $codigoPeca]);
                    $prod = $stmtProd->fetch();
                    if ($prod !== false) {
                        if ($descricao === '') {
                            $descricao = (string) $prod['descricao'];
                        }
                        if ($valorUnitario <= 0) {
                            $valorUnitario = (float) $prod['preco_unitario'];
                        }
                    }
                }

                if ($descricao === '') {
                    $descricao = 'Peça solicitada via FunilPro';
                }

                $subtotal = round($quantidade * max(0, $valorUnitario), 2);
                $valorTotal += $subtotal;

                $itensPreparados[] = [
                    'codigo_peca' => $codigoPeca !== '' ? $codigoPeca : null,
                    'descricao' => $descricao,
                    'quantidade' => $quantidade,
                    'valor_unitario' => round(max(0, $valorUnitario), 2),
                    'subtotal' => $subtotal,
                ];
            }

            $stmtInsCot = $pdo->prepare(
                "INSERT INTO cotacoes (codigo, cliente_id, veiculo_id, status, observacoes, valor_total, criado_em, atualizado_em)
                 VALUES (:codigo, :cliente_id, :veiculo_id, 'cotando', :observacoes, :valor_total, :criado_em, :atualizado_em)"
            );
            $stmtInsCot->execute([
                ':codigo' => $codigoCotacao,
                ':cliente_id' => $clienteId,
                ':veiculo_id' => $veiculoId,
                ':observacoes' => $observacoes,
                ':valor_total' => round($valorTotal, 2),
                ':criado_em' => $agora,
                ':atualizado_em' => $agora,
            ]);
            $cotacaoId = (int) $pdo->lastInsertId();

            $stmtInsItem = $pdo->prepare(
                'INSERT INTO itens_cotacao (cotacao_id, codigo_peca, descricao, quantidade, valor_unitario, subtotal)
                 VALUES (:cotacao_id, :codigo_peca, :descricao, :quantidade, :valor_unitario, :subtotal)'
            );
            foreach ($itensPreparados as $item) {
                $stmtInsItem->execute([
                    ':cotacao_id' => $cotacaoId,
                    ':codigo_peca' => $item['codigo_peca'],
                    ':descricao' => $item['descricao'],
                    ':quantidade' => $item['quantidade'],
                    ':valor_unitario' => $item['valor_unitario'],
                    ':subtotal' => $item['subtotal'],
                ]);
            }

            $pdo->commit();
        } catch (Throwable $erro) {
            $pdo->rollBack();
            throw $erro;
        }

        $resultadoStatus = null;
        if ($statusInicial !== 'cotando') {
            $resultadoStatus = alterarStatusCotacaoComIntegracao($pdo, $cotacaoId, $statusInicial);
        }

        registrarLogIntegracao(
            $pdo,
            'entrada_funilpro',
            'nova_cotacao',
            $codigoCotacao,
            $dados,
            201,
            'Cotação criada com sucesso'
        );

        http_response_code(201);
        echo json_encode([
            'ok' => true,
            'cotacao_id' => $cotacaoId,
            'codigo' => $codigoCotacao,
            'status' => $statusInicial,
            'status_label' => labelStatus($statusInicial),
            'valor_total' => round($valorTotal, 2),
            'alertas_estoque_baixo' => $resultadoStatus['alertas_estoque_baixo'] ?? [],
            'url' => obterUrlBasePublica() . '/cotacao.php?id=' . $cotacaoId,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(405);
    echo json_encode(['ok' => false, 'erro' => 'Método HTTP não suportado.'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $erro) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'erro' => $erro->getMessage()], JSON_UNESCAPED_UNICODE);
}
