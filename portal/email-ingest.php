<?php
declare(strict_types=1);

/*
 * email-ingest.php — executado pelo cron job da Hostinger.
 *
 * Protegido por token secreto para evitar execução pública acidental.
 * Configure o cron apontando para este arquivo com o token:
 *
 *   /usr/bin/php /home/uXXXXXX/public_html/portal/email-ingest.php --token=SEU_TOKEN_AQUI
 *
 * Ou via HTTP com ?token=SEU_TOKEN_AQUI (menos recomendado).
 *
 * O token é definido em portal/inc/config.php → app.cron_token
 */

require __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/email_ingest.php';

// ── Proteção por token ────────────────────────────────────────────────────────
$expectedToken = (string) ($config['app']['cron_token'] ?? '');

if ($expectedToken === '') {
    http_response_code(403);
    exit("Defina app.cron_token em portal/inc/config.php antes de usar este endpoint.\n");
}

// Aceita token via CLI (--token=xxx) ou query string (?token=xxx)
$providedToken = '';

if (PHP_SAPI === 'cli') {
    foreach ($_SERVER['argv'] ?? [] as $arg) {
        if (str_starts_with($arg, '--token=')) {
            $providedToken = substr($arg, 8);
        }
    }
} else {
    $providedToken = (string) ($_GET['token'] ?? '');
}

if (!hash_equals($expectedToken, $providedToken)) {
    http_response_code(403);
    exit("Token inválido ou ausente.\n");
}

// ── Verificação da extensão IMAP ──────────────────────────────────────────────
if (!extension_loaded('imap')) {
    http_response_code(500);
    exit("A extensão IMAP do PHP não está habilitada nesta hospedagem.\n");
}

$mailConfig = $config['inbound_email'] ?? [];

if (!($mailConfig['enabled'] ?? false)) {
    exit("Ingestão de email desabilitada em portal/inc/config.php.\n");
}

if (trim((string) ($mailConfig['username'] ?? '')) === '' || trim((string) ($mailConfig['password'] ?? '')) === '') {
    http_response_code(500);
    exit("Configure username e password da caixa chamados@slax.com.br em inbound_email.\n");
}

$mailbox = portal_imap_mailbox_string($mailConfig);
$imap = @imap_open($mailbox, (string) $mailConfig['username'], (string) $mailConfig['password']);

if ($imap === false) {
    http_response_code(500);
    imap_errors();
    echo "Falha ao conectar na caixa IMAP.\n";
    exit(1);
}

imap_errors();
$emails = imap_search($imap, 'UNSEEN');
if ($emails === false && imap_errors()) {
    http_response_code(500);
    echo "Falha ao consultar mensagens.\n";
    exit(1);
}
$emails = $emails ?: [];
$processed = [];
$failed = false;
$autoClosed = portal_auto_close_due_tickets($pdo, $config['mail'] ?? []);

if ($autoClosed > 0) {
    $processed[] = sprintf('auto-close - %d chamado(s) fechados por expiração de aprovação', $autoClosed);
}

foreach ($emails as $messageNumber) {
    try {
        $result = portal_ingest_email_message($pdo, $mailConfig, $imap, (int) $messageNumber);
        $processed[] = sprintf('#%d %s - %s', $messageNumber, $result['status'], $result['message']);

        if ($mailConfig['mark_as_seen'] ?? true) {
            if (!imap_setflag_full($imap, (string) $messageNumber, '\\Seen')) {
                throw new RuntimeException('Falha ao marcar mensagem.');
            }
        }
    } catch (Throwable $exception) {
        $failed = true;
        $processed[] = sprintf('#%d error - %s', $messageNumber,
            $exception instanceof InvalidArgumentException ? 'conteúdo inválido' : 'falha de processamento');
    }
}

imap_close($imap);
imap_errors();
if ($failed) { http_response_code(500); }

if ($processed === []) {
    exit("Nenhum email novo para processar.\n");
}

echo implode(PHP_EOL, $processed) . PHP_EOL;
exit($failed ? 1 : 0);
