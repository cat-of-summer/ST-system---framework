<?php

namespace ST_system\DOM\Drivers;

use ST_system\DOM\HtmlDocument;

/**
 * `\DOMDocument` для PHP до 8.4.
 *
 * Парсер libxml знает HTML 4: теряет атрибуты вида `@click` и `#model`, приводит `viewBox` к нижнему
 * регистру, обрывает script на `</b>` в строке, считает `<source>` парным. Поэтому он получает не
 * саму страницу, а её упрощённую копию, где каждый тег пронумерован, и служит только для поиска
 * узлов. При сериализации вместо пронумерованных тегов ставятся исходные, байт в байт.
 */
final class LibxmlDriver extends HtmlDocument {

    private const MARK = 'data-st-node';

    private \DOMDocument $dom;
    private \DOMXPath $xpath;

    /** @var string[] исходные теги; у script, style и подобных - элемент целиком */
    private array $tags = [];

    /** @var array<int, bool> номера элементов, сохранённых целиком */
    private array $raw = [];

    /** @var array<int, bool> номера элементов без содержимого */
    private array $empty = [];

    /** @var array<string, string> закрывающие теги, которые libxml пишет иначе: `</lineargradient>` => `</linearGradient>` */
    private array $closing = [];

    public static function isAvailable(): bool {
        return class_exists(\DOMDocument::class) && class_exists(\DOMXPath::class);
    }

    public function getDom(): object {
        return $this->dom;
    }

    protected function load(string $html): void {
        $markup   = $this->mark($html);
        $previous = libxml_use_internal_errors(true);

        $this->dom = new \DOMDocument('1.0', 'UTF-8');
        $this->dom->loadHTML('<?xml encoding="UTF-8">'.$markup,
            LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        foreach (iterator_to_array($this->dom->childNodes, false) as $node)
            if ($node->nodeType === XML_PI_NODE) $this->dom->removeChild($node);

        $this->xpath = new \DOMXPath($this->dom);
    }

    protected function select(string $xpath): ?array {
        // libxml хранит имена в нижнем регистре: @viewBox и //linearGradient ищутся так же.
        $nodes = @$this->xpath->query(self::mapXPath($xpath, static function(string $name, bool $isAttribute): string {
            return $isAttribute && $name === '*' ? '*[name()!="'.self::MARK.'"]' : strtolower($name);
        }));

        return $nodes === false ? null : iterator_to_array($nodes, false);
    }

    public function outerHtml(object $node): string {
        return $this->restore((string)$this->dom->saveHTML($node));
    }

    public function html(): string {
        // Узел за узлом: saveHTML() без узла пишет всё, кроме ASCII, числовыми сущностями, даже в script.
        $root = $this->isDocument ? $this->dom : $this->dom->getElementsByTagName('body')->item(0);
        $html = '';

        foreach ($root->childNodes as $node) $html .= $this->dom->saveHTML($node);

        return $this->doctype.$this->restore($html);
    }

    /** Копия страницы для libxml: теги пронумерованы, в них только атрибуты, которые он понимает. */
    private function mark(string $html): string {
        $result  = '';
        $hasHtml = false;

        foreach (self::tokens($html) as [$type, $from, $to, $name, $tagEnd, $empty]) {
            $source = substr($html, $from, $to - $from);

            switch ($type) {
                case 'text':
                    $result .= self::text($source);
                    break;

                case 'cdata':
                    $result .= htmlspecialchars(preg_replace('~^<!\[CDATA\[|\]\]>$~', '', $source), ENT_NOQUOTES);
                    break;

                case 'comment':
                    if (strncmp($source, '<!--', 4) !== 0)
                        $source = '<!--'.str_replace('--', '- -', substr($source, 1, -1)).'-->';
                    $result .= strlen($source) < 7 || substr($source, -3) !== '-->' ? '<!---->' : $source;
                    break;

                case 'doctype':
                    if ($this->doctype === '')
                        $this->doctype = $source.substr($html, $to, strspn($html, " \t\r\n", $to));
                    break;

                case 'close':
                    // Всё, что стоит после </body>, браузер относит к body.
                    if ($name !== 'body' && $name !== 'html' && !in_array($name, self::VOID, true))
                        $result .= '</'.self::name($name).'>';
                    break;

                default:
                    $id = count($this->tags);

                    $this->tags[] = $source;
                    if ($empty) $this->empty[$id] = true;

                    $tag = substr($html, $from + 1, strlen($name));
                    if (self::name($name) !== $name || ($tag !== $name && strtoupper($tag) !== $tag))
                        $this->closing['</'.self::name($name).'>'] = '</'.$tag.'>';

                    $open = '<'.self::name($name).' '.self::MARK.'="'.$id.'"'
                        .self::attributes(substr($html, $from + 1 + strlen($name), $tagEnd - $from - 2 - strlen($name)))
                        .($empty ? '/>' : '>');

                    // Вывод до <html> (предупреждение PHP) браузер относит к странице, а libxml терял бы сам html.
                    if ($name === 'html' && !$hasHtml && trim(preg_replace('~<!--.*?-->~s', '', $result)) !== '')
                        $result = $open.$result;
                    else
                        $result .= $open;

                    $hasHtml = $hasHtml || $name === 'html';

                    if ($type === 'raw') {
                        $this->raw[$id] = true;

                        $content = substr($html, $tagEnd, $to - $tagEnd);
                        $close   = strripos($content, '</'.$name);

                        if ($close === false) $this->tags[$id] .= '</'.$name.'>';
                        else $content = substr($content, 0, $close);

                        // Содержимое нужно только для условий по тексту: в страницу вернётся исходное.
                        $result .= ($name === 'script' || $name === 'style'
                            ? str_replace('</', '<\\/', $content)
                            : self::text($content)).'</'.$name.'>';
                    }
            }
        }

        if (!$this->isDocument) return '<html><body>'.$result.'</body></html>';

        return $hasHtml ? $result : '<html>'.$result;
    }

    /** Возвращает исходные теги вместо пронумерованных. */
    private function restore(string $html): string {
        $pattern = '~<([^\s<>/]+) '.self::MARK.'="(\d+)"(?:[^>"\']|"[^"]*"|\'[^\']*\')*+>~';
        $result  = '';
        $pos     = 0;

        while (preg_match($pattern, $html, $m, PREG_OFFSET_CAPTURE, $pos)) {
            $id    = (int)$m[2][0];
            $start = $m[0][1];
            $end   = $start + strlen($m[0][0]);

            $result .= strtr(substr($html, $pos, $start - $pos), $this->closing).$this->tags[$id];

            $close = '</'.$m[1][0].'>';

            if (isset($this->raw[$id]))
                $end = strpos($html, $close, $end) + strlen($close);
            elseif (isset($this->empty[$id]) && substr_compare($html, $close, $end, strlen($close)) === 0)
                $end += strlen($close);

            $pos = $end;
        }

        if (preg_last_error() !== PREG_NO_ERROR)
            throw new \RuntimeException('HTML restore failed: PCRE error '.preg_last_error());

        return $result.strtr(substr($html, $pos), $this->closing);
    }

    private static function name(string $name): string {
        return preg_replace('~[^a-z0-9_.-]~', '-', $name);
    }

    private static function attributes(string $source): string {
        preg_match_all('~([^\s/>][^\s/>=]*+)(?:\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\'|([^\s"\'>][^\s>]*+)))?+~', $source, $matches, PREG_SET_ORDER);

        $result = '';
        foreach ($matches as $m)
            if (preg_match('~^[a-z_:][a-z0-9_:.-]*$~i', $m[1]))
                $result .= ' '.$m[1].'="'.htmlspecialchars(
                    html_entity_decode(($m[2] ?? '').($m[3] ?? '').($m[4] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    ENT_COMPAT, 'UTF-8'
                ).'"';

        return $result;
    }

    /** Сущности HTML5 (`&starf;`) и без точки с запятой (`&nbsp`) libxml не знает: отдаются символами. */
    private static function text(string $text): string {
        $text = str_replace(["\r\n", "\r", "\0", '<'], ["\n", "\n", '', '&lt;'], $text);

        if (strpos($text, '&') === false) return $text;

        return preg_replace_callback('~&([a-z][a-z0-9]*)(;?)~i', static function(array $m): string {
            $char = html_entity_decode('&'.$m[1].';', ENT_QUOTES | ENT_HTML5, 'UTF-8');

            if ($char === '&'.$m[1].';') return $m[0];

            if (strpos('&<>', $char) !== false)
                return $m[2] === '' ? htmlspecialchars($char, ENT_NOQUOTES) : $m[0];

            // Без точки с запятой действуют только имена символов Latin-1.
            return $m[2] === ';' || (mb_strlen($char, 'UTF-8') === 1 && mb_ord($char, 'UTF-8') < 0x100) ? $char : $m[0];
        }, $text);
    }
}
