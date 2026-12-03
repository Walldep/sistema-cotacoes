<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/estoque_service.php';

$pdo = obterConexao();
$todosStatus = obterStatusCotacao();
$alertasMinimo = listarAlertasEstoqueMinimo($pdo);

$statusSelecionado = isset($_GET['status']) ? trim((string) $_GET['status']) : '';
if ($statusSelecionado !== '' && !statusValido($statusSelecionado)) {
    $statusSelecionado = '';
}

$buscaCliente = isset($_GET['busca']) ? trim((string) $_GET['busca']) : '';

$contagens = contarCotacoesPorStatus($pdo, $buscaCliente);
$cotacoes = listarCotacoes($pdo, $statusSelecionado, $buscaCliente);

function urlLista(string $status, string $busca): string
{
    $params = [];
    if ($status !== '') {
        $params['status'] = $status;
    }
    if ($busca !== '') {
        $params['busca'] = $busca;
    }

    return 'index.php' . ($params !== [] ? '?' . http_build_query($params) : '');
}

function urlDetalhe(int $id, string $status, string $busca): string
{
    $params = ['id' => $id];
    if ($status !== '') {
        $params['status'] = $status;
    }
    if ($busca !== '') {
        $params['busca'] = $busca;
    }

    return 'cotacao.php?' . http_build_query($params);
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Lista de Cotações</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
    <header class="topbar">
        <div class="topbar-inner">
            <div class="brand">
                <h1 class="brand-title">Sistema de Cotações</h1>
                <span class="brand-subtitle">Clientes, veículos e acompanhamento de pedidos</span>
            </div>
            <nav class="topbar-nav" aria-label="Alternar sistemas">
                <a href="index.php" class="nav-link active">Sistema 1: Cotações</a>
                <a href="estoque.php" class="nav-link">
                    Sistema 2: Estoque
                    <?php if ($alertasMinimo !== []): ?>
                        <span class="nav-alert-pill"><?= count($alertasMinimo) ?></span>
                    <?php endif; ?>
                </a>
                <a href="solicitar.php" class="nav-link">Solicitar orçamento</a>
            </nav>
        </div>
    </header>

    <main class="container">
        <?php if ($alertasMinimo !== []): ?>
            <section class="alert alert-warning" role="alert">
                <div class="alert-title">
                    Alerta de Estoque Mínimo: <?= count($alertasMinimo) ?> <?= count($alertasMinimo) === 1 ? 'item abaixo do estoque mínimo' : 'itens abaixo do estoque mínimo' ?>.
                    <a href="estoque.php?somente_alerta=1" style="margin-left: 8px; text-decoration: underline;">Ver no Sistema 2 (Estoque)</a>
                </div>
                <ul class="alert-list">
                    <?php foreach ($alertasMinimo as $alerta): ?>
                        <li>
                            <strong><?= e($alerta['codigo_peca']) ?></strong> — <?= e($alerta['descricao']) ?>:
                            atual <strong><?= (int) $alerta['estoque_atual'] ?></strong> (mínimo: <?= (int) $alerta['estoque_minimo'] ?>)
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <nav class="status-chips" aria-label="Filtro rápido por status">
            <a href="<?= e(urlLista('', $buscaCliente)) ?>"
               class="chip <?= $statusSelecionado === '' ? 'active' : '' ?>">
                <span>Todos</span>
                <span class="chip-count"><?= (int) $contagens['todos'] ?></span>
            </a>
            <?php foreach ($todosStatus as $chave => $info): ?>
                <a href="<?= e(urlLista($chave, $buscaCliente)) ?>"
                   class="chip <?= $statusSelecionado === $chave ? 'active' : '' ?>">
                    <span><?= e($info['label']) ?></span>
                    <span class="chip-count"><?= (int) ($contagens[$chave] ?? 0) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>

        <section class="card" aria-label="Filtros de busca">
            <form method="get" action="index.php" class="filter-form">
                <div class="field">
                    <label for="busca">Buscar por nome do cliente</label>
                    <input
                        type="search"
                        id="busca"
                        name="busca"
                        class="input"
                        placeholder="Ex.: João, Maria, Carlos..."
                        value="<?= e($buscaCliente) ?>"
                    >
                </div>

                <div class="field">
                    <label for="status">Filtrar por status</label>
                    <select id="status" name="status" class="select">
                        <option value="">Todos os status</option>
                        <?php foreach ($todosStatus as $chave => $info): ?>
                            <option value="<?= e($chave) ?>" <?= $statusSelecionado === $chave ? 'selected' : '' ?>>
                                <?= e($info['label']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-actions">
                    <button type="submit" class="btn btn-primary">Filtrar</button>
                    <?php if ($statusSelecionado !== '' || $buscaCliente !== ''): ?>
                        <a href="index.php" class="btn btn-secondary">Limpar</a>
                    <?php endif; ?>
                </div>
            </form>
        </section>

        <section class="card">
            <div class="table-header">
                <h2>Cotações</h2>
                <span class="results-meta">
                    <?= count($cotacoes) ?> <?= count($cotacoes) === 1 ? 'cotação encontrada' : 'cotações encontradas' ?>
                </span>
            </div>

            <?php if ($cotacoes === []): ?>
                <div class="empty-state">
                    <p>Nenhuma cotação encontrada para os filtros aplicados.</p>
                    <a href="index.php" class="btn btn-secondary">Mostrar todas as cotações</a>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Código</th>
                                <th>Cliente</th>
                                <th>Veículo</th>
                                <th>Itens</th>
                                <th>Status</th>
                                <th class="text-right">Valor Total</th>
                                <th>Criada em</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($cotacoes as $cotacao): ?>
                                <?php $detalheUrl = urlDetalhe((int) $cotacao['id'], $statusSelecionado, $buscaCliente); ?>
                                <tr class="clickable-row" data-href="<?= e($detalheUrl) ?>">
                                    <td>
                                        <a href="<?= e($detalheUrl) ?>" class="code-link">
                                            <?= e($cotacao['codigo']) ?>
                                        </a>
                                    </td>
                                    <td>
                                        <div><strong><?= e($cotacao['cliente_nome']) ?></strong></div>
                                        <?php if (!empty($cotacao['cliente_telefone'])): ?>
                                            <div class="text-muted"><?= e($cotacao['cliente_telefone']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div>
                                            <?= e($cotacao['veiculo_marca'] . ' ' . $cotacao['veiculo_modelo']) ?>
                                            <?php if (!empty($cotacao['veiculo_ano'])): ?>
                                                (<?= e((string) $cotacao['veiculo_ano']) ?>)
                                            <?php endif; ?>
                                        </div>
                                        <?php if (!empty($cotacao['veiculo_placa'])): ?>
                                            <div class="text-muted">Placa: <?= e($cotacao['veiculo_placa']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= (int) $cotacao['total_itens'] ?></td>
                                    <td>
                                        <span class="badge <?= e(classeStatus((string) $cotacao['status'])) ?>">
                                            <?= e(labelStatus((string) $cotacao['status'])) ?>
                                        </span>
                                    </td>
                                    <td class="text-right"><strong><?= e(formatarMoeda($cotacao['valor_total'])) ?></strong></td>
                                    <td class="text-muted"><?= e(formatarData($cotacao['criado_em'])) ?></td>
                                    <td class="text-right">
                                        <a href="<?= e($detalheUrl) ?>" class="btn btn-secondary">Abrir</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <script>
        document.querySelectorAll('tr.clickable-row').forEach(function (row) {
            row.addEventListener('click', function (event) {
                if (event.target.closest('a, button')) {
                    return;
                }
                const href = row.getAttribute('data-href');
                if (href) {
                    window.location.href = href;
                }
            });
        });

        const selectStatus = document.getElementById('status');
        if (selectStatus && selectStatus.form) {
            selectStatus.addEventListener('change', function () {
                selectStatus.form.submit();
            });
        }
    </script>
</body>
</html>
