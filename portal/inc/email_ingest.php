<?php
declare(strict_types=1);

function portal_imap_mailbox_string(array $config): string
{
    $flags = '/imap';

    if (($config['encryption'] ?? '') === 'ssl') {
        $flags .= '/ssl';
    } elseif (($config['encryption'] ?? '') === 'tls') {
        $flags .= '/tls';
    }

    return sprintf(
        '{%s:%d%s}%s',
        $config['host'],
        (int) $config['port'],
        $flags,
        $config['mailbox'] ?? 'INBOX'
    );
}

function portal_decode_mime_header(?string $value): string
{
    if ($value === null || $value === '') {
        return '';
    }

    $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

    if (is_string($decoded) && $decoded !== '') {
        return $decoded;
    }

    if (function_exists('imap_mime_header_decode')) {
        $parts = imap_mime_header_decode($value);
        $text = '';

        foreach ($parts as $part) {
            $charset = strtoupper((string) ($part->charset ?? 'UTF-8'));
            $chunk = (string) ($part->text ?? '');
            $text .= $charset !== 'DEFAULT'
                ? @mb_convert_encoding($chunk, 'UTF-8', $charset)
                : $chunk;
        }

        return $text;
    }

    return $value;
}

function portal_extract_email_address(object $header): string
{
    if (!isset($header->from[0])) {
        return '';
    }

    $from = $header->from[0];
    $mailbox = strtolower((string) ($from->mailbox ?? ''));
    $host = strtolower((string) ($from->host ?? ''));

    return $mailbox !== '' && $host !== '' ? $mailbox . '@' . $host : '';
}

function portal_decode_imap_part(string $content, int $encoding): string
{
    return match ($encoding) {
        3 => base64_decode($content, true) ?: '',
        4 => quoted_printable_decode($content),
        default => $content,
    };
}

function portal_fetch_part_body($imap, int $messageNumber, string $partNumber, object $part): string
{
    $raw = $partNumber === ''
        ? (string) imap_body($imap, $messageNumber, FT_PEEK)
        : (string) imap_fetchbody($imap, $messageNumber, $partNumber, FT_PEEK);

    return portal_decode_imap_part($raw, (int) ($part->encoding ?? 0));
}

function portal_extract_body_from_structure($imap, int $messageNumber, object $structure, string $partNumber = ''): array
{
    $plain = '';
    $html = '';

    if ((int) ($structure->type ?? 0) === 0) {
        $content = portal_fetch_part_body($imap, $messageNumber, $partNumber, $structure);
        $subtype = strtoupper((string) ($structure->subtype ?? 'PLAIN'));

        if ($subtype === 'PLAIN') {
            $plain = $content;
        } elseif ($subtype === 'HTML') {
            $html = $content;
        }
    }

    if (!empty($structure->parts) && is_array($structure->parts)) {
        foreach ($structure->parts as $index => $part) {
            $nestedPartNumber = $partNumber === '' ? (string) ($index + 1) : $partNumber . '.' . ($index + 1);
            $nested = portal_extract_body_from_structure($imap, $messageNumber, $part, $nestedPartNumber);

            if ($plain === '' && $nested['plain'] !== '') {
                $plain = $nested['plain'];
            }

            if ($html === '' && $nested['html'] !== '') {
                $html = $nested['html'];
            }
        }
    }

    return [
        'plain' => $plain,
        'html' => $html,
    ];
}

function portal_extract_email_body($imap, int $messageNumber): string
{
    $structure = imap_fetchstructure($imap, $messageNumber);

    if (!$structure) {
        return trim((string) imap_body($imap, $messageNumber, FT_PEEK));
    }

    $parts = portal_extract_body_from_structure($imap, $messageNumber, $structure);
    $plain = trim((string) ($parts['plain'] ?? ''));

    if ($plain !== '') {
        return preg_replace('/\R{3,}/', PHP_EOL . PHP_EOL, $plain) ?? $plain;
    }

    $html = trim((string) ($parts['html'] ?? ''));
    if ($html === '') {
        return '';
    }

    $text = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    return preg_replace('/\R{3,}/', PHP_EOL . PHP_EOL, $text) ?? $text;
}

function portal_strip_email_reply_noise(string $body): string
{
    $body = preg_replace('/\R{3,}/', PHP_EOL . PHP_EOL, trim($body)) ?? trim($body);

    $patterns = [
        '/\ROn .+ wrote:\R.*/is',
        '/\REm .+ escreveu:\R.*/is',
        '/\RDe: .+\REnviado em: .*/is',
        '/\RFrom: .+\RSent: .*/is',
        '/\R_{5,}.*/s',
        '/\R-{5,}.*/s',
    ];

    foreach ($patterns as $pattern) {
        $body = preg_replace($pattern, '', $body) ?? $body;
    }

    return trim($body);
}

function portal_guess_priority_from_email(string $subject, string $body, string $fallback = 'normal'): string
{
    $haystack = mb_strtolower($subject . ' ' . $body);

    if (preg_match('/\b(critico|cr[ií]tico|severidade 1|sev1|produção parada|producao parada|indispon[ií]vel|fora do ar)\b/u', $haystack)) {
        return 'critical';
    }

    if (preg_match('/\b(alta|urgente|erro em produ[cç][aã]o|degrada[cç][aã]o|lentid[aã]o forte)\b/u', $haystack)) {
        return 'high';
    }

    if (preg_match('/\b(baixa|ajuste|d[uú]vida|informativo)\b/u', $haystack)) {
        return 'low';
    }

    return $fallback;
}

function portal_guess_category_from_email(string $subject, string $body, string $fallback = 'other'): string
{
    $haystack = mb_strtolower($subject . ' ' . $body);

    $rules = [
        'ai' => '/\b(ia|ai|llm|rag|embedding|embeddings|vector|chatbot|chatbots|agente|agentes|generativa|semantic search)\b/u',
        'data_pipeline' => '/\b(airflow|dbt|etl|elt|pipeline|pipelines|dag|kafka|cdc|ingest[aã]o|ingestion|orquestra[cç][aã]o)\b/u',
        'cloud' => '/\b(aws|oracle cloud|oci|gcp|azure|cloud|rds|s3|ec2|bucket|kubernetes|eks|vpc)\b/u',
        'dba' => '/\b(sql server|postgres|postgresql|oracle\b|mysql|mariadb|query|queries|index|indices|índice|backup|restore|replica[cç][aã]o|replication|tuning|performance|deadlock|bloqueio)\b/u',
        'governance' => '/\b(governan[cç]a|qualidade de dados|qualidade|cat[aá]logo|catalogo|linhagem|lineage|metadata|metadados|compliance|lgpd|auditoria)\b/u',
        'analytics' => '/\b(power bi|bi\b|dashboard|relat[oó]rio|relatorio|forecast|previs[aã]o|analytics|kpi|indicador)\b/u',
        'security' => '/\b(acesso|permiss[aã]o|permissao|role|roles|credential|credencial|seguran[cç]a|security|token|senha|auth)\b/u',
    ];

    foreach ($rules as $category => $pattern) {
        if (preg_match($pattern, $haystack)) {
            return $category;
        }
    }

    return $fallback;
}

function portal_guess_environment_from_email(string $subject, string $body): string
{
    $haystack = mb_strtolower($subject . ' ' . $body);
    $tags = [];

    $map = [
        'AWS' => '/\baws|rds|s3|ec2|eks\b/u',
        'OCI' => '/\boci|oracle cloud\b/u',
        'GCP' => '/\bgcp|bigquery|cloud run\b/u',
        'Oracle' => '/\boracle\b/u',
        'SQL Server' => '/\bsql server\b/u',
        'PostgreSQL' => '/\bpostgres|postgresql\b/u',
        'MySQL' => '/\bmysql|mariadb\b/u',
        'Airflow' => '/\bairflow|dag\b/u',
        'dbt' => '/\bdbt\b/u',
        'Kafka' => '/\bkafka\b/u',
        'Produção' => '/\bprodu[cç][aã]o|production|prod\b/u',
        'Homologação' => '/\bhomologa[cç][aã]o|staging|stage|qa\b/u',
    ];

    foreach ($map as $label => $pattern) {
        if (preg_match($pattern, $haystack)) {
            $tags[] = $label;
        }
    }

    if ($tags === []) {
        return 'Recebido por email';
    }

    return implode(' · ', array_slice($tags, 0, 4));
}

function portal_detect_ticket_id_from_subject(string $subject): ?string
{
    if (preg_match('/([A-F0-9]{8}-[A-F0-9]{4})/i', $subject, $matches)) {
        return strtoupper($matches[1]);
    }

    return null;
}

function portal_extract_email_attachments($imap, int $messageNumber): array
{
    $structure = imap_fetchstructure($imap, $messageNumber);

    if (!$structure || empty($structure->parts) || !is_array($structure->parts)) {
        return [];
    }

    $uploadDir = portal_upload_directory();
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('Não foi possível preparar a pasta de uploads do portal.');
    }

    $allowed = portal_allowed_image_mimes();
    $attachments = [];

    $walker = function ($part, string $partNumber) use (&$walker, $imap, $messageNumber, $allowed, $uploadDir, &$attachments): void {
        $isAttachment = false;
        $fileName = '';

        if (!empty($part->ifdisposition)) {
            $disposition = strtoupper((string) $part->disposition);
            $isAttachment = in_array($disposition, ['ATTACHMENT', 'INLINE'], true);
        }

        if (!empty($part->ifparameters)) {
            foreach ($part->parameters as $parameter) {
                $attribute = strtoupper((string) ($parameter->attribute ?? ''));
                if (in_array($attribute, ['NAME', 'FILENAME'], true)) {
                    $fileName = portal_decode_mime_header((string) ($parameter->value ?? ''));
                }
            }
        }

        if (!empty($part->ifdparameters)) {
            foreach ($part->dparameters as $parameter) {
                $attribute = strtoupper((string) ($parameter->attribute ?? ''));
                if (in_array($attribute, ['NAME', 'FILENAME'], true)) {
                    $fileName = portal_decode_mime_header((string) ($parameter->value ?? ''));
                }
            }
        }

        $mime = '';
        if ((int) ($part->type ?? 0) === 5) {
            $mime = 'image/' . strtolower((string) ($part->subtype ?? ''));
        } elseif ((int) ($part->type ?? 0) === 0) {
            $subtype = strtolower((string) ($part->subtype ?? ''));
            if (in_array($subtype, ['jpeg', 'jpg', 'png', 'gif', 'webp'], true)) {
                $mime = 'image/' . $subtype;
            }
        }

        if ($mime === 'image/jpg') {
            $mime = 'image/jpeg';
        }

        if ($isAttachment && $fileName !== '' && isset($allowed[$mime])) {
            $raw = (string) imap_fetchbody($imap, $messageNumber, $partNumber, FT_PEEK);
            $binary = portal_decode_imap_part($raw, (int) ($part->encoding ?? 0));

            if ($binary !== '') {
                $safeBase = preg_replace('/[^a-zA-Z0-9_-]+/', '-', pathinfo($fileName, PATHINFO_FILENAME)) ?: 'email-image';
                $extension = $allowed[$mime];
                $storedName = strtolower(date('YmdHis') . '-' . bin2hex(random_bytes(5)) . '-' . $safeBase . '.' . $extension);
                $destination = $uploadDir . '/' . $storedName;

                file_put_contents($destination, $binary);

                $attachments[] = [
                    'original_name' => $fileName,
                    'file_name' => $storedName,
                    'file_path' => 'uploads/tickets/' . $storedName,
                    'mime_type' => $mime,
                    'file_size' => filesize($destination) ?: strlen($binary),
                ];
            }
        }

        if (!empty($part->parts) && is_array($part->parts)) {
            foreach ($part->parts as $index => $child) {
                $childPartNumber = $partNumber . '.' . ($index + 1);
                $walker($child, $childPartNumber);
            }
        }
    };

    foreach ($structure->parts as $index => $part) {
        $walker($part, (string) ($index + 1));
    }

    return $attachments;
}

function portal_email_log_exists(PDO $pdo, string $messageId): bool
{
    if ($messageId === '') {
        return false;
    }

    return portal_fetch_one(
        $pdo,
        'SELECT id FROM ticket_email_messages WHERE message_id = :message_id LIMIT 1',
        ['message_id' => $messageId]
    ) !== null;
}

function portal_log_email_ingest(
    PDO $pdo,
    string $messageId,
    string $senderEmail,
    string $subject,
    string $actionType,
    ?int $ticketId,
    ?int $commentId,
    ?int $userId,
    string $notes = ''
): void {
    portal_execute(
        $pdo,
        'INSERT INTO ticket_email_messages
        (message_id, sender_email, email_subject, action_type, ticket_id, comment_id, user_id, processing_notes, created_at)
        VALUES
        (:message_id, :sender_email, :email_subject, :action_type, :ticket_id, :comment_id, :user_id, :processing_notes, NOW())',
        [
            'message_id' => $messageId,
            'sender_email' => $senderEmail,
            'email_subject' => $subject,
            'action_type' => $actionType,
            'ticket_id' => $ticketId,
            'comment_id' => $commentId,
            'user_id' => $userId,
            'processing_notes' => $notes,
        ]
    );
}

function portal_ingest_email_message(PDO $pdo, array $config, $imap, int $messageNumber): array
{
    $overviewList = imap_fetch_overview($imap, (string) $messageNumber, FT_UID) ?: imap_fetch_overview($imap, (string) $messageNumber, 0);
    $overview = is_array($overviewList) && isset($overviewList[0]) ? $overviewList[0] : null;
    $header = imap_headerinfo($imap, $messageNumber);

    if (!$overview || !$header) {
        return ['status' => 'ignored', 'message' => 'Mensagem sem cabeçalho utilizável.'];
    }

    $messageId = trim((string) ($overview->message_id ?? ''));
    $senderEmail = portal_extract_email_address($header);
    $subject = portal_decode_mime_header((string) ($overview->subject ?? 'Sem assunto'));
    $body = portal_strip_email_reply_noise(trim(portal_extract_email_body($imap, $messageNumber)));
    $attachments = portal_extract_email_attachments($imap, $messageNumber);

    if ($messageId !== '' && portal_email_log_exists($pdo, $messageId)) {
        return ['status' => 'skipped', 'message' => 'Email já processado anteriormente.'];
    }

    $user = portal_fetch_one(
        $pdo,
        'SELECT * FROM users WHERE email = :email AND is_active = 1 LIMIT 1',
        ['email' => $senderEmail]
    );

    if ($user === null) {
        if (!($config['create_unknown_clients'] ?? false)) {
            portal_log_email_ingest($pdo, $messageId, $senderEmail, $subject, 'ignored', null, null, null, 'Remetente sem cadastro no portal.');
            return ['status' => 'ignored', 'message' => 'Remetente sem cadastro no portal.'];
        }

        $temporaryPassword = bin2hex(random_bytes(8));
        portal_execute(
            $pdo,
            'INSERT INTO users
            (account_type, company_name, full_name, email, password_hash, is_active, created_at, updated_at)
            VALUES
            ("client", :company_name, :full_name, :email, :password_hash, 1, NOW(), NOW())',
            [
                'company_name' => $senderEmail,
                'full_name' => portal_decode_mime_header((string) ($header->fromaddress ?? $senderEmail)),
                'email' => $senderEmail,
                'password_hash' => password_hash($temporaryPassword, PASSWORD_DEFAULT),
            ]
        );

        $user = portal_fetch_one(
            $pdo,
            'SELECT * FROM users WHERE email = :email LIMIT 1',
            ['email' => $senderEmail]
        );
    }

    $existingPublicId = portal_detect_ticket_id_from_subject($subject);
    $priority = portal_guess_priority_from_email($subject, $body, (string) ($config['default_priority'] ?? 'normal'));
    $category = portal_guess_category_from_email($subject, $body, (string) ($config['default_category'] ?? 'other'));
    $environment = portal_guess_environment_from_email($subject, $body);

    if ($existingPublicId !== null) {
        $ticket = portal_fetch_one(
            $pdo,
            'SELECT * FROM tickets WHERE public_id = :public_id AND user_id = :user_id LIMIT 1',
            [
                'public_id' => $existingPublicId,
                'user_id' => (int) $user['id'],
            ]
        );

        if ($ticket !== null) {
            // Determinar novo status com base no status atual
            $currentStatus = (string) $ticket['status'];
            $newStatus = match ($currentStatus) {
                'closed'   => 'open',           // fechado → reabre automaticamente
                'resolved' => 'open',           // resolvido → reabre
                default    => $currentStatus,   // demais status não mudam
            };
            $isReopening = $newStatus !== $currentStatus;

            // Adicionar a mensagem do cliente
            portal_execute(
                $pdo,
                'INSERT INTO ticket_comments
                (ticket_id, user_id, author_name, author_role, body, is_internal, created_at)
                VALUES
                (:ticket_id, :user_id, :author_name, "client", :body, 0, NOW())',
                [
                    'ticket_id' => (int) $ticket['id'],
                    'user_id' => (int) $user['id'],
                    'author_name' => $user['full_name'],
                    'body' => $body !== '' ? $body : 'Atualização recebida por email.',
                ]
            );

            $commentId = (int) $pdo->lastInsertId();

            if ($attachments !== []) {
                portal_save_attachments($pdo, (int) $ticket['id'], $commentId, (int) $user['id'], $attachments);
            }

            // Atualizar status do chamado
            portal_execute(
                $pdo,
                'UPDATE tickets SET status = :status, updated_at = NOW() WHERE id = :id',
                ['status' => $newStatus, 'id' => (int) $ticket['id']]
            );

            // Se reabriu, adicionar nota interna automática
            if ($isReopening) {
                portal_execute(
                    $pdo,
                    'INSERT INTO ticket_comments
                    (ticket_id, user_id, author_name, author_role, body, is_internal, created_at)
                    VALUES
                    (:ticket_id, NULL, "Sistema", "system", :body, 1, NOW())',
                    [
                        'ticket_id' => (int) $ticket['id'],
                        'body' => 'Chamado reaberto automaticamente: o cliente enviou uma resposta por email. Para registrar novas horas, o atendente deve iniciar o timer manualmente.',
                    ]
                );
            }

            portal_log_email_ingest(
                $pdo,
                $messageId,
                $senderEmail,
                $subject,
                'comment',
                (int) $ticket['id'],
                $commentId,
                (int) $user['id'],
                'Atualização vinculada a chamado existente.' . ($isReopening ? ' Chamado reaberto automaticamente.' : '') . ' Imagens anexadas: ' . count($attachments) . '.'
            );

            return ['status' => 'comment', 'message' => 'Atualização adicionada ao chamado ' . $ticket['public_id'] . ($isReopening ? ' — chamado reaberto.' : '.') ];
        }
    }

    $ticketId = portal_public_id();
    $sla = portal_default_sla($pdo, $priority);
    $createdAt = (new DateTimeImmutable())->format('Y-m-d H:i:s');
    $dueAt = $sla !== null ? portal_due_at($createdAt, (int) $sla['resolution_hours']) : null;

    portal_execute(
        $pdo,
        'INSERT INTO tickets
        (public_id, user_id, subject, category, priority, status, environment, description, sla_policy_id, sla_due_at, created_at, updated_at)
        VALUES
        (:public_id, :user_id, :subject, :category, :priority, "open", :environment, :description, :sla_policy_id, :sla_due_at, :created_at, :updated_at)',
        [
            'public_id' => $ticketId,
            'user_id' => (int) $user['id'],
            'subject' => $subject !== '' ? $subject : 'Chamado aberto por email',
            'category' => $category,
            'priority' => $priority,
            'environment' => $environment,
            'description' => $body !== '' ? $body : 'Mensagem recebida por email sem corpo legível.',
            'sla_policy_id' => $sla['id'] ?? null,
            'sla_due_at' => $dueAt,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]
    );

    $ticketPk = (int) $pdo->lastInsertId();

    portal_execute(
        $pdo,
        'INSERT INTO ticket_comments
        (ticket_id, user_id, author_name, author_role, body, is_internal, created_at)
        VALUES
        (:ticket_id, :user_id, :author_name, "client", :body, 0, :created_at)',
        [
            'ticket_id' => $ticketPk,
            'user_id' => (int) $user['id'],
            'author_name' => $user['full_name'],
            'body' => $body !== '' ? $body : 'Mensagem recebida por email sem corpo legível.',
            'created_at' => $createdAt,
        ]
    );

    $commentId = (int) $pdo->lastInsertId();

    if ($attachments !== []) {
        portal_save_attachments($pdo, $ticketPk, $commentId, (int) $user['id'], $attachments);
    }

    portal_log_email_ingest(
        $pdo,
        $messageId,
        $senderEmail,
        $subject,
        'new_ticket',
        $ticketPk,
        $commentId,
        (int) $user['id'],
        'Chamado criado automaticamente por email. Categoria: ' . $category . '. Prioridade: ' . $priority . '. Imagens anexadas: ' . count($attachments) . '.'
    );

    return ['status' => 'new_ticket', 'message' => 'Chamado ' . $ticketId . ' criado a partir do email.'];
}
