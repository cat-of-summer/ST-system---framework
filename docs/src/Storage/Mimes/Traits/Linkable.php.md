<!-- DOCGEN:START -->
# Linkable.php
<!-- DOCGEN:END -->

## Назначение

`trait Linkable` — общая часть сбора ссылок из содержимого: метод `links()` у `HtmlMime` и `CssMime`. Трейт разрешает относительные адреса, отбирает ссылки, которые никуда не ведут, и разбирает CSS и `srcset`. Что именно считается ссылкой в разметке, решает сам Mime-класс.

## Публичные методы

- `static resolveUrl(string $base, string $ref): string` — абсолютный адрес ссылки `$ref` на странице `$base` по RFC 3986 (раздел 5.2): относительный путь, путь от корня, адрес без схемы (`//host/path`), только query (`?page=2`) или только якорь. Сегменты `.` и `..` убираются, схема приводится к нижнему регистру. Адрес со своей схемой возвращается с очищенным путём. Если у `$base` нет схемы и хоста, `$ref` возвращается как есть.

```php
HtmlMime::resolveUrl('https://shop.example.sk/catalog/item/', '../about');   // https://shop.example.sk/catalog/about
HtmlMime::resolveUrl('https://shop.example.sk/catalog/', '//cdn.example.net/a.js'); // https://cdn.example.net/a.js
```

## Protected-помощники

- `isInertRef(string $ref): bool` — ссылка никуда не ведёт: пустая, только якорь, схемы `data:`, `javascript:`, `mailto:`, `tel:`, `sms:`, `about:`, `blob:` и мессенджеров.
- `cssRefs(string $css): array` — значения `url(...)` (в кавычках и без) и `@import "..."` из текста CSS, комментарии `/* */` пропускаются. Записи `['raw' => ..., 'attr' => 'url'|'import']`.
- `srcsetRefs(string $srcset): array` — адреса из `srcset`: `a.jpg 1x, b.jpg 2x`, `a.jpg 480w,b.jpg 800w`, одиночный адрес.
- `linkEntry(string $raw, string $base, string $kind, string $tag, string $attr): ?array` — запись результата `links()`; `null`, если ссылка никуда не ведёт или при заданной базе адрес не `http(s)`.
- `uniqueLinks(array $entries): array` — убирает `null` и повторы: одна запись на адрес и вид, первая по порядку.

Используют: `HtmlMime`, `CssMime`.
