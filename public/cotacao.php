<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/estoque_service.php';

$pdo = obterConexao();
$todosStatus = obterStatusCotacao();

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if ($id === null || $id === false || $id <= 0) {
    header('Location: index.php');
    exit;
}

$filtroStatus = isset($_GET['status']) ? trim((string) $_GET['status']) : '';
if ($filtroStatus !== '' && !statusValido($filtroStatus)) {
    $filtroStatus = '';
}
$filtroBusca = isset($_GET['busca']) ? trim((string) $_GET['busca']) : '';

$queryRetorno = [];
if ($filtroStatus !== '') {
    $queryRetorno['status'] = $filtroStatus;
}
if ($filtroBusca !== '') {
    $queryRetorno['busca'] = $filtroBusca;
}

$urlLista = 'index.php' . ($queryRetorno !== [] ? '?' . http_build_query($queryRetorno) : '');
$urlAtual = 'cotacao.php?' . http_build_query(array_merge(['id' => $id], $queryRetorno));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    $novoStatus = trim((string) ($_POST['status'] ?? ''));

    if (!validarCsrf(is_string($token) ? $token : null)) {
        definirFlash('error', 'Sessão expirada. Tente alterar o status novamente.');
    } elseif (!statusValido($novoStatus)) {
        definirFlash('error', 'Status informado é inválido.');
    } else {
        $cotacaoAtual = buscarCotacaoPorId($pdo, $id);
        if ($cotacaoAtual === null) {
            header('Location: ' . $urlLista);
            exit;
        }

        if ($cotacaoAtual['status'] === $novoStatus) {
            definirFlash('success', 'A cotação já está com o status "' . labelStatus($novoStatus) . '".');
        } else {
            $resultado = alterarStatusCotacaoComIntegracao($pdo, $id, $novoStatus);
            $mensagem = 'Status alterado de "' . labelStatus((string) $cotacaoAtual['status']) . '" para "' . labelStatus($novoStatus) . '".';

            if ($resultado['itens_baixados'] !== []) {
                $mensagem .= ' Baixa automática realizada em ' . count($resultado['itens_baixados']) . ' item(ns) no estoque.';
            }

            definirFlash('success', $mensagem);

            if ($resultado['alertas_estoque_baixo'] !== []) {
                iniciarSessao();
                $_SESSION['flash_alertas_estoque'] = $resultado['alertas_estoque_baixo'];
            }
        }
    }

    header('Location: ' . $urlAtual);
    exit;
}

$cotacao = buscarCotacaoPorId($pdo, $id);
if ($cotacao === null) {
    http_response_code(404);
    $itens = [];
} else {
    $itens = buscarItensCotacao($pdo, $id);
}

$flash = consumirFlash();
iniciarSessao();
$flashAlertasEstoque = $_SESSION['flash_alertas_estoque'] ?? [];
unset($_SESSION['flash_alertas_estoque']);
$alertasGeraisEstoque = listarAlertasEstoqueMinimo($pdo);
$tokenCsrf = csrfToken();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $cotacao ? e($cotacao['codigo'] . ' — Detalhe da Cotação') : 'Cotação não encontrada' ?></title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
    <header class="topbar">
        <div class="topbar-inner">
            <div class="brand">
                <h1 class="brand-title">Sistema de Cotações</h1>
                <span class="brand-subtitle">Detalhe da cotação e itens</span>
            </div>
            <nav class="topbar-nav" aria-label="Alternar sistemas">
                <a href="index.php" class="nav-link active">Sistema 1: Cotações</a>
                <a href="estoque.php" class="nav-link">
                    Sistema 2: Estoque
                    <?php if ($alertasGeraisEstoque !== []): ?>
                        <span class="nav-alert-pill"><?= count($alertasGeraisEstoque) ?></span>
                    <?php endif; ?>
                </a>
            </nav>
        </div>
    </header>

    <main class="container">
        <div class="back-bar">
            <a href="<?= e($urlLista) ?>" class="btn btn-secondary">&larr; Voltar para a lista</a>
        </div>

        <?php if ($flash !== null): ?>
            <div class="alert alert-<?= $flash['tipo'] === 'error' ? 'error' : 'success' ?>" role="status">
                <?= e($flash['mensagem']) ?>
            </div>
        <?php endif; ?>

        <?php $alertasExibir = $flashAlertasEstoque !== [] ? $flashAlertasEstoque : $alertasGeraisEstoque; ?>
        <?php if ($alertasExibir !== []): ?>
            <section class="alert alert-warning" role="alert">
                <div class="alert-title">
                    Alerta de Estoque Mínimo: <?= count($alertasExibir) ?> <?= count($alertasExibir) === 1 ? 'item abaixo do mínimo' : 'itens abaixo do mínimo' ?>.
                    <a href="estoque.php?somente_alerta=1" style="margin-left: 8px; text-decoration: underline;">Abrir painel de Estoque (Sistema 2)</a>
                </div>
                <ul class="alert-list">
                    <?php foreach ($alertasExibir as $alerta): ?>
                        <li>
                            <strong><?= e($alerta['codigo_peca']) ?></strong> — <?= e($alerta['descricao']) ?>:
                            atual <strong><?= (int) $alerta['estoque_atual'] ?></strong> (mínimo: <?= (int) $alerta['estoque_minimo'] ?>)
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php if ($cotacao === null): ?>
            <section class="card">
                <div class="empty-state">
                    <p>Cotação não encontrada.</p>
                    <a href="<?= e($urlLista) ?>" class="btn btn-primary">Voltar para a lista</a>
                </div>
            </section>
        <?php else: ?>
            <?php
                $statusAtual = (string) $cotacao['status'];
                $infoStatusAtual = $todosStatus[$statusAtual] ?? null;
                $proximoStatus = $infoStatusAtual['proximo'] ?? null;
                $acaoRapida = $infoStatusAtual['acao_rapida'] ?? null;
            ?>

            <section class="card">
                <div class="detail-header">
                    <div>
                        <h2 class="detail-title">
                            <span><?= e($cotacao['codigo']) ?></span>
                            <span class="badge <?= e(classeStatus($statusAtual)) ?>">
                                <?= e(labelStatus($statusAtual)) ?>
                            </span>
                        </h2>
                        <div class="detail-dates">
                            Criada em <?= e(formatarData($cotacao['criado_em'])) ?>
                            &bull; Última atualização em <?= e(formatarData($cotacao['atualizado_em'])) ?>
                        </div>
                    </div>

                    <div class="detail-total-box">
                        <span class="detail-total-label">Valor total da cotação</span>
                        <span class="detail-total-value"><?= e(formatarMoeda($cotacao['valor_total'])) ?></span>
                    </div>
                </div>

                <?php if (!empty($cotacao['observacoes'])): ?>
                    <div class="obs-box">
                        <strong>Observações:</strong> <?= e($cotacao['observacoes']) ?>
                    </div>
                <?php endif; ?>
            </section>

            <section class="card" aria-label="Alterar status da cotação">
                <h3 class="card-title">Mudar Status</h3>
                <div class="status-panel">
                    <form method="post" action="<?= e($urlAtual) ?>" class="status-form">
                        <input type="hidden" name="csrf_token" value="<?= e($tokenCsrf) ?>">
                        <div class="field">
                            <label for="novo-status">Selecionar novo status</label>
                            <select id="novo-status" name="status" class="select">
                                <?php foreach ($todosStatus as $chave => $info): ?>
                                    <option value="<?= e($chave) ?>" <?= $statusAtual === $chave ? 'selected' : '' ?>>
                                        <?= e($info['label']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button type="submit" class="btn btn-primary">Mudar Status</button>
                    </form>

                    <div class="quick-actions">
                        <?php if ($proximoStatus !== null && $acaoRapida !== null): ?>
                            <form method="post" action="<?= e($urlAtual) ?>">
                                <input type="hidden" name="csrf_token" value="<?= e($tokenCsrf) ?>">
                                <input type="hidden" name="status" value="<?= e($proximoStatus) ?>">
                                <button type="submit" class="btn btn-secondary">
                                    <?= e($acaoRapida) ?>
                                </button>
                            </form>
                        <?php endif; ?>

                        <?php if ($statusAtual !== 'cancelado' && $statusAtual !== 'entregue'): ?>
                            <form method="post" action="<?= e($urlAtual) ?>">
                                <input type="hidden" name="csrf_token" value="<?= e($tokenCsrf) ?>">
                                <input type="hidden" name="status" value="cancelado">
                                <button type="submit" class="btn btn-danger">
                                    Cancelar cotação
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </section>

            <div class="info-grid">
                <section class="card">
                    <h3 class="card-title">Cliente</h3>
                    <dl class="dl-list">
                        <dt>Nome</dt>
                        <dd><strong><?= e($cotacao['cliente_nome']) ?></strong></dd>

                        <dt>Telefone</dt>
                        <dd><?= e($cotacao['cliente_telefone'] ?: '-') ?></dd>

                        <dt>E-mail</dt>
                        <dd><?= e($cotacao['cliente_email'] ?: '-') ?></dd>

                        <dt>CPF/CNPJ</dt>
                        <dd><?= e($cotacao['cliente_cpf_cnpj'] ?: '-') ?></dd>
                    </dl>
                </section>

                <section class="card">
                    <h3 class="card-title">Veículo do Cliente</h3>
                    <dl class="dl-list">
                        <dt>Marca / Modelo</dt>
                        <dd><strong><?= e($cotacao['veiculo_marca'] . ' ' . $cotacao['veiculo_modelo']) ?></strong></dd>

                        <dt>Ano</dt>
                        <dd><?= e($cotacao['veiculo_ano'] ? (string) $cotacao['veiculo_ano'] : '-') ?></dd>

                        <dt>Placa</dt>
                        <dd><?= e($cotacao['veiculo_placa'] ?: '-') ?></dd>

                        <dt>Chassi</dt>
                        <dd><?= e($cotacao['veiculo_chassi'] ?: '-') ?></dd>
                    </dl>
                </section>
            </div>

            <section class="card">
                <div class="table-header">
                    <h2>Itens da Cotação</h2>
                    <span class="results-meta"><?= count($itens) ?> <?= count($itens) === 1 ? 'item' : 'itens' ?></span>
                </div>

                <?php if ($itens === []): ?>
                    <div class="empty-state">
                        <p>Esta cotação ainda não possui itens cadastrados.</p>
                    </div>
                <?php else: ?>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Código da Peça</th>
                                    <th>Descrição</th>
                                    <th class="text-right">Qtd.</th>
                                    <th class="text-right">Valor Unitário</th>
                                    <th class="text-right">Subtotal</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($itens as $item): ?>
                                    <tr>
                                        <td><?= e($item['codigo_peca'] ?: '-') ?></td>
                                        <td><?= e($item['descricao']) ?></td>
                                        <td class="text-right"><?= (int) $item['quantidade'] ?></td>
                                        <td class="text-right"><?= e(formatarMoeda($item['valor_unitario'])) ?></td>
                                        <td class="text-right"><strong><?= e(formatarMoeda($item['subtotal'])) ?></strong></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td colspan="4" class="text-right">Total</td>
                                    <td class="text-right"><?= e(formatarMoeda($cotacao['valor_total'])) ?></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </main>
</body>
</html>
