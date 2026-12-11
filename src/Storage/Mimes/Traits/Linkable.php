<?php

namespace ST_system\Storage\Mimes\Traits;

/**
 * Сбор ссылок из содержимого (HTML, CSS): методы links() у HtmlMime и CssMime.
 *
 * Трейт даёт общее: разрешение относительного адреса по базовому (RFC 3986), отбор ссылок,
 * которые никуда не ведут (data:, javascript:, mailto:, якорь), разбор url() и @import в CSS
 * и списка srcset.
 */
trait Linkable {

    /** Схемы, ссылки с которыми не ведут на ресурс по сети */
    private static array $inertSchemes = ['data', 'javascript', 'mailto', 'tel', 'sms', 'about', 'blob', 'callto', 'skype', 'whatsapp', 'viber'];

    /**
     * Абсолютный адрес ссылки $ref на странице $base (RFC 3986, раздел 5.2): относительный путь,
     * путь от корня, адрес без схемы (//host/path), только query или только якорь. Сегменты
     * "." и ".." убираются. Базовый адрес без схемы и хоста - ссылка возвращается как есть.
     */
    public static function resolveUrl(string $base, string $ref): string {
        $ref = trim($ref);

        if (preg_match('#^([a-z][a-z0-9+.\-]*):#i', $ref, $m)) {
            [$path, $query, $fragment] = self::splitRef(substr($ref, strlen($m[0])));
            if (strncmp($path, '//', 2) === 0) {
                $slash = strpos($path, '/', 2);
                $authority = $slash === false ? $path : substr($path, 0, $slash);
                $rest = $slash === false ? '' : substr($path, $slash);
                return strtolower($m[1]).':'.$authority.self::removeDotSegments($rest).self::tail($query, $fragment);
            }
            return strtolower($m[1]).':'.$path.self::tail($query, $fragment);
        }

        $b = parse_url($base);
        if (!is_array($b) || !isset($b['scheme'], $b['host']))
            return $ref;

        $scheme    = strtolower($b['scheme']);
        $authority = (isset($b['user']) ? $b['user'].(isset($b['pass']) ? ':'.$b['pass'] : '').'@' : '')
            .$b['host'].(isset($b['port']) ? ':'.$b['port'] : '');

        if (strncmp($ref, '//', 2) === 0)
            return self::resolveUrl($scheme.'://placeholder/', $scheme.':'.$ref);

        [$path, $query, $fragment] = self::splitRef($ref);
        $basePath = $b['path'] ?? '';

        if ($path === '') {
            $path  = $basePath === '' ? '/' : $basePath;
            $query = $query ?? ($b['query'] ?? null);
        } elseif ($path[0] === '/') {
            $path = self::removeDotSegments($path);
        } else {
            $dir  = $basePath === '' ? '/' : substr($basePath, 0, (int)strrpos($basePath, '/') + 1);
            $path = self::removeDotSegments(($dir === '' ? '/' : $dir).$path);
        }

        return $scheme.'://'.$authority.$path.self::tail($query, $fragment);
    }

    /** Ссылка никуда не ведёт: пустая, только якорь, data:, javascript:, mailto: и подобные */
    protected static function isInertRef(string $ref): bool {
        $ref = trim($ref);
        if ($ref === '' || $ref[0] === '#') return true;

        return preg_match('#^([a-z][a-z0-9+.\-]*):#i', $ref, $m) === 1
            && in_array(strtolower($m[1]), self::$inertSchemes, true);
    }

    /**
     * Адреса из CSS: url(...) с кавычками и без, @import "..." и @import url(...). Комментарии
     * пропускаются. Значения - как в тексте, без кавычек.
     *
     * @return list<array{raw: string, attr: string}>
     */
    protected static function cssRefs(string $css): array {
        $css  = preg_replace('~/\*[\s\S]*?\*/~', '', $css) ?? $css;
        $refs = [];

        if (preg_match_all('~url\(\s*(?:"((?:[^"\\\\]|\\\\.)*)"|\'((?:[^\'\\\\]|\\\\.)*)\'|([^)\'"\s]*))\s*\)~i', $css, $m, PREG_SET_ORDER))
            foreach ($m as $match)
                $refs[] = ['raw' => (string)($match[3] ?? '') !== '' ? $match[3] : ((string)($match[2] ?? '') !== '' ? $match[2] : (string)$match[1]), 'attr' => 'url'];

        if (preg_match_all('~@import\s+(?:"([^"]*)"|\'([^\']*)\')~i', $css, $m, PREG_SET_ORDER))
            foreach ($m as $match)
                $refs[] = ['raw' => (string)($match[2] ?? '') !== '' ? $match[2] : (string)$match[1], 'attr' => 'import'];

        return $refs;
    }

    /**
     * Адреса из srcset: "a.jpg 1x, b.jpg 2x", "a.jpg 480w,b.jpg 800w", "a.jpg".
     *
     * @return list<string>
     */
    protected static function srcsetRefs(string $srcset): array {
        $urls = [];
        $expectUrl = true;

        foreach (preg_split('/\s+/', trim($srcset)) ?: [] as $token) {
            while ($token !== '') {
                if ($expectUrl) {
                    if (substr($token, -1) === ',') {
                        $urls[] = rtrim($token, ',');
                        $token  = '';
                        continue;
                    }
                    $urls[] = $token;
                    $expectUrl = false;
                    $token = '';
                    continue;
                }

                // Дескриптор (1x, 480w); запятая в нём или после - дальше снова адрес
                $comma = strpos($token, ',');
                if ($comma === false) { $token = ''; continue; }
                $expectUrl = true;
                $token = substr($token, $comma + 1);
            }
        }

        return array_values(array_filter($urls, fn($url) => $url !== ''));
    }

    /**
     * Запись результата links(): адрес абсолютный, если задана база. Ссылка, которая
     * никуда не ведёт, или адрес не по http(s) при заданной базе - null.
     */
    protected static function linkEntry(string $raw, string $base, string $kind, string $tag, string $attr): ?array {
        $raw = trim($raw);
        if (self::isInertRef($raw)) return null;

        $url = $base === '' ? $raw : self::resolveUrl($base, $raw);
        if ($base !== '' && !preg_match('#^https?://#i', $url)) return null;

        return ['url' => $url, 'raw' => $raw, 'kind' => $kind, 'tag' => $tag, 'attr' => $attr];
    }

    /**
     * Убирает повторы: одна запись на адрес и вид, первая по порядку
     *
     * @param list<array|null> $entries
     */
    protected static function uniqueLinks(array $entries): array {
        $seen = [];
        $out  = [];

        foreach ($entries as $entry) {
            if ($entry === null) continue;
            $key = $entry['kind'].' '.$entry['url'];
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $out[] = $entry;
        }

        return $out;
    }

    /** @return array{0: string, 1: ?string, 2: ?string} путь, query и якорь ссылки */
    private static function splitRef(string $ref): array {
        $fragment = null;
        if (($p = strpos($ref, '#')) !== false) {
            $fragment = substr($ref, $p + 1);
            $ref = substr($ref, 0, $p);
        }

        $query = null;
        if (($p = strpos($ref, '?')) !== false) {
            $query = substr($ref, $p + 1);
            $ref = substr($ref, 0, $p);
        }

        return [$ref, $query, $fragment];
    }

    private static function tail(?string $query, ?string $fragment): string {
        return ($query !== null ? '?'.$query : '').($fragment !== null ? '#'.$fragment : '');
    }

    /** RFC 3986, 5.2.4: сегменты "." и ".." пути */
    private static function removeDotSegments(string $path): string {
        if ($path === '' || (strpos($path, '/.') === false && strncmp($path, '.', 1) !== 0))
            return $path;

        $out = [];
        $segments = explode('/', $path);
        $last = count($segments) - 1;

        foreach ($segments as $i => $segment) {
            if ($segment === '.' || $segment === '..') {
                if ($segment === '..' && count($out) > 1) array_pop($out);
                if ($i === $last) $out[] = '';
                continue;
            }
            $out[] = $segment;
        }

        $result = implode('/', $out);
        if ($path[0] === '/' && ($result === '' || $result[0] !== '/')) $result = '/'.$result;

        return $result;
    }
}
