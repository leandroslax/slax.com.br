<?php
declare(strict_types=1);

require __DIR__ . '/../inc/bootstrap.php';

$user = portal_require_admin();
portal_authorize(portal_admin_route_allowed(basename(__FILE__), $_SERVER['REQUEST_METHOD'] ?? 'GET'));
$editId = (int) ($_GET['edit'] ?? 0);
$editing = $editId > 0
    ? portal_fetch_one($pdo, 'SELECT * FROM sla_policies WHERE id = :id LIMIT 1', ['id' => $editId])
    : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    portal_verify_csrf();

    $slaId = (int) ($_POST['sla_id'] ?? 0);
    $name = trim((string) ($_POST['name'] ?? ''));
    $priority = (string) ($_POST['priority'] ?? 'normal');
    $responseHours = (int) ($_POST['response_hours'] ?? 0);
    $resolutionHours = (int) ($_POST['resolution_hours'] ?? 0);
    portal_authorize(isset(portal_priorities()[$priority]) && $resolutionHours >= $responseHours);
    $isDefault = isset($_POST['is_default']) ? 1 : 0;
    $isActive = isset($_POST['is_active']) ? 1 : 0;

    if ($name === '' || $responseHours <= 0 || $resolutionHours <= 0) {
        portal_flash('error', 'Preencha nome e tempos de SLA com valores válidos.');
        portal_redirect('./slas.php' . ($slaId > 0 ? '?edit=' . $slaId : ''));
    }

    if ($isDefault === 1) {
        portal_execute($pdo, 'UPDATE sla_policies SET is_default = 0 WHERE priority = :priority', ['priority' => $priority]);
    }

    if ($slaId > 0) {
        portal_execute(
            $pdo,
            'UPDATE sla_policies
             SET name = :name,
                 priority = :priority,
                 response_hours = :response_hours,
                 resolution_hours = :resolution_hours,
                 is_default = :is_default,
                 is_active = :is_active,
                 updated_at = NOW()
             WHERE id = :id',
            [
                'name' => $name,
                'priority' => $priority,
                'response_hours' => $responseHours,
                'resolution_hours' => $resolutionHours,
                'is_default' => $isDefault,
                'is_active' => $isActive,
                'id' => $slaId,
            ]
        );
        portal_flash('success', 'SLA atualizado com sucesso.');
    } else {
        portal_execute(
            $pdo,
            'INSERT INTO sla_policies
            (name, priority, response_hours, resolution_hours, is_default, is_active, created_at, updated_at)
            VALUES
            (:name, :priority, :response_hours, :resolution_hours, :is_default, :is_active, NOW(), NOW())',
            [
                'name' => $name,
                'priority' => $priority,
                'response_hours' => $responseHours,
                'resolution_hours' => $resolutionHours,
                'is_default' => $isDefault,
                'is_active' => $isActive,
            ]
        );
        portal_flash('success', 'SLA criado com sucesso.');
    }

    portal_redirect('./slas.php');
}

$slas = portal_fetch_all($pdo, 'SELECT * FROM sla_policies ORDER BY priority ASC, resolution_hours ASC');

portal_render_start('Políticas de SLA', [
    'app_shell' => true,
    'site_root' => '../..',
    'portal_root' => '..',
    'active' => '../admin/slas.php',
    'user' => $user,
]);
?>
          <div class="portal-page-head">
            <div>
              <p class="eyebrow">Parâmetros operacionais</p>
              <h1>SLAs por prioridade para resposta e resolução.</h1>
            </div>
          </div>

          <div class="portal-two-column">
            <section class="portal-section-card">
              <div class="portal-section-head">
                <div>
                  <h2><?= $editing ? 'Editar SLA' : 'Novo SLA' ?></h2>
                  <p>Defina prazos padrão por prioridade e mantenha a expectativa de atendimento explícita.</p>
                </div>
              </div>

              <form class="portal-form-card portal-form-inline" method="post" action="./slas.php">
                <?= portal_csrf_input() ?>
                <input type="hidden" name="sla_id" value="<?= portal_e((string) ($editing['id'] ?? 0)) ?>">

                <label class="field">
                  <span>Nome</span>
                  <input type="text" name="name" value="<?= portal_e($editing['name'] ?? '') ?>" required>
                </label>

                <label class="field">
                  <span>Prioridade</span>
                  <select name="priority">
                    <?php foreach (portal_priorities() as $key => $label): ?>
                      <option value="<?= portal_e($key) ?>" <?= ($editing['priority'] ?? 'normal') === $key ? 'selected' : '' ?>><?= portal_e($label) ?></option>
                    <?php endforeach; ?>
                  </select>
                </label>

                <label class="field">
                  <span>Resposta inicial (horas)</span>
                  <input type="number" name="response_hours" min="1" value="<?= portal_e((string) ($editing['response_hours'] ?? 2)) ?>" required>
                </label>

                <label class="field">
                  <span>Resolução prevista (horas)</span>
                  <input type="number" name="resolution_hours" min="1" value="<?= portal_e((string) ($editing['resolution_hours'] ?? 8)) ?>" required>
                </label>

                <label class="portal-check">
                  <input type="checkbox" name="is_default" value="1" <?= !isset($editing['is_default']) || (int) $editing['is_default'] === 1 ? 'checked' : '' ?>>
                  <span>Padrão para essa prioridade</span>
                </label>

                <label class="portal-check">
                  <input type="checkbox" name="is_active" value="1" <?= !isset($editing['is_active']) || (int) $editing['is_active'] === 1 ? 'checked' : '' ?>>
                  <span>SLA ativo</span>
                </label>

                <div class="portal-form-actions">
                  <button class="button primary" type="submit"><?= $editing ? 'Salvar SLA' : 'Criar SLA' ?></button>
                  <?php if ($editing): ?>
                    <a class="button secondary" href="./slas.php">Cancelar edição</a>
                  <?php endif; ?>
                </div>
              </form>
            </section>

            <section class="portal-section-card">
              <div class="portal-section-head">
                <div>
                  <h2>SLAs cadastrados</h2>
                  <p>Todos os tempos de resposta e resolução disponíveis para uso nos tickets.</p>
                </div>
              </div>

              <div class="portal-table-wrap">
                <div class="p-table-scroll">
                <table class="portal-table p-slas-table">
                  <thead>
                    <tr>
                      <th>Nome</th>
                      <th>Resposta</th>
                      <th>Resolução</th>
                      <th>Status</th>
                      <th></th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($slas as $sla): ?>
                      <tr>
                        <td>
                          <strong><?= portal_e($sla['name']) ?></strong>
                          <?php if ((int) $sla['is_default'] === 1): ?>
                            <div class="portal-muted">Padrão</div>
                          <?php endif; ?>
                        </td>
                        <td><?= (int) $sla['response_hours'] ?>h</td>
                        <td><?= (int) $sla['resolution_hours'] ?>h</td>
                        <td><span class="portal-badge status-<?= (int) $sla['is_active'] === 1 ? 'open' : 'closed' ?>"><?= (int) $sla['is_active'] === 1 ? 'Ativo' : 'Inativo' ?></span></td>
                        <td><a class="button tertiary" href="./slas.php?edit=<?= portal_e((string) $sla['id']) ?>">Editar</a></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
                </div>
              </div>
            </section>
          </div>
<?php portal_render_end(true); ?>
