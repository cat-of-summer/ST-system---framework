<!-- DOCGEN:START -->
# HtmlDocument.php
<!-- DOCGEN:END -->

## Назначение

`HtmlDocument` разбирает HTML (страницу или фрагмент), выбирает узлы по XPath, заменяет их комментариями-якорями и собирает HTML обратно. Абстрактный класс: `make()` создаёт объект драйвера, `html5` или `libxml`.

```php
use ST_system\DOM\HtmlDocument;

$doc = HtmlDocument::make($html);

foreach ($doc->query('//head/link[contains(@rel,"icon")]') as $i => $node) {
    $cut["<!--CUT{$i}-->"] = $doc->outerHtml($node);
    $doc->replaceWithComment($node, "CUT{$i}");
}

$html = strtr($doc->html(), $cut ?? []); // узлы вернулись на свои места
```

## Публичные методы

- `make(string $html, array $config = []): HtmlDocument` - разбирает HTML. `driver` в `$config` - имя драйвера или класс. Драйвера нет на этом PHP или нет расширения dom - `\RuntimeException`.
- `getDriver(): string` - имя драйвера, который возьмёт `make()`; пустая строка - ни один не доступен.
- `validXPath(string $xpath, array $config = []): bool` - верно ли выражение.
- `query(string $xpath): array` - узлы в порядке документа. Ничего не нашлось или выражение возвращает не узлы (`count(//a)`) - пустой массив, неверное выражение - `\InvalidArgumentException`.
- `outerHtml(object $node): string` - HTML узла вместе с ним самим.
- `replaceWithComment(object $node, string $text): bool` - ставит на место узла `<!--$text-->`. `false` - узла в документе уже нет (вырезан вместе с родителем) или это атрибут.
- `html(): string` - весь документ или фрагмент.
- `getDom(): object` - `\Dom\HTMLDocument` или `\DOMDocument`, смотря какой драйвер.
- `isAvailable(): bool` - статический метод драйвера.

Вход и выход - UTF-8. BOM отбрасывается, неверные байты заменяются.

## Страница и фрагмент

Разметка с doctype, `<html>`, `<head>` или `<body>` считается страницей, остальное - фрагментом. Обёртка, которую парсер строит вокруг фрагмента, в `html()` не попадает и в `query()` не выбирается. Всё, что стоит после `</body>` и `</html>`, переходит в конец body, как в браузере.

Фрагмент, который начинается с частей таблицы (`<tr>`, `<td>`), драйвер `html5` разбирает как браузер: вне таблицы эти теги отбрасываются. Передавайте такой фрагмент вместе с `<table>`.

## XPath

Выражения пишутся одинаково для обоих драйверов, без префиксов пространств имён: `//head`, `//div[@class="x"]`, `//svg/path`, `//template//img`. Имена SVG - как в разметке: `//linearGradient`, `//svg[@viewBox="0 0 24 24"]`. `//DIV` найдёт и `div`.

Различие в дереве одно частое: `html5` достраивает `tbody`, `libxml` - нет. Пишите `//table//tr`, а не `//table/tr`. Остальное - в документации драйверов.

## Конфигурация

| Ключ | По умолчанию | Смысл |
|---|---|---|
| `drivers.default` | `''` | имя драйвера; пусто - первый доступный |
| `drivers.available` | `html5`, `libxml` | имя => класс, в порядке предпочтения |

```php
HtmlDocument::setConfig(['drivers.default' => 'libxml']); // для всего процесса
$doc = HtmlDocument::make($html, ['driver' => 'libxml']); // для одного документа
```

Заданный драйвер на другой не подменяется: `html5` на PHP 8.3 - исключение.

## Свой драйвер

Наследник `HtmlDocument`: `isAvailable()`, `load()`, `getDom()`, `select()` (null - неверное выражение), `outerHtml()`, `html()`. Разобрать разметку на теги помогает `tokens()`, переписать имена в XPath - `mapXPath()`.
