<?php
// Окно с формой по теме статьи — для «безголового» блога (статьи живут на чужом сайте, SITE_HEADLESS).
// Сайт заказчика сам рисует окно, а что в нём написать и докуда дочитать до показа, решает наш движок
// (_blog/offer.php: offer_for — текст по теме статьи, offer_target — место по счётчику дочитывания api/read.php).
// GET ?slug=<адрес статьи>&lang=ru → {"offer": null} или {"offer": {title, lead, button, product, at, ...}}.
// Открыт только сайту заказчика (CORS — его адрес), без личных данных; в пульте — /t/<домен>/api/offer.php.
declare(strict_types=1);
require_once dirname(__DIR__) . '/_blog/lib.php';
header('X-Robots-Tag: noindex');
header('Content-Type: application/json; charset=utf-8');
ini_set('serialize_precision', '-1');   // 0.35, а не 0.34999999999999998

$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
$own = parts()['site_url'] ?? (defined('SITE_URL') ? SITE_URL : '');
$host = (string) parse_url($own, PHP_URL_HOST);
if ($origin !== '' && $host !== '' && preg_match('~^https://(www\.)?' . preg_quote(preg_replace('/^www\./', '', $host), '~') . '$~', $origin)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') { http_response_code(204); exit; }

function offer_api_reply(?array $offer): void
{
    header('Cache-Control: public, max-age=600');   // текст и место меняются редко — сайт может не спрашивать каждый раз
    echo json_encode(['offer' => $offer], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!headless()) { http_response_code(404); exit; }   // у обычного сайта окно встроено в саму статью
$slug = (string) ($_GET['slug'] ?? '');
$lang = (string) ($_GET['lang'] ?? 'ru');
if (!preg_match(SLUG_RE, $slug)) { http_response_code(422); echo '{"offer":null}'; exit; }
$a = get_article($slug);
if (!$a || !is_live($a) || $lang !== 'ru') offer_api_reply(null);   // чужие статьи и переводы — без окна (тексты пока русские)
$o = offer_for($a);
if (!$o || $o['title'] === '') offer_api_reply(null);
$t = offer_target($slug);
offer_api_reply(['title' => $o['title'], 'lead' => $o['lead'], 'button' => $o['button'], 'product' => $o['product'],
    'wa' => $o['wa'], 'source' => 'blog-offer:' . $slug,
    // где показать: перед подзаголовком около этой доли текста (как offer_insert), не раньше 15% и не позже 85%;
    // текст короче min_text — окна нет; закрыл — pause_days дней не показываем, оставил заявку — done_days
    'at' => $t['at'], 'basis' => $t['basis'], 'min_text' => OFFER_MIN_TEXT,
    'pause_days' => OFFER_PAUSE_DAYS, 'done_days' => OFFER_DONE_DAYS,
    'read_url' => 'https://admin.alfimov.kz/t/' . SITE_HOST . '/api/read.php']);
