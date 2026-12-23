<?php
// Форма заявки посреди статьи — по теме статьи и там, докуда реально дочитывают (с 11.12.2026).
//
// 1. Докуда дочитывают: статья шлёт при уходе со страницы, до какого места текста дошёл человек
//    (api/read.php → <данные>/reads/ГГГГ-ММ.json: по статье — сколько читателей дошли до 0–10%, 10–20%, … 100%
//    и сколько увидели форму). Без Clarity и без чужих счётчиков, без личных данных.
// 2. Когда показывать: форма — всплывающее окно (с 13.12.2026; было — блок в тексте). В текст ставится невидимая
//    метка перед тем подзаголовком (H2), до которого ещё доходят ≥ OFFER_REACH читателей; дочитал до метки — окно
//    выезжает снизу. Пока данных мало (< OFFER_MIN_READS) — общие цифры по всем статьям сайта, без них — OFFER_DEFAULT.
//    Закрыл — не показываем OFFER_PAUSE_DAYS дней, оставил заявку — OFFER_DONE_DAYS; не чаще раза за визит.
// 3. Что предлагать: сайт решает сам — function site_article_offer(array $a): ?array в _blog/popup.php или
//    _blog/offer_site.php (['title', 'lead', 'button', 'product']): у сайта услуг — услуга по теме, у каталога —
//    «проверим наличие» нужной позиции. Необязательно 'wa' — ссылка WhatsApp под формой. Нет функции — общий текст
//    по теме статьи. null — формы в этой статье нет.
// 4. Как выглядит: сайт кладёт в parts.json шаблон 'offer_form' (метки %%SOURCE%% %%TITLE%% %%LEAD%% %%BUTTON%%
//    %%PRODUCT%%) — обычная <form class="form"> сайта, её отправку уже делает main.js сайта. Нет шаблона — функция выключена.
// Заявки из такой формы приходят с пометкой source = "blog-offer:<адрес статьи>" — их считает еженедельный SEO-отчёт.
declare(strict_types=1);

const OFFER_REACH = 0.6;        // форма — там, где ещё 60% читателей
const OFFER_DEFAULT = 0.35;     // данных нет — после ~трети текста
const OFFER_MIN_READS = 30;     // меньше прочтений — цифрам не верим
const OFFER_MIN_TEXT = 1500;    // короткая статья — хватит формы в конце
const OFFER_MONTHS = 3;         // за сколько месяцев считать
const OFFER_PAUSE_DAYS = 3;     // закрыл окно — столько дней не показываем
const OFFER_DONE_DAYS = 30;     // оставил заявку из окна — столько дней не показываем
const OFFER_MARK = '<span class="art-offer-at" aria-hidden="true"></span>';   // метка в тексте: дочитал сюда — окно

function reads_dir(): string { return DATA_DIR . '/reads'; }

/** Записать одно прочтение. $depth — 0…100 (% текста статьи), $seen — увидел ли форму. */
function read_add(string $slug, int $depth, bool $seen, ?DateTimeImmutable $at = null): void
{
    if (!preg_match(SLUG_RE, $slug)) return;
    $depth = max(0, min(100, $depth));
    if (!is_dir(reads_dir())) @mkdir(reads_dir(), 0750, true);
    $file = reads_dir() . '/' . ($at ?? now())->format('Y-m') . '.json';
    $fh = @fopen($file, 'c+');
    if (!$fh) return;
    try {
        flock($fh, LOCK_EX);
        $d = json_decode((string) stream_get_contents($fh), true);
        $d = is_array($d) ? $d : [];
        if (!isset($d[$slug]) && count($d) >= 2000) return;   // защита от мусорных адресов
        $r = $d[$slug] ?? ['n' => 0, 'b' => array_fill(0, 11, 0), 'seen' => 0];
        $r['n']++;
        $r['b'][intdiv($depth, 10)]++;
        if ($seen) $r['seen']++;
        $d[$slug] = $r;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($d));
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/** Прочтения за последние месяцы: [slug => ['n', 'b' => [11], 'seen']]. */
function reads_load(int $months = OFFER_MONTHS, ?DateTimeImmutable $at = null): array
{
    $at = ($at ?? now())->modify('first day of this month');
    $out = [];
    for ($i = 0; $i < $months; $i++) {
        $d = read_json(reads_dir() . '/' . $at->modify("-$i month")->format('Y-m') . '.json');
        foreach (is_array($d) ? $d : [] as $slug => $r) {
            $o = $out[$slug] ?? ['n' => 0, 'b' => array_fill(0, 11, 0), 'seen' => 0];
            $o['n'] += (int) ($r['n'] ?? 0);
            $o['seen'] += (int) ($r['seen'] ?? 0);
            foreach ($r['b'] ?? [] as $k => $v) if ($k >= 0 && $k <= 10) $o['b'][$k] += (int) $v;
            $out[$slug] = $o;
        }
    }
    return $out;
}

/** Сложить прочтения нескольких статей. */
function reads_sum(array $rows): array
{
    $s = ['n' => 0, 'b' => array_fill(0, 11, 0), 'seen' => 0];
    foreach ($rows as $r) {
        $s['n'] += $r['n'];
        $s['seen'] += $r['seen'];
        foreach ($r['b'] as $k => $v) $s['b'][$k] += $v;
    }
    return $s;
}

/** Доля читателей, дошедших хотя бы до $frac текста (0…1). */
function read_reach(array $r, float $frac): float
{
    if ($r['n'] <= 0) return 0.0;
    $from = (int) floor($frac * 10 + 1e-9);
    return array_sum(array_slice($r['b'], $from)) / $r['n'];
}

/** Медиана: докуда дочитывает половина (0…1). */
function read_median(array $r): float
{
    if ($r['n'] <= 0) return 0.0;
    $acc = 0;
    foreach ($r['b'] as $k => $v) {
        $acc += $v;
        if ($acc >= $r['n'] / 2) return min(1.0, $k / 10 + 0.05);
    }
    return 1.0;
}

/** Докуда ставить форму (0…1) и на каких данных: ['at' => 0.4, 'basis' => 'article'|'site'|'default', 'n' => …]. */
function offer_target(string $slug, ?array $reads = null): array
{
    $reads ??= reads_load();
    $pick = null;
    if (($reads[$slug]['n'] ?? 0) >= OFFER_MIN_READS) $pick = [$reads[$slug], 'article'];
    elseif (($all = reads_sum($reads))['n'] >= OFFER_MIN_READS) $pick = [$all, 'site'];
    if (!$pick) return ['at' => OFFER_DEFAULT, 'basis' => 'default', 'n' => 0];
    [$r, $basis] = $pick;
    $at = 0.1;
    for ($f = 0.1; $f <= 0.9 + 1e-9; $f += 0.1) if (read_reach($r, $f) >= OFFER_REACH) $at = $f;
    return ['at' => round(max(0.2, min(0.7, $at)), 2), 'basis' => $basis, 'n' => $r['n']];
}

/**
 * Вставить $form в HTML текста статьи — перед подзаголовком H2 около $at (доля текста), не раньше 15% и не
 * в самом начале. Подзаголовков нет — после абзаца. Короткий текст — не вставляем (останется форма в конце).
 */
function offer_insert(string $html, float $at, string $form): string
{
    $total = mb_strlen(strip_tags($html));
    if ($total < OFFER_MIN_TEXT || $form === '') return $html;
    $frac = fn(int $pos) => mb_strlen(strip_tags(substr($html, 0, $pos))) / $total;
    $spots = [];
    if (preg_match_all('~<h2\b~', $html, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as $i => [, $pos]) if ($i > 0) $spots[] = [$pos, $frac($pos)];
    }
    if (!$spots && preg_match_all('~</p>~', $html, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as [, $pos]) $spots[] = [$pos + 4, $frac($pos + 4)];
    }
    $spots = array_values(array_filter($spots, fn($s) => $s[1] >= 0.15 && $s[1] <= 0.85));
    if (!$spots) return $html;
    $before = array_values(array_filter($spots, fn($s) => $s[1] <= $at + 0.02));
    $spot = $before ? end($before) : $spots[0];   // ближайшее место не дальше цели, иначе первое возможное
    return substr($html, 0, $spot[0]) . $form . substr($html, $spot[0]);
}

/** Что предлагать в статье: ['title', 'lead', 'button', 'product'] или null (формы нет). */
function offer_for(array $a): ?array
{
    if (function_exists('site_article_offer')) {
        $o = site_article_offer($a);
        if ($o === null) return null;
    } else {
        $topic = $a['category'] !== '' ? $a['category'] : $a['title'];
        $o = ['title' => 'Остались вопросы по теме «' . $topic . '»?', 'lead' => 'Оставьте телефон, и мы разберём вашу ситуацию и ответим по делу.'];
    }
    return ['title' => (string) ($o['title'] ?? ''), 'lead' => (string) ($o['lead'] ?? ''),
        'button' => (string) (($o['button'] ?? '') ?: 'Отправить'), 'product' => (string) ($o['product'] ?? ''),
        'wa' => (string) ($o['wa'] ?? '')];
}

/** Всплывающее окно с формой по теме статьи ('' — форма выключена на сайте или для этой статьи). */
function offer_html(array $a): string
{
    $tpl = parts()['offer_form'] ?? '';
    if ($tpl === '' || !($o = offer_for($a)) || $o['title'] === '') return '';
    $form = strtr($tpl, ['%%SOURCE%%' => e('blog-offer:' . $a['slug']), '%%TITLE%%' => e($o['title']), '%%LEAD%%' => e($o['lead']),
        '%%BUTTON%%' => e($o['button']), '%%PRODUCT%%' => e($o['product'])]);
    $wa = $o['wa'] !== '' ? '<a class="art-offer-wa" href="' . e($o['wa']) . '" target="_blank" rel="noopener">или напишите в WhatsApp</a>' : '';
    return '<div class="art-offer-pop" role="dialog" aria-label="' . e($o['title']) . '" hidden>'
        . '<button class="art-offer-close" type="button" aria-label="Закрыть">&times;</button>' . $form . $wa . '</div>' . offer_style();
}

/** Положение и появление окна — общее для всех сайтов; как выглядит сама форма (.art-offer), задаёт сайт. */
function offer_style(): string
{
    return '<style>.art-offer-pop{position:fixed;z-index:1000;left:10px;right:10px;bottom:10px;max-width:420px;margin:0 auto;'
        . 'max-height:calc(100vh - 20px);max-height:calc(100dvh - 20px);overflow:auto;overscroll-behavior:contain;border-radius:16px;'
        . 'box-shadow:0 18px 50px rgba(0,0,0,.22);transform:translateY(24px);opacity:0;transition:transform .32s cubic-bezier(.2,.8,.2,1),opacity .32s}'
        . '.art-offer-pop.on{transform:none;opacity:1}.art-offer-pop[hidden]{display:none}.art-offer-pop .art-offer{margin:0}'
        . '.art-offer-close{position:absolute;z-index:1;top:8px;right:8px;width:36px;height:36px;border:0;border-radius:50%;'
        . 'background:rgba(0,0,0,.07);color:inherit;font-size:22px;line-height:1;cursor:pointer}.art-offer-close:hover{background:rgba(0,0,0,.14)}'
        . '.art-offer-wa{display:block;padding:0 0 18px;margin-top:-6px;text-align:center;font-size:14px;color:inherit;opacity:.8}'
        . '@media(min-width:720px){.art-offer-pop{left:auto;right:24px;bottom:24px;margin:0}}'
        . '@media(prefers-reduced-motion:reduce){.art-offer-pop{transition:none}}</style>';
}

/** Счётчик дочитывания (api/read.php: до какого места текста дошёл, видел ли окно с формой) и показ окна,
 *  когда человек дочитал до метки OFFER_MARK. Окно не мешает: не выезжает поверх формы в конце статьи и прячется,
 *  когда до неё долистали; закрыл — пауза OFFER_PAUSE_DAYS дней, оставил заявку — OFFER_DONE_DAYS. */
function read_script(string $slug): string
{
    return '<script>(function(){var b=document.querySelector(".art-body .md");'
        . 'var t0=Date.now(),max=0,seen=0,sent=0,p=document.querySelector(".art-offer-pop"),m=document.querySelector(".art-offer-at"),'
        . 'end=document.getElementById("lead-form"),D=864e5,ls={};try{ls=localStorage}catch(e){}'
        . 'function ev(x){if(window.clarity)clarity("event",x)}'
        . 'function vis(el){if(!el)return 0;var q=el.getBoundingClientRect();return q.top<innerHeight&&q.bottom>0}'
        . 'var off=!p||!m||+ls.offerNo>Date.now();try{off=off||sessionStorage.offerShown}catch(e){}'
        . 'function show(){off=1;try{sessionStorage.offerShown=1}catch(e){}seen=1;p.hidden=false;'
        . 'requestAnimationFrame(function(){requestAnimationFrame(function(){p.classList.add("on")})});ev("offer_shown")}'
        . 'function hide(){if(!p||p.hidden)return;p.classList.remove("on");setTimeout(function(){p.hidden=true},350)}'
        . 'if(p){p.querySelector(".art-offer-close").onclick=function(){ls.offerNo=Date.now()+' . OFFER_PAUSE_DAYS . '*D;hide();ev("offer_close")};'
        . 'addEventListener("keydown",function(e){if(e.key==="Escape"&&!p.hidden)p.querySelector(".art-offer-close").click()});'
        . 'var f=p.querySelector("form");if(f)f.addEventListener("submit",function(){ls.offerNo=Date.now()+' . OFFER_DONE_DAYS . '*D;ev("offer_submit")})}'
        . 'function upd(){if(b){var r=b.getBoundingClientRect(),h=r.height||1,d=(innerHeight-r.top)/h;max=Math.max(max,Math.min(1,Math.max(0,d)))}'
        . 'if(!off&&m.getBoundingClientRect().top<innerHeight&&!vis(end))show();'
        . 'if(p&&!p.hidden&&vis(end)&&!p.contains(document.activeElement))hide()}'
        . 'function go(){if(!b||!navigator.sendBeacon||sent||Date.now()-t0<3000)return;sent=1;var x=new FormData();x.append("slug",' . json_encode($slug) . ');'
        . 'x.append("depth",Math.round(max*100));x.append("seen",seen);navigator.sendBeacon("/api/read.php",x)}'
        . 'addEventListener("scroll",upd,{passive:true});upd();'
        . 'addEventListener("pagehide",go);document.addEventListener("visibilitychange",function(){if(document.visibilityState==="hidden")go()});'
        . '})();</script>';
}

/** Для еженедельного отчёта: дочитывание и заявки из форм в статьях за $days дней. */
function offer_stats(int $days = 28, ?DateTimeImmutable $at = null): array
{
    require_once __DIR__ . '/leads.php';
    $at ??= now();
    $reads = reads_sum(reads_load(2, $at));
    $since = $at->modify("-$days days")->format('Y-m-d\TH:i:sP');
    $mid = $end = 0;
    foreach ([$at->format('Y-m'), $at->modify('-1 month')->format('Y-m')] as $month) {
        foreach (leads_list($month) as $l) {
            if (($l['at'] ?? '') < $since) continue;
            $src = (string) ($l['source'] ?? '');
            if (str_starts_with($src, 'blog-offer:')) $mid++;
            elseif (str_starts_with($src, 'blog:')) $end++;
        }
    }
    return ['reads' => $reads['n'], 'median' => $reads['n'] ? (int) round(read_median($reads) * 100) : null,
        'seen' => $reads['n'] ? (int) round($reads['seen'] / $reads['n'] * 100) : null, 'leads_mid' => $mid, 'leads_end' => $end];
}
