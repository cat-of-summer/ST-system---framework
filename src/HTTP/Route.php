<?php

namespace ST_system\HTTP;

use ST_system\HTTP\Request;
use ST_system\HTTP\Response;
use ST_system\Access;
use ST_system\Config;
use ST_system\Exceptions\ValidationException;

/**
 * @method static void get(string $uri, callable|array $controller, array $PARAMS = [])
 * @method static void post(string $uri, callable|array $controller, array $PARAMS = [])
 * @method static void put(string $uri, callable|array $controller, array $PARAMS = [])
 * @method static void patch(string $uri, callable|array $controller, array $PARAMS = [])
 * @method static void delete(string $uri, callable|array $controller, array $PARAMS = [])
 * @method static void options(string $uri, callable|array $controller, array $PARAMS = [])
 * @method static void any(string $uri, callable|array $controller, array $PARAMS = [])
 * @method static void match(string[] $methods, string $uri, callable|array $controller, array $PARAMS = [])
 */
final class Route {
    /** Сообщения при hideErrors(). */
    private const ERRORS = [
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        409 => 'Conflict',
        422 => 'Unprocessable Content',
        429 => 'Too Many Requests',
        500 => 'Internal Server Error',
    ];

    private static $API_POINT = '';
    private static $routes = [];
    private static $stack = [];
    private static bool $hide_errors = false;
    private static bool $middleware_first = false;

    private $prefix = '';
    private $middlewares = [];
    private $request;

    private function __construct(string $prefix = '', array $middlewares = []) {
        if ($prefix != '')
            $this->prefix = $prefix;
        elseif (self::$API_POINT != '')
            $this->prefix = self::$API_POINT;
        else
            throw new \RuntimeException("Configuration error: API_POINT is not set");

        $this->middlewares = $middlewares;
    }

    /**
     * Прятать причину ошибки: вместо текста исключения в ответе остаются статус и его общее описание.
     * ValidationException не прячется: ошибки полей адресованы тому, кто прислал запрос. DEBUG_MODE
     * сильнее: с ним ошибка отдаётся целиком.
     */
    public static function hideErrors(bool $hide = true): void {
        self::$hide_errors = $hide;
    }

    /**
     * Сначала middleware, затем схема запроса: без доступа ошибки полей не видны. Middleware получает
     * базовый Request с данными как есть, проверенный запрос приходит только в контроллер.
     */
    public static function middlewareFirst(bool $first = true): void {
        self::$middleware_first = $first;
    }

    public static function handleRequest(?callable $process = null): void {
        ob_start();

        try {
            if ($process) $process();
        } finally {
            while (ob_get_level() > 1) ob_end_clean();
        }

        self::dispatch((string)Request::uri(), (string)Request::method(), true)->send();
    }

    /**
     * Диспетчеризация без отправки: ответ маршрута (или ошибки) возвращается, процесс не завершается.
     * Для встраивания маршрутов в чужой роутер (REST API WordPress и т.п.). Вывод контроллеров и
     * middleware отбрасывается; 404 - JSON-ответ, а не Access::throw().
     */
    public static function resolve(string $uri, string $method): Response {
        $level = ob_get_level();

        ob_start();

        try {
            return self::dispatch($uri, $method, false);
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
    }

    private static function dispatch(string $uri, string $method, bool $native): Response {
        [$route, $query_params, $allowed] = self::match($uri, $method);

        try {
            if (!$route && $allowed)
                return Response::status(405)->header('Allow', implode(', ', $allowed));

            if (!$route) {
                if ($native)
                    Access::throw(404);

                return Response::json(['message' => 'Not Found'], 404);
            }

            try {
                $request_class = $route->request;

                $ref = is_array($route->controller)
                    ? new \ReflectionMethod($route->controller[0], $route->controller[1])
                    : new \ReflectionFunction($route->controller);

                $params = $ref->getParameters();

                if (empty($params))
                    throw new \RuntimeException("no params");
                    
                $type = $params[0]->getType();

                if (!$type)
                    throw new \RuntimeException('no type info');
                
                if (
                    (class_exists('ReflectionUnionType') && $type instanceof \ReflectionUnionType) ||
                    (class_exists('ReflectionIntersectionType') && $type instanceof \ReflectionIntersectionType)
                ) throw new \RuntimeException('union/intersection not allowed');
                        
                if (class_exists('ReflectionNamedType') && (!($type instanceof \ReflectionNamedType) || $type->isBuiltin()))
                    throw new \RuntimeException('not a named class type');
                
                $candidate = $type->getName();

                if (!is_subclass_of($candidate, Request::class))
                    throw new \RuntimeException('type is not request descendant');
                
                $request_class = $candidate;
            } catch (\Throwable $e) {
                $request_class = $request_class ?: Request::class;
            }

            $request = self::$middleware_first
                ? Request::fetch($query_params)
                : $request_class::fetch($query_params);
        
            foreach ($route->middlewares as $entry) {
                if (is_array($entry)) {
                    $mw   = array_shift($entry);
                    $args = $entry;
                } else {
                    $mw   = $entry;
                    $args = [];
                }

                $target = is_string($mw) ? [$mw, 'handle'] : $mw;

                call_user_func_array($target, array_merge([$request], $args));
            }

            if (self::$middleware_first && $request_class !== Request::class)
                $request = $request_class::fetch($query_params);
            
        } catch (\Throwable $th) {
            return self::errorResponse($th, 403);
        }

        try {
            $response = call_user_func_array(
                is_array($route->controller)
                    ? [new $route->controller[0], $route->controller[1]]
                    : $route->controller,
                [$request]
            );

            if (!$response instanceof Response)
                $response = Response::json($response);

        } catch (\Throwable $th) {
            $response = self::errorResponse($th, 500);
        }

        return $response;
    }

    /**
     * Подбор маршрута по URI и методу. Шаблон совпал, а метод нет — методы маршрута копятся
     * в $allowed и поиск идёт дальше: у одного пути может быть несколько маршрутов.
     * HEAD обслуживается GET-маршрутом.
     *
     * @return array{0: ?object, 1: array, 2: string[]} [маршрут, параметры пути, допустимые методы]
     */
    private static function match(string $uri, string $method): array {
        $method  = strtoupper($method);
        $allowed = [];

        foreach (self::routes() as $r) {
            $query_params = [];
            $slots = [];
            $n = 0;

            $tmp = preg_replace_callback('#(/)?\{(\.\.\.)?(\w+)(\?)?(?::([^{}]+))?\}#', function ($matches) use (&$query_params, &$slots, &$n) {
                $slash    = $matches[1] ?? '';
                $name     = $matches[3];
                $optional = ($matches[4] ?? '') === '?';

                $query_params[] = $name;

                $sub = ($matches[5] ?? '') !== '' ? $matches[5]
                     : ($matches[2] === '...'    ? '.+'
                     :                             '[^/]+');

                $key = 'STtok'.$n.'STtok'; $n++;

                $slots[$key] = $optional
                    ? '(?:'.$slash.'(?P<'.$name.'>'.$sub.'))?'
                    : $slash.'(?P<'.$name.'>'.$sub.')';

                return $key;
            }, $r->pattern);

            if ($r->strict_mode)
                $tmp = preg_quote($tmp, '#');

            $regexp = str_replace('//', '/', "#^".strtr($tmp, $slots).'/?$#');

            if (!preg_match($regexp, $uri, $matches))
                continue;

            if (in_array($method, $r->methods, true) || ($method === 'HEAD' && in_array('GET', $r->methods, true)))
                return [$r, array_intersect_key($matches, array_flip($query_params)), []];

            $allowed = array_merge($allowed, $r->methods);

            if (in_array('GET', $r->methods, true))
                $allowed[] = 'HEAD';
        }

        return [null, [], array_values(array_unique($allowed))];
    }

    private static function errorResponse(\Throwable $th, int $fallback): Response {
        // Код исключения - статус, только если он похож на него: у PDO, ORM и чужих библиотек коды свои.
        $code   = $th->getCode();
        $status = is_int($code) && $code >= 400 && $code <= 599 ? $code : $fallback;

        if (self::$hide_errors && !Config::env('DEBUG_MODE') && !$th instanceof ValidationException)
            return Response::json(['message' => self::ERRORS[$status] ?? ($status >= 500 ? self::ERRORS[500] : self::ERRORS[400])])->status($status);

        $body = ['message' => Config::env('DEBUG_MODE')
            ? sprintf(
                "Ошибка: %s\nФайл: %s\nСтрока: %d\n%s",
                $th->getMessage(),
                $th->getFile(),
                $th->getLine(),
                $th->getTraceAsString()
            )
            : $th->getMessage()
        ];

        if ($th instanceof ValidationException)
            $body['errors'] = $th->getErrors();

        return Response::json($body)->status($status);
    }

    public static function point(string $point): self {
        $point = '/'.trim($point, '/').'/';

        self::$API_POINT = $point;

        $new = new self();

        self::$stack = [$new];

        return $new;
    }

    private static function current(): self {
        return end(self::$stack) ?: (self::$stack[] = new self());
    }

    public static function prefix(string $uri): self {
        $parent = self::current();
        $new = new self('/'.trim($parent->prefix, '/').'/'.trim($uri, '/').'/', $parent->middlewares);

        self::$stack[] = $new;

        return $new;
    }

    public function group(callable $c): void {
        call_user_func($c);

        array_pop(self::$stack);
    }

    public static function middleware($mids): self {
        $parent = self::current();
        $parent->middlewares = array_merge($parent->middlewares, is_array($mids) ? $mids : [$mids]);

        return $parent;
    }

    public static function request(string $classname): self {
        $parent = self::current();
        $parent->request = $classname;

        return $parent;
    }

    private static function add_route(array $methods, string $uri, $controller, array $PARAMS = []): void {
        $base = self::current();
        $strict_mode = isset($PARAMS['strict_mode']) ? (bool)$PARAMS['strict_mode'] : true;

        $full = $strict_mode
            ? str_replace('//', '/', '/'.trim($base->prefix, '/').'/'.trim($uri, '/').'/')
            : str_replace('//', '/', trim($base->prefix, '/').'/'.trim($uri, '/'));
            
        foreach (self::$routes as $r)
            if ($r->pattern === $full && array_intersect($r->methods, $methods))
                throw new \RuntimeException("Duplicate route: {$full}");

        self::$routes[] = (object)[
            'pattern'     => $full,
            'methods'     => $methods,
            'controller'  => $controller,
            'middlewares' => $base->middlewares,
            'request'     => $base->request,
            'strict_mode' => $strict_mode,
        ];
    }

    
    public static function __callStatic($name, $arguments) {
        $methods = [];

        switch ($name) {
            case 'get':
            case 'post':
            case 'put':
            case 'patch':
            case 'delete':
            case 'options':
                $methods = [strtoupper($name)];
                break;
            case 'any':
                $methods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];
                break;
            case 'match':
                $methods = array_shift($arguments);
                break;
            default:
                throw new \Error("Call to undefined method " . __CLASS__ . "::{$name}()");
        }

        return self::add_route($methods, ...$arguments);
    }

    public function __call($name, $arguments) {
        return self::__callStatic($name, $arguments);
    }

    public static function routes(): array {
        return self::$routes;
    }
}
