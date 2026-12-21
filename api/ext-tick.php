<?php
// Шаг «безголового» сайта (SITE_HEADLESS: движок без своего домена, статьи уходят на чужой сайт по API — например,
// блог guestory.kz). Своих посетителей, которые «пинают» очередь, у него нет, поэтому раз в ~30 минут его будит пульт
// (hub/index.php, ?tick=ext → /t/<host>/api/ext-tick.php). Продолжает очередь и автопилот (queue_maybe_kick), раз в неделю SEO-проверку (seo_maybe_kick) и
// вызывает site_ext_tick() из _blog/site_hooks.php — перевод и публикацию на сайт заказчика. Секрет — тот же, что у queue-tick.
declare(strict_types=1);
ignore_user_abort(true);
@set_time_limit(300);
require dirname(__DIR__) . '/_blog/queue.php';
require_once dirname(__DIR__) . '/_blog/seo.php';
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');
$secret = (string) (queue_state()['secret'] ?? '');
if (!headless() || $secret === '' || !hash_equals($secret, (string) ($_GET['k'] ?? ''))) {
    http_response_code(404);   // не 403: пачка 403 включает защиту хостинга (fail2ban)
    exit;
}
echo 'ok';
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
try {
    queue_maybe_kick();
} catch (Throwable $ex) {
    error_log('ext tick queue: ' . $ex);
}
try {
    seo_maybe_kick();   // раз в неделю: Search Console, индексация и ответы ИИ про сайт заказчика (seo_plan)
} catch (Throwable $ex) {
    error_log('ext tick seo: ' . $ex);
}
try {
    if (function_exists('site_ext_tick')) site_ext_tick();
} catch (Throwable $ex) {
    error_log('ext tick site: ' . $ex);
}
