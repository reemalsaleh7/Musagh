<?php
/*
 * MUSAGH assistant (insights.php, /api/assistant/ask.php).
 *
 * 1. Start the app:  musagh-php\scripts\start-app.cmd
 * 2. Run:            C:\xampp\php\php.exe musagh-php/tests/assistant_test.php
 *
 * Part 1 (no database): understanding questions in Arabic and English (digits, plurals, branches,
 * karats, weights, periods, codes) and the intent chosen.
 * Part 2 (test shop): every answer equals the shop's real records and the existing calculations,
 * unsupported topics are answered honestly, permissions, CSRF, validation, rate limit, session
 * history (30 messages), shop isolation, nothing is written.
 *
 * Test data only: shops TEST-..., emails @musagh-test.invalid. Deleted at the end. No gold rate is created.
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/assistant.php';

date_default_timezone_set('Asia/Bahrain');
$suffix = bin2hex(random_bytes(4));

/* ---------- 1. Understanding questions ---------- */

echo "1. Understanding questions\n";
$branches = [['id' => 1, 'name_ar' => 'المنامة', 'name_en' => 'Manama'], ['id' => 2, 'name_ar' => 'الرفاع', 'name_en' => 'Riffa']];
$types = list_item_types(0);
$cases = [
    ['كم سعر غرام الذهب عيار 21؟', 'gold_price', ['karat' => 21]],
    ['What is the price of 21K gold per gram?', 'gold_price', ['karat' => 21]],
    ['سعر 18', 'gold_price', ['karat' => 18]],
    ['كم قيمة ١٠ غرام عيار ٢١ مع المصنعية؟', 'gold_value', ['weight_mg' => 10000, 'karat' => 21, 'full' => true]],
    ['How much is 4.25 g of 18K?', 'gold_value', ['weight_mg' => 4250, 'karat' => 18, 'full' => false]],
    ['كم قطعة في المخزون؟', 'stock_count', []],
    ['كم خاتم في فرع المنامة؟', 'stock_count', ['type' => 'ring', 'branch' => 'Manama']],
    ['how many rings in Riffa', 'stock_count', ['type' => 'ring', 'branch' => 'Riffa']],
    ['كم الأساور عيار 18', 'stock_count', ['type' => 'bracelet', 'karat' => 18]],
    ['كم قيمة المخزون؟', 'stock_value', []],
    ['What is the stock worth?', 'stock_value', []],
    ['أي فرع فيه أكثر ذهب؟', 'branch_compare', []],
    ['ما أقدم القطع غير المباعة؟', 'oldest', []],
    ['What are the oldest unsold items?', 'oldest', []],
    ['كم قطعة سُجّلت هذا الأسبوع؟', 'registrations', ['period' => 'this_week']],
    ['How many items were registered last month?', 'registrations', ['period' => 'last_month']],
    ['ms 10023', 'item_lookup', ['code' => 'MS-10023']],
    ['كم مبيعات اليوم؟', 'sales', []],
    ['what is the profit this month', 'profit', []],
    ['كم طلب موافقة معلق؟', 'approvals', []],
    ['هل سيرتفع سعر الذهب غدا؟', 'forecast', []],
    ['ما رأيك بالطقس؟', 'unknown', []],
    ['مساعدة', 'help', []],
];
foreach ($cases as [$question, $intent, $expected]) {
    $understood = assistant_understand($question, $branches, $types);
    $ok = $understood['intent'] === $intent;
    foreach ($expected as $key => $value) {
        $actual = $understood['entities'][$key];
        $ok = $ok && ($key === 'branch' ? ($actual['name_en'] ?? null) === $value : $actual === $value);
    }
    check("\"{$question}\" -> {$intent}", $ok);
}
check('Arabic letters and digits are normalised (أ/إ/آ -> ا, ة -> ه, ى -> ي, ١٢ -> 12, no short vowels)',
    assistant_normalize('أَسْعارُ الذّهبِ إلى آخِرِ ١٢ ساعة') === 'اسعار الذهب الي اخر 12 ساعه');
check('"unsold" is not read as "sold"', assistant_understand('list the unsold items', $branches, $types)['intent'] !== 'sales');
check('the question language is detected (Arabic letters -> ar)', assistant_language('كم السعر') === 'ar' && assistant_language('price?') === 'en');

/* ---------- 2. Answers from a test shop ---------- */

function insert_row(PDO $database, string $sql, array $params): int
{
    $statement = $database->prepare($sql . ' RETURNING id');
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function create_shop(PDO $database, string $label, string $suffix, array $branches): array
{
    $shop = ['suffix' => $suffix, 'password' => random_password(), 'branches' => [], 'emails' => [], 'accounts' => []];
    $hash = password_hash($shop['password'], PASSWORD_DEFAULT);
    $shop['id'] = insert_row($database, "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES (:n, :n, :cr, 'active')",
        ['n' => 'Shop ' . $label, 'cr' => 'TEST-' . $label . '-' . $suffix]);
    $database->prepare('INSERT INTO shop_settings (shop_id) VALUES (:id)')->execute(['id' => $shop['id']]);
    foreach ($branches as $key => [$ar, $en]) {
        $shop['branches'][$key] = insert_row($database, 'INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:s, :ar, :en)',
            ['s' => $shop['id'], 'ar' => $ar, 'en' => $en]);
    }
    $people = ['manager' => ['manager', null], 'seller' => ['branch', reset($shop['branches'])]];
    foreach ($people as $key => [$role, $branch_id]) {
        $shop['emails'][$key] = $key . '-' . $label . '-' . $suffix . TEST_EMAIL_DOMAIN;
        $shop['accounts'][$key] = insert_row($database,
            "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status, can_sell)
             VALUES (:r, :s, :b, :n, :n, :e, :h, 'active', 't')",
            ['r' => $role, 's' => $shop['id'], 'b' => $branch_id, 'n' => 'User ' . $key, 'e' => $shop['emails'][$key], 'h' => $hash]);
    }
    return $shop;
}

function add_item(PDO $database, array $shop, string $branch, string $type, int $karat, int $weight_mg, int $cost_fils, string $status, int $days_ago): array
{
    $code = 'MS-9' . random_int(10000000, 99999999);
    $id = insert_row($database,
        "INSERT INTO items (code, shop_id, branch_id, item_type, karat, weight_mg, cost_fils, making_basis, making_value, status, created_by, created_at)
         VALUES (:code, :s, :b, :t, :k, :w, :c, 'per_gram', 2000, :status, :by, now() - make_interval(days => :days))",
        ['code' => $code, 's' => $shop['id'], 'b' => $shop['branches'][$branch], 't' => $type, 'k' => $karat, 'w' => $weight_mg, 'c' => $cost_fils,
         'status' => $status, 'by' => $shop['accounts']['manager'], 'days' => $days_ago]);
    return ['id' => $id, 'code' => $code];
}

function delete_test_data(PDO $database, string $suffix): void
{
    $shop_ids = $database->query("SELECT id FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchAll(PDO::FETCH_COLUMN);
    if ($shop_ids !== []) {
        $shops = implode(',', array_map('intval', $shop_ids));
        foreach (['activity_log', 'items'] as $table) {
            $database->exec("DELETE FROM {$table} WHERE shop_id IN ({$shops})");
        }
        $database->exec("DELETE FROM accounts WHERE shop_id IN ({$shops})");
        foreach (['branches', 'shop_settings'] as $table) {
            $database->exec("DELETE FROM {$table} WHERE shop_id IN ({$shops})");
        }
        $database->exec("DELETE FROM shops WHERE id IN ({$shops})");
    }
    $database->prepare('DELETE FROM login_attempts WHERE email LIKE :p')->execute(['p' => '%' . TEST_EMAIL_DOMAIN]);
}

function signed_in(array $shop, string $who): array
{
    $browser = new_browser();
    log_in($browser, $shop['emails'][$who], $shop['password']);
    return $browser;
}

/** Asks one question; returns the HTTP status and the answer. */
function ask(array &$browser, string $question): array
{
    $response = post_api($browser, '/api/assistant/ask.php', ['question' => $question]);
    return ['status' => $response['status'], 'answer' => $response['json']['answer'] ?? [], 'error' => $response['json']['error'] ?? null];
}

/** The value of a figure by its English label. */
function figure(array $answer, string $label_en): ?string
{
    foreach ($answer['figures'] ?? [] as [$label, $value]) {
        if ($label[1] === $label_en) {
            return $value[1];
        }
    }
    return null;
}

$database = get_database_connection();
$counts = fn () => $database->query(
    "SELECT (SELECT COUNT(*) FROM items) || '/' || (SELECT COUNT(*) FROM gold_rates) || '/' || (SELECT COUNT(*) FROM shop_settings) || '/' ||
            (SELECT COUNT(*) FROM sales) || '/' || (SELECT COUNT(*) FROM shops WHERE cr_number NOT LIKE 'TEST-%') || '/' ||
            (SELECT COUNT(*) FROM accounts WHERE email NOT LIKE '%" . TEST_EMAIL_DOMAIN . "')"
)->fetchColumn();
$real_before = $database->query("SELECT (SELECT COUNT(*) FROM shops WHERE cr_number NOT LIKE 'TEST-%') || '/' || (SELECT COUNT(*) FROM items) || '/' || (SELECT COUNT(*) FROM gold_rates)")->fetchColumn();

try {
    $main = create_shop($database, 'MAIN', $suffix, ['A' => ['المنامة', 'Manama'], 'B' => ['الرفاع', 'Riffa']]);
    $other = create_shop($database, 'OTHER', $suffix, ['X' => ['المنامة', 'Manama']]);
    // MAIN unsold: Manama ring 21K 10 g (today), ring 18K 5 g (400 days), necklace 21K 7 g in transit;
    //              Riffa bracelet 22K 3 g, ring 24K 2 g awaiting inspection. Plus one sold ring (not counted).
    $today_item = add_item($database, $main, 'A', 'ring', 21, 10000, 100000, 'available', 0);
    $old_item = add_item($database, $main, 'A', 'ring', 18, 5000, 50000, 'available', 400);
    add_item($database, $main, 'A', 'necklace', 21, 7000, 70000, 'in_transit', 30);
    add_item($database, $main, 'B', 'bracelet', 22, 3000, 30000, 'available', 10);
    add_item($database, $main, 'B', 'ring', 24, 2000, 20000, 'pending_inspection', 5);
    add_item($database, $main, 'A', 'ring', 21, 4000, 40000, 'sold', 60);
    $other_item = add_item($database, $other, 'X', 'ring', 21, 999000, 9990000, 'available', 1000);   // Another shop's "Manama"
    $before = $counts();
    $rate = get_latest_gold_rate();

    echo "\n2. Permissions and validation\n";
    $visitor = new_browser();
    check('visitors are sent to sign in', http_request($visitor, 'GET', '/insights.php', null, false)['location'] === '/index.php');
    check('visitors cannot ask (401)', post_api($visitor, '/api/assistant/ask.php', ['question' => 'x'])['status'] === 401);
    $seller = signed_in($main, 'seller');
    check('a branch account cannot open the assistant (403)', http_request($seller, 'GET', '/insights.php', null, false)['status'] === 403);
    check('a branch account cannot ask (403)', post_api($seller, '/api/assistant/ask.php', ['question' => 'كم سعر الذهب'])['status'] === 403);
    $manager = signed_in($main, 'manager');
    $page = http_request($manager, 'GET', '/insights.php', null, false);
    check('the manager opens the assistant (200) with a welcome message and example questions', $page['status'] === 200
        && str_contains($page['body'], 'data-intent="help"') && substr_count($page['body'], 'data-question-ar=') === 13);
    // The assistant carries the shop's name ("مساعد {shop} الذكي" / "{shop} Assistant") and a small "by Musagh" line
    check('the header shows the shop\'s assistant name and "by Musagh", with the shop logo or the assistant icon',
        preg_match('/<h1 class="ai-title" data-ar="مساعد [^"]+ الذكي" data-en="[^"]+ Assistant">/u', $page['body']) === 1
        && str_contains($page['body'], 'class="ai-by-musagh"') && !str_contains($page['body'], 'MUSAGH AI Assistant')
        && (str_contains($page['body'], 'class="ai-mark"') || str_contains($page['body'], 'class="ai-mark ai-shop-logo"')));
    check('two columns: the suggestions sidebar and the chat, with the composer inside the chat column',
        preg_match('/<div class="ai-layout">\s*<aside class="ai-side".*?<section class="ai-main".*?<div class="ai-chat-scroll".*?<form class="ai-composer"/s', $page['body']) === 1);
    check('the sidebar lists the 13 suggested questions, 5 shown and 8 behind "Show more"',
        substr_count($page['body'], 'class="ai-side-question"') === 13 && substr_count($page['body'], 'class="is-extra" hidden') === 8
        && str_contains($page['body'], 'id="assistant-more" aria-expanded="false"'));
    check('the welcome state is not a chat message, and "New chat" is hidden until there is a conversation',
        str_contains($page['body'], 'id="assistant-welcome"') && !str_contains($page['body'], 'class="assistant-message ')
        && preg_match('/id="assistant-clear" hidden>/', $page['body']) === 1);
    check('the composer: a growing text box limited to 300 characters, a send button and a counter',
        preg_match('/<textarea class="ai-composer-input" id="assistant-question"[^>]*maxlength="300"/', $page['body']) === 1
        && str_contains($page['body'], 'id="assistant-send"') && str_contains($page['body'], 'id="assistant-count"'));
    $wrong = $manager;
    $wrong['csrf'] = 'wrong';
    check('a question without the right CSRF token is refused (403)', post_api($wrong, '/api/assistant/ask.php', ['question' => 'x'])['status'] === 403);
    check('GET instead of POST is refused (405)', http_request($manager, 'GET', '/api/assistant/ask.php', null, false)['status'] === 405);
    check('an empty question is refused (QUESTION_REQUIRED)', ask($manager, '   ')['error'] === 'QUESTION_REQUIRED');
    check('a question over 300 characters is refused (QUESTION_TOO_LONG)', ask($manager, str_repeat('ذ', 301))['error'] === 'QUESTION_TOO_LONG');

    echo "\n3. Answers from the shop's records\n";
    $a = ask($manager, 'كم سعر غرام الذهب عيار 21؟')['answer'];
    if ($rate === null) {
        check('gold price: without a saved rate the assistant says so (no number)', $a['intent'] === 'gold_price' && $a['figures'] === []);
    } else {
        $rate_21 = karat_rate_from_24k((int) $rate['price_per_unit_fils'], 21);
        check('gold price: 21K = 24K x 21 / 24 from the saved rate (' . format_fils_as_bhd($rate_21) . ' BHD/g)',
            $a['intent'] === 'gold_price' && figure($a, '21K') === format_fils_as_bhd($rate_21) . ' BHD/g');
        check('gold price: the source names the provider and fetch time, and the rule', str_contains($a['sources'][0][1], $rate['source'])
            && str_contains($a['sources'][1][1], '24K rate x karat / 24'));
        check('gold price: the large number repeats the same figure (' . format_fils_as_bhd($rate_21) . ' BHD / g, label 21K)',
            ($a['highlights'][0]['number'] ?? '') === format_fils_as_bhd($rate_21) && $a['highlights'][0]['unit'][1] === 'BHD / g'
            && $a['highlights'][0]['label'][1] === '21K' && count($a['highlights']) === 1);

        $a = ask($manager, 'كم قيمة ١٠ غرام عيار ٢١ مع المصنعية؟')['answer'];
        check('gold value: 10 g of 21K = ' . format_fils_as_bhd(round_div(10000 * $rate_21, 1000)) . ' BHD of raw gold',
            figure($a, 'Raw gold value') === format_fils_as_bhd(round_div(10000 * $rate_21, 1000)) . ' BHD' && figure($a, 'Weight') === '10.000 g');
        if (get_gold_rate_status($rate, 24) === 'fresh') {
            $settings = $database->query('SELECT * FROM shop_settings WHERE shop_id = ' . $main['id'])->fetch();
            $line = price_item_line(['weight_mg' => 10000, 'making_basis' => $settings['making_basis'], 'making_value' => (int) $settings['making_value'],
                'fees_fils' => (int) $settings['fees_default_fils']], $rate_21);
            $totals = price_quote([$line], 0, ['enabled' => (bool) $settings['tax_enabled'], 'rate_bp' => (int) $settings['tax_rate_bp'], 'base' => $settings['tax_base']])['totals'];
            check('gold value with making charges: the existing pricing code with the shop defaults (total ' . format_fils_as_bhd($totals['total_fils']) . ')',
                figure($a, 'Estimated total') === format_fils_as_bhd($totals['total_fils']) . ' BHD' && figure($a, 'VAT') === format_fils_as_bhd($totals['vat_fils']) . ' BHD');
        } else {
            check('gold value with making charges: refused with an out-of-date rate (no full price)', figure($a, 'Estimated total') === null && count($a['notes']) > 0);
        }
    }
    $a = ask($manager, 'How much is 10 g?')['answer'];
    check('gold value without a karat: it asks which karat, with no number', $a['intent'] === 'gold_value' && $a['figures'] === [] && str_contains($a['text'][1], 'Which karat'));

    $a = ask($manager, 'كم قطعة في المخزون؟')['answer'];
    check('stock: 5 unsold items, 27.000 g (the sold item and the other shop are not counted)', str_contains($a['text'][1], '5 unsold items')
        && figure($a, 'Total weight') === '27.000 g' && figure($a, 'Available') === '3' && figure($a, 'In transit between branches') === '1'
        && figure($a, 'Awaiting inspection') === '1');
    check('stock: the large numbers are 5 items and 27.000 g', array_column($a['highlights'], 'number') === ['5', '27.000']);
    $a = ask($manager, 'كم خاتم في فرع المنامة؟')['answer'];
    check('rings in Manama: 2 items, 15.000 g (not the other shop\'s Manama ring)', str_contains($a['text'][1], '2 unsold items') && figure($a, 'Total weight') === '15.000 g'
        && str_contains($a['sources'][1][1], 'Manama') && str_contains($a['sources'][1][1], 'Ring'));
    $a = ask($manager, 'how many bracelets 22k')['answer'];
    check('bracelets 22K: 1 item', str_contains($a['text'][1], '1 unsold items'));

    $a = ask($manager, 'كم قيمة المخزون؟')['answer'];
    if ($rate !== null) {
        $value = gold_value_for_weights([24 => 2000, 22 => 3000, 21 => 17000, 18 => 5000], $rate);
        check('stock value: the gold value of the unsold weights per karat (' . format_fils_as_bhd($value) . ' BHD), cost 270.000 for the manager',
            figure($a, 'Estimated gold value') === format_fils_as_bhd($value) . ' BHD' && figure($a, 'Purchase cost') === '270.000 BHD');
    }
    $a = ask($manager, 'أي فرع فيه أكثر ذهب؟')['answer'];
    check('branch comparison: Manama first (3 items, 22.000 g), then Riffa (2, 5.000 g)', str_contains($a['text'][1], 'Manama')
        && figure($a, 'Manama') === '3 items · 22.000 g' && figure($a, 'Riffa') === '2 items · 5.000 g');
    $a = ask($manager, 'ما أقدم القطع غير المباعة؟')['answer'];
    check('oldest unsold items: the 400-day ring first', ($a['figures'][0][0][1] ?? '') === $old_item['code'] && str_starts_with($a['figures'][0][1][1], '400 days'));
    $a = ask($manager, strtolower($today_item['code']))['answer'];
    check('item by code (any letter case): status, branch, karat, weight and a link', $a['intent'] === 'item_lookup' && str_contains($a['text'][1], 'Available in Manama')
        && figure($a, 'Weight') === '10.000 g' && figure($a, 'Karat') === '21K' && $a['link'] === '/item.php?id=' . $today_item['id']);
    $a = ask($manager, $other_item['code'])['answer'];
    check("another shop's item code is not found", str_contains($a['text'][1], 'found no item') && $a['figures'] === []);
    $a = ask($manager, 'كم قطعة سُجّلت اليوم؟')['answer'];
    check('registered today: 1 item, 10.000 g, with the Bahrain time range and a "not a stock balance" note', $a['intent'] === 'registrations'
        && figure($a, 'Items registered') === '1' && figure($a, 'Weight') === '10.000 g' && str_contains($a['sources'][0][1], 'Bahrain time')
        && str_contains($a['notes'][0][1], 'not the stock balance'));

    echo "\n4. Honest answers when data is not available here\n";
    $manager2 = signed_in($main, 'manager');   // A new session (each session may ask 20 questions a minute)
    $a = ask($manager2, 'هل سيرتفع سعر الذهب غدا؟')['answer'];
    check('"forecast": says it is not available, with no figures', $a['intent'] === 'forecast' && $a['figures'] === [] && count($a['suggestions']) === 3);
    // Profit is answered now (gross sales profit, sales_profit_test.php); a shop that never sold gets "no data" in words
    $a = ask($manager2, 'what is the profit')['answer'];
    check('"what is the profit" in a shop that never sold: "no data" in words, no figure', $a['intent'] === 'profit' && $a['figures'] === [] && str_contains($a['text'][1], 'no data'));
    // Sales and approvals are answered now (details in assistant_data_test.php)
    $a = ask($manager2, 'كم مبيعات اليوم؟')['answer'];
    check('sales in a shop that never sold: "no data" in words, no figure', $a['intent'] === 'sales' && $a['figures'] === [] && str_contains($a['text'][1], 'no data'));
    $a = ask($manager2, 'كم طلب موافقة معلق؟')['answer'];
    check('pending approvals: the item awaiting inspection is counted', $a['intent'] === 'approvals' && figure($a, 'Items awaiting inspection') === '1');
    $a = ask($manager2, 'ما رأيك بالطقس؟')['answer'];
    check('an unknown question: says so and suggests 13 questions', $a['intent'] === 'unknown' && str_contains($a['text'][1], 'did not understand') && count($a['suggestions']) === 13);
    $a = ask($manager2, 'What is the price of 21K gold per gram?')['answer'];
    check('an English question is marked English, and every answer has both languages', $a['language'] === 'en' && $a['text'][0] !== '' && $a['text'][1] !== '');

    echo "\n5. Shop isolation, history, rate limit, read only\n";
    $other_manager = signed_in($other, 'manager');
    $a = ask($other_manager, 'كم قطعة في المخزون؟')['answer'];
    check("the other shop's manager gets their own stock (1 item, 999.000 g)", str_contains($a['text'][1], '1 unsold items') && figure($a, 'Total weight') === '999.000 g');
    ask($manager2, '<script>alert(1)</script>');
    $page = http_request($manager2, 'GET', '/insights.php', null, false)['body'];
    check('the conversation is kept in the session and shown again on the page', substr_count($page, 'assistant-message-user') === 7
        && substr_count($page, 'data-intent="help"') === 0);   // The welcome message is only for an empty conversation
    check('answer cards: short text first, large numbers, then the figures and sources inside "More details"',
        preg_match('/<div class="ai-card">\s*<p class="assistant-text".*?<div class="ai-highlights.*?class="ai-highlight-number num ltr">.*?<details class="ai-details">\s*<summary>.*?More details.*?<dl class="assistant-figures">/s', $page) === 1);
    check('each answer card has a "Copy the answer" button', substr_count($page, 'data-action="copy-answer"') === substr_count($page, 'class="ai-card"'));
    check('a question is shown as text, never run (XSS)', !str_contains($page, '<script>alert(1)</script>') && str_contains($page, '&lt;script&gt;alert(1)&lt;/script&gt;'));
    check('the conversation belongs to its session (another session does not see it)', !str_contains(http_request($other_manager, 'GET', '/insights.php', null, false)['body'], 'alert(1)'));

    $history_browser = signed_in($main, 'manager');
    for ($i = 1; $i <= 16; $i++) {
        ask($history_browser, 'سعر ' . (in_array($i % 4, [0, 1], true) ? 18 : 21) . ' رقم ' . $i);
    }
    $page = http_request($history_browser, 'GET', '/insights.php', null, false)['body'];
    check('only the last 30 messages are kept (16 questions = 32 messages -> 30)', substr_count($page, 'class="assistant-message ') === 30
        && !str_contains($page, 'رقم 1<') && str_contains($page, 'رقم 16<'));
    $cleared = post_api($history_browser, '/api/assistant/ask.php', ['action' => 'clear']);
    check('"Clear the conversation" empties it (the welcome message is back)', $cleared['status'] === 200
        && str_contains(http_request($history_browser, 'GET', '/insights.php', null, false)['body'], 'data-intent="help"'));

    $limit_browser = signed_in($main, 'manager');
    $statuses = [];
    for ($i = 1; $i <= 21; $i++) {
        $statuses[] = ask($limit_browser, 'سعر 21')['status'];
    }
    check('rate limit: 20 questions a minute, the 21st is refused (RATE_LIMITED, 429)', count(array_filter($statuses, fn ($s) => $s === 200)) === 20 && end($statuses) === 429);

    check('nothing was written: items, gold rates, settings, sales, shops and accounts are the same', $counts() === $before);
} finally {
    delete_test_data($database, $suffix);
}

echo "\nCleanup\n";
check('all test shops and items were removed', (int) $database->query("SELECT COUNT(*) FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchColumn() === 0);
check('real shops, items and gold rates are untouched', $database->query("SELECT (SELECT COUNT(*) FROM shops WHERE cr_number NOT LIKE 'TEST-%') || '/' || (SELECT COUNT(*) FROM items) || '/' || (SELECT COUNT(*) FROM gold_rates)")->fetchColumn() === $real_before);

print_summary_and_exit();
