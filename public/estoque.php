<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/estoque_service.php';

$pdo = obterConexao();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    $acaoForm = trim((string) ($_POST['acao'] ?? ''));

    if (!validarCsrf(is_string($token) ? $token : null)) {
        definirFlash('error', 'Sessão expirada. Tente novamente.');
    } elseif ($acaoForm === 'entrada_estoque') {
        $produtoId = (int) ($_POST['produto_id'] ?? 0);
        $quantidade = (int) ($_POST['quantidade'] ?? 0);
        $observacao = trim((string) ($_POST['observacao'] ?? ''));

        if ($produtoId <= 0 || $quantidade <= 0) {
            definirFlash('error', 'Informe uma quantidade válida maior que zero para reposição.');
        } elseif (registrarEntradaEstoque($pdo, $produtoId, $quantidade, $observacao)) {
            definirFlash('success', 'Entrada de +' . $quantidade . ' unidade(s) registrada no estoque.');
        } else {
            definirFlash('error', 'Produto não encontrado para reposição.');
        }
    } elseif ($acaoForm === 'salvar_funilpro') {
        $webhookUrl = trim((string) ($_POST['webhook_url'] ?? ''));
        $apiToken = trim((string) ($_POST['api_token'] ?? ''));
        $whatsappLoja = preg_replace('/\D+/', '', (string) ($_POST['whatsapp_loja'] ?? '')) ?? '';

        if ($webhookUrl !== '' && !filter_var($webhookUrl, FILTER_VALIDATE_URL)) {
            definirFlash('error', 'Informe uma URL de webhook válida (ex.: https://...).');
        } elseif ($whatsappLoja !== '' && (strlen($whatsappLoja) < 10 || strlen($whatsappLoja) > 13)) {
            definirFlash('error', 'Informe o WhatsApp da loja com DDD (ex.: 11991234567).');
        } else {
            salvarConfigFunilPro($pdo, $webhookUrl, $apiToken, $whatsappLoja);
            definirFlash('success', 'Configuração de sincronização com o FunilPro salva.');
        }
    }

    $queryRetorno = [];
    if (!empty($_GET['busca'])) {
        $queryRetorno['busca'] = (string) $_GET['busca'];
    }
    if (!empty($_GET['somente_alerta'])) {
        $queryRetorno['somente_alerta'] = '1';
    }

    header('Location: estoque.php' . ($queryRetorno !== [] ? '?' . http_build_query($queryRetorno) : ''));
    exit;
}

$busca = isset($_GET['busca']) ? trim((string) $_GET['busca']) : '';
$somenteAlerta = isset($_GET['somente_alerta']) && $_GET['somente_alerta'] === '1';

$resumo = contarResumoEstoque($pdo);
$alertasMinimo = listarAlertasEstoqueMinimo($pdo);
$produtos = listarProdutosEstoque($pdo, $busca, $somenteAlerta);
$movimentacoes = listarMovimentacoesRecentes($pdo, 20);
$configFunilPro = obterConfigFunilPro($pdo);
$logsIntegracao = listarLogsIntegracao($pdo, 12);

// Usa APP_URL quando definida e respeita o proxy HTTPS do Railway.
$endpointFunilPro = obterUrlBasePublica() . '/api/funilpro.php';
$urlSolicitacao = obterUrlBasePublica() . '/solicitar.php';

$flash = consumirFlash();
$tokenCsrf = csrfToken();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sistema 2 — Estoque e Integração</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
    <header class="topbar">
        <div class="topbar-inner">
            <div class="brand">
                <h1 class="brand-title">Sistema 2 — Controle de Estoque</h1>
                <span class="brand-subtitle">Integrado às cotações aprovadas (Sistema 1) e ao fluxo FunilPro</span>
            </div>
            <nav class="topbar-nav" aria-label="Alternar sistemas">
                <a href="index.php" class="nav-link">Sistema 1: Cotações</a>
                <a href="estoque.php" class="nav-link active">
                    Sistema 2: Estoque
                    <?php if ($resumo['total_alertas'] > 0): ?>
                        <span class="nav-alert-pill"><?= (int) $resumo['total_alertas'] ?></span>
                    <?php endif; ?>
                </a>
            </nav>
        </div>
    </header>

    <main class="container">
        <?php if ($flash !== null): ?>
            <div class="alert alert-<?= $flash['tipo'] === 'error' ? 'error' : 'success' ?>" role="status">
                <?= e($flash['mensagem']) ?>
            </div>
        <?php endif; ?>

        <?php if ($alertasMinimo !== []): ?>
            <section class="alert alert-warning" role="alert">
                <div class="alert-title">
                    Alerta de Estoque Mínimo (<?= count($alertasMinimo) ?> <?= count($alertasMinimo) === 1 ? 'item abaixo do mínimo' : 'itens abaixo do mínimo' ?>)
                </div>
                <ul class="alert-list">
                    <?php foreach ($alertasMinimo as $alerta): ?>
                        <li>
                            <strong><?= e($alerta['codigo_peca']) ?></strong> — <?= e($alerta['descricao']) ?>:
                            estoque atual <strong><?= (int) $alerta['estoque_atual'] ?></strong>
                            (mínimo: <?= (int) $alerta['estoque_minimo'] ?>)
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <section class="kpi-grid" aria-label="Indicadores de estoque">
            <div class="kpi-card">
                <span class="kpi-label">Peças Cadastradas</span>
                <strong class="kpi-value"><?= (int) $resumo['total_produtos'] ?></strong>
            </div>
            <div class="kpi-card">
                <span class="kpi-label">Unidades em Estoque</span>
                <strong class="kpi-value"><?= (int) $resumo['total_unidades'] ?></strong>
            </div>
            <div class="kpi-card <?= $resumo['total_alertas'] > 0 ? 'kpi-card-alert' : '' ?>">
                <span class="kpi-label">Abaixo do Mínimo</span>
                <strong class="kpi-value"><?= (int) $resumo['total_alertas'] ?></strong>
            </div>
            <div class="kpi-card">
                <span class="kpi-label">Baixas por Cotações Aprovadas</span>
                <strong class="kpi-value"><?= (int) $resumo['total_baixas_cotacoes'] ?></strong>
            </div>
        </section>

        <section class="card" aria-label="Filtro de estoque">
            <form method="get" action="estoque.php" class="filter-form">
                <div class="field">
                    <label for="busca">Buscar peça por código ou descrição</label>
                    <input
                        type="search"
                        id="busca"
                        name="busca"
                        class="input"
                        placeholder="Ex.: DF-2088, óleo, pastilha..."
                        value="<?= e($busca) ?>"
                    >
                </div>

                <div class="field">
                    <label for="somente_alerta">Filtrar nível</label>
                    <select id="somente_alerta" name="somente_alerta" class="select">
                        <option value="" <?= !$somenteAlerta ? 'selected' : '' ?>>Todos os itens</option>
                        <option value="1" <?= $somenteAlerta ? 'selected' : '' ?>>Somente abaixo do mínimo</option>
                    </select>
                </div>

                <div class="filter-actions">
                    <button type="submit" class="btn btn-primary">Filtrar</button>
                    <?php if ($busca !== '' || $somenteAlerta): ?>
                        <a href="estoque.php" class="btn btn-secondary">Limpar</a>
                    <?php endif; ?>
                </div>
            </form>
        </section>

        <section class="card">
            <div class="table-header">
                <h2>Saldo de Peças em Estoque</h2>
                <span class="results-meta"><?= count($produtos) ?> <?= count($produtos) === 1 ? 'item' : 'itens' ?></span>
            </div>

            <?php if ($produtos === []): ?>
                <div class="empty-state">
                    <p>Nenhum produto encontrado para o filtro aplicado.</p>
                    <a href="estoque.php" class="btn btn-secondary">Ver todo o estoque</a>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Código</th>
                                <th>Descrição</th>
                                <th class="text-right">Preço Unit.</th>
                                <th class="text-right">Estoque Atual</th>
                                <th class="text-right">Mínimo</th>
                                <th>Situação</th>
                                <th>Repor Estoque</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($produtos as $produto): ?>
                                <?php $abaixoMinimo = (int) $produto['estoque_atual'] < (int) $produto['estoque_minimo']; ?>
                                <tr>
                                    <td><strong><?= e($produto['codigo_peca']) ?></strong></td>
                                    <td><?= e($produto['descricao']) ?></td>
                                    <td class="text-right"><?= e(formatarMoeda($produto['preco_unitario'])) ?></td>
                                    <td class="text-right"><strong><?= (int) $produto['estoque_atual'] ?></strong></td>
                                    <td class="text-right"><?= (int) $produto['estoque_minimo'] ?></td>
                                    <td>
                                        <?php if ($abaixoMinimo): ?>
                                            <span class="badge status-cancelado">Abaixo do mínimo</span>
                                        <?php else: ?>
                                            <span class="badge status-aprovado">Normal</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <form method="post" action="estoque.php<?= $busca !== '' || $somenteAlerta ? '?' . http_build_query(array_filter(['busca' => $busca, 'somente_alerta' => $somenteAlerta ? '1' : ''])) : '' ?>" class="inline-restock-form">
                                            <input type="hidden" name="csrf_token" value="<?= e($tokenCsrf) ?>">
                                            <input type="hidden" name="acao" value="entrada_estoque">
                                            <input type="hidden" name="produto_id" value="<?= (int) $produto['id'] ?>">
                                            <input type="number" name="quantidade" min="1" value="5" class="input input-qty" aria-label="Quantidade de entrada">
                                            <button type="submit" class="btn btn-secondary btn-sm">+ Entrada</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="card">
            <div class="table-header">
                <h2>Movimentações Recentes (Baixas Automáticas &amp; Entradas)</h2>
                <span class="results-meta"><?= count($movimentacoes) ?> registros</span>
            </div>

            <?php if ($movimentacoes === []): ?>
                <div class="empty-state">
                    <p>Nenhuma movimentação registrada ainda. Aprove uma cotação no Sistema 1 para gerar baixa automática.</p>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Data</th>
                                <th>Tipo</th>
                                <th>Peça</th>
                                <th class="text-right">Qtd.</th>
                                <th>Cotação (Sistema 1)</th>
                                <th>Observação</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($movimentacoes as $mov): ?>
                                <tr>
                                    <td class="text-muted"><?= e(formatarData($mov['criado_em'])) ?></td>
                                    <td>
                                        <span class="badge <?= $mov['tipo'] === 'saida' ? 'status-cotando' : 'status-aprovado' ?>">
                                            <?= $mov['tipo'] === 'saida' ? 'Saída' : 'Entrada' ?>
                                        </span>
                                    </td>
                                    <td>
                                        <strong><?= e($mov['codigo_peca']) ?></strong>
                                        <div class="text-muted"><?= e($mov['produto_descricao']) ?></div>
                                    </td>
                                    <td class="text-right">
                                        <?= $mov['tipo'] === 'saida' ? '-' : '+' ?><?= (int) $mov['quantidade'] ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($mov['cotacao_id']) && !empty($mov['cotacao_codigo'])): ?>
                                            <a href="cotacao.php?id=<?= (int) $mov['cotacao_id'] ?>" class="code-link">
                                                <?= e($mov['cotacao_codigo']) ?>
                                            </a>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-muted"><?= e($mov['observacao'] ?: '-') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="card" aria-label="Sincronização com FunilPro">
            <h2 class="card-title">Sincronização FunilPro (WhatsApp &amp; Página)</h2>
            <p class="text-muted" style="margin-top: 0;">
                Use o endpoint abaixo no fluxo do FunilPro para criar/consultar cotações ou aprovar pelo WhatsApp (disparando a baixa automática no estoque).
                Configure também um webhook de saída caso queira notificar o FunilPro sempre que uma cotação mudar de status.
            </p>

            <div class="obs-box" style="margin-bottom: 16px;">
                <strong>Endpoint de Integração (GET / POST JSON):</strong><br>
                <code><?= e($endpointFunilPro) ?></code>
            </div>

            <div class="obs-box" style="margin-bottom: 16px;">
                <strong>Página pública de solicitação (para link/botão no FunilPro):</strong><br>
                <code><?= e($urlSolicitacao) ?></code><br>
                <span class="text-muted">Aceita pré-preenchimento: <code>solicitar.php?nome=...&amp;whatsapp=...&amp;peca=...&amp;quantidade=1</code></span>
            </div>

            <form method="post" action="estoque.php" class="filter-form">
                <input type="hidden" name="csrf_token" value="<?= e($tokenCsrf) ?>">
                <input type="hidden" name="acao" value="salvar_funilpro">

                <div class="field">
                    <label for="webhook_url">Webhook de saída do FunilPro (opcional)</label>
                    <input
                        type="url"
                        id="webhook_url"
                        name="webhook_url"
                        class="input"
                        placeholder="https://seu-fluxo-funilpro.com/webhook"
                        value="<?= e($configFunilPro['webhook_url']) ?>"
                    >
                </div>

                <div class="field">
                    <label for="api_token">Token secreto X-FunilPro-Token (opcional)</label>
                    <input
                        type="text"
                        id="api_token"
                        name="api_token"
                        class="input"
                        placeholder="Deixe vazio para acesso aberto"
                        value="<?= e($configFunilPro['api_token']) ?>"
                    >
                </div>

                <div class="field">
                    <label for="whatsapp_loja">WhatsApp da loja (usado na página pública, opcional)</label>
                    <input
                        type="tel"
                        id="whatsapp_loja"
                        name="whatsapp_loja"
                        class="input"
                        placeholder="11991234567"
                        maxlength="20"
                        value="<?= e($configFunilPro['whatsapp_loja']) ?>"
                    >
                    <span class="text-muted" style="font-size: 0.85rem;">
                        Se preenchido, o botão “Avisar a loja no WhatsApp” já abre a conversa com esse número.
                    </span>
                </div>

                <div class="filter-actions">
                    <button type="submit" class="btn btn-primary">Salvar Integração</button>
                </div>
            </form>

            <?php if ($logsIntegracao !== []): ?>
                <div class="table-wrap" style="margin-top: 18px;">
                    <table>
                        <thead>
                            <tr>
                                <th>Data</th>
                                <th>Origem</th>
                                <th>Evento</th>
                                <th>Cotação</th>
                                <th>HTTP</th>
                                <th>Retorno</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($logsIntegracao as $log): ?>
                                <tr>
                                    <td class="text-muted"><?= e(formatarData($log['criado_em'])) ?></td>
                                    <td><?= e($log['origem']) ?></td>
                                    <td><?= e($log['evento']) ?></td>
                                    <td><?= e($log['codigo_cotacao'] ?: '-') ?></td>
                                    <td><?= $log['status_http'] !== null ? (int) $log['status_http'] : '-' ?></td>
                                    <td class="text-muted"><?= e($log['resposta'] ?: '-') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>
