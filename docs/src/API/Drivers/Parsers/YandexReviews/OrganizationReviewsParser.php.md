<!-- DOCGEN:START -->
# OrganizationReviewsParser.php
<!-- DOCGEN:END -->

`final class OrganizationReviewsParser extends DefaultParser` (`namespace ST_system\API\Drivers\Parsers\YandexReviews`) - парсер отзывов об организации на **Яндекс Картах** (`https://yandex.ru/maps/org/{organization_id}/reviews/?page={page}`). Наследует конвейер `DefaultParser`, задаёт шаблон URL, схему и сборку результата.

## Вход

`fetch()` принимает один ассоциативный массив (список и пакетные значения параметров не поддерживаются):

| Ключ | Обязателен | Описание |
|------|------------|----------|
| `organization_id` | да | Числовой id организации (`102574933749`) |
| `slug` | нет | Транслит-имя организации (`topgan`). В URL не участвует: Яндекс отдаёт страницу по одному id. `organization.slug` результата берётся из `state-view` |
| `page` | нет | Номер страницы (по 50 отзывов). Без него собираются все страницы, но не больше `max_pages` |
| `ranking` | нет | `by_relevance_org` (по умолчанию), `by_time`, `by_rating_asc`, `by_rating_desc` |

Параметры страницы `ll` и `z` (центр и масштаб карты, их добавляет редирект Яндекса) на данные не влияют и не нужны. Некорректный вход даёт `\InvalidArgumentException`.

## Откуда берутся данные

Яндекс отдаёт сайту отзывы через `GET /maps/api/business/fetchReviews`. Парсер идёт по цепочке источников и пишет выбранный в `source`:

1. **`api`** - HTML первой страницы даёт токены (`csrfToken`, `sessionId`, `reqId` из `state-view`) и cookie `i` (из заголовков ответа, событие `after_response`). С ними запрашиваются остальные страницы и любая сортировка, кроме `by_relevance_org`. Запрос подписывается параметром `s`: DJB2-xor (`h = 5381; h = (h * 33) ^ код_символа`) от строки запроса без `s`, параметры по алфавиту. Токен привязан к cookie `i`: без неё API отвечает только новым `csrfToken`. Неудачный запрос повторяется один раз.
2. **`state`** - если API недоступен (параметр `api` = `false`, нет токена или cookie, ответ без данных), страницы докачиваются через `?page=N`; отзывы берутся из JSON `state-view`. Сортировка серверу в URL не передаётся, поэтому для `by_time`, `by_rating_asc` и `by_rating_desc` порядок выставляется локально.
3. **`dom`** - если `state-view` отсутствует или не разобрался, отзывы читаются из microdata (`itemprop="review"`). В DOM нет `id` отзыва, ответа организации, реакций и фото: эти поля пустые.

## Результат

```php
[
    'organization' => ['id', 'slug', 'title', 'address', 'rating', 'rating_count', 'reviews_count'],
    'aspects'      => [['text', 'count', 'positive', 'neutral', 'negative'], ...],
    'tags'         => [...],
    'ranking'      => 'by_relevance_org',
    'pages'        => ['total' => 9, 'loaded' => [1, 2]],   // total - сколько страниц у Яндекса, loaded - загруженные (max_pages)
    'source'       => 'api',   // api | state | dom
    'reviews'      => [[
        'id', 'rating', 'date' /* ISO 8601, UTC */, 'text',
        'author'   => ['name', 'id', 'avatar', 'level'],
        'reply'    => ['text', 'date'],      // либо null
        'likes', 'dislikes', 'pinned',
        'photos'   => [['id', 'url']],
    ], ...],
    'relevant'     => [...],   // отзывы HTML-страницы `page` в порядке by_relevance_org (до 50), при любой сортировке
]
```

`date` - время последнего изменения отзыва (`updatedTime`). `author.avatar` - `null`, если аватара нет. Доля положительных отзывов аспекта, как её показывает Яндекс ("Персонал · 95%"), - `positive / (positive + negative)`.

## Только новое: stopWhen

`stopWhen(?callable $fn): self` - условие остановки: `$fn(array $pageReviews, int $page): bool` вызывается после каждой загруженной страницы по порядку, `true` - следующие страницы не загружаются (`pages.loaded` покажет, какие загружены). Действует на последующие `fetch()`, `null` снимает.

Остановка работает в порядке by_relevance_org (страницы HTML и API) и для других сортировок через JSON API. Запасные страницы `?page=N` всегда в порядке by_relevance_org, поэтому при другой сортировке без API условие не вызывается: загружаются все страницы (до `max_pages`) и сортируются локально.

Дозагрузка новых отзывов - сортировка `by_time` и остановка на первом уже известном отзыве с той же датой (`date` - время последнего изменения, правленый отзыв поднимается наверх). Обычно это два запроса: HTML первой страницы (сводка, аспекты, `relevant`) и одна страница API:

```php
$known = ['bTz2Ora-OrdmLMdIYy7ZuQJ7fI1OQ0' => '2026-08-07T12:26:29.639Z']; // id => date из своей базы

$fresh = OrganizationReviewsParser::create()
    ->stopWhen(function (array $reviews) use ($known) {
        foreach ($reviews as $r)
            if (isset($known[$r['id']]) && $known[$r['id']] === $r['date']) return true;
        return false;
    })
    ->fetch(['organization_id' => '190490996536', 'ranking' => 'by_time']);
```

## Ошибки

Парсер не возвращает пустой результат вместо ошибки - он бросает `\RuntimeException`:

- **капча** - редирект на `/showcaptcha` или форма SmartCaptcha в ответе (Яндекс отдаёт её со статусом 200): "Яндекс показал капчу...";
- **HTTP 429** - "Яндекс ограничил частоту запросов (HTTP 429)"; любой другой статус >= 400 - "ответил HTTP N";
- **страница без данных** - ни `state-view`, ни microdata отзывов: "нет данных отзывов";
- **сеть или таймаут** при докачке страницы через `?page=N`.

Ошибка JSON API ошибкой не считается: парсер переходит на страницы `?page=N`. Организация без отзывов - не ошибка (`reviews` пустой, `source` = `state`).

## Конфиг

| Ключ | По умолчанию | Описание |
|------|--------------|----------|
| `delay` | `3000` | Пауза между запросами, мс |
| `api` | `true` | `false` отключает JSON API: данные берутся только из HTML страниц |
| `max_pages` | `0` | Сколько страниц собирать без `page`; `0` - все |
| `timeout` | `15.0` | Таймаут запроса, с |
| `connect_timeout` | `5.0` | Таймаут соединения, с |
| `http_cache` | `false` | Кэш HTTP `DefaultParser` выключен: токены и cookie первой страницы должны быть свежими |
| `base_url` | `https://yandex.ru` | Адрес Яндекса (подмена в тестах) |

Остальные ключи - как у `DefaultParser`. Конфиг задаётся до первого использования класса: `OrganizationReviewsParser::setConfig(['api' => false])`.

## Пример

```php
use ST_system\API\Drivers\Parsers\YandexReviews\OrganizationReviewsParser;

$parser = OrganizationReviewsParser::create();

$all    = $parser->fetch(['organization_id' => '102574933749']);
$newest = $parser->fetch(['organization_id' => '102574933749', 'ranking' => 'by_time']);
$page2  = $parser->fetch(['organization_id' => '102574933749', 'page' => 2]);

// $all['organization']['reviews_count'], $all['reviews'][0]['reply']['text']
```
