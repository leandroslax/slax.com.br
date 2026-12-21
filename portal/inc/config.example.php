<?php
/**
 * Exemplo de configuração do Portal SLAX.
 *
 * Na Hostinger, o arquivo real é portal/inc/config.php e NÃO deve ser
 * substituído pelo pacote de deploy. Use este exemplo apenas em uma
 * instalação nova: copie para config.php e preencha os valores.
 */

return [
    'app' => [
        'name' => 'SLAX AI Data Services',
        'timezone' => 'America/Sao_Paulo',
        'base_url' => '/portal',
        'support_email' => 'contato@slax.com.br',
        'knowledge_secret' => 'TROQUE_POR_UMA_CHAVE_ALEATORIA',
        'cron_token' => 'TROQUE_POR_UM_TOKEN_FORTE',
    ],

    'db' => [
        'host' => getenv('SLAX_DB_HOST') ?: 'localhost',
        'port' => getenv('SLAX_DB_PORT') ?: 3306,
        'name' => getenv('SLAX_DB_NAME') ?: 'SEU_BANCO',
        'user' => getenv('SLAX_DB_USER') ?: 'SEU_USUARIO',
        'pass' => getenv('SLAX_DB_PASS') ?: 'SUA_SENHA',
        'charset' => 'utf8mb4',
        'timezone' => '-03:00',
    ],

    'mail' => [
        'from_name' => 'SLAX AI Data Services',
        'from_email' => 'contato@slax.com.br',
        'support_recipient' => 'contato@slax.com.br',
    ],

    'inbound_email' => [
        'enabled' => false,
        'host' => 'imap.hostinger.com',
        'port' => 993,
        'encryption' => 'ssl',
        'mailbox' => 'INBOX',
        'username' => 'contato@slax.com.br',
        'password' => 'SUA_SENHA_DO_EMAIL',
        'mark_as_seen' => true,
        'create_unknown_clients' => false,
        'default_category' => 'outros',
        'default_priority' => 'normal',
    ],
];
