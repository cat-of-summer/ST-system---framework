<?php

namespace ST_system\DOM\Drivers;

use ST_system\DOM\HtmlDocument;

/**
 * Парсер HTML5 из PHP 8.4+ (`\Dom\HTMLDocument`): дерево как у браузера.
 *
 * Элементы лежат в пространствах имён HTML, SVG и MathML. `\Dom\HTML_NO_DEFAULT_NS` убрал бы их ради
 * XPath без префиксов, но с ним сериализатор не узнаёт script и style и экранирует их содержимое
 * (`a && b` → `a &amp;&amp; b`), поэтому вместо флага переписывается выражение XPath.
 */
final class Html5Driver extends HtmlDocument {

    /** Что бывает в head: на первом другом теге парсер начинает body. */
    private const HEAD = ['html', 'head', 'base', 'link', 'meta', 'title', 'style', 'script', 'template', 'noscript'];

    private \Dom\HTMLDocument $dom;
    private \Dom\XPath $xpath;

    /** @var array<string, string> комментарий => содержимое noscript, вместо которого он стоит */
    private array $noscript = [];

    /** @var \Dom\Element[] шаблоны, содержимое которых выложено в дерево */
    private array $templates = [];

    private bool $changed = false;

    public static function isAvailable(): bool {
        return PHP_VERSION_ID >= 80400 && class_exists(\Dom\HTMLDocument::class);
    }

    public function getDom(): object {
        return $this->dom;
    }

    protected function load(string $html): void {
        $this->dom = \Dom\HTMLDocument::createFromString(
            $this->isDocument ? $this->maskNoscript($html) : '<!DOCTYPE html><body>'.$html,
            LIBXML_NOERROR,
            'UTF-8'
        );
        $this->xpath = new \Dom\XPath($this->dom);

        if (stripos($html, '<template') !== false)
            $this->openTemplates($this->dom);
    }

    protected function select(string $xpath): ?array {
        try {
            $nodes = @$this->xpath->query(self::mapXPath($xpath, static function(string $name, bool $isAttribute): string {
                $lower = strtolower($name);

                if ($name === '*' || ($isAttribute && $name === $lower)) return $name;

                return $name === $lower
                    ? "*[local-name()=\"{$name}\"]"
                    : "*[local-name()=\"{$name}\" or local-name()=\"{$lower}\"]";
            }));
        } catch (\Error $e) {
            return null;
        }

        return iterator_to_array($nodes, false);
    }

    public function replaceWithComment(object $node, string $text): bool {
        return parent::replaceWithComment($node, $text) && ($this->changed = true);
    }

    public function outerHtml(object $node): string {
        $this->closeTemplates();

        return strtr($this->dom->saveHtml($node), $this->noscript);
    }

    public function html(): string {
        $this->closeTemplates();

        if (!$this->isDocument)
            return $this->dom->body->innerHTML;

        $html = '';
        foreach ($this->dom->childNodes as $node)
            $html .= $node instanceof \Dom\DocumentType && $this->doctype !== ''
                ? $this->doctype
                : $this->dom->saveHtml($node);

        return strtr($html, $this->noscript);
    }

    /**
     * Парсер работает без скриптов, и картинка в noscript внутри head (пиксели счётчиков) закрывает
     * head: она и всё после неё уезжают в body. Содержимое такого noscript на время прячется в
     * комментарий. Заодно запоминается doctype.
     */
    private function maskNoscript(string $html): string {
        $result = '';
        $copied = 0;
        $start  = null; // начало содержимого открытого noscript
        $safe   = true;

        foreach (self::tokens($html) as [$type, $from, $to, $name]) {
            if ($type === 'doctype') {
                if ($this->doctype === '')
                    $this->doctype = substr($html, $from, $to - $from + strspn($html, " \t\r\n", $to));
            } elseif ($start !== null) {
                if ($type === 'close' && $name === 'noscript') {
                    if (!$safe) {
                        $key = '<!--NOSCRIPT#'.count($this->noscript).'_'.bin2hex(random_bytes(4)).'-->';
                        $this->noscript[$key] = substr($html, $start, $from - $start);

                        $result .= substr($html, $copied, $start - $copied).$key;
                        $copied  = $from;
                    }
                    $start = null;
                } elseif ($type === 'text' ? trim(substr($html, $from, $to - $from)) !== ''
                    : $type !== 'comment' && !in_array($name, ['link', 'meta', 'style'], true)) {
                    $safe = false;
                }
            } elseif ($type === 'open' && $name === 'noscript') {
                $start = $to;
                $safe  = true;
            } elseif ($type === 'text' ? trim(substr($html, $from, $to - $from)) !== ''
                : $name !== '' && !in_array($name, self::HEAD, true)) {
                break;
            }
        }

        return $result.substr($html, $copied);
    }

    /**
     * Содержимое <template> лежит отдельно от дерева, и XPath его не видит. Копия выкладывается
     * детьми самого элемента, а closeTemplates() возвращает её на место. Шаблон, который не
     * собирается в точности обратно, не выкладывается.
     */
    private function openTemplates(object $root): void {
        foreach ($root->querySelectorAll('template') as $template) {
            $html = $template->innerHTML;

            foreach (['div', 'table', 'tbody', 'tr', 'select'] as $context) {
                $box = $this->dom->createElement($context);
                $box->innerHTML = $html;

                if ($box->innerHTML !== $html) continue;

                $this->templates[] = $template;
                $this->openTemplates($box);

                while ($box->firstChild) $template->appendChild($box->firstChild);
                break;
            }
        }
    }

    private function closeTemplates(): void {
        if (!$this->changed) return;

        // С конца: вложенный шаблон собирается раньше внешнего.
        foreach (array_reverse($this->templates) as $template) {
            $html = '';
            foreach ($template->childNodes as $node) $html .= $this->dom->saveHtml($node);

            $template->innerHTML = $html;
        }

        $this->changed = false;
    }
}
