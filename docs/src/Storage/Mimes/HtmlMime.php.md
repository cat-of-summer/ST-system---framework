<!-- DOCGEN:START -->
# HtmlMime.php
<!-- DOCGEN:END -->

## Назначение

`HtmlMime` — обработчик MIME `text/html`, зарегистрированный для файлов `.html`/`.htm`. Подмешивает трейт `ST_system\Storage\Mimes\Traits\Linkable` (сбор ссылок `links()`) и трейт `ST_system\Storage\Mimes\Traits\Extractable`, который даёт общий движок построения DOM и выборки данных по xpath-схеме (`getDom()`, `getXPath()`, `extract($schema, $data)`); `HtmlMime` реализует для него только специфичную для HTML часть — загрузку DOM через `loadHTML`.

## Публичные методы

- `get($data)` — возвращает содержимое как строку (`(string)$data`); полноценный разбор/выборка для HTML выполняется через `getDom()`/`extract()` из `Extractable`, а не через `get()`.
- `links(string $base = ''): array` — адреса, на которые ссылается страница (разрешение адресов и разбор CSS - трейт `Linkable`). Каждая запись: `url` (абсолютный при заданной базе), `raw` (значение как в разметке, сущности уже раскрыты), `kind` (`page` или `asset`), `tag` и `attr` (где найдена). Повторы адреса одного вида убираются, порядок - как в документе, затем атрибуты ленивой загрузки и блоки `<style>`.
  - Страницы (`page`): `a[href]`, `area[href]`, `iframe[src]`, `frame[src]`, `link[href]` с `rel` не из списка ресурсов (`canonical`, `alternate`, `next`...).
  - Ресурсы (`asset`): `link[href]` с `rel` `stylesheet`, `icon`, `apple-touch-icon`, `mask-icon`, `preload`, `prefetch`, `modulepreload`, `manifest`; `script`, `img`, `source`, `video`, `audio`, `track`, `embed` с `src`; `srcset` у `img` и `source`; `video[poster]`; `object[data]`; `input[type=image]`; `image` и `use` с `href` (SVG); `meta` `og:image`, `twitter:image` и подобные (`content`); атрибуты ленивой загрузки `data-original`, `data-content-cover-bg` (Tilda), `data-src`, `data-srcset`, `data-bg`, `data-background`, `data-lazy-src`; `url()` в атрибутах `style`; `url()` и `@import` в `<style>`.
  - С `$base` относительные адреса разрешаются по `<base href>`, если он есть, иначе по `$base` (RFC 3986, `resolveUrl()`), и остаются только `http(s)`. Без базы `url` совпадает с `raw`.
  - Якоря, пустые ссылки, `data:`, `javascript:`, `mailto:`, `tel:` и подобные пропускаются.
- `purge(bool $storage = true): void` — сбрасывает построенный DOM/XPath (`purgeDom()` из `Extractable`) и делегирует в `parent::purge()`.

## Protected-контракт для `Extractable`

- `loadDom(string $html): \DOMDocument` — создаёт `\DOMDocument`, подавляет предупреждения libxml (`libxml_use_internal_errors(true)`) и загружает HTML через `mb_encode_numericentity()` (кодирует не-ASCII символы числовыми сущностями перед `loadHTML`, чтобы избежать повреждения многобайтных символов, так как `DOMDocument::loadHTML` по умолчанию не понимает UTF-8 без BOM/meta).

## Примеры вызова

```php
// Текстовое содержимое как есть
$html = $file->getContents();

// Выборка данных по xpath-схеме (метод даёт трейт Extractable)
$data = $file->extract([
    'title' => '//h1',
    'links' => ['@xpath' => '//a', '@extract' => fn($node) => $node->getAttribute('href')],
]);

// Ссылки страницы: абсолютные адреса страниц и ресурсов
$links = $file->links('https://shop.example.sk/catalog/');

// Прямой доступ к DOM/XPath, если схемы недостаточно
$dom = $file->getDom();
```

Подробности механизма выборки (кеширование по `mtime`/хешу тела, формат схемы `@xpath`/`@extract`/`@array`) — в документации трейта `Extractable` (`docs/src/Storage/Mimes/Traits/`).
