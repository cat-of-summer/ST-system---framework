<!-- DOCGEN:START -->
# Route.php
<!-- DOCGEN:END -->

`namespace ST_system\HTTP`

## Назначение

`Route` — регистрация HTTP-маршрутов приложения (URI-паттерны с плейсхолдерами вида `/users/{id}`, HTTP-методы, контроллеры, middleware-стек, класс `Request`) и диспетчеризация текущего запроса на маршрут с подходящими путём и методом (`handleRequest()`). Класс `final`, использует статическое состояние (`self::$routes`, `self::$stack`, `self::$API_POINT`), общее для всего приложения.

Регистрация маршрутов построена на стеке "билдеров" (`self::$stack` — массив внутренних инстансов `Route`), который позволяет вложенно группировать маршруты по префиксу, middleware и классу запроса. Диспетчеризация (`handleRequest()`) использует `HTTP\Request` (для получения URI и создания объекта запроса), `HTTP\Response` (для отправки ошибок и оборачивания результата контроллера) и `Access::throw()` (для 404, если путь не совпал ни с одним маршрутом; при совпавшем пути и чужом методе — 405).

## Магический API регистрации маршрутов

Конструктор приватный — маршруты регистрируются только через статические/цепочечные вызовы:

- **`public static function __callStatic($name, $arguments): void`** — реализует методы-глаголы HTTP:
  - `Route::get($uri, $controller, array $params = [])`, а также `post`, `put`, `patch`, `delete`, `options` — регистрируют маршрут на один HTTP-метод (`GET`, `POST`, ...).
  - `Route::any($uri, $controller, array $params = [])` — регистрирует маршрут сразу на `GET, POST, PUT, PATCH, DELETE, OPTIONS`.
  - `Route::match(array $methods, $uri, $controller, array $params = [])` — регистрирует маршрут на явно перечисленный список методов.
  - Любое другое имя метода бросает `\Error("Call to undefined method ST_system\HTTP\Route::{$name}()")`.
  - Внутри все ветки сводятся к вызову приватного `add_route($methods, $uri, $controller, $params)`, который ничего не возвращает (`void`) — то есть **эти вызовы не поддерживают дальнейшую цепочку** (`Route::get(...)->middleware(...)` невозможен; middleware/request настраиваются заранее, на уровне группы).
- **`public function __call($name, $arguments)`** — форвардит на `self::__callStatic($name, $arguments)`, то есть те же `get`/`post`/... можно вызывать и на инстансе, полученном из `prefix()`/`middleware()`/`request()` (`Route::prefix('users')->get(...)`).

`add_route(array $methods, string $uri, $controller, array $PARAMS = []): void` (приватный) — берёт текущий билдер (`self::current()`), склеивает `$base->prefix` с `$uri` в полный путь. Опция `$PARAMS['strict_mode']` (по умолчанию `true`) переключает нормализацию пути:
- `strict_mode = true` — путь оборачивается слэшами с обеих сторон (`/prefix/uri/`);
- `strict_mode = false` — без обрамляющих слэшей (`prefix/uri`).

Перед добавлением проверяет дубликаты: если для того же итогового пути уже зарегистрирован маршрут с пересекающимся набором методов — бросает `\RuntimeException("Duplicate route: {$full}")`. Сохраняет маршрут как объект со свойствами `pattern`, `methods`, `controller`, `middlewares` (из текущего билдера), `request` (класс запроса из текущего билдера) и `strict_mode`.

## Построение групп: `point()`, `prefix()`, `group()`, `middleware()`, `request()`

- **`public static function point(string $point): self`** — задаёт корневую точку API (`self::$API_POINT`, нормализуется в `/point/`), **полностью сбрасывает** стек билдеров (`self::$stack = [$new]`) и возвращает новый корневой билдер. Обычно вызывается один раз в начале файла маршрутов.
- **`private static function current(): self`** — вершина стека билдеров; если стек пуст — создаёт и кладёт в него билдер по умолчанию (использует `self::$API_POINT`, если он уже установлен, иначе бросает `\RuntimeException("Configuration error: API_POINT is not set")`).
- **`public static function prefix(string $uri): self`** — берёт текущий билдер (`current()`) как родителя, создаёт новый билдер с путём `/{parent->prefix}/{uri}/` и **тем же** списком middleware, что и у родителя, кладёт его на вершину стека (`self::$stack[] = $new`) и возвращает.
- **`public function group(callable $c): void`** — вызывает переданный колбэк `$c()` (внутри него обычно регистрируются маршруты или вложенные `prefix()`/`middleware()`), затем снимает верхний билдер со стека (`array_pop`), возвращая контекст к родительскому уровню.
- **`public static function middleware($mids): self`** — добавляет один middleware или массив middleware к **текущему** билдеру (`current()->middlewares`), не создавая новый уровень стека. `$mids` может быть строкой (имя класса), callable или массивом того и другого.
- **`public static function request(string $classname): self`** — устанавливает класс `Request` (или его наследника), который будет создан для всех маршрутов, зарегистрированных в текущем билдере, пока он на вершине стека.

Важно: `middleware()` и `request()` модифицируют **текущий** билдер на месте и действуют на все маршруты, добавленные после них и до `group()`/выхода из этого уровня — а не только на следующий отдельный маршрут.

- **`public static function routes(): array`** — возвращает все зарегистрированные маршруты (массив объектов `pattern/methods/controller/middlewares/request/strict_mode`).

## `handleRequest(?callable $process = null): void` — диспетчеризация запроса

Главная точка входа, вызывается один раз за запрос (обычно в конце файла маршрутов, после того как все `Route::get/post/...` уже описаны).

1. Открывает буфер вывода (`ob_start()`), при наличии вызывает `$process()` (например, для отложенной регистрации маршрутов внутри колбэка) и в `finally` схлопывает все вложенные уровни буфера до одного (`while (ob_get_level() > 1) ob_end_clean()`), сохраняя внешний буфер для последующих `ob_clean()`.
2. Ищет первый подходящий маршрут среди `self::routes()`: для каждого строит регулярное выражение из `pattern`. Плейсхолдеры вынимаются одним проходом (`preg_replace_callback` по грамматике `#(/)?\{(\.\.\.)?(\w+)(\?)?(?::([^{}]+))?\}#`) и заменяются на preg_quote-безопасные плейсхолдеры-«слоты»; затем в `strict_mode = true` весь остаток (литеральные части пути) экранируется `preg_quote()`, а слоты возвращаются на место уже готовыми именованными группами. Такой порядок позволяет одному коду обслуживать оба режима **и** сохранять произвольные inline-regexp нетронутыми. Виды плейсхолдеров:
   - `{name}` → `(?P<name>[^/]+)` — один сегмент пути (без слешей, как раньше);
   - `{...name}` → `(?P<name>.+)` — **catch-all**, захватывает остаток пути включая слеши;
   - `{name:regex}` → `(?P<name>regex)` — произвольное inline-ограничение (аналог `->where()` в Laravel); приоритетнее двух предыдущих форм;
   - `{name?}` → `(?:/(?P<name>[^/]+))?` — **опциональный** сегмент; сочетается с catch-all и inline-regex (`{...name?}`, `{name?:regex}`, `{...name?:regex}` — знак `?` в грамматике всегда идёт сразу после имени, перед `:regex`).
   Ведущий слеш перед плейсхолдером ловится отдельной группой (`(/)?`); для опциональных плейсхолдеров он уезжает **внутрь** необязательной группы вместе с именованной — иначе при отсутствующем сегменте в regex остался бы «зависший» обязательный `/` перед пустым местом. Для обязательных плейсхолдеров это ничего не меняет, слеш просто приклеивается перед именованной группой, как и раньше. Если сегмент не участвовал в матче, его имя не попадает в `$matches` вовсе (обычное поведение PCRE для непройденной опциональной группы), поэтому `array_intersect_key()` не добавит его в `query_params` — контроллер должен ожидать отсутствие ключа, а не пустую строку.
   Итоговый regex `#^.../?$#` сверяется с `Request::uri()`, после чего сверяется метод (`Request::method()`, с учётом подмены через поле `_method`, если она не выключена `Request::allowMethodOverride(false)`). Подбор вынесен в приватный `match(string $uri, string $method): array`, который возвращает `[маршрут|null, query_params, допустимые методы]`. Первый маршрут, у которого совпали и шаблон, и метод, побеждает. Если шаблон совпал, а метод нет, методы этого маршрута копятся в список допустимых и поиск продолжается: одному пути можно назначить несколько маршрутов (`Route::get('blocks/{id}', …)` и `Route::delete('blocks/{id}', …)`). `HEAD` обслуживается GET-маршрутом. Inline-regexp корректно работает в обоих режимах; `strict_mode` (по умолчанию `true`) влияет только на экранирование **литеральных** частей пути.
3. Если путь совпал, но ни у одного маршрута нет такого метода — `405` с заголовком `Allow` (список методов, включая `HEAD` при наличии `GET`) и пустым телом. Если не совпал ни один шаблон — `Access::throw(404)`.
4. Определяет класс запроса через рефлексию первого параметра контроллера (`ReflectionMethod`/`ReflectionFunction`): если у контроллера объявлен один типизированный параметр с именованным классовым типом, являющимся наследником `Request`, — используется именно он; при любой неудаче (нет параметров, union/intersection-тип, встроенный тип, класс не наследник `Request`) — тихо откатывается на класс, заданный `Route::request()` для маршрута, либо на базовый `Request::class`.
5. Создаёт объект запроса: `$request = $request_class::fetch($query_params)`.
6. Прогоняет middleware маршрута по порядку: каждый элемент — либо вызываемое значение/строка класса напрямую, либо массив `[middleware, ...доп.аргументы]` (первый элемент снимается как сам middleware, остаток — дополнительные аргументы). Строковое имя класса вызывается как `[$class, 'handle']`. Вызов — `call_user_func_array($target, array_merge([$request], $args))`.
7. Если на шагах 4–6 возникло исключение — буфер очищается (`ob_clean()`) и немедленно отправляется ошибка (`errorResponse()` + `send()`, который сам завершает скрипт через `exit`). Текст сообщения: полный (сообщение + файл + строка + трейс, по-русски) при `Config::env('DEBUG_MODE') == true`, иначе только `$th->getMessage()`. Код ответа — код исключения, а если он равен `0`/falsy — `403`. Ошибка валидации (`ST_system\Exceptions\ValidationException`, её бросает `Request::throwable()->validate()` и схема `__schema()` при `$throwable = true`) приходит с кодом `422` и полем `errors` — см. ниже.
8. Вызывает контроллер маршрута: `[new $controller[0], $controller[1]]` для массива `[класс, метод]` (без аргументов конструктора) либо сам колбэк, передавая единственным аргументом `$request`. Если результат — не экземпляр `Response`, он оборачивается в `Response::json($response)`.
9. Если контроллер бросил исключение — формируется тот же ответ (`errorResponse()`), но со статусом по умолчанию `500` (вместо `403`) — и **не** отправляется сразу, а присваивается `$response`.
10. `finally`: `ob_clean()` и `$response->send()` — фактическая отправка результата контроллера (или ошибки из шага 9) клиенту.

Шаги 2-10 выполняет приватный `dispatch()`, который возвращает `Response`; `handleRequest()` только отправляет его (`send()`). Отличия шагов 7 и 10 от описания выше - в том, что ответ не отправляется сразу, а возвращается: итог для клиента тот же, `send()` сам сбрасывает все буферы вывода.

## `resolve(string $uri, string $method): Response` - диспетчеризация без отправки

Те же шаги 2-9 для явно переданных URI и метода, но ответ возвращается, а процесс не завершается. Нужен, когда маршруты фреймворка встраиваются в чужой роутер - например, в REST API WordPress: колбэк `register_rest_route` вызывает `Route::resolve($wpRequest->get_route(), $wpRequest->get_method())` и превращает ответ в `WP_REST_Response` через геттеры `Response` (`getStatus()`, `getHeaders()`, `getContent()`, см. [Response.php.md](Response.php.md)).

- Вывод контроллеров и middleware отбрасывается: `resolve()` открывает свой буфер и закрывает его до исходного уровня `ob_get_level()`.
- Путь не совпал - JSON `{"message": "Not Found"}` с кодом `404`; `Access::throw()` не вызывается.
- 405, ошибки middleware (`403` по умолчанию), контроллера (`500`) и валидации (`422`) - те же ответы, что у `handleRequest()`.
- Объект запроса по-прежнему строит `Request::fetch()` из суперглобальных массивов: внутри обработчика REST WordPress они уже заполнены.

```php
$response = Route::resolve('/st-system/v1/redirects/rules/', 'GET');
$response->getStatus();    // 200
$response->getContent();   // '{"rows":[...]}'
```

## Ответ на ошибку валидации

`ValidationException` превращается в `422` с ошибками по полям — фронт видит, какое поле виновато, а `403` остаётся за «нет прав»:

```json
{
    "message": "email.This field is required\nage.Must be an integer",
    "errors": {
        "email": ["This field is required"],
        "age": ["Must be an integer"]
    }
}
```

Ключ в `errors` — первый сегмент пути ошибки (для вложенных схем `items.0.name.…` это `items`, остаток пути остаётся в тексте сообщения). Подробнее — [ValidationException.php.md](../Exceptions/ValidationException.php.md).

## Скрытие ошибок

`Route::hideErrors()` убирает причину ошибки из ответа: вместо текста исключения остаются статус и его общее описание. `ValidationException` отдаётся как обычно, с `errors`: ошибки полей адресованы тому, кто прислал запрос. С `DEBUG_MODE` ошибка отдаётся целиком, с трассировкой. По умолчанию выключено. Ответы, которые контроллер вернул сам, не меняются.

```php
Route::hideErrors();
// исключение с кодом 403: статус 403, {"message": "Forbidden"}
```

## Порядок проверок

По умолчанию схема запроса (`Request::__schema()`) выполняется до middleware. `Route::middlewareFirst()` меняет порядок: сначала middleware, затем схема, и посетитель без доступа получает 401 или 403, а не ошибки полей. Middleware при этом получает базовый `Request` с данными как есть, проверенный запрос приходит только в контроллер.

```php
Route::middlewareFirst();
```

## Плейсхолдеры и регулярные выражения в путях

Четыре формы плейсхолдеров покрывают разные потребности — от одного сегмента до захвата всего хвоста пути, произвольных ограничений и необязательных сегментов:

```php
Route::point('/api/v1/');

// 1) {name} — ровно один сегмент, (?P<name>[^/]+)
Route::get('/users/{id}', [UserController::class, 'show']);
//   /api/v1/users/42          -> id = "42"
//   /api/v1/users/42/posts    -> НЕ совпадает (слеши не захватываются)

// 2) {name:regex} — произвольное inline-ограничение, (?P<name>regex)
Route::get('/users/{id:[0-9]+}',        [UserController::class, 'show']);
//   /api/v1/users/42          -> id = "42"
//   /api/v1/users/abc         -> НЕ совпадает (только цифры)

Route::get('/posts/{slug:[a-z0-9-]+}',  [PostController::class, 'show']);
//   /api/v1/posts/hello-world -> slug = "hello-world"

Route::get('/reports/{y:[0-9]+}-{m:[0-9]+}', [ReportController::class, 'month']);
//   /api/v1/reports/2026-07   -> y = "2026", m = "07"   (несколько плейсхолдеров в сегменте)

// 3) {...name} — catch-all, захватывает остаток пути ВКЛЮЧАЯ слеши, (?P<name>.+)
Route::get('/commands/{...command}',    [CommandController::class, 'run']);
//   /api/v1/commands/Foo/Bar/Baz -> command = "Foo/Bar/Baz"  (передаём namespace-подобное значение)

Route::get('/files/{...path}',          [FileController::class, 'serve']);
//   /api/v1/files/img/2026/pic.png -> path = "img/2026/pic.png"

// Эквивалент catch-all через inline-regexp (то же самое, но с явным regex):
Route::get('/commands/{command:.*}',    [CommandController::class, 'run']);

// 4) {name?} — необязательный сегмент, слеш перед ним тоже становится необязательным
Route::get('/users/{id?}',              [UserController::class, 'index']);
//   /api/v1/users       -> "id" отсутствует в query_params (не "", а именно отсутствует)
//   /api/v1/users/42    -> id = "42"

// Сочетается с catch-all и inline-regex — "?" всегда сразу после имени, до ":regex":
Route::get('/files/{...path?}',         [FileController::class, 'serve']);
//   /api/v1/files                  -> "path" отсутствует
//   /api/v1/files/img/2026/pic.png -> path = "img/2026/pic.png"

Route::get('/users/{id?:[0-9]+}',       [UserController::class, 'index']);
//   /api/v1/users     -> "id" отсутствует
//   /api/v1/users/42  -> id = "42"
//   /api/v1/users/abc -> НЕ совпадает (сегмент присутствует, но не проходит regex)
```

> Примечания:
> - Хвостовой `/?$` в итоговом regex делает завершающий слеш необязательным. Для `{...name}` жадный `.+` «доедает» лишний слеш: URI `/api/v1/commands/Foo/Bar/` даст `command = "Foo/Bar/"` (со слешем на конце). Если он не нужен — используйте `{command:.*}` без хвостового слеша в самом значении или обрежьте его в контроллере/`Request`.
> - Значения именованных групп попадают в `query_params` и доступны в объекте запроса (`Request::query('id')` и т.п. — см. [Request.php.md](Request.php.md)).
> - `strict_mode = false` дополнительно оставляет литеральные части пути «сырыми» — в них можно вписать собственный regex прямо в строку маршрута.
> - **Ограничение**: inline-regexp в `{name:regex}` не может содержать `{` или `}` (грамматика плейсхолдера — `[^{}]+`). Поэтому квантификаторы-скобки вроде `\d{4}` / `[0-9]{2}` недоступны — используйте эквиваленты без фигурных скобок: `[0-9]+`, `\d\d\d\d`, классы символов и `+`/`*`/`?`.

## Пример использования

```php
Route::point('/api/v1/');

Route::prefix('users')
    ->middleware([AuthMiddleware::class])
    ->request(UserRequest::class)
    ->group(function () {
        Route::get('/', [UserController::class, 'index']);
        Route::get('/{id}', [UserController::class, 'show']);
        Route::delete('/{id}', [UserController::class, 'destroy']); // тот же путь, другой метод
        Route::post('/', [UserController::class, 'store']);
    });

Route::get('/ping', function () {
    return ['pong' => true]; // будет обёрнуто в Response::json(...)
});

Route::handleRequest();
```
