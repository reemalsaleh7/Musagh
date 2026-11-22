/*
 * MUSAGH AI Assistant page (insights.php): chat behaviour.
 *
 * - Sends questions to /api/assistant/ask.php (with the CSRF token) and builds each answer card with
 *   the same markup as render_assistant_message() in insights.php. Every text is set with
 *   textContent, never as HTML; icons are cloned from <template> elements rendered by the server.
 * - Answers carry both languages (data-ar / data-en), so the language button switches them too.
 * - Composer: grows with the text, Enter sends, Shift + Enter adds a line, character counter, and the
 *   send button is disabled while empty or while a question is on its way ("typing" bubble).
 * - Sidebar: suggested questions, "Show more" / "Show less". Answer cards: "Copy the answer".
 */

const assistantScroll = document.getElementById("assistant-scroll");
const assistantThread = document.getElementById("assistant-messages");
const assistantForm = document.getElementById("assistant-form");
const assistantInput = document.getElementById("assistant-question");
const assistantSend = document.getElementById("assistant-send");
const assistantError = document.getElementById("assistant-error");
const assistantCount = document.getElementById("assistant-count");
let assistantBusy = false;

function templateNode(id, index) {
  return document.getElementById(id).content.children[index || 0].cloneNode(true);
}

/** Icons from the server-rendered template: 0 receipt, 1 chevron, 2 info, 3 copy. */
function iconNode(index) {
  return templateNode("assistant-icons-template", index);
}

/** An element with both languages, shown in the current one. */
function bilingualElement(tag, pair, className) {
  const element = document.createElement(tag);
  if (className) element.className = className;
  element.dataset.ar = pair[0];
  element.dataset.en = pair[1];
  element.textContent = tx(pair[0], pair[1]);
  return element;
}

function element(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined) node.textContent = text;
  return node;
}

function renderUserMessage(message) {
  const article = element("article", "assistant-message assistant-message-user");
  const row = element("div", "ai-row");
  const bubble = element("div", "ai-bubble");
  const text = element("p", "assistant-text", message.text);
  text.dir = "auto";
  bubble.appendChild(text);
  row.append(templateNode("assistant-user-template"), bubble);
  article.append(row, element("span", "assistant-time ltr num", message.asked_at || ""));
  return article;
}

function renderAnswer(answer) {
  const article = element("article", "assistant-message assistant-message-assistant");
  article.dataset.intent = answer.intent;
  const row = element("div", "ai-row");
  const card = element("div", "ai-card");
  card.appendChild(bilingualElement("p", answer.text, "assistant-text"));

  const highlights = answer.highlights || [];
  if (highlights.length > 0) {
    const box = element("div", "ai-highlights" + (highlights.length > 1 ? " ai-highlights-many" : ""));
    highlights.forEach(function (item) {
      const tile = element("div", "ai-highlight");
      const figure = element("span", "ai-highlight-figure");
      figure.append(element("span", "ai-highlight-number num ltr", item.number), bilingualElement("span", item.unit, "ai-highlight-unit"));
      tile.append(bilingualElement("span", item.label, "ai-highlight-label"), figure);
      box.appendChild(tile);
    });
    card.appendChild(box);
  }

  const notes = answer.notes.slice();
  if (notes.length > 0) card.appendChild(bilingualElement("p", notes.shift(), "ai-caption"));
  if (answer.link) {
    const link = bilingualElement("a", answer.link_label || ["فتح صفحة القطعة", "Open the item page"], "ai-link");
    link.href = answer.link;
    card.appendChild(link);
  }

  if (answer.figures.length + notes.length + answer.sources.length > 0) {
    const details = element("details", "ai-details");
    const summary = element("summary");
    summary.append(iconNode(0), bilingualElement("span", ["تفاصيل إضافية", "More details"]), iconNode(1));
    const body = element("div", "ai-details-body");
    if (answer.figures.length > 0) {
      const list = element("dl", "assistant-figures");
      answer.figures.forEach(function (figure) {
        const line = element("div");
        line.append(bilingualElement("dt", figure[0]), bilingualElement("dd", figure[1], "num"));
        list.appendChild(line);
      });
      body.appendChild(list);
    }
    notes.forEach(function (note) {
      const paragraph = element("p", "assistant-note");
      paragraph.append(iconNode(2), bilingualElement("span", note));
      body.appendChild(paragraph);
    });
    if (answer.sources.length > 0) {
      body.appendChild(bilingualElement("p", ["المصادر", "Sources"], "ai-sources-title"));
      const list = element("ul", "assistant-sources");
      answer.sources.forEach(function (source) {
        const item = element("li");
        item.appendChild(bilingualElement("span", source));
        list.appendChild(item);
      });
      body.appendChild(list);
    }
    details.append(summary, body);
    card.appendChild(details);
  }

  if (answer.suggestions.length > 0) {
    const chips = element("div", "assistant-suggestions");
    answer.suggestions.forEach(function (question) {
      const button = bilingualElement("button", question, "ai-chip");
      button.type = "button";
      button.dataset.questionAr = question[0];
      button.dataset.questionEn = question[1];
      chips.appendChild(button);
    });
    card.appendChild(chips);
  }

  const footer = element("div", "ai-card-footer");
  const copy = element("button", "ai-icon-button");
  copy.type = "button";
  copy.dataset.action = "copy-answer";
  copy.dataset.arTitle = "نسخ الإجابة";
  copy.dataset.enTitle = "Copy the answer";
  copy.title = tx("نسخ الإجابة", "Copy the answer");
  copy.setAttribute("aria-label", copy.title);
  copy.appendChild(iconNode(3));
  footer.append(copy, element("span", "assistant-time ltr num", answer.asked_at || ""));
  card.appendChild(footer);

  row.append(templateNode("assistant-bot-template"), card);
  article.appendChild(row);
  return article;
}

function renderTyping() {
  const article = element("article", "ai-typing");
  article.setAttribute("aria-label", tx("المساعد يكتب", "The assistant is typing"));
  const bubble = element("div", "ai-bubble");
  for (let i = 0; i < 3; i++) bubble.appendChild(element("span"));
  article.append(templateNode("assistant-bot-template"), bubble);
  return article;
}

function scrollToLatest() {
  assistantScroll.scrollTop = assistantScroll.scrollHeight;
}

function resizeComposer() {
  assistantInput.style.height = "auto";
  assistantInput.style.height = Math.min(assistantInput.scrollHeight, 160) + "px";
  assistantCount.textContent = String(assistantInput.value.length);
  assistantSend.disabled = assistantBusy || assistantInput.value.trim() === "";
}

async function askAssistant(question) {
  if (assistantBusy) return;
  assistantError.textContent = "";
  if (question.trim() === "") {
    assistantError.textContent = errorMessage("QUESTION_REQUIRED");
    return;
  }
  const welcome = document.getElementById("assistant-welcome");
  if (welcome) welcome.remove();

  assistantBusy = true;
  resizeComposer();
  const typing = renderTyping();
  assistantThread.appendChild(typing);
  scrollToLatest();

  const result = await postJson("/api/assistant/ask.php", { question: question });
  typing.remove();
  assistantBusy = false;

  if (!result.ok) {
    assistantError.textContent = errorMessage(result.data.error || "generic");
    resizeComposer();
    return;
  }
  assistantThread.append(renderUserMessage(result.data.question), renderAnswer(result.data.answer));
  document.getElementById("assistant-clear").hidden = false;
  assistantInput.value = "";
  resizeComposer();
  assistantInput.focus();
  scrollToLatest();
}

/** The visible text of an answer card in the current language (text, numbers, caption). */
function answerText(card) {
  const parts = [];
  card.querySelectorAll(".assistant-text, .ai-highlight, .ai-caption").forEach(function (node) {
    parts.push(node.textContent.replace(/\s+/g, " ").trim());
  });
  return parts.join("\n");
}

if (assistantForm) {
  assistantForm.addEventListener("submit", function (event) {
    event.preventDefault();
    askAssistant(assistantInput.value);
  });
  assistantInput.addEventListener("keydown", function (event) {
    if (event.key === "Enter" && !event.shiftKey && !event.isComposing) {
      event.preventDefault();
      askAssistant(assistantInput.value);
    }
  });
  assistantInput.addEventListener("input", resizeComposer);

  // Suggested questions (sidebar and under answers) are asked in the current language
  document.querySelector(".ai-page").addEventListener("click", async function (event) {
    const question = event.target.closest("[data-question-ar]");
    if (question) {
      askAssistant(getLanguage() === "ar" ? question.dataset.questionAr : question.dataset.questionEn);
      return;
    }
    const copy = event.target.closest("[data-action='copy-answer']");
    if (copy) {
      try {
        await navigator.clipboard.writeText(answerText(copy.closest(".ai-card")));
        showToast(tx("تم نسخ الإجابة", "Answer copied"));
      } catch {
        showToast(tx("تعذّر النسخ", "Could not copy"), "error");
      }
    }
  });

  const more = document.getElementById("assistant-more");
  more.addEventListener("click", function () {
    const open = more.getAttribute("aria-expanded") !== "true";
    document.querySelectorAll("#assistant-suggestions .is-extra").forEach(function (item) { item.hidden = !open; });
    more.setAttribute("aria-expanded", open ? "true" : "false");
    const label = more.querySelector("[data-ar]");
    label.dataset.ar = open ? "عرض أقل" : "عرض المزيد";
    label.dataset.en = open ? "Show less" : "Show more";
    label.textContent = tx(label.dataset.ar, label.dataset.en);
  });

  document.getElementById("assistant-clear").addEventListener("click", async function () {
    const result = await postJson("/api/assistant/ask.php", { action: "clear" });
    if (result.ok) window.location.reload();
  });

  resizeComposer();
  scrollToLatest();
}
