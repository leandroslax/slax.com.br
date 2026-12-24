<?php
declare(strict_types=1);

function portal_ticket_is_pending_closure(array $ticket): bool
{
    return (string) ($ticket['closure_decision'] ?? 'none') === 'pending';
}

function portal_ticket_status_label(array $ticket): string
{
    $status = (string) ($ticket['status'] ?? '');
    $closureDecision = (string) ($ticket['closure_decision'] ?? 'none');

    if ($status === 'resolved' || ($status === 'waiting_client' && $closureDecision === 'pending')) {
        return 'Aguardando aprovação do cliente';
    }

    if ($status === 'closed' && $closureDecision === 'auto_closed') {
        return 'Fechado automaticamente';
    }

    return portal_badge_label(portal_statuses(), $status);
}

function portal_deadline_timer(?string $dueAt): array
{
    if ($dueAt === null || $dueAt === '') {
        return [
            'label' => 'Sem prazo',
            'state' => 'none',
            'seconds' => null,
        ];
    }

    try {
        $deadline = new DateTimeImmutable($dueAt);
    } catch (Throwable $exception) {
        return [
            'label' => 'Sem prazo',
            'state' => 'none',
            'seconds' => null,
        ];
    }

    $now = new DateTimeImmutable('now');
    $diffSeconds = $deadline->getTimestamp() - $now->getTimestamp();
    $state = $diffSeconds >= 0 ? 'running' : 'overdue';

    return [
        'label' => portal_format_duration(abs($diffSeconds)) . ($diffSeconds >= 0 ? ' restantes' : ' em atraso'),
        'state' => $state,
        'seconds' => $diffSeconds,
    ];
}

function portal_default_closure_note(array $ticket): string
{
    $subject = trim((string) ($ticket['subject'] ?? ''));
    $environment = trim((string) ($ticket['environment'] ?? ''));
    $company = trim((string) ($ticket['company_name'] ?? ''));

    $contextLine = $environment !== '' ? 'Ambiente tratado: ' . $environment . '.' : 'Ambiente tratado conforme contexto do chamado.';
    $subjectLine = $subject !== '' ? 'Atuação concluída para: ' . $subject . '.' : 'Atuação técnica concluída conforme escopo registrado.';
    $companyLine = $company !== '' ? 'Cliente: ' . $company . '.' : 'Cliente validará o encerramento pelo portal.';

    return implode("\n", [
        'Prezados,',
        '',
        'Concluímos a atuação técnica deste chamado e deixamos abaixo um resumo para sua validação:',
        '',
        '- ' . $subjectLine,
        '- ' . $contextLine,
        '- Validamos a estabilização inicial do atendimento e não identificamos novas pendências bloqueantes neste momento.',
        '',
        'Pedimos, por gentileza, que validem este encerramento no portal.',
        'Caso não haja manifestação em até 3 horas, o ticket será encerrado automaticamente.',
        'Se necessário, o chamado poderá ser reaberto pelo próprio cliente para continuidade do atendimento.',
        '',
        $companyLine,
        '',
        'Ficamos à disposição.',
        'Equipe Slax Data Services',
    ]);
}

function portal_request_ticket_closure(PDO $pdo, array $ticket, array $actor, string $closureNote): void
{
    $note = trim($closureNote);
    if ($note === '') {
        $note = portal_default_closure_note($ticket);
    }

    if ($note === '') {
        throw new RuntimeException('Informe uma nota de encerramento antes de enviar para aprovação do cliente.');
    }

    portal_stop_open_entries($pdo, (int) $ticket['id'], 'Encerramento solicitado: ' . $note);

    portal_execute(
        $pdo,
        'UPDATE tickets
         SET status = "resolved",
             closure_note = :closure_note,
             closure_requested_at = NOW(),
             closure_due_at = DATE_ADD(NOW(), INTERVAL 3 HOUR),
             closure_decision = "pending",
             closed_at = NULL,
             updated_at = NOW()
         WHERE id = :id',
        [
            'closure_note' => $note,
            'id' => (int) $ticket['id'],
        ]
    );

    portal_execute(
        $pdo,
        'INSERT INTO ticket_comments
        (ticket_id, user_id, author_name, author_role, body, is_internal, created_at)
        VALUES
        (:ticket_id, :user_id, :author_name, "admin", :body, 0, NOW())',
        [
            'ticket_id' => (int) $ticket['id'],
            'user_id' => (int) $actor['id'],
            'author_name' => (string) $actor['full_name'],
            'body' => "Encerramento proposto pela Slax:\n\n" . $note . "\n\nSe não houver reprovação em até 3 horas, o chamado será fechado automaticamente.",
        ]
    );

    portal_execute(
        $pdo,
        'INSERT INTO ticket_comments
        (ticket_id, user_id, author_name, author_role, body, is_internal, created_at)
        VALUES
        (:ticket_id, :user_id, "Sistema", "system", :body, 1, NOW())',
        [
            'ticket_id' => (int) $ticket['id'],
            'user_id' => (int) $actor['id'],
            'body' => 'Encerramento enviado para aprovação do cliente com prazo automático de 3 horas.',
        ]
    );
    service_message($pdo,(int)$ticket['id'],$actor,'closure');
    service_change($pdo,(int)$ticket['id'],'resolved',(int)$actor['id']);
}

function portal_approve_ticket_closure(PDO $pdo, array $ticket, array $actor): void
{
    portal_execute(
        $pdo,
        'UPDATE tickets
         SET status = "closed",
             closure_decision = "approved",
             closed_at = NOW(),
             updated_at = NOW()
         WHERE id = :id',
        ['id' => (int) $ticket['id']]
    );

    portal_execute(
        $pdo,
        'INSERT INTO ticket_comments
        (ticket_id, user_id, author_name, author_role, body, is_internal, created_at)
        VALUES
        (:ticket_id, :user_id, :author_name, "client", :body, 0, NOW())',
        [
            'ticket_id' => (int) $ticket['id'],
            'user_id' => (int) $actor['id'],
            'author_name' => (string) $actor['full_name'],
            'body' => 'Cliente aprovou o encerramento do chamado.',
        ]
    );
    service_change($pdo,(int)$ticket['id'],'closed',(int)$actor['id']);
}

function portal_reject_ticket_closure(PDO $pdo, array $ticket, array $actor, string $reason): void
{
    $body = trim($reason);
    if ($body === '') {
        throw new RuntimeException('Informe o motivo para não aprovar o encerramento.');
    }

    portal_execute(
        $pdo,
        'UPDATE tickets
         SET status = "in_progress",
             closure_decision = "rejected",
             closure_due_at = NULL,
             closure_requested_at = NULL,
             updated_at = NOW()
         WHERE id = :id',
        ['id' => (int) $ticket['id']]
    );

    portal_execute(
        $pdo,
        'INSERT INTO ticket_comments
        (ticket_id, user_id, author_name, author_role, body, is_internal, created_at)
        VALUES
        (:ticket_id, :user_id, :author_name, "client", :body, 0, NOW())',
        [
            'ticket_id' => (int) $ticket['id'],
            'user_id' => (int) $actor['id'],
            'author_name' => (string) $actor['full_name'],
            'body' => "Cliente não aprovou o encerramento:\n\n" . $body,
        ]
    );
    service_change($pdo,(int)$ticket['id'],'in_progress',(int)$actor['id']);
}

function portal_auto_close_due_tickets(PDO $pdo, array $mailConfig = []): int
{
    $tickets = portal_fetch_all(
        $pdo,
        'SELECT t.id, t.public_id, t.subject, t.user_id, t.closure_due_at, u.email, u.full_name
         FROM tickets t
         INNER JOIN users u ON u.id = t.user_id
         WHERE t.status = "resolved"
           AND t.closure_decision = "pending"
           AND t.closure_due_at IS NOT NULL
           AND t.closure_due_at <= NOW()'
    );

    $closed = 0;
    foreach ($tickets as $ticket) {
        $pdo->beginTransaction();
        try {
            $update = $pdo->prepare('UPDATE tickets SET status="closed", closure_decision="auto_closed",
                closed_at=NOW(), updated_at=NOW()
                WHERE id=:id AND status="resolved" AND closure_decision="pending" AND closure_due_at<=NOW()');
            $update->execute(['id' => (int) $ticket['id']]);
            if ($update->rowCount() !== 1) {
                $pdo->rollBack();
                continue;
            }
            portal_execute(
                $pdo,
                'INSERT INTO ticket_comments
                (ticket_id, user_id, author_name, author_role, body, is_internal, created_at)
                VALUES
                (:ticket_id, :user_id, "Sistema", "system", :body, 0, NOW())',
                [
                    'ticket_id' => (int) $ticket['id'],
                    'user_id' => (int) $ticket['user_id'],
                    'body' => 'Chamado fechado automaticamente após 3 horas sem reprovação do cliente.',
                ]
            );

            service_change($pdo,(int)$ticket['id'],'closed',null);
            $pdo->commit();
            $closed++;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $error;
        }

        if (($mailConfig['from_email'] ?? '') !== '') {
            portal_send_mail(
                $mailConfig,
                (string) $ticket['email'],
                '[Portal Slax] Chamado fechado automaticamente ' . $ticket['public_id'],
                implode(PHP_EOL, [
                    'Seu chamado foi encerrado automaticamente após o prazo de validação.',
                    '',
                    'Chamado: ' . $ticket['public_id'],
                    'Assunto: ' . $ticket['subject'],
                    'Regra aplicada: 3 horas sem reprovação do encerramento.',
                ])
            );
        }
    }

    return $closed;
}
