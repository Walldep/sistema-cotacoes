<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/estoque_service.php';

$pdo = obterConexao();

$campos = [
    'nome' => '',
    'whatsapp' => '',
    'email' => '',
    'placa' => '',
    'marca' => '',
    'modelo' => '',
    'ano' => '',
    'codigo_peca' => '',
    'descricao' => '',
    'quantidade' => '1',
    'observacoes' => '',
];

// Permite pré-preencher o formulário a partir de um link (ex.: enviado pelo fluxo do WhatsApp).
$prefill = [
    'nome' => 'nome',
    'whatsapp' => 'whatsapp',
    'telefone' => 'whatsapp',
    'email' => 'email',
    'placa' => 'placa',
    'marca' => 'marca',
    'modelo' => 'modelo',
    'ano' => 'ano',
    'peca' => 'codigo_peca',
    'codigo_peca' => 'codigo_peca',
    'descricao' => 'descricao',
    'quantidade' => 'quantidade',
    'observacoes' => 'observacoes',
];
foreach ($prefill as $parametro => $campo) {
    if (isset($_GET[$parametro]) && is_string($_GET[$parametro])) {
        $campos[$campo] = trim($_GET[$parametro]);
    }
}

$erro = null;
$sucesso = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (array_keys($campos) as $campo) {
        $campos[$campo] = trim((string) ($_POST[$campo] ?? ''));
    }

    $token = $_POST['csrf_token'] ?? null;

    if (!validarCsrf(is_string($token) ? $token : null)) {
        $erro = 'Sessão expirada. Revise os dados e envie novamente.';
    } elseif ($campos['nome'] === '') {
        $erro = 'Informe seu nome para registrar a solicitação.';
    } elseif ($campos['whatsapp'] === '') {
        $erro = 'Informe um WhatsApp para contato.';
    } else {
        $dados = [
            'cliente' => [
                'nome' => $campos['nome'],
                'telefone' => $campos['whatsapp'],
                'email' => $campos['email'],
            ],
            'veiculo' => [
                'placa' => $campos['placa'],
                'marca' => $campos['marca'] !== '' ? $campos['marca'] : 'Não informado',
                'modelo' => $campos['modelo'] !== '' ? $campos['modelo'] : 'Veículo do cliente',
                'ano' => (int) $campos['ano'],
            ],
            'observacoes' => $campos['observacoes'] !== ''
                ? $campos['observacoes']
                : 'Solicitação feita pela página pública de orçamento.',
        ];

        if ($campos['codigo_peca'] !== '' || $campos['descricao'] !== '') {
            $dados['itens'] = [[
                'codigo_peca' => $campos['codigo_peca'],
                'descricao' => $campos['descricao'],
                'quantidade' => max(1, (int) ($campos['quantidade'] !== '' ? $campos['quantidade'] : 1)),
            ]];
        }

        try {
            $sucesso = criarCotacaoDeIntegracao($pdo, $dados);
        } catch (InvalidArgumentException $excecao) {
            $erro = $excecao->getMessage();
        } catch (Throwable $excecao) {
            error_log('Falha ao criar cotação pela página pública: ' . $excecao->getMessage());
            $erro = 'Não foi possível registrar a solicitação agora. Tente novamente em instantes.';
        }
    }
}

$tokenCsrf = csrfToken();

$linkWhatsApp = null;
$whatsappLoja = null;
if ($sucesso !== null) {
    $configLoja = obterConfigFunilPro($pdo);
    $numeroLoja = preg_replace('/\D+/', '', $configLoja['whatsapp_loja']) ?? '';
    if (strlen($numeroLoja) >= 10 && strlen($numeroLoja) <= 11) {
        // Números brasileiros precisam do DDI 55 para o link wa.me.
        $numeroLoja = '55' . $numeroLoja;
    }

    $mensagemWhats = 'Olá! Registrei a solicitação ' . $sucesso['codigo']
        . ' no valor de ' . $sucesso['valor_total_formatado']
        . '. Acompanhe aqui: ' . $sucesso['url'];
    $linkWhatsApp = 'https://wa.me/' . ($numeroLoja !== '' ? $numeroLoja : '') . '?text=' . rawurlencode($mensagemWhats);
    $whatsappLoja = $numeroLoja !== '';
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Solicitar orçamento</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        .solicitar-card { max-width: 720px; margin: 0 auto; }
        .solicitar-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
        .solicitar-grid .field-full { grid-column: 1 / -1; }
        .solicitar-hint { margin: 0 0 18px; }
        .solicitar-actions { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 8px; }
        .solicitar-sucesso-codigo { font-size: 1.4rem; font-weight: 700; letter-spacing: 0.02em; margin: 4px 0 8px; }
        @media (max-width: 620px) {
            .solicitar-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
    <header class="topbar">
        <div class="topbar-inner">
            <div class="brand">
                <h1 class="brand-title">Solicitar orçamento</h1>
                <span class="brand-subtitle">Peças e serviços para o seu veículo</span>
            </div>
        </div>
    </header>

    <main class="container">
        <section class="card solicitar-card">
            <?php if ($sucesso !== null): ?>
                <h2 class="card-title">Solicitação registrada!</h2>
                <p class="text-muted" style="margin-top: 0;">
                    Guarde o código abaixo. Nossa equipe dará andamento no orçamento.
                </p>

                <div class="solicitar-sucesso-codigo"><?= e($sucesso['codigo']) ?></div>
                <p class="text-muted">
                    Status inicial: <strong><?= e($sucesso['status_label']) ?></strong><br>
                    Valor estimado: <strong><?= e($sucesso['valor_total_formatado']) ?></strong>
                </p>

                <div class="solicitar-actions">
                    <a class="btn btn-primary" href="<?= e($sucesso['url']) ?>">Acompanhar cotação</a>
                    <a class="btn btn-secondary" href="<?= e($linkWhatsApp) ?>" target="_blank" rel="noopener"><?= $whatsappLoja ? 'Avisar a loja no WhatsApp' : 'Enviar no WhatsApp' ?></a>
                    <a class="btn btn-secondary" href="solicitar.php">Nova solicitação</a>
                </div>
            <?php else: ?>
                <h2 class="card-title">Conte o que você precisa</h2>
                <p class="text-muted solicitar-hint">
                    Preencha os dados abaixo. Se souber o código da peça, informe — assim o orçamento já sai com o valor de referência.
                </p>

                <?php if ($erro !== null): ?>
                    <div class="alert alert-error" role="alert"><?= e($erro) ?></div>
                <?php endif; ?>

                <form method="post" action="solicitar.php">
                    <input type="hidden" name="csrf_token" value="<?= e($tokenCsrf) ?>">

                    <div class="solicitar-grid">
                        <div class="field field-full">
                            <label for="nome">Nome completo *</label>
                            <input class="input" type="text" id="nome" name="nome" required maxlength="150" value="<?= e($campos['nome']) ?>">
                        </div>

                        <div class="field">
                            <label for="whatsapp">WhatsApp *</label>
                            <input class="input" type="tel" id="whatsapp" name="whatsapp" required maxlength="30" placeholder="(11) 91234-5678" value="<?= e($campos['whatsapp']) ?>">
                        </div>

                        <div class="field">
                            <label for="email">E-mail</label>
                            <input class="input" type="email" id="email" name="email" maxlength="150" value="<?= e($campos['email']) ?>">
                        </div>

                        <div class="field">
                            <label for="marca">Marca do veículo</label>
                            <input class="input" type="text" id="marca" name="marca" maxlength="80" placeholder="Honda" value="<?= e($campos['marca']) ?>">
                        </div>

                        <div class="field">
                            <label for="modelo">Modelo</label>
                            <input class="input" type="text" id="modelo" name="modelo" maxlength="100" placeholder="Civic EXL 2.0" value="<?= e($campos['modelo']) ?>">
                        </div>

                        <div class="field">
                            <label for="ano">Ano</label>
                            <input class="input" type="number" id="ano" name="ano" min="1950" max="2100" placeholder="2020" value="<?= e($campos['ano']) ?>">
                        </div>

                        <div class="field">
                            <label for="placa">Placa</label>
                            <input class="input" type="text" id="placa" name="placa" maxlength="10" placeholder="ABC-1D23" value="<?= e($campos['placa']) ?>">
                        </div>

                        <div class="field">
                            <label for="codigo_peca">Código da peça</label>
                            <input class="input" type="text" id="codigo_peca" name="codigo_peca" maxlength="50" placeholder="OL-020" value="<?= e($campos['codigo_peca']) ?>">
                        </div>

                        <div class="field">
                            <label for="quantidade">Quantidade</label>
                            <input class="input" type="number" id="quantidade" name="quantidade" min="1" max="999" value="<?= e($campos['quantidade'] !== '' ? $campos['quantidade'] : '1') ?>">
                        </div>

                        <div class="field field-full">
                            <label for="descricao">Descrição da peça ou serviço</label>
                            <input class="input" type="text" id="descricao" name="descricao" maxlength="200" placeholder="Ex.: pastilha de freio dianteira" value="<?= e($campos['descricao']) ?>">
                        </div>

                        <div class="field field-full">
                            <label for="observacoes">Observações</label>
                            <input class="input" type="text" id="observacoes" name="observacoes" maxlength="500" placeholder="Urgência, preferência de marca..." value="<?= e($campos['observacoes']) ?>">
                        </div>
                    </div>

                    <div class="solicitar-actions">
                        <button type="submit" class="btn btn-primary">Enviar solicitação</button>
                        <a class="btn btn-secondary" href="index.php">Ver cotações</a>
                    </div>
                </form>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>
