<?php
/*
 * MUSAGH assistant for shop managers (insights.php, /api/assistant/ask.php).
 *
 * A free, rule-based assistant: no AI service, no model. A question is normalised (Arabic letters,
 * digits, short vowels), matched to one of a fixed set of intents by keywords, and answered from
 * read-only queries on the manager's own shop, reusing the existing calculations:
 *   gold price per karat ........... gold_rates.php (24K x karat / 24)
 *   gold value of a weight ......... pricing.php (price_item_line / price_quote for a full price)
 *   stock, value, branches, oldest . inventory_reports.php (build_inventory_reports)
 *   item by code ................... items of the shop
 *   items registered in a period ... items.created_at, Bahrain time (report_periods.php)
 *   gross sales, refunds, net ...... dashboard.php (get_period_sales_summary), per branch too
 *   pending approvals .............. approvals.php (count_pending_approvals)
 *   transfers ...................... dashboard.php (get_pending_counts) + inventory_movements.php
 *                                    (build_movement_report) for the period's movements
 * Every answer carries the figures it is based on and their sources. "No data" (nothing was ever
 * recorded) is said in words, never shown as zero. Profit and forecasts are answered honestly as
 * "not available": nothing is estimated. Sales, transfers and branch sales also need the
 * 'reports' capability, approvals the 'approve' capability (both manager-only today).
 *
 * Answers are returned in both languages (text pairs [Arabic, English]) so the page can switch
 * language without asking again. The text of a question never reaches SQL.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/gold_rates.php';
require_once __DIR__ . '/pricing.php';
require_once __DIR__ . '/inventory_reports.php';
require_once __DIR__ . '/report_periods.php';
require_once __DIR__ . '/dashboard.php';
require_once __DIR__ . '/sales_reports.php';
require_once __DIR__ . '/inventory_movements.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/views/i18n.php';

const ASSISTANT_MAX_QUESTION_LENGTH = 300;
const ASSISTANT_HISTORY_LIMIT = 30;          // Messages kept in the session (questions and answers)
const ASSISTANT_RATE_LIMIT = 20;             // Questions per minute and session
const ASSISTANT_RATE_WINDOW_SECONDS = 60;
const ASSISTANT_OLDEST_SHOWN = 5;

/* ---------- Understanding the question ---------- */

/** Lower case, Latin digits, no short vowels, one spelling for alef / ya / ta marbuta, single spaces. */
function assistant_normalize(string $text): string
{
    $text = strtr($text, [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٫' => '.', '،' => ' ', '؟' => ' ',
    ]);
    $text = mb_strtolower($text);
    $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text);
    $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي']);
    $text = preg_replace('/[^\p{L}\p{N}.\-]+/u', ' ', $text);
    return trim(preg_replace('/\s+/u', ' ', $text));
}

/** The question's language: Arabic when it has Arabic letters. */
function assistant_language(string $question): string
{
    return preg_match('/\p{Arabic}/u', $question) ? 'ar' : 'en';
}

/**
 * True when a word of the normalised text STARTS with one of the keywords (so "unsold" is not
 * "sold"). Arabic words may carry a short prefix: ال، و، ب، ل، بال، وال، لل ("بالمخزون" = "مخزون").
 */
function assistant_has(string $normalized, array $keywords): bool
{
    foreach ($keywords as $keyword) {
        $word = preg_quote(assistant_normalize($keyword), '/');
        if ($word !== '' && preg_match('/(?:^|\s)(?:وال|بال|لل|ال|و|ب|ل)?' . $word . '/u', $normalized)) {
            return true;
        }
    }
    return false;
}

/** A weight such as "10 g", "4.250 grams", "١٠ غرام" -> milligrams, or null. */
function assistant_weight_mg(string $normalized): ?int
{
    if (!preg_match('/(\d{1,5}(?:\.\d{1,3})?)\s*(?:g|gm|gr|gram|grams|غ|غم|غرام|غرامات|جرام|جرامات|جم)(?![\p{L}])/u', $normalized, $match)) {
        return null;
    }
    $mg = parse_grams_to_mg($match[1]);
    return $mg !== null && $mg > 0 ? $mg : null;
}

/** A karat: "21k", "عيار 21", "21 karat", or a lone 18 / 21 / 22 / 24 that is not a weight. */
function assistant_karat(string $normalized): ?int
{
    $patterns = [
        '/(?<![\d.])(\d{2})\s*(?:k|kt|karat|carat|قيراط)(?![\p{L}])/u',
        '/(?:عيار|karat|carat|قيراط)\s*(\d{2})(?!\d)/u',
    ];
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $normalized, $match) && in_array((int) $match[1], KARATS, true)) {
            return (int) $match[1];
        }
    }
    $without_weight = preg_replace('/\d{1,5}(?:\.\d{1,3})?\s*(?:g|gm|gr|gram|grams|غ|غم|غرام|غرامات|جرام|جرامات|جم)(?![\p{L}])/u', ' ', $normalized);
    $without_codes = preg_replace('/ms-?\s?\d+/u', ' ', $without_weight);
    if (preg_match_all('/(?<![\d.\-])(18|21|22|24)(?![\d.])/', $without_codes, $matches) && count(array_unique($matches[1])) === 1) {
        return (int) $matches[1][0];
    }
    return null;
}

/** An item code such as "MS-10023" (also "ms 10023"), or null. */
function assistant_item_code(string $question): ?string
{
    return preg_match('/\bMS[-\s]?(\d{4,12})\b/i', $question, $match) ? 'MS-' . $match[1] : null;
}

/** The shop branch named in the question (longest name wins), or null. */
function assistant_branch(string $normalized, array $branches): ?array
{
    $best = null;
    $best_length = 0;
    foreach ($branches as $branch) {
        foreach ([$branch['name_ar'], $branch['name_en']] as $name) {
            $key = assistant_normalize((string) $name);
            if ($key !== '' && mb_strlen($key) > $best_length && str_contains(' ' . $normalized . ' ', ' ' . $key)) {
                $best = $branch;
                $best_length = mb_strlen($key);
            }
        }
    }
    return $best;
}

/** The item type named in the question (built-in, alias or the shop's own), or null. */
function assistant_item_type(string $normalized, array $types): ?string
{
    $best = null;
    $best_length = 0;
    foreach (build_item_type_lookup($types) as $name => $key) {
        $word = assistant_normalize((string) $name);
        if ($word === '' || mb_strlen($word) <= $best_length || str_starts_with($word, 'custom')) {
            continue;
        }
        if (preg_match('/(?:^|\s)(?:ال|وال|بال|و)?' . preg_quote($word, '/') . '(?:\s|$)/u', $normalized)) {
            $best = $key;
            $best_length = mb_strlen($word);
        }
    }
    return $best;
}

/** A period named in the question (today, this week, last month, this month, this year), or null. */
function assistant_period(string $normalized): ?string
{
    $periods = [
        'last_month' => ['الشهر الماضي', 'الشهر السابق', 'last month', 'previous month'],
        'this_month' => ['هذا الشهر', 'هالشهر', 'الشهر الحالي', 'this month'],
        'this_week'  => ['هذا الاسبوع', 'هالاسبوع', 'الاسبوع', 'this week'],
        'this_year'  => ['هذه السنه', 'هذا العام', 'هالسنه', 'السنه', 'this year'],
        'today'      => ['اليوم', 'today'],
    ];
    foreach ($periods as $period => $words) {
        if (assistant_has($normalized, $words)) {
            return $period;
        }
    }
    return null;
}

/** Everything taken from the question: intent and entities. */
function assistant_understand(string $question, array $branches, array $types): array
{
    $n = assistant_normalize($question);
    $entities = [
        'weight_mg' => assistant_weight_mg($n),
        'karat'     => assistant_karat($n),
        'code'      => assistant_item_code($question),
        'branch'    => assistant_branch($n, $branches),
        'type'      => assistant_item_type($n, $types),
        'period'    => assistant_period($n),
        'full'      => assistant_has($n, ['مصنعيه', 'مع الضريبه', 'سعر البيع', 'السعر النهائي', 'شامل', 'full price', 'selling price', 'with making', 'total price']),
    ];

    $intent = 'unknown';
    if ($n === '' || assistant_has($n, ['مساعده', 'ماذا تستطيع', 'ماذا يمكنك', 'ماذا تعرف', 'help', 'what can you'])) {
        $intent = 'help';
    } elseif ($entities['code'] !== null) {
        $intent = 'item_lookup';
    } elseif (assistant_has($n, ['توقع', 'تنبو', 'المستقبل', 'سيرتفع', 'سينخفض', 'forecast', 'predict', 'will the price', 'next week', 'tomorrow'])) {
        $intent = 'forecast';
    } elseif ($entities['weight_mg'] !== null) {
        $intent = 'gold_value';
    } elseif (assistant_has($n, ['ربح', 'ارباح', 'هامش', 'profit', 'margin'])) {
        $intent = 'profit';
    } elseif (assistant_has($n, ['موافقه', 'موافقات', 'معلق', 'بانتظار', 'ينتظر', 'طلبات', 'طلب خصم', 'فحص', 'approval', 'pending', 'awaiting', 'waiting', 'discount request', 'inspection'])) {
        $intent = 'approvals';
    } elseif (assistant_has($n, ['تحويل', 'تحويلات', 'نقل', 'منقول', 'في الطريق', 'transfer', 'in transit', 'dispatched'])) {
        $intent = 'transfers';
    } elseif (($sales = assistant_has($n, ['مبيع', 'بيعت', 'باع', 'باعت', 'فاتوره', 'فواتير', 'ايراد', 'صافي', 'ضريبه', 'sales', 'sold', 'sell', 'invoice', 'revenue', 'net sales', 'gross', 'turnover', 'vat']))
        || assistant_has($n, ['مرتجع', 'استرداد', 'مسترد', 'استرجاع', 'refund', 'returns', 'returned'])) {
        $compare = $entities['branch'] === null && assistant_has($n, ['اي فرع', 'اكثر فرع', 'افضل فرع', 'الفروع', 'مقارنه', 'قارن', 'اداء', 'which branch', 'compare', 'branches', 'performance', 'best branch', 'top branch']);
        $intent = $compare ? 'branch_sales' : ($sales ? 'sales' : 'refunds');
    } elseif ($entities['branch'] === null && assistant_has($n, ['اداء الفروع', 'اداء الفرع', 'branch performance'])) {
        $intent = 'branch_sales';
    } elseif ($entities['period'] !== null && assistant_has($n, ['سجل', 'تسجيل', 'مسجل', 'اضيف', 'اضفنا', 'جديد', 'دخلت', 'registered', 'added', 'new items'])) {
        $intent = 'registrations';
    } elseif (assistant_has($n, ['اقدم', 'راكد', 'قديم', 'oldest', 'slow', 'aging', 'longest'])) {
        $intent = 'oldest';
    } elseif ($entities['branch'] === null && assistant_has($n, ['اي فرع', 'اكثر فرع', 'الفروع', 'مقارنه', 'قارن', 'which branch', 'compare', 'branches'])) {
        $intent = 'branch_compare';
    } elseif (assistant_has($n, ['قيمه', 'تكلفه', 'كم يساوي', 'value', 'worth', 'cost'])) {
        $intent = 'stock_value';
    } elseif (assistant_has($n, ['سعر', 'اسعار', 'بكم', 'price', 'rate'])) {
        $intent = 'gold_price';
    } elseif (assistant_has($n, ['كم', 'عدد', 'مخزون', 'قطع', 'قطعه', 'موجود', 'how many', 'count', 'stock', 'inventory', 'items', 'pieces'])
        || $entities['type'] !== null || $entities['branch'] !== null || $entities['karat'] !== null) {
        $intent = 'stock_count';
    }
    return ['intent' => $intent, 'entities' => $entities, 'normalized' => $n];
}

/* ---------- Building answers ---------- */

function pair(string $arabic, string $english): array
{
    return [$arabic, $english];
}

function money_pair(int $fils): array
{
    return pair(format_fils_as_bhd($fils) . ' د.ب', format_fils_as_bhd($fils) . ' BHD');
}

function grams_pair(int $mg): array
{
    return pair(format_mg_as_grams($mg) . ' غ', format_mg_as_grams($mg) . ' g');
}

function bahrain_time_text(string $time): string
{
    return (new DateTimeImmutable($time))->setTimezone(new DateTimeZone('Asia/Bahrain'))->format('Y-m-d H:i');
}

/**
 * A new answer: text, highlights (the main numbers, shown large), figures [[label pair, value pair]],
 * notes, sources, suggestions. Highlights only repeat numbers that are also in the figures/text.
 */
function assistant_answer(string $intent, array $text): array
{
    return ['role' => 'assistant', 'intent' => $intent, 'text' => $text, 'highlights' => [], 'figures' => [], 'notes' => [],
            'sources' => [], 'suggestions' => []];
}

/** A main number for display: a label, the number itself (language neutral) and its unit. */
function highlight(array $label, string $number, array $unit): array
{
    return ['label' => $label, 'number' => $number, 'unit' => $unit];
}

const UNIT_BHD = ['د.ب', 'BHD'];
const UNIT_BHD_PER_GRAM = ['د.ب / غرام', 'BHD / g'];
const UNIT_GRAMS = ['غرام', 'g'];
const UNIT_ITEMS = ['قطعة', 'items'];
const UNIT_DAYS = ['يوم', 'days'];
const UNIT_INVOICES = ['فاتورة', 'invoices'];
const UNIT_REFUNDS = ['عملية استرداد', 'refunds'];
const UNIT_REQUESTS = ['طلب', 'requests'];

/** Example questions the assistant answers (the sidebar shows them in this order). */
function assistant_examples(): array
{
    return [
        pair('كم صافي المبيعات هذا الشهر؟', 'What are net sales this month?'),
        pair('كم طلب ينتظر موافقتي؟', 'How many requests are waiting for my approval?'),
        pair('كم سعر غرام الذهب عيار 21؟', 'What is the price of 21K gold per gram?'),
        pair('كم قطعة في المخزون؟', 'How many items are in stock?'),
        pair('أي فرع باع أكثر هذا الشهر؟', 'Which branch sold the most this month?'),
        pair('كم المرتجعات هذا الشهر؟', 'How much was refunded this month?'),
        pair('كم إجمالي ربح المبيعات هذا الشهر؟', 'What is the gross sales profit this month?'),
        pair('ما حالة التحويلات بين الفروع؟', 'What is the status of transfers between branches?'),
        pair('كم قيمة 10 غرام عيار 21 مع المصنعية؟', 'How much is 10 g of 21K with making charges?'),
        pair('كم قيمة المخزون؟', 'What is the stock worth?'),
        pair('أي فرع فيه أكثر ذهب؟', 'Which branch has the most gold?'),
        pair('ما أقدم القطع غير المباعة؟', 'What are the oldest unsold items?'),
        pair('كم قطعة سُجّلت هذا الأسبوع؟', 'How many items were registered this week?'),
    ];
}

/** The period named in the question, or this month (the reports' default), resolved in Bahrain time. */
function assistant_resolve_period(?string $key): array
{
    return resolve_report_period(['period' => $key ?? DEFAULT_REPORT_PERIOD]);
}

/** The period's name for a sentence ("this month" / "هذا الشهر"). */
function period_name_pair(array $period): array
{
    $names = ['today' => pair('اليوم', 'today'), 'this_week' => pair('هذا الأسبوع', 'this week'), 'this_month' => pair('هذا الشهر', 'this month'),
              'last_month' => pair('الشهر الماضي', 'last month'), 'this_year' => pair('هذه السنة', 'this year')];
    return $names[$period['key']] ?? pair($period['first_day'] . ' – ' . $period['last_day'], $period['first_day'] . ' – ' . $period['last_day']);
}

/** The period's exact time range, as a source line. */
function period_source_pair(string $what_ar, string $what_en, array $period): array
{
    $range = $period['start']->format('Y-m-d H:i') . ' – ' . $period['end']->format('Y-m-d H:i');
    return pair($what_ar . ': ' . $range . ' بتوقيت البحرين', $what_en . ': ' . $range . ' Bahrain time');
}

/** A note added when the period was not named in the question. */
function default_period_note(?string $asked): ?array
{
    return $asked === null ? pair('لم تذكر فترة، فعرضت هذا الشهر.', 'No period was named, so this month is shown.') : null;
}

/** The filters as words, e.g. "Branch A · 21K · Rings" (for sources). */
function scope_pair(?array $branch, ?int $karat, ?string $type, array $types): array
{
    $ar = [$branch === null ? 'كل الفروع' : $branch['name_ar']];
    $en = [$branch === null ? 'All branches' : $branch['name_en']];
    if ($karat !== null) {
        $ar[] = 'عيار ' . $karat;
        $en[] = $karat . 'K';
    }
    if ($type !== null) {
        [$type_ar, $type_en] = get_item_type_names($types, $type);
        $ar[] = $type_ar;
        $en[] = $type_en;
    }
    return pair('النطاق: ' . implode(' · ', $ar), 'Scope: ' . implode(' · ', $en));
}

/** The saved gold rate, its status for the shop and its source line (or null when none). */
function assistant_rate(int $shop_id): array
{
    $rate = get_latest_gold_rate();
    $status = get_gold_rate_status($rate, get_shop_rate_max_age_hours($shop_id));
    $source = $rate === null ? null : pair(
        'سعر الذهب: ' . $rate['source'] . '، جُلب ' . bahrain_time_text($rate['fetched_at']) . ' بتوقيت البحرين',
        'Gold rate: ' . $rate['source'] . ', fetched ' . bahrain_time_text($rate['fetched_at']) . ' Bahrain time');
    return [$rate, $status, $source];
}

const NO_RATE_TEXT = ['لا يوجد سعر ذهب محفوظ بعد، فلا يمكنني حساب أي قيمة. افتح صفحة الإعدادات لجلب السعر.',
                      'There is no saved gold rate yet, so I cannot calculate any value. Open Settings to fetch the rate.'];
const STALE_RATE_NOTE = ['آخر سعر محفوظ أقدم من الحد المسموح في إعدادات المحل، فقد لا يكون محدّثًا.',
                         'The last saved rate is older than the shop\'s allowed age, so it may not be current.'];
const RATE_RULE_SOURCE = ['طريقة الحساب: سعر 24K × العيار ÷ 24، نفس قاعدة التسعير في مُصاغ.',
                          'Method: 24K rate x karat / 24, the same rule as all Musagh prices.'];
const RAW_GOLD_NOTE = ['قيمة الذهب الخام فقط، بدون مصنعية أو رسوم أو ضريبة أو هامش ربح.',
                       'Raw gold value only, without making charges, fees, VAT or margin.'];

function answer_gold_price(int $shop_id, ?int $karat): array
{
    [$rate, $status, $source] = assistant_rate($shop_id);
    if ($rate === null) {
        return assistant_answer('gold_price', NO_RATE_TEXT);
    }
    $rate_24k = (int) $rate['price_per_unit_fils'];
    $karats = $karat === null ? KARATS : [$karat];
    $answer = assistant_answer('gold_price', $karat === null
        ? pair('أسعار غرام الذهب الآن (قيمة الذهب الخام):', 'Gold prices per gram now (raw gold value):')
        : pair('سعر غرام الذهب عيار ' . $karat . ' الآن ' . format_fils_as_bhd(karat_rate_from_24k($rate_24k, $karat)) . ' د.ب.',
               'The price of ' . $karat . 'K gold is ' . format_fils_as_bhd(karat_rate_from_24k($rate_24k, $karat)) . ' BHD per gram now.'));
    foreach ($karats as $value) {
        $fils = karat_rate_from_24k($rate_24k, $value);
        $answer['figures'][] = [pair('عيار ' . $value, $value . 'K'), pair(format_fils_as_bhd($fils) . ' د.ب/غ', format_fils_as_bhd($fils) . ' BHD/g')];
        $answer['highlights'][] = highlight(pair('عيار ' . $value, $value . 'K'), format_fils_as_bhd($fils), UNIT_BHD_PER_GRAM);
    }
    $answer['notes'][] = RAW_GOLD_NOTE;
    if ($status !== 'fresh') {
        $answer['notes'][] = STALE_RATE_NOTE;
    }
    $answer['sources'] = [$source, RATE_RULE_SOURCE];
    return $answer;
}

/** The shop's pricing settings, read only (no row is created when missing). */
function assistant_shop_settings(int $shop_id): ?array
{
    $statement = get_database_connection()->prepare('SELECT * FROM shop_settings WHERE shop_id = :shop_id');
    $statement->execute(['shop_id' => $shop_id]);
    return $statement->fetch() ?: null;
}

function answer_gold_value(int $shop_id, int $weight_mg, ?int $karat, bool $full): array
{
    if ($karat === null) {
        $answer = assistant_answer('gold_value', pair('ما العيار؟ اكتب مثلًا: "' . format_mg_as_grams($weight_mg) . ' غرام عيار 21".',
            'Which karat? For example: "' . format_mg_as_grams($weight_mg) . ' g of 21K".'));
        $answer['suggestions'] = [pair('كم قيمة ' . format_mg_as_grams($weight_mg) . ' غرام عيار 21؟', 'How much is ' . format_mg_as_grams($weight_mg) . ' g of 21K?')];
        return $answer;
    }
    [$rate, $status, $source] = assistant_rate($shop_id);
    if ($rate === null) {
        return assistant_answer('gold_value', NO_RATE_TEXT);
    }
    $karat_rate = karat_rate_from_24k((int) $rate['price_per_unit_fils'], $karat);
    $gold_fils = round_div($weight_mg * $karat_rate, 1000);
    $answer = assistant_answer('gold_value', pair(
        'قيمة الذهب الخام لـ ' . format_mg_as_grams($weight_mg) . ' غ عيار ' . $karat . ' هي ' . format_fils_as_bhd($gold_fils) . ' د.ب.',
        'The raw gold value of ' . format_mg_as_grams($weight_mg) . ' g of ' . $karat . 'K is ' . format_fils_as_bhd($gold_fils) . ' BHD.'));
    $answer['figures'] = [
        [pair('الوزن', 'Weight'), grams_pair($weight_mg)],
        [pair('سعر غرام عيار ' . $karat, $karat . 'K rate per gram'), money_pair($karat_rate)],
        [pair('قيمة الذهب الخام', 'Raw gold value'), money_pair($gold_fils)],
    ];
    $answer['highlights'][] = highlight(pair('قيمة الذهب الخام · ' . format_mg_as_grams($weight_mg) . ' غ عيار ' . $karat,
        'Raw gold value · ' . format_mg_as_grams($weight_mg) . ' g of ' . $karat . 'K'), format_fils_as_bhd($gold_fils), UNIT_BHD);
    $answer['sources'] = [$source, RATE_RULE_SOURCE];

    if (!$full) {
        $answer['notes'][] = RAW_GOLD_NOTE;
    } elseif ($status !== 'fresh') {
        $answer['notes'][] = pair('لا أحسب سعر بيع كاملًا بسعر ذهب قديم. حدّث السعر أولًا.', 'I do not calculate a full price with an out-of-date gold rate. Refresh the rate first.');
    } elseif (($settings = assistant_shop_settings($shop_id)) !== null) {
        // The shop's default making charges, fees and VAT, with the existing pricing code
        $line = price_item_line(['weight_mg' => $weight_mg, 'making_basis' => $settings['making_basis'],
            'making_value' => (int) $settings['making_value'], 'fees_fils' => (int) $settings['fees_default_fils']], $karat_rate);
        $totals = price_quote([$line], 0, ['enabled' => (bool) $settings['tax_enabled'], 'rate_bp' => (int) $settings['tax_rate_bp'],
            'base' => $settings['tax_base']])['totals'];
        $answer['figures'][] = [pair('المصنعية (افتراضي المحل)', 'Making charges (shop default)'), money_pair($totals['making_fils'])];
        $answer['figures'][] = [pair('الرسوم (افتراضي المحل)', 'Fees (shop default)'), money_pair($totals['fees_fils'])];
        $answer['figures'][] = [pair('ضريبة القيمة المضافة', 'VAT'), money_pair($totals['vat_fils'])];
        $answer['figures'][] = [pair('الإجمالي التقديري', 'Estimated total'), money_pair($totals['total_fils'])];
        $answer['highlights'][] = highlight(pair('الإجمالي التقديري (مع المصنعية والضريبة)', 'Estimated total (with making and VAT)'),
            format_fils_as_bhd($totals['total_fils']), UNIT_BHD);
        $answer['notes'][] = pair('السعر الكامل تقدير بإعدادات المحل الافتراضية؛ سعر البيع الفعلي يُحسب عند المسح بإعدادات القطعة.',
            'The full price is an estimate with the shop\'s default settings; the actual sale price is calculated at scan time with the item\'s own settings.');
        $answer['sources'][] = pair('إعدادات التسعير الافتراضية للمحل', 'The shop\'s default pricing settings');
    }
    return $answer;
}

/** The current-inventory report for the question's filters (unsold stock). */
function assistant_stock_report(int $shop_id, array $entities, array $choices): array
{
    $filters = ['branch_id' => $entities['branch'] === null ? null : (int) $entities['branch']['id'],
                'karat' => $entities['karat'], 'type' => $entities['type'], 'status' => 'stock'];
    return build_inventory_reports($shop_id, $filters, $choices);
}

function answer_stock_count(int $shop_id, array $entities, array $choices): array
{
    $report = assistant_stock_report($shop_id, $entities, $choices);
    $s = $report['summary'];
    $answer = assistant_answer('stock_count', $s['count'] === 0
        ? pair('لا توجد قطع غير مباعة تطابق سؤالك.', 'There are no unsold items matching your question.')
        : pair('في المخزون (غير المباع) ' . $s['count'] . ' قطعة بوزن ' . format_mg_as_grams($s['weight_mg']) . ' غ.',
               'There are ' . $s['count'] . ' unsold items in stock, weighing ' . format_mg_as_grams($s['weight_mg']) . ' g.'));
    $answer['figures'] = [
        [pair('متاحة', 'Available'), pair((string) $s['status_available'], (string) $s['status_available'])],
        [pair('في الطريق بين الفروع', 'In transit between branches'), pair((string) $s['status_in_transit'], (string) $s['status_in_transit'])],
        [pair('بانتظار الفحص', 'Awaiting inspection'), pair((string) $s['status_pending_inspection'], (string) $s['status_pending_inspection'])],
        [pair('الوزن الإجمالي', 'Total weight'), grams_pair($s['weight_mg'])],
    ];
    $answer['highlights'] = [highlight(pair('قطع غير مباعة', 'Unsold items'), (string) $s['count'], UNIT_ITEMS),
                             highlight(pair('الوزن الإجمالي', 'Total weight'), format_mg_as_grams($s['weight_mg']), UNIT_GRAMS)];
    $answer['sources'] = [pair('سجلات القطع في محلك (الحالية)', 'Your shop\'s item records (current)'),
                          scope_pair($entities['branch'], $entities['karat'], $entities['type'], $choices['types'])];
    return $answer;
}

function answer_stock_value(int $shop_id, array $entities, array $choices, bool $can_view_cost): array
{
    $report = assistant_stock_report($shop_id, $entities, $choices);
    $s = $report['summary'];
    if ($report['rate'] === null) {
        $answer = assistant_answer('stock_value', NO_RATE_TEXT);
    } else {
        $answer = assistant_answer('stock_value', pair(
            'القيمة التقديرية للذهب في ' . $s['count'] . ' قطعة غير مباعة هي ' . format_fils_as_bhd((int) $s['gold_value_fils']) . ' د.ب.',
            'The estimated gold value of ' . $s['count'] . ' unsold items is ' . format_fils_as_bhd((int) $s['gold_value_fils']) . ' BHD.'));
        $answer['figures'][] = [pair('القيمة التقديرية للذهب', 'Estimated gold value'), money_pair((int) $s['gold_value_fils'])];
        $answer['highlights'][] = highlight(pair('القيمة التقديرية للذهب', 'Estimated gold value'), format_fils_as_bhd((int) $s['gold_value_fils']), UNIT_BHD);
    }
    $answer['highlights'][] = highlight(pair('قطع غير مباعة', 'Unsold items'), (string) $s['count'], UNIT_ITEMS);
    $answer['figures'][] = [pair('عدد القطع', 'Items'), pair((string) $s['count'], (string) $s['count'])];
    $answer['figures'][] = [pair('الوزن الإجمالي', 'Total weight'), grams_pair($s['weight_mg'])];
    if ($can_view_cost) {
        $answer['figures'][] = [pair('تكلفة الشراء', 'Purchase cost'), money_pair($s['cost_fils'])];
    }
    $answer['notes'][] = RAW_GOLD_NOTE;
    if ($report['rate'] !== null && $report['rate_status'] !== 'fresh') {
        $answer['notes'][] = STALE_RATE_NOTE;
    }
    [, , $source] = assistant_rate($shop_id);
    $answer['sources'] = array_values(array_filter([pair('سجلات القطع غير المباعة في محلك', 'Your shop\'s unsold item records'), $source, RATE_RULE_SOURCE,
                          scope_pair($entities['branch'], $entities['karat'], $entities['type'], $choices['types'])]));
    return $answer;
}

function answer_branch_compare(int $shop_id, array $entities, array $choices): array
{
    $report = assistant_stock_report($shop_id, ['branch' => null] + $entities, $choices);
    $branches = array_values($report['by_branch']);
    usort($branches, fn ($a, $b) => [$b['weight_mg'], $b['count']] <=> [$a['weight_mg'], $a['count']]);
    if ($branches === [] || $branches[0]['count'] === 0) {
        $answer = assistant_answer('branch_compare', pair('لا توجد قطع غير مباعة في أي فرع.', 'There are no unsold items in any branch.'));
    } else {
        $top = $branches[0];
        $answer = assistant_answer('branch_compare', pair(
            'أكثر فرع فيه ذهب هو ' . $top['branch']['name_ar'] . ': ' . $top['count'] . ' قطعة بوزن ' . format_mg_as_grams($top['weight_mg']) . ' غ.',
            'The branch with the most gold is ' . $top['branch']['name_en'] . ': ' . $top['count'] . ' items weighing ' . format_mg_as_grams($top['weight_mg']) . ' g.'));
        $answer['highlights'] = [highlight(pair($top['branch']['name_ar'], $top['branch']['name_en']), format_mg_as_grams($top['weight_mg']), UNIT_GRAMS),
                                 highlight(pair('قطع غير مباعة', 'Unsold items'), (string) $top['count'], UNIT_ITEMS)];
    }
    foreach ($branches as $row) {
        $answer['figures'][] = [pair($row['branch']['name_ar'], $row['branch']['name_en']),
            pair($row['count'] . ' قطعة · ' . format_mg_as_grams($row['weight_mg']) . ' غ', $row['count'] . ' items · ' . format_mg_as_grams($row['weight_mg']) . ' g')];
    }
    $answer['sources'] = [pair('سجلات القطع غير المباعة في كل فروع محلك', 'Unsold item records in all your branches'),
                          scope_pair(null, $entities['karat'], $entities['type'], $choices['types'])];
    return $answer;
}

function answer_oldest(int $shop_id, array $entities, array $choices): array
{
    $report = assistant_stock_report($shop_id, $entities, $choices);
    $items = array_slice($report['oldest'], 0, ASSISTANT_OLDEST_SHOWN);
    if ($items === []) {
        $answer = assistant_answer('oldest', pair('لا توجد قطع غير مباعة تطابق سؤالك.', 'There are no unsold items matching your question.'));
    } else {
        $answer = assistant_answer('oldest', pair('أقدم القطع غير المباعة (منذ التسجيل):', 'The oldest unsold items (since registration):'));
        $answer['highlights'][] = highlight(pair('أقدم قطعة · ' . $items[0]['code'], 'Oldest item · ' . $items[0]['code']), (string) (int) $items[0]['age_days'], UNIT_DAYS);
    }
    foreach ($items as $item) {
        $answer['figures'][] = [pair($item['code'], $item['code']), pair(
            $item['age_days'] . ' يوم · ' . $item['branch_name_ar'] . ' · عيار ' . $item['karat'] . ' · ' . format_mg_as_grams((int) $item['weight_mg']) . ' غ',
            $item['age_days'] . ' days · ' . $item['branch_name_en'] . ' · ' . $item['karat'] . 'K · ' . format_mg_as_grams((int) $item['weight_mg']) . ' g')];
    }
    $answer['sources'] = [pair('تاريخ تسجيل كل قطعة، بتوقيت البحرين', 'Each item\'s registration date, Bahrain time'),
                          scope_pair($entities['branch'], $entities['karat'], $entities['type'], $choices['types'])];
    return $answer;
}

function answer_item_lookup(int $shop_id, string $code, array $types, bool $can_view_cost): array
{
    $statement = get_database_connection()->prepare(
        'SELECT i.*, b.name_ar AS branch_name_ar, b.name_en AS branch_name_en FROM items i JOIN branches b ON b.id = i.branch_id
          WHERE i.shop_id = :shop_id AND upper(i.code) = upper(:code)'
    );
    $statement->execute(['shop_id' => $shop_id, 'code' => $code]);
    $item = $statement->fetch();
    if ($item === false) {
        $answer = assistant_answer('item_lookup', pair('لم أجد قطعة بالرمز ' . $code . ' في محلك.', 'I found no item with the code ' . $code . ' in your shop.'));
        $answer['sources'] = [pair('سجلات القطع في محلك', 'Your shop\'s item records')];
        return $answer;
    }
    $status = get_translations()['status.' . $item['status']] ?? [$item['status'], $item['status']];
    [$type_ar, $type_en] = get_item_type_names($types, $item['item_type']);
    $answer = assistant_answer('item_lookup', pair('القطعة ' . $item['code'] . ': ' . $status[0] . ' في ' . $item['branch_name_ar'] . '.',
        'Item ' . $item['code'] . ': ' . $status[1] . ' in ' . $item['branch_name_en'] . '.'));
    $answer['figures'] = [
        [pair('النوع', 'Type'), pair($type_ar, $type_en)],
        [pair('العيار', 'Karat'), pair('عيار ' . $item['karat'], $item['karat'] . 'K')],
        [pair('الوزن', 'Weight'), grams_pair((int) $item['weight_mg'])],
        [pair('تاريخ التسجيل', 'Registered'), pair(substr(bahrain_time_text($item['created_at']), 0, 10), substr(bahrain_time_text($item['created_at']), 0, 10))],
    ];
    if ($can_view_cost) {
        $answer['figures'][] = [pair('تكلفة الشراء', 'Purchase cost'), money_pair((int) $item['cost_fils'])];
    }
    $answer['highlights'] = [highlight(pair('الوزن', 'Weight'), format_mg_as_grams((int) $item['weight_mg']), UNIT_GRAMS),
                             highlight(pair('العيار', 'Karat'), (string) (int) $item['karat'], pair('قيراط', 'K'))];
    $answer['sources'] = [pair('سجل القطعة في محلك', 'The item\'s record in your shop')];
    $answer['link'] = '/item.php?id=' . (int) $item['id'];
    return $answer;
}

function answer_registrations(int $shop_id, array $entities, array $choices): array
{
    $period = resolve_report_period(['period' => $entities['period']]);
    $conditions = ['i.shop_id = :shop_id', 'i.created_at >= :start', 'i.created_at < :end'];
    // period_time_param keeps microseconds, so items registered earlier in this same second are counted
    $params = ['shop_id' => $shop_id, 'start' => period_time_param($period['start']), 'end' => period_time_param($period['end'])];
    foreach (['branch' => 'i.branch_id', 'karat' => 'i.karat', 'type' => 'i.item_type'] as $key => $column) {
        if ($entities[$key] !== null) {
            $conditions[] = "{$column} = :{$key}";
            $params[$key] = $key === 'branch' ? (int) $entities['branch']['id'] : $entities[$key];
        }
    }
    $statement = get_database_connection()->prepare('SELECT COUNT(*) AS count, COALESCE(SUM(i.weight_mg), 0) AS weight_mg,
        COUNT(*) FILTER (WHERE i.updated_at IS NOT NULL) AS edited FROM items i WHERE ' . implode(' AND ', $conditions));
    $statement->execute($params);
    $row = array_map('intval', $statement->fetch());
    $names = ['today' => pair('اليوم', 'today'), 'this_week' => pair('هذا الأسبوع', 'this week'), 'this_month' => pair('هذا الشهر', 'this month'),
              'last_month' => pair('الشهر الماضي', 'last month'), 'this_year' => pair('هذه السنة', 'this year')];
    [$name_ar, $name_en] = $names[$period['key']];
    $answer = assistant_answer('registrations', pair('سُجّلت ' . $name_ar . ' ' . $row['count'] . ' قطعة بوزن ' . format_mg_as_grams($row['weight_mg']) . ' غ.',
        $row['count'] . ' items weighing ' . format_mg_as_grams($row['weight_mg']) . ' g were registered ' . $name_en . '.'));
    $answer['figures'] = [[pair('قطع مسجّلة', 'Items registered'), pair((string) $row['count'], (string) $row['count'])], [pair('الوزن', 'Weight'), grams_pair($row['weight_mg'])]];
    $answer['highlights'] = [highlight(pair('قطع مسجّلة · ' . $name_ar, 'Items registered · ' . $name_en), (string) $row['count'], UNIT_ITEMS),
                             highlight(pair('الوزن', 'Weight'), format_mg_as_grams($row['weight_mg']), UNIT_GRAMS)];
    $range = $period['start']->format('Y-m-d H:i') . ' – ' . $period['end']->format('Y-m-d H:i');
    $answer['sources'] = [pair('وقت تسجيل القطع: ' . $range . ' بتوقيت البحرين', 'Item registration times: ' . $range . ' Bahrain time'),
                          scope_pair($entities['branch'], $entities['karat'], $entities['type'], $choices['types'])];
    $answer['notes'][] = pair('هذا عدد القطع المسجّلة، وليس رصيد المخزون في تلك الفترة.', 'This is the number of items registered, not the stock balance at that time.');
    if ($row['edited'] > 0) {
        $answer['notes'][] = pair($row['edited'] . ' منها عُدّلت بعد التسجيل؛ الوزن المعروض هو الحالي.', $row['edited'] . ' of them were edited after registration; the weight shown is the current one.');
    }
    return $answer;
}

/* ---------- Sales, refunds, approvals, transfers (PR #11 services) ---------- */

function assistant_branch_id(array $entities): ?int
{
    return $entities['branch'] === null ? null : (int) $entities['branch']['id'];
}

/** The shop has never recorded a sale: say "no data" in words, with no figure (not zero sales). */
function answer_no_sales_recorded(string $intent): array
{
    $answer = assistant_answer($intent, pair(
        'لم يسجّل محلك أي عملية بيع بعد، فلا توجد أرقام مبيعات أو مرتجعات أو صافي لعرضها. هذا يعني عدم وجود بيانات، وليس أن المبيعات صفر.',
        'Your shop has not recorded any sales yet, so there are no sales, refund or net figures to show. This means there is no data, not that sales are zero.'));
    $answer['sources'] = [pair('فواتير البيع في محلك', 'Your shop\'s sales invoices')];
    return $answer;
}

/** Gross sales, completed refunds and net sales in a period (get_period_sales_summary, the dashboard's rule). */
function answer_sales(int $shop_id, array $entities, array $choices, string $intent): array
{
    if (!shop_has_sales($shop_id)) {
        return answer_no_sales_recorded($intent);
    }
    $period = assistant_resolve_period($entities['period']);
    $s = get_period_sales_summary($shop_id, assistant_branch_id($entities), $period);
    [$p_ar, $p_en] = period_name_pair($period);
    [$gross, $refunds, $net] = [format_fils_as_bhd($s['gross_fils']), format_fils_as_bhd($s['refund_fils']), format_fils_as_bhd($s['net_fils'])];

    if ($s['invoices'] === 0 && $s['refunds'] === 0) {
        $text = pair('لم تُسجَّل أي فاتورة أو عملية استرداد ' . $p_ar . '، فالمبيعات والمرتجعات في هذه الفترة صفر.',
                     'No invoices or refunds were recorded ' . $p_en . ', so sales and refunds for this period are zero.');
    } elseif ($intent === 'refunds') {
        $text = pair('المرتجعات المكتملة ' . $p_ar . ': ' . $s['refunds'] . ' عملية استرداد بمبلغ ' . $refunds . ' د.ب. صافي المبيعات بعدها ' . $net . ' د.ب.',
                     'Refunds completed ' . $p_en . ': ' . $s['refunds'] . ' refunds totalling ' . $refunds . ' BHD. Net sales after refunds: ' . $net . ' BHD.');
    } else {
        $text = pair('صافي المبيعات ' . $p_ar . ': ' . $net . ' د.ب، من إجمالي ' . $gross . ' د.ب في ' . $s['invoices'] . ' فاتورة، ناقص مرتجعات ' . $refunds . ' د.ب.',
                     'Net sales ' . $p_en . ': ' . $net . ' BHD, from gross sales of ' . $gross . ' BHD in ' . $s['invoices'] . ' invoices, minus ' . $refunds . ' BHD in refunds.');
    }
    $answer = assistant_answer($intent, $text);

    $cards = [
        'net'      => highlight(pair('صافي المبيعات', 'Net sales'), $net, UNIT_BHD),
        'gross'    => highlight(pair('إجمالي المبيعات', 'Gross sales'), $gross, UNIT_BHD),
        'refunds'  => highlight(pair('المرتجعات', 'Refunds'), $refunds, UNIT_BHD),
        'invoices' => highlight(pair('الفواتير', 'Invoices'), (string) $s['invoices'], UNIT_INVOICES),
        'count'    => highlight(pair('عمليات الاسترداد', 'Refunds completed'), (string) $s['refunds'], UNIT_REFUNDS),
    ];
    $order = $intent === 'refunds' ? ['refunds', 'count', 'net'] : ['net', 'gross', 'refunds', 'invoices'];
    $answer['highlights'] = array_map(fn ($key) => $cards[$key], $order);
    $answer['figures'] = [
        [pair('الفواتير', 'Invoices'), pair((string) $s['invoices'], (string) $s['invoices'])],
        [pair('إجمالي المبيعات', 'Gross sales'), money_pair($s['gross_fils'])],
        [pair('عمليات الاسترداد المكتملة', 'Refunds completed'), pair((string) $s['refunds'], (string) $s['refunds'])],
        [pair('مبلغ المرتجعات', 'Refunded amount'), money_pair($s['refund_fils'])],
        [pair('صافي المبيعات', 'Net sales'), money_pair($s['net_fils'])],
    ];
    $answer['notes'][] = pair('الإجمالي = مجموع الفواتير (شامل الضريبة وبعد الخصم). المرتجعات = ما اكتمل استرداده في الفترة، ولو كانت فاتورته أقدم. الصافي = الإجمالي − المرتجعات.',
                              'Gross = invoice totals (VAT included, after discounts). Refunds = refunds completed in the period, even for older invoices. Net = gross − refunds.');
    if ($s['net_fils'] < 0) {
        $answer['notes'][] = pair('الصافي سالب لأن المرتجعات في هذه الفترة أكبر من المبيعات.', 'Net is negative because refunds in this period exceed sales.');
    }
    if (($note = default_period_note($entities['period'])) !== null) {
        $answer['notes'][] = $note;
    }
    $answer['sources'] = [period_source_pair('فواتير البيع والاسترداد المكتمل', 'Sales invoices and completed refunds', $period),
                          scope_pair($entities['branch'], null, null, $choices['types'])];
    $answer['link'] = '/sales-reports.php';
    $answer['link_label'] = pair('فتح تقرير المبيعات', 'Open the sales report');
    return $answer;
}

/** Every branch's gross, refunds and net sales in a period, ranked by net sales. */
function answer_branch_sales(int $shop_id, array $entities, array $choices): array
{
    if (!shop_has_sales($shop_id)) {
        return answer_no_sales_recorded('branch_sales');
    }
    $period = assistant_resolve_period($entities['period']);
    [$p_ar, $p_en] = period_name_pair($period);
    $rows = [];
    foreach ($choices['branches'] as $branch) {
        $rows[] = ['branch' => $branch] + get_period_sales_summary($shop_id, (int) $branch['id'], $period);
    }
    usort($rows, fn ($a, $b) => [$b['net_fils'], $b['gross_fils'], $b['invoices']] <=> [$a['net_fils'], $a['gross_fils'], $a['invoices']]);
    $active = array_filter($rows, fn ($row) => $row['invoices'] > 0 || $row['refunds'] > 0);

    if ($active === []) {
        $answer = assistant_answer('branch_sales', pair('لم تُسجَّل أي فاتورة أو عملية استرداد في أي فرع ' . $p_ar . '.',
                                                        'No invoices or refunds were recorded in any branch ' . $p_en . '.'));
    } else {
        $top = $rows[0];
        $answer = assistant_answer('branch_sales', pair(
            'أعلى فرع في صافي المبيعات ' . $p_ar . ' هو ' . $top['branch']['name_ar'] . ': ' . format_fils_as_bhd($top['net_fils']) . ' د.ب من ' . $top['invoices'] . ' فاتورة.',
            'The branch with the highest net sales ' . $p_en . ' is ' . $top['branch']['name_en'] . ': ' . format_fils_as_bhd($top['net_fils']) . ' BHD from ' . $top['invoices'] . ' invoices.'));
        $answer['highlights'] = [highlight(pair('صافي المبيعات · ' . $top['branch']['name_ar'], 'Net sales · ' . $top['branch']['name_en']), format_fils_as_bhd($top['net_fils']), UNIT_BHD),
                                 highlight(pair('الفواتير · ' . $top['branch']['name_ar'], 'Invoices · ' . $top['branch']['name_en']), (string) $top['invoices'], UNIT_INVOICES)];
    }
    foreach ($rows as $row) {
        $answer['figures'][] = [pair($row['branch']['name_ar'], $row['branch']['name_en']), pair(
            'صافي ' . format_fils_as_bhd($row['net_fils']) . ' د.ب · إجمالي ' . format_fils_as_bhd($row['gross_fils']) . ' د.ب · مرتجعات ' . format_fils_as_bhd($row['refund_fils']) . ' د.ب · ' . $row['invoices'] . ' فاتورة',
            'Net ' . format_fils_as_bhd($row['net_fils']) . ' BHD · gross ' . format_fils_as_bhd($row['gross_fils']) . ' BHD · refunds ' . format_fils_as_bhd($row['refund_fils']) . ' BHD · ' . $row['invoices'] . ' invoices')];
    }
    $answer['notes'][] = pair('تُحسب المبيعات في الفرع الذي أصدر الفاتورة، والمرتجعات في الفرع الذي أتمّ الاسترداد. الصافي = الإجمالي − المرتجعات.',
                              'Sales count at the branch that issued the invoice, refunds at the branch that completed the refund. Net = gross − refunds.');
    if (($note = default_period_note($entities['period'])) !== null) {
        $answer['notes'][] = $note;
    }
    $answer['sources'] = [period_source_pair('فواتير البيع والاسترداد المكتمل', 'Sales invoices and completed refunds', $period),
                          pair('كل فروع محلك', 'All your shop\'s branches')];
    $answer['link'] = '/sales-reports.php';
    $answer['link_label'] = pair('فتح تقرير المبيعات', 'Open the sales report');
    return $answer;
}

/**
 * Gross sales profit in a period (src/sales_profit.php, the sales report's own rule): revenue after discounts and
 * without VAT, minus the purchase cost saved on each sold line; completed refunds reversed on the refund date.
 * Only reached with the 'view_cost' and 'reports' capabilities (checked in assistant_reply).
 */
function answer_profit(int $shop_id, array $entities, array $choices): array
{
    require_once __DIR__ . '/sales_profit.php';
    if (!shop_has_sales($shop_id)) {
        return answer_no_sales_recorded('profit');
    }
    $period = assistant_resolve_period($entities['period']);
    [$p_ar, $p_en] = period_name_pair($period);
    $p = build_sales_profit($shop_id, ['period' => $period, 'branch_id' => assistant_branch_id($entities), 'payment' => null,
                                       'seller_id' => null, 'search' => '', 'page' => 1]);
    $net = $p['net'];
    [$profit, $revenue, $cost] = [format_fils_as_bhd($net['profit_fils']), format_fils_as_bhd($net['revenue_fils']), format_fils_as_bhd($net['cost_fils'])];
    $margin = format_profit_margin($net['margin_bp']);
    $counted = $p['sales']['lines'] + $p['refunds']['lines'];

    if ($counted === 0 && $p['excluded']['total_lines'] === 0) {
        $text = pair('لم تُسجَّل مبيعات أو مرتجعات ' . $p_ar . '، فإجمالي ربح المبيعات في هذه الفترة صفر.',
                     'No sales or refunds were recorded ' . $p_en . ', so the gross sales profit for this period is zero.');
    } elseif ($counted === 0) {
        $text = pair('لا أستطيع حساب إجمالي ربح المبيعات ' . $p_ar . '، لأن كل السطور في هذه الفترة بلا تكلفة شراء موثوقة. لن أعتبر التكلفة صفرًا.',
                     'I cannot calculate the gross sales profit ' . $p_en . ': every line in this period lacks a reliable purchase cost. I will not treat the cost as zero.');
    } else {
        $text = pair('إجمالي ربح المبيعات ' . $p_ar . ': ' . $profit . ' د.ب، من إيراد بدون الضريبة ' . $revenue . ' د.ب ناقص تكلفة الشراء ' . $cost . ' د.ب'
                        . ($net['margin_bp'] === null ? '.' : ' (هامش ' . $margin . '%).'),
                     'Gross sales profit ' . $p_en . ': ' . $profit . ' BHD, from revenue without VAT of ' . $revenue . ' BHD minus purchase cost of ' . $cost . ' BHD'
                        . ($net['margin_bp'] === null ? '.' : ' (margin ' . $margin . '%).'));
    }
    $answer = assistant_answer('profit', $text);
    if ($counted > 0) {
        $answer['highlights'] = [
            highlight(pair('إجمالي ربح المبيعات', 'Gross sales profit'), $profit, UNIT_BHD),
            highlight(pair('الإيراد بدون الضريبة', 'Revenue without VAT'), $revenue, UNIT_BHD),
            highlight(pair('تكلفة الشراء', 'Purchase cost'), $cost, UNIT_BHD),
        ];
        if ($net['margin_bp'] !== null) {
            $answer['highlights'][] = highlight(pair('هامش الربح', 'Margin'), $margin, pair('%', '%'));
        }
    }
    $answer['figures'] = [
        [pair('قطع مباعة في الفترة', 'Items sold in the period'), pair((string) $p['sales']['lines'], (string) $p['sales']['lines'])],
        [pair('إيراد المبيعات بدون الضريبة', 'Sales revenue without VAT'), money_pair($p['sales']['revenue_fils'])],
        [pair('تكلفة شراء القطع المباعة', 'Purchase cost of items sold'), money_pair($p['sales']['cost_fils'])],
        [pair('مرتجعات مكتملة في الفترة (معكوسة)', 'Refunds completed in the period (reversed)'), pair((string) $p['refunds']['lines'], (string) $p['refunds']['lines'])],
        [pair('إيراد المرتجعات بدون الضريبة', 'Refunded revenue without VAT'), money_pair(-$p['refunds']['revenue_fils'])],
        [pair('تكلفتها الأصلية', 'Their original cost'), money_pair(-$p['refunds']['cost_fils'])],
        [pair('إجمالي ربح المبيعات', 'Gross sales profit'), money_pair($net['profit_fils'])],
    ];
    $answer['notes'][] = pair('إجمالي ربح المبيعات = ' . SALES_PROFIT_DEFINITION[0], 'Gross sales profit = ' . SALES_PROFIT_DEFINITION[1]);
    $answer['notes'][] = pair(SALES_PROFIT_EXCLUDES[0], SALES_PROFIT_EXCLUDES[1]);
    if (($exclusion = sales_profit_exclusion_text($p)) !== null) {
        $answer['notes'][] = pair($exclusion[0], $exclusion[1]);
    }
    if ($net['profit_fils'] < 0) {
        $answer['notes'][] = pair('الربح سالب في هذه الفترة: تكلفة القطع المباعة (بعد عكس المرتجعات) أكبر من إيرادها.',
                                  'The profit is negative in this period: the cost of the items sold (after reversing refunds) is higher than their revenue.');
    }
    if (($note = default_period_note($entities['period'])) !== null) {
        $answer['notes'][] = $note;
    }
    $answer['sources'] = [period_source_pair('أسطر الفواتير بتكلفتها المحفوظة، والاسترداد المكتمل', 'Invoice lines with their saved cost, and completed refunds', $period),
                          scope_pair($entities['branch'], null, null, $choices['types'])];
    $answer['link'] = '/sales-reports.php';
    $answer['link_label'] = pair('فتح تقرير المبيعات', 'Open the sales report');
    return $answer;
}

/** Requests waiting for the manager's decision (counts only: the assistant never decides). */
function answer_approvals(int $shop_id, array $entities, array $choices): array
{
    $c = count_pending_approvals($shop_id, assistant_branch_id($entities));
    $total = $c['discount'] + $c['return'] + $c['transfer'] + $c['inspection'];
    $answer = assistant_answer('approvals', $total === 0
        ? pair('لا يوجد أي طلب ينتظر قرارك الآن.', 'Nothing is waiting for your decision right now.')
        : pair($total . ' طلب ينتظر قرارك: ' . $c['discount'] . ' خصم، ' . $c['return'] . ' مرتجع، ' . $c['transfer'] . ' مشكلة تحويل، ' . $c['inspection'] . ' قطعة بانتظار الفحص.',
               $total . ' requests are waiting for your decision: ' . $c['discount'] . ' discounts, ' . $c['return'] . ' returns, ' . $c['transfer'] . ' transfer issues, ' . $c['inspection'] . ' items awaiting inspection.'));
    $rows = [
        [pair('طلبات الخصم', 'Discount requests'), $c['discount'], UNIT_REQUESTS],
        [pair('طلبات المرتجع', 'Return requests'), $c['return'], UNIT_REQUESTS],
        [pair('مشكلات التحويل', 'Transfer issues'), $c['transfer'], UNIT_REQUESTS],
        [pair('قطع بانتظار الفحص', 'Items awaiting inspection'), $c['inspection'], UNIT_ITEMS],
    ];
    foreach ($rows as [$label, $count, $unit]) {
        $answer['highlights'][] = highlight($label, (string) $count, $unit);
        $answer['figures'][] = [$label, pair((string) $count, (string) $count)];
    }
    $answer['notes'][] = pair('أعرض الأعداد فقط؛ القرار يُتخذ في صفحة الموافقات.', 'I only show the counts; decisions are made on the Approvals page.');
    $answer['sources'] = [pair('طلبات الخصم والمرتجع والتحويل وفحص القطع في محلك (الحالية)', 'Your shop\'s discount, return, transfer and inspection requests (current)'),
                          scope_pair($entities['branch'], null, null, $choices['types'])];
    if ($entities['branch'] !== null) {
        $answer['notes'][] = pair('مشكلة التحويل تُحسب للفرع المُرسِل والمستلِم.', 'A transfer issue counts for both the sending and the receiving branch.');
    }
    $answer['link'] = '/approvals.php';
    $answer['link_label'] = pair('فتح صفحة الموافقات', 'Open the approvals page');
    return $answer;
}

function assistant_shop_has_transfers(int $shop_id): bool
{
    $statement = get_database_connection()->prepare('SELECT EXISTS (SELECT 1 FROM transfers WHERE shop_id = :shop_id)');
    $statement->execute(['shop_id' => $shop_id]);
    return (bool) $statement->fetchColumn();
}

/** Transfers now (in transit, issues) and the period's transfer movements (build_movement_report). */
function answer_transfers(int $shop_id, array $entities, array $choices): array
{
    if (!assistant_shop_has_transfers($shop_id)) {
        $answer = assistant_answer('transfers', pair('لم يسجّل محلك أي تحويل بين الفروع بعد، فلا توجد بيانات تحويلات لعرضها.',
                                                     'Your shop has not recorded any transfers between branches yet, so there is no transfer data to show.'));
        $answer['sources'] = [pair('سجلات التحويل في محلك', 'Your shop\'s transfer records')];
        return $answer;
    }
    $branch_id = assistant_branch_id($entities);
    $now = get_pending_counts($shop_id, $branch_id);
    $period = assistant_resolve_period($entities['period']);
    [$p_ar, $p_en] = period_name_pair($period);
    $moves = build_movement_report($shop_id, ['period' => $period, 'branch_id' => $branch_id, 'karat' => null, 'type' => null], $choices)['totals'];
    [$sent, $received, $returned] = [$moves['dispatched'], $moves['received'], $moves['transfer_returned']];

    $answer = assistant_answer('transfers', pair(
        'الآن: ' . $now['transfers'] . ' قطعة في الطريق بين الفروع، و' . $now['transfer_issues'] . ' مشكلة تحويل تنتظر قرارك. ' . $p_ar . ': أُرسلت '
            . $sent['count'] . ' قطعة، واستُلمت ' . $received['count'] . '، وأُعيدت ' . $returned['count'] . ' إلى الفرع المُرسِل.',
        'Now: ' . $now['transfers'] . ' items in transit between branches, and ' . $now['transfer_issues'] . ' transfer issues waiting for you. ' . ucfirst($p_en) . ': '
            . $sent['count'] . ' items sent, ' . $received['count'] . ' received, ' . $returned['count'] . ' returned to the sending branch.'));
    $answer['highlights'] = [
        highlight(pair('في الطريق الآن', 'In transit now'), (string) $now['transfers'], UNIT_ITEMS),
        highlight(pair('مشكلات تنتظرك', 'Issues waiting for you'), (string) $now['transfer_issues'], UNIT_REQUESTS),
        highlight(pair('أُرسلت · ' . $p_ar, 'Sent · ' . $p_en), (string) $sent['count'], UNIT_ITEMS),
        highlight(pair('استُلمت · ' . $p_ar, 'Received · ' . $p_en), (string) $received['count'], UNIT_ITEMS),
    ];
    $answer['figures'] = [
        [pair('في الطريق الآن', 'In transit now'), pair((string) $now['transfers'], (string) $now['transfers'])],
        [pair('مشكلات تحويل تنتظر قرارك', 'Transfer issues waiting for you'), pair((string) $now['transfer_issues'], (string) $now['transfer_issues'])],
        [pair('أُرسلت في الفترة', 'Sent in the period'), pair($sent['count'] . ' قطعة · ' . format_mg_as_grams($sent['weight_mg']) . ' غ', $sent['count'] . ' items · ' . format_mg_as_grams($sent['weight_mg']) . ' g')],
        [pair('استُلمت في الفترة', 'Received in the period'), pair($received['count'] . ' قطعة · ' . format_mg_as_grams($received['weight_mg']) . ' غ', $received['count'] . ' items · ' . format_mg_as_grams($received['weight_mg']) . ' g')],
        [pair('أُعيدت إلى الفرع المُرسِل', 'Returned to the sending branch'), pair($returned['count'] . ' قطعة · ' . format_mg_as_grams($returned['weight_mg']) . ' غ', $returned['count'] . ' items · ' . format_mg_as_grams($returned['weight_mg']) . ' g')],
    ];
    $answer['notes'][] = pair('الإرسال يُحسب في الفرع المُرسِل والاستلام في الفرع المستلِم. الوزن هو وزن القطعة الحالي.',
                              'Sending counts at the sending branch, receiving at the receiving branch. Weights are the items\' current weights.');
    if (($note = default_period_note($entities['period'])) !== null) {
        $answer['notes'][] = $note;
    }
    $answer['sources'] = [pair('التحويلات الحالية في محلك', 'Your shop\'s current transfers'),
                          period_source_pair('أوقات الإرسال والاستلام والإعادة', 'Send, receive and return times', $period),
                          scope_pair($entities['branch'], null, null, $choices['types'])];
    $answer['link'] = '/reports-movements.php';
    $answer['link_label'] = pair('فتح تقرير الحركات', 'Open the movements report');
    return $answer;
}

/** The answer when the account lacks the capability a topic needs (defence in depth). */
function answer_not_permitted(string $intent): array
{
    return assistant_answer($intent, pair('ليست لديك صلاحية الاطلاع على هذه البيانات.', 'You do not have permission to view this data.'));
}

/** Topics the assistant does not answer, said plainly (never an estimate). */
function answer_not_available(string $intent): array
{
    $texts = [
        'forecast'  => pair('لا أقدّم توقعات لأسعار الذهب أو للمبيعات، حتى لا أعرض أرقامًا غير مؤكدة. أستطيع إخبارك بالسعر الحالي المحفوظ.',
                            'I do not give forecasts for gold prices or sales, so that no unverified figure is shown. I can tell you the current saved price.'),
    ];
    $answer = assistant_answer($intent, $texts[$intent]);
    $answer['suggestions'] = array_slice(assistant_examples(), 0, 3);
    return $answer;
}

function answer_help(string $intent): array
{
    $answer = assistant_answer($intent, $intent === 'help'
        ? pair('أنا المساعد الذكي لمحلك. أجيب من بيانات محلك فقط، بحسابات ثابتة ودون أي خدمة ذكاء اصطناعي خارجية. جرّب أحد هذه الأسئلة:',
               'I am the assistant for your shop. I answer from your shop\'s data only, with fixed calculations and no external AI service. Try one of these questions:')
        : pair('لم أفهم السؤال. أستطيع الإجابة عن المبيعات والمرتجعات والصافي، وإجمالي ربح المبيعات، وأداء الفروع، والطلبات المعلقة، والتحويلات، وأسعار الذهب، وقيمة وزن معيّن، والمخزون، وأقدم القطع، والقطع المسجّلة في فترة، والبحث برمز القطعة. جرّب:',
               'I did not understand the question. I can answer about sales, refunds and net sales, gross sales profit, branch performance, pending requests, transfers, gold prices, the value of a weight, stock, the oldest items, items registered in a period, and finding an item by its code. Try:'));
    $answer['suggestions'] = assistant_examples();
    return $answer;
}

/**
 * Answers one question for the manager's shop.
 * $manager: the signed-in account (shop_id); $can_view_cost: whether purchase costs may be shown.
 */
function assistant_reply(array $manager, string $question, bool $can_view_cost): array
{
    $shop_id = (int) $manager['shop_id'];
    $choices = get_report_choices($shop_id);
    $understood = assistant_understand($question, $choices['branches'], $choices['types']);
    $e = $understood['entities'];

    // Defence in depth: each topic also needs the capability of the page that shows it
    // (profit uses purchase costs: 'view_cost', which only the shop manager has, plus the reports module)
    $needs = ['sales' => ['reports'], 'refunds' => ['reports'], 'branch_sales' => ['reports'], 'transfers' => ['reports'],
              'approvals' => ['approve'], 'profit' => ['reports', 'view_cost']];
    $permitted = true;
    foreach ($needs[$understood['intent']] ?? [] as $capability) {
        $permitted = $permitted && account_can($manager, $capability);
    }

    switch ($permitted ? $understood['intent'] : 'not_permitted') {
        case 'not_permitted':  $answer = answer_not_permitted($understood['intent']); break;
        case 'gold_price':     $answer = answer_gold_price($shop_id, $e['karat']); break;
        case 'gold_value':     $answer = answer_gold_value($shop_id, $e['weight_mg'], $e['karat'], $e['full']); break;
        case 'stock_count':    $answer = answer_stock_count($shop_id, $e, $choices); break;
        case 'stock_value':    $answer = answer_stock_value($shop_id, $e, $choices, $can_view_cost); break;
        case 'branch_compare': $answer = answer_branch_compare($shop_id, $e, $choices); break;
        case 'oldest':         $answer = answer_oldest($shop_id, $e, $choices); break;
        case 'item_lookup':    $answer = answer_item_lookup($shop_id, $e['code'], $choices['types'], $can_view_cost); break;
        case 'registrations':  $answer = answer_registrations($shop_id, $e, $choices); break;
        case 'sales':
        case 'refunds':        $answer = answer_sales($shop_id, $e, $choices, $understood['intent']); break;
        case 'branch_sales':   $answer = answer_branch_sales($shop_id, $e, $choices); break;
        case 'transfers':      $answer = answer_transfers($shop_id, $e, $choices); break;
        case 'approvals':      $answer = answer_approvals($shop_id, $e, $choices); break;
        case 'profit':         $answer = answer_profit($shop_id, $e, $choices); break;
        case 'forecast':       $answer = answer_not_available($understood['intent']); break;
        default:               $answer = answer_help($understood['intent']);
    }
    $answer['language'] = assistant_language($question);
    $answer['asked_at'] = (new DateTimeImmutable('now', new DateTimeZone('Asia/Bahrain')))->format('Y-m-d H:i');
    return $answer;
}

/* ---------- Session history and rate limit ---------- */

function assistant_history(): array
{
    return is_array($_SESSION['assistant_history'] ?? null) ? $_SESSION['assistant_history'] : [];
}

/** Adds a question and its answer, keeping the last ASSISTANT_HISTORY_LIMIT messages. */
function assistant_remember(string $question, array $answer): void
{
    $history = assistant_history();
    $history[] = ['role' => 'user', 'text' => $question, 'asked_at' => $answer['asked_at']];
    $history[] = $answer;
    $_SESSION['assistant_history'] = array_slice($history, -ASSISTANT_HISTORY_LIMIT);
}

function assistant_forget(): void
{
    $_SESSION['assistant_history'] = [];
}

/** True when this session asked too many questions in the last minute (and records this one otherwise). */
function assistant_rate_limited(): bool
{
    $now = time();
    $recent = array_values(array_filter(is_array($_SESSION['assistant_times'] ?? null) ? $_SESSION['assistant_times'] : [],
        fn ($time) => is_int($time) && $now - $time < ASSISTANT_RATE_WINDOW_SECONDS));
    if (count($recent) >= ASSISTANT_RATE_LIMIT) {
        $_SESSION['assistant_times'] = $recent;
        return true;
    }
    $recent[] = $now;
    $_SESSION['assistant_times'] = $recent;
    return false;
}
