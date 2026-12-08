<?php
// Дополнительные проверки SEO-автопилота (добавлены 02.12.2026). Каждая — отдельная функция без сети
// (кроме drift_fetch и speed_check), её результат попадает в analysis.json / шаги проверки и в простой отчёт.
//
//   seo_themes()     — по каким темам сайт находят: запросы, сгруппированные по странице, которую для них выбрал
//                      сам Google (это честная группировка «по выдаче», без платных сервисов), и запросы без своей
//                      страницы — кандидаты в новые статьи;
//   page_mismatch()  — «не тот тип страницы»: человек хочет купить, а попадает в статью, или хочет прочитать,
//                      а попадает на страницу услуги. Примерная проверка по словам запроса (реальной выдачи Google
//                      у нас нет — для неё нужен платный сервис);
//   topic_brief()    — короткое задание автору перед написанием статьи: какие формулировки люди уже ищут,
//                      какой запрос (купить/узнать) и какую страницу не дублировать;
//   drift_*()        — сторожок: раз в неделю снимаем «слепок» важного для поиска на каждой странице из карты
//                      сайта (ответ сервера, title, описание, H1, canonical, noindex, настройка под телефон)
//                      и сравниваем с прошлой неделей — так видно, если правка сайта что-то тихо сломала;
//   speed_check()    — скорость главной на телефоне по Google PageSpeed (бесплатно, без ключа).
//
// Функции не меняют статьи и не трогают то, что уже делали seo_analyze/tune/links/index/geo — только добавляют данные.
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

function page_path(string $url): string { return (string) (parse_url($url, PHP_URL_PATH) ?: '/'); }

// ---------------------------------------------------------------- намерение запроса и тип страницы

const INTENT_BUY = '~(цен|стоимост|сколько сто|прайс|заказ|купить|куплю|продаж|недорог|дешев|под ключ|услуг|агент\p{L}*|компани|'
    . 'фирм|подрядчик|оптом|в розницу|доставк|аренд|бағас|сатып ал|тапсырыс)~u';
const INTENT_LEARN = '~(^|\s)(как|что такое|что лучше|почему|зачем|можно ли|нужно ли|какой|какая|какое|какие|чем отлича\p{L}*|своими руками|'
    . 'инструкц\p{L}*|пример\p{L}*|ошибк\p{L}*|совет\p{L}*|гост|размер\p{L}*|вес|таблиц\p{L}*|қалай|не үшін)(\s|$)~u';

/** 'buy' — хочет купить/заказать, 'learn' — хочет разобраться, '' — непонятно. */
function query_intent(string $q): string
{
    $q = mb_strtolower(trim($q));
    $learn = (bool) preg_match(INTENT_LEARN, $q);
    $buy = (bool) preg_match(INTENT_BUY, $q);
    if ($learn && !preg_match('~(цен|стоимост|сколько сто)~u', $q)) return 'learn';   // «как выбрать подрядчика» — узнать, хотя слово продающее
    if ($buy) return 'buy';
    return $learn ? 'learn' : '';
}

/** 'article' — статья блога, 'home' — главная, 'page' — страница услуги/каталога/лендинг. */
function page_kind(string $path): string
{
    if (preg_match('~^/([a-z]{2}/)?blog/[^/]+/?$~', $path)) return 'article';
    if (preg_match('~^/([a-z]{2}/)?$~', $path)) return 'home';
    return 'page';
}

// ---------------------------------------------------------------- темы (кластеры)

/**
 * $cur — строки Search Console [q, page, clicks, impr, pos]. → ['themes' => […], 'orphans' => […]]
 * Тема = страница, которую Google выбрал для группы запросов. Сироты — запросы с показами, но где лучшая
 * наша страница дальше 30-го места: своей сильной страницы под них нет.
 */
function seo_themes(array $cur): array
{
    $pages = [];
    $best = [];
    foreach ($cur as $r) {
        $p = page_path($r['page']);
        $t = $pages[$p] ?? ['page' => $p, 'clicks' => 0, 'impr' => 0, 'q' => []];
        $t['clicks'] += $r['clicks'];
        $t['impr'] += $r['impr'];
        $t['q'][$r['q']] = ($t['q'][$r['q']] ?? 0) + $r['impr'];
        $pages[$p] = $t;
        $b = $best[$r['q']] ?? null;
        $best[$r['q']] = ['impr' => ($b['impr'] ?? 0) + $r['impr'], 'pos' => min($b['pos'] ?? 999.0, (float) $r['pos'])];
    }
    $themes = [];
    foreach ($pages as $t) {
        if ($t['impr'] < 10) continue;
        arsort($t['q']);
        $themes[] = ['page' => $t['page'], 'clicks' => $t['clicks'], 'impr' => $t['impr'], 'n' => count($t['q']),
            'queries' => array_map('strval', array_slice(array_keys($t['q']), 0, 5))];
    }
    usort($themes, fn($a, $b) => [$b['clicks'], $b['impr']] <=> [$a['clicks'], $a['impr']]);
    $orphans = [];
    foreach ($best as $q => $b) if ($b['impr'] >= 10 && $b['pos'] > 30) $orphans[] = ['q' => (string) $q, 'impr' => $b['impr'], 'pos' => $b['pos']];
    usort($orphans, fn($a, $b) => $b['impr'] <=> $a['impr']);
    return ['themes' => array_slice($themes, 0, 10), 'orphans' => array_slice($orphans, 0, 10)];
}

// ---------------------------------------------------------------- не тот тип страницы (SXO)

function page_mismatch(array $cur): array
{
    $out = [];
    foreach ($cur as $r) {
        if ($r['impr'] < 20) continue;
        $p = page_path($r['page']);
        $kind = page_kind($p);
        $want = query_intent($r['q']);
        if ($want === 'buy' && $kind === 'article' && $r['pos'] > 5) {
            $out[] = ['q' => $r['q'], 'page' => $p, 'impr' => $r['impr'], 'pos' => $r['pos'], 'want' => 'buy',
                'fix' => 'люди хотят купить или заказать, а попадают в статью — нужна страница услуги или заметный переход из статьи на неё'];
        } elseif ($want === 'learn' && $kind !== 'article' && $r['pos'] > 10) {
            $out[] = ['q' => $r['q'], 'page' => $p, 'impr' => $r['impr'], 'pos' => $r['pos'], 'want' => 'learn',
                'fix' => 'люди хотят разобраться в вопросе, а попадают на продающую страницу — нужна статья-ответ'];
        }
    }
    usort($out, fn($a, $b) => $b['impr'] <=> $a['impr']);
    $seen = [];
    return array_slice(array_values(array_filter($out, function ($m) use (&$seen) {   // одна запись на запрос
        if (isset($seen[$m['q']])) return false;
        return $seen[$m['q']] = true;
    })), 0, 8);
}

/** Подсказки для Claude при правках статей (дописываются к tune_notes). */
function checks_notes(array $an): array
{
    $out = [];
    foreach ($an['mismatch'] ?? [] as $m) {
        $out[] = "Запрос «{$m['q']}» ведёт на {$m['page']}: {$m['fix']}.";
    }
    if (!empty($an['orphans'])) {
        $out[] = 'Под эти запросы у сайта нет сильной страницы (позиция дальше 30) — если тема подходит сайту, предложи их в new_topics: «'
            . implode('», «', array_column(array_slice($an['orphans'], 0, 8), 'q')) . '».';
    }
    return $out;
}

// ---------------------------------------------------------------- задание автору статьи (content brief)

function brief_stems(string $s): array
{
    preg_match_all('~[\p{L}\d]{4,}~u', mb_strtolower($s), $m);
    return array_values(array_unique(array_map(fn($w) => mb_substr($w, 0, 5), $m[0])));
}

/**
 * Перед тем как Claude напишет статью: что люди реально ищут по этой теме (из Search Console), какой это запрос
 * и какую нашу страницу Google уже показывает (не дублировать, а сослаться). Нет данных — пустая строка.
 */
function topic_brief(string $topic, array $keywords, ?array $an = null): string
{
    $an ??= read_json(DATA_DIR . '/seo/analysis.json');
    if (!$an || empty($an['queries'])) return '';
    $stems = brief_stems($topic . ' ' . implode(' ', $keywords));
    if (!$stems) return '';
    $hits = [];
    foreach ($an['queries'] as [$q, $impr, $pos]) {
        $qs = brief_stems((string) $q);
        $common = count(array_intersect($qs, $stems));
        if ($common >= min(2, count($qs))) $hits[] = [(string) $q, (int) $impr, (float) $pos];
    }
    $lines = [];
    if ($hits) {
        $lines[] = 'Что люди уже ищут в Google по этой теме (за 28 дней; используй эти формулировки в заголовках разделов и FAQ, если они по делу): '
            . implode('; ', array_map(fn($h) => "«{$h[0]}» ({$h[1]} показов)", array_slice($hits, 0, 10))) . '.';
    }
    $intent = query_intent((string) ($keywords[0] ?? $topic));
    if ($intent === 'buy') $lines[] = 'Главный запрос коммерческий — человек готов заказать: дай цены или из чего складывается цена, сроки и явный переход на страницу услуги.';
    elseif ($intent === 'learn') $lines[] = 'Главный запрос информационный — человек хочет разобраться: сначала прямой ответ в первом абзаце, потом подробности; продажа — мягко, в конце.';
    $taken = [];
    foreach ($an['themes'] ?? [] as $t) {
        if (array_intersect(brief_stems(implode(' ', $t['queries'])), $stems) && count($taken) < 3) $taken[] = $t['page'];
    }
    if ($taken) $lines[] = 'По похожим запросам Google уже показывает наши страницы: ' . implode(', ', $taken)
        . ' — не повторяй их, а дополни и сошлись на них.';
    return $lines ? "Задание по данным поиска:\n- " . implode("\n- ", $lines) : '';
}

// ---------------------------------------------------------------- сторожок изменений (drift)

const DRIFT_MAX_PAGES = 200;
const DRIFT_PARALLEL = 8;

function drift_file(): string { return DATA_DIR . '/seo/drift.json'; }

/** Адреса из карты сайта (только свой домен). */
function sitemap_urls(string $xml): array
{
    preg_match_all('~<loc>\s*([^<\s]+)\s*</loc>~', $xml, $m);
    $site = parts()['site_url'];
    return array_slice(array_values(array_unique(array_filter($m[1], fn($u) => str_starts_with($u, $site . '/'))))
        , 0, DRIFT_MAX_PAGES);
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

/** Скачать страницы пачками. $get — подмена в тестах: fn(string $url): [код, html, (куда перекидывает)]. */
function drift_fetch(array $urls, ?callable $get = null): array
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
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'Mozilla/5.0 (' . SITE_HOST . ' seo drift check)']);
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

/** Шаг «drift»: слепок всех страниц из карты сайта и сравнение с прошлым. */
function drift_run(string $sitemapXml, ?callable $get = null): array
{
    $urls = sitemap_urls($sitemapXml);
    if (!$urls) return ['pages' => 0, 'changes' => [], 'first' => false];
    $prev = read_json(drift_file());
    $snap = drift_fetch($urls, $get);
    $changes = $prev ? drift_diff($prev['pages'] ?? [], $snap) : drift_diff([], $snap);   // первый раз — только явные поломки
    write_json(drift_file(), ['date' => now()->format('Y-m-d H:i'), 'pages' => $snap]);
    return ['pages' => count($snap), 'changes' => array_slice($changes, 0, 30), 'first' => !$prev];
}

// ---------------------------------------------------------------- скорость на телефоне (Google PageSpeed)

const SPEED_FIELD = ['LARGEST_CONTENTFUL_PAINT_MS' => 'загрузка главного', 'INTERACTION_TO_NEXT_PAINT' => 'отклик на нажатия',
    'CUMULATIVE_LAYOUT_SHIFT_SCORE' => 'прыжки вёрстки'];
const SPEED_CAT = ['FAST' => 'хорошо', 'AVERAGE' => 'средне', 'SLOW' => 'плохо'];

/** PageSpeed Insights для телефона. $http — как в http_json (в тестах). */
function speed_check(string $url, ?callable $http = null): array
{
    $q = http_build_query(['url' => $url, 'strategy' => 'mobile', 'category' => 'performance']);
    $key = trim((string) (read_json(DATA_DIR . '/settings.json')['psi_key'] ?? ''));
    [$code, $d] = http_json('GET', 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed?' . $q . ($key !== '' ? '&key=' . rawurlencode($key) : ''),
        [], null, 110, $http);
    if ($code === 429) throw new AiError('Google PageSpeed: лимит бесплатных проверок, попробуем через неделю');
    if ($code !== 200) throw new AiError("Google PageSpeed ответил ошибкой ($code): " . ($d['error']['message'] ?? ''));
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
