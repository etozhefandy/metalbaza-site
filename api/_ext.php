<?php
// Внешние сайты заказчиков — не на нашем движке (своя CMS/код, например Next.js у guestory.kz), чьи
// собственные формы шлют заявку нам кросс-доменно на hub/ext-lead.php. Заказчик заводится в пульте
// (раздел «Внешние сайты»): имя + адрес сайта (для CORS). У каждого своя группа в Telegram и своя CRM —
// как у рекламных страниц заказчиков (_lp.php), но без опроса: обычные поля формы (имя, телефон, письмо).
declare(strict_types=1);
require_once __DIR__ . '/_crm.php';
require_once __DIR__ . '/_tg.php';

/** Папка данных пульта — та же, что у CRM и журнала заявок (hub-data в подписке). */
function ext_dir(): string
{
    if ($d = getenv('CRM_DATA')) return rtrim($d, '/');
    return function_exists('pult_data') ? pult_data() : tg_hub_dir() . '/hub-data';
}

function ext_clients(): array
{
    $f = ext_dir() . '/ext-clients.json';
    $v = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    return is_array($v) ? $v : [];
}

function ext_clients_save(array $all): void
{
    $dir = ext_dir();
    if ($dir === '' || (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir))) return;
    $f = "$dir/ext-clients.json";
    $tmp = "$f.tmp-" . bin2hex(random_bytes(4));
    file_put_contents($tmp, json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    rename($tmp, $f);
}

/** Код сайта из названия: латиница/цифры/дефис, без повторов дефиса по краям. */
function ext_slugify(string $name): string
{
    $s = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $name) ?? ''));
    return trim(preg_replace('/-+/', '-', $s) ?? '', '-');
}

/** Адрес сайта, годный для CORS: только https и обычный хост (без пути — Origin браузера всегда без пути). */
function ext_origin_norm(string $url): string
{
    $p = parse_url(trim($url));
    if (!$p || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user'])) return '';
    if (!str_contains($p['host'], '.') || filter_var($p['host'], FILTER_VALIDATE_IP)) return '';
    return 'https://' . strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '');
}

/** Пришедший Origin совпадает с сохранённым адресом сайта заказчика (точно, без поддоменов «по умолчанию»). */
function ext_origin_ok(string $allowed, string $origin): bool
{
    return $allowed !== '' && strtolower(rtrim($origin, '/')) === strtolower(rtrim($allowed, '/'));
}

/** Код раздела, чьё подключение CRM реально использовать для заявок этого внешнего сайта — свой же код,
 * если в ext-clients.json для него не задано поле crm_as (общее подключение с другим разделом, например
 * с рекламными страницами того же заказчика — чтобы не заводить для Kommo второй токен на тот же аккаунт). */
function ext_crm_slug(string $slug): string
{
    return (string) (ext_clients()[$slug]['crm_as'] ?? $slug);
}

/** Секрет для доверенных серверных вызовов этого раздела (минуя браузер клиента), если задан. */
function ext_secret(string $slug): string
{
    return (string) (ext_clients()[$slug]['secret'] ?? '');
}

/** Присланный секрет (заголовок X-Guestory-Secret) совпадает с сохранённым — сравнение устойчиво
 * к тайминг-атакам. Незаданный секрет никогда не считается совпадением (нельзя пройти пустым). */
function ext_secret_ok(string $slug, string $given): bool
{
    $expected = ext_secret($slug);
    return $expected !== '' && $given !== '' && hash_equals($expected, $given);
}

/** Повтор по external_id у доверенных серверных вызовов (идемпотентность для их собственных повторов
 * после обрыва соединения): true — этот id уже успешно принят, заявку заводить повторно не нужно.
 * Только читает: принятым id отмечает ext_mark_seen() — после того, как заявка ушла в Telegram.
 * Иначе неудачная первая попытка (502) «съедала» бы заявку: повтор получал бы 200 как дубль. */
function ext_seen_before(string $slug, string $externalId): bool
{
    if ($externalId === '' || ($f = ext_seen_file($slug)) === '') return false;
    return in_array($externalId, ext_seen_list($f), true);
}

/** Отметить external_id принятым. Хранит последние ~300 id на раздел, старые вытесняются. */
function ext_mark_seen(string $slug, string $externalId): void
{
    if ($externalId === '' || ($f = ext_seen_file($slug)) === '') return;
    $seen = ext_seen_list($f);
    if (in_array($externalId, $seen, true)) return;
    $seen[] = $externalId;
    if (count($seen) > 300) $seen = array_slice($seen, -300);
    $dir = dirname($f);
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) return;
    $tmp = "$f.tmp-" . bin2hex(random_bytes(4));
    @file_put_contents($tmp, json_encode($seen, JSON_UNESCAPED_SLASHES));
    @rename($tmp, $f);
}

function ext_seen_file(string $slug): string
{
    $dir = ext_dir();
    return $dir === '' ? '' : "$dir/ext-seen-$slug.json";
}

function ext_seen_list(string $f): array
{
    $seen = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    return is_array($seen) ? $seen : [];
}

function ext_tg_site(string $slug): array
{
    $c = ext_clients()[$slug] ?? ['name' => $slug];
    return ['host' => "ext-$slug", 'label' => 'сайт ' . (string) $c['name'], 'state' => tg_data_dir() . "/telegram-ext-$slug.json"];
}

/** Записать внешние сайты в список сайтов бота, чтобы им можно было привязать свою группу. */
function ext_register_sites(): void
{
    $dir = tg_hub_dir() . '/tg-sites';
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) return;
    foreach (array_keys(ext_clients()) as $slug) {
        $site = ext_tg_site($slug);
        $file = "$dir/{$site['host']}.json";
        if (is_file($file) && json_decode((string) @file_get_contents($file), true) === $site) continue;
        @file_put_contents($file, json_encode($site, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}

/** Заявка с формы внешнего сайта → данные для CRM и Telegram. Полей опроса нет — обычная форма
 * (имя, телефон, письмо, товар/страница необязательно). $phone — [красивый, цифры] из lead_phone(). */
function ext_lead_data(string $slug, array $post, array $phone, array $geo = ['country' => '', 'city' => '']): array
{
    $cut = fn($k, $n) => mb_substr(trim((string) ($post[$k] ?? '')), 0, $n);
    $c = ext_clients()[$slug] ?? ['name' => $slug];
    $product = $cut('product', 150);
    $title = $cut('page_title', 150) ?: ($cut('page', 150) ?: 'Заявка с сайта');
    return ['client' => $slug, 'client_name' => (string) $c['name'], 'page' => $cut('page', 150) ?: 'form',
        'page_title' => $title, 'name' => $cut('name', 80), 'phone' => $phone[1], 'phone_pretty' => $phone[0],
        'answers' => $product !== '' ? [['Товар', $product]] : [], 'city' => $cut('city', 60), 'comment' => $cut('message', 1000),
        'utm' => [], 'geo_country' => (string) ($geo['country'] ?? ''), 'geo_city' => (string) ($geo['city'] ?? ''),
        'source' => 'ext', 'channel' => 'SEO'];   // заявка с сайта заказчика — канал SEO (тег сделки и «Источник» в примечании)
}

function ext_lead_text(array $d): string
{
    $esc = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $lines = ["🔥 <b>Заявка с сайта " . $esc($d['client_name']) . '</b>', ''];
    $lines[] = '👤 ' . $esc($d['name']);
    $lines[] = '📞 ' . $esc($d['phone_pretty']) . ' · <a href="https://wa.me/' . $d['phone'] . '">WhatsApp</a>';
    foreach ($d['answers'] as [$label, $a]) $lines[] = "$label: " . $esc($a);
    if ($d['city'] !== '') $lines[] = '📍 Город ' . $esc($d['city']);
    if ($d['comment'] !== '') $lines[] = '💬 ' . $esc($d['comment']);
    $geo = ['country' => $d['geo_country'], 'city' => $d['geo_city']];
    if (function_exists('lead_geo_line') && lead_geo_line($geo) !== '') $lines[] = '🌍 По IP: ' . $esc(lead_geo_line($geo));
    $lines[] = "\n📄 Страница: " . $esc($d['page_title']);
    return implode("\n", $lines);
}

/** Что дописать в Telegram после попытки передать заявку в CRM заказчика. null — CRM не подключена. */
function ext_crm_status_text(string $slug, array $r): ?string
{
    if (!empty($r['skipped'])) return null;
    if (!empty($r['ok'])) {
        $type = CRM_TYPES[crm_config(ext_crm_slug($slug))['type'] ?? ''] ?? 'CRM';
        return '✅ Заявка ушла в ' . $type . (!empty($r['id']) ? " · №{$r['id']}" : '');
    }
    $name = (string) (ext_clients()[$slug]['name'] ?? $slug);
    $esc = htmlspecialchars((string) ($r['error'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return "⚠️ <b>Заявка не попала в CRM</b> ($name): $esc\n\nВ Telegram она есть выше — перенесите вручную. Исправить подключение: admin.alfimov.kz";
}
