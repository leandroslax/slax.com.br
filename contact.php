<?php
declare(strict_types=1);

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

$statusType = null;
$statusMessage = null;
$form = [
    'name' => '',
    'email' => '',
    'servico' => '',
    'subject' => '',
    'message' => '',
];

$services = [
    'dba' => 'DBA — Banco de Dados',
    'data' => 'Engenharia de Dados',
    'ai' => 'Engenharia de IA',
    'dba-data' => 'DBA + Engenharia de Dados',
    'data-ai' => 'Dados + Engenharia de IA',
    'dba-ai' => 'DBA + Engenharia de IA',
    'dba-data-ai' => 'DBA + Dados + IA',
    'diagnostico' => 'Diagnóstico / não sei',
];

$serviceOptions = array_values($services);

$requestedService = strtolower(trim((string) ($_GET['servico'] ?? '')));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $form['name'] = trim((string) ($_POST['name'] ?? ''));
    $form['email'] = trim((string) ($_POST['email'] ?? ''));
    $form['servico'] = trim((string) ($_POST['servico'] ?? ''));
    $form['subject'] = trim((string) ($_POST['subject'] ?? ''));
    $form['message'] = trim((string) ($_POST['message'] ?? ''));

    $form['subject'] = mb_substr($form['subject'], 0, 160);
    $form['message'] = mb_substr($form['message'], 0, 5000);
    $website = trim((string) ($_POST['website'] ?? ''));

    if ($website !== '') {
        $statusType = 'error';
        $statusMessage = 'Não foi possível processar o envio.';
    } elseif ($form['subject'] === '' || $form['message'] === '') {
        $statusType = 'error';
        $statusMessage = 'Preencha pelo menos o assunto e a mensagem antes de enviar.';
    } elseif ($form['email'] !== '' && !filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $statusType = 'error';
        $statusMessage = 'Informe um email válido para retorno ou deixe esse campo em branco.';
    } else {
        $recipient = 'contato@slax.com.br';
        $safeSubject = str_replace(["\r", "\n", "%0a", "%0d"], ' ', $form['subject']);
        $mailSubject = 'Novo contato pelo site - ' . $safeSubject;

        $lines = [
            'Novo contato enviado pelo site da Slax Data Services.',
            '',
            'Nome: ' . ($form['name'] !== '' ? $form['name'] : 'Não informado'),
            'Email: ' . ($form['email'] !== '' ? $form['email'] : 'Não informado'),
            'Serviço de interesse: ' . ($form['servico'] !== '' ? $form['servico'] : 'Não informado'),
            'Assunto: ' . $form['subject'],
            '',
            'Mensagem:',
            $form['message'],
        ];

        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'From: Slax Data Services <contato@slax.com.br>',
        ];

        if ($form['email'] !== '') {
            $headers[] = 'Reply-To: ' . $form['email'];
        }

        $sent = mail(
            $recipient,
            $mailSubject,
            implode(PHP_EOL, $lines),
            implode(PHP_EOL, $headers)
        );

        if ($sent) {
            $statusType = 'success';
            $statusMessage = 'Mensagem enviada com sucesso. Em breve a Slax retorna o contato.';
            $form = [
                'name' => '',
                'email' => '',
                'servico' => '',
                'subject' => '',
                'message' => '',
            ];
        } else {
            $statusType = 'error';
            $statusMessage = 'O servidor não conseguiu enviar o email agora. Verifique a configuração de email da hospedagem e tente novamente.';
        }
    }
} elseif (isset($services[$requestedService])) {
    $form['servico'] = $services[$requestedService];

    $subjects = [
        'dba' => 'DBA — banco de dados',
        'data' => 'Engenharia de dados — projeto',
        'ai' => 'Engenharia de IA — projeto',
        'dba-data' => 'DBA + Engenharia de Dados — projeto',
        'data-ai' => 'Dados + Engenharia de IA — projeto',
        'dba-ai' => 'DBA + Engenharia de IA — projeto',
        'dba-data-ai' => 'DBA + Dados + IA — projeto',
        'diagnostico' => 'Diagnóstico — definição de escopo',
    ];
    $form['subject'] = $subjects[$requestedService] ?? '';
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Contato | SLAX AI Data Services — DBA, Engenharia de Dados e IA</title>
    <meta
      name="description"
      content="Fale com a Slax sobre Administração de Banco de Dados, Engenharia de Dados ou Engenharia de Inteligência Artificial. Serviços independentes ou integrados, conforme a necessidade da sua empresa."
    />
    <meta name="robots" content="index, follow" />
    <meta name="color-scheme" content="light" />
    <meta name="theme-color" content="#071a2e" />
    <link rel="canonical" href="https://slax.com.br/contact.php" />

    <link rel="icon" type="image/png" href="./favicon-slax.png?v=3" />
    <link rel="shortcut icon" type="image/png" href="./favicon-slax.png?v=3" />
    <link rel="apple-touch-icon" href="./favicon-slax.png?v=3" />

    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link
      href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Space+Grotesk:wght@500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap"
      rel="stylesheet"
    />
    <link rel="stylesheet" href="./styles.css?v=20261112b" />

    <script>
      document.documentElement.classList.add("js");
      window.setTimeout(function () {
        if (!document.documentElement.hasAttribute("data-reveal-ready")) {
          document.documentElement.classList.remove("js");
        }
      }, 3000);
    </script>
  </head>

  <body>
    <a class="skip-link" href="#main">Ir para o conteúdo</a>

    <header class="site-header" id="topo">
      <div class="container header-inner">
        <a class="brand" href="./index.html#inicio" aria-label="SLAX AI Data Services — início">
          <picture>
            <source srcset="./logo-slax-wordmark.webp" type="image/webp" />
            <img
              src="./logo-slax-wordmark.png"
              alt="SLAX AI Data Services"
              width="520"
              height="166"
            />
          </picture>
        </a>

        <nav class="site-nav" id="primary-nav" aria-label="Navegação principal">
          <a href="./index.html#servicos">Serviços</a>
          <a href="./index.html#como-contratar">Como contratar</a>
          <a href="./index.html#arquitetura">Arquitetura</a>
          <a href="./index.html#diferenciais">Diferenciais</a>
          <a href="./index.html#faq">FAQ</a>
          <a class="nav-portal" href="./portal/login.php">Portal do cliente</a>
          <div class="nav-meta">
            <span>DBA · DATA ENGINEERING · AI ENGINEERING</span>
            <a href="mailto:contato@slax.com.br">contato@slax.com.br</a>
          </div>
          <a class="nav-mobile-cta" href="./contact.php?servico=diagnostico">Solicitar diagnóstico</a>
        </nav>

        <div class="header-actions">
          <a class="btn btn-primary btn-sm header-cta" href="./contact.php?servico=diagnostico">
            Solicitar diagnóstico
            <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M4 10h11M11 5l5 5-5 5" /></svg>
          </a>
          <button
            class="nav-toggle"
            type="button"
            aria-expanded="false"
            aria-controls="primary-nav"
            aria-label="Abrir menu de navegação"
          >
            <span></span>
            <span></span>
          </button>
        </div>
      </div>
    </header>

    <main id="main">
      <section class="contact-page">
        <div class="container contact-grid">
          <div class="contact-copy">
            <p class="badge">
              <span class="badge-dot" aria-hidden="true"></span>
              Fale com a Slax
            </p>
            <h1>Vamos falar sobre o seu desafio.</h1>
            <p class="hero-lead">
              Descreva o ambiente, o desafio ou o objetivo. Você pode contratar uma
              especialidade ou combinar frentes — a mensagem vai direto para
              <strong>contato@slax.com.br</strong>.
            </p>

            <div class="contact-quick" aria-label="Atalhos por serviço">
              <a href="./contact.php?servico=dba">DBA</a>
              <a href="./contact.php?servico=data">Engenharia de Dados</a>
              <a href="./contact.php?servico=ai">Engenharia de IA</a>
              <a href="./contact.php?servico=diagnostico">Diagnóstico</a>
            </div>

            <div class="contact-direct">
              <span>Email principal</span>
              <strong>contato@slax.com.br</strong>
              <p>Canal para novos projetos, dúvidas técnicas e conversas iniciais.</p>
            </div>

            <div class="contact-steps">
              <p class="contact-steps-title">Como funciona</p>
              <ol>
                <li>
                  <span>01</span>
                  <div>
                    <strong>Você conta o contexto</strong>
                    <p>Desafio, ambiente e, se já souber, a especialidade.</p>
                  </div>
                </li>
                <li>
                  <span>02</span>
                  <div>
                    <strong>Retornamos com os próximos passos</strong>
                    <p>Perguntas objetivas e um caminho técnico.</p>
                  </div>
                </li>
                <li>
                  <span>03</span>
                  <div>
                    <strong>Definimos escopo e proposta</strong>
                    <p>Diagnóstico ou proposta, conforme a necessidade.</p>
                  </div>
                </li>
              </ol>
            </div>
          </div>

          <div class="contact-form-card">
            <?php if ($statusMessage !== null): ?>
              <div class="form-alert form-alert-<?= h($statusType ?? 'info') ?>">
                <?= h($statusMessage) ?>
              </div>
            <?php endif; ?>

            <form class="contact-form" method="post" action="./contact.php" novalidate>
              <input class="hp-field" type="text" name="website" tabindex="-1" autocomplete="off" />

              <div class="form-row">
                <label class="field">
                  <span>Nome</span>
                  <input
                    type="text"
                    name="name"
                    placeholder="Seu nome"
                    autocomplete="name"
                    value="<?= h($form['name']) ?>"
                  />
                </label>

                <label class="field">
                  <span>Email para retorno</span>
                  <input
                    type="email"
                    name="email"
                    placeholder="voce@empresa.com.br"
                    autocomplete="email"
                    value="<?= h($form['email']) ?>"
                  />
                </label>
              </div>

              <label class="field">
                <span>Serviço de interesse</span>
                <select name="servico">
                  <option value="">Selecione uma opção</option>
                  <?php foreach ($serviceOptions as $option): ?>
                    <option value="<?= h($option) ?>" <?= $form['servico'] === $option ? 'selected' : '' ?>><?= h($option) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>

              <label class="field">
                <span>Assunto</span>
                <input
                  type="text"
                  name="subject"
                  placeholder="Ex.: banco lento, pipeline de dados, agente de IA"
                  value="<?= h($form['subject']) ?>"
                  maxlength="160"
                  required
                />
              </label>

              <label class="field">
                <span>Mensagem</span>
                <textarea
                  name="message"
                  rows="7"
                  placeholder="Conte o contexto: ambiente, desafio, objetivo e, se souber, a especialidade."
                  maxlength="5000"
                  required
                ><?= h($form['message']) ?></textarea>
              </label>

              <button class="btn btn-primary" type="submit">
                Enviar mensagem
                <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M4 10h11M11 5l5 5-5 5" /></svg>
              </button>

              <p class="form-note">
                Seus dados são usados apenas para responder a este contato, conforme a LGPD.
              </p>
            </form>
          </div>
        </div>
      </section>
    </main>

    <footer class="site-footer">
      <div class="container footer-main">
        <div class="footer-brand">
          <picture>
            <source srcset="./logo-slax-wordmark.webp" type="image/webp" />
            <img
              src="./logo-slax-wordmark.png"
              alt="SLAX AI Data Services"
              width="520"
              height="166"
            />
          </picture>
          <p>
            Administração de Banco de Dados, Engenharia de Dados e Engenharia de IA. Serviços
            independentes ou integrados, conforme a necessidade da sua empresa.
          </p>
        </div>

        <div class="footer-cols">
          <div>
            <span class="footer-title">Serviços</span>
            <a href="./index.html#dba">Administração de Banco de Dados</a>
            <a href="./index.html#data-engineer">Engenharia de Dados</a>
            <a href="./index.html#ai-engineer">Engenharia de Inteligência Artificial</a>
            <a href="./index.html#como-contratar">Como contratar</a>
            <a href="./index.html#arquitetura">Arquitetura e integração</a>
          </div>
          <div>
            <span class="footer-title">Empresa</span>
            <a href="./index.html#quem-somos">Quem somos</a>
            <a href="./index.html#diferenciais">Diferenciais</a>
            <a href="./index.html#processo">Processo</a>
            <a href="./index.html#faq">FAQ</a>
          </div>
          <div>
            <span class="footer-title">Contato</span>
            <a href="mailto:contato@slax.com.br">contato@slax.com.br</a>
            <a href="./portal/login.php">Portal do cliente</a>
            <span class="footer-muted">Atendimento remoto · Brasil</span>
          </div>
        </div>
      </div>

      <div class="container footer-bottom">
        <p>© <span id="year">2026</span> SLAX AI Data Services. Todos os direitos reservados.</p>
        <a href="#topo">Voltar ao topo ↑</a>
      </div>
    </footer>

    <script src="./script.js?v=20261112b"></script>
  </body>
</html>
