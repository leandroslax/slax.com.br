/* ──────────────────────────────────────────────────────────────────────────
   SLAX AI Data Services — interactions
   ────────────────────────────────────────────────────────────────────────── */
(function () {
  "use strict";

  const root = document.documentElement;
  const reduceMotion = window.matchMedia("(prefers-reduced-motion: reduce)");
  const $ = (selector, scope) => (scope || document).querySelector(selector);
  const $$ = (selector, scope) => Array.from((scope || document).querySelectorAll(selector));

  /* ── Header: scroll state, progress bar, mobile nav, scrollspy ─────────── */
  (function initHeader() {
    const header = $(".site-header");
    const progress = $("#scroll-progress-bar");
    const toggle = $(".nav-toggle");
    const nav = $("#primary-nav");

    if (!header) return;

    let ticking = false;

    function onScroll() {
      if (ticking) return;
      ticking = true;

      requestAnimationFrame(() => {
        const y = window.scrollY || root.scrollTop;
        header.classList.toggle("is-scrolled", y > 8);

        if (progress) {
          const max = root.scrollHeight - window.innerHeight;
          const ratio = max > 0 ? Math.min(y / max, 1) : 0;
          progress.style.transform = `scaleX(${ratio})`;
        }

        updateActiveLink(y);
        ticking = false;
      });
    }

    function closeNav() {
      if (!nav || !toggle) return;
      nav.classList.remove("is-open");
      document.body.classList.remove("nav-open");
      toggle.setAttribute("aria-expanded", "false");
      toggle.setAttribute("aria-label", "Abrir menu de navegação");
    }

    if (toggle && nav) {
      toggle.addEventListener("click", () => {
        const open = toggle.getAttribute("aria-expanded") === "true";
        nav.classList.toggle("is-open", !open);
        document.body.classList.toggle("nav-open", !open);
        toggle.setAttribute("aria-expanded", String(!open));
        toggle.setAttribute("aria-label", open ? "Abrir menu de navegação" : "Fechar menu de navegação");
      });

      $$("a", nav).forEach((link) => link.addEventListener("click", closeNav));

      document.addEventListener("keydown", (event) => {
        if (event.key === "Escape") closeNav();
      });

      document.addEventListener("click", (event) => {
        if (toggle.getAttribute("aria-expanded") !== "true") return;
        if (nav.contains(event.target) || toggle.contains(event.target)) return;
        closeNav();
      });

      window.addEventListener("resize", () => {
        if (window.innerWidth > 960) closeNav();
      });
    }

    const navLinks = nav ? $$("a", nav) : [];
    const linkTargets = navLinks
      .map((link) => {
        const id = (link.getAttribute("href") || "").replace("#", "");
        const section = id ? document.getElementById(id) : null;
        return section ? { id, section, link } : null;
      })
      .filter(Boolean);

    let activeId = "";

    function updateActiveLink(y) {
      if (!linkTargets.length) return;

      const marker = y + window.innerHeight * 0.34;
      let current = "";

      for (const item of linkTargets) {
        if (item.section.offsetTop <= marker) current = item.id;
      }

      if (current === activeId) return;
      activeId = current;

      linkTargets.forEach((item) => {
        const isActive = item.id === current;
        item.link.classList.toggle("is-active", isActive);
        if (isActive) item.link.setAttribute("aria-current", "true");
        else item.link.removeAttribute("aria-current");
      });
    }

    window.addEventListener("scroll", onScroll, { passive: true });
    window.addEventListener("resize", onScroll);
    onScroll();
  })();

  /* ── Scroll reveal (rect-based; no observer dependency) ───────────────── */
  (function initReveal() {
    const elements = $$("[data-reveal]");
    if (!elements.length) return;

    if (reduceMotion.matches) {
      elements.forEach((el) => el.classList.add("is-visible"));
      return;
    }

    const pending = new Set(elements);
    let ticking = false;

    function reveal(el) {
      if (!pending.has(el)) return;
      pending.delete(el);

      const parent = el.parentElement;
      const siblings = parent
        ? Array.from(parent.children).filter((child) => child.hasAttribute("data-reveal"))
        : [];
      const index = Math.max(0, siblings.indexOf(el));

      el.style.setProperty("--reveal-delay", `${Math.min(index * 70, 320)}ms`);
      el.classList.add("is-visible");
    }

    function check() {
      ticking = false;
      if (!pending.size) return;

      const limit = window.innerHeight * 0.92;

      for (const el of Array.from(pending)) {
        if (el.getBoundingClientRect().top < limit) reveal(el);
      }
    }

    function onScroll() {
      if (ticking) return;
      ticking = true;
      requestAnimationFrame(check);
    }

    window.addEventListener("scroll", onScroll, { passive: true });
    window.addEventListener("resize", onScroll);

    check();
    requestAnimationFrame(check);
    root.dataset.revealReady = "1";
  })();

  /* ── Stat counters ─────────────────────────────────────────────────────── */
  (function initCounters() {
    const counters = $$("[data-count]");
    if (!counters.length) return;

    const format = (value, decimals) => {
      const fixed = value.toFixed(decimals);
      return decimals > 0 ? fixed.replace(".", ",") : fixed;
    };

    function animate(el) {
      const target = parseFloat(el.dataset.count || "0");
      const decimals = parseInt(el.dataset.decimals || "0", 10);
      const prefix = el.dataset.prefix || "";
      const suffix = el.dataset.suffix || "";
      const duration = 1500;
      const start = performance.now();

      function tick(now) {
        const progress = Math.min((now - start) / duration, 1);
        const eased = 1 - Math.pow(1 - progress, 3);
        el.textContent = prefix + format(target * eased, decimals) + suffix;
        if (progress < 1) requestAnimationFrame(tick);
      }

      requestAnimationFrame(tick);
    }

    if (reduceMotion.matches || !("IntersectionObserver" in window)) return;

    const observer = new IntersectionObserver(
      (entries) => {
        entries.forEach((entry) => {
          if (!entry.isIntersecting) return;
          animate(entry.target);
          observer.unobserve(entry.target);
        });
      },
      { threshold: 0.6 }
    );

    counters.forEach((el) => observer.observe(el));
  })();

  /* ── Hero DNA: faithful B-DNA double helix in 3D ─────────────────────────
     Real B-DNA parameters used by the model:
       · 10.5 base pairs per complete turn
       · 0.34 nm rise per base pair (3.4 nm pitch)
       · 2.0 nm helix diameter (1.0 nm radius)
       · right-handed rotation, antiparallel strands
     The radial axis is slightly exaggerated for legibility, as in scientific
     illustrations; twist, rise and pairing remain exact.
     ──────────────────────────────────────────────────────────────────────── */
  (function initDNA() {
    const canvas = $("#dna-canvas");
    const stage = $("#dna-stage");
    if (!canvas || !stage) return;

    const ctx = canvas.getContext("2d");
    if (!ctx) return;

    const pairEl = $("#dna-pair");
    const bondEl = $("#dna-bond");

    const MODEL = {
      bpPerTurn: 10.5,
      rise: 0.34, // nm per base pair
      radius: 1.0, // nm (2 nm diameter)
      turns: 4.2,
      radial: 2.35, // visual radial exaggeration
      camera: 9,
      spinSpeed: 0.22, // rad/s
      samplesPerBp: 3,
    };

    const BP = Math.round(MODEL.bpPerTurn * MODEL.turns); // 44 pairs
    const AXIAL = (BP - 1) * MODEL.rise;

    // Base palette: A, T, G, C
    const BASE_COLORS = {
      A: [96, 240, 164],
      T: [255, 134, 112],
      G: [255, 206, 92],
      C: [118, 208, 255],
    };

    const PAIR = { A: "T", T: "A", G: "C", C: "G" };
    const BONDS = { A: 2, T: 2, G: 3, C: 3 };

    // Deterministic sequence so the artwork is stable between visits.
    function mulberry32(seed) {
      return function () {
        seed |= 0;
        seed = (seed + 0x6d2b79f5) | 0;
        let t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
        t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
      };
    }

    const random = mulberry32(0x51a7c0de);
    const bases = ["A", "T", "G", "C"];
    const pairs = Array.from({ length: BP }, function () {
      const left = bases[Math.floor(random() * 4)];
      const right = PAIR[left];
      return { left, right, bonds: BONDS[left] };
    });

    const view = {
      w: 0,
      h: 0,
      dpr: 1,
      cx: 0,
      cy: 0,
      unit: 1,
      spin: 0,
      t: 0,
      radius: MODEL.radius * MODEL.radial,
      pointer: 0,
      pointerTarget: 0,
      pulse: 0,
      readIndex: -1,
    };

    let running = false;
    let raf = 0;
    let lastTime = 0;

    function rgba(rgb, alpha) {
      return `rgba(${rgb[0]}, ${rgb[1]}, ${rgb[2]}, ${alpha})`;
    }

    function resize() {
      const rect = stage.getBoundingClientRect();
      const width = Math.max(1, Math.round(rect.width));
      const height = Math.max(1, Math.round(rect.height));
      const dpr = Math.min(window.devicePixelRatio || 1, 2);

      canvas.width = Math.round(width * dpr);
      canvas.height = Math.round(height * dpr);
      canvas.style.width = `${width}px`;
      canvas.style.height = `${height}px`;
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);

      view.w = width;
      view.h = height;
      view.dpr = dpr;
      view.cx = width / 2;
      view.cy = height / 2;

      // Wider radial exaggeration on narrow stages keeps the helix legible.
      view.radius = MODEL.radius * (width < 520 ? 2.9 : MODEL.radial);

      const padY = Math.max(58, height * 0.115);
      const padX = Math.max(54, width * 0.16);
      const unitY = (height - padY * 2) / AXIAL;
      const unitX = (width - padX * 2) / (view.radius * 2);
      view.unit = Math.max(4, Math.min(unitY, unitX));

      if (reduceMotion.matches) draw();
    }

    function project(x, y, z) {
      const cos = Math.cos(view.spin);
      const sin = Math.sin(view.spin);
      const xr = x * cos - z * sin;
      const zr = x * sin + z * cos;
      // Camera sits on +z: points closer to it must project larger.
      const perspective = MODEL.camera / (MODEL.camera - zr);

      return {
        x: view.cx + xr * view.unit * perspective,
        // Vertical projection stays orthogonal so base pairs remain perfectly
        // perpendicular to the helix axis, as in real B-DNA.
        y: view.cy - y * view.unit,
        z: zr,
        p: perspective,
      };
    }

    function depthOf(z) {
      return Math.max(0, Math.min(1, (z / view.radius + 1) / 2));
    }

    function pulseAt(index) {
      const distance = Math.abs(index - view.pulse);
      return Math.max(0, 1 - distance / 6.5);
    }

    function buildScene() {
      const primitives = [];
      const points = [[], []];
      const totalSamples = BP * MODEL.samplesPerBp;
      const half = (BP - 1) / 2;

      // ── Backbone sampling ────────────────────────────────────────────────
      for (let strand = 0; strand < 2; strand += 1) {
        for (let s = 0; s <= totalSamples; s += 1) {
          const index = s / MODEL.samplesPerBp;
          const angle = (index / MODEL.bpPerTurn) * Math.PI * 2;
          const y = (index - half) * MODEL.rise;
          const cos = Math.cos(angle);
          const sin = Math.sin(angle);

          const x = strand === 0 ? view.radius * cos : -view.radius * cos;
          const z = strand === 0 ? -view.radius * sin : view.radius * sin;
          const point = project(x, y, z);

          point.index = index;
          point.angle = angle;
          points[strand].push(point);
        }
      }

      for (let strand = 0; strand < 2; strand += 1) {
        const list = points[strand];
        for (let i = 1; i < list.length; i += 1) {
          const a = list[i - 1];
          const b = list[i];
          const depth = depthOf((a.z + b.z) / 2);
          primitives.push({
            type: "backbone",
            z: (a.z + b.z) / 2,
            depth,
            a,
            b,
            strand,
            index: (a.index + b.index) / 2,
          });
        }
      }

      // ── Base pairs ───────────────────────────────────────────────────────
      for (let i = 0; i < BP; i += 1) {
        const angle = (i / MODEL.bpPerTurn) * Math.PI * 2;
        const y = (i - half) * MODEL.rise;
        const cos = Math.cos(angle);
        const sin = Math.sin(angle);

        const a = project(view.radius * cos, y, -view.radius * sin);
        const b = project(-view.radius * cos, y, view.radius * sin);

        const dx = b.x - a.x;
        const dy = b.y - a.y;
        const mid = { x: a.x + dx * 0.5, y: a.y + dy * 0.5, z: (a.z + b.z) / 2 };
        const depth = depthOf(mid.z);
        const pair = pairs[i];

        // Half rungs, leaving room for hydrogen bonds in the centre.
        const aStart = { x: a.x + dx * 0.004, y: a.y + dy * 0.004 };
        const aEnd = { x: a.x + dx * 0.468, y: a.y + dy * 0.468 };
        const bStart = { x: a.x + dx * 0.532, y: a.y + dy * 0.532 };
        const bEnd = { x: a.x + dx * 0.996, y: a.y + dy * 0.996 };

        primitives.push({
          type: "rung",
          z: (a.z * 0.72 + b.z * 0.28),
          depth: depthOf(a.z * 0.72 + b.z * 0.28),
          a: aStart,
          b: aEnd,
          color: BASE_COLORS[pair.left],
          index: i,
        });

        primitives.push({
          type: "rung",
          z: (b.z * 0.72 + a.z * 0.28),
          depth: depthOf(b.z * 0.72 + a.z * 0.28),
          a: bStart,
          b: bEnd,
          color: BASE_COLORS[pair.right],
          index: i,
        });

        primitives.push({
          type: "bonds",
          z: mid.z,
          depth,
          mid,
          count: pair.bonds,
          index: i,
        });

        // Sugar-phosphate nodes
        primitives.push({
          type: "bead",
          z: a.z,
          depth: depthOf(a.z),
          x: a.x,
          y: a.y,
          strand: 0,
          index: i,
        });

        primitives.push({
          type: "bead",
          z: b.z,
          depth: depthOf(b.z),
          x: b.x,
          y: b.y,
          strand: 1,
          index: i,
        });
      }

      primitives.sort((p, q) => p.z - q.z);
      return primitives;
    }

    function drawBackbone(primitive) {
      const { a, b, depth, strand, index } = primitive;
      const near = depth;
      const pulse = pulseAt(index);
      const base = strand === 0 ? [62, 226, 146] : [72, 197, 222];
      const alpha = 0.14 + near * 0.82;
      const width = (2.1 + near * 4.5) * (b.p + a.p) * 0.5;
      const boost = pulse * 0.5;

      // Outer glow (cheap, no shadowBlur)
      if (near > 0.32 || pulse > 0.15) {
        ctx.beginPath();
        ctx.moveTo(a.x, a.y);
        ctx.lineTo(b.x, b.y);
        ctx.strokeStyle = rgba(base, (0.02 + near * 0.075) * (1 + boost * 2));
        ctx.lineWidth = width * 2.4;
        ctx.lineCap = "round";
        ctx.stroke();
      }

      // Core
      ctx.beginPath();
      ctx.moveTo(a.x, a.y);
      ctx.lineTo(b.x, b.y);
      ctx.strokeStyle = rgba(
        strand === 0 ? [70 + pulse * 120, 226, 146] : [72, 197 + pulse * 40, 222],
        Math.min(1, alpha + boost)
      );
      ctx.lineWidth = width;
      ctx.lineCap = "round";
      ctx.stroke();

      // Specular highlight on the front half
      if (near > 0.55) {
        ctx.beginPath();
        ctx.moveTo(a.x, a.y);
        ctx.lineTo(b.x, b.y);
        ctx.strokeStyle = rgba([220, 255, 238], (near - 0.55) * 0.5 + pulse * 0.3);
        ctx.lineWidth = Math.max(0.5, width * 0.32);
        ctx.lineCap = "round";
        ctx.stroke();
      }
    }

    function drawRung(primitive) {
      const { a, b, depth, color, index } = primitive;
      const pulse = pulseAt(index);
      const alpha = 0.26 + depth * 0.66 + pulse * 0.18;
      const width = (1.6 + depth * 2.2) * (0.9 + pulse * 0.18);

      ctx.beginPath();
      ctx.moveTo(a.x, a.y);
      ctx.lineTo(b.x, b.y);
      ctx.strokeStyle = rgba(color, Math.min(1, alpha));
      ctx.lineWidth = width;
      ctx.lineCap = "round";
      ctx.stroke();

      // Faint halo only for the closest base pairs
      if (depth > 0.82) {
        ctx.beginPath();
        ctx.moveTo(a.x, a.y);
        ctx.lineTo(b.x, b.y);
        ctx.strokeStyle = rgba(color, (depth - 0.82) * 0.5);
        ctx.lineWidth = width * 2.8;
        ctx.lineCap = "round";
        ctx.stroke();
      }
    }

    function drawBonds(primitive) {
      const { mid, depth, count } = primitive;
      const alpha = 0.28 + depth * 0.5;
      const size = 0.8 + depth * 1.0;

      for (let i = 0; i < count; i += 1) {
        const offset = (i - (count - 1) / 2) * size * 2.4;
        ctx.beginPath();
        ctx.arc(mid.x, mid.y + offset, Math.max(0.45, size * 0.62), 0, Math.PI * 2);
        ctx.fillStyle = rgba([225, 255, 240], alpha);
        ctx.fill();
      }
    }

    function drawBead(primitive) {
      const { x, y, depth, strand, index } = primitive;
      if (depth < 0.26) return;
      const pulse = pulseAt(index);
      const radius = (0.9 + depth * 1.8) * (1 + pulse * 0.3);
      const color = strand === 0 ? [120, 255, 186] : [130, 236, 255];

      ctx.beginPath();
      ctx.arc(x, y, radius * 2.3, 0, Math.PI * 2);
      ctx.fillStyle = rgba(color, (0.02 + depth * 0.07) * (1 + pulse));
      ctx.fill();

      ctx.beginPath();
      ctx.arc(x, y, radius, 0, Math.PI * 2);
      ctx.fillStyle = rgba(color, 0.42 + depth * 0.54);
      ctx.fill();
    }

    function drawPulseSprites() {
      // Two travelling energy points, one per strand.
      for (let strand = 0; strand < 2; strand += 1) {
        const index = ((view.pulse % BP) + BP) % BP;
        const angle = (index / MODEL.bpPerTurn) * Math.PI * 2;
        const y = (index - (BP - 1) / 2) * MODEL.rise;
        const cos = Math.cos(angle);
        const sin = Math.sin(angle);
        const point = project(
          strand === 0 ? view.radius * cos : -view.radius * cos,
          y,
          strand === 0 ? -view.radius * sin : view.radius * sin
        );
        const depth = depthOf(point.z);
        const radius = (3.5 + depth * 7) * point.p;

        const gradient = ctx.createRadialGradient(point.x, point.y, 0, point.x, point.y, radius);
        gradient.addColorStop(0, strand === 0 ? "rgba(220, 255, 236, 0.9)" : "rgba(210, 250, 255, 0.85)");
        gradient.addColorStop(0.35, strand === 0 ? "rgba(70, 240, 150, 0.38)" : "rgba(80, 220, 245, 0.34)");
        gradient.addColorStop(1, "rgba(70, 240, 150, 0)");

        ctx.beginPath();
        ctx.arc(point.x, point.y, radius, 0, Math.PI * 2);
        ctx.fillStyle = gradient;
        ctx.fill();
      }
    }

    function draw() {
      if (!view.w || !view.h) return;
      ctx.clearRect(0, 0, view.w, view.h);

      const primitives = buildScene();
      for (const primitive of primitives) {
        if (primitive.type === "backbone") drawBackbone(primitive);
        else if (primitive.type === "rung") drawRung(primitive);
        else if (primitive.type === "bonds") drawBonds(primitive);
        else if (primitive.type === "bead") drawBead(primitive);
      }

      drawPulseSprites();
    }

    function updateReadout() {
      if (!pairEl || !bondEl) return;

      const index = Math.floor((view.t * 0.8) % BP);
      if (index === view.readIndex) return;
      view.readIndex = index;

      const pair = pairs[index];
      const bondSymbol = pair.bonds === 3 ? "≡" : "=";
      pairEl.innerHTML =
        `<span class="base base-${pair.left}">${pair.left}</span>` +
        ` <span class="base-bond">${bondSymbol}</span> ` +
        `<span class="base base-${pair.right}">${pair.right}</span>`;
      pairEl.dataset.pair = `${pair.left}${pair.right}`;
      bondEl.textContent = `${pair.bonds} pontes de hidrogênio`;
    }

    function frame(now) {
      if (!running) return;

      const delta = lastTime ? Math.min((now - lastTime) / 1000, 0.05) : 0.016;
      lastTime = now;

      view.t += delta;
      view.pointer += (view.pointerTarget - view.pointer) * Math.min(1, delta * 4);
      view.spin = view.t * MODEL.spinSpeed + view.pointer;
      view.pulse = (view.t * 8.5) % (BP + 14) - 7;

      draw();
      updateReadout();

      raf = requestAnimationFrame(frame);
    }

    function start() {
      if (running || reduceMotion.matches || document.hidden) return;
      running = true;
      lastTime = 0;
      raf = requestAnimationFrame(frame);
    }

    function stop() {
      running = false;
      cancelAnimationFrame(raf);
    }

    resize();

    const resizeObserver =
      "ResizeObserver" in window
        ? new ResizeObserver(() => {
            resize();
            if (!running) draw();
          })
        : null;

    if (resizeObserver) resizeObserver.observe(stage);
    else window.addEventListener("resize", resize);

    if (!reduceMotion.matches) {
      start();

      const observer = new IntersectionObserver(
        (entries) => {
          entries.forEach((entry) => {
            if (entry.isIntersecting) start();
            else stop();
          });
        },
        { threshold: 0.04 }
      );

      observer.observe(stage);

      document.addEventListener("visibilitychange", () => {
        if (document.hidden) stop();
        else start();
      });
    }

    // Pointer parallax + subtle card tilt
    if (window.matchMedia("(hover: hover) and (pointer: fine)").matches) {
      const stageTilt = (event) => {
        if (reduceMotion.matches) return;
        const rect = stage.getBoundingClientRect();
        const px = (event.clientX - rect.left) / rect.width - 0.5;
        const py = (event.clientY - rect.top) / rect.height - 0.5;

        view.pointerTarget = px * 0.55;
        stage.style.transform = `perspective(1200px) rotateX(${(-py * 5).toFixed(2)}deg) rotateY(${(
          px * 6
        ).toFixed(2)}deg)`;
      };

      stage.addEventListener("pointermove", stageTilt);

      stage.addEventListener("pointerleave", () => {
        view.pointerTarget = 0;
        stage.style.transform = "";
      });
    }

    // Static, faithful frame for reduced-motion users.
    if (reduceMotion.matches) {
      view.t = 2.4;
      view.spin = 0.55;
      view.pulse = 18;
      draw();
      updateReadout();
    }
  })();

  /* ── Contact page: pre-select service from URL ─────────────────────────── */
  (function initContactPrefill() {
    const select = document.querySelector('select[name="servico"]');
    const subject = document.querySelector('input[name="subject"]');
    if (!select || !subject) return;

    const service = new URLSearchParams(window.location.search).get("servico");
    if (!service) return;

    const map = {
      dba: {
        value: "DBA — Banco de Dados",
        subject: "DBA — banco de dados",
      },
      data: {
        value: "Engenharia de Dados",
        subject: "Engenharia de dados — projeto",
      },
      ai: {
        value: "Engenharia de IA",
        subject: "Engenharia de IA — projeto",
      },
      diagnostico: {
        value: "Diagnóstico / não sei",
        subject: "Diagnóstico — definição de escopo",
      },
      "dba-data": {
        value: "DBA + Engenharia de Dados",
        subject: "DBA + Engenharia de Dados — projeto",
      },
      "data-ai": {
        value: "Dados + Engenharia de IA",
        subject: "Dados + Engenharia de IA — projeto",
      },
      "dba-ai": {
        value: "DBA + Engenharia de IA",
        subject: "DBA + Engenharia de IA — projeto",
      },
      "dba-data-ai": {
        value: "DBA + Dados + IA",
        subject: "DBA + Dados + IA — projeto",
      },
    };

    const entry = map[service.toLowerCase()];
    if (!entry) return;

    select.value = entry.value;
    if (!subject.value.trim()) subject.value = entry.subject;
  })();

  /* ── Footer year ───────────────────────────────────────────────────────── */
  (function initYear() {
    const year = document.getElementById("year");
    if (year) year.textContent = String(new Date().getFullYear());
  })();
})();
