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
    return (string) ($user['role'] ?? '');
}

/** Categorias de equipe do usuário logado como array de strings. */
function portal_user_team_categories(): array
{
    return portal_team_categories_for(portal_current_user() ?? []);
}

function portal_team_categories_for(array $user): array
{
    $values = $user['team_categories'] ?? [];
    if (is_string($values)) {
        $values = json_decode($values);
    }
    if (!is_array($values) || !array_is_list($values)) {
        return [];
    }
    foreach ($values as $value) {
        if (!is_string($value) || trim($value) === '') {
            return [];
        }
    }
    return $values;
}

function portal_known_identity(array $user): bool
{
    $id = $user['id'] ?? null;
    if ((!is_int($id) && !is_string($id)) || !filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        || (array_key_exists('is_active', $user) && !in_array($user['is_active'], [1, '1'], true))) {
        return false;
    }
    $type = $user['account_type'] ?? '';
    $role = $user['role'] ?? null;
    return $type === 'client' || ($type === 'admin' && is_string($role) && isset(portal_roles()[$role]));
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
    if (!portal_is_admin() || !portal_known_identity(portal_current_user() ?? [])) {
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
 *   [$scopeSql, $scopeParams] = portal_ticket_scope_sql('t');
 *   $sql .= $scopeSql;
 *   $params = array_merge($params, $scopeParams);
 *
 * @param string $alias  Alias da tabela tickets na query principal
 * @return array{0: string, 1: array}  [fragmento SQL, params PDO]
 */
function portal_ticket_scope_sql(string $alias = 't'): array
{
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $alias)) { throw new InvalidArgumentException('Alias inválido.'); }
    $user = portal_current_user() ?? [];
    if (!portal_known_identity($user)) {
        return [' AND 1 = 0', []];
    }
    $params = ['scope_uid' => (int) $user['id']];
    if ($user['account_type'] === 'client') {
        return [" AND {$alias}.user_id = :scope_uid", $params];
    }
    if (portal_global_ticket_role($user)) {
        return ['', []];
    }
    if (!in_array($user['role'], ['manager', 'coordinator', 'analyst'], true)) {
        return [' AND 1 = 0', []];
    }
    $assigned = "{$alias}.assigned_to = :scope_uid";
    $categories = portal_team_categories_for($user);
    if (!$categories) {
        return [" AND {$assigned}", $params];
    }
    $keys = [];
    foreach ($categories as $i => $category) {
        $keys[] = ":scope_cat{$i}";
        $params["scope_cat{$i}"] = $category;
    }
    $team = "BINARY {$alias}.category IN (" . implode(', ', $keys) . ')';
    if ($user['role'] === 'analyst') {
        $team = "({$alias}.assigned_to IS NULL AND {$team})";
    }
    return [" AND ({$assigned} OR {$team})", $params];
}

function portal_global_ticket_role(array $user): bool
{
    return ($user['account_type'] ?? '') === 'admin'
        && in_array($user['role'] ?? '', ['ceo', 'support', 'commercial'], true);
}

function portal_authorize(bool $allowed): void
{
    if (!$allowed) {
        $screen = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        if (function_exists('portal_abort_page') && in_array($screen, [
            'index.php','dashboard.php','tickets.php','new-ticket.php','ticket.php',
            'chat.php','agenda.php','clients.php','projects.php','project.php',
            'slas.php','reports.php','meu-relatorio.php','time-report.php','conhecimento.php','search.php',
        ], true)) {
            portal_abort_page(403, 'Acesso negado. Sua conta não tem permissão para esta página.');
        }
        http_response_code(403);
        exit('Acesso negado.');
    }
}

function portal_can_manage_account(string $type): bool
{
    return portal_can_register_clients() && ($type === 'client' || ($type === 'admin' && portal_is_ceo()));
}

function portal_valid_assignee(PDO $pdo, ?int $id): bool
{
    if ($id === null) {
        return true;
    }
    $target = portal_fetch_one($pdo,
        "SELECT id, account_type, role FROM users WHERE id = :id AND account_type = 'admin' AND is_active = 1 LOCK IN SHARE MODE",
        ['id' => $id]
    );
    return $target !== null && portal_known_identity($target);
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

    if ($user === null || !portal_known_identity($user) || !password_verify($password, $user['password_hash'])) {
        return false;
    }

    $_SESSION['portal_user'] = [
        'access_stamp'    => portal_access_stamp($user),
        'id'              => (int) $user['id'],
        'account_type'    => $user['account_type'],
        'role'            => $user['role'] ?? '',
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

    portal_authorize(portal_known_identity($user));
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
    if ($fresh === null || !portal_known_identity($fresh) || !isset($cached['access_stamp']) || !hash_equals($cached['access_stamp'], portal_access_stamp($fresh))) {
        portal_logout();
    }
}

/** Mirrors portal_ticket_scope_sql; all callers must supply an authoritative ticket. */
function portal_ticket_can_access(array $user, array $ticket): bool
{
    if (!portal_known_identity($user)) {
        return false;
    }
    $id = (int) $user['id'];
    if ($user['account_type'] === 'client') {
        return (int) ($ticket['user_id'] ?? 0) === $id;
    }
    if (portal_global_ticket_role($user)) {
        return true;
    }
    if (!in_array($user['role'], ['manager', 'coordinator', 'analyst'], true)) {
        return false;
    }
    if ((int) ($ticket['assigned_to'] ?? 0) === $id) {
        return true;
    }
    return in_array($ticket['category'] ?? '', portal_team_categories_for($user), true)
        && ($user['role'] !== 'analyst' || (array_key_exists('assigned_to', $ticket) && $ticket['assigned_to'] === null));
}

function portal_ticket_can_act(array $user, array $ticket, string $action): bool
{
    if (!portal_ticket_can_access($user, $ticket)) {
        return false;
    }
    $inactive = in_array($ticket['status'] ?? '', ['resolved', 'closed'], true) || portal_ticket_is_pending_closure($ticket);
    if ($user['account_type'] === 'admin') {
        if ($action === 'start_timer' && $inactive) {
            return false;
        }
        return in_array($action, ['update_meta', 'reply', 'assign', 'start_timer', 'stop_timer', 'bulk_update'], true);
    }
    return match ($action) {
        'reply' => !$inactive,
        'approve_closure', 'reject_closure' => in_array($ticket['status'] ?? '', ['resolved', 'waiting_client'], true) && portal_ticket_is_pending_closure($ticket),
        'reopen_ticket', 'csat' => ($ticket['status'] ?? '') === 'closed',
        default => false,
    };
}


/** Explicit server-side permissions for non-ticket administration. */
function portal_admin_route_allowed(string $route, string $method): bool
{
    $user=portal_current_user()??[];
    if(!portal_known_identity($user)||($user['account_type']??'')!=='admin'){return false;}
    if(!in_array($method,['GET','POST'],true)){return false;}
    return match($route){
        'clients.php'=>portal_can_register_clients(),
        'conhecimento.php'=>portal_global_ticket_role($user),
        'reveal-secret.php'=>portal_is_ceo()&&$method==='POST',
        'slas.php'=>$method==='GET'||portal_is_ceo(),
        'index.php','agenda.php','projects.php','project.php','reports.php','time-report.php','chat.php'=>$method==='GET',
        'ticket.php','tickets.php','new-ticket.php'=>true,
        default=>false,
    };
}
