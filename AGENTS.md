# metalbaza-site — заметки для ИИ-агента

Сайт = свои страницы и тексты + общий движок (`engine/`, git submodule → `~/Desktop/sites/site-engine`).
Своего пульта/hub тут нет — он только в alfimov-site, metalbaza.kz просто показан в нём как одна из карточек.

## ⚠️ Где чьё

| Что | Где править |
|---|---|
| Главная, категории, товары, города, SEO-разметка этих страниц (canonical/OG/JSON-LD/sitemap/robots — уже всё есть) | `build.py` (этот репо) |
| Домен/бренд/контакты/ниша для движка | `src/siteconf.py` → `site_consts` в `build.py` |
| Каталог: категории/товары/города | `src/catalog.py` |
| Структура сайта для SEO | `docs/STRUCTURE.md` |
| Тексты ниши для ИИ-автора (кто пишет, стиль обложек, затравки) | `site/prompts.php` (этот репо) |
| Блог, админка, ИИ-автор статей, очередь/автопилот, SEO-автопилот, CRM | **`~/Desktop/sites/site-engine`** —
  правь там, не здесь. `engine/` тут — только синхронизированная копия (submodule). См. его
  [AGENTS.md](https://github.com/etozhefandy/site-engine/blob/main/AGENTS.md) |

Если задача про блог/админку/ИИ/SEO-автопилот — иди в `~/Desktop/sites/site-engine`, делай там, потом синкай сюда
(ниже). Не правь `engine/static/...` прямо в этом репо напрямую — убьётся при следующем синке.

## 🎨 Дизайн — скилл Impeccable (используй обязательно)

Любая работа с видом сайта — редизайн, новая страница, лендинг заказчика, «сделай красивее», правка вёрстки —
делается через скилл **Impeccable** ([github.com/pbakaus/impeccable](https://github.com/pbakaus/impeccable)):
`/impeccable <команда> [что]`. Не рисуй дизайн «на глаз» без него.

- `init` — один раз: интервью о бизнесе → `PRODUCT.md` в корне репо. Без него редизайн не начинать.
- `critique` / `audit` — разбор готовой страницы (впечатление, удобство; доступность, телефон, скорость).
- `shape` — продумать страницу до кода; `polish` — финальная шлифовка; `bolder` / `quieter` / `distill` — смелее / спокойнее / проще.
- После правок: `~/.claude/skills/impeccable/scripts/impeccable detect --json --changed` — автопроверка на типичные ошибки ИИ-дизайна.
- Проверяй результат глазами (скриншот) на телефоне и компьютере, а не только по коду.

Где стоит: личный скилл в `~/.claude/skills/impeccable` (+ агенты `~/.claude/agents/impeccable-*`), без хуков плагина —
они гоняли бы проверку после каждой правки во всех проектах. На новом компьютере: склонировать репо и скопировать
`plugin/skills/impeccable` → `~/.claude/skills/`, `plugin/agents/*` → `~/.claude/agents/`.

**Анимации и мелкие детали — скиллы Эмиля Ковальского** ([github.com/emilkowalski/skills](https://github.com/emilkowalski/skills)),
стоят там же в `~/.claude/skills/`. Подключать после Impeccable, на этапе шлифовки:
- `emil-design-eng` — шлифовка кнопок, наведений, всплывашек и прочих мелочей;
- `animate` / `choreograph` — сделать анимацию (одну / группу элементов по очереди);
- `review-animations`, `improve-animations`, `find-animation-opportunities`, `remove-animations`, `animation-performance` — проверить, улучшить, найти, убрать лишние, убрать подтормаживание;
- `mobile-native` — чтобы на телефоне сайт ощущался «родным» (залипшие наведения, 100vh, зум полей);
- `break-ui` — прогнать страницу на худших данных (длинные имена, пустые поля).
Ставили без React/Swift/Expo-скиллов из репо — сайты на чистом HTML/CSS.

**Справочник стилей, цветов и шрифтов — UI UX Pro Max** ([github.com/nextlevelbuilder/ui-ux-pro-max-skill](https://github.com/nextlevelbuilder/ui-ux-pro-max-skill)),
`~/.claude/skills/ui-ux-pro-max`. Работает офлайн: 80 стилей, 194 палитры под виды бизнеса, 74 пары шрифтов, 141 правило удобства.
Не решает за Impeccable, а даёт варианты на выбор, когда Impeccable выбирает «мир» сайта:
`python3 ~/.claude/skills/ui-ux-pro-max/scripts/search.py "<запрос>" --domain product|style|color|typography|ux`.
Taste Skill сознательно НЕ ставили — спорит с Impeccable; брать только для сайта с нуля.


## Деплой (после правки своего или синка движка)

```
git -C engine fetch origin main -q && git -C engine checkout -B main origin/main -q   # если обновлял движок
python3 build.py
for f in engine/tests/php/test_*.php tests/php/test_*.php; do php "$f" . ; done        # все зелёные — обязательно
git add -A && git commit -m "…" && git push
./deploy-git.sh
```

**Грабли**: `git checkout main` в `engine/` тихо не обновляет его на стухшей локальной ветке — всегда
`fetch` + `checkout -B main origin/main` (см. выше). Тесты гоняй против собранного `dist/` (`python3 build.py`
первым делом), не против исходников движка.

## Прочее

- `SETUP-CODE.txt` — одноразовый код первой настройки админки, живёт только на этом компьютере, в git не
  попадает (есть в `.gitignore`).
- Репозиторий публичный — никаких токенов/ключей/диагностических эндпоинтов в коде.

Подробности и таблица файлов сайта — [README.md](README.md).
