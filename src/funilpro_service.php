<?php

declare(strict_types=1);

require_once __DIR__ . '/cotacoes_repository.php';

/**
 * Obtém as configurações salvas para sincronização com o FunilPro.
 */
function obterConfigFunilPro(PDO $pdo): array
{
    $stmt = $pdo->query("SELECT chave, valor FROM configuracoes WHERE chave IN ('funilpro_webhook_url', 'funilpro_api_token', 'loja_whatsapp')");
    $mapa = [];
    foreach ($stmt->fetchAll() as $linha) {
        $mapa[(string) $linha['chave']] = (string) ($linha['valor'] ?? '');
    }

    return [
        'webhook_url' => $mapa['funilpro_webhook_url'] ?? '',
        'api_token' => $mapa['funilpro_api_token'] ?? '',
        'whatsapp_loja' => $mapa['loja_whatsapp'] ?? '',
    ];
}

function salvarConfigFunilPro(PDO $pdo, string $webhookUrl, string $apiToken, string $whatsappLoja = ''): void
{
    $agora = date('Y-m-d H:i:s');
    $stmt = $pdo->prepare(
        'INSERT INTO configuracoes (chave, valor, atualizado_em)
         VALUES (:chave, :valor, :atualizado_em)
         ON CONFLICT(chave) DO UPDATE SET valor = excluded.valor, atualizado_em = excluded.atualizado_em'
    );

    $stmt->execute([
        ':chave' => 'funilpro_webhook_url',
        ':valor' => trim($webhookUrl),
        ':atualizado_em' => $agora,
    ]);

    $stmt->execute([
        ':chave' => 'funilpro_api_token',
        ':valor' => trim($apiToken),
        ':atualizado_em' => $agora,
    ]);

    $stmt->execute([
        ':chave' => 'loja_whatsapp',
        ':valor' => trim($whatsappLoja),
        ':atualizado_em' => $agora,
    ]);
}

function registrarLogIntegracao(
    PDO $pdo,
    string $origem,
    string $evento,
    ?string $codigoCotacao,
    array|string $payload,
    ?int $statusHttp = null,
    ?string $resposta = null
): void {
    $json = is_string($payload)
        ? $payload
        : (json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');

    $stmt = $pdo->prepare(
        'INSERT INTO integracao_logs (origem, evento, codigo_cotacao, payload_json, status_http, resposta, criado_em)
         VALUES (:origem, :evento, :codigo_cotacao, :payload_json, :status_http, :resposta, :criado_em)'
    );

    $stmt->execute([
        ':origem' => $origem,
        ':evento' => $evento,
        ':codigo_cotacao' => $codigoCotacao,
        ':payload_json' => $json,
        ':status_http' => $statusHttp,
        ':resposta' => $resposta !== null ? substr($resposta, 0, 1000) : null,
        ':criado_em' => date('Y-m-d H:i:s'),
    ]);
}

function listarLogsIntegracao(PDO $pdo, int $limite = 20): array
{
    $stmt = $pdo->prepare(
        'SELECT id, origem, evento, codigo_cotacao, payload_json, status_http, resposta, criado_em
         FROM integracao_logs
         ORDER BY id DESC
         LIMIT :limite'
    );
    $stmt->bindValue(':limite', $limite, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll();
}

/**
 * Dispara webhook JSON para o fluxo do FunilPro quando o status da cotação muda.
 */
function notificarFunilProStatus(
    PDO $pdo,
    int $cotacaoId,
    string $statusAnterior,
    string $statusNovo,
    array $alertasEstoqueBaixo = []
): ?array {
    $config = obterConfigFunilPro($pdo);
    $webhookUrl = trim((string) ($config['webhook_url'] ?? ''));

    if ($webhookUrl === '' || !filter_var($webhookUrl, FILTER_VALIDATE_URL)) {
        return null;
    }

    $cotacao = buscarCotacaoPorId($pdo, $cotacaoId);
    if ($cotacao === null) {
        return null;
    }

    $itens = buscarItensCotacao($pdo, $cotacaoId);

    $payload = [
        'evento' => 'cotacao.status_alterado',
        'origem' => 'sistema_cotacoes',
        'cotacao' => [
            'id' => (int) $cotacao['id'],
            'codigo' => (string) $cotacao['codigo'],
            'status' => $statusNovo,
            'status_label' => labelStatus($statusNovo),
            'status_anterior' => $statusAnterior,
            'valor_total' => (float) $cotacao['valor_total'],
            'observacoes' => $cotacao['observacoes'],
            'atualizado_em' => $cotacao['atualizado_em'],
        ],
        'cliente' => [
            'nome' => $cotacao['cliente_nome'],
            'telefone' => $cotacao['cliente_telefone'],
            'email' => $cotacao['cliente_email'],
            'cpf_cnpj' => $cotacao['cliente_cpf_cnpj'],
        ],
        'veiculo' => [
            'marca' => $cotacao['veiculo_marca'],
            'modelo' => $cotacao['veiculo_modelo'],
            'ano' => $cotacao['veiculo_ano'] !== null ? (int) $cotacao['veiculo_ano'] : null,
            'placa' => $cotacao['veiculo_placa'],
            'chassi' => $cotacao['veiculo_chassi'],
        ],
        'itens' => array_map(static fn (array $item): array => [
            'codigo_peca' => $item['codigo_peca'],
            'descricao' => $item['descricao'],
            'quantidade' => (int) $item['quantidade'],
            'valor_unitario' => (float) $item['valor_unitario'],
            'subtotal' => (float) $item['subtotal'],
        ], $itens),
        'estoque' => [
            'baixa_realizada' => $statusNovo === 'aprovado',
            'alertas_estoque_baixo' => $alertasEstoqueBaixo,
        ],
        'enviado_em' => date(DATE_ATOM),
    ];

    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    if ($config['api_token'] !== '') {
        $headers[] = 'X-FunilPro-Token: ' . $config['api_token'];
    }

    $envio = enviarPostJson($webhookUrl, $payload, $headers);

    registrarLogIntegracao(
        $pdo,
        'saida_funilpro',
        'cotacao.status_alterado',
        (string) $cotacao['codigo'],
        $payload,
        $envio['status_http'],
        $envio['resposta']
    );

    return $envio;
}

function enviarPostJson(string $url, array $payload, array $headers): array
{
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 5,
        ]);
        $resposta = curl_exec($ch);
        $erro = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [
            'sucesso' => $resposta !== false && $httpCode >= 200 && $httpCode < 300,
            'status_http' => $httpCode > 0 ? $httpCode : null,
            'resposta' => $resposta !== false ? (string) $resposta : ('Erro cURL: ' . $erro),
        ];
    }

    $contexto = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headers) . "\r\n",
            'content' => $body,
            'timeout' => 5,
            'ignore_errors' => true,
        ],
    ]);

    $resposta = @file_get_contents($url, false, $contexto);

    if (function_exists('http_get_last_response_headers')) {
        $cabecalhos = http_get_last_response_headers() ?? [];
    } else {
        $cabecalhos = $http_response_header ?? [];
    }

    $statusHttp = null;
    if (isset($cabecalhos[0]) && preg_match('/\s(\d{3})\s/', (string) $cabecalhos[0], $m)) {
        $statusHttp = (int) $m[1];
    }

    return [
        'sucesso' => $resposta !== false && $statusHttp !== null && $statusHttp >= 200 && $statusHttp < 300,
        'status_http' => $statusHttp,
        'resposta' => $resposta !== false ? (string) $resposta : 'Falha ao conectar ao webhook',
    ];
}

/**
 * Normaliza variações de status vindas de formulários/fluxos do FunilPro.
 */
function normalizarStatusExterno(string $status): string
{
    $chave = normalizarTexto($status);
    $mapa = [
        'cotando' => 'cotando',
        'aguardando cliente' => 'aguardando_cliente',
        'aguardando_cliente' => 'aguardando_cliente',
        'aprovado' => 'aprovado',
        'aprovada' => 'aprovado',
        'separado' => 'separado',
        'separada' => 'separado',
        'entregue' => 'entregue',
        'cancelado' => 'cancelado',
        'cancelada' => 'cancelado',
    ];

    return $mapa[$chave] ?? $chave;
}

/**
 * URL pública do sistema (usada nos links devolvidos à página/fluxo do FunilPro).
 * Respeita APP_URL quando definida (ex.: https://sistema-cotacoes.up.railway.app).
 */
function obterUrlBasePublica(): string
{
    $configurada = getenv('APP_URL');
    if (is_string($configurada) && trim($configurada) !== '') {
        return rtrim(trim($configurada), '/');
    }

    $esquema = 'http';
    $protoEncaminhado = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $protoEncaminhado === 'https') {
        $esquema = 'https';
    }

    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/api/funilpro.php'));
    $base = preg_replace('#/[^/]+$#', '', $script);
    if (preg_match('#/api/funilpro\.php$#i', $script)) {
        $base = preg_replace('#/api$#i', '', (string) $base);
    }
    $base = rtrim((string) $base, '/');

    return $esquema . '://' . $host . $base;
}
