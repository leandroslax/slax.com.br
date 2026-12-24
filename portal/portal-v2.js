/* ──────────────────────────────────────────────────────────────────────────
   SLAX Service Desk — Portal v2
   Interações do shell, fila de chamados, detalhe e composer.
   ────────────────────────────────────────────────────────────────────────── */
(function () {
  "use strict";

  const $ = (selector, scope) => (scope || document).querySelector(selector);
  const $$ = (selector, scope) => Array.from((scope || document).querySelectorAll(selector));
  const isMobile = () => window.matchMedia("(max-width: 1024px)").matches;

  /* ── Shell: sidebar recolhível e drawer mobile ────────────────────────── */
  (function initShell() {
    const shell = $("[data-portal-shell]");
    if (!shell) return;

    const desktopToggle = $("[data-portal-sidebar-toggle]");
    const mobileToggle = $("[data-portal-menu-toggle]");
    const scrim = $("[data-portal-scrim]");
    const main = $(".portal-shell-main", shell);
    const storageKey = "slax-portal-sidebar-collapsed";

    try {
      if (localStorage.getItem(storageKey) === "1" && !isMobile()) {
        shell.classList.add("is-sidebar-collapsed");
      }
    } catch (e) {
      /* localStorage indisponível */
    }

    if (desktopToggle) {
      desktopToggle.addEventListener("click", () => {
        if (isMobile()) {
          closeMobile();
          return;
        }
        const collapsed = shell.classList.toggle("is-sidebar-collapsed");
        try {
          localStorage.setItem(storageKey, collapsed ? "1" : "0");
        } catch (e) {
          /* ignore */
        }
      });
    }

    function openMobile() {
      shell.classList.add("is-sidebar-open");
      if (scrim) scrim.hidden = false;
      if (mobileToggle) mobileToggle.setAttribute("aria-expanded", "true");
      if (main) main.inert = true;
      desktopToggle?.focus();
      document.body.style.overflow = "hidden";
    }

    function closeMobile() {
      if (!shell.classList.contains("is-sidebar-open")) return;
      shell.classList.remove("is-sidebar-open");
      if (main) main.inert = false;
      if (isMobile()) mobileToggle?.focus();
      if (scrim) scrim.hidden = true;
      if (mobileToggle) mobileToggle.setAttribute("aria-expanded", "false");
      document.body.style.overflow = "";
    }

    if (mobileToggle) {
      mobileToggle.addEventListener("click", () => {
        if (shell.classList.contains("is-sidebar-open")) closeMobile();
        else openMobile();
      });
    }

    if (scrim) scrim.addEventListener("click", closeMobile);

    $$(".portal-sidebar a").forEach((link) => {
      link.addEventListener("click", () => {
        if (isMobile()) closeMobile();
      });
    });

    window.addEventListener("resize", () => {
      if (!isMobile()) closeMobile();
    });

    document.addEventListener("keydown", (event) => {
      if (event.key === "Escape") closeMobile();
    });
  })();

  /* ── Popovers (notificações, perfil) ──────────────────────────────────── */
  (function initPopovers() {
    const popovers = $$("[data-portal-popover]");
    if (!popovers.length) return;

    popovers.forEach((popover) => {
      popover.addEventListener("toggle", () => {
        if (!popover.open) return;
        popovers.forEach((other) => {
          if (other !== popover) other.open = false;
        });
      });
    });

    document.addEventListener("click", (event) => {
      if (event.target.closest("[data-portal-popover]")) return;
      popovers.forEach((popover) => {
        popover.open = false;
      });
    });

    document.addEventListener("keydown", (event) => {
      if (event.key !== "Escape") return;
      popovers.forEach((popover) => {
        if (popover.open && popover.contains(document.activeElement)) $("summary", popover)?.focus();
        popover.open = false;
      });
    });
  })();

  /* ── Busca global: atalho de teclado ──────────────────────────────────── */
  (function initSearchShortcut() {
    const input = $("[data-portal-search]");
    if (!input) return;

    document.addEventListener("keydown", (event) => {
      const isShortcut = (event.metaKey || event.ctrlKey) && event.key.toLowerCase() === "k";
      const isSlash = event.key === "/" && !/^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName) && !document.activeElement.isContentEditable;

      if ((isShortcut || isSlash) && input.getClientRects().length) {
        event.preventDefault();
        input.focus();
        input.select();
      }
    });
  })();

  /* ── Dismiss de alertas ───────────────────────────────────────────────── */
  (function initAlerts() {
    $$("[data-portal-dismiss]").forEach((button) => {
      button.addEventListener("click", () => {
        const alert = button.closest(".portal-alert");
        if (alert) alert.remove();
      });
    });
  })();

  /* ── Fila: seleção em massa e navegação por linha ─────────────────────── */
  (function initTicketTable() {
    $$("[data-row-link]").forEach((row) => {
      row.addEventListener("click", (event) => {
        if (event.target.closest("a, button, input, select, label, textarea")) return;
        const href = row.getAttribute("data-row-link");
        if (href) window.location.href = href;
      });
    });

    const table = $("[data-bulk-table]");
    if (!table) return;

    const bar = $("[data-bulk-bar]");
    const countEl = $("[data-bulk-count]");
    const selectAll = $("[data-bulk-all]");
    const items = $$("[data-bulk-item]", table);
    const clear = $("[data-bulk-clear]");
    const form = $("[data-bulk-form]");

    function selected() {
      return items.filter((item) => item.checked);
    }

    function sync() {
      const chosen = selected();
      items.forEach((item) => {
        const row = item.closest("tr");
        if (row) row.classList.toggle("is-selected", item.checked);
      });

      if (countEl) countEl.textContent = String(chosen.length);
      if (bar) bar.hidden = chosen.length === 0;
      if (selectAll) {
        selectAll.checked = chosen.length > 0 && chosen.length === items.length;
        selectAll.indeterminate = chosen.length > 0 && chosen.length < items.length;
      }
    }

    items.forEach((item) => item.addEventListener("change", sync));

    if (selectAll) {
      selectAll.addEventListener("change", () => {
        items.forEach((item) => {
          item.checked = selectAll.checked;
        });
        sync();
      });
    }

    if (clear) {
      clear.addEventListener("click", () => {
        items.forEach((item) => {
          item.checked = false;
        });
        if (selectAll) selectAll.checked = false;
        sync();
      });
    }

    if (form) {
      form.addEventListener("submit", (event) => {
        if (selected().length === 0) {
          event.preventDefault();
          return;
        }

        const status = form.querySelector('[name="bulk_status"]');
        const priority = form.querySelector('[name="bulk_priority"]');
        const assignee = form.querySelector('[name="bulk_assignee"]');
        const hasChange = [status, priority, assignee].some((field) => field && field.value !== "");
        if (!hasChange) {
          event.preventDefault();
          alert("Escolha ao menos uma alteração (status, prioridade ou responsável).");
        }
      });
    }

    sync();
  })();

  /* ── Detalhe: abas, composer e respostas rápidas ──────────────────────── */
  (function initTicketDetail() {
    const tabs = $$("[data-ticket-tab]");
    const panes = $$("[data-ticket-pane]");

    tabs.forEach((tab) => {
      tab.addEventListener("click", () => {
        const target = tab.getAttribute("data-ticket-tab");
        tabs.forEach((other) => {
          const active = other === tab;
          other.classList.toggle("is-active", active);
          other.setAttribute("aria-selected", active ? "true" : "false");
        });
        panes.forEach((pane) => {
          pane.hidden = pane.getAttribute("data-ticket-pane") !== target;
        });
      });
    });

    const composer = $("[data-composer]");
    if (composer) {
      const modes = $$("[data-composer-mode]", composer);
      const internalInput = $("[data-composer-internal]", composer);
      const textarea = $("textarea", composer);
      const hint = $("[data-composer-hint]", composer);

      modes.forEach((mode) => {
        mode.addEventListener("click", () => {
          const isInternal = mode.getAttribute("data-composer-mode") === "internal";
          modes.forEach((other) => other.classList.toggle("is-active", other === mode));
          if (internalInput) internalInput.checked = isInternal;
          if (textarea) {
            textarea.placeholder = isInternal
              ? "Registre um contexto interno. Esta mensagem não aparece para o cliente."
              : "Escreva a resposta que será enviada ao cliente…";
            textarea.focus();
          }
          if (hint) {
            hint.textContent = isInternal
              ? "Nota interna: visível somente para a equipe SLAX."
              : "Resposta pública: o cliente recebe uma notificação por email.";
            hint.classList.toggle("is-internal", isInternal);
          }
        });
      });

      const canned = $("[data-canned]", composer);
      if (canned) {
        canned.addEventListener("change", () => {
          const option = canned.options[canned.selectedIndex];
          const body = option ? option.getAttribute("data-body") : "";
          if (!body || !textarea) return;

          const context = composer.getAttribute("data-ticket-context") || "";
          const [client, ticket, analyst] = context.split("|");
          textarea.value = body
            .replaceAll("{{cliente}}", client || "cliente")
            .replaceAll("{{chamado}}", ticket || "chamado")
            .replaceAll("{{analista}}", analyst || "Equipe SLAX");
          textarea.focus();
          textarea.setSelectionRange(textarea.value.length, textarea.value.length);
          canned.selectedIndex = 0;
        });
      }

      const fileInput = $('input[type="file"]', composer);
      const fileLabel = $("[data-file-label]", composer);
      if (fileInput && fileLabel) {
        fileInput.addEventListener("change", () => {
          const count = fileInput.files ? fileInput.files.length : 0;
          fileLabel.textContent = count === 0 ? "Anexar" : count === 1 ? "1 arquivo" : `${count} arquivos`;
        });
      }
    }

    initSlaCountdown();
  })();

  /* ── SLA: atualiza contadores e barras ────────────────────────────────── */
  function initSlaCountdown() {
    const nodes = $$(".p-sla[data-deadline]");
    if (!nodes.length) return;

    function human(seconds) {
      seconds = Math.max(0, seconds);
      const days = Math.floor(seconds / 86400);
      const hours = Math.floor((seconds % 86400) / 3600);
      const minutes = Math.floor((seconds % 3600) / 60);
      if (days > 0) return `${days}d ${hours}h`;
      if (hours > 0) return `${hours}h ${minutes}m`;
      return `${Math.max(1, minutes)} min`;
    }

    function tick() {
      const now = Date.now();
      nodes.forEach((node) => {
        const status = node.getAttribute("data-status") || "";
        if (status === "resolved" || status === "closed") return;

        const deadline = new Date((node.getAttribute("data-deadline") || "").replace(" ", "T")).getTime();
        if (!deadline) return;

        const created = new Date((node.getAttribute("data-created") || "").replace(" ", "T")).getTime() || deadline - 4 * 3600000;
        const remaining = Math.round((deadline - now) / 1000);
        const windowSeconds = Math.max(60, (deadline - created) / 1000);
        const elapsed = Math.min(windowSeconds, Math.max(0, (now - created) / 1000));
        const percent = Math.round((elapsed / windowSeconds) * 100);
        const strong = $(".p-sla-top strong", node);
        const label = $(".p-sla-top span", node);
        const bar = $(".p-sla-bar span", node);

        node.classList.remove("is-ok", "is-warning", "is-overdue");
        if (remaining < 0) {
          node.classList.add("is-overdue");
          if (label) label.textContent = "Atrasado há";
          if (strong) strong.textContent = human(Math.abs(remaining));
        } else if (percent >= 75) {
          node.classList.add("is-warning");
          if (label) label.textContent = "Faltam";
          if (strong) strong.textContent = human(remaining);
        } else {
          node.classList.add("is-ok");
          if (label) label.textContent = "Restam";
          if (strong) strong.textContent = human(remaining);
        }
        if (bar) bar.style.width = `${Math.min(100, percent)}%`;
      });
    }

    tick();
    setInterval(tick, 60000);
  }

  /* ── Kanban: link na coluna e acessibilidade básica ───────────────────── */
  (function initKanban() {
    $$("[data-kanban-card]").forEach((card) => {
      card.addEventListener("click", (event) => {
        if (event.target.closest("a")) return;
        const href = card.getAttribute("data-kanban-card");
        if (href) window.location.href = href;
      });
    });
  })();

  /* ── Busca: limpar campo com Esc ──────────────────────────────────────── */
  (function initSearchEscape() {
    const input = $("[data-portal-search]");
    if (!input) return;
    input.addEventListener("keydown", (event) => {
      if (event.key === "Escape") {
        input.value = "";
        input.blur();
      }
    });
  })();
})();
