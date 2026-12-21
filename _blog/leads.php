<?php
// Журнал заявок: каждая заявка с сайта — строка JSON в DATA_DIR/leads/ГГГГ-ММ.jsonl (вне сайта).
// По журналу считаемся с покупателями заявок: дата, телефон, товар, город, кому передана.
// Пишет api/send.php, читает админка (список и выгрузка CSV).
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

function leads_dir(): string { return DATA_DIR . '/leads'; }

/** Сохраняет заявку → запись с id и временем; null, если записать не удалось (заявка всё равно уйдёт в Telegram). */
function lead_add(array $f): ?array
{
    $at = now();
    $lead = [
        'id' => $at->format('ymd') . '-' . strtoupper(bin2hex(random_bytes(2))),
        'at' => $at->format('Y-m-d\TH:i:sP'),
        'phone' => (string) ($f['phone'] ?? ''),
        'name' => (string) ($f['name'] ?? ''),
        'product' => (string) ($f['product'] ?? ''),
        'city' => (string) ($f['city'] ?? ''),
        'message' => (string) ($f['message'] ?? ''),
        'source' => (string) ($f['source'] ?? ''),
        'consent' => !empty($f['consent']),
        'geo_country' => (string) ($f['geo_country'] ?? ''),
        'geo_city' => (string) ($f['geo_city'] ?? ''),
        'sent_to' => [],
    ];
    try {
        if (!is_dir(leads_dir()) && !@mkdir(leads_dir(), 0750, true) && !is_dir(leads_dir())) return null;
        $file = leads_dir() . '/' . $at->format('Y-m') . '.jsonl';
        $ok = file_put_contents($file, json_encode($lead, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
        @chmod($file, 0600);
        return $ok === false ? null : $lead;
    } catch (Throwable $ex) {
        error_log('lead_add: ' . $ex->getMessage());
        return null;
    }
}

/**
 * Ссылка «написать в WhatsApp» с готовым первым сообщением по теме заявки — для пульта и сообщения в Telegram.
 * Тексты у сайта свои (prompts.php: 'wa_lead' — покупателю, 'wa_supplier' — с формы поставщика, source = supplier…),
 * без них — общие. Подстановки: {hello} «Здравствуйте, Имя!», {brand}, {product}, {city}, {about} «: товар»,
 * {in_city} «, город X», {company} « (название)».
 */
function lead_wa_text(array $l): string
{
    require_once __DIR__ . '/ai.php';
    $name = trim((string) ($l['name'] ?? ''));
    $product = trim((string) ($l['product'] ?? ''));
    $city = trim((string) ($l['city'] ?? ''));
    $vars = ['hello' => 'Здравствуйте' . ($name !== '' ? ", $name" : '') . '!', 'brand' => defined('SITE_BRAND') ? SITE_BRAND : SITE_HOST,
        'product' => $product, 'city' => $city, 'about' => $product !== '' ? ": $product" : '',
        'in_city' => $city !== '' ? ", город $city" : '', 'company' => $product !== '' ? " ($product)" : ''];
    $supplier = str_starts_with((string) ($l['source'] ?? ''), 'supplier');
    $tpl = (string) P($supplier ? 'wa_supplier' : 'wa_lead', $vars);
    if ($tpl === '') {
        $tpl = $supplier
            ? strtr('{hello} Это {brand}. Вы оставили заявку на подключение{company}. Расскажу об условиях — удобно сейчас?', array_combine(array_map(fn($k) => '{' . $k . '}', array_keys($vars)), $vars))
            : strtr('{hello} Это {brand}. Вы оставили заявку на сайте{about}{in_city}. Удобно сейчас обсудить детали?', array_combine(array_map(fn($k) => '{' . $k . '}', array_keys($vars)), $vars));
    }
    return preg_replace('/\s+/u', ' ', trim($tpl));
}

/** https://wa.me/<цифры>?text=… ; '' — если телефона нет. */
function lead_wa_url(array $l): string
{
    $digits = preg_replace('/\D+/', '', (string) ($l['phone'] ?? ''));
    if (strlen($digits) < 10) return '';
    if (strlen($digits) === 11 && $digits[0] === '8') $digits = '7' . substr($digits, 1);
    return "https://wa.me/$digits?text=" . rawurlencode(lead_wa_text($l));
}

/** Месяцы, за которые есть заявки, новые первыми: ['2026-10', …]. */
function lead_months(): array
{
    $m = array_map(fn($f) => basename($f, '.jsonl'), glob(leads_dir() . '/*.jsonl') ?: []);
    rsort($m);
    return array_values(array_filter($m, fn($x) => (bool) preg_match('/^\d{4}-\d{2}$/', $x)));
}

/** Заявки за месяц, новые первыми. */
function leads_list(string $month): array
{
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) return [];
    $file = leads_dir() . "/$month.jsonl";
    $out = [];
    foreach (is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
        $l = json_decode($line, true);
        if (is_array($l)) $out[] = $l;
    }
    return array_reverse($out);
}

/** CSV для расчётов с покупателями заявок (Excel открывает UTF-8 с BOM и «;»). */
/** Ячейка CSV: значение, начинающееся с = + - @, Excel выполнит как формулу — ставим перед ним апостроф. */
function csv_cell($v): string
{
    $v = (string) $v;
    if ($v !== '' && strpos("=+-@\t\r", $v[0]) !== false && !preg_match('/^\+?[0-9][0-9 ()-]{6,}$/', $v)) $v = "'" . $v;   // обычный телефон оставляем как есть
    return '"' . str_replace('"', '""', $v) . '"';
}

function leads_csv(array $leads): string
{
    $rows = [['№', 'Дата', 'Телефон', 'Имя', 'Товар', 'Город', 'Комментарий', 'Страница', 'IP: город', 'IP: страна', 'Кому передана']];
    foreach ($leads as $l) {
        $rows[] = [$l['id'], str_replace('T', ' ', substr($l['at'], 0, 16)), $l['phone'], $l['name'], $l['product'], $l['city'],
            $l['message'], $l['source'], (string) ($l['geo_city'] ?? ''), (string) ($l['geo_country'] ?? ''), implode(', ', (array) ($l['sent_to'] ?? []))];
    }
    $csv = "\xEF\xBB\xBF";
    foreach ($rows as $r) {
        $csv .= implode(';', array_map('csv_cell', $r)) . "\r\n";
    }
    return $csv;
}
