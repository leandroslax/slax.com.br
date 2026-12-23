<?php
declare(strict_types=1);

// ─────────────────────────────────────────────────────────────────────────────
// Roles disponíveis para usuários internos (account_type = 'admin')
// ─────────────────────────────────────────────────────────────────────────────
function portal_roles(): array
{
    return [
        'ceo'         => 'CEO / Diretoria',
        'manager'     => 'Gerente de equipe',
        'coordinator' => 'Coordenador',
        'analyst'     => 'Analista',
        'commercial'  => 'Comercial',
        'support'     => 'Suporte',
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
// Sessão e identidade
// ─────────────────────────────────────────────────────────────────────────────
function portal_current_user(): ?array
{
    return $_SESSION['portal_user'] ?? null;
}

function portal_is_logged_in(): bool
{
    return portal_current_user() !== null;
}

function portal_is_admin(): bool
{
    $user = portal_current_user();
    return $user !== null && ($user['account_type'] ?? '') === 'admin';
}

// ─────────────────────────────────────────────────────────────────────────────
// Papel (role) do usuário logado
// ─────────────────────────────────────────────────────────────────────────────

/** Retorna o role do usuário logado ('ceo', 'manager', etc.) ou '' se não admin. */
function portal_user_role(): string
{
    $user = portal_current_user();
    if ($user === null || ($user['account_type'] ?? '') !== 'admin') {
        return '';
    }
    return (string) ($user['role'] ?? 'analyst');
}

/** Categorias de equipe do usuário logado como array de strings. */
function portal_user_team_categories(): array
{
    $user = portal_current_user();
    if ($user === null) {
        return [];
    }
    $raw = $user['team_categories'] ?? null;
    if ($raw === null || $raw === '') {
        return [];
    }
    if (is_array($raw)) {
        return $raw;
    }
    $decoded = json_decode((string) $raw, true);
    return is_array($decoded) ? $decoded : [];
}

function portal_is_ceo(): bool
{
    return portal_user_role() === 'ceo';
}

function portal_is_manager(): bool
{
    $r = portal_user_role();
    return $r === 'manager' || $r === 'coordinator';
}

function portal_is_analyst(): bool
{
    return portal_user_role() === 'analyst';
}

function portal_is_commercial(): bool
{
    return portal_user_role() === 'commercial';
}

/**
 * Verifica se o usuário logado pode cadastrar / editar clientes no módulo
 * Gestão do Conhecimento.  Permitido apenas para CEO e perfil Comercial.
 */
function portal_can_register_clients(): bool
{
    if (!portal_is_admin()) {
        return false;
    }
    $role = portal_user_role();
    return in_array($role, ['ceo', 'commercial'], true);
}

/**
 * Retorna fragmento SQL + params para limitar a visibilidade de chamados
 * conforme o papel do usuário logado.
 *
 * Uso:
 *   [$scopeSql, $scopeParams] = portal_ticket_scope_sql('t', $pdo);
 *   $sql .= $scopeSql;
 *   $params = array_merge($params, $scopeParams);
 *
 * @param string $alias  Alias da tabela tickets na query principal
 * @return array{0: string, 1: array}  [fragmento SQL, params PDO]
 */
function portal_ticket_scope_sql(string $alias = 't'): array
{
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $alias)) { throw new InvalidArgumentException('Alias inválido.'); }
    $role = portal_user_role();
    $user = portal_current_user();
    $userId = (int) ($user['id'] ?? 0);
    if ($userId < 1) { return [' AND 1 = 0', []]; }
    if (($user['account_type'] ?? '') === 'client') { return [" AND {$alias}.user_id = :scope_uid", ['scope_uid' => $userId]]; }
    if (($user['account_type'] ?? '') !== 'admin' || !isset(portal_roles()[$role])) { return [' AND 1 = 0', []]; }

    // CEO e support vêem tudo — sem cláusula adicional
    if (in_array($role, ['ceo', 'support', 'commercial'], true)) {
        return ['', []];
    }

    $categories = portal_user_team_categories();

    // Gerente / coordenador: vê chamados da(s) sua(s) categoria(s)/equipe
    // OU chamados atribuídos a ele diretamente
    if ($role === 'manager' || $role === 'coordinator') {
        if ($categories === []) {
            // Sem categorias definidas: vê só os seus
            return [
                " AND {$alias}.assigned_to = :scope_uid",
                ['scope_uid' => $userId],
            ];
        }

        $placeholders = implode(', ', array_map(fn($i) => ":scope_cat{$i}", array_keys($categories)));
        $params = ['scope_uid' => $userId];
        foreach ($categories as $i => $cat) {
            $params["scope_cat{$i}"] = $cat;
        }
        return [
            " AND ({$alias}.assigned_to = :scope_uid OR {$alias}.category IN ({$placeholders}))",
            $params,
        ];
    }

    // Analista: vê somente chamados atribuídos a ele OU da sua categoria (sem dono)
    // OU chamados em projetos vinculados a ele (implementado quando project_members existir)
    if ($role === 'analyst') {
        if ($categories === []) {
            // Sem categoria: só os atribuídos a ele
            return [
                " AND {$alias}.assigned_to = :scope_uid",
                ['scope_uid' => $userId],
            ];
        }

        $placeholders = implode(', ', array_map(fn($i) => ":scope_cat{$i}", array_keys($categories)));
        $params = ['scope_uid' => $userId];
        foreach ($categories as $i => $cat) {
            $params["scope_cat{$i}"] = $cat;
        }
        return [
            " AND ({$alias}.assigned_to = :scope_uid OR ({$alias}.assigned_to IS NULL AND {$alias}.category IN ({$placeholders})))",
            $params,
        ];
    }

    // Fallback seguro: só os próprios
    return [
        " AND {$alias}.assigned_to = :scope_uid",
        ['scope_uid' => $userId],
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
// Login / logout
// ─────────────────────────────────────────────────────────────────────────────
function portal_login(PDO $pdo, string $email, string $password): bool
{
    $user = portal_fetch_one(
        $pdo,
        'SELECT * FROM users WHERE email = :email AND is_active = 1 LIMIT 1',
        ['email' => mb_strtolower(trim($email))]
    );

    if ($user === null || !password_verify($password, $user['password_hash'])) {
        return false;
    }

    $_SESSION['portal_user'] = [
        'access_stamp'    => portal_access_stamp($user),
        'id'              => (int) $user['id'],
        'account_type'    => $user['account_type'],
        'role'            => $user['role'] ?? 'analyst',
        'team_categories' => $user['team_categories'] ?? null,
        'full_name'       => $user['full_name'],
        'company_name'    => $user['company_name'],
        'email'           => $user['email'],
    ];

    portal_execute(
        $pdo,
        'UPDATE users SET last_login_at = NOW() WHERE id = :id',
        ['id' => (int) $user['id']]
    );

    session_regenerate_id(true);

    return true;
}

function portal_logout(): void
{
    unset($_SESSION['portal_user']);
    session_regenerate_id(true);
}

// ─────────────────────────────────────────────────────────────────────────────
// Guards de acesso
// ─────────────────────────────────────────────────────────────────────────────
function portal_require_login(): array
{
    $user = portal_current_user();

    if ($user === null) {
        portal_flash('error', 'Faça login para acessar o portal do cliente.');
        portal_redirect(portal_base_url('/login.php'));
    }

    return $user;
}

function portal_require_admin(): array
{
    $user = portal_require_login();

    if (($user['account_type'] ?? '') !== 'admin') {
        portal_flash('error', 'Esta área é exclusiva para administradores.');
        portal_redirect(portal_base_url('/dashboard.php'));
    }

    return $user;
}

/**
 * Guard que verifica se o usuário logado tem um dos roles permitidos.
 * Redireciona com flash de erro caso contrário.
 *
 * Exemplo: portal_require_role(['ceo', 'commercial']);
 *
 * @param string[] $allowedRoles
 */
function portal_require_role(array $allowedRoles): array
{
    $user = portal_require_admin();

    if (!in_array(portal_user_role(), $allowedRoles, true)) {
        portal_flash('error', 'Seu perfil não tem permissão para acessar esta funcionalidade.');
        portal_redirect(portal_base_url('/admin/index.php'));
    }

    return $user;
}


/** Changes to identity, role, team, activation or password invalidate existing sessions. */
function portal_access_stamp(array $user): string
{
    return hash('sha256', json_encode(array_intersect_key($user, array_flip(['id','account_type','role','team_categories','is_active','password_hash'])), JSON_THROW_ON_ERROR));
}

function portal_refresh_identity(PDO $pdo): void
{
    $cached = portal_current_user();
    if ($cached === null) { return; }
    $fresh = portal_fetch_one($pdo, 'SELECT * FROM users WHERE id = :id LIMIT 1', ['id' => (int) ($cached['id'] ?? 0)]);
    if ($fresh === null || (int) $fresh['is_active'] !== 1 || !isset($cached['access_stamp']) || !hash_equals($cached['access_stamp'], portal_access_stamp($fresh))) {
        portal_logout();
    }
}

/** Mirrors portal_ticket_scope_sql; all callers must supply an authoritative ticket. */
function portal_ticket_can_access(array $user, array $ticket): bool
{
    $id = (int) ($user['id'] ?? 0);
    if ($id < 1) { return false; }
    if (($user['account_type'] ?? '') === 'client') { return (int) ($ticket['user_id'] ?? 0) === $id; }
    $role = $user['role'] ?? '';
    if (($user['account_type'] ?? '') !== 'admin' || !isset(portal_roles()[$role])) { return false; }
    if (in_array($role, ['ceo','support','commercial'], true)) { return true; }
    if ((int) ($ticket['assigned_to'] ?? 0) === $id) { return true; }
    $categories = $user['team_categories'] ?? [];
    if (is_string($categories)) { $categories = json_decode($categories, true); }
    $matches = is_array($categories) && in_array($ticket['category'] ?? '', $categories, true);
    return $matches && ($role !== 'analyst' || empty($ticket['assigned_to']));
}
