<?php
declare(strict_types=1);

function portal_send_mail(array $config, string $to, string $subject, string $body, ?string $replyTo = null): bool
{
    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'From: ' . $config['from_name'] . ' <' . $config['from_email'] . '>',
    ];

    if ($replyTo !== null && $replyTo !== '') {
        $headers[] = 'Reply-To: ' . $replyTo;
    }

    return mail($to, $subject, $body, implode(PHP_EOL, $headers));
}
