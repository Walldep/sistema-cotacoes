<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

/**
 * Lista cotações com filtro opcional por status e busca por nome do cliente.
 */
function listarCotacoes(PDO $pdo, ?string $status = null, ?string $buscaCliente = null): array
{
    $condicoes = [];
    $parametros = [];

    if ($status !== null && $status !== '' && statusValido($status)) {
        $condicoes[] = 'c.status = :status';
        $parametros[':status'] = $status;
    }

    $buscaLimpa = trim((string) $buscaCliente);
    if ($buscaLimpa !== '') {
        $condicoes[] = 'normalizar_texto(cl.nome) LIKE :busca';
        $parametros[':busca'] = '%' . normalizarTexto($buscaLimpa) . '%';
    }

    $whereSql = $condicoes !== [] ? 'WHERE ' . implode(' AND ', $condicoes) : '';

    $sql = "
        SELECT
            c.id,
            c.codigo,
            c.status,
            c.valor_total,
            c.criado_em,
            c.atualizado_em,
            cl.nome AS cliente_nome,
            cl.telefone AS cliente_telefone,
            v.marca AS veiculo_marca,
            v.modelo AS veiculo_modelo,
            v.ano AS veiculo_ano,
            v.placa AS veiculo_placa,
            (SELECT COUNT(*) FROM itens_cotacao ic WHERE ic.cotacao_id = c.id) AS total_itens
        FROM cotacoes c
        INNER JOIN clientes cl ON cl.id = c.cliente_id
        INNER JOIN veiculos v ON v.id = c.veiculo_id
        {$whereSql}
        ORDER BY c.criado_em DESC, c.id DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($parametros);

    return $stmt->fetchAll();
}

/**
 * Retorna a contagem de cotações agrupada por status (e total geral).
 */
function contarCotacoesPorStatus(PDO $pdo, ?string $buscaCliente = null): array
{
    $contagens = ['todos' => 0];
    foreach (array_keys(obterStatusCotacao()) as $chave) {
        $contagens[$chave] = 0;
    }

    $condicoes = [];
    $parametros = [];
    $buscaLimpa = trim((string) $buscaCliente);

    if ($buscaLimpa !== '') {
        $condicoes[] = 'normalizar_texto(cl.nome) LIKE :busca';
        $parametros[':busca'] = '%' . normalizarTexto($buscaLimpa) . '%';
    }

    $whereSql = $condicoes !== [] ? 'WHERE ' . implode(' AND ', $condicoes) : '';

    $sql = "
        SELECT c.status, COUNT(*) AS quantidade
        FROM cotacoes c
        INNER JOIN clientes cl ON cl.id = c.cliente_id
        {$whereSql}
        GROUP BY c.status
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($parametros);

    foreach ($stmt->fetchAll() as $linha) {
        $status = (string) $linha['status'];
        $qtd = (int) $linha['quantidade'];
        if (array_key_exists($status, $contagens)) {
            $contagens[$status] = $qtd;
            $contagens['todos'] += $qtd;
        }
    }

    return $contagens;
}

/**
 * Busca os dados completos de uma cotação (cliente e veículo inclusos).
 */
function buscarCotacaoPorId(PDO $pdo, int $id): ?array
{
    $sql = '
        SELECT
            c.*,
            cl.nome AS cliente_nome,
            cl.telefone AS cliente_telefone,
            cl.email AS cliente_email,
            cl.cpf_cnpj AS cliente_cpf_cnpj,
            v.marca AS veiculo_marca,
            v.modelo AS veiculo_modelo,
            v.ano AS veiculo_ano,
            v.placa AS veiculo_placa,
            v.chassi AS veiculo_chassi
        FROM cotacoes c
        INNER JOIN clientes cl ON cl.id = c.cliente_id
        INNER JOIN veiculos v ON v.id = c.veiculo_id
        WHERE c.id = :id
        LIMIT 1
    ';

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':id' => $id]);
    $cotacao = $stmt->fetch();

    return $cotacao !== false ? $cotacao : null;
}

/**
 * Lista todos os itens de uma cotação.
 */
function buscarItensCotacao(PDO $pdo, int $cotacaoId): array
{
    $stmt = $pdo->prepare(
        'SELECT id, cotacao_id, codigo_peca, descricao, quantidade, valor_unitario, subtotal
         FROM itens_cotacao
         WHERE cotacao_id = :cotacao_id
         ORDER BY id ASC'
    );
    $stmt->execute([':cotacao_id' => $cotacaoId]);

    return $stmt->fetchAll();
}

/**
 * Atualiza o status de uma cotação e registra a data de atualização.
 */
function atualizarStatusCotacao(PDO $pdo, int $id, string $novoStatus): bool
{
    if (!statusValido($novoStatus)) {
        return false;
    }

    $stmt = $pdo->prepare(
        'UPDATE cotacoes
         SET status = :status, atualizado_em = :atualizado_em
         WHERE id = :id'
    );

    $stmt->execute([
        ':status' => $novoStatus,
        ':atualizado_em' => date('Y-m-d H:i:s'),
        ':id' => $id,
    ]);

    return $stmt->rowCount() > 0;
}
