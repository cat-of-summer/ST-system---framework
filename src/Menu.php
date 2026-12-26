<?php

namespace ST_system;

class Menu {
    private static $DEFAULT = [
        'OPEN' => '<ul>',
        'ITEM' => null,
        'CLOSE' => '</ul>'
    ];

    public $menu = [];
    private $params = [
        'render_empty' => false, // false | true - пунктом ITEM | 'list' - пустым вложенным списком | 'skip' - не выводить и разделы с ITEMS => []
        'default_tags' => true,  // пустые OPEN и CLOSE заменять на <ul> и </ul>
        'render_rules' => []
    ];

    public function __construct($PARAMS) {
        if (!isset($PARAMS['menu']))
            throw new \Exception("Не передано меню!");
             
        if (is_string($PARAMS['menu'])) {
            if (!file_exists($PARAMS['menu']))
                throw new \Exception("Передана путь к файлу с меню, но файл не найден!");

            $PARAMS['menu'] = require $PARAMS['menu'];
        }

        if (!is_array($PARAMS['menu']))
            throw new \Exception('Меню не оказалось массивом!');

        $this->menu = $PARAMS['menu'];

        foreach ($this->params as $key => &$value) 
            if (isset($PARAMS[$key]))
                $value = $PARAMS[$key];
    }

    private function render(array $render_rules, array $ITEMS, array $FIELDS, array $PROPERTIES, int $depth) {
        $render_params = !empty($render_rules[$depth])
            ? $render_rules[$depth]
            : (!empty($render_rules['default'])
                ? $render_rules['default']
                : (!empty($render_rules[0])
                    ? $render_rules[0]
                    : [
                        'OPEN' => self::$DEFAULT['OPEN'],
                        'ITEM' => fn($FIELDS = [], $PROPERTIES = []) => '<li>'.Main::e($FIELDS['NAME'] ?? '').'</li>',
                        'CLOSE' => self::$DEFAULT['CLOSE']
                    ]
                )
            );

        $OPEN = self::part($render_params['OPEN'] ?? null, $FIELDS, $PROPERTIES, $depth);
        $CLOSE = self::part($render_params['CLOSE'] ?? null, $FIELDS, $PROPERTIES, $depth);

        if ($this->params['default_tags']) {
            $OPEN = !empty($OPEN) ? $OPEN : self::$DEFAULT['OPEN'];
            $CLOSE = !empty($CLOSE) ? $CLOSE : self::$DEFAULT['CLOSE'];
        }

        $empty = $this->params['render_empty'];
        $html = $OPEN;

        foreach ($ITEMS as $ITEM) {
            $fields = $ITEM['FIELDS'] ?? [];
            $properties = $ITEM['PROPERTIES'] ?? [];
            $is_section = isset($ITEM['ITEMS']) || ($fields['TYPE'] ?? null) == 'SECTION';

            if ($is_section && empty($ITEM['ITEMS']) && $empty === 'skip')
                continue;

            if (isset($ITEM['ITEMS']) || ($is_section && $empty === 'list'))
                $html .= $this->render($render_rules, $ITEM['ITEMS'] ?? [], $fields, $properties, $depth + 1);
            elseif (!$is_section || $empty)
                $html .= self::part($render_params['ITEM'] ?? null, $fields, $properties, $depth);
        }

        return $html.$CLOSE;
    }

    /** Часть правила: строка или функция от полей, свойств и глубины. */
    private static function part($part, array $FIELDS, array $PROPERTIES, int $depth): string {
        return (string)(is_callable($part) ? $part($FIELDS, $PROPERTIES, $depth) : $part);
    }

    
    public function __call($name, $arguments) {
        switch ($name) {
            case 'render':
                if (empty($arguments[0]))
                    $arguments[0] = (array)$this->params['render_rules'];

                return $this->render($arguments[0], $this->menu['ITEMS'] ?? [], $this->menu['FIELDS'] ?? [], $this->menu['PROPERTIES'] ?? [], 0);
                break;
            default:
                throw new \BadMethodCallException("Метод {$name}() не существует.");
        }
    }
}
