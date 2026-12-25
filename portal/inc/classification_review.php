<?php
declare(strict_types=1);

function classification_allowed(array $user,array $ticket): bool
{
    return classification_enabled() && isset($ticket['classification_revision'])
        && $user['account_type']==='admin' && in_array($user['role'],['analyst','ceo'],true)
        && portal_ticket_can_act($user,$ticket,'update_meta') && classification_live($ticket)
        && isset(portal_categories()[$ticket['category']],portal_priorities()[$ticket['priority']]);
}

function classification_lookup(PDO $db,array $ticket,bool $lock=false): ?array
{
    return portal_fetch_one($db,'SELECT * FROM classification_mock WHERE ticket_id=? AND tenant=? AND revision=?'
        .($lock?' FOR UPDATE':''),[$ticket['id'],$ticket['user_id'],$ticket['classification_revision']]);
}

// The detail handler holds the fresh identity and ticket locks after CSRF verification.
function classification_action(PDO $db,array $user,array $ticket,array $post): void
{
    portal_authorize($db->inTransaction() && classification_allowed($user,$ticket)
        && ($post['target']??null)===$ticket['public_id']
        && ($post['revision']??null)===(string)$ticket['classification_revision']);
    $action=$post['action'];
    if ($action==='mock_request') {
        portal_authorize(classification_enqueue($db,$ticket,(int)$user['id']));
        return;
    }
    $job=classification_lookup($db,$ticket,true);
    portal_authorize($job && $job['state']==='ready' && ($post['job']??null)===(string)$job['id']
        && in_array($action,['mock_accept','mock_edit','mock_reject'],true));
    $state=match($action) {
        'mock_accept'=>'accepted','mock_edit'=>'edited','mock_reject'=>'rejected'
    };
    $category=$ticket['category'];
    $priority=$ticket['priority'];
    if ($state!=='rejected') {
        $source=$state==='accepted'?$job:$post;
        $category=$source['category']??null;
        $priority=$source['priority']??null;
        portal_authorize(is_string($category) && is_string($priority)
            && isset(portal_categories()[$category],portal_priorities()[$priority])
            && ($user['role']==='ceo' || $category===$ticket['category']));
        portal_execute($db,'UPDATE tickets SET category=?,priority=?,updated_at=NOW() WHERE id=?',
            [$category,$priority,$ticket['id']]);
    }
    portal_execute($db,'UPDATE classification_mock SET state=?,reviewed_by=?,reviewed_at=NOW(),
        old_category=?,old_priority=?,new_category=?,new_priority=? WHERE id=?',
        [$state,$user['id'],$ticket['category'],$ticket['priority'],$category,$priority,$job['id']]);
}

function classification_panel(PDO $db,array $user,array $ticket): void
{
    if (!classification_allowed($user,$ticket)) return;
    try {
        $job=classification_lookup($db,$ticket);
        $reviews=portal_fetch_all($db,'SELECT state,reviewed_at,new_category,new_priority
            FROM classification_mock WHERE ticket_id=? AND tenant=? AND reviewed_at IS NOT NULL
            ORDER BY id DESC LIMIT 5',[$ticket['id'],$ticket['user_id']]);
    }
    catch (Throwable) { echo '<p role="alert">Classificação MOCK indisponível.</p>'; return; }
    $state=$job['state']??null;
    $canTransfer=$user['role']==='ceo';
    ?>
    <section class="p-side-card p-triage">
      <div class="p-side-card-head"><strong>Classificação MOCK</strong></div>
      <form method="post" class="p-property-form">
        <?= portal_csrf_input() ?>
        <input type="hidden" name="target" value="<?= portal_e($ticket['public_id']) ?>">
        <input type="hidden" name="revision" value="<?= (int)$ticket['classification_revision'] ?>">
        <?php if (!$job): ?>
          <button class="button secondary" name="action" value="mock_request">Solicitar análise MOCK</button>
        <?php elseif ($state==='ready'): ?>
          <input type="hidden" name="job" value="<?= (int)$job['id'] ?>">
          <p>Sugestão MOCK · <?= portal_e(portal_categories()[$job['category']]) ?> · <?= portal_e(portal_priorities()[$job['priority']]) ?></p>
          <p>Tema identificado por palavra-chave no assunto.
          <?= $job['priority']==='high'?'Há termo de impacto elevado.':'Sem termo de impacto elevado.' ?>
          Simulação sem estimativa de confiança. O SLA permanece igual.</p>
          <?php if ($canTransfer || $job['category']===$ticket['category']): ?>
            <button class="button primary" name="action" value="mock_accept">Aceitar sugestão</button>
          <?php else: ?><p>Somente o CEO pode mudar a categoria nesta revisão.</p><?php endif ?>
          <label>Categoria<select name="category">
            <?php foreach (portal_categories() as $key=>$label):
                if (!$canTransfer && $key!==$ticket['category']) continue; ?>
              <option value="<?= portal_e($key) ?>" <?= $key===$job['category']?'selected':'' ?>><?= portal_e($label) ?></option>
            <?php endforeach ?>
          </select></label>
          <label>Prioridade<select name="priority">
            <?php foreach (portal_priorities() as $key=>$label): ?>
              <option value="<?= portal_e($key) ?>" <?= $key===$job['priority']?'selected':'' ?>><?= portal_e($label) ?></option>
            <?php endforeach ?>
          </select></label>
          <button class="button secondary" name="action" value="mock_edit">Aplicar edição</button>
          <button class="button secondary" name="action" value="mock_reject">Rejeitar</button>
        <?php elseif ($state==='error'): ?><p role="alert">Erro na análise MOCK. Revise os dados do chamado manualmente.</p>
        <?php elseif ($state==='rejected'): ?><p role="status">Sugestão MOCK rejeitada.</p>
        <?php else: ?><p role="status">Análise MOCK pendente. Atualize a página para consultar o resultado.</p><?php endif ?>
      </form>
      <?php if ($reviews): ?>
        <details class="p-triage-history">
          <summary>Revisões anteriores (<?= count($reviews) ?>)</summary>
          <ul>
          <?php foreach ($reviews as $review): ?>
            <li><?= portal_e(['accepted'=>'Sugestão aceita','edited'=>'Sugestão editada','rejected'=>'Sugestão rejeitada'][$review['state']] ?? 'Revisão registrada') ?>
              · <?= portal_e(portal_format_datetime($review['reviewed_at'])) ?>
              · <?= portal_e(portal_categories()[$review['new_category']] ?? 'Categoria indisponível') ?>
              · <?= portal_e(portal_priorities()[$review['new_priority']] ?? 'Prioridade indisponível') ?></li>
          <?php endforeach ?>
          </ul>
        </details>
      <?php endif ?>
    </section>
    <?php
}
