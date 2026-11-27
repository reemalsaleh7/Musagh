/*
 * Landing page motion (public/home.php). The page is complete without this file; it only adds movement.
 *
 *  1. Intro: html.lx-loaded once the hero image is ready (or after 1.6 s): light, jewellery, headline, buttons (CSS).
 *  2. Depth: the hero layers ([data-depth]) follow the mouse a little, each by its own amount, and drift apart while
 *     scrolling out of the hero; the arch images ([data-speed]) move slightly against the scroll.
 *  3. Reveals: .lx-reveal, .lx-mask (line masks) and [data-arch] (arch masks) when they enter the screen.
 *  4. Journey: on large screens the section is pinned (html.lx-pin) and advances with the scroll: the rail fills,
 *     the active step and its real screen change. Small screens: a plain stacked list.
 *  5. Menu, navigation background, screens that follow the language.
 *  6. Hang tag: mapped in perspective onto the plinth face (data-corners: % of the hero image), one scan when the scene
 *     appears (and again when the tag is hovered), then the scan card. No repeated flashing.
 *  7. Branches: the selected branch's figures in the central panel; changes on click, and by itself while the section is
 *     on screen (not with reduced motion, paused while the pointer or focus is inside).
 * prefers-reduced-motion: no intro, no parallax, no pinning, everything shown at once. Touch screens: no mouse depth.
 */
(() => {
  "use strict";
  const root = document.documentElement;
  const reduce = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  const fine = window.matchMedia("(pointer: fine)").matches;

  if (!location.hash) window.addEventListener("load", () => { if (window.scrollY < window.innerHeight * 0.5) window.scrollTo(0, 0); }, { once: true });

  /* ---------- 1. Intro ---------- */
  const heroImg = document.querySelector("[data-hero-img]");
  let started = false;
  const start = () => { if (started) return; started = true; requestAnimationFrame(() => requestAnimationFrame(() => root.classList.add("lx-loaded"))); };
  if (reduce) start();
  else if (heroImg) {
    if (heroImg.complete && heroImg.naturalWidth) start();
    else { heroImg.addEventListener("load", start, { once: true }); heroImg.addEventListener("error", start, { once: true }); }
    setTimeout(start, 1600);
  } else start();

  /* ---------- 5. Navigation and menu ---------- */
  const nav = document.querySelector("[data-nav]");
  const toggle = document.querySelector("[data-menu-toggle]");
  const menu = document.getElementById("lx-menu");
  const setMenu = open => { menu.classList.toggle("is-open", open); toggle.setAttribute("aria-expanded", open ? "true" : "false"); };
  toggle.addEventListener("click", () => setMenu(!menu.classList.contains("is-open")));
  menu.querySelectorAll("a").forEach(a => a.addEventListener("click", () => setMenu(false)));
  document.addEventListener("keydown", e => { if (e.key === "Escape") setMenu(false); });
  document.addEventListener("click", e => { if (menu.classList.contains("is-open") && !menu.contains(e.target) && !toggle.contains(e.target)) setMenu(false); });

  const onScroll = () => nav.classList.toggle("is-scrolled", window.scrollY > 24);
  onScroll();
  window.addEventListener("scroll", onScroll, { passive: true });

  document.addEventListener("languagechange", e => {
    const en = e.detail && e.detail.language === "en";
    document.querySelectorAll("img[data-src-ar]").forEach(img => { img.src = en ? img.dataset.srcEn : img.dataset.srcAr; });
    document.querySelectorAll("img[data-ar-alt]").forEach(img => { img.alt = en ? img.dataset.enAlt : img.dataset.arAlt; });
  });

  /* ---------- 6. Hang tag ---------- */
  const tag = document.querySelector("[data-tag]");
  const scanCard = document.querySelector("[data-scan-card]");
  const placeTag = () => {
    if (!tag) return;
    const box = tag.parentElement.getBoundingClientRect();
    const pts = tag.dataset.corners.split(" ").map(pair => pair.split(",").map(Number)).map(([x, y]) => [x / 100 * box.width, y / 100 * box.height]);
    const w = tag.offsetWidth, h = tag.offsetHeight;
    // unit square -> quad (Heckbert), then scaled to the element size: CSS matrix3d (column-major)
    const [[x0, y0], [x1, y1], [x2, y2], [x3, y3]] = pts;
    const dx1 = x1 - x2, dx2 = x3 - x2, dx3 = x0 - x1 + x2 - x3, dy1 = y1 - y2, dy2 = y3 - y2, dy3 = y0 - y1 + y2 - y3;
    const den = dx1 * dy2 - dx2 * dy1;
    const g = (dx3 * dy2 - dx2 * dy3) / den, k = (dx1 * dy3 - dx3 * dy1) / den;
    const a = x1 - x0 + g * x1, b = x3 - x0 + k * x3, c = x0, d = y1 - y0 + g * y1, e = y3 - y0 + k * y3, f = y0;
    tag.style.transform = `matrix3d(${a / w},${d / w},0,${g / w},${b / h},${e / h},0,${k / h},0,0,1,0,${c},${f},0,1)`;
  };
  placeTag();
  window.addEventListener("resize", placeTag, { passive: true });
  if ("ResizeObserver" in window && tag) new ResizeObserver(placeTag).observe(tag.parentElement);
  const scan = () => {
    if (!tag) return;
    tag.classList.remove("is-scanning"); void tag.offsetWidth; tag.classList.add("is-scanning");
    setTimeout(() => scanCard && scanCard.classList.add("is-shown"), reduce ? 0 : 1050);
  };
  if (reduce) { if (scanCard) scanCard.classList.add("is-shown"); }
  else {
    const whenLoaded = () => setTimeout(scan, 2700);
    if (root.classList.contains("lx-loaded")) whenLoaded();
    else new MutationObserver((m, o) => { if (root.classList.contains("lx-loaded")) { o.disconnect(); whenLoaded(); } }).observe(root, { attributes: true, attributeFilter: ["class"] });
    if (tag) tag.addEventListener("pointerenter", () => { if (!tag.classList.contains("is-scanning") || tag.getAnimations().length === 0) scan(); });
  }

  /* ---------- 7. Branches ---------- */
  const branchSection = document.querySelector("[data-branches]");
  if (branchSection) {
    const data = JSON.parse(branchSection.querySelector("[data-branch-data]").textContent);
    const panel = branchSection.querySelector(".lx-panel");
    const name = panel.querySelector("[data-panel-branch]");
    const stat = key => panel.querySelector(`[data-stat="${key}"]`);
    let current = 0, timer = null, inside = false, visible = false;
    const isEn = () => root.lang === "en";
    const show = (index, user) => {
      if (index === current && !user) return;
      current = index;
      branchSection.querySelectorAll("[data-branch]").forEach(el => {
        const on = Number(el.dataset.branch) === index;
        el.classList.toggle("is-active", on);
        if (el.classList.contains("lx-branch-btn")) el.setAttribute("aria-pressed", on ? "true" : "false");
      });
      branchSection.querySelectorAll("[data-link]").forEach(el => el.classList.toggle("is-active", Number(el.dataset.link) === index));
      branchSection.querySelectorAll("[data-bar]").forEach(el => el.classList.toggle("is-active", Number(el.dataset.bar) === index));
      panel.classList.add("is-changing");
      setTimeout(() => {
        const b = data[index];
        name.dataset.ar = b.ar; name.dataset.en = b.en; name.textContent = isEn() ? b.en : b.ar;
        stat("sales").textContent = b.sales; stat("invoices").textContent = b.invoices; stat("stock").textContent = b.stock;
        const reg = stat("register"); reg.dataset.ar = b.register[0]; reg.dataset.en = b.register[1]; reg.textContent = isEn() ? b.register[1] : b.register[0];
        panel.classList.remove("is-changing");
      }, reduce ? 0 : 320);
    };
    const schedule = () => {
      clearInterval(timer);
      if (!reduce && visible && !inside) timer = setInterval(() => show((current + 1) % data.length, false), 4200);
    };
    branchSection.querySelectorAll("[data-branch]").forEach(el => el.addEventListener("click", () => { show(Number(el.dataset.branch), true); schedule(); }));
    branchSection.addEventListener("pointerenter", () => { inside = true; schedule(); });
    branchSection.addEventListener("pointerleave", () => { inside = false; schedule(); });
    branchSection.addEventListener("focusin", () => { inside = true; schedule(); });
    branchSection.addEventListener("focusout", () => { inside = false; schedule(); });
    if ("IntersectionObserver" in window) new IntersectionObserver(e => { visible = e[0].isIntersecting; schedule(); }, { threshold: 0.35 }).observe(branchSection);
  }

  /* ---------- 3. Reveals ---------- */
  const revealed = document.querySelectorAll(".lx-reveal, .lx-mask, [data-arch]");
  if (reduce || !("IntersectionObserver" in window)) {
    revealed.forEach(el => el.classList.add("is-visible"));
  } else {
    const io = new IntersectionObserver(entries => entries.forEach(entry => {
      if (entry.isIntersecting) { entry.target.classList.add("is-visible"); io.unobserve(entry.target); }
    }), { rootMargin: "0px 0px -10% 0px", threshold: 0.15 });
    revealed.forEach(el => io.observe(el));
  }

  /* ---------- 4. Journey ---------- */
  const journey = document.querySelector("[data-journey]");
  const steps = journey ? Array.from(journey.querySelectorAll("[data-step]")) : [];
  const screens = journey ? Array.from(journey.querySelectorAll("[data-screen]")) : [];
  const rail = journey ? journey.querySelector(".lx-rail") : null;
  const pinQuery = window.matchMedia("(min-width: 1024px) and (min-height: 620px)");
  const setPin = () => root.classList.toggle("lx-pin", !reduce && pinQuery.matches);
  setPin();
  pinQuery.addEventListener("change", setPin);
  let activeStep = 0;
  const showStep = index => {
    if (index === activeStep) return;
    activeStep = index;
    steps.forEach((s, i) => s.classList.toggle("is-active", i === index));
    screens.forEach((s, i) => s.classList.toggle("is-active", i === index));
  };

  /* ---------- 2. Depth and parallax ---------- */
  if (reduce) return;
  const hero = document.querySelector("[data-hero]");
  const layers = hero ? Array.from(hero.querySelectorAll("[data-depth]")).map(el => ({ el, depth: parseFloat(el.dataset.depth) || 0 })) : [];
  const content = hero ? hero.querySelector(".lx-hero-content") : null;
  const drifting = Array.from(document.querySelectorAll("[data-speed]")).map(el => ({ el, speed: parseFloat(el.dataset.speed) || 0 }));
  const mouse = { x: 0, y: 0, tx: 0, ty: 0 };
  if (fine) {
    window.addEventListener("pointermove", e => {
      mouse.tx = (e.clientX / window.innerWidth) * 2 - 1;
      mouse.ty = (e.clientY / window.innerHeight) * 2 - 1;
    }, { passive: true });
  }
  const scale = fine ? 1 : 0.5;

  let running = true;
  document.addEventListener("visibilitychange", () => { running = !document.hidden; if (running) requestAnimationFrame(frame); });
  function frame() {
    if (!running) return;
    const vh = window.innerHeight;
    const sy = window.scrollY;
    mouse.x += (mouse.tx - mouse.x) * 0.06;
    mouse.y += (mouse.ty - mouse.y) * 0.06;

    // Hero: mouse depth + layers drifting apart while scrolling out
    if (hero && sy < vh * 1.2) {
      layers.forEach(({ el, depth }) => {
        const tx = mouse.x * depth * 22;
        const ty = mouse.y * depth * 14 + sy * (0.42 - depth * 0.4) * scale;
        el.style.transform = `translate3d(${tx.toFixed(2)}px, ${ty.toFixed(2)}px, 0)`;
      });
      if (content) content.style.opacity = Math.max(0, 1 - sy / (vh * 0.75)).toFixed(3);
    }

    // Arch images: a slight movement against the scroll
    drifting.forEach(({ el, speed }) => {
      const r = el.getBoundingClientRect();
      if (r.bottom < -100 || r.top > vh + 100) return;
      const offset = (r.top + r.height / 2 - vh / 2) * speed * scale;
      el.style.transform = `translate3d(0, ${offset.toFixed(2)}px, 0)`;
    });

    // Journey: progress through the pinned section
    if (journey && root.classList.contains("lx-pin")) {
      const r = journey.getBoundingClientRect();
      const total = journey.offsetHeight - vh;
      const p = Math.min(1, Math.max(0, -r.top / Math.max(1, total)));
      if (rail) rail.style.setProperty("--p", p.toFixed(4));
      showStep(Math.min(steps.length - 1, Math.floor(p * steps.length * 0.999 + 0.0001)));
    }
    requestAnimationFrame(frame);
  }
  requestAnimationFrame(frame);

})();
