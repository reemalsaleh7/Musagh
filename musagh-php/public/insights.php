<?php
/*
 * Insights: MUSAGH AI Assistant / مساعد مُصاغ الذكي (FR26), for shop managers (capability 'insights').
 *
 * A free, rule-based assistant (src/assistant.php): fixed question types answered from the manager's
 * own shop data with the existing calculations, read only. It never calls an external AI service and
 * never estimates what is not recorded (sales, approvals and forecasts are answered as unavailable).
 *
 * Layout (desktop): a header (icon, the name in the page language with the other language as a
 * subtitle), then two columns: a sidebar ("New chat" and suggested questions) on the LEFT and the
 * chat on the RIGHT (the chat thread is
 * centred, at most 850px wide), with the composer at the bottom of the chat column. On narrow
 * screens it becomes one column. Answers are cards: short text, the main numbers shown large,
 * a short note, and "More details" (calculation, notes, filters, sources) that expands in place.
 *
 * The conversation (last 30 messages) is kept in the session. assets/js/assistant.js sends questions
 * to /api/assistant/ask.php and builds answers with the same markup as render_assistant_message().
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/assistant.php';

$account = require_capability_page('insights');
$history = assistant_history();

/** Icons for the suggested questions, in the order of assistant_examples(). */
const ASSISTANT_EXAMPLE_ICONS = ['chart-column', 'circle-check', 'trending-up', 'package', 'store', 'undo-2', 'arrow-left-right',
                                 'coins', 'scale', 'building-2', 'clock', 'history'];
const ASSISTANT_SIDEBAR_VISIBLE = 5;

function bot_avatar(string $class): string
{
    return '<span class="' . $class . '" aria-hidden="true">' . icon('bot') . '</span>';
}

/** Suggestion chips under an answer (they ask in the page language). */
function render_suggestion_chips(array $suggestions): void
{
    ?>
    <div class="assistant-suggestions">
      <?php foreach ($suggestions as [$question_ar, $question_en]): ?>
        <button type="button" class="ai-chip" data-question-ar="<?= escape_html($question_ar) ?>"
                data-question-en="<?= escape_html($question_en) ?>"><?= bilingual($question_ar, $question_en) ?></button>
      <?php endforeach; ?>
    </div>
    <?php
}

/** One message: a question (user) or an answer card (assistant). */
function render_assistant_message(array $message): void
{
    if ($message['role'] === 'user') {
        ?>
        <article class="assistant-message assistant-message-user">
          <div class="ai-row">
            <span class="ai-user-avatar" aria-hidden="true"><?= icon('user-round') ?></span>
            <div class="ai-bubble"><p class="assistant-text" dir="auto"><?= escape_html($message['text']) ?></p></div>
          </div>
          <span class="assistant-time ltr num"><?= escape_html($message['asked_at'] ?? '') ?></span>
        </article>
        <?php
        return;
    }
    $highlights = $message['highlights'] ?? [];
    $notes = $message['notes'];
    $caption = $notes === [] ? null : array_shift($notes);   // The first note is shown under the numbers
    $has_details = $message['figures'] !== [] || $notes !== [] || $message['sources'] !== [];
    ?>
    <article class="assistant-message assistant-message-assistant" data-intent="<?= escape_html($message['intent']) ?>">
      <div class="ai-row">
        <?= bot_avatar('ai-bot-avatar') ?>
        <div class="ai-card">
          <?= bilingual($message['text'][0], $message['text'][1], 'p', 'assistant-text') ?>
          <?php if ($highlights !== []): ?>
            <div class="ai-highlights<?= count($highlights) > 1 ? ' ai-highlights-many' : '' ?>">
              <?php foreach ($highlights as $item): ?>
                <div class="ai-highlight">
                  <?= bilingual($item['label'][0], $item['label'][1], 'span', 'ai-highlight-label') ?>
                  <span class="ai-highlight-figure">
                    <span class="ai-highlight-number num ltr"><?= escape_html($item['number']) ?></span>
                    <?= bilingual($item['unit'][0], $item['unit'][1], 'span', 'ai-highlight-unit') ?>
                  </span>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
          <?php if ($caption !== null): ?>
            <?= bilingual($caption[0], $caption[1], 'p', 'ai-caption') ?>
          <?php endif; ?>
          <?php if (!empty($message['link'])): ?>
            <a class="ai-link" href="<?= escape_html($message['link']) ?>"><?= bilingual(...($message['link_label'] ?? ['فتح صفحة القطعة', 'Open the item page'])) ?></a>
          <?php endif; ?>
          <?php if ($has_details): ?>
            <details class="ai-details">
              <summary><?= icon('receipt-text') ?><?= bilingual('تفاصيل إضافية', 'More details') ?><?= icon('chevron-down', 'icon ai-details-chevron') ?></summary>
              <div class="ai-details-body">
                <?php if ($message['figures'] !== []): ?>
                  <dl class="assistant-figures">
                    <?php foreach ($message['figures'] as [$label, $value]): ?>
                      <div><?= bilingual($label[0], $label[1], 'dt') ?><?= bilingual($value[0], $value[1], 'dd', 'num') ?></div>
                    <?php endforeach; ?>
                  </dl>
                <?php endif; ?>
                <?php foreach ($notes as [$note_ar, $note_en]): ?>
                  <p class="assistant-note"><?= icon('info') ?><?= bilingual($note_ar, $note_en) ?></p>
                <?php endforeach; ?>
                <?php if ($message['sources'] !== []): ?>
                  <?= bilingual('المصادر', 'Sources', 'p', 'ai-sources-title') ?>
                  <ul class="assistant-sources">
                    <?php foreach ($message['sources'] as [$source_ar, $source_en]): ?>
                      <li><?= bilingual($source_ar, $source_en) ?></li>
                    <?php endforeach; ?>
                  </ul>
                <?php endif; ?>
              </div>
            </details>
          <?php endif; ?>
          <?php if ($message['suggestions'] !== []): ?>
            <?php render_suggestion_chips($message['suggestions']); ?>
          <?php endif; ?>
          <div class="ai-card-footer">
            <button type="button" class="ai-icon-button" data-action="copy-answer" data-ar-title="نسخ الإجابة" data-en-title="Copy the answer"
                    title="<?= tx('نسخ الإجابة', 'Copy the answer') ?>" aria-label="<?= tx('نسخ الإجابة', 'Copy the answer') ?>"><?= icon('copy') ?></button>
            <span class="assistant-time ltr num"><?= escape_html($message['asked_at'] ?? '') ?></span>
          </div>
        </div>
      </div>
    </article>
    <?php
}

// The assistant carries the shop's name and logo ("مساعد مجوهرات الدانة الذكي" / "Al Dana Jewellery Assistant"), with a
// small "by Musagh" line. English falls back to the Arabic name when the shop has no English name.
$assistant_shop = get_account_shop($account);
$shop_ar = trim((string) ($assistant_shop['name_ar'] ?? ''));
$shop_en = trim((string) ($assistant_shop['name_en'] ?? ''));
$assistant_name_ar = $shop_ar !== '' ? 'مساعد ' . $shop_ar . ' الذكي' : ($shop_en !== '' ? 'مساعد ' . $shop_en . ' الذكي' : 'المساعد الذكي');
$assistant_name_en = ($shop_en !== '' ? $shop_en : ($shop_ar !== '' ? $shop_ar : 'Shop')) . ' Assistant';
$assistant_logo = resolve_account_logo($account);
render_app_start($account, '/insights.php', $assistant_name_en);
?>
<div class="ai-page">
  <header class="ai-page-header">
    <?php if ($assistant_logo): ?>
      <span class="ai-mark ai-shop-logo" aria-hidden="true"><img src="<?= escape_html($assistant_logo['url']) ?>" alt=""></span>
    <?php else: ?>
      <?= bot_avatar('ai-mark') ?>
    <?php endif; ?>
    <div class="ai-page-heading">
      <div class="ai-title-group">
        <?= bilingual($assistant_name_ar, $assistant_name_en, 'h1', 'ai-title') ?>
        <span class="ai-by-musagh"><?= bilingual('بواسطة مُصاغ', 'by Musagh') ?></span>
      </div>
      <?= bilingual('اسأل عن أسعار الذهب، والمخزون، والفروع، وقيمة القطع، وسأجيبك من بيانات محلك فقط.',
          'Ask about gold prices, stock, branches and item values; I answer from your shop\'s data only.', 'p', 'ai-page-text') ?>
    </div>
  </header>

  <div class="ai-layout">
    <aside class="ai-side" aria-label="<?= tx('أسئلة مقترحة', 'Suggested questions') ?>" data-ar-title="أسئلة مقترحة" data-en-title="Suggested questions">
      <button type="button" class="button button-outline ai-new-chat" id="assistant-clear"<?= $history === [] ? ' hidden' : '' ?>>
        <?= icon('plus') ?><?= bilingual('محادثة جديدة', 'New chat') ?>
      </button>
      <h2 class="ai-side-title"><?= icon('sparkles') ?><?= bilingual('ابدأ بسؤال مقترح', 'Start with a suggestion') ?></h2>
      <ul class="ai-side-list" id="assistant-suggestions">
        <?php foreach (assistant_examples() as $index => [$question_ar, $question_en]): ?>
          <li<?= $index >= ASSISTANT_SIDEBAR_VISIBLE ? ' class="is-extra" hidden' : '' ?>>
            <button type="button" class="ai-side-question" data-question-ar="<?= escape_html($question_ar) ?>" data-question-en="<?= escape_html($question_en) ?>">
              <?= icon(ASSISTANT_EXAMPLE_ICONS[$index] ?? 'sparkles') ?><?= bilingual($question_ar, $question_en) ?>
            </button>
          </li>
        <?php endforeach; ?>
      </ul>
      <button type="button" class="ai-side-more" id="assistant-more" aria-expanded="false" aria-controls="assistant-suggestions">
        <?= bilingual('عرض المزيد', 'Show more') ?><?= icon('chevron-down') ?>
      </button>
      <p class="ai-side-note"><?= bilingual(
          'مساعد قائم على قواعد ثابتة، دون أي خدمة ذكاء اصطناعي خارجية. يقرأ بيانات محلك فقط ولا يغيّر شيئًا، ولا يقدّم توقعات. يعرض إجمالي ربح المبيعات من التكلفة المحفوظة وقت البيع، ولا يشمل الرواتب والإيجار والمصاريف التشغيلية. تُحفظ آخر 30 رسالة في جلستك فقط.',
          'A rule-based assistant with no external AI service. It only reads your shop\'s data and never changes it, and gives no forecasts. It shows the gross sales profit from the cost saved at the time of sale, excluding salaries, rent and operating expenses. The last 30 messages are kept in your session only.') ?></p>
    </aside>

    <section class="ai-main" aria-label="<?= tx('المحادثة', 'Conversation') ?>" data-ar-title="المحادثة" data-en-title="Conversation">
      <div class="ai-chat-scroll" id="assistant-scroll">
        <div class="ai-thread" id="assistant-messages" aria-live="polite">
          <?php if ($history === []): ?>
            <div class="ai-welcome" id="assistant-welcome" data-intent="help">
              <?= bot_avatar('ai-mark ai-mark-large') ?>
              <?= bilingual('كيف أساعدك اليوم؟', 'How can I help you today?', 'h2', 'ai-welcome-title') ?>
              <?= bilingual('اختر سؤالًا من القائمة، أو اكتب سؤالك عن أسعار الذهب أو المخزون أو الفروع، أو ابحث برمز القطعة.',
                  'Pick a question from the list, or type your own about gold prices, stock or branches, or search an item by its code.', 'p', 'ai-welcome-text') ?>
            </div>
          <?php else: ?>
            <?php foreach ($history as $message): ?>
              <?php render_assistant_message($message); ?>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>

      <form class="ai-composer" id="assistant-form" novalidate>
        <div class="ai-composer-box">
          <label class="visually-hidden" for="assistant-question" data-ar="سؤالك" data-en="Your question"><?= tx('سؤالك', 'Your question') ?></label>
          <textarea class="ai-composer-input" id="assistant-question" name="question" rows="1" dir="auto" autocomplete="off"
                    maxlength="<?= ASSISTANT_MAX_QUESTION_LENGTH ?>"
                    data-ar-placeholder="اكتب سؤالك هنا…" data-en-placeholder="Type your question here…"
                    placeholder="<?= tx('اكتب سؤالك هنا…', 'Type your question here…') ?>"></textarea>
          <button type="submit" class="ai-send" id="assistant-send" data-ar-title="إرسال" data-en-title="Send" title="<?= tx('إرسال', 'Send') ?>"
                  aria-label="<?= tx('إرسال', 'Send') ?>"><?= icon('send') ?></button>
        </div>
        <div class="ai-composer-meta">
          <?= bilingual('Enter للإرسال · Shift + Enter لسطر جديد', 'Enter to send · Shift + Enter for a new line', 'span') ?>
          <span class="ltr num"><span id="assistant-count">0</span>/<?= ASSISTANT_MAX_QUESTION_LENGTH ?></span>
        </div>
        <p class="field-error" id="assistant-error" role="alert"></p>
      </form>
    </section>
  </div>

  <template id="assistant-bot-template"><?= bot_avatar('ai-bot-avatar') ?></template>
  <template id="assistant-user-template"><span class="ai-user-avatar" aria-hidden="true"><?= icon('user-round') ?></span></template>
  <template id="assistant-icons-template"><?= icon('receipt-text') ?><?= icon('chevron-down', 'icon ai-details-chevron') ?><?= icon('info') ?><?= icon('copy') ?></template>
</div>
<?php
render_app_end(['/assets/js/assistant.js']);
