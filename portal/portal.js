(function initPortalTimerLive() {
  const nodes = document.querySelectorAll(".portal-timer-live[data-started]");
  if (!nodes.length) return;

  function formatElapsed(seconds) {
    const total = Math.max(0, Math.floor(seconds));
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const secs = total % 60;

    if (hours > 0) {
      return `${hours}h ${String(minutes).padStart(2, "0")}m ${String(secs).padStart(2, "0")}s`;
    }
    if (minutes > 0) {
      return `${minutes}m ${String(secs).padStart(2, "0")}s`;
    }
    return `${secs}s`;
  }

  function updateTimers() {
    const now = Date.now();
    nodes.forEach((node) => {
      const raw = node.dataset.started;
      if (!raw) return;
      // MySQL datetime format: "YYYY-MM-DD HH:MM:SS" — replace space with T for ISO parsing
      const started = new Date(raw.replace(" ", "T"));
      if (Number.isNaN(started.getTime())) return;
      const elapsed = Math.floor((now - started.getTime()) / 1000);
      node.textContent = formatElapsed(elapsed);
    });
  }

  updateTimers();
  window.setInterval(updateTimers, 1000);
})();

(function initPortalCountdowns() {
  const nodes = document.querySelectorAll(".portal-sla-live[data-deadline]");
  if (!nodes.length) return;

  function formatDuration(seconds) {
    const total = Math.max(0, Math.floor(seconds));
    const days = Math.floor(total / 86400);
    const hours = Math.floor((total % 86400) / 3600);
    const minutes = Math.floor((total % 3600) / 60);

    if (days > 0) {
      return `${days}d ${String(hours).padStart(2, "0")}h ${String(minutes).padStart(2, "0")}m`;
    }

    return `${String(hours).padStart(2, "0")}h ${String(minutes).padStart(2, "0")}m`;
  }

  function updateNode(node) {
    const deadline = node.dataset.deadline;
    const status = node.dataset.status || "";

    if (!deadline || !["open", "in_progress", "waiting_client", "waiting_vendor"].includes(status)) {
      return;
    }

    const target = new Date(deadline.replace(" ", "T"));
    const now = new Date();
    const diff = Math.floor((target.getTime() - now.getTime()) / 1000);

    if (Number.isNaN(target.getTime())) {
      return;
    }

    if (diff >= 0) {
      node.textContent = `${formatDuration(diff)} restantes`;
      node.classList.remove("portal-sla-live-overdue");
      node.classList.add("portal-sla-live-running");
    } else {
      node.textContent = `${formatDuration(Math.abs(diff))} em atraso`;
      node.classList.remove("portal-sla-live-running");
      node.classList.add("portal-sla-live-overdue");
    }
  }

  function tick() {
    nodes.forEach(updateNode);
  }

  tick();
  window.setInterval(tick, 60000);
})();

(function initPortalChat() {
  const widgets = document.querySelectorAll("[data-chat-widget], .portal-chat-layout-single");
  if (!widgets.length) return;

  let audioUnlocked = false;
  let audioContext = null;

  function unlockAudio() {
    audioUnlocked = true;
    if (typeof window.AudioContext === "function" || typeof window.webkitAudioContext === "function") {
      const AudioCtor = window.AudioContext || window.webkitAudioContext;
      if (!audioContext) {
        try {
          audioContext = new AudioCtor();
        } catch (_) {
          audioContext = null;
        }
      }
      if (audioContext && audioContext.state === "suspended") {
        audioContext.resume().catch(() => {});
      }
    }
  }

  ["click", "keydown", "touchstart"].forEach((eventName) => {
    window.addEventListener(eventName, unlockAudio, { passive: true, once: true });
  });

  function escapeHtml(value) {
    return value
      .replaceAll("&", "&amp;")
      .replaceAll("<", "&lt;")
      .replaceAll(">", "&gt;")
      .replaceAll('"', "&quot;")
      .replaceAll("'", "&#039;");
  }

  function beep() {
    if (!audioUnlocked || !audioContext) return;

    try {
      const oscillator = audioContext.createOscillator();
      const gain = audioContext.createGain();
      const now = audioContext.currentTime;

      oscillator.type = "sine";
      oscillator.frequency.setValueAtTime(880, now);
      gain.gain.setValueAtTime(0.0001, now);
      gain.gain.exponentialRampToValueAtTime(0.06, now + 0.02);
      gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.18);

      oscillator.connect(gain);
      gain.connect(audioContext.destination);
      oscillator.start(now);
      oscillator.stop(now + 0.2);
    } catch (_) {
      // keep notification failures silent
    }
  }

  function lastMessageId(feed) {
    const last = feed.querySelector("[data-message-id]:last-child");
    return last ? Number(last.getAttribute("data-message-id")) || 0 : 0;
  }

  function appendMessage(feed, message) {
    if (feed.querySelector(`[data-message-id="${message.id}"]`)) {
      return false;
    }

    const article = document.createElement("article");
    article.className = `portal-chat-bubble ${message.is_self ? "is-self" : "is-other"}`;
    const attachments = Array.isArray(message.attachments) ? message.attachments : [];
    const attachmentsHtml = attachments.length
      ? `<div class="portal-chat-attachments">${attachments
          .map(
            (attachment) => `
              <a class="portal-chat-attachment" href="${escapeHtml(attachment.url)}" target="_blank" rel="noopener noreferrer">
                <span>${escapeHtml(attachment.original_name)}</span>
                <small>${escapeHtml(attachment.size_label)}</small>
              </a>
            `
          )
          .join("")}</div>`
      : "";
    article.setAttribute("data-message-id", String(message.id));
    article.innerHTML = `
      <header>
        <strong>${escapeHtml(message.sender_name)}</strong>
        <span>${escapeHtml(message.created_label)}</span>
      </header>
      <p>${escapeHtml(message.body).replaceAll("\n", "<br>")}</p>
      ${attachmentsHtml}
    `;
    feed.appendChild(article);
    feed.scrollTop = feed.scrollHeight;
    return true;
  }

  widgets.forEach((widget) => {
    const feed = widget.querySelector("[data-chat-feed]");
    const form = widget.querySelector("[data-chat-form]");
    if (!feed || !form) return;

    const apiUrl = form.dataset.apiUrl;
    // Admins passam thread_id direto; clientes passam ticket_id
    const threadId = feed.dataset.threadId || null;
    const ticketId = feed.dataset.ticketId || null;
    const csrfInput = form.querySelector('input[name="_csrf"]');
    const textarea = form.querySelector('textarea[name="message"]');
    const submitButton = form.querySelector('button[type="submit"]');

    if (!apiUrl || (!threadId && !ticketId) || !csrfInput || !textarea || !submitButton) return;

    function buildIdentifier() {
      return threadId
        ? `thread_id=${encodeURIComponent(threadId)}`
        : `ticket_id=${encodeURIComponent(ticketId)}`;
    }

    let acknowledged = 0;
    let requestKey;
    const feedback = document.createElement("output");
    feedback.setAttribute("aria-live", "polite");
    form.append(feedback);
    const files = form.querySelector('input[name="images[]"]');
    form.addEventListener("input", () => { requestKey = null; });

    async function post(action, fields) {
      fields.set("_csrf", csrfInput.value);
      fields.set("action", action);
      fields.set(threadId ? "thread_id" : "ticket_id", threadId || ticketId);
      const response = await fetch(apiUrl, {method: "POST", body: fields, credentials: "same-origin"});
      if (response.status === 409) throw new Error("Conteúdo alterado. Recarregue a conversa.");
      const result = await response.json();
      if (!response.ok || !result.ok) throw new Error(result.message || "Verifique a sessão.");
      return result;
    }

    async function poll() {
      try {
        const response = await fetch(`${apiUrl}?action=messages&${buildIdentifier()}&after_id=${lastMessageId(feed)}`, {
          credentials: "same-origin", cache: "no-store"
        });
        const payload = await response.json();
        if (!response.ok || !payload.ok) throw new Error();
        let notify = false;
        // Both polling and send acknowledgments fetch the entire suffix in ID order.
        for (const message of payload.messages) {
          if (appendMessage(feed, message) && !message.is_self) notify = true;
        }
        if (notify) beep();
        const last = lastMessageId(feed);
        if (last > acknowledged && !document.hidden && feed.getClientRects().length &&
            !feed.closest('[aria-hidden="true"], details:not([open])')) {
          const data = new FormData();
          data.set("message_id", last);
          await post("read", data);
          acknowledged = Math.max(last, acknowledged);
        }
        if (feedback.value === "Conversa desconectada.") feedback.value = "";
      } catch {
        if (!requestKey) feedback.value = "Conversa desconectada.";
      }
    }

    form.addEventListener("submit", async (event) => {
      event.preventDefault();
      if (submitButton.disabled) return;
      if (!textarea.value.trim() && !files?.files.length) {
        feedback.value = "Escreva uma mensagem ou anexe um arquivo.";
        return;
      }
      unlockAudio();
      const data = new FormData(form);
      submitButton.disabled = textarea.readOnly = true;
      if (files) files.disabled = true;
      feedback.value = "Enviando…";
      try {
        requestKey ||= Array.from(crypto.getRandomValues(new Uint8Array(16)), n => n.toString(16).padStart(2, "0")).join("");
        data.set("request_key", requestKey);
        await post("send", data);
        requestKey = null;
        textarea.value = "";
        if (files) files.value = "";
        feedback.value = "Enviado.";
        await poll();
      } catch (error) {
        feedback.value = error instanceof SyntaxError || error instanceof TypeError
          ? "Envio não confirmado. Tente novamente." : error.message;
      } finally {
        submitButton.disabled = textarea.readOnly = false;
        if (files) files.disabled = false;
        textarea.focus();
      }
    });

    feed.scrollTop = feed.scrollHeight;
    poll();
    window.setInterval(poll, 5000);
  });
})();

(function initPortalChatModals() {
  const modals = document.querySelectorAll("[data-chat-modal]");
  if (!modals.length) return;

  const modalOpeners = new WeakMap();
  function setModalState(modal, open) {
    if (open) modalOpeners.set(modal, document.activeElement);
    modal.classList.toggle("is-open", open);
    modal.setAttribute("aria-hidden", open ? "false" : "true");
    document.body.classList.toggle("portal-modal-open", open);
    if (!open) {
      modalOpeners.get(modal)?.focus({preventScroll:true});
      modalOpeners.delete(modal);
    }
  }

  document.querySelectorAll("[data-chat-modal-open]").forEach((button) => {
    button.addEventListener("click", () => {
      const modalId = button.getAttribute("data-chat-modal-open");
      if (!modalId) return;
      const modal = document.getElementById(modalId);
      if (!modal) return;
      setModalState(modal, true);
      modal.querySelector('button[data-chat-modal-close]')?.focus();
    });
  });

  modals.forEach((modal) => {
    modal.querySelectorAll("[data-chat-modal-close]").forEach((button) => {
      button.addEventListener("click", () => {
        setModalState(modal, false);
      });
    });
  });

  document.addEventListener("keydown", (event) => {
    if (event.key === "Tab") {
      const modal = [...modals].find((node) => node.classList.contains("is-open"));
      if (modal) {
        const controls = [...modal.querySelectorAll('button,input,textarea,select,a[href],[tabindex="0"]')]
          .filter((node) => !node.disabled && node.getClientRects().length);
        const first = controls[0], last = controls[controls.length - 1];
        if (first && (!modal.contains(document.activeElement) ||
            (event.shiftKey ? document.activeElement === first : document.activeElement === last))) {
          event.preventDefault();
          (event.shiftKey ? last : first).focus();
        }
      }
      return;
    }
    if (event.key !== "Escape") return;
    modals.forEach((modal) => {
      if (modal.classList.contains("is-open")) {
        setModalState(modal, false);
      }
    });
  });
})();

(function initAgendaEventDetail() {
  const events = document.querySelectorAll("[data-agenda-event]");
  if (!events.length) return;

  const panel      = document.getElementById("agenda-event-detail");
  const closeBtn   = document.getElementById("agenda-detail-close");
  const elType     = document.getElementById("agenda-detail-type");
  const elDate     = document.getElementById("agenda-detail-date");
  const elTitle    = document.getElementById("agenda-detail-title");
  const elSubtitle = document.getElementById("agenda-detail-subtitle");
  const elInfo     = document.getElementById("agenda-detail-info");
  if (!panel) return;

  const colorMap = {
    "is-ticket":   { bg: "rgba(31,121,255,0.1)", color: "#175ed8", border: "rgba(31,121,255,0.18)", left: "#1f79ff" },
    "is-project":  { bg: "rgba(17,184,154,0.1)", color: "#0a7c69", border: "rgba(17,184,154,0.18)", left: "#11b89a" },
    "is-ceremony": { bg: "rgba(245,158,11,0.1)", color: "#b66b00", border: "rgba(245,158,11,0.18)", left: "#f59e0b" },
  };

  function openDetail(ev) {
    const d = ev.currentTarget.dataset;
    const cls = d.eventClass || "is-ticket";
    const colors = colorMap[cls] || colorMap["is-ticket"];

    if (elType) {
      elType.textContent = d.eventType || "";
      elType.style.background = colors.bg;
      elType.style.color = colors.color;
      elType.style.borderColor = colors.border;
    }
    if (elDate)     elDate.textContent     = d.eventDate     || "";
    if (elTitle)    elTitle.textContent    = d.eventTitle    || "";
    if (elSubtitle) elSubtitle.textContent = d.eventSubtitle || "";
    if (elInfo)     elInfo.textContent     = d.eventDetail   || "";

    panel.style.borderLeftColor = colors.left;
    panel.hidden = false;
    panel.scrollIntoView({ behavior: "smooth", block: "nearest" });

    // Marca o evento selecionado
    events.forEach((e) => e.classList.remove("is-selected"));
    ev.currentTarget.classList.add("is-selected");
  }

  function closeDetail() {
    panel.hidden = true;
    events.forEach((e) => e.classList.remove("is-selected"));
  }

  events.forEach((el) => {
    el.addEventListener("click", openDetail);
    el.addEventListener("keydown", (e) => {
      if (e.key === "Enter" || e.key === " ") { e.preventDefault(); openDetail(e); }
    });
  });

  if (closeBtn) closeBtn.addEventListener("click", closeDetail);
})();

(function initAdminRailToggle() {
  const rail = document.querySelector("[data-admin-rail]");
  const toggle = document.querySelector("[data-admin-rail-toggle]");
  if (!rail || !toggle) return;

  const storageKey = "slax-admin-rail-expanded";

  function applyState(expanded) {
    rail.setAttribute("data-expanded", expanded ? "true" : "false");
    document.body.classList.toggle("portal-admin-rail-expanded", expanded);
    toggle.setAttribute("aria-pressed", expanded ? "true" : "false");
    toggle.setAttribute(
      "aria-label",
      expanded ? "Recolher menu lateral" : "Expandir menu lateral"
    );
    toggle.setAttribute(
      "title",
      expanded ? "Recolher menu lateral" : "Expandir menu lateral"
    );
  }

  const saved = window.localStorage.getItem(storageKey);
  applyState(saved === "true");

  toggle.addEventListener("click", () => {
    const next = rail.getAttribute("data-expanded") !== "true";
    applyState(next);
    window.localStorage.setItem(storageKey, next ? "true" : "false");
  });
})();
