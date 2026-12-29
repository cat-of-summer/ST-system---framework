<!-- DOCGEN:START -->
# Drivers

## Файлы

- [Html5Driver.php](Html5Driver.php.md)
- [LibxmlDriver.php](LibxmlDriver.php.md)

<!-- DOCGEN:END -->

| Имя | Класс | Где работает | Что отдаёт |
|---|---|---|---|
| `html5` | `Html5Driver` | PHP 8.4+ с расширением dom | дерево как у браузера, разметка в нормальной форме (`disabled=""`, `<path></path>`) |
| `libxml` | `LibxmlDriver` | любой PHP с расширением dom | дерево HTML 4, теги - байт в байт как в исходнике |

Без настройки берётся первый доступный, см. [HtmlDocument](../HtmlDocument.php.md).
