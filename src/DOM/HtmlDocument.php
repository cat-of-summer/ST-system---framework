<?php

namespace ST_system\DOM;

use ST_system\Traits\HasConfig;

/**
 * Разбор и сериализация HTML: выбор узлов по XPath, замена узлов комментариями, сборка обратно.
 *
 * Работает на парсере HTML5 (`\Dom\HTMLDocument`, PHP 8.4+), а где его нет - на `\DOMDocument`.
 * Правила XPath пишутся одинаково для обоих, без префиксов пространств имён. Вход и выход - UTF-8.
 */
abstract class HtmlDocument {

    use HasConfig;

    /** Элементы без содержимого и закрывающего тега. */
    protected const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta',
        'param', 'source', 'track', 'wbr'];

    /** Элементы, внутри которых теги не разбираются. */
    private const RAW = ['script', 'style', 'textarea', 'title', 'iframe', 'xmp', 'noembed', 'noframes'];

    /** Начало тега: имя и атрибуты. Кавычка вне значения атрибута - часть имени, как у браузера. */
    private const TAG = '~<([a-z][^\s/>]*+)((?:[\s/]++|[^\s/>][^\s/>=]*+(?:\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s"\'>][^\s>]*+|(?=>)))?+)*+)>~Ai';

    /** Страница целиком (есть doctype, html, head или body), а не фрагмент. */
    protected bool $isDocument;

    /** Doctype как в исходнике, с пробелами после него: сериализаторы теряют PUBLIC и SYSTEM. */
    protected string $doctype = '';

    protected static function getDefaultConfig(): array {
        return [
            'drivers' => [
                // Пусто - первый доступный из списка.
                'default'   => '',
                'available' => [
                    'html5'  => \ST_system\DOM\Drivers\Html5Driver::class,
                    'libxml' => \ST_system\DOM\Drivers\LibxmlDriver::class,
                ],
            ],
        ];
    }

    /**
     * @param array $config `driver` - имя из `drivers.available` или класс; без него - getDriver()
     * @throws \RuntimeException драйвер недоступен на этом PHP
     */
    public static function make(string $html, array $config = []): self {
        $driver = (string)($config['driver'] ?? '') ?: static::getDriver();
        $class  = HtmlDocument::config('drivers.available.'.$driver) ?: $driver;

        if ($class === '' || !is_subclass_of($class, HtmlDocument::class))
            throw new \RuntimeException($driver === ''
                ? 'No HTML parser: the dom extension is required'
                : "HTML driver must be a subclass of ".HtmlDocument::class.": {$driver}");

        if (!$class::isAvailable())
            throw new \RuntimeException("HTML driver {$driver} is not available on PHP ".PHP_VERSION);

        return new $class($html);
    }

    /** Имя драйвера, который возьмёт make(): заданный в конфиге или первый доступный; '' - нет ни одного. */
    public static function getDriver(): string {
        if ($default = (string)HtmlDocument::config('drivers.default')) return $default;

        foreach (HtmlDocument::config('drivers.available') as $name => $class)
            if ($class::isAvailable()) return $name;

        return '';
    }

    /** Понимает ли драйвер выражение XPath. */
    public static function validXPath(string $xpath, array $config = []): bool {
        try {
            static::make('', $config)->query($xpath);
        } catch (\InvalidArgumentException $e) {
            return false;
        }

        return true;
    }

    final public function __construct(string $html) {
        // Байт-порядок и битый UTF-8 сбивают оба парсера: первый - с doctype, второй - с кодировки.
        if (strncmp($html, "\xEF\xBB\xBF", 3) === 0) $html = substr($html, 3);
        if (!mb_check_encoding($html, 'UTF-8')) $html = mb_convert_encoding($html, 'UTF-8', 'UTF-8');

        $this->isDocument = self::detectDocument($html);
        $this->load($html);
    }

    abstract public static function isAvailable(): bool;

    abstract protected function load(string $html): void;

    /** Разобранный документ: `\Dom\HTMLDocument` или `\DOMDocument`. */
    abstract public function getDom(): object;

    /**
     * @return object[]|null `\Dom\Node[]` или `\DOMNode[]`; [] - ничего не выбрано или выражение
     *         возвращает не узлы, null - выражение неверно
     */
    abstract protected function select(string $xpath): ?array;

    /** HTML узла вместе с ним самим. */
    abstract public function outerHtml(object $node): string;

    /** HTML всего документа или фрагмента. */
    abstract public function html(): string;

    /**
     * Узлы в порядке документа. Обёртка, которую парсер достраивает вокруг фрагмента (html, head,
     * body), не выбирается.
     *
     * @return object[] `\Dom\Node[]` или `\DOMNode[]`
     * @throws \InvalidArgumentException неверное выражение
     */
    public function query(string $xpath): array {
        $nodes = $this->select($xpath);

        if ($nodes === null)
            throw new \InvalidArgumentException("Invalid XPath expression: {$xpath}");

        return $this->isDocument ? $nodes : array_values(array_filter($nodes, static function(object $node): bool {
            return !in_array(strtolower($node->nodeName), ['html', 'head', 'body'], true);
        }));
    }

    /**
     * Ставит на место узла комментарий.
     *
     * @return bool false - узла в документе уже нет (вырезан вместе с родителем) или это не узел
     *         дерева (атрибут, сам документ)
     */
    public function replaceWithComment(object $node, string $text): bool {
        if ($node->nodeType === XML_ATTRIBUTE_NODE) return false;

        for ($root = $node; $root->parentNode; ) $root = $root->parentNode;

        if ($root === $node || !$root->isSameNode($this->getDom())) return false;

        $node->parentNode->replaceChild($this->getDom()->createComment($text), $node);

        return true;
    }

    private static function detectDocument(string $html): bool {
        if (!preg_match('~<(?:!doctype|html|head|body)[\s>]~i', $html)) return false;

        foreach (self::tokens($html) as [$type, , , $name])
            if ($type === 'doctype' || ($type === 'open' && in_array($name, ['html', 'head', 'body'], true)))
                return true;

        return false;
    }

    /**
     * Разметка по частям, без построения дерева.
     *
     * @return \Generator<array{0: string, 1: int, 2: int, 3: string, 4: int, 5: bool}> тип (text, open,
     *         raw - элемент с неразбираемым содержимым целиком, close, comment, cdata, doctype), начало,
     *         конец, имя в нижнем регистре, конец открывающего тега, элемент без содержимого
     */
    protected static function tokens(string $html): \Generator {
        $length  = strlen($html);
        $foreign = 0; // глубина svg и math: только там действуют <path/> и CDATA
        $text    = 0;
        $pos     = 0;

        while ($pos < $length && ($pos = strpos($html, '<', $pos)) !== false) {
            $next  = $html[$pos + 1] ?? '';
            $token = null;

            if ($next === '!' || $next === '?' || ($next === '/' && !ctype_alpha($html[$pos + 2] ?? ''))) {
                if (substr_compare($html, '<!--', $pos, 4) === 0) {
                    $end   = strpos($html, '-->', $pos + 2);
                    $token = ['comment', $pos, $end === false ? $length : $end + 3, '', 0, false];
                } elseif ($foreign && substr_compare($html, '<![CDATA[', $pos, 9) === 0) {
                    $end   = strpos($html, ']]>', $pos);
                    $token = ['cdata', $pos, $end === false ? $length : $end + 3, '', 0, false];
                } elseif (($end = strpos($html, '>', $pos)) !== false) {
                    $type  = substr_compare($html, '<!doctype', $pos, 9, true) === 0 ? 'doctype' : 'comment';
                    $token = [$type, $pos, $end + 1, '', 0, false];
                }
            } elseif ($next === '/') {
                if (($end = strpos($html, '>', $pos)) !== false) {
                    $name  = strtolower(substr($html, $pos + 2, strcspn($html, "/> \t\r\n\f", $pos + 2)));
                    $token = ['close', $pos, $end + 1, $name, 0, false];

                    if ($foreign && ($name === 'svg' || $name === 'math')) $foreign--;
                }
            } elseif (ctype_alpha($next) && preg_match(self::TAG, $html, $m, 0, $pos)) {
                $name  = strtolower($m[1]);
                $end   = $pos + strlen($m[0]);
                $empty = in_array($name, self::VOID, true);

                if ($name === 'svg' || $name === 'math') $foreign++;

                if ($foreign && substr($m[0], -2) === '/>') {
                    $empty = true;
                    if ($name === 'svg' || $name === 'math') $foreign--;
                }

                $token = ['open', $pos, $end, $name, $end, $empty];

                if (!$empty && in_array($name, self::RAW, true)) {
                    $close = $end;
                    while (($close = stripos($html, '</'.$name, $close)) !== false
                        && strcspn($html, "/> \t\r\n\f", $close + 2 + strlen($name)) > 0) $close++;

                    $close = $close === false ? false : strpos($html, '>', $close);
                    $token = ['raw', $pos, $close === false ? $length : $close + 1, $name, $end, false];
                }
            }

            if ($token === null) { $pos++; continue; } // "<" в тексте

            if ($pos > $text) yield ['text', $text, $pos, '', 0, false];
            yield $token;

            $pos = $text = $token[2];
        }

        if ($text < $length) yield ['text', $text, $length, '', 0, false];
    }

    /**
     * Переписывает проверки имён в XPath: `//div[@id]` - два имени, div и id. Строки, функции, оси,
     * операторы и имена с префиксом остаются как есть.
     *
     * @param callable $test function(string $name, bool $isAttribute): string; $name бывает и `*`
     */
    protected static function mapXPath(string $xpath, callable $test): string {
        preg_match_all('~"[^"]*"|\'[^\']*\'|::|[a-z_\x80-\xff][\w.\x80-\xff-]*|\d+(?:\.\d*)?|\s+|.~is', $xpath, $m);

        $tokens  = $m[0];
        $result  = '';
        $prev    = $axis = '';
        $operand = false; // перед именем или * стоит операнд: значит, это оператор (and, div, умножение)

        foreach ($tokens as $i => $token) {
            if (trim($token) === '') { $result .= $token; continue; }

            for ($next = '', $j = $i + 1; isset($tokens[$j]) && $next === ''; $j++) $next = trim($tokens[$j]);

            $isName = $token === '*' || preg_match('~^[a-z_\x80-\xff]~i', $token);

            if (!$isName) {
                $operand = strpos(')].', $token[0]) !== false || strpos('"\'0123456789', $token[0]) !== false;
            } elseif ($operand) {
                $operand = false;
            } elseif ($token !== '*' && $next === '::') {
                $axis = $token;
            } elseif ($token !== '*' && $next === '(') {
                // Функция или тип узла: операнд начнётся за скобкой.
            } elseif ($next === ':' || $prev === ':' || $prev === '$' || ($prev === '::' && $axis === 'namespace')) {
                $operand = $next !== ':';
            } else {
                $result .= $test($token, $prev === '@' || ($prev === '::' && $axis === 'attribute'));
                $prev    = $token;
                $operand = true;
                continue;
            }

            $result .= $token;
            $prev    = $token;
        }

        return $result;
    }
}
