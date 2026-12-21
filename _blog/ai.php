<?php
// ИИ для админки: статьи (Claude), картинки (OpenAI), идеи тем (подсказки Google/Яндекса → Claude).
// Ключи хранятся в DATA_DIR/settings.json (вне сайта), вводятся на странице «Настройки».
declare(strict_types=1);
if (!function_exists('net_ip_public')) require_once dirname(__DIR__) . '/api/_net.php';   // пульт мог уже подключить свою копию
require_once __DIR__ . '/lib.php';

const CLAUDE_MODEL = 'claude-opus-5-5';   // по умолчанию; выбирается в «Настройках» админки
// Модели Claude для статей, тем, правок и перелинковки. Цены — за 1 млн токенов (вход / выход), anthropic.com/pricing.
const CLAUDE_MODELS = [
    'claude-opus-5-5' => 'Opus 5.5 — сильнее всего ($4 / $20)',
    'claude-sonnet-5-5' => 'Sonnet 5.5 — вдвое дешевле, для статей обычно хватает ($2 / $10)',
];
const IMAGE_MODEL = 'gpt-image-2';
const IMAGE_FALLBACK = 'gpt-image-1.5';  // gpt-image-1 и dall-e-3 OpenAI выводит из работы
// качество картинок: medium по умолчанию; сайт может попросить high (SITE_IMAGE_QUALITY) — дороже, но заметно чище детали
define('IMAGE_QUALITY', defined('SITE_IMAGE_QUALITY') && in_array(SITE_IMAGE_QUALITY, ['medium', 'high'], true) ? SITE_IMAGE_QUALITY : 'medium');

class AiError extends RuntimeException {}

function settings(): array
{
    $s = read_json(DATA_DIR . '/settings.json') ?? [];
    // сайт без своих ключей ИИ (SITE_KEYS_FROM — папка данных другого сайта подписки, например alfimov-data)
    // берёт их оттуда: «безголовому» блогу заказчика не нужно отдельно вводить ключи Claude и OpenAI
    $from = defined('SITE_KEYS_FROM') ? (string) SITE_KEYS_FROM : '';
    // и служебный аккаунт Search Console (тот же «робот» — достаточно добавить его адрес пользователем в Search Console сайта)
    $keys = ['anthropic_key', 'openai_key', 'gsc_key'];
    if ($from !== '' && preg_match('/^[a-z0-9._-]+$/', $from) && array_filter($keys, fn($k) => empty($s[$k]))) {
        $d = read_json(dirname(DATA_DIR) . "/$from/settings.json") ?? [];
        foreach ($keys as $k) if (empty($s[$k]) && !empty($d[$k])) $s[$k] = $d[$k];
    }
    return $s;
}

function save_settings(array $s): void
{
    write_json(DATA_DIR . '/settings.json', $s);
    @chmod(DATA_DIR . '/settings.json', 0600);
}

/** Разделы сайта, на которые ведут статьи: товары каталога (slug, name, short, price). */
function services(): array { return function_exists('site_services') ? site_services() : parts()['services']; }

/**
 * Тексты ниши (кто пишет, для кого, правила цен, стиль картинок, затравки поиска, вопросы ИИ) — у каждого сайта свои:
 * _blog/prompts.php сайта (образец — prompts.example.php движка). {name} в тексте подставляется из $vars.
 */
function prompts(): array
{
    static $p = null;
    if ($p === null) {
        $file = is_file(__DIR__ . '/prompts.php') ? __DIR__ . '/prompts.php' : __DIR__ . '/prompts.example.php';
        $p = require $file;
    }
    return $p;
}

function P(string $key, array $vars = [])
{
    $v = prompts()[$key] ?? '';
    if (!is_string($v)) return $v;
    $map = [];
    foreach ($vars as $k => $x) $map['{' . $k . '}'] = (string) $x;
    return strtr($v, $map);
}

// ---------------------------------------------------------------- учёт трат Claude (бот autoalfimov)

/**
 * Сообщить боту, сколько токенов ушло на ответ Claude: баланс Anthropic общий у сайтов и ботов, а остаток владелец
 * смотрит в Mini App бота («💰 Балансы API»). Строка подключения — из бота («🔌 Подключить проект»):
 * `https://<бот>/api/public/ai-spend#aisp_…`, хранится в settings.json (`spend_link`, админка → Настройки).
 * Не задана — ничего не шлём. Ошибки сети молча пропускаем: учёт не должен мешать статье.
 */
function report_ai_spend(string $model, array $usage): void
{
    $link = trim((string) (settings()['spend_link'] ?? ''));
    if ($link === '' || !$usage || !str_contains($link, '#')) return;
    [$url, $token] = explode('#', $link, 2);
    $payload = json_encode(['model' => $model, 'usage' => $usage], JSON_UNESCAPED_UNICODE);
    if (getenv('ALFIMOV_OFFLINE')) { $GLOBALS['ai_spend_sent'][] = [$url, $token, json_decode($payload, true)]; return; }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'content-type: application/json'], CURLOPT_POSTFIELDS => $payload]);
    @curl_exec($ch);
}

const SPEND_LINK_RE = '~^https://[^\s#]+/api/public/ai-spend#aisp_[A-Za-z0-9_-]{20,}$~';

// ---------------------------------------------------------------- Claude

/**
 * Запрос к Claude со стримингом (длинные ответы без обрыва по таймауту) → [текст, stop_reason].
 * $post — подмена HTTP для тестов: fn(array $body): array [http_code, raw_sse_or_json].
 */
/**
 * Модель для одной статьи из очереди (выбрана при постановке): claude_override('claude-…') — задать,
 * claude_override(null) — сбросить, claude_override() — узнать.
 */
function claude_override(?string $m = null): ?string
{
    static $o = null;
    if (func_num_args()) $o = $m !== null && isset(CLAUDE_MODELS[$m]) ? $m : null;
    return $o;
}

/** Модель: выбранная для статьи, иначе из «Настроек» (неизвестная или пустая — по умолчанию). */
function claude_model(): string
{
    if ($o = claude_override()) return $o;
    $m = (string) (settings()['claude_model'] ?? '');
    return isset(CLAUDE_MODELS[$m]) ? $m : CLAUDE_MODEL;
}

function claude(array $body, ?callable $post = null): array
{
    $key = trim((string) (settings()['anthropic_key'] ?? ''));
    if ($post === null && $key === '') throw new AiError('Нет ключа Claude — вставьте его в «Настройках» админки');
    $body = ['model' => claude_model(), 'stream' => true] + $body;
    // 529 — Claude временно перегружен и отвечает сразу, без стрима, так что повтор почти ничего не стоит
    // по времени — до 2 коротких повторов перед тем, как сдаться и показать ошибку.
    // В тестах ($post задан) не повторяем — там фиксированное число вызовов $post.
    $attempts = $post ? 1 : 3;
    for ($try = 1; $try <= $attempts; $try++) {
        if ($post) {
            [$code, $raw] = $post($body);
        } else {
            @set_time_limit(600);
            $ch = curl_init('https://api.anthropic.com/v1/messages');
            curl_setopt_array($ch, [
                CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 540, CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_HTTPHEADER => ['x-api-key: ' . $key, 'anthropic-version: 2023-06-01', 'content-type: application/json'],
                CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
            ]);
            $raw = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            if ($raw === false) throw new AiError('Нет связи с Claude API: ' . $err);
        }
        if ($code === 529 && $try < $attempts) { sleep($try * 5); continue; }
        break;
    }
    if ($code !== 200) {
        $msg = json_decode((string) $raw, true)['error']['message'] ?? '';
        if ($code === 401) throw new AiError('Claude отклонил ключ — проверьте его в «Настройках»');
        if ($code === 429) throw new AiError('Лимит запросов Claude — попробуйте через минуту');
        if ($code === 529) throw new AiError('Claude сейчас перегружен — попробуйте через пару минут');
        if (stripos($msg, 'credit balance') !== false)
            throw new AiError('На счёте Claude (Anthropic) закончились деньги — пополните баланс в console.anthropic.com → Billing');
        throw new AiError("Ошибка Claude API ($code)" . ($msg ? ": $msg" : ''));
    }
    $text = '';
    $stop = '';
    $usage = [];
    $model = (string) $body['model'];
    foreach (preg_split('/\r?\n/', (string) $raw) as $line) {
        if (!str_starts_with($line, 'data:')) continue;
        $ev = json_decode(trim(substr($line, 5)), true);
        if (!is_array($ev)) continue;
        $type = $ev['type'] ?? '';
        if ($type === 'content_block_delta' && ($ev['delta']['type'] ?? '') === 'text_delta') $text .= $ev['delta']['text'];
        elseif ($type === 'message_start') {
            $usage = (array) ($ev['message']['usage'] ?? []);
            $model = (string) ($ev['message']['model'] ?? $model);
        } elseif ($type === 'message_delta') {
            $stop = $ev['delta']['stop_reason'] ?? $stop;
            $usage = array_merge($usage, (array) ($ev['usage'] ?? []));   // итог по выходу (и поиску) — в конце
            report_ai_spend($model, $usage);
        } elseif ($type === 'error') {
            $t = $ev['error']['type'] ?? '';
            if ($t === 'overloaded_error') throw new AiError('Claude сейчас перегружен — попробуйте через пару минут');
            throw new AiError('Ошибка Claude: ' . ($ev['error']['message'] ?? $t));
        }
    }
    if ($stop === 'refusal') throw new AiError('Claude отказался выполнять запрос — переформулируйте тему');
    if ($stop === 'max_tokens') throw new AiError('Ответ не уместился в лимит — уменьшите объём');
    return [$text, $stop];
}

function claude_json(array $body, ?callable $post = null): array
{
    [$text] = claude($body, $post);
    $data = json_decode($text, true);
    if (!is_array($data)) throw new AiError('Claude вернул неразборчивый ответ — попробуйте ещё раз');
    return $data;
}

// ---------------------------------------------------------------- статьи

const ARTICLE_SCHEMA = [
    'type' => 'object',
    'properties' => [
        'slug' => ['type' => 'string', 'description' => 'латиница, цифры, дефис; 3–6 слов'],
        'title' => ['type' => 'string', 'description' => 'h1 для человека'],
        'seo_title' => ['type' => 'string', 'description' => '<title> до 60 символов, главный ключ в начале'],
        'description' => ['type' => 'string', 'description' => 'meta description 140–160 символов'],
        'lead' => ['type' => 'string', 'description' => 'подзаголовок под h1, 1–2 предложения'],
        'summary' => ['type' => 'string', 'description' => 'блок «Коротко»: суть статьи в 2–3 предложениях'],
        'category' => ['type' => 'string'],
        'keywords' => ['type' => 'array', 'items' => ['type' => 'string']],
        'body_md' => ['type' => 'string', 'description' => 'тело статьи в markdown, без h1'],
        'faq' => ['type' => 'array', 'items' => [
            'type' => 'object',
            'properties' => ['q' => ['type' => 'string'], 'a' => ['type' => 'string']],
            'required' => ['q', 'a'], 'additionalProperties' => false,
        ]],
        'related' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'slug существующих статей'],
    ],
    'required' => ['slug', 'title', 'seo_title', 'description', 'lead', 'summary', 'category', 'keywords', 'body_md', 'faq', 'related'],
    'additionalProperties' => false,
];

function writer_system_prompt(): string
{
    $services = implode("\n", array_map(fn($s) => "- {$s['name']} — /{$s['slug']}/ — {$s['short']}", services()));
    return P('writer', ['services' => $services]) . "\n\n" . HUMAN_STYLE;
}

// ---------------------------------------------------------------- «пиши как человек»

/**
 * Общие для всех сайтов правила стиля: статья не должна читаться как текст нейросети. Собраны по эссе Википедии
 * «Признаки сгенерированности текста» (ru.wikipedia.org/wiki/Википедия:Признаки_сгенерированности_текста).
 * Дописываются в конец писательского промпта сайта и важнее его. Длинное тире (—) дополнительно вычищает
 * polish_dashes(): модель иногда срывается, поэтому одной просьбы мало. В самом тексте правил тире нет нарочно.
 */
const HUMAN_STYLE = <<<'TXT'
СТИЛЬ: ПИШИ КАК ЖИВОЙ АВТОР, А НЕ КАК НЕЙРОСЕТЬ. Эти правила важнее всего, что написано выше, на любом языке статьи.

Пунктуация:
- Никогда не используй длинное тире (символ «—»), ни в одном поле: заголовок, лид, текст, таблицы, FAQ, описание. Вместо него
  точка и новое предложение, запятая, двоеточие или скобки. Определение пиши без тире: «Арматура нужна, чтобы…»,
  «Таргет показывает рекламу тем, кто…». Пункт списка не начинай с жирного слова и тире после него, пиши обычным предложением.
- Диапазоны чисел пиши так: «5–9 дней», «от 5 до 9 дней».
- Без эмодзи. Жирный шрифт редко, только для по-настоящему важного (одна-две фразы на раздел), не для обычных слов.

Запрещённые слова и обороты (и их близкие варианты):
- вступления и концовки: «в современном мире», «в наше время», «в данной статье мы рассмотрим», «давайте разберёмся»,
  «подводя итог», «в заключение», «таким образом», «в целом», «вкратце»;
- пустые маркеры: «важно отметить», «стоит отметить», «стоит подчеркнуть», «необходимо учитывать», «крайне важно»,
  «не секрет, что», «как известно», «следует помнить»;
- раздутая значимость: «играет ключевую/важную роль», «является ключевым фактором», «служит напоминанием», «неотъемлемая часть»,
  «открывает новые горизонты/возможности», «выводит на новый уровень», «революция», «поворотный момент», «уникальный»;
- рекламные штампы: «богатый», «яркий», «разнообразный», «может похвастаться», «в самом сердце», «захватывающий»,
  «комплексный подход», «эффективное решение», «широкий спектр», «индивидуальный подход»;
- безликие глаголы, когда действует неодушевлённый предмет: «подчёркивает», «демонстрирует», «отражает», «способствует»,
  «обеспечивает», «позволяет» (лучше прямо: кто и что делает);
- ссылки на безымянных авторитетов: «эксперты считают», «исследования показывают», «по данным отрасли», «многие компании»;
- фразы чат-бота: «конечно», «безусловно», «надеюсь, это поможет», «если у вас остались вопросы», «ниже представлен обзор».

Построение текста:
- Без конструкций «не просто X, а Y», «не только X, но и Y», «это не про X, это про Y».
- Без троек ради ритма («быстро, удобно и надёжно»): перечисляй столько, сколько есть на деле.
- Разная длина предложений и абзацев: короткие рядом с длинными. Не начинай абзацы одинаково.
- Не меняй название предмета на синонимы ради разнообразия («сервис», «платформа», «решение»): повторить слово нормально.
- Без раздела «Заключение», «Вывод», «Итоги» и без пересказа статьи в конце. Последний раздел даёт следующий шаг
  для читателя и мягкий призыв, с содержательным заголовком.
- Без раздела «Несмотря на трудности… перспективы» и без туманного оптимизма в конце разделов.
- Списки только там, где правда перечень или шаги. Рассуждение пиши связным текстом.
- Не начинай статью или раздел с определения заголовка («X это…», «X является…»): сразу к сути и ответу.

Содержание:
- Конкретика вместо общих слов: цифры, сроки, суммы, названия, примеры из практики Казахстана, типичные ошибки.
  Нет точной цифры, не пиши её и не заменяй размытой формулировкой.
- Можно и нужно иметь позицию: где-то сказать «это пустая трата денег», признать ограничения, честно написать,
  когда что-то не сработает. Не уравновешивай каждое утверждение оговоркой.
- Обращайся к читателю на «вы», как опытный специалист объясняет знакомому: спокойно, прямо, без пафоса и канцелярита.
TXT;

/** Поля статьи с текстом для читателя (FAQ — пары [вопрос, ответ]). */
const PUBLIC_TEXT_FIELDS = ['title', 'seo_title', 'description', 'lead', 'summary', 'body_md'];

/** Длинное тире без модели: запасной путь, если правка через Claude не удалась. Диапазон «5—9» → «5–9»,
 *  пустая ячейка таблицы → «-», «**Слово** — текст» → «**Слово**: текст», «X — это Y» → «X это Y», остальное → запятая. */
function dedash(string $s): string
{
    if (!str_contains($s, '—')) return $s;
    $s = preg_replace('/(\d)\s*—\s*(\d)/u', '$1–$2', $s);
    $s = preg_replace('/(?<=\|)[ \t]*—[ \t]*(?=\|)/u', ' - ', $s);
    $s = preg_replace('/(\*\*|__)[ \t]+—[ \t]+/u', '$1: ', $s);
    $s = preg_replace('/^([ \t]*(?:[-*+][ \t]+|\d+\.[ \t]+)?)—[ \t]*/mu', '$1', $s);
    $s = preg_replace('/[ \t]+—[ \t]+(?=(?:это|значит|то есть|бұл)[\s,.])/u', ' ', $s);
    $s = preg_replace('/[ \t]*—[ \t]*/u', ', ', $s);
    $s = preg_replace('/,[ \t]*(?=[,.:;!?)])/u', '', $s);
    return preg_replace('/^, /mu', '', $s);
}

const DEDASH_SCHEMA = [
    'type' => 'object',
    'properties' => ['lines' => ['type' => 'array', 'items' => ['type' => 'string']]],
    'required' => ['lines'], 'additionalProperties' => false,
];

/**
 * Убрать длинное тире из готовой статьи. Строки с «—» уходят одним коротким запросом к Sonnet: он переписывает
 * только их и сохраняет разметку. Ответ не того размера или с тире — берём dedash() (без модели), так что тире
 * в статье не останется в любом случае. $data — ответ write/rewrite_article (faq уже пары [q, a]).
 */
function polish_dashes(array $data, ?callable $post = null): array
{
    $lines = [];
    $collect = function (string $s) use (&$lines) {
        foreach (preg_split('/\R/u', $s) as $l) if (str_contains($l, '—') && !in_array($l, $lines, true)) $lines[] = $l;
    };
    foreach (PUBLIC_TEXT_FIELDS as $f) if (is_string($data[$f] ?? null)) $collect($data[$f]);
    foreach ($data['faq'] ?? [] as $qa) foreach ((array) $qa as $x) $collect((string) $x);
    if (!$lines) return $data;
    $map = [];
    $prev = claude_override();
    try {
        claude_override(isset(CLAUDE_MODELS['claude-sonnet-5-5']) ? 'claude-sonnet-5-5' : null);
        $out = claude_json([
            'max_tokens' => 16000,
            'output_config' => ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => DEDASH_SCHEMA]],
            'messages' => [['role' => 'user', 'content' => "Ниже строки из статьи, по одной в элементе списка. Перепиши каждую так, "
                . "чтобы в ней не осталось длинного тире (символ U+2014), а текст звучал естественно, как у живого автора.\n"
                . "Как заменять:\n"
                . "- Определение «X — это Y» перестрой в обычное предложение: «Налоговая проверка — это процедура, в которой орган "
                . "проверяет налоги» → «При налоговой проверке орган смотрит, правильно ли вы считали и платили налоги»; "
                . "«Таргет — это реклама по интересам» → «Таргет показывает рекламу по интересам». Не пиши «X: это Y» и «X это Y».\n"
                . "- Пропущенная связка («Срок — 10 дней») → «Срок 10 дней» или «Срок составляет 10 дней».\n"
                . "- Пояснение или вывод после тире → двоеточие, запятая или новое предложение, как грамотнее.\n"
                . "- Пункт списка «**Слово** — текст» → «**Слово**: текст» или «**Слово.** Текст».\n"
                . "- Диапазон чисел → короткое «–» («5–9 дней»). Пустая ячейка таблицы → «-».\n"
                . "Меняй только место с тире и то, что нужно для грамматики рядом. Смысл, цифры, ссылки и разметку markdown "
                . "(**, |, #, -, [текст](адрес)) оставь как есть. Верни столько же строк и в том же порядке.\n\n" . json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)]],
        ], $post)['lines'] ?? null;
        if (is_array($out) && count($out) === count($lines)) {
            foreach ($lines as $i => $l) {
                $n = (string) $out[$i];
                if (trim($n) !== '' && !str_contains($n, '—')) $map[$l] = $n;
            }
        }
    } catch (Throwable $e) {
        // запасной путь ниже: статья важнее красивой правки
    } finally {
        claude_override($prev);
    }
    $fix = fn(string $s) => dedash($map ? strtr($s, $map) : $s);
    foreach (PUBLIC_TEXT_FIELDS as $f) if (is_string($data[$f] ?? null)) $data[$f] = $fix($data[$f]);
    if (isset($data['faq'])) $data['faq'] = array_map(fn($qa) => array_map(fn($x) => $fix((string) $x), (array) $qa), $data['faq']);
    return $data;
}

function writer_user_prompt(string $topic, array $keywords, string $notes, int $words, array $existing, string $lang = 'ru'): string
{
    $lines = [trim($topic) !== '' ? 'Тема статьи: ' . trim($topic) : 'Тема статьи: выбери сам по источнику — то, что полезно читателю сайта.'];
    if ($keywords) $lines[] = 'Поисковые запросы (первый — главный): ' . implode('; ', $keywords);
    $lines[] = "Объём тела: около $words слов.";
    if (trim($notes) !== '') $lines[] = 'Пожелания редактора: ' . trim($notes);
    if ($lang === 'kk') {
        $lines[] = 'Язык статьи: казахский. Весь текст — заголовок, лид, тело, краткое содержание, FAQ, описание для поиска — '
            . 'пиши на грамотном литературном казахском языке, естественно, не как перевод с русского. Адрес статьи (slug) всё равно латиницей.';
    }
    $lines[] = $existing
        ? "Существующие статьи блога ($lang: slug — заголовок):\n" . implode("\n", array_map(fn($a) => "- {$a['slug']} — {$a['title']}", $existing))
        : 'Других статей на этом языке в блоге пока нет.';
    return implode("\n", $lines);
}

/** Черновик статьи: все SEO-поля + тело. Публикует всегда человек.
 *  $source — материал-повод (статья, пост в Instagram): ['url','title','text','images' => [[mime, base64], …]].
 *  $existing — статьи блога ТОГО ЖЕ языка (для «похожих статей»/проверки slug — незачем предлагать перевод как related). */
function write_article(string $topic, array $keywords, string $notes, int $words, array $existing, ?callable $post = null, ?array $source = null, string $lang = 'ru'): array
{
    $has_source = $source && (trim((string) ($source['text'] ?? '')) !== '' || !empty($source['images']));
    if (trim($topic) === '' && !$has_source) throw new AiError('Укажите тему статьи или источник');
    $keywords = str_list($keywords);
    $text = writer_user_prompt($topic, $keywords, $notes, $words, $existing, $lang);
    $content = $text;
    if ($has_source) {
        $content = [];
        foreach ($source['images'] ?? [] as [$mime, $b64]) {
            $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => $b64]];
        }
        $content[] = ['type' => 'text', 'text' => source_prompt($source) . "\n\n" . $text];
    }
    $data = claude_json([
        'max_tokens' => 32000,
        'thinking' => ['type' => 'adaptive'],
        'output_config' => ['effort' => 'high', 'format' => ['type' => 'json_schema', 'schema' => ARTICLE_SCHEMA]],
        'system' => writer_system_prompt() . ($has_source ? "\n" . source_rules() : ''),
        'messages' => [['role' => 'user', 'content' => $content]],
    ], $post);
    $known = array_column($existing, 'slug');
    $data['faq'] = array_map(fn($f) => [$f['q'] ?? '', $f['a'] ?? ''], $data['faq'] ?? []);
    $data['related'] = array_values(array_filter($data['related'] ?? [], fn($s) => in_array($s, $known, true)));
    $data['keywords'] = ($data['keywords'] ?? []) ?: $keywords;
    if (!preg_match(SLUG_RE, (string) ($data['slug'] ?? ''))) $data['slug'] = slugify((string) ($data['slug'] ?? $data['title'] ?? ''));
    return polish_dashes($data, $post);
}

/** Статьи, где в тексте для читателя ещё есть длинное тире (старые, написанные до правил HUMAN_STYLE). */
function articles_with_dashes(): array
{
    return array_values(array_filter(load_all(), function ($a) {
        foreach (PUBLIC_TEXT_FIELDS as $f) if (str_contains((string) ($a[$f] ?? ''), '—')) return true;
        return str_contains(json_encode($a['faq'] ?? [], JSON_UNESCAPED_UNICODE), '—');
    }));
}

/**
 * Почистить длинное тире в уже написанных статьях, по $limit штук за вызов (каждая статья — один короткий запрос
 * к Sonnet, у хостинга ограничено время ответа). Перед правкой копия статьи ложится в DATA_DIR/backup-dedash/
 * (один раз: повторный запуск не затирает оригинал). Адрес, даты публикации и картинки не меняются.
 * Возвращает ['done' => [slug…], 'left' => сколько статей с тире осталось].
 */
function dedash_articles(int $limit = 2, ?callable $post = null, string $redo = ''): array
{
    $dir = DATA_DIR . '/backup-dedash';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $done = [];
    // $redo — переделать одну статью заново из сохранённого оригинала (если первая правка вышла неудачной)
    $list = $redo !== '' && preg_match(SLUG_RE, $redo) && is_file("$dir/$redo.json")
        ? [normalize(read_json("$dir/$redo.json"))] : array_slice(articles_with_dashes(), 0, max(1, $limit));
    foreach ($list as $a) {
        $bak = "$dir/{$a['slug']}.json";
        if (!is_file($bak)) write_json($bak, $a);
        $a = save_article(polish_dashes($a, $post), $a['slug']);
        if (is_live($a)) { try { indexnow_article($a); } catch (Throwable $e) { error_log('indexnow: ' . $e->getMessage()); } }
        $done[] = $a['slug'];
    }
    return ['done' => $done, 'left' => count(articles_with_dashes())];
}

// ---------------------------------------------------------------- переписать по комментарию

/** Та же ARTICLE_SCHEMA, но без slug — правка существующей статьи, адрес (URL) не меняется. */
function rewrite_schema(): array
{
    $props = ARTICLE_SCHEMA['properties'];
    unset($props['slug']);
    return ['type' => 'object', 'properties' => $props,
        'required' => array_values(array_diff(ARTICLE_SCHEMA['required'], ['slug'])), 'additionalProperties' => false];
}

function rewrite_user_prompt(array $a, string $comment, array $existing): string
{
    $lines = ['Текущая статья — перепиши её с учётом комментария ниже. Это не новая тема, адрес статьи не меняется.',
        'Заголовок: ' . $a['title'], 'Лид: ' . $a['lead'], '«Коротко»: ' . $a['summary'], 'Раздел: ' . $a['category'],
        'Запросы (первый — главный): ' . implode('; ', $a['keywords']), "Текст:\n" . $a['body_md']];
    if ($a['faq']) $lines[] = "FAQ:\n" . implode("\n", array_map(fn($f) => "- {$f[0]} — {$f[1]}", $a['faq']));
    if (($a['lang'] ?? 'ru') === 'kk') $lines[] = 'Язык статьи — казахский, пиши ответ на казахском.';
    $lines[] = "\nКомментарий редактора — что поправить:\n" . trim($comment);
    $lines[] = $existing
        ? "Существующие статьи блога (slug — заголовок):\n" . implode("\n", array_map(fn($x) => "- {$x['slug']} — {$x['title']}", $existing))
        : 'Других статей в блоге пока нет.';
    return implode("\n", $lines);
}

/** Переписать статью по комментарию редактора: тот же адрес (slug), всё остальное — заново, с учётом текущего
 *  текста и комментария. Не сохраняет — просто возвращает черновик, публикует и сохраняет всегда человек. */
function rewrite_article(array $current, string $comment, array $existing, ?callable $post = null): array
{
    if (trim($comment) === '') throw new AiError('Опишите, что поправить');
    $data = claude_json([
        'max_tokens' => 32000,
        'thinking' => ['type' => 'adaptive'],
        'output_config' => ['effort' => 'high', 'format' => ['type' => 'json_schema', 'schema' => rewrite_schema()]],
        'system' => writer_system_prompt(),
        'messages' => [['role' => 'user', 'content' => rewrite_user_prompt($current, $comment, $existing)]],
    ], $post);
    $known = array_column($existing, 'slug');
    $data['faq'] = array_map(fn($f) => [$f['q'] ?? '', $f['a'] ?? ''], $data['faq'] ?? []);
    $data['related'] = array_values(array_filter($data['related'] ?? [], fn($s) => in_array($s, $known, true)));
    $data['keywords'] = ($data['keywords'] ?? []) ?: $current['keywords'];
    $data['slug'] = $current['slug'];
    return polish_dashes($data, $post);
}

// ---------------------------------------------------------------- статья по источнику

// Свежий материал (новость, пост в Instagram) — повод для статьи «в повестке». Свой текст, а не пересказ:
// поисковики не ранжируют копии, а чужой текст целиком брать нельзя.
function source_rules(): string { return P('source_rules'); }

function source_prompt(array $source): string
{
    $lines = ['ИСТОЧНИК (информационный повод для статьи):'];
    if (!empty($source['url'])) $lines[] = 'Адрес: ' . $source['url'];
    if (!empty($source['title'])) $lines[] = 'Заголовок: ' . $source['title'];
    if (!empty($source['images'])) $lines[] = 'Скриншоты/картинки источника приложены выше — прочитай текст на них.';
    if (trim((string) ($source['text'] ?? '')) !== '') $lines[] = "Текст:\n" . mb_substr(trim($source['text']), 0, 20000);
    return implode("\n", $lines);
}

/** Только публичные адреса: сервер не должен ходить во внутреннюю сеть хостинга (проверка — api/_net.php). */
function public_url(string $url): bool { return net_target($url, true) !== null; }

function http_get(string $url, string $ua, int $max = 3_000_000, ?array $target = null): array
{
    $ch = curl_init($url);
    if ($target) net_pin($ch, $target);   // соединяемся ровно с проверенным адресом
    $buf = '';
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_USERAGENT => $ua,
        CURLOPT_HTTPHEADER => ['Accept-Language: ru-RU,ru;q=0.9,kk;q=0.8,en;q=0.5'], CURLOPT_ENCODING => '',
        CURLOPT_WRITEFUNCTION => function ($c, $chunk) use (&$buf, $max) {
            $buf .= $chunk;
            return strlen($buf) > $max ? 0 : strlen($chunk);
        },
    ]);
    curl_exec($ch);
    $info = ['code' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'type' => (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE),
        'location' => (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL)];
    return [$buf, $info];
}

/** Скачивает страницу по ссылке (редиректы — вручную, с проверкой каждого адреса). */
function fetch_page(string $url, string $ua): array
{
    for ($hop = 0; $hop < 5; $hop++) {
        $t = net_target($url, true);
        if (!$t) throw new AiError('Ссылка не открывается: нужен обычный адрес сайта http(s)://…');
        [$body, $info] = http_get($url, $ua, 3_000_000, $t);
        if ($info['code'] >= 300 && $info['code'] < 400 && $info['location']) { $url = $info['location']; continue; }
        if ($info['code'] !== 200 || $body === '') throw new AiError("Сайт по ссылке не отдал страницу (код {$info['code']}) — вставьте текст или скриншот");
        return [$body, $info['type'], $url];
    }
    throw new AiError('Слишком много перенаправлений по ссылке');
}

function to_utf8(string $html, string $ctype): string
{
    if (preg_match('/charset=([\w-]+)/i', $ctype, $m) || preg_match('/<meta[^>]+charset=["\']?([\w-]+)/i', $html, $m)) {
        $cs = strtoupper($m[1]);
        if ($cs !== 'UTF-8' && $cs !== 'UTF8') $html = (string) @mb_convert_encoding($html, 'UTF-8', $cs);
    }
    return mb_check_encoding($html, 'UTF-8') ? $html : (string) mb_convert_encoding($html, 'UTF-8', 'Windows-1251');
}

function meta_tag(string $html, string $name): string
{
    foreach (['property', 'name'] as $attr) {
        if (preg_match('/<meta[^>]+' . $attr . '=["\']' . preg_quote($name, '/') . '["\'][^>]*content=["\']([^"\']*)/i', $html, $m)
            || preg_match('/<meta[^>]+content=["\']([^"\']*)["\'][^>]*' . $attr . '=["\']' . preg_quote($name, '/') . '["\']/i', $html, $m)) {
            return trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
    }
    return '';
}

/** HTML статьи → заголовок и основной текст (без меню, скриптов и подвала). */
function extract_source(string $html): array
{
    $title = meta_tag($html, 'og:title');
    if ($title === '' && preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m)) $title = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $desc = meta_tag($html, 'og:description') ?: meta_tag($html, 'description');
    $body = $html;
    foreach (['article', 'main'] as $tag) {
        if (preg_match_all("#<$tag\b[^>]*>(.*?)</$tag>#is", $html, $m)) {
            usort($m[1], fn($a, $b) => strlen($b) - strlen($a));
            if (strlen(strip_tags($m[1][0])) > 500) { $body = $m[1][0]; break; }
        }
    }
    $body = preg_replace(['#<!--.*?-->#s', '#<(script|style|noscript|svg|nav|header|footer|aside|form|iframe)\b.*?</\1>#is'], ' ', $body);
    $body = preg_replace('#<(br|/p|/h[1-6]|/li|/div|/tr)\b[^>]*>#i', "\n", $body);
    $text = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(preg_replace(["/[ \t\x{00A0}]+/u", "/\n\s*\n+/"], [' ', "\n\n"], $text));
    if (mb_strlen($text) < 200 && $desc !== '') $text = $desc . ($text !== '' ? "\n\n$text" : '');
    return ['title' => $title, 'text' => mb_substr($text, 0, 20000), 'image_url' => meta_tag($html, 'og:image')];
}

/** Картинка по ссылке → [mime, base64] для Claude (до ~4 МБ), иначе null. */
function fetch_image(string $url): ?array
{
    if ($url === '' || !public_url($url)) return null;
    [$bin, $info] = http_get($url, 'Mozilla/5.0', 4_500_000);
    $mime = strtolower(trim(explode(';', $info['type'])[0]));
    if ($info['code'] !== 200 || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true) || strlen($bin) > 4_400_000) return null;
    return [$mime, base64_encode($bin)];
}

/** og:description поста: «12 likes, 3 comments - user on October 1, 2026: "подпись"» → подпись. */
function insta_caption(string $desc): string
{
    return trim(preg_match('/^[^:]{0,200}:\s*["“](.*)["”]\s*\.?$/su', $desc, $m) ? $m[1] : $desc);
}

/**
 * Источник по ссылке. Instagram отдаёт подпись поста и картинку только «превью-роботам» (как при
 * отправке ссылки в мессенджер), поэтому для него — заголовок facebookexternalhit и разбор og-тегов.
 */
function fetch_source(string $url): array
{
    $url = trim($url);
    $insta = (bool) preg_match('#^https?://(www\.)?instagram\.com/#i', $url);
    $ua = $insta ? 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)'
        : 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0 Safari/537.36';
    [$html, $ctype, $final] = fetch_page($url, $ua);
    $src = extract_source(to_utf8($html, $ctype));
    if ($insta) {
        $src['text'] = insta_caption(meta_tag($html, 'og:description'));
        if ($src['text'] === '') throw new AiError('Instagram не отдал текст поста — сделайте скриншоты поста и прикрепите их');
    }
    $src['url'] = $final;
    $src['images'] = [];
    if ($insta && ($img = fetch_image($src['image_url']))) $src['images'][] = $img;
    if (mb_strlen($src['text']) < 80 && !$src['images']) throw new AiError('По ссылке почти нет текста — вставьте текст или скриншот');
    return $src;
}

// ---------------------------------------------------------------- картинки

// Визуальный язык сайта. Промпт из слоёв (подход agency-os): постоянные слои держат стиль и качество,
// переменные (сюжет, приём съёмки) дают разнообразие. Цвета — ТОЛЬКО словами: hex-код модель печатает в кадре.
function img_style(): string { return P('img_style'); }
function img_bans(): string { return P('img_bans'); }
function people_rule(): string { return P('people_rule'); }
function no_people_rule(): string { return P('no_people_rule'); }
function people_scenes(): array { return P('people_scenes'); }
// Приёмы съёмки из словаря agency-os, отобраны под спокойный стиль сайта.
const TECHNIQUES = [
    'shot perfectly top-down, objects and people arranged on a plane',
    'low camera angle looking up, heroic monumental perspective',
    'wide shot, the subject small inside a large architectural space',
    'subject rendered as a backlit silhouette against a luminous wall',
    'hard direct light with crisp graphic shadow shapes',
    'composition built on reflections in glass and polished surfaces',
    'graphic cast shadows used as the main compositional element',
    'deliberate play of scale, an ordinary object made giant',
    'vast negative space, the subject small and isolated',
    'perfectly symmetrical centred framing, balanced geometry',
    'shallow depth of field, one subject tack-sharp, the rest melting into soft bokeh',
    'soft atmospheric haze and volumetric window light',
];
const IMG_MODES = ['auto', 'people', 'abstract'];

/** Запасной промпт без Claude: тема + шаблонный сюжет + приём съёмки + стиль. */
function image_prompt(string $kind, string $title, string $lead, string $idea, string $mode = 'auto', ?bool $people = null): string
{
    [$idea, $title, $lead] = [trim($idea), trim($title), trim($lead)];
    if ($idea !== '') $topic = "Idea to show: $idea.";
    elseif ($title !== '') $topic = "A visual metaphor for an article titled «{$title}»" . ($lead !== '' ? " — $lead" : '') . '.';
    else throw new AiError('Опишите картинку или сначала заполните заголовок статьи');
    $people ??= pick_people($mode);
    $scene = $people
        ? 'Scene: ' . people_scenes()[array_rand(people_scenes())] . ', connected to the idea above. ' . people_rule()
        : 'Scene: an abstract still life of objects and materials expressing the idea. ' . no_people_rule();
    return "$topic $scene Camera: " . TECHNIQUES[array_rand(TECHNIQUES)] . '. ' . image_frame($kind) . ' ' . img_style() . ' ' . img_bans();
}

function pick_people(string $mode): bool
{
    return $mode === 'people' || ($mode !== 'abstract' && random_int(0, 1) === 1);
}

function image_frame(string $kind): string
{
    return $kind === 'cover' ? 'Wide 3:2 cover image.' : 'Wide 3:2 in-article illustration that explains the idea at a glance.';
}

// Сначала мысль, потом сцена: Claude формулирует основную мысль статьи (или берёт идею пользователя)
// и придумывает под неё конкретную сцену — картинка объясняет статью, а не просто «про маркетинг».
const SCENE_SCHEMA = [
    'type' => 'object',
    'properties' => [
        'main_idea' => ['type' => 'string', 'description' => 'основная мысль одним коротким предложением (до 20 слов), по-русски'],
        'scene' => ['type' => 'string', 'description' => 'описание сцены для генератора картинок, по-английски, 60–110 слов'],
    ],
    'required' => ['main_idea', 'scene'],
    'additionalProperties' => false,
];

/** → ['main_idea' => …, 'scene' => …]. $article: title, lead, summary, body (что есть). */
function image_scene(string $kind, array $article, string $idea, bool $people, string $technique, ?callable $post = null): array
{
    $ctx = [];
    foreach (['title' => 'Заголовок', 'lead' => 'Лид', 'summary' => 'Коротко', 'body' => 'Текст (начало)'] as $k => $label) {
        $v = trim((string) ($article[$k] ?? ''));
        if ($v !== '') $ctx[] = "$label: " . mb_substr($v, 0, $k === 'body' ? 5000 : 600);
    }
    if (!$ctx && trim($idea) === '') throw new AiError('Опишите картинку или сначала заполните заголовок статьи');
    $task = $kind === 'cover' ? 'обложку статьи блога' : 'иллюстрацию внутрь статьи';
    $prompt = implode("\n", [
        P('art_director', ['task' => $task]),
        $ctx ? "Статья:\n" . implode("\n", $ctx) : '',
        trim($idea) !== '' ? "Идея картинки от редактора (главное, опирайся на неё): " . trim($idea) : '',
        '',
        'Шаг 1. main_idea — основная мысль ' . (trim($idea) !== '' ? 'картинки (по идее редактора)' : 'статьи') . ': одно короткое предложение (до 20 слов), что читатель должен понять.',
        'Шаг 2. scene — одна конкретная сцена, которая с первого взгляда передаёт эту мысль: визуальная метафора или ситуация, '
        . 'конкретные предметы, место, свет и композиция. Без абстрактных слов вроде «успех» и «рост» — только то, что можно нарисовать.',
        P('scene_rule'),
        'Приём съёмки (встрои в сцену): ' . $technique . '.',
        $people ? 'Люди: ' . people_rule() : 'Людей нет: ' . no_people_rule(),
        P('scene_bans'),
        'scene пиши по-английски, 60–110 слов, без вступлений.',
    ]);
    $data = claude_json([
        'max_tokens' => 2000,
        'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => SCENE_SCHEMA]],
        'messages' => [['role' => 'user', 'content' => $prompt]],
    ], $post);
    $scene = trim((string) ($data['scene'] ?? ''));
    if ($scene === '') throw new AiError('Claude не придумал сцену');
    return ['main_idea' => trim((string) ($data['main_idea'] ?? '')), 'scene' => preg_replace('/#[0-9a-f]{3,8}\b/i', '', $scene)];
}

function image_error(int $status, string $msg): string
{
    $t = strtolower($msg);
    if ($status === 401 || str_contains($t, 'incorrect api key') || str_contains($t, 'invalid_api_key')) return 'OpenAI отклонил ключ — проверьте его в «Настройках»';
    if (str_contains($t, 'insufficient_quota') || str_contains($t, 'billing') || str_contains($t, 'quota')) return 'На аккаунте OpenAI закончились средства или лимит';
    if ($status === 429) return 'OpenAI перегружен запросами — повторите через минуту';
    if (str_contains($t, 'safety') || str_contains($t, 'moderation') || str_contains($t, 'content_policy') || str_contains($t, 'content policy')) {
        return 'OpenAI отклонил запрос по правилам безопасности — переформулируйте идею картинки';
    }
    return "OpenAI вернул ошибку ($status)" . ($msg !== '' ? ': ' . mb_substr($msg, 0, 200) : '');
}

function openai_image(array $payload, string $key): string
{
    $ch = curl_init('https://api.openai.com/v1/images/generations');
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 240, CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    if ($raw === false) throw new AiError('Нет связи с OpenAI: ' . $err);
    $data = json_decode((string) $raw, true);
    if ($code !== 200) throw new AiError(image_error($code, (string) ($data['error']['message'] ?? '')));
    $bin = base64_decode((string) ($data['data'][0]['b64_json'] ?? ''), true);
    if (!$bin) throw new AiError('OpenAI вернул пустой ответ');
    return $bin;
}

/** → ['bin' => байты webp, 'main_idea' => …, 'scene' => …]. Без ключа Claude — запасной шаблонный промпт. */
function generate_image(string $kind, string $title, string $lead, string $idea, string $mode, array $context = [], ?callable $post = null): array
{
    $key = trim((string) (settings()['openai_key'] ?? ''));
    if ($key === '' && !$post) throw new AiError('Нет ключа OpenAI — вставьте его в «Настройках» админки');
    @set_time_limit(600);
    $mode = in_array($mode, IMG_MODES, true) ? $mode : 'auto';
    $people = pick_people($mode);
    $technique = TECHNIQUES[array_rand(TECHNIQUES)];
    $meta = ['main_idea' => '', 'scene' => ''];
    try {
        $meta = image_scene($kind, ['title' => $title, 'lead' => $lead] + $context, $idea, $people, $technique, $post);
        $prompt = $meta['scene'] . ' ' . image_frame($kind) . ' ' . img_style() . ' ' . img_bans();
    } catch (AiError $ex) {
        if (str_contains($ex->getMessage(), 'Опишите картинку')) throw $ex;
        error_log('image scene fallback: ' . $ex->getMessage());
        $prompt = image_prompt($kind, $title, $lead, $idea, $mode, $people);
    }
    if ($post) return ['bin' => '', 'prompt' => $prompt] + $meta;  // тесты: без похода в OpenAI
    $payload = ['model' => IMAGE_MODEL, 'prompt' => $prompt, 'size' => '1536x1024', 'n' => 1,
        'output_format' => 'webp', 'output_compression' => IMAGE_QUALITY === 'high' ? 92 : 82, 'quality' => IMAGE_QUALITY];
    try {
        $bin = openai_image($payload, $key);
    } catch (AiError $first) {
        if (str_contains($first->getMessage(), 'ключ') || str_contains($first->getMessage(), 'средства')) throw $first;
        try {
            $bin = openai_image(['model' => IMAGE_FALLBACK] + $payload, $key);
        } catch (AiError $ignored) {
            throw $first;
        }
    }
    return ['bin' => $bin] + $meta;
}

// ---------------------------------------------------------------- идеи тем

// Ритм: от 1 до 14 статей в неделю. До 7 — по одной утром (10:00 Алматы) на день недели (пн=1 … вс=7),
// дни растут равномерно. Больше 7 — ко всем дням утренний слот уже есть, и к части дней добавляется ещё
// вечерний (18:00), по одному дню за уровень; на 14 вечерний слот есть у каждого дня — 2 статьи в день.
const SLOT_HOUR = 10;     // утро
const SLOT_HOUR_PM = 18;  // вечер — только когда слотов в неделе больше 7
const SLOT_WEEKDAYS = [
    1 => [2], 2 => [2, 4], 3 => [1, 3, 5], 4 => [1, 3, 5, 7],
    5 => [1, 2, 3, 4, 5], 6 => [1, 2, 3, 4, 5, 6], 7 => [1, 2, 3, 4, 5, 6, 7],
];
const SLOT_EXTRA_PM = [1, 3, 5, 2, 4, 6, 7];   // для 8..14 — вечерний слот этим дням, по одному в очереди за уровень

/** Слоты недели для ритма — список [день недели, час]; null — такого ритма нет (не 1..14). */
function slot_plan(int $per_week): ?array
{
    if ($per_week < 1 || $per_week > 14) return null;
    $slots = array_map(fn($wd) => [$wd, SLOT_HOUR], SLOT_WEEKDAYS[min($per_week, 7)]);
    for ($i = 0; $i < $per_week - 7; $i++) $slots[] = [SLOT_EXTRA_PM[$i], SLOT_HOUR_PM];
    return $slots;
}

/** Сколько статей в день — страховка от расходов при сбоях автопилота; растёт вместе с ритмом, чтобы
 *  при частом выходе (например 14 в неделю) запас на будущее набирался не неделями, а за несколько дней. */
/** Сколько новых статей автопилот может завести за сутки. Пишет он раз в неделю (по пятницам, AUTOPILOT_WRITE_DAY),
 *  поэтому одна пачка должна покрывать неделю выхода целиком: при ритме 14 в неделю и потолке 7 план бы пустел. */
function autopilot_max_per_day(int $per_week): int { return max(3, $per_week); }

/** Первый свободный слот (день недели + час) строго после $after, с учётом занятых слотов. */
function slot_after(DateTimeImmutable $after, array $slots, array $taken): ?DateTimeImmutable
{
    $day = $after->setTime(0, 0);
    for ($i = 0; $i < 400; $i++, $day = $day->modify('+1 day')) {
        $today = array_values(array_filter($slots, fn($p) => $p[0] === (int) $day->format('N')));
        usort($today, fn($a, $b) => $a[1] <=> $b[1]);
        foreach ($today as [, $hour]) {
            $candidate = $day->setTime($hour, 0);
            if ($candidate <= $after || isset($taken[$candidate->format('Y-m-d\TH:i')])) continue;
            return $candidate;
        }
    }
    return null;
}

const IDEAS_SCHEMA = [
    'type' => 'object',
    'properties' => ['ideas' => ['type' => 'array', 'items' => [
        'type' => 'object',
        'properties' => [
            'topic' => ['type' => 'string', 'description' => 'тема статьи — готовый рабочий заголовок'],
            'main_keyword' => ['type' => 'string', 'description' => 'главный запрос из списка'],
            'keywords' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '3–8 запросов из списка'],
            'intent' => ['type' => 'string', 'enum' => ['коммерческий', 'информационный']],
            'service' => ['type' => 'string', 'description' => 'slug услуги, к которой ведёт статья'],
            'why' => ['type' => 'string', 'description' => 'одно предложение: почему тема стоит статьи'],
        ],
        'required' => ['topic', 'main_keyword', 'keywords', 'intent', 'service', 'why'],
        'additionalProperties' => false,
    ]]],
    'required' => ['ideas'],
    'additionalProperties' => false,
];

/** Подсказки Google (gl=kz) и Яндекса (регион Казахстан) параллельно → [запрос => ['google'=>1,'yandex'=>1]]. */
function collect_queries(?array $seeds = null, ?array $patterns = null): array
{
    $seeds ??= P('seeds');
    $patterns ??= P('seed_patterns');
    $jobs = [];
    foreach ($seeds as $s) {
        foreach ($patterns as $p) {
            $q = rawurlencode(sprintf($p, $s));
            $jobs[] = ['google', "https://suggestqueries.google.com/complete/search?client=firefox&hl=ru&gl=kz&ie=utf-8&oe=utf-8&q=$q"];
            $jobs[] = ['yandex', "https://suggest.yandex.ru/suggest-ff.cgi?part=$q&lr=159&uil=ru"];
        }
    }
    $found = [];
    foreach (array_chunk($jobs, 12) as $chunk) {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($chunk as $i => [$engine, $url]) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (' . SITE_HOST . ' topic ideas)']);
            curl_multi_add_handle($mh, $ch);
            $handles[$i] = [$engine, $ch];
        }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) curl_multi_select($mh, 1.0);
        } while ($running && $status === CURLM_OK);
        foreach ($handles as [$engine, $ch]) {
            $body = (string) curl_multi_getcontent($ch);
            if (!mb_check_encoding($body, 'UTF-8')) $body = mb_convert_encoding($body, 'UTF-8', 'Windows-1251');
            $data = json_decode($body, true);
            foreach ((is_array($data) && is_array($data[1] ?? null)) ? $data[1] : [] as $item) {
                if (!is_string($item)) continue;
                $k = trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($item)));
                if ($k !== '') $found[$k][$engine] = 1;
            }
            curl_multi_remove_handle($mh, $ch);
        }
        curl_multi_close($mh);
    }
    return $found;
}

function ideas_prompt(array $queries, array $existing, string $focus): string
{
    ksort($queries);
    $services = implode("\n", array_map(fn($s) => "- {$s['slug']} — {$s['name']}: {$s['short']}", services()));
    $lines = [];
    foreach ($queries as $q => $src) $lines[] = $q . (count($src) > 1 ? '  [Google+Яндекс]' : '');
    $parts = [
        P('ideas_role'),
        P('catalog_label') . ":\n$services",
        "Реальные запросы из поисковых подсказок Google и Яндекса по Казахстану (пометка [Google+Яндекс] — встречается в обоих, это более надёжный спрос):\n" . implode("\n", $lines),
    ];
    if ($existing) $parts[] = "Статьи, которые уже есть в блоге (заголовок — главный запрос). Не повторяй вопросы, на которые они уже отвечают:\n" . implode("\n", array_map(fn($t) => "- $t", $existing));
    $bl = topics_load();
    $queued = array_column(array_filter($bl, fn($t) => $t['status'] === 'new'), 'topic');
    $rejected = array_column(array_filter($bl, fn($t) => $t['status'] === 'rejected'), 'topic');
    if ($queued) $parts[] = "Темы, которые уже предложены и ждут в списке (не повторяй их):\n" . implode("\n", array_map(fn($t) => "- $t", array_slice($queued, 0, 60)));
    if ($rejected) $parts[] = "Темы, которые редактор отклонил (не предлагай их и похожие на них):\n" . implode("\n", array_map(fn($t) => "- $t", array_slice($rejected, 0, 60)));
    if ($focus !== '') $parts[] = "Пожелание редактора: $focus";
    $parts[] = P('ideas_rules');
    return implode("\n\n", $parts);
}

function propose_ideas(string $focus, ?callable $post = null, ?array $queries = null): array
{
    $queries ??= collect_queries();
    if (!$queries) throw new AiError('Не удалось получить подсказки Google и Яндекса — попробуйте позже');
    $existing = array_map(fn($a) => $a['title'] . ($a['keywords'] ? ' — ' . $a['keywords'][0] : ''), load_all());
    $data = claude_json([
        'max_tokens' => 16000,
        'thinking' => ['type' => 'adaptive'],
        'output_config' => ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => IDEAS_SCHEMA]],
        'messages' => [['role' => 'user', 'content' => ideas_prompt($queries, $existing, $focus)]],
    ], $post);
    $slugs = array_column(services(), 'slug');
    $ideas = array_map(function ($i) use ($slugs) {
        if (!in_array($i['service'] ?? '', $slugs, true)) $i['service'] = '';
        return $i;
    }, $data['ideas'] ?? []);
    $result = ['ideas' => $ideas, 'queries' => count($queries), 'focus' => $focus, 'created' => now()->format('Y-m-d H:i')];
    write_json(DATA_DIR . '/ideas.json', $result);
    topics_add($ideas, P('all_label'));
    topics_dedupe($post);
    return $result;
}

// ---------------------------------------------------------------- подтянуть статьи под запросы

// Выгрузка Search Console (запросы и страницы с показами и позициями) → Claude предлагает, как подтянуть
// уже вышедшие статьи: заголовок и описание с точными словами запросов, недостающие разделы и вопросы FAQ.
// Применяет человек — по галочкам. Запросы без своей статьи уходят в «Темы статей».
const TUNE_SCHEMA = [
    'type' => 'object',
    'properties' => [
        'articles' => ['type' => 'array', 'items' => [
            'type' => 'object',
            'properties' => [
                'slug' => ['type' => 'string'],
                'why' => ['type' => 'string', 'description' => '1–2 предложения: какие запросы рядом с топом и что мешает'],
                'queries' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'запросы из выгрузки, под которые подтягиваем'],
                'seo_title' => ['type' => 'string', 'description' => 'новый <title> до 60 символов или пусто, если менять не нужно'],
                'description' => ['type' => 'string', 'description' => 'новый meta description 140–160 символов или пусто'],
                'add_keywords' => ['type' => 'array', 'items' => ['type' => 'string']],
                'sections' => ['type' => 'array', 'items' => ['type' => 'object',
                    'properties' => ['h2' => ['type' => 'string'], 'text' => ['type' => 'string', 'description' => 'markdown, 120–250 слов, без заголовка']],
                    'required' => ['h2', 'text'], 'additionalProperties' => false]],
                'faq' => ['type' => 'array', 'items' => ['type' => 'object',
                    'properties' => ['q' => ['type' => 'string'], 'a' => ['type' => 'string']],
                    'required' => ['q', 'a'], 'additionalProperties' => false]],
            ],
            'required' => ['slug', 'why', 'queries', 'seo_title', 'description', 'add_keywords', 'sections', 'faq'],
            'additionalProperties' => false,
        ]],
        'new_topics' => IDEAS_SCHEMA['properties']['ideas'],
    ],
    'required' => ['articles', 'new_topics'],
    'additionalProperties' => false,
];

function md_h2(string $md): array
{
    preg_match_all('/^##\s+(.+)$/m', $md, $m);
    return $m[1];
}

/** $queries/$pages: [[запрос|адрес, показы, позиция], …] из выгрузки Search Console. */
function tune_articles(array $queries, array $pages, ?callable $post = null, string $notes = '', bool $dedupe = true): array
{
    $site = parts()['site_url'];
    $arts = array_values(array_filter(load_all(), fn($a) => is_live($a)));
    if (!$arts) throw new AiError('На сайте ещё нет вышедших статей');
    $queries = array_slice(array_values(array_filter($queries, fn($r) => trim((string) ($r[0] ?? '')) !== '')), 0, 400);
    if (!$queries) throw new AiError('В файле не нашлось запросов — нужна выгрузка «Эффективность» из Search Console');
    $fmt = fn($r) => trim((string) $r[0]) . ' | показы ' . (int) ($r[1] ?? 0) . ' | позиция ' . round((float) ($r[2] ?? 0), 1);
    $artLines = array_map(fn($a) => "### {$a['slug']}\nАдрес: {$site}" . article_path($a) . "\nЗаголовок: {$a['title']}\nSEO title: " . ($a['seo_title'] ?: '—')
        . "\nОписание: " . ($a['description'] ?: '—') . "\nЗапросы: " . implode(', ', array_slice($a['keywords'], 0, 10))
        . "\nРазделы: " . implode(' / ', md_h2($a['body_md'])) . "\nFAQ: " . implode(' / ', array_column($a['faq'], 0)), $arts);
    $prompt = implode("\n\n", [
        P('tune_role'),
        "Статьи блога:\n" . implode("\n\n", $artLines),
        "Запросы из Google Search Console за последнее время (запрос | показы | средняя позиция):\n" . implode("\n", array_map($fmt, $queries)),
        $pages ? "Страницы (адрес | показы | позиция):\n" . implode("\n", array_map($fmt, array_slice($pages, 0, 60))) : '',
        P('tune_prices', ['prices' => implode("\n", array_map(fn($s) => "- {$s['name']}: {$s['price']}", services()))]),
        $notes,
        P('tune_rules'),
        'Стиль заголовков и описаний: без длинного тире (—), без штампов нейросети («ключевой», «эффективный», «уникальный», '
        . '«комплексный», «важно отметить»), без эмодзи. Прямо и конкретно, как написал бы человек.',
    ]);
    $data = claude_json([
        'max_tokens' => 24000,
        'thinking' => ['type' => 'adaptive'],
        'output_config' => ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => TUNE_SCHEMA]],
        'messages' => [['role' => 'user', 'content' => $prompt]],
    ], $post);
    $by = array_column($arts, null, 'slug');
    $out = [];
    foreach ($data['articles'] ?? [] as $t) {
        $a = $by[$t['slug'] ?? ''] ?? null;
        if (!$a) continue;
        $out[] = ['slug' => $a['slug'], 'title' => $a['title'], 'path' => article_path($a), 'why' => (string) $t['why'],
            'queries' => array_values(array_map('strval', $t['queries'] ?? [])),
            'old' => ['seo_title' => $a['seo_title'] ?: $a['title'], 'description' => $a['description']],
            'seo_title' => dedash(trim((string) $t['seo_title'])), 'description' => dedash(trim((string) $t['description'])),
            'add_keywords' => array_values(array_filter(array_map(fn($k) => mb_strtolower(trim((string) $k)), $t['add_keywords'] ?? []),
                fn($k) => $k !== '' && !in_array($k, array_map('mb_strtolower', $a['keywords']), true))),
            'sections' => array_values(array_filter($t['sections'] ?? [], fn($x) => trim($x['h2'] ?? '') !== '' && trim($x['text'] ?? '') !== '')),
            'faq' => array_values(array_filter($t['faq'] ?? [], fn($x) => trim($x['q'] ?? '') !== '' && trim($x['a'] ?? '') !== ''))];
    }
    $topics = $data['new_topics'] ?? [];
    $proposed = [];
    if ($topics) {
        $added = topics_add($topics, 'из Search Console');
        if ($dedupe) topics_dedupe($post);
        // после проверки на повторы часть добавленных могла уйти в «отклонённые» — предлагаем написать только то, что реально осталось новым
        $ids = array_column($added, 'id');
        $byId = $ids ? array_column(topics_load(), null, 'id') : [];
        $proposed = array_values(array_filter(array_map(fn($id) => $byId[$id] ?? null, $ids), fn($t) => $t && $t['status'] === 'new'));
    }
    $result = ['articles' => $out, 'new_topics' => $proposed, 'queries' => count($queries), 'created' => now()->format('Y-m-d H:i')];
    write_json(DATA_DIR . '/tune.json', $result);
    return $result;
}

/** Отметить в разборе, что правки статьи применены (чтобы не применить дважды из Telegram). */
function tune_mark_applied(string $slug): void
{
    $t = read_json(DATA_DIR . '/tune.json');
    if (!$t) return;
    foreach ($t['articles'] as &$x) if ($x['slug'] === $slug) $x['applied'] = true;
    write_json(DATA_DIR . '/tune.json', $t);
}

/** Применить выбранные правки к статье. Новые разделы встают перед выводом (последний ## «Вывод/Итог…»). */
function apply_tune(string $slug, array $ch): array
{
    $a = get_article($slug);
    if (!$a) throw new InvalidArgumentException('Статья не найдена');
    if (trim((string) ($ch['seo_title'] ?? '')) !== '') $a['seo_title'] = trim((string) $ch['seo_title']);
    if (trim((string) ($ch['description'] ?? '')) !== '') $a['description'] = trim((string) $ch['description']);
    $kw = str_list($ch['add_keywords'] ?? []);
    if ($kw) {
        $first = array_slice($a['keywords'], 0, 1);
        $a['keywords'] = array_values(array_unique(array_merge($first, $kw, array_slice($a['keywords'], 1))));
    }
    $add = '';
    foreach ($ch['sections'] ?? [] as $sec) {
        $h = trim((string) ($sec['h2'] ?? ''));
        $t = trim((string) ($sec['text'] ?? ''));
        if ($h !== '' && $t !== '') $add .= "## $h\n\n$t\n\n";
    }
    if ($add !== '') {
        $body = rtrim($a['body_md']);
        if (preg_match_all('/^##\s+(.+)$/m', $body, $m, PREG_OFFSET_CAPTURE) && $m[0]
            && preg_match('/^(вывод|итог|заключение|резюме)/iu', end($m[1])[0])) {
            $pos = end($m[0])[1];
            $body = substr($body, 0, $pos) . $add . substr($body, $pos);
        } else {
            $body .= "\n\n" . rtrim($add);
        }
        $a['body_md'] = $body;
    }
    foreach ($ch['faq'] ?? [] as $f) {
        $q = trim((string) ($f['q'] ?? ''));
        $ans = trim((string) ($f['a'] ?? ''));
        if ($q !== '' && $ans !== '' && !in_array($q, array_column($a['faq'], 0), true)) $a['faq'][] = [$q, $ans];
    }
    return save_article($a, $slug);
}

// ---------------------------------------------------------------- спрос по нише

// «Дать вектор»: владелец пишет нишу или идею («продвижение мебельного бизнеса»), мы смотрим, что люди
// реально ищут вокруг неё в Google и Яндексе (Казахстан), и Claude предлагает темы под этот спрос.
const TREND_PATTERNS = ['%s', 'как %s', '%s алматы', '%s астана', '%s казахстан'];

const TRENDS_SCHEMA = [
    'type' => 'object',
    'properties' => [
        'summary' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '3–5 пунктов: что именно ищут люди по этой теме'],
        'relevant' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'до 30 запросов из списка, относящихся к теме, — самые показательные'],
        'ideas' => IDEAS_SCHEMA['properties']['ideas'],
    ],
    'required' => ['summary', 'ideas'],
    'additionalProperties' => false,
];

/** Ниша → 6–10 коротких поисковых фраз, как их набирают люди. */
function niche_seeds(string $vector, ?callable $post = null): array
{
    $data = claude_json([
        'max_tokens' => 1500,
        'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => [
            'type' => 'object', 'properties' => ['seeds' => ['type' => 'array', 'items' => ['type' => 'string']]],
            'required' => ['seeds'], 'additionalProperties' => false]]],
        'messages' => [['role' => 'user', 'content' => P('seeds_prompt', ['vector' => $vector])]],
    ], $post);
    $seeds = array_values(array_unique(array_filter(array_map(fn($x) => mb_strtolower(trim((string) $x)), $data['seeds'] ?? []))));
    return array_slice($seeds ?: [mb_strtolower(trim($vector))], 0, 10);
}

/** Спрос по нише: затравки → подсказки Google/Яндекса → что ищут + темы статей (с датами по плану). */
function niche_trends(string $vector, ?callable $post = null, ?array $queries = null): array
{
    $vector = trim($vector);
    if (mb_strlen($vector) < 3) throw new AiError(P('vector_error'));
    $seeds = $queries === null ? niche_seeds($vector, $post) : [];
    $queries ??= collect_queries($seeds, TREND_PATTERNS);
    if (count($queries) < 5) throw new AiError('По этой теме почти нет поисковых подсказок — попробуйте сформулировать шире');
    $existing = array_map(fn($a) => $a['title'] . ($a['keywords'] ? ' — ' . $a['keywords'][0] : ''), load_all());
    $prompt = ideas_prompt($queries, $existing, '') . "\n\n" . P('trends_direction', ['vector' => $vector]) . P('trends_tail');
    $data = claude_json([
        'max_tokens' => 16000,
        'thinking' => ['type' => 'adaptive'],
        'output_config' => ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => TRENDS_SCHEMA]],
        'messages' => [['role' => 'user', 'content' => $prompt]],
    ], $post);
    $slugs = array_column(services(), 'slug');
    $ideas = array_map(function ($i) use ($slugs) {
        if (!in_array($i['service'] ?? '', $slugs, true)) $i['service'] = '';
        return $i;
    }, $data['ideas'] ?? []);
    // показательные запросы по теме (Claude отсеял мусор вроде игр); только из реально найденных,
    // сначала те, что есть и в Google, и в Яндексе
    $pick = array_values(array_filter(array_map(fn($q) => mb_strtolower(trim((string) $q)), $data['relevant'] ?? []), fn($q) => isset($queries[$q])));
    if (!$pick) $pick = array_keys($queries);
    usort($pick, fn($a, $b) => (count($queries[$b]) <=> count($queries[$a])) ?: strcmp($a, $b));
    $top = array_map(fn($q) => ['q' => $q, 'both' => count($queries[$q]) > 1], array_slice(array_unique($pick), 0, 30));
    $result = ['vector' => $vector, 'seeds' => $seeds, 'summary' => array_values(array_map('strval', $data['summary'] ?? [])),
        'top_queries' => $top, 'ideas' => $ideas, 'queries' => count($queries), 'created' => now()->format('Y-m-d H:i')];
    write_json(DATA_DIR . '/trends.json', $result);
    topics_add($ideas, "по нише «{$vector}»");
    topics_dedupe($post);
    return $result;
}

// ---------------------------------------------------------------- список тем

// Все темы, что когда-либо предлагал ИИ, копятся в одном списке (DATA_DIR/topics.json): их можно
// написать или отклонить. Отклонённые ИИ больше не предлагает; написанные отмечаются сами — по ключу статьи.
function topics_file(): string { return DATA_DIR . '/topics.json'; }

function topics_load(): array
{
    $list = read_json(topics_file());
    if ($list === null) {  // первый запуск: переносим последние подборки
        $list = [];
        foreach ([['trends.json', 'по нише'], ['ideas.json', 'по всем услугам']] as [$f, $src]) {
            $r = read_json(DATA_DIR . "/$f");
            if ($r) $list = topics_merge($list, $r['ideas'] ?? [], $f === 'trends.json' ? "по нише «" . ($r['vector'] ?? '') . "»" : $src, $r['created'] ?? '');
        }
        if ($list) write_json(topics_file(), $list);
    }
    return $list;
}

function topic_key(array $i): string
{
    return mb_strtolower(trim((string) ($i['main_keyword'] ?? ''))) . '|' . mb_strtolower(trim((string) ($i['topic'] ?? '')));
}

/** Новые темы — в начало списка; повторы (тот же ключ и заголовок или тот же главный запрос) пропускаются.
 *  $added — сюда (если передали) кладём только реально добавленные темы, с их id — пригодится вызывающему. */
function topics_merge(array $list, array $ideas, string $source, string $created = '', ?array &$added = null): array
{
    $seen = [];
    foreach ($list as $t) { $seen[topic_key($t)] = 1; $seen['k|' . mb_strtolower(trim($t['main_keyword']))] = 1; }
    $new = [];
    foreach ($ideas as $i) {
        if (trim((string) ($i['topic'] ?? '')) === '') continue;
        $k = topic_key($i);
        $mk = 'k|' . mb_strtolower(trim((string) ($i['main_keyword'] ?? '')));
        if (isset($seen[$k]) || ($mk !== 'k|' && isset($seen[$mk]))) continue;
        $seen[$k] = $seen[$mk] = 1;
        $new[] = ['id' => substr(md5($k), 0, 12), 'topic' => (string) $i['topic'], 'main_keyword' => (string) ($i['main_keyword'] ?? ''),
            'keywords' => array_values(array_map('strval', $i['keywords'] ?? [])), 'intent' => (string) ($i['intent'] ?? ''),
            'service' => (string) ($i['service'] ?? ''), 'why' => (string) ($i['why'] ?? ''), 'source' => $source,
            'created' => $created ?: now()->format('Y-m-d H:i'), 'status' => 'new'];
    }
    $added = $new;
    return array_merge($new, $list);
}

/** → реально добавленные темы (без повторов), с их id. */
function topics_add(array $ideas, string $source): array
{
    $added = [];
    with_topics_lock(function () use ($ideas, $source, &$added) {
        write_json(topics_file(), topics_merge(topics_load(), $ideas, $source, '', $added));
    });
    return $added;
}

function topics_set_status(string $id, string $status): bool
{
    if (!in_array($status, ['new', 'rejected'], true)) return false;
    return with_topics_lock(function () use ($id, $status) {
        $list = topics_load();
        $found = false;
        foreach ($list as &$t) {
            if ($t['id'] !== $id) continue;
            $t['status'] = $status;
            unset($t['reason']);
            if ($status === 'new') $t['kept'] = true;  // вернули руками — автопроверка дублей её больше не трогает
            $found = true;
        }
        unset($t);
        if ($found) write_json(topics_file(), $list);
        return $found;
    });
}

function with_topics_lock(callable $fn)
{
    if (!is_dir(DATA_DIR)) mkdir(DATA_DIR, 0750, true);
    $f = fopen(DATA_DIR . '/.topics.lock', 'c');
    flock($f, LOCK_EX);
    try { return $fn(); } finally { flock($f, LOCK_UN); fclose($f); }
}

/**
 * Дубли по смыслу: Claude сверяет новые темы списка со статьями блога и между собой (старшие темы
 * в приоритете) и отклоняет повторы одного и того же вопроса читателя — с пометкой, на что похожа.
 * Ошибка Claude не мешает подбору тем: тогда просто ничего не отклоняем.
 */
function topics_dedupe(?callable $post = null): int
{
    $list = topics_load();
    $cands = array_values(array_filter(array_reverse($list), fn($t) => $t['status'] === 'new'));  // старые первыми
    $keep = array_column(array_filter($cands, fn($t) => !empty($t['kept'])), 'id');
    if (count($cands) < 2 && !load_all()) return 0;
    $arts = array_map(fn($a) => '- ' . $a['title'] . ($a['keywords'] ? ' — ' . $a['keywords'][0] : ''), load_all());
    $lines = array_map(fn($i, $t) => ($i + 1) . '. ' . $t['topic'] . ' — ' . $t['main_keyword'], array_keys($cands), $cands);
    try {
        $data = claude_json([
            'max_tokens' => 4000,
            'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => [
                'type' => 'object',
                'properties' => ['duplicates' => ['type' => 'array', 'items' => ['type' => 'object',
                    'properties' => ['n' => ['type' => 'integer'], 'of' => ['type' => 'string', 'description' => 'заголовок статьи или темы, которую повторяет']],
                    'required' => ['n', 'of'], 'additionalProperties' => false]]],
                'required' => ['duplicates'], 'additionalProperties' => false]]],
            'messages' => [['role' => 'user', 'content' =>
                "Ты редактор блога. Найди темы-дубли.\n\nСтатьи блога (заголовок — главный запрос):\n" . ($arts ? implode("\n", $arts) : '— нет') .
                "\n\nТемы-кандидаты (номер. тема — главный запрос):\n" . implode("\n", $lines) .
                "\n\nКандидат — дубль, если отвечает на тот же вопрос читателя, что статья блога или кандидат с МЕНЬШИМ номером, "
                . "даже другими словами и с другим городом. " . P('dup_rule') . "В of — заголовок того, что он повторяет. Если дублей нет — пустой список."]],
        ], $post);
    } catch (AiError $ex) {
        error_log('topics dedupe: ' . $ex->getMessage());
        return 0;
    }
    $dup = [];
    foreach ($data['duplicates'] ?? [] as $d) {
        $i = (int) ($d['n'] ?? 0) - 1;
        if (isset($cands[$i]) && !in_array($cands[$i]['id'], $keep, true)) $dup[$cands[$i]['id']] = mb_substr(trim((string) ($d['of'] ?? '')), 0, 200);
    }
    if (!$dup) return 0;
    with_topics_lock(function () use ($dup) {
        $all = topics_load();
        foreach ($all as &$t) {
            if (isset($dup[$t['id']]) && $t['status'] === 'new') { $t['status'] = 'rejected'; $t['reason'] = 'похожа на «' . $dup[$t['id']] . '»'; }
        }
        unset($t);
        write_json(topics_file(), $all);
    });
    return count($dup);
}

/**
 * Страховка перед публикацией: уже написанная статья отвечает на тот же вопрос, что опубликованная?
 * Тот же приём, что в topics_dedupe(), но для одной готовой статьи — и, в отличие от topics_dedupe()
 * (который чистит только список «Темы статей»), стоит в queue_finish(), через который проходит
 * публикация ЛЮБОГО источника темы: «Своя тема», «Из поста/ссылки», «Придумай сам» и темы, уже прошедшие
 * topics_dedupe(). Так пара дублей не проскочит только из-за того, что формулировки отличались
 * («таргет» vs «таргетированная реклама») и exact-match проверка topic_key() их не считала за одно и то же.
 * Ошибка ИИ не блокирует публикацию — тогда просто не проверяем. → заголовок дубля или null.
 * $post — как везде, подмена в тестах; без неё и в офлайн-тестах (ALFIMOV_OFFLINE) в сеть не ходим —
 * иначе queue_tick() в test_queue.php на каждой законченной статье реально стучался бы в Anthropic API.
 */
function article_duplicate_check(string $title, string $main_keyword, ?callable $post = null): ?string
{
    $title = trim($title);
    if ($title === '') return null;
    if ($post === null && getenv('ALFIMOV_OFFLINE')) return null;
    $arts = array_map(fn($a) => '- ' . $a['title'] . ($a['keywords'] ? ' — ' . $a['keywords'][0] : ''), load_all());
    if (!$arts) return null;
    try {
        $data = claude_json([
            'max_tokens' => 500,
            'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => [
                'type' => 'object',
                'properties' => ['duplicate_of' => ['type' => ['string', 'null'], 'description' => 'точный заголовок статьи блога, которую повторяет новая, или null']],
                'required' => ['duplicate_of'], 'additionalProperties' => false]]],
            'messages' => [['role' => 'user', 'content' =>
                "Ты редактор блога. Новая статья отвечает на тот же вопрос читателя, что уже опубликованная в блоге?\n\n"
                . "Новая статья: «{$title}»" . ($main_keyword !== '' ? " — главный запрос «{$main_keyword}»" : '') . "\n\n"
                . "Уже опубликованные статьи блога (заголовок — главный запрос):\n" . implode("\n", $arts)
                . "\n\nСчитай дублем, если отвечает на тот же вопрос, даже другими словами и с другим городом. " . P('dup_rule')
                . "Если дубль — верни точный заголовок той статьи из списка выше. Если нет — null."]],
        ], $post);
    } catch (AiError $ex) {
        error_log('article dup check: ' . $ex->getMessage());
        return null;
    }
    $of = trim((string) ($data['duplicate_of'] ?? ''));
    return $of !== '' ? mb_substr($of, 0, 200) : null;
}

/** Список тем для экрана: написанные помечены, новым — рекомендуемые даты по ритму. */
function topics_view(int $per_week = 2): array
{
    $plan = ideas_with_plan(['ideas' => topics_load()], $per_week);
    return ['topics' => $plan['ideas'], 'per_week' => $plan['per_week']];
}

/** Ближайший свободный слот по ритму: день и час (может быть сегодня, если его слот ещё не прошёл). */
function next_free_slot(int $per_week = 2, string $exclude_slug = '', ?DateTimeImmutable $now = null): string
{
    $per_week = slot_plan($per_week) !== null ? $per_week : 2;
    $now ??= now();
    $taken = [];
    foreach (load_all() as $a) {
        if ($a['slug'] === $exclude_slug || $a['status'] !== 'scheduled') continue;
        if ($dt = parse_dt($a['publish_at'])) $taken[$dt->format('Y-m-d\TH:i')] = true;
    }
    return slot_after($now, slot_plan($per_week), $taken)->format('Y-m-d\TH:i');
}

/** Идеи + used (по теме уже есть статья) + suggested_date — следующие свободные слоты ритма, начиная со
 *  следующего дня после $start (сегодняшний слот, даже свободный, в план новых тем не предлагаем). */
function ideas_with_plan(?array $result, int $per_week = 2, ?DateTimeImmutable $start = null): array
{
    if (!$result) return ['ideas' => [], 'per_week' => $per_week];
    $per_week = slot_plan($per_week) !== null ? $per_week : 2;
    $slots = slot_plan($per_week);
    $articles = load_all();
    $known = [];
    $known_keys = [];
    $taken = [];
    foreach ($articles as $a) {
        foreach ($a['keywords'] as $k) $known[mb_strtolower(trim($k))] = true;
        if (($a['topic_key'] ?? '') !== '') $known_keys[$a['topic_key']] = true;
        if ($dt = parse_dt($a['publish_at'])) $taken[$dt->format('Y-m-d\TH:i')] = true;
    }
    $cursor = ($start ?? now())->setTime(23, 59, 59);
    $ideas = [];
    foreach ($result['ideas'] ?? [] as $idea) {
        // ключевые слова не всегда дословно повторяются в готовой статье (ниже) — но topic_key статьи,
        // сохранённый при публикации (queue_finish), сравнивается с темой идеи точно и не «истекает»,
        // в отличие от защиты в queue_pick_topic(), которая помнит только последние QUEUE_KEEP записей
        $idea['used'] = isset($known[mb_strtolower(trim((string) ($idea['main_keyword'] ?? '')))]) || isset($known_keys[topic_key($idea)]);
        $idea['suggested_date'] = '';
        if (!$idea['used'] && ($idea['status'] ?? 'new') === 'new' && ($next = slot_after($cursor, $slots, $taken))) {
            $taken[$next->format('Y-m-d\TH:i')] = true;
            $idea['suggested_date'] = $next->format('Y-m-d\TH:i');
            $cursor = $next;
        }
        $ideas[] = $idea;
    }
    return array_merge($result, ['ideas' => $ideas, 'per_week' => $per_week]);
}
