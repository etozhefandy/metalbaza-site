<?php
// Докуда дочитали статью блога: шлёт сама статья при уходе со страницы (_blog/offer.php: read_script).
// Пишем только счётчики по статье (сколько дошли до 0–10%, …, 100%, сколько увидели форму) — без личных данных.
declare(strict_types=1);
require_once dirname(__DIR__) . '/_blog/lib.php';
header('X-Robots-Tag: noindex');

function read_reply(int $code = 204): void { http_response_code($code); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') read_reply(405);
if (preg_match('/bot|crawl|spider|slurp|headless|lighthouse|preview/i', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))) read_reply();
$slug = (string) ($_POST['slug'] ?? '');
$depth = $_POST['depth'] ?? '';
if (!preg_match(SLUG_RE, $slug) || !is_numeric($depth)) read_reply(422);
$a = get_article($slug);
if (!$a || !is_live($a)) read_reply();                       // только настоящие вышедшие статьи
require __DIR__ . '/_phone.php';
// одно прочтение статьи с одного IP за 10 минут, не больше 60 прочтений с IP за 10 минут
if (lead_rate_limited(60, 'read|' . SITE_HOST, false) || lead_rate_limited(1, 'read|' . SITE_HOST . "|$slug", false)) read_reply();
read_add($slug, (int) $depth, ($_POST['seen'] ?? '') === '1');
read_reply();
