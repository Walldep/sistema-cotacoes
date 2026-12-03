<?php

declare(strict_types=1);

date_default_timezone_set('America/Sao_Paulo');

/**
 * Definições de status permitidos para uma cotação, na ordem do fluxo.
 */
function obterStatusCotacao(): array
{
    return [
        'cotando' => [
            'label' => 'Cotando',
            'classe' => 'status-cotando',
            'proximo' => 'aguardando_cliente',
            'acao_rapida' => 'Enviar para Aguardando cliente',
        ],
        'aguardando_cliente' => [
            'label' => 'Aguardando cliente',
            'classe' => 'status-aguardando',
            'proximo' => 'aprovado',
            'acao_rapida' => 'Aprovar cotação',
        ],
        'aprovado' => [
            'label' => 'Aprovado',
            'classe' => 'status-aprovado',
            'proximo' => 'separado',
            'acao_rapida' => 'Marcar como Separado',
        ],
        'separado' => [
            'label' => 'Separado',
            'classe' => 'status-separado',
            'proximo' => 'entregue',
            'acao_rapida' => 'Marcar como Entregue',
        ],
        'entregue' => [
            'label' => 'Entregue',
            'classe' => 'status-entregue',
            'proximo' => null,
            'acao_rapida' => null,
        ],
        'cancelado' => [
            'label' => 'Cancelado',
            'classe' => 'status-cancelado',
            'proximo' => null,
            'acao_rapida' => null,
        ],
    ];
}

function statusValido(string $status): bool
{
    return array_key_exists($status, obterStatusCotacao());
}

function labelStatus(string $status): string
{
    $mapa = obterStatusCotacao();
    return $mapa[$status]['label'] ?? $status;
}

function classeStatus(string $status): string
{
    $mapa = obterStatusCotacao();
    return $mapa[$status]['classe'] ?? 'status-cotando';
}

function e(?string $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function formatarMoeda(float|int|string $valor): string
{
    return 'R$ ' . number_format((float) $valor, 2, ',', '.');
}

function formatarData(?string $data): string
{
    if ($data === null || $data === '') {
        return '-';
    }

    $timestamp = strtotime($data);
    if ($timestamp === false) {
        return $data;
    }

    return date('d/m/Y H:i', $timestamp);
}

/**
 * Normaliza texto para busca sem distinção de maiúsculas/minúsculas ou acentos em português,
 * sem depender de extensões opcionais como mbstring ou intl.
 */
function normalizarTexto(string $texto): string
{
    $mapaAcentos = [
        'Á' => 'a', 'À' => 'a', 'Â' => 'a', 'Ã' => 'a', 'Ä' => 'a',
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
        'É' => 'e', 'È' => 'e', 'Ê' => 'e', 'Ë' => 'e',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'Í' => 'i', 'Ì' => 'i', 'Î' => 'i', 'Ï' => 'i',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'Ó' => 'o', 'Ò' => 'o', 'Ô' => 'o', 'Õ' => 'o', 'Ö' => 'o',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'Ú' => 'u', 'Ù' => 'u', 'Û' => 'u', 'Ü' => 'u',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'Ç' => 'c', 'ç' => 'c',
        'Ñ' => 'n', 'ñ' => 'n',
    ];

    $semAcentos = strtr($texto, $mapaAcentos);
    return strtolower(trim($semAcentos));
}

function iniciarSessao(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}

/**
 * Em produção, redireciona http→https (301) e envia HSTS. Não se aplica a localhost, 127.0.0.1,
 * *.test e *.local (desenvolvimento) nem à CLI. Desative com FORCE_HTTPS=0/false/off.
 */
function forcarHttps(): void
{
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server') {
        return;
    }

    $desabilitado = strtolower(trim((string) (getenv('FORCE_HTTPS') ?: '')));
    if (in_array($desabilitado, ['0', 'false', 'off', 'no'], true)) {
        return;
    }

    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '') {
        return;
    }

    $hostSemPorta = strtolower((string) preg_replace('#:\d+$#', '', $host));
    $local = in_array($hostSemPorta, ['localhost', '127.0.0.1', '::1', '[::1]', '0.0.0.0'], true)
        || str_ends_with($hostSemPorta, '.test')
        || str_ends_with($hostSemPorta, '.local');
    if ($local) {
        return;
    }

    $protoEncaminhado = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $protoEncaminhado === 'https';

    if (!$https) {
        if (!headers_sent()) {
            header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains', true);
        }
        exit;
    }

    if (!headers_sent()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains', true);
    }
}

function csrfToken(): string
{
    iniciarSessao();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function validarCsrf(?string $token): bool
{
    iniciarSessao();
    if (empty($_SESSION['csrf_token']) || !is_string($token)) {
        return false;
    }

    return hash_equals($_SESSION['csrf_token'], $token);
}

function definirFlash(string $tipo, string $mensagem): void
{
    iniciarSessao();
    $_SESSION['flash'] = [
        'tipo' => $tipo,
        'mensagem' => $mensagem,
    ];
}

function consumirFlash(): ?array
{
    iniciarSessao();
    if (empty($_SESSION['flash'])) {
        return null;
    }

    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $flash;
}
