<?php
declare(strict_types=1);

function portal_e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/** A generic, non-disclosing HTML error for portal screens only. */
function portal_abort_page(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    $root = str_contains((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '/admin/') ? '..' : '.';
    $title = $status === 403 ? 'Acesso restrito' : 'Página indisponível';
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . $title . ' | SLAX Service Desk</title><link rel="stylesheet" href="' . $root . '/portal.css"><link rel="stylesheet" href="' . $root . '/portal-v2.css?v=20261224ui6"></head><body class="portal-body portal-error-screen"><main class="portal-error-page"><strong>SLAX · Service Desk</strong><h1>' . $title . '</h1><p role="alert">' . portal_e($message) . '</p><a class="button primary" href="' . $root . '/index.php">Voltar ao portal</a></main></body></html>';
    exit;
}

function portal_redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

function portal_base_url(string $path = ''): string
{
    $config = $GLOBALS['portal_app_config'] ?? null;
    $base = is_array($config) ? (string) ($config['app']['base_url'] ?? '/portal') : '/portal';
    $base = rtrim($base, '/');

    if ($path === '') {
        return $base;
    }

    return $base . '/' . ltrim($path, '/');
}

function portal_flash(string $type, string $message): void
{
    $_SESSION['portal_flash'] = [
        'type' => $type,
        'message' => $message,
    ];
}

function portal_consume_flash(): ?array
{
    if (!isset($_SESSION['portal_flash'])) {
        return null;
    }

    $flash = $_SESSION['portal_flash'];
    unset($_SESSION['portal_flash']);

    return $flash;
}

function portal_csrf_token(): string
{
    if (empty($_SESSION['portal_csrf_token'])) {
        $_SESSION['portal_csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['portal_csrf_token'];
}

function portal_csrf_input(): string
{
    return '<input type="hidden" name="_csrf" value="' . portal_e(portal_csrf_token()) . '">';
}

function portal_verify_csrf(): void
{
    $token = (string) ($_POST['_csrf'] ?? '');

    if ($token === '' || !hash_equals(portal_csrf_token(), $token)) {
        http_response_code(403);
        exit('Token CSRF inválido. Recarregue a página e tente novamente.');
    }
}

function portal_priorities(): array
{
    return [
        'low' => 'Baixa',
        'normal' => 'Normal',
        'high' => 'Alta',
        'critical' => 'Crítica',
    ];
}

function portal_statuses(): array
{
    return [
        'open' => 'Aberto',
        'in_progress' => 'Em andamento',
        'waiting_client' => 'Aguardando cliente',
        'waiting_vendor' => 'Aguardando fornecedor/terceiros',
        'resolved' => 'Resolvido (validação do cliente)',
        'closed' => 'Fechado',
    ];
}

function portal_categories(): array
{
    return [
        'dba' => 'DBA e performance',
        'data_pipeline' => 'Pipelines e ETL/ELT',
        'cloud' => 'Cloud e infraestrutura',
        'governance' => 'Governança e qualidade',
        'ai' => 'IA aplicada / IA generativa',
        'analytics' => 'Analytics e BI',
        'security' => 'Segurança e acesso',
        'other' => 'Outro assunto',
    ];
}

function portal_badge_label(array $map, ?string $key, string $fallback = 'Não informado'): string
{
    if ($key === null || $key === '') {
        return $fallback;
    }

    return $map[$key] ?? $key;
}

function portal_format_datetime(?string $value): string
{
    if ($value === null || $value === '') {
        return '-';
    }

    try {
        $date = new DateTimeImmutable($value);
    } catch (Throwable $exception) {
        return '-';
    }

    return $date->format('d/m/Y H:i');
}

function portal_excerpt(string $text, int $length = 120): string
{
    $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');

    if (mb_strlen($text) <= $length) {
        return $text;
    }

    return mb_substr($text, 0, $length - 1) . '…';
}

function portal_public_id(): string
{
    return strtoupper(bin2hex(random_bytes(4)) . '-' . bin2hex(random_bytes(2)));
}

function portal_due_at(string $createdAt, int $hours): string
{
    $date = new DateTimeImmutable($createdAt);
    return $date->modify('+' . $hours . ' hours')->format('Y-m-d H:i:s');
}

function portal_app_secret(string $key): string
{
    $config = $GLOBALS['portal_app_config'] ?? [];
    $value = is_array($config) ? (string) (($config['app'][$key] ?? '')) : '';

    return trim($value);
}

function portal_knowledge_secret_configured(): bool
{
    $secret = portal_app_secret('knowledge_secret');
    return $secret !== '' && $secret !== 'TROQUE_ESTA_CHAVE_DO_CONHECIMENTO';
}

function portal_encrypt_secret(?string $plainText): ?string
{
    $plainText = trim((string) $plainText);
    if ($plainText === '') {
        return null;
    }

    $secret = portal_app_secret('knowledge_secret');
    if ($secret === '') {
        throw new RuntimeException('A chave de criptografia do conhecimento não foi configurada.');
    }

    $key = hash('sha256', $secret, true);
    $ivLength = openssl_cipher_iv_length('aes-256-cbc');
    $iv = random_bytes($ivLength);
    $cipherText = openssl_encrypt($plainText, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);

    if ($cipherText === false) {
        throw new RuntimeException('Não foi possível criptografar a credencial informada.');
    }

    return base64_encode($iv . $cipherText);
}

function portal_decrypt_secret(?string $cipherPayload): string
{
    $cipherPayload = trim((string) $cipherPayload);
    if ($cipherPayload === '') {
        return '';
    }

    $secret = portal_app_secret('knowledge_secret');
    if ($secret === '') {
        return '';
    }

    $raw = base64_decode($cipherPayload, true);
    if ($raw === false) {
        return '';
    }

    $key = hash('sha256', $secret, true);
    $ivLength = openssl_cipher_iv_length('aes-256-cbc');
    if (strlen($raw) <= $ivLength) {
        return '';
    }

    $iv = substr($raw, 0, $ivLength);
    $cipherText = substr($raw, $ivLength);
    $plainText = openssl_decrypt($cipherText, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);

    return $plainText === false ? '' : $plainText;
}

function portal_secret_unreadable(?string $cipherPayload): bool
{
    $cipherPayload = trim((string) $cipherPayload);

    if ($cipherPayload === '') {
        return false;
    }

    return portal_decrypt_secret($cipherPayload) === '';
}

function portal_knowledge_access_types(): array
{
    return [
        'cloud' => 'Cloud',
        'vpn' => 'VPN',
        'database' => 'Banco de dados',
        'bastion' => 'Bastion / jump host',
        'bi' => 'BI / Analytics',
        'etl' => 'ETL / Orquestração',
        'observability' => 'Observabilidade',
        'repository' => 'Repositório / DevOps',
        'other' => 'Outro acesso',
    ];
}

function portal_upload_directory(): string
{
    return (string) ($GLOBALS['portal_app_config']['app']['upload_directory'] ?? dirname(__DIR__, 3) . '/slax-private-uploads/tickets');
}

function portal_upload_public_path(string $fileName): string
{
    return portal_base_url('/download.php?file=' . rawurlencode($fileName));
}

function portal_allowed_image_mimes(): array
{
    return [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];
}

function portal_normalize_uploaded_files(string $field): array
{
    if (!isset($_FILES[$field])) {
        return [];
    }

    $files = $_FILES[$field];

    if (!is_array($files['name'] ?? null)) {
        return [$files];
    }

    $normalized = [];
    foreach (array_keys($files['name']) as $index) {
        if (!is_string($files['name'][$index]) || !is_int($files['error'][$index] ?? null)) {
            throw new InvalidArgumentException('Formato de envio inválido.');
        }
        $normalized[] = [
            'name' => $files['name'][$index] ?? '',
            'type' => $files['type'][$index] ?? '',
            'tmp_name' => $files['tmp_name'][$index] ?? '',
            'error' => $files['error'][$index] ?? UPLOAD_ERR_NO_FILE,
            'size' => $files['size'][$index] ?? 0,
        ];
    }

    return $normalized;
}

function portal_attachment_mime(string $bytes, string $name): string
{
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    $allowed = portal_allowed_image_mimes() + ['text/plain' => 'txt'];
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($bytes === '' || strlen($bytes) > 5242880 || !isset($allowed[$mime])
        || ($ext === 'jpeg' ? 'jpg' : $ext) !== $allowed[$mime]
        || strlen($name) > 255 || !preg_match('/^[\pL\pN_][\pL\pN_ .()\-]*$/uD', $name)
        || str_contains($name, '..') || preg_match('~<\s*(?:\?php|\?=|!doctype|/?(?:html|svg|script|iframe|body|object|embed|img|div|style)\b)~i', $bytes)) {
        throw new InvalidArgumentException('Arquivo inválido. Use JPG, PNG, GIF, WEBP ou TXT simples com nome seguro.');
    }
    if ($mime === 'text/plain') {
        if (!preg_match('//u', $bytes) || preg_match('/[<>\x00-\x08\x0b\x0c\x0e-\x1f]|^\s*(?:#!|@echo\b)/i', $bytes)) {
            throw new InvalidArgumentException('Envie texto UTF-8 simples sem marcação.');
        }
    } else {
        $info = @getimagesizefromstring($bytes);
        $complete = match ($mime) {
            'image/png' => str_ends_with($bytes, "IEND\xaeB\x60\x82"),
            'image/jpeg' => str_ends_with($bytes, "\xff\xd9"),
            'image/gif' => str_ends_with($bytes, ';'),
            'image/webp' => strlen($bytes) >= 12 && unpack('V', substr($bytes, 4, 4))[1] + 8 === strlen($bytes),
            default => false,
        };
        if (!$complete || !$info || $info['mime'] !== $mime || $info[0] * $info[1] > 40000000) {
            throw new InvalidArgumentException('Imagem inválida ou muito grande.');
        }
    }
    return $mime;
}

function portal_store_attachment(string $bytes, string $name, ?string $expected = null): array
{
    $mime = portal_attachment_mime($bytes, $name);
    if ($expected !== null && $expected !== $mime) {
        throw new InvalidArgumentException('Tipo de anexo inconsistente.');
    }
    $dir = portal_upload_directory();
    if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))) {
        throw new RuntimeException('Armazenamento indisponível.');
    }
    $file = bin2hex(random_bytes(20)) . '.' . (portal_allowed_image_mimes()[$mime] ?? 'txt');
    $path = $dir . '/' . $file;
    $stream = @fopen($path, 'xb');
    if (!$stream) {
        throw new RuntimeException('Arquivo indisponível.');
    }
    $written = fwrite($stream, $bytes);
    if (!fclose($stream) || $written !== strlen($bytes)) {
        @unlink($path);
        throw new RuntimeException('Gravação incompleta.');
    }
    return ['original_name' => $name, 'file_name' => $file, 'file_path' => 'uploads/tickets/' . $file,
        'mime_type' => $mime, 'file_size' => strlen($bytes)];
}

function portal_discard_uploads(array $files): void
{
    foreach ($files as $file) {
        @unlink(portal_upload_directory() . '/' . $file['file_name']);
    }
}

function portal_store_uploaded_images(string $field = 'images', int $maxFiles = 4, int $maxBytes = 5_242_880): array
{
    $stored = [];
    try {
        foreach (portal_normalize_uploaded_files($field) as $file) {
            if ($file['error'] === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if (count($stored) >= $maxFiles || $file['error'] !== UPLOAD_ERR_OK
                || $file['size'] > $maxBytes || !is_uploaded_file($file['tmp_name'])) {
                throw new InvalidArgumentException('Falha no envio. Use até 4 arquivos de até 5 MB cada.');
            }
            $stored[] = portal_store_attachment((string) file_get_contents($file['tmp_name']), $file['name']);
        }
        return $stored;
    } catch (Throwable $error) {
        portal_discard_uploads($stored);
        throw $error;
    }
}

function portal_save_attachments(PDO $pdo, int $ticketId, int $commentId, ?int $userId, array $attachments): void
{
    foreach ($attachments as $attachment) {
        portal_execute(
            $pdo,
            'INSERT INTO ticket_attachments
            (ticket_id, comment_id, uploaded_by_user_id, original_name, file_name, file_path, mime_type, file_size, created_at)
            VALUES
            (:ticket_id, :comment_id, :uploaded_by_user_id, :original_name, :file_name, :file_path, :mime_type, :file_size, NOW())',
            [
                'ticket_id' => $ticketId,
                'comment_id' => $commentId,
                'uploaded_by_user_id' => $userId,
                'original_name' => $attachment['original_name'],
                'file_name' => $attachment['file_name'],
                'file_path' => $attachment['file_path'],
                'mime_type' => $attachment['mime_type'],
                'file_size' => $attachment['file_size'],
            ]
        );
    }
}

function portal_ticket_attachments_by_comment(PDO $pdo, int $ticketId): array
{
    $attachments = portal_fetch_all(
        $pdo,
        'SELECT id, comment_id, original_name, file_name, file_path, mime_type, file_size, created_at
         FROM ticket_attachments
         WHERE ticket_id = :ticket_id
         ORDER BY created_at ASC, id ASC',
        ['ticket_id' => $ticketId]
    );

    $grouped = [];

    foreach ($attachments as $attachment) {
        $commentId = (int) ($attachment['comment_id'] ?? 0);
        $grouped[$commentId][] = $attachment;
    }

    return $grouped;
}

function portal_format_file_size(int $bytes): string
{
    if ($bytes >= 1_048_576) {
        return number_format($bytes / 1_048_576, 1, ',', '.') . ' MB';
    }

    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1, ',', '.') . ' KB';
    }

    return $bytes . ' B';
}

function portal_sla_timer(?string $dueAt, string $status): array
{
    if ($dueAt === null || $dueAt === '') {
        return [
            'label' => 'Sem prazo ativo',
            'state' => 'none',
            'seconds' => null,
        ];
    }

    if (in_array($status, ['resolved', 'closed'], true)) {
        return [
            'label' => $status === 'resolved' ? 'Resolvido' : 'Encerrado',
            'state' => 'stopped',
            'seconds' => null,
        ];
    }

    $now = new DateTimeImmutable('now');
    try {
        $deadline = new DateTimeImmutable($dueAt);
    } catch (Throwable $exception) {
        return [
            'label' => 'Sem prazo ativo',
            'state' => 'none',
            'seconds' => null,
        ];
    }
    $diffSeconds = $deadline->getTimestamp() - $now->getTimestamp();
    $state = $diffSeconds >= 0 ? 'running' : 'overdue';

    return [
        'label' => portal_format_duration(abs($diffSeconds)) . ($diffSeconds >= 0 ? ' restantes' : ' em atraso'),
        'state' => $state,
        'seconds' => $diffSeconds,
    ];
}

function portal_format_duration(int $seconds): string
{
    $seconds = max(0, $seconds);
    $days = intdiv($seconds, 86400);
    $hours = intdiv($seconds % 86400, 3600);
    $minutes = intdiv($seconds % 3600, 60);

    if ($days > 0) {
        return sprintf('%dd %02dh %02dm', $days, $hours, $minutes);
    }

    return sprintf('%02dh %02dm', $hours, $minutes);
}

function portal_project_frameworks(): array
{
    return [
        'scrum' => 'Scrum',
        'pmbok' => 'PMBOK',
        'hybrid' => 'Híbrido',
    ];
}

function portal_project_statuses(): array
{
    return [
        'discovery' => 'Discovery',
        'planning' => 'Planejamento',
        'delivery' => 'Execução',
        'validation' => 'Validação',
        'stabilization' => 'Estabilização',
        'completed' => 'Concluído',
    ];
}

function portal_project_health_labels(): array
{
    return [
        'healthy' => 'Saudável',
        'attention' => 'Atenção',
        'risk' => 'Risco',
    ];
}

function portal_mock_projects(): array
{
    return [
        [
            'code' => 'PRJ-2401',
            'name' => 'Migração Oracle para PostgreSQL com camada Lakehouse',
            'category' => 'Modernização de plataforma de dados',
            'framework' => 'pmbok',
            'status' => 'delivery',
            'health' => 'attention',
            'progress' => 58,
            'tasks_done' => 14,
            'tasks_total' => 24,
            'sprint_label' => 'Fase 3 · Migração assistida',
            'owner' => 'Leandro Santos',
            'delivery_lead' => 'Squad DBA & Dados',
            'client' => 'Grupo Easytech',
            'start_date' => '2026-04-07',
            'end_date' => '2026-06-30',
            'next_milestone' => 'Cutover homologação',
            'next_milestone_date' => '2026-05-12 10:00:00',
            'method_summary' => 'PMBOK com marcos de escopo, risco, transição e aceite controlado.',
            'stages' => ['Planejamento', 'Migração piloto', 'Homologação', 'Cutover', 'Hypercare'],
            'current_stage' => 2,
            'risks' => [
                'Dependência de janela de cutover do ERP.',
                'Carga histórica ainda exige validação de reconciliação.',
            ],
        ],
        [
            'code' => 'PRJ-2402',
            'name' => 'Observabilidade de pipelines Airflow, dbt e ingestão CDC',
            'category' => 'Confiabilidade operacional',
            'framework' => 'scrum',
            'status' => 'delivery',
            'health' => 'healthy',
            'progress' => 72,
            'tasks_done' => 18,
            'tasks_total' => 25,
            'sprint_label' => 'Sprint 8 · Alertas e runbooks',
            'owner' => 'Leandro Santos',
            'delivery_lead' => 'Plataforma de Dados',
            'client' => 'Acme Demo',
            'start_date' => '2026-03-15',
            'end_date' => '2026-05-28',
            'next_milestone' => 'Go-live painéis de operação',
            'next_milestone_date' => '2026-05-08 14:00:00',
            'method_summary' => 'Scrum com backlog priorizado por incidentes, observabilidade e automação.',
            'stages' => ['Backlog', 'Desenvolvimento', 'Validação', 'Go-live'],
            'current_stage' => 1,
            'risks' => [
                'Dependência de padronização de logs em jobs legados.',
            ],
        ],
        [
            'code' => 'PRJ-2403',
            'name' => 'Assistente de IA para triagem operacional e base técnica',
            'category' => 'IA aplicada ao service desk',
            'framework' => 'hybrid',
            'status' => 'planning',
            'health' => 'healthy',
            'progress' => 26,
            'tasks_done' => 5,
            'tasks_total' => 19,
            'sprint_label' => 'Sprint 2 · Catálogo de intents',
            'owner' => 'Leandro Santos',
            'delivery_lead' => 'Dados + IA',
            'client' => 'Slax interno',
            'start_date' => '2026-04-24',
            'end_date' => '2026-07-10',
            'next_milestone' => 'Protótipo RAG interno',
            'next_milestone_date' => '2026-05-16 16:00:00',
            'method_summary' => 'Híbrido: discovery e riscos com disciplina PMBOK; execução incremental via Scrum.',
            'stages' => ['Discovery', 'Backlog', 'Protótipo', 'Piloto', 'Adoção'],
            'current_stage' => 1,
            'risks' => [
                'Necessidade de curadoria de conteúdo técnico antes do piloto.',
            ],
        ],
        [
            'code' => 'PRJ-2404',
            'name' => 'Governança e catálogo de dados para BI e IA',
            'category' => 'Governança e enablement',
            'framework' => 'pmbok',
            'status' => 'validation',
            'health' => 'risk',
            'progress' => 84,
            'tasks_done' => 16,
            'tasks_total' => 19,
            'sprint_label' => 'Fase 4 · Aceite e stewardship',
            'owner' => 'Leandro Santos',
            'delivery_lead' => 'Governança de Dados',
            'client' => 'Stone Vale Demo',
            'start_date' => '2026-02-10',
            'end_date' => '2026-05-20',
            'next_milestone' => 'Workshop de aceite executivo',
            'next_milestone_date' => '2026-05-09 09:30:00',
            'method_summary' => 'PMBOK com trilha de stakeholders, governança, aceite e handoff operacional.',
            'stages' => ['Escopo', 'Implantação', 'Curadoria', 'Validação', 'Aceite'],
            'current_stage' => 3,
            'risks' => [
                'Stewards do cliente ainda não validaram owners de domínios críticos.',
                'Documentação de regras de negócio ainda incompleta em duas áreas.',
            ],
        ],
    ];
}

function portal_project_metrics(array $projects): array
{
    $metrics = [
        'total' => count($projects),
        'active' => 0,
        'healthy' => 0,
        'attention' => 0,
        'risk' => 0,
        'scrum' => 0,
        'pmbok' => 0,
        'hybrid' => 0,
        'tasks_due_soon' => 0,
    ];

    $now = new DateTimeImmutable('now');
    foreach ($projects as $project) {
        if (($project['status'] ?? '') !== 'completed') {
            $metrics['active']++;
        }
        $health = (string) ($project['health'] ?? 'healthy');
        if (isset($metrics[$health])) {
            $metrics[$health]++;
        }
        $framework = (string) ($project['framework'] ?? 'hybrid');
        if (isset($metrics[$framework])) {
            $metrics[$framework]++;
        }
        try {
            $milestone = new DateTimeImmutable((string) $project['next_milestone_date']);
            $days = (int) $now->diff($milestone)->format('%r%a');
            if ($days >= 0 && $days <= 7) {
                $metrics['tasks_due_soon']++;
            }
        } catch (Throwable) {
            // ignore invalid date
        }
    }

    return $metrics;
}

function portal_find_mock_project(string $code): ?array
{
    foreach (portal_mock_projects() as $project) {
        if (($project['code'] ?? '') === $code) {
            return $project;
        }
    }

    return null;
}

function portal_project_related_tickets(PDO $pdo, array $project): array
{
    $client = trim((string) ($project['client'] ?? ''));
    $keywords = [];
    $strLen = static fn(string $value): int => function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
    $strLower = static fn(string $value): string => function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);

    foreach (preg_split('/\s+/', (string) ($project['name'] ?? '')) as $word) {
        $word = trim($word);
        if ($strLen($word) >= 4) {
            $keywords[] = $word;
        }
    }

    $params = [];
    $where = [];

    if ($client !== '' && $strLower($client) !== 'slax interno') {
        $where[] = 'u.company_name = :company_name';
        $params['company_name'] = $client;
    }

    $keywordFilters = [];
    foreach (array_slice(array_unique($keywords), 0, 4) as $index => $keyword) {
        $subjectPlaceholder = 'kw_subject_' . $index;
        $environmentPlaceholder = 'kw_environment_' . $index;
        $keywordFilters[] = "(t.subject LIKE :{$subjectPlaceholder} OR t.environment LIKE :{$environmentPlaceholder})";
        $params[$subjectPlaceholder] = '%' . $keyword . '%';
        $params[$environmentPlaceholder] = '%' . $keyword . '%';
    }

    if ($keywordFilters !== []) {
        $where[] = '(' . implode(' OR ', $keywordFilters) . ')';
    }

    $sql = 'SELECT t.public_id, t.subject, t.status, t.priority, t.category, t.updated_at, u.company_name
            FROM tickets t
            INNER JOIN users u ON u.id = t.user_id';

    [$scopeSql, $scopeParams] = portal_ticket_scope_sql();
    $sql .= ' WHERE 1 = 1' . $scopeSql;
    $params += $scopeParams;
    if ($where !== []) {
        $sql .= ' AND (' . implode(' AND ', $where) . ')';
    }

    $sql .= " ORDER BY t.updated_at DESC LIMIT 8";

    return portal_fetch_all($pdo, $sql, $params);
}

function portal_agenda_event_palette(string $type): array
{
    return match ($type) {
        'ticket' => ['label' => 'Chamado', 'class' => 'is-ticket'],
        'project' => ['label' => 'Projeto', 'class' => 'is-project'],
        'ceremony' => ['label' => 'Cerimônia', 'class' => 'is-ceremony'],
        default => ['label' => 'Agenda', 'class' => 'is-neutral'],
    };
}

function portal_build_agenda_events(PDO $pdo, array $projects, DateTimeImmutable $monthStart): array
{
    $monthEnd = $monthStart->modify('last day of this month')->setTime(23, 59, 59);

    [$scopeSql, $scopeParams] = portal_ticket_scope_sql();
    $ticketRows = portal_fetch_all(
        $pdo,
        'SELECT t.public_id, t.subject, t.status, t.priority, t.sla_due_at, t.updated_at, u.company_name
         FROM tickets t
         INNER JOIN users u ON u.id = t.user_id
         WHERE (
            (t.sla_due_at IS NOT NULL AND t.sla_due_at BETWEEN :sla_start AND :sla_end)
            OR t.updated_at BETWEEN :upd_start AND :upd_end
         )' . $scopeSql . '
         ORDER BY COALESCE(t.sla_due_at, t.updated_at) ASC
         LIMIT 20',
        $scopeParams + [
            'sla_start' => $monthStart->format('Y-m-d H:i:s'),
            'sla_end'   => $monthEnd->format('Y-m-d H:i:s'),
            'upd_start' => $monthStart->format('Y-m-d H:i:s'),
            'upd_end'   => $monthEnd->format('Y-m-d H:i:s'),
        ]
    );

    $events = [];

    foreach ($projects as $project) {
        $events[] = [
            'type' => 'project',
            'date' => (string) $project['next_milestone_date'],
            'title' => $project['next_milestone'],
            'subtitle' => $project['code'] . ' · ' . $project['name'],
            'detail' => $project['client'],
        ];

        if (($project['framework'] ?? '') === 'scrum' || ($project['framework'] ?? '') === 'hybrid') {
            try {
                $milestone = new DateTimeImmutable((string) $project['next_milestone_date']);
                $events[] = [
                    'type' => 'ceremony',
                    'date' => $milestone->modify('-2 days')->format('Y-m-d 09:00:00'),
                    'title' => 'Refinamento / Sprint review',
                    'subtitle' => $project['code'] . ' · ' . ($project['sprint_label'] ?? 'Sprint ativa'),
                    'detail' => $project['delivery_lead'],
                ];
            } catch (Throwable) {
                // ignore
            }
        }
    }

    foreach ($ticketRows as $row) {
        $date = (string) ($row['sla_due_at'] ?: $row['updated_at']);
        $events[] = [
            'type' => 'ticket',
            'date' => $date,
            'title' => $row['public_id'] . ' · ' . portal_badge_label(portal_statuses(), (string) $row['status']),
            'subtitle' => portal_excerpt((string) $row['subject'], 54),
            'detail' => (string) $row['company_name'],
        ];
    }

    usort(
        $events,
        static fn(array $a, array $b): int => strcmp((string) $a['date'], (string) $b['date'])
    );

    return $events;
}

function portal_calendar_matrix(DateTimeImmutable $monthStart): array
{
    $firstDay = $monthStart->modify('first day of this month')->setTime(0, 0, 0);
    $startOffset = (int) $firstDay->format('w');
    $gridStart = $firstDay->modify('-' . $startOffset . ' days');
    $weeks = [];

    for ($week = 0; $week < 6; $week++) {
        $days = [];
        for ($day = 0; $day < 7; $day++) {
            $current = $gridStart->modify('+' . (($week * 7) + $day) . ' days');
            $days[] = [
                'date' => $current,
                'iso' => $current->format('Y-m-d'),
                'day' => (int) $current->format('j'),
                'is_current_month' => $current->format('m') === $monthStart->format('m'),
                'is_today' => $current->format('Y-m-d') === (new DateTimeImmutable('today'))->format('Y-m-d'),
            ];
        }
        $weeks[] = $days;
    }

    return $weeks;
}

function portal_group_agenda_events_by_day(array $events): array
{
    $grouped = [];
    foreach ($events as $event) {
        try {
            $date = new DateTimeImmutable((string) $event['date']);
        } catch (Throwable) {
            continue;
        }
        $grouped[$date->format('Y-m-d')][] = $event + ['time_label' => $date->format('H:i')];
    }

    return $grouped;
}
