<?php

declare(strict_types=1);

require_once __DIR__ . '/cotacoes_repository.php';
require_once __DIR__ . '/funilpro_service.php';

/**
 * Atualiza o status da cotação e, ao marcar como aprovado, dá baixa no estoque dos itens.
 * Retorna os itens baixados e eventuais alertas de itens que ficaram abaixo do estoque mínimo.
 */
function alterarStatusCotacaoComIntegracao(PDO $pdo, int $cotacaoId, string $novoStatus): array
{
    if (!statusValido($novoStatus)) {
        throw new InvalidArgumentException('Status informado é inválido.');
    }

    $cotacaoAtual = buscarCotacaoPorId($pdo, $cotacaoId);
    if ($cotacaoAtual === null) {
        throw new RuntimeException('Cotação não encontrada.');
    }

    $statusAnterior = (string) $cotacaoAtual['status'];
    if ($statusAnterior === $novoStatus) {
        return [
            'alterado' => false,
            'status_anterior' => $statusAnterior,
            'status_novo' => $novoStatus,
            'itens_baixados' => [],
            'alertas_estoque_baixo' => [],
            'webhook_enviado' => null,
        ];
    }

    $itensBaixados = [];
    $alertasEstoqueBaixo = [];

    $pdo->beginTransaction();

    try {
        atualizarStatusCotacao($pdo, $cotacaoId, $novoStatus);

        if ($novoStatus === 'aprovado') {
            $resultadoBaixa = darBaixaEstoquePorCotacao($pdo, $cotacaoId, (string) $cotacaoAtual['codigo']);
            $itensBaixados = $resultadoBaixa['itens_baixados'];
            $alertasEstoqueBaixo = $resultadoBaixa['alertas_estoque_baixo'];
        }

        $pdo->commit();
    } catch (Throwable $erro) {
        $pdo->rollBack();
        throw $erro;
    }

    $webhookResultado = null;
    try {
        $webhookResultado = notificarFunilProStatus($pdo, $cotacaoId, $statusAnterior, $novoStatus, $alertasEstoqueBaixo);
    } catch (Throwable $erroWebhook) {
        $webhookResultado = [
            'sucesso' => false,
            'status_http' => null,
            'resposta' => $erroWebhook->getMessage(),
        ];
    }

    return [
        'alterado' => true,
        'status_anterior' => $statusAnterior,
        'status_novo' => $novoStatus,
        'itens_baixados' => $itensBaixados,
        'alertas_estoque_baixo' => $alertasEstoqueBaixo,
        'webhook_enviado' => $webhookResultado,
    ];
}

/**
 * Dá baixa no estoque de todos os itens de uma cotação aprovada, evitando baixa duplicada.
 */
function darBaixaEstoquePorCotacao(PDO $pdo, int $cotacaoId, string $codigoCotacao): array
{
    $stmtJaBaixada = $pdo->prepare(
        "SELECT COUNT(*) FROM movimentacoes_estoque WHERE cotacao_id = :cotacao_id AND tipo = 'saida'"
    );
    $stmtJaBaixada->execute([':cotacao_id' => $cotacaoId]);
    if ((int) $stmtJaBaixada->fetchColumn() > 0) {
        return [
            'itens_baixados' => [],
            'alertas_estoque_baixo' => [],
        ];
    }

    $itens = buscarItensCotacao($pdo, $cotacaoId);
    if ($itens === []) {
        return [
            'itens_baixados' => [],
            'alertas_estoque_baixo' => [],
        ];
    }

    $stmtBuscaProduto = $pdo->prepare(
        'SELECT id, codigo_peca, descricao, estoque_atual, estoque_minimo
         FROM produtos
         WHERE codigo_peca = :codigo_peca
         LIMIT 1'
    );

    $stmtAtualizaEstoque = $pdo->prepare(
        'UPDATE produtos
         SET estoque_atual = :estoque_atual, atualizado_em = :atualizado_em
         WHERE id = :id'
    );

    $stmtMovimentacao = $pdo->prepare(
        "INSERT INTO movimentacoes_estoque (produto_id, cotacao_id, tipo, quantidade, observacao, criado_em)
         VALUES (:produto_id, :cotacao_id, 'saida', :quantidade, :observacao, :criado_em)"
    );

    $itensBaixados = [];
    $alertasEstoqueBaixo = [];
    $agora = date('Y-m-d H:i:s');

    foreach ($itens as $item) {
        $codigoPeca = trim((string) ($item['codigo_peca'] ?? ''));
        if ($codigoPeca === '') {
            continue;
        }

        $stmtBuscaProduto->execute([':codigo_peca' => $codigoPeca]);
        $produto = $stmtBuscaProduto->fetch();
        if ($produto === false) {
            continue;
        }

        $quantidadeSolicitada = (int) $item['quantidade'];
        $estoqueAnterior = (int) $produto['estoque_atual'];
        $estoqueMinimo = (int) $produto['estoque_minimo'];
        $novoEstoque = max(0, $estoqueAnterior - $quantidadeSolicitada);

        $stmtAtualizaEstoque->execute([
            ':estoque_atual' => $novoEstoque,
            ':atualizado_em' => $agora,
            ':id' => (int) $produto['id'],
        ]);

        $obs = 'Baixa automática ao aprovar cotação ' . $codigoCotacao;
        if ($estoqueAnterior < $quantidadeSolicitada) {
            $obs .= ' (saldo insuficiente: disponível ' . $estoqueAnterior . ', solicitado ' . $quantidadeSolicitada . ')';
        }

        $stmtMovimentacao->execute([
            ':produto_id' => (int) $produto['id'],
            ':cotacao_id' => $cotacaoId,
            ':quantidade' => $quantidadeSolicitada,
            ':observacao' => $obs,
            ':criado_em' => $agora,
        ]);

        $registroBaixa = [
            'produto_id' => (int) $produto['id'],
            'codigo_peca' => (string) $produto['codigo_peca'],
            'descricao' => (string) $produto['descricao'],
            'quantidade_baixada' => $quantidadeSolicitada,
            'estoque_anterior' => $estoqueAnterior,
            'estoque_atual' => $novoEstoque,
            'estoque_minimo' => $estoqueMinimo,
        ];

        $itensBaixados[] = $registroBaixa;

        if ($novoEstoque < $estoqueMinimo) {
            $alertasEstoqueBaixo[] = $registroBaixa;
        }
    }

    return [
        'itens_baixados' => $itensBaixados,
        'alertas_estoque_baixo' => $alertasEstoqueBaixo,
    ];
}

function listarProdutosEstoque(PDO $pdo, ?string $busca = null, bool $apenasAbaixoMinimo = false): array
{
    $condicoes = [];
    $parametros = [];

    $buscaLimpa = trim((string) $busca);
    if ($buscaLimpa !== '') {
        $condicoes[] = '(normalizar_texto(codigo_peca) LIKE :busca OR normalizar_texto(descricao) LIKE :busca)';
        $parametros[':busca'] = '%' . normalizarTexto($buscaLimpa) . '%';
    }

    if ($apenasAbaixoMinimo) {
        $condicoes[] = 'estoque_atual < estoque_minimo';
    }

    $whereSql = $condicoes !== [] ? 'WHERE ' . implode(' AND ', $condicoes) : '';

    $sql = "
        SELECT id, codigo_peca, descricao, preco_unitario, estoque_atual, estoque_minimo, atualizado_em
        FROM produtos
        {$whereSql}
        ORDER BY (estoque_atual < estoque_minimo) DESC, codigo_peca ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($parametros);

    return $stmt->fetchAll();
}

function listarAlertasEstoqueMinimo(PDO $pdo): array
{
    $stmt = $pdo->query(
        'SELECT id, codigo_peca, descricao, estoque_atual, estoque_minimo, atualizado_em
         FROM produtos
         WHERE estoque_atual < estoque_minimo
         ORDER BY (estoque_minimo - estoque_atual) DESC, codigo_peca ASC'
    );

    return $stmt->fetchAll();
}

function contarResumoEstoque(PDO $pdo): array
{
    $resumo = $pdo->query(
        'SELECT
            COUNT(*) AS total_produtos,
            COALESCE(SUM(estoque_atual), 0) AS total_unidades,
            COALESCE(SUM(CASE WHEN estoque_atual < estoque_minimo THEN 1 ELSE 0 END), 0) AS total_alertas
         FROM produtos'
    )->fetch();

    $totalSaidas = (int) $pdo->query(
        "SELECT COUNT(*) FROM movimentacoes_estoque WHERE tipo = 'saida' AND cotacao_id IS NOT NULL"
    )->fetchColumn();

    return [
        'total_produtos' => (int) ($resumo['total_produtos'] ?? 0),
        'total_unidades' => (int) ($resumo['total_unidades'] ?? 0),
        'total_alertas' => (int) ($resumo['total_alertas'] ?? 0),
        'total_baixas_cotacoes' => $totalSaidas,
    ];
}

function listarMovimentacoesRecentes(PDO $pdo, int $limite = 25): array
{
    $stmt = $pdo->prepare(
        'SELECT
            m.id,
            m.tipo,
            m.quantidade,
            m.observacao,
            m.criado_em,
            m.cotacao_id,
            c.codigo AS cotacao_codigo,
            p.codigo_peca,
            p.descricao AS produto_descricao
         FROM movimentacoes_estoque m
         INNER JOIN produtos p ON p.id = m.produto_id
         LEFT JOIN cotacoes c ON c.id = m.cotacao_id
         ORDER BY m.id DESC
         LIMIT :limite'
    );
    $stmt->bindValue(':limite', $limite, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll();
}

function registrarEntradaEstoque(PDO $pdo, int $produtoId, int $quantidade, string $observacao = ''): bool
{
    if ($produtoId <= 0 || $quantidade <= 0) {
        return false;
    }

    $agora = date('Y-m-d H:i:s');

    $pdo->beginTransaction();
    try {
        $stmtUpd = $pdo->prepare(
            'UPDATE produtos
             SET estoque_atual = estoque_atual + :quantidade, atualizado_em = :atualizado_em
             WHERE id = :id'
        );
        $stmtUpd->execute([
            ':quantidade' => $quantidade,
            ':atualizado_em' => $agora,
            ':id' => $produtoId,
        ]);

        if ($stmtUpd->rowCount() === 0) {
            $pdo->rollBack();
            return false;
        }

        $stmtMov = $pdo->prepare(
            "INSERT INTO movimentacoes_estoque (produto_id, cotacao_id, tipo, quantidade, observacao, criado_em)
             VALUES (:produto_id, NULL, 'entrada', :quantidade, :observacao, :criado_em)"
        );
        $stmtMov->execute([
            ':produto_id' => $produtoId,
            ':quantidade' => $quantidade,
            ':observacao' => trim($observacao) !== '' ? trim($observacao) : 'Reposição manual no painel de estoque',
            ':criado_em' => $agora,
        ]);

        $pdo->commit();
        return true;
    } catch (Throwable $erro) {
        $pdo->rollBack();
        throw $erro;
    }
}

/**
 * Cria uma cotação a partir de dados externos (API do FunilPro ou página pública de solicitação).
 * Lança InvalidArgumentException quando falta o nome do cliente.
 *
 * @param array<string, mixed> $dados
 * @return array<string, mixed>
 */
function criarCotacaoDeIntegracao(PDO $pdo, array $dados): array
{
    $clienteDados = is_array($dados['cliente'] ?? null) ? $dados['cliente'] : [];
    $veiculoDados = is_array($dados['veiculo'] ?? null) ? $dados['veiculo'] : [];

    $nomeCliente = trim((string) ($clienteDados['nome'] ?? $dados['nome'] ?? $dados['cliente_nome'] ?? ''));
    $telefoneCliente = trim((string) ($clienteDados['telefone'] ?? $dados['whatsapp'] ?? $dados['telefone'] ?? ''));
    $emailCliente = trim((string) ($clienteDados['email'] ?? $dados['email'] ?? ''));
    $cpfCnpj = trim((string) ($clienteDados['cpf_cnpj'] ?? $dados['cpf_cnpj'] ?? ''));

    if ($nomeCliente === '') {
        throw new InvalidArgumentException('Nome do cliente é obrigatório.');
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

    return [
        'cotacao_id' => $cotacaoId,
        'codigo' => $codigoCotacao,
        'status' => $statusInicial,
        'status_label' => labelStatus($statusInicial),
        'valor_total' => round($valorTotal, 2),
        'valor_total_formatado' => formatarMoeda($valorTotal),
        'alertas_estoque_baixo' => $resultadoStatus['alertas_estoque_baixo'] ?? [],
        'url' => obterUrlBasePublica() . '/cotacao.php?id=' . $cotacaoId,
    ];
}
