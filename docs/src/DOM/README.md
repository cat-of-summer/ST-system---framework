<!-- DOCGEN:START -->
# DOM

## Папки

- [Drivers](Drivers/)

## Файлы

- [HtmlDocument.php](HtmlDocument.php.md)

<!-- DOCGEN:END -->

Разбор и сериализация HTML одним API на двух парсерах: HTML5 из PHP 8.4+ (`\Dom\HTMLDocument`) и `\DOMDocument` для PHP 7.4-8.3. Нужен там, где готовую страницу меняют и отдают дальше: вырезать узлы по XPath, вернуть их обратно и не испортить остальную разметку.

`HtmlDocument` - точка входа (`make()`) и общая часть: разбор на теги, переписывание XPath, замена узлов. Драйверы в `Drivers/` строят дерево и собирают HTML обратно.

Для выборки данных по схеме служит `Storage\Mimes\HtmlMime` (`extract()`, `getDom()`): он всегда работает на `\DOMDocument`.
