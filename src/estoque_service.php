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
