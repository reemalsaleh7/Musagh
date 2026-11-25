/*
 * "Download report" window (src/views/report_download.php): choose the sections, then the PDF is made on the server
 * (/report-pdf.php) and saved straight away as a file - no print window. At least one content section is required.
 */
(() => {
  const dialog = document.getElementById("report-download");
  const opener = document.querySelector("[data-report-download-open]");
  if (!dialog || !opener) return;
  const form = dialog.querySelector("form");
  const error = dialog.querySelector("[data-report-download-error]");
  const status = dialog.querySelector("[data-report-download-status]");
  const submit = dialog.querySelector("[data-report-download-submit]");
  const boxes = () => [...dialog.querySelectorAll("input[type=checkbox]")];

  opener.addEventListener("click", () => { error.textContent = ""; status.textContent = ""; dialog.showModal(); });
  dialog.querySelector("[data-report-download-cancel]").addEventListener("click", () => dialog.close());
  dialog.addEventListener("close", () => opener.focus());
  dialog.querySelectorAll("[data-select]").forEach(b => b.addEventListener("click", () => {
    boxes().forEach(box => { box.checked = b.dataset.select === "all"; });
    error.textContent = "";
  }));

  form.addEventListener("submit", async event => {
    event.preventDefault();
    const params = new URLSearchParams(dialog.dataset.query);
    params.set("report", dialog.dataset.report);
    const chosen = [...dialog.querySelectorAll("input[data-content]:checked")].map(b => b.value);
    if (chosen.length === 0) {
      error.textContent = tx("اختر قسمًا واحدًا على الأقل من محتوى التقرير.", "Choose at least one report section.");
      dialog.querySelector("input[data-content]").focus();
      return;
    }
    chosen.forEach(v => params.append("sections[]", v));
    if (dialog.querySelector("input[name=stamp]").checked) params.set("stamp", "1");
    error.textContent = "";
    status.textContent = tx("جارٍ إنشاء الملف…", "Making the file…");
    submit.disabled = true;
    try {
      const response = await fetch("/report-pdf.php?" + params.toString(), { credentials: "same-origin" });
      if (!response.ok || !(response.headers.get("Content-Type") || "").includes("application/pdf")) {
        const data = await response.json().catch(() => ({}));
        throw new Error(data.message || tx("تعذر إنشاء ملف PDF. حاول مرة أخرى.", "The PDF could not be made. Please try again."));
      }
      const blob = await response.blob();
      const name = ((response.headers.get("Content-Disposition") || "").match(/filename="([^"]+)"/) || [])[1] || "report.pdf";
      const link = Object.assign(document.createElement("a"), { href: URL.createObjectURL(blob), download: name });
      document.body.append(link);
      link.click();
      setTimeout(() => { URL.revokeObjectURL(link.href); link.remove(); }, 1000);
      status.textContent = tx("تم تنزيل الملف.", "The file was downloaded.");
      setTimeout(() => dialog.close(), 700);
    } catch (e) {
      status.textContent = "";
      error.textContent = e.message;
    } finally {
      submit.disabled = false;
    }
  });
})();
