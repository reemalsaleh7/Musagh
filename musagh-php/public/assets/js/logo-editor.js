/*
 * Logo editor (shop logo in Settings, branch logo in Branches): opens when a logo is chosen (before anything is uploaded)
 * and from "Edit logo" for the current one. Three separate controls:
 *   1. Crop: a frame over the picture, free (drag its corners) or square (1:1). Drag the picture to move it under the frame.
 *   2. Zoom: enlarges / reduces the picture under the frame (slider, - / +, mouse wheel). One scale for both sides: never stretched.
 *   3. Display size: how large the logo appears in the app (60 - 140 %); it never changes the file.
 * A live preview shows the result on the shop colour (as in the sidebar). Save / Cancel / Restore original.
 * The crop is sent as fractions of the ORIGINAL picture; the server keeps the original and builds the shown logo from it
 * (src/logo_edit.php). An SVG is drawn by the browser into a PNG (scripts in an SVG never run in an <img>) and that PNG
 * is uploaded: the server never stores SVG.
 */
window.MusaghLogoEditor = (function () {
  const dialog = document.querySelector("[data-logo-editor]");
  if (!dialog) return null;
  // Rendered with the first logo control, which may sit in a closed panel (Branches): the dialog lives at page level
  document.body.appendChild(dialog);
  const stage = dialog.querySelector("[data-le-stage]");
  const picture = dialog.querySelector("[data-le-image]");
  const frame = dialog.querySelector("[data-le-frame]");
  const zoom = dialog.querySelector("[data-le-zoom]");
  const zoomValue = dialog.querySelector("[data-le-zoom-value]");
  const scale = dialog.querySelector("[data-le-scale]");
  const scaleValue = dialog.querySelector("[data-le-scale-value]");
  const previewBox = dialog.querySelector("[data-le-preview]");
  const previewImg = previewBox.querySelector("img");
  const message = dialog.querySelector("[data-le-message]");
  const sizeNote = dialog.querySelector("[data-le-size]");
  const MIN_FRAME = 28;          // px on screen
  const MIN_SIDE = 32;           // px of the picture (the server's minimum)
  const SVG_SIDE = 2000;         // an SVG is drawn at this size (longer side)

  let job = null;                // {control, file?, existing, onSave}
  let natural = { w: 1, h: 1 };
  let view = { s: 1, x: 0, y: 0 };   // picture scale and top-left inside the stage
  let box = { x: 0, y: 0, w: 0, h: 0 };   // crop frame inside the stage
  let fit = 1;
  let square = false;
  let pending = 0;

  function say(tone, ar, en) {
    message.dataset.tone = tone || "";
    message.textContent = ar || en ? tx(ar, en) : "";
  }

  /* ---------- Geometry ---------- */
  function stageSize() { const r = stage.getBoundingClientRect(); return { w: r.width, h: r.height }; }
  function pictureRect() { return { x: view.x, y: view.y, w: natural.w * view.s, h: natural.h * view.s }; }
  // The frame always stays on the picture (a crop is part of the picture, never empty space around it)
  function keepFrameOnPicture() {
    const p = pictureRect();
    box.w = Math.min(box.w, p.w); box.h = Math.min(box.h, p.h);
    if (square) { const side = Math.min(box.w, box.h); box.w = side; box.h = side; }
    box.x = Math.min(Math.max(box.x, p.x), p.x + p.w - box.w);
    box.y = Math.min(Math.max(box.y, p.y), p.y + p.h - box.h);
  }
  // The picture always covers the frame when it is moved
  function keepPictureUnderFrame() {
    const p = pictureRect();
    if (p.w >= box.w) view.x = Math.min(box.x, Math.max(box.x + box.w - p.w, view.x));
    if (p.h >= box.h) view.y = Math.min(box.y, Math.max(box.y + box.h - p.h, view.y));
    keepFrameOnPicture();
  }
  function draw() {
    picture.style.width = natural.w * view.s + "px";
    picture.style.height = natural.h * view.s + "px";
    picture.style.transform = "translate(" + view.x + "px," + view.y + "px)";
    frame.style.transform = "translate(" + box.x + "px," + box.y + "px)";
    frame.style.width = box.w + "px";
    frame.style.height = box.h + "px";
    zoomValue.textContent = Math.round((view.s / fit) * 100) + "%";
    const crop = cropFractions();
    const pw = Math.round(crop.w * natural.w), ph = Math.round(crop.h * natural.h);
    sizeNote.textContent = tx("الجزء المحدد: ", "Selected part: ") + pw + " × " + ph + " " + tx("بكسل", "px");
    sizeNote.dataset.tone = pw < MIN_SIDE || ph < MIN_SIDE ? "warning" : "";
    schedulePreview();
  }
  function cropFractions() {
    const p = pictureRect();
    const x = Math.max(0, (box.x - p.x) / p.w), y = Math.max(0, (box.y - p.y) / p.h);
    return { x: x, y: y, w: Math.min(1 - x, box.w / p.w), h: Math.min(1 - y, box.h / p.h) };
  }

  /* ---------- Live preview on the shop colour (as in the sidebar) ---------- */
  function schedulePreview() {
    if (pending) return;
    pending = requestAnimationFrame(function () {
      pending = 0;
      const c = cropFractions();
      const sw = c.w * natural.w, sh = c.h * natural.h;
      const k = Math.min(1, 480 / Math.max(sw, sh));
      const canvas = document.createElement("canvas");
      canvas.width = Math.max(1, Math.round(sw * k)); canvas.height = Math.max(1, Math.round(sh * k));
      canvas.getContext("2d").drawImage(picture, c.x * natural.w, c.y * natural.h, sw, sh, 0, 0, canvas.width, canvas.height);
      previewImg.src = canvas.toDataURL("image/png");
      previewBox.style.setProperty("--logo-ratio", String(sw / sh));
      previewBox.style.setProperty("--logo-scale", String(scale.value / 100));
      if (window.MusaghLogo) window.MusaghLogo.check(previewBox);
    });
  }

  /* ---------- Opening ---------- */
  function reset(crop) {
    const s = stageSize();
    fit = Math.min((s.w - 32) / natural.w, (s.h - 32) / natural.h);
    view.s = fit;
    view.x = (s.w - natural.w * fit) / 2;
    view.y = (s.h - natural.h * fit) / 2;
    zoom.value = "100";
    const p = pictureRect();
    if (crop) {
      box = { x: p.x + crop.x * p.w, y: p.y + crop.y * p.h, w: crop.w * p.w, h: crop.h * p.h };
      square = Math.abs(crop.w * natural.w - crop.h * natural.h) < 2;
    } else {
      box = { x: p.x, y: p.y, w: p.w, h: p.h };
      square = false;
    }
    dialog.querySelector("[data-le-shape='" + (square ? "square" : "free") + "']").checked = true;
    frame.classList.toggle("is-square", square);
    keepFrameOnPicture();
    draw();
  }
  function load(src) {
    return new Promise(function (resolve, reject) {
      picture.onload = function () { resolve(); };
      picture.onerror = function () { reject(new Error("image")); };
      picture.src = src;
    });
  }
  // An SVG becomes a PNG here (drawn by the browser in an <img>, where scripts never run)
  function svgToPng(file) {
    return new Promise(function (resolve, reject) {
      const url = URL.createObjectURL(file);
      const img = new Image();
      img.onload = function () {
        const w = img.naturalWidth || 1000, h = img.naturalHeight || 1000;
        const k = SVG_SIDE / Math.max(w, h);
        const canvas = document.createElement("canvas");
        canvas.width = Math.max(1, Math.round(w * k)); canvas.height = Math.max(1, Math.round(h * k));
        canvas.getContext("2d").drawImage(img, 0, 0, canvas.width, canvas.height);
        URL.revokeObjectURL(url);
        canvas.toBlob(function (blob) { blob ? resolve(new File([blob], "logo.png", { type: "image/png" })) : reject(new Error("svg")); }, "image/png");
      };
      img.onerror = function () { URL.revokeObjectURL(url); reject(new Error("svg")); };
      img.src = url;
    });
  }
  async function open(options) {
    job = options;
    say("", "", "");
    dialog.querySelector("[data-le-restore]").hidden = false;
    scale.value = String(options.scale || 100);
    scaleValue.textContent = scale.value + "%";
    try {
      if (options.file) {
        if (options.file.type === "image/svg+xml") options.file = await svgToPng(options.file);
        await load(URL.createObjectURL(options.file));
      } else {
        await load(options.url);
      }
    } catch {
      say("error", "تعذّر فتح الصورة. جرّب ملف PNG أو JPEG أو WebP أو SVG سليمًا.", "The picture could not be opened. Try a valid PNG, JPEG, WebP or SVG file.");
    }
    natural = { w: picture.naturalWidth || 1, h: picture.naturalHeight || 1 };
    if (typeof dialog.showModal === "function") dialog.showModal(); else dialog.setAttribute("open", "");
    requestAnimationFrame(function () { reset(options.crop || null); stage.focus(); });
  }
  function close() {
    if (dialog.open) dialog.close();
    job = null;
  }

  /* ---------- Moving, zooming, resizing ---------- */
  function setZoom(percent, anchor) {
    const z = Math.min(800, Math.max(100, percent));
    const s = stageSize();
    const ax = anchor ? anchor.x : box.x + box.w / 2, ay = anchor ? anchor.y : box.y + box.h / 2;
    const before = view.s, after = fit * z / 100;
    // The point under the anchor stays where it is
    view.x = ax - (ax - view.x) * (after / before);
    view.y = ay - (ay - view.y) * (after / before);
    view.s = after;
    zoom.value = String(Math.round(z));
    if (s.w) keepPictureUnderFrame();
    draw();
  }
  let drag = null;
  stage.addEventListener("pointerdown", function (event) {
    if (event.button !== 0) return;
    const handle = event.target.closest("[data-le-handle]");
    drag = { kind: handle ? handle.dataset.leHandle : "move", x: event.clientX, y: event.clientY, view: { ...view }, box: { ...box } };
    stage.setPointerCapture(event.pointerId);
    event.preventDefault();
  });
  stage.addEventListener("pointermove", function (event) {
    if (!drag) return;
    const dx = event.clientX - drag.x, dy = event.clientY - drag.y;
    if (drag.kind === "move") {
      view.x = drag.view.x + dx; view.y = drag.view.y + dy;
      keepPictureUnderFrame();
    } else {
      // Corner handles: nw, ne, sw, se; the opposite corner stays where it is
      const b = drag.box, p = pictureRect();
      let left = b.x, top = b.y, right = b.x + b.w, bottom = b.y + b.h;
      if (drag.kind.includes("w")) left = Math.min(right - MIN_FRAME, Math.max(p.x, b.x + dx));
      if (drag.kind.includes("e")) right = Math.max(left + MIN_FRAME, Math.min(p.x + p.w, b.x + b.w + dx));
      if (drag.kind.includes("n")) top = Math.min(bottom - MIN_FRAME, Math.max(p.y, b.y + dy));
      if (drag.kind.includes("s")) bottom = Math.max(top + MIN_FRAME, Math.min(p.y + p.h, b.y + b.h + dy));
      if (square) {
        const side = Math.max(MIN_FRAME, Math.min(right - left, bottom - top));
        if (drag.kind.includes("w")) left = right - side; else right = left + side;
        if (drag.kind.includes("n")) top = bottom - side; else bottom = top + side;
      }
      box = { x: left, y: top, w: right - left, h: bottom - top };
      keepFrameOnPicture();
    }
    draw();
  });
  ["pointerup", "pointercancel"].forEach(function (type) { stage.addEventListener(type, function () { drag = null; }); });
  stage.addEventListener("wheel", function (event) {
    event.preventDefault();
    const r = stage.getBoundingClientRect();
    setZoom(Number(zoom.value) * (event.deltaY < 0 ? 1.1 : 1 / 1.1), { x: event.clientX - r.left, y: event.clientY - r.top });
  }, { passive: false });
  stage.addEventListener("keydown", function (event) {
    const step = event.shiftKey ? 40 : 10;
    const moves = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] };
    if (moves[event.key]) {
      view.x += moves[event.key][0]; view.y += moves[event.key][1];
      keepPictureUnderFrame(); draw(); event.preventDefault();
    } else if (event.key === "+" || event.key === "=") { setZoom(Number(zoom.value) + 10); event.preventDefault(); }
    else if (event.key === "-") { setZoom(Number(zoom.value) - 10); event.preventDefault(); }
  });
  zoom.addEventListener("input", function () { setZoom(Number(zoom.value)); });
  dialog.querySelector("[data-le-zoom-in]").addEventListener("click", function () { setZoom(Number(zoom.value) + 20); });
  dialog.querySelector("[data-le-zoom-out]").addEventListener("click", function () { setZoom(Number(zoom.value) - 20); });
  dialog.querySelectorAll("[data-le-shape]").forEach(function (radio) {
    radio.addEventListener("change", function () {
      square = radio.dataset.leShape === "square" && radio.checked;
      frame.classList.toggle("is-square", square);
      if (square) {   // a square in the middle of the current frame
        const side = Math.min(box.w, box.h);
        box = { x: box.x + (box.w - side) / 2, y: box.y + (box.h - side) / 2, w: side, h: side };
      }
      keepFrameOnPicture(); draw();
    });
  });
  scale.addEventListener("input", function () { scaleValue.textContent = scale.value + "%"; schedulePreview(); });

  /* ---------- Buttons ---------- */
  dialog.querySelector("[data-le-cancel]").addEventListener("click", close);
  dialog.addEventListener("cancel", function () { job = null; });
  dialog.querySelector("[data-le-restore]").addEventListener("click", function () {
    // The whole original, standard zoom and display size (applied only when saved)
    scale.value = "100"; scaleValue.textContent = "100%";
    reset(null);
    say("info", "عُرض الشعار الأصلي كاملًا. اضغط حفظ لاعتماده.", "The whole original logo is shown. Press Save to use it.");
  });
  dialog.querySelector("[data-le-save]").addEventListener("click", function () {
    if (!job) return;
    const crop = cropFractions();
    if (Math.round(crop.w * natural.w) < MIN_SIDE || Math.round(crop.h * natural.h) < MIN_SIDE) {
      say("warning", "الجزء المحدد صغير جدًا (أقل من 32 بكسل). كبّر إطار القص.", "The selected part is too small (under 32 pixels). Make the crop frame larger.");
      return;
    }
    const whole = crop.x < 0.005 && crop.y < 0.005 && crop.w > 0.995 && crop.h > 0.995;
    const extra = { scale: scale.value };
    if (!whole) Object.assign(extra, { crop_x: crop.x.toFixed(6), crop_y: crop.y.toFixed(6), crop_w: crop.w.toFixed(6), crop_h: crop.h.toFixed(6) });
    const current = job;
    close();
    current.onSave(current.file || null, extra);
  });

  return { open: open };
})();
