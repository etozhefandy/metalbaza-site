<?php
// Сторожок страниц и разбор скорости — общее для SEO-автопилота сайта (_blog/seo_checks.php) и пульта, который так же
// раз в неделю проверяет внешние сайты заказчиков (hub/extseo.php). Без зависимостей от сайта: ни SITE_*, ни DATA_DIR,
// ни блога — всё, что зависит от сайта (адрес, где хранить слепок), передаёт вызывающий.
//
//   drift_*()      — слепок важного для поиска на каждой странице из карты сайта (ответ сервера, title, описание, H1,
//                    canonical, noindex, настройка под телефон) и сравнение с прошлой неделей;
//   speed_parse()  — ответ Google PageSpeed (телефон) → оценка и полевые данные простыми словами.
declare(strict_types=1);

const DRIFT_MAX_PAGES = 200;
const DRIFT_PARALLEL = 8;

function page_path(string $url): string { return (string) (parse_url($url, PHP_URL_PATH) ?: '/'); }

/** Адреса из карты сайта: только этого сайта ($site — https://домен без слэша), не больше $max. */
function sitemap_urls_of(string $xml, string $site, int $max = DRIFT_MAX_PAGES): array
{
    preg_match_all('~<loc>\s*([^<\s]+)\s*</loc>~', $xml, $m);
    $site = rtrim($site, '/');
    return array_slice(array_values(array_unique(array_filter($m[1], fn($u) => str_starts_with($u, $site . '/'))))
        , 0, $max);
}

/** Что важно для поиска на одной странице. */
function drift_parse(int $code, string $html, string $to = ''): array
{
    $one = function (string $re) use ($html): string {
        return preg_match($re, $html, $m) ? trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
    };
    $tel = 0;
    if (preg_match_all('~<input\b[^>]*>~i', $html, $ins)) {
        foreach ($ins[0] as $in) {
            if (preg_match('~name="[^"]*(phone|tel)[^"]*"~i', $in) && !preg_match('~type="tel"~i', $in)) $tel++;
        }
    }
    return [
        'code' => $code,
        'to' => $to,                                   // куда перекидывает (для 301/302)
        'title' => mb_substr($one('~<title[^>]*>(.*?)</title>~is'), 0, 200),
        'desc' => mb_substr($one('~<meta\s+name="description"\s+content="([^"]*)"~i'), 0, 300),
        'h1' => mb_substr(preg_replace('/\s+/u', ' ', $one('~<h1\b[^>]*>(.*?)</h1>~is')), 0, 200),
        'canonical' => $one('~<link\s+rel="canonical"\s+href="([^"]*)"~i'),
        'noindex' => (bool) preg_match('~<meta\s+name="robots"\s+content="[^"]*noindex~i', $html),
        'viewport' => (bool) preg_match('~<meta\s+name="viewport"~i', $html),
        'tel_wrong' => $tel,
    ];
}

/** Скачать страницы пачками. $get — подмена в тестах: fn(string $url): [код, html, (куда перекидывает)]. $host — для подписи запроса. */
function drift_fetch(array $urls, ?callable $get = null, string $host = 'alfimov.kz'): array
{
    $out = [];
    if ($get) {
        foreach ($urls as $u) { $r = $get($u); $out[$u] = drift_parse((int) $r[0], (string) $r[1], (string) ($r[2] ?? '')); }
        return $out;
    }
    foreach (array_chunk($urls, DRIFT_PARALLEL) as $chunk) {
        $mh = curl_multi_init();
        $hs = [];
        foreach ($chunk as $u) {
            $ch = curl_init($u);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => "Mozilla/5.0 ($host seo drift check)"]);
            curl_multi_add_handle($mh, $ch);
            $hs[$u] = $ch;
        }
        do {
            $st = curl_multi_exec($mh, $running);
            if ($running) curl_multi_select($mh, 1.0);
        } while ($running && $st === CURLM_OK);
        foreach ($hs as $u => $ch) {
            $out[$u] = drift_parse((int) curl_getinfo($ch, CURLINFO_HTTP_CODE), (string) curl_multi_getcontent($ch),
                (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL));
            curl_multi_remove_handle($mh, $ch);
        }
        curl_multi_close($mh);
    }
    return $out;
}

/**
 * Сравнить слепки. → [['url', 'bad' => bool, 'what' => 'по-человечески']]. bad — поломка, которую надо чинить;
 * остальное — просто «изменилось» (могли поменять специально).
 */
function drift_diff(array $old, array $new): array
{
    $out = [];
    foreach ($new as $u => $n) {
        $o = $old[$u] ?? null;
        $p = page_path($u);
        $code = (int) ($n['code'] ?? 0);
        if (in_array($code, [301, 302, 307, 308], true)) {
            // не поломка: адрес перекидывает на другую страницу (копия статьи, старый адрес), но всё ещё лежит в карте сайта —
            // Google зря тратит на него время и пишет «не в индексе». Чинится удалением копии, а не разработчиком.
            $to = ($n['to'] ?? '') !== '' ? page_path($n['to']) : '';
            $blog = str_contains($p, '/blog/');
            $out[] = ['url' => $p, 'bad' => false, 'tidy' => true,
                'what' => 'адрес перекидывает' . ($to !== '' ? " на $to" : ' на другую страницу') . ', но всё ещё в карте сайта',
                'fix' => $blog ? 'это копия статьи — удалите её в админке (вкладка «Статьи»), переадресация останется'
                    : 'уберите этот адрес из карты сайта'];
            continue;
        }
        if ($code !== 200) {
            if (!$o || ($o['code'] ?? 0) === 200) $out[] = ['url' => $p, 'bad' => true, 'what' => $n['code'] ? "страница отвечает ошибкой {$n['code']}" : 'страница не открылась'];
            continue;
        }
        if (!$n['viewport']) $out[] = ['url' => $p, 'bad' => true, 'what' => 'нет настройки под телефон (viewport) — на телефоне страница будет мелкой'];
        if ($n['tel_wrong'] && (!$o || !($o['tel_wrong'] ?? 0))) $out[] = ['url' => $p, 'bad' => true, 'what' => 'поле телефона в форме открывает буквенную клавиатуру вместо цифр'];
        if ($n['title'] === '') $out[] = ['url' => $p, 'bad' => true, 'what' => 'пропал заголовок страницы для поиска (title)'];
        if (!$o || ($o['code'] ?? 0) !== 200) continue;   // новая или ожившая страница — сравнивать не с чем
        if ($n['noindex'] && !$o['noindex']) $out[] = ['url' => $p, 'bad' => true, 'what' => 'страницу закрыли от поиска (noindex) — Google её уберёт'];
        if ($o['canonical'] !== '' && $n['canonical'] !== $o['canonical']) {
            $self = $n['canonical'] === '' || rtrim(page_path($n['canonical']), '/') === rtrim($p, '/');
            $out[] = ['url' => $p, 'bad' => !$self, 'what' => $n['canonical'] === '' ? 'пропал canonical (адрес-оригинал)'
                : ($self ? 'поменялся canonical' : 'canonical теперь ведёт на другую страницу — Google может перестать её показывать')];
        }
        if ($o['h1'] !== '' && $n['h1'] === '') $out[] = ['url' => $p, 'bad' => true, 'what' => 'пропал главный заголовок H1'];
        elseif ($o['h1'] !== $n['h1'] && $n['h1'] !== '') $out[] = ['url' => $p, 'bad' => false, 'what' => "главный заголовок: «{$o['h1']}» → «{$n['h1']}»"];
        if ($o['title'] !== '' && $n['title'] !== '' && $o['title'] !== $n['title']) $out[] = ['url' => $p, 'bad' => false, 'what' => "заголовок в поиске: «{$o['title']}» → «{$n['title']}»"];
        if ($o['desc'] !== '' && $n['desc'] === '') $out[] = ['url' => $p, 'bad' => true, 'what' => 'пропало описание для поиска'];
        elseif ($o['desc'] !== $n['desc'] && $n['desc'] !== '') $out[] = ['url' => $p, 'bad' => false, 'what' => 'поменялось описание для поиска'];
    }
    foreach ($old as $u => $o) {
        if (!isset($new[$u]) && ($o['code'] ?? 0) === 200) $out[] = ['url' => page_path($u), 'bad' => false, 'what' => 'страница пропала из карты сайта'];
    }
    usort($out, fn($a, $b) => [$b['bad'], !empty($b['tidy'])] <=> [$a['bad'], !empty($a['tidy'])]);
    return $out;
}

// ---------------------------------------------------------------- скорость на телефоне (Google PageSpeed)

const SPEED_FIELD = ['LARGEST_CONTENTFUL_PAINT_MS' => 'загрузка главного', 'INTERACTION_TO_NEXT_PAINT' => 'отклик на нажатия',
    'CUMULATIVE_LAYOUT_SHIFT_SCORE' => 'прыжки вёрстки'];
const SPEED_CAT = ['FAST' => 'хорошо', 'AVERAGE' => 'средне', 'SLOW' => 'плохо'];
const SPEED_API = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';

/** Адрес запроса PageSpeed для телефона ($key — свой ключ Google, без него — общий бесплатный лимит). */
function speed_url(string $url, string $key = ''): string
{
    $q = http_build_query(['url' => $url, 'strategy' => 'mobile', 'category' => 'performance']);
    return SPEED_API . '?' . $q . ($key !== '' ? '&key=' . rawurlencode($key) : '');
}

/** Ответ PageSpeed → ['url', 'score' 0–100, 'lcp' сек, 'field' => [что => хорошо/средне/плохо]]. */
function speed_parse(string $url, array $d): array
{
    $score = $d['lighthouseResult']['categories']['performance']['score'] ?? null;
    $field = [];
    foreach (SPEED_FIELD as $k => $label) {
        $cat = $d['loadingExperience']['metrics'][$k]['category'] ?? '';
        if (isset(SPEED_CAT[$cat])) $field[$label] = SPEED_CAT[$cat];
    }
    $lcp = $d['lighthouseResult']['audits']['largest-contentful-paint']['numericValue'] ?? null;
    return ['url' => page_path($url), 'score' => $score === null ? null : (int) round($score * 100),
        'lcp' => $lcp === null ? null : round($lcp / 1000, 1), 'field' => $field];
}
