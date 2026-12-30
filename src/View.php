<?php

namespace ST_system;

use ST_system\Traits\HasConfig;
use ST_system\Cache\CacheManager;
use ST_system\Traits\Events\HasStaticEvents;

final class View {

    use HasConfig {
        setConfig as private traitSetConfig;
    }

    protected static function getDefaultConfig(): array {
        return [
            'source'    => [],
            'extension' => 'php',
            'exclude'   => [],
            'cache' => [
                'use'    => true,
                'driver' => 'filesystem',
                'dir'    => Main::gluePath([CacheManager::config('default.dir'), Main::basename(static::class)]),
                'key'    => null,
            ],
            'cascade' => false,
            'contributors' => [
                Assets::class,
                Lang::class,
                Storage\File::class,
                Captcha\CaptchaManager::class,
            ],
        ];
    }
    
    use HasStaticEvents;

    protected static function getReservedEvents(): array {
        return [
            'render_open', 'render_finalize', 'render_close',
            'cache_key', 'cache_open', 'cache_close', 'cache_replay',
            'slot_reserve', 'slot_enter', 'slot_leave', 'compose_collect',
            'source_call', 'source_resolve',
        ];
    }

    private static function bootContributors(): void {
        static $initialized = false;
        if ($initialized) return;
        $initialized = true;

        foreach ((array) static::config('contributors') as $class) {
            if ($class === null || $class === '') continue;

            if (!is_string($class) || !class_exists($class) || !method_exists($class, 'registerViewEvents'))
                throw new \InvalidArgumentException(
                    __CLASS__.": contributor ".var_export($class, true)." must expose static registerViewEvents()"
                );

            $class::registerViewEvents();
        }
    }

    private const RESERVED = ['template', 'get', 'set', 'prop', 'props', 'slot', 'hasSlot', 'capture', 'config', 'setConfig', 'applyConfig', 'sources', 'name', 'path', 'deep', 'cache', 'cascade', 'live'];

    private const STRUCTURAL = ['source', 'extension', 'exclude'];

    private const MAX_DEPTH = 50;

    private const ABSENT = "\0__view_ctx_absent__";

    private static array  $frames     = [];
    private static array  $scopes     = [];
    private static int    $frameSeq   = 0;
    private static array  $globals    = [];
    private static ?array $sources    = null;
    private static ?array $excludes   = null;
    private static array  $files      = [];
    private static array  $boundaries = [];
    private static ?array $compose    = null;
    private static ?array $directives     = null;
    private static array  $directiveLayer = [];

    private string $name;
    private string $file;
    private array  $props;
    private        $children;
    private ?int   $owner;
    private array  $config;
    private array  $bundle;
    private array  $parentBundle;
    private array  $override    = [];
    private        $keyExtra    = self::ABSENT;
    private bool   $auto_echo   = false;
    private bool   $rendered    = false;
    private bool   $live        = false;

    private function __construct(string $name, string $file, array $props, $children) {
        $this->name         = $name;
        $this->file         = $file;
        $this->props        = $props;
        $this->children     = $children;
        $this->owner        = self::$scopes ? self::$scopes[array_key_last(self::$scopes)] : null;

        $this->parentBundle = self::$frames
            ? (self::$frames[array_key_last(self::$frames)]['bundle'] ?? [])
            : [];
        $this->recomputeConfig();
    }

    private function recomputeConfig(): void {
        $sourceKey    = (($p = strpos($this->name, ':')) !== false) ? substr($this->name, 0, $p) : $this->name;
        $sourceConfig = self::sources()[$sourceKey]['config'] ?? [];

        $this->config = Main::merge(static::config(), $sourceConfig, self::directivesFor($this->file), $this->parentBundle, $this->override);

        $this->bundle = Main::dotGet($this->config, 'cascade', false)
            ? Main::merge($this->parentBundle, $this->override)
            : [];
    }

    public static function __callStatic(string $name, array $args) {
        // До проверки имени: слушатель может отдать вызов под своим (незарегистрированным) именем
        // зарегистрированному источнику, поправив аргументы.
        if (!in_array($name, self::RESERVED, true))
            self::fire('source_resolve', $name, $args);

        if (in_array($name, self::RESERVED, true) || !isset(self::sources()[$name]))
            throw new \BadMethodCallException("Method ".__CLASS__."::{$name}() not found");

        if (isset(self::sources()[$name]['file']))
            return self::template($name, ...$args);

        $view = (string)array_shift($args);

        self::fire('source_call', $name, $view);

        return self::template($name.'/'.$view, ...$args);
    }

    public static function template(string $path, ...$args): self {
        $path  = trim(str_replace('\\', '/', $path), '/');
        $slash = strpos($path, '/');
        $key   = $slash === false ? $path : substr($path, 0, $slash);
        $view  = $slash === false ? ''    : substr($path, $slash + 1);

        $sources = self::sources();
        if ($key === '' || !isset($sources[$key]))
            throw new \RuntimeException(__CLASS__.": source '{$key}' not found");

        if (isset($args[0]) && !is_array($args[0])) {
            $props    = [];
            $children = $args[0];
        } else {
            $props    = (array)($args[0] ?? []);
            $children = $args[1] ?? null;
        }

        $normalized = [];
        foreach (Main::dotFlatten($props) as $k => $value)
            Main::dotSet($normalized, $k, $value);

        $source = $sources[$key];

        if (isset($source['file'])) {
            if ($view !== '')
                throw new \RuntimeException(__CLASS__.": source '{$key}' points to a file and takes no sub-view ('{$path}')");
            $file = $source['file'];
            $name = $key;
        } else {
            if ($view === '')
                throw new \RuntimeException(__CLASS__.": empty view path in '{$path}'");

            // Файл ищется один раз за запрос: память сбрасывается вместе с картой источников.
            $file = self::$files[$path] ?? null;
            foreach ($file === null ? $source['ext'] : [] as $ext) {
                foreach ([
                    "{$source['dir']}/{$view}.{$ext}",
                    "{$source['dir']}/{$view}/index.{$ext}",
                ] as $candidate) {
                    $candidate = Main::preparePath($candidate, 0, true);
                    if (is_file($candidate) && !self::isExcluded($candidate)) { $file = $candidate; break 2; }
                }
            }
            if ($file === null)
                throw new \RuntimeException(__CLASS__.": view '{$view}' not found in {$source['dir']}");

            self::$files[$path] = $file;
            $name = $key.':'.$view;
        }

        $instance = new self($name, $file, $normalized, $children);
        $instance->auto_echo = !empty(self::$frames);

        return $instance;
    }

    private static function sources(): array {
        if (self::$sources !== null) return self::$sources;

        self::buildExcludes();

        $defaultExt = self::extList(static::config('extension'), ['php']);
        $map        = [];

        $add = static function (string $name, $spec) use (&$map, $defaultExt): void {
            if ($name === '' || in_array($name, self::RESERVED, true))
                throw new \LogicException(__CLASS__.": source '{$name}' collides with a reserved method");

            if (is_array($spec)) {
                $dir      = (string)($spec['path'] ?? '');
                $override = $spec;
                unset($override['path']);
            } else {
                $dir      = (string)$spec;
                $override = [];
            }

            if ($dir === '') return;

            $abs = Main::preparePath($dir);
            if (isset(self::$excludes['names'][$name]) || self::isExcluded($abs)) return;

            if (is_file($abs)) {
                $map[$name] = ['file' => $abs, 'config' => $override];
                return;
            }

            $map[$name] = [
                'dir'    => $abs,
                'ext'    => self::extList($override['extension'] ?? null, $defaultExt),
                'config' => $override,
            ];
        };

        $source = static::config('source');

        if (is_string($source) && $source !== '') {
            foreach (glob(Main::preparePath($source).'/*', GLOB_ONLYDIR) ?: [] as $dir)
                $add(basename($dir), $dir);
        } elseif (is_array($source)) {
            foreach ($source as $name => $spec)
                $add((string)$name, $spec);
        }

        return self::$sources = $map;
    }

    private static function buildExcludes(): void {
        if (self::$excludes !== null) return;

        $raw = static::config('exclude');
        $raw = is_array($raw) ? $raw : (($raw === '' || $raw === null) ? [] : [$raw]);

        $names = $prefixes = [];
        foreach ($raw as $e) {
            $e = (string)$e;
            if ($e === '') continue;
            if (strpbrk($e, '/~\\') !== false) $prefixes[] = Main::preparePath($e);
            else                               $names[$e]  = true;
        }

        self::$excludes = ['names' => $names, 'prefixes' => $prefixes];
    }

    private static function isExcluded(string $absPath): bool {
        if (self::$excludes === null) self::buildExcludes();
        foreach (self::$excludes['prefixes'] as $p)
            if ($absPath === $p || strncmp($absPath, $p.'/', strlen($p) + 1) === 0)
                return true;
        return false;
    }

    public static function setConfig($key = [], $value = null): void {
        $flat = is_string($key) ? [$key => $value] : Main::dotFlatten((array)$key);

        $structural = [];
        foreach ($flat as $k => $v) {
            $root = ($p = strpos($k, '.')) !== false ? substr($k, 0, $p) : $k;
            if (!in_array($root, self::STRUCTURAL, true)) continue;

            $structural[$k] = $v;
            unset($flat[$k]);
        }

        // Карта источников общая для всех узлов: такие ключи не зависят от места вызова.
        if ($structural) {
            self::$sources  = null;
            self::$excludes = null;
            self::$files    = [];
            foreach ($structural as $k => $v) $structural[$k] = self::anchorPaths($k, $v);
            self::traitSetConfig($structural);
        }

        if (!$flat) return;

        if (self::$frames) {
            $config = [];
            foreach ($flat as $k => $v) Main::dotSet($config, $k, $v);

            $i = array_key_last(self::$frames);
            self::$frames[$i]['directives'] = Main::merge(self::$frames[$i]['directives'] ?? [], $config);
            return;
        }

        self::traitSetConfig($flat);
    }

    // Карта источников строится при первом обращении к шаблону, когда файла с вызовом setConfig()
    // в стеке уже нет, поэтому относительные пути привязываются к его каталогу сразу.
    private static function anchorPaths(string $key, $value) {
        $anchor = static fn($path) => is_string($path) && $path !== '' && $path[0] !== '/' && $path[0] !== '~'
            ? Main::preparePath($path)
            : $path;

        $parts = explode('.', $key);

        if ($parts[0] === 'exclude') {
            // Без слеша это имя источника, а не путь (см. buildExcludes()).
            $exclude = static fn($e) => is_string($e) && strpbrk($e, '/~\\') !== false ? $anchor($e) : $e;

            return is_array($value) ? array_map($exclude, $value) : $exclude($value);
        }

        if ($parts[0] !== 'source') return $value;

        $spec = static function ($spec) use ($anchor) {
            if (!is_array($spec)) return $anchor($spec);
            if (isset($spec['path'])) $spec['path'] = $anchor($spec['path']);
            return $spec;
        };

        switch (count($parts)) {
            case 1:  return is_array($value) ? array_map($spec, $value) : $anchor($value);
            case 2:  return $spec($value);
            case 3:  return $parts[2] === 'path' ? $anchor($value) : $value;
            default: return $value;
        }
    }

    public function cache($mode = true): self {
        return $this->applyOverride(['cache' => ['use' => $mode]]);
    }

    public function cascade(bool $on = true): self {
        return $this->applyOverride(['cascade' => $on]);
    }

    private function applyOverride(array $override): self {
        if ($this->rendered)
            throw new \LogicException(__CLASS__.': cache toggles must be called before render');
        $this->override = Main::merge($this->override, $override);
        $this->recomputeConfig();
        return $this;
    }

    private function output(): string {
        self::bootContributors();

        $top = empty(self::$frames);

        if ($top) self::fire('render_open');

        try {
            $mode   = Main::dotGet($this->config, 'cache.use', false);
            $cached = !$this->isLive() && ($mode === true || $mode === 'full') && self::isSerializable($this->children);

            if ($top) {
                $html = $cached ? $this->renderComposedRoot() : $this->build();
            } elseif ($cached) {
                $html = $this->renderCachedSkeleton();
            } else {
                if (self::$compose !== null) self::$compose['composable'] = false;
                $html = $this->build();
            }

            if (!$top) return $html;

            self::fire('render_finalize', $html);

            return $html;
        } finally {
            if ($top) self::fire('render_close');
        }
    }

    private function isLive(): bool {
        return ($this->live || self::liveScope()) && !$this->explicitlyCached();
    }

    private static function liveScope(): bool {
        return self::$frames && !empty(self::$frames[array_key_last(self::$frames)]['live']);
    }

    // Кеш, включённый самим узлом, вызовом или каскадом. Значения по умолчанию (глобальное,
    // источника) живой регион перекрывает: они не говорят, что вывод можно хранить.
    private function explicitlyCached(): bool {
        $mode = Main::dotGet($this->config, 'cache.use', false);
        if ($mode !== true && $mode !== 'full') return false;

        foreach ([$this->override, $this->parentBundle, self::directivesFor($this->file)] as $layer)
            if (Main::dotGet($layer, 'cache.use', self::ABSENT) !== self::ABSENT) return true;

        return false;
    }

    private static function store(CacheManager $cache, $data, string $file = '', array $meta = []): bool {
        try {
            $cache->set($data, -1, $file, $meta);
            return true;
        } catch (\Throwable $e) {
            static $reported = false;
            if (!$reported) {
                $reported = true;
                error_log(__CLASS__.': cache write failed, rendering without cache: '.$e->getMessage());
            }
            return false;
        }
    }

    private function cacheHandle(): CacheManager {
        $keyParts = [];
        self::fire('cache_key', $keyParts);

        $key = [
            'c' => __CLASS__,
            'n' => $this->name,
            'p' => $this->props,
            'k' => $this->keyExtra(),
            'x' => $keyParts,
        ];
        if ($this->children !== null) $key['ch'] = $this->children;

        return CacheManager::make($key, [
            'driver' => (string) Main::dotGet($this->config, 'cache.driver', 'filesystem'),
            'dir'    => (string) Main::dotGet($this->config, 'cache.dir', ''),
            'ttl'    => -1,
        ]);
    }

    private function keyExtra() {
        if ($this->keyExtra === self::ABSENT)
            $this->keyExtra = self::resolveKeyExtra(Main::dotGet($this->config, 'cache.key', null));

        return $this->keyExtra;
    }

    private static function resolveKeyExtra($value) {
        if ($value instanceof \Closure || (is_callable($value) && !is_string($value) && !is_array($value)))
            return self::resolveKeyExtra($value());

        if (is_array($value))
            return array_map([self::class, 'resolveKeyExtra'], $value);

        return $value;
    }

    private static function directiveCache(): CacheManager {
        return CacheManager::make([__CLASS__, '__directives'], [
            'driver' => (string) static::config('cache.driver'),
            'dir'    => (string) static::config('cache.dir'),
            'ttl'    => -1,
        ]);
    }

    private static function directiveRegistry(): array {
        if (self::$directives !== null) return self::$directives;
        $data = self::directiveCache()->get();
        return self::$directives = is_array($data) ? $data : [];
    }

    private static function directivesFor(string $file): array {
        if (array_key_exists($file, self::$directiveLayer)) return self::$directiveLayer[$file];

        $entry = self::directiveRegistry()[$file] ?? null;
        $valid = is_array($entry)
            && is_array($entry['config'] ?? null)
            && (int)($entry['stamp'] ?? -1) === (is_file($file) ? (int) filemtime($file) : 0);

        return self::$directiveLayer[$file] = $valid ? $entry['config'] : [];
    }

    private static function storeDirectives(string $file, array $config): void {
        $registry = self::directiveRegistry();
        $existing = $registry[$file] ?? null;

        if (!$config && $existing === null) { self::$directiveLayer[$file] = []; return; }

        $stamp = is_file($file) ? (int) filemtime($file) : 0;
        if (is_array($existing)
            && (int)($existing['stamp'] ?? -1) === $stamp
            && Main::hash($existing['config'] ?? null) === Main::hash($config)
        ) { self::$directiveLayer[$file] = $config; return; }

        if ($config) $registry[$file] = ['stamp' => $stamp, 'config' => $config];
        else         unset($registry[$file]);

        self::$directives = $registry;
        self::$directiveLayer[$file] = $config;
        self::store(self::directiveCache(), $registry);
    }

    private function renderComposedRoot(): string {
        $cache = $this->cacheHandle();

        $cmeta = $cache->getMeta('composed');
        if (is_array($cmeta['deps'] ?? null)
            && ($cmeta['stamp'] ?? null) === self::depStamp($cmeta['deps'])
            && $this->composedReadsValid($cmeta)
        ) {
            $html = $cache->get('composed');
            if ($html !== null) {
                $contrib = (array)($cmeta['contrib'] ?? []);
                self::fire('cache_replay', $contrib);

                foreach ((array)($cmeta['sets'] ?? []) as $k => $v)
                    Main::dotSet(self::$globals, $k, $v);
                return (string) $html;
            }
        }

        $prev = self::$compose;
        self::$compose = ['composable' => true, 'descendants' => [], 'deps' => [], 'sets' => [], 'contrib' => []];
        try {
            $assembled = $this->renderCachedSkeleton();
            $c = self::$compose;
        } finally {
            self::$compose = $prev;
        }

        if (!empty($c['composable'])) {
            $deps = array_keys($c['deps']);
            self::store($cache, $assembled, 'composed', [
                'stamp'       => self::depStamp($deps),
                'deps'        => $deps,
                'descendants' => $c['descendants'],
                'sets'        => $c['sets'],
                'contrib'     => $c['contrib'],
            ]);
        }

        return $assembled;
    }

    private function composedReadsValid(array $cmeta): bool {
        $descendants = $cmeta['descendants'] ?? null;
        if (!is_array($descendants)) return false;

        $savedGlobals = self::$globals;
        self::$frames[] = [
            'props'    => $this->props,
            'children' => null,
            'name'     => $this->name,
            'bundle'   => [],
            'file'     => $this->file,
        ];
        foreach ((array)($cmeta['sets'] ?? []) as $k => $v)
            Main::dotSet(self::$globals, $k, $v);

        try {
            foreach ($descendants as $d)
                if (!self::readsValid((array)($d['reads_keys'] ?? []), (string)($d['reads_stamp'] ?? '')))
                    return false;
            return true;
        } finally {
            array_pop(self::$frames);
            self::$globals = $savedGlobals;
        }
    }

    private static function composeCollect(array $deps, array $readsKeys, string $readsStamp, array $sets, array $contrib): void {
        if (self::$compose === null) return;

        self::$compose['descendants'][] = [
            'reads_keys'  => $readsKeys,
            'reads_stamp' => $readsStamp,
        ];
        foreach ($deps as $f)         self::$compose['deps'][$f]  = true;
        foreach ($sets as $k => $v)   self::$compose['sets'][$k]  = $v;

        self::fire('compose_collect', $contrib);

        foreach ($contrib as $name => $slot) {
            if ($slot === null) continue;

            $prev = self::$compose['contrib'][$name] ?? null;
            self::$compose['contrib'][$name] = $prev === null
                ? $slot
                : array_merge((array) $prev, (array) $slot);
        }
    }

    private function build(): string {
        if (count(self::$frames) >= self::MAX_DEPTH)
            throw new \RuntimeException(__CLASS__.": render depth exceeded at '{$this->name}'");

        if (self::$boundaries)
            self::$boundaries[array_key_last(self::$boundaries)]['deps'][$this->file] = true;

        $live = $this->isLive();
        $id   = ++self::$frameSeq;

        self::$frames[] = [
            'id'         => $id,
            'owner'      => $this->owner,
            'props'      => $this->props,
            'children'   => $this->children,
            'name'       => $this->name,
            'bundle'     => $this->bundle,
            'file'       => $this->file,
            'directives' => [],
            'live'       => $live,
        ];
        self::$scopes[] = $id;

        ob_start();

        try {
            (static function ($__file) { require $__file; })($this->file);
        } finally {
            $html  = ob_get_clean();
            $frame = array_pop(self::$frames);
            array_pop(self::$scopes);
        }

        if (!empty($frame['directives'])) {
            self::storeDirectives($this->file, $frame['directives']);
            $this->recomputeConfig();

            if (self::$boundaries) {
                $mode    = Main::dotGet($this->config, 'cache.use', false);
                $touched = Main::dotGet($frame['directives'], 'cache.use', self::ABSENT) !== self::ABSENT;
                if ($touched && $mode !== true && $mode !== 'full')
                    self::$boundaries[array_key_last(self::$boundaries)]['poisoned'] = true;
            }
        }

        return $html;
    }

    private static function isSerializable($value): bool {
        try {
            \serialize($value);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function renderCachedSkeleton(): string {
        $cache = $this->cacheHandle();

        $meta      = $cache->getMeta();
        $deps      = $meta['deps'] ?? null;
        $skeleton  = null;
        $payload   = null;
        $fromCache = false;

        if (is_array($deps)
            && ($meta['stamp'] ?? null) === self::depStamp($deps)
            && self::readsValid($meta['reads_keys'] ?? [], $meta['reads_stamp'] ?? '')
        ) {
            $cached = $cache->get();
            if ($cached !== null) {
                $skeleton  = (string) $cached;
                $payload   = is_string($meta['payload'] ?? null) ? $meta['payload'] : '';
                $fromCache = true;
            }
        }

        if ($fromCache) {
            $nodeDeps       = is_array($deps) ? $deps : [];
            $nodeReadsKeys  = (array)($meta['reads_keys'] ?? []);
            $nodeReadsStamp = (string)($meta['reads_stamp'] ?? '');
        }

        if ($skeleton === null) {
            self::$boundaries[] = [
                'deps'     => [],
                'holes'    => [],
                'salt'     => Main::uuid(),
                'n'        => 0,
                'mode'     => Main::dotGet($this->config, 'cache.use', false),
                'reads'    => [],
                'sets'     => [],
                'base'     => count(self::$frames),
                'poisoned' => false,
            ];
            
            self::fire('cache_open');

            try {
                $skeleton = $this->build();
            } finally {
                $contrib   = [];
                $extraDeps = [];
                self::fire('cache_close', $extraDeps, $contrib);

                $b = array_pop(self::$boundaries);
            }

            $holes    = $b['holes'];
            $reads    = $b['reads'];
            $sets     = $b['sets'];
            $poisoned = !empty($b['poisoned']);

            if (!$poisoned) {
                try {
                    $stored = array_map(static function (array $hole): array {
                        unset($hole['seq'], $hole['live']);
                        return $hole;
                    }, $holes);

                    $payload = base64_encode(\serialize(['holes' => $stored, 'sets' => $sets, 'contrib' => $contrib]));
                } catch (\Throwable $e) {
                    $poisoned = true;
                }
            }

            if ($poisoned) {
                if (self::$compose !== null) self::$compose['composable'] = false;
                return $this->fillHoles($skeleton, $holes, $sets);
            }

            $files = array_values(array_unique(array_merge(array_keys($b['deps']), $extraDeps)));
            self::store($cache, $skeleton, '', [
                'stamp'       => self::depStamp($files),
                'deps'        => $files,
                'payload'     => $payload,
                'reads_keys'  => array_keys($reads),
                'reads_stamp' => Main::hash($reads),
            ]);

            $nodeDeps       = $files;
            $nodeReadsKeys  = array_keys($reads);
            $nodeReadsStamp = Main::hash($reads);
        }

        if ($payload === null || $payload === '') {
            $holes = $sets = $contrib = [];
        } else {
            $data    = \unserialize((string) base64_decode($payload), ['allowed_classes' => true]);
            $holes   = is_array($data['holes']   ?? null) ? $data['holes']   : [];
            $sets    = is_array($data['sets']    ?? null) ? $data['sets']    : [];
            $contrib = is_array($data['contrib'] ?? null) ? $data['contrib'] : [];

            if ($fromCache)
                self::fire('cache_replay', $contrib);
        }

        self::composeCollect($nodeDeps ?? [], $nodeReadsKeys ?? [], $nodeReadsStamp ?? '', $sets, $contrib);

        return $this->fillHoles($skeleton, $holes, $sets);
    }

    private function fillHoles(string $skeleton, array $holes, array $sets): string {
        foreach ($sets as $k => $v)
            Main::dotSet(self::$globals, $k, $v);

        if (!$holes) return $skeleton;

        if (count(self::$frames) >= self::MAX_DEPTH)
            throw new \RuntimeException(__CLASS__.": render depth exceeded at '{$this->name}'");

        self::$frames[] = [
            'props'    => $this->props,
            'children' => $this->children,
            'name'     => $this->name,
            'bundle'   => $this->bundle,
            'file'     => $this->file,
        ];

        $map = [];

        try {
            foreach ($holes as $token => $d) {
                $child = new self($d['name'], $d['file'], $d['props'], $d['children'] ?? null);
                $child->override = (array)($d['override'] ?? []);
                $child->live     = !empty($d['live']);
                $child->recomputeConfig();

                $slots = (array)($d['slots'] ?? []);
                self::fire('slot_enter', $slots);

                try {
                    $map[$token] = $child->output();
                } finally {
                    self::fire('slot_leave');
                }
            }
        } finally {
            array_pop(self::$frames);
        }

        return strtr($skeleton, $map);
    }

    private static function depStamp(array $files): string {
        clearstatcache();

        $stamps = [];
        foreach ($files as $f)
            $stamps[$f] = file_exists($f) ? (int) filemtime($f) : 0;

        return Main::hash($stamps);
    }

    private static function readsValid(array $keys, string $stamp): bool {
        if (!$keys) return true;

        $sentinel = self::sentinel();
        $current  = [];

        foreach ($keys as $key) {
            $value = $sentinel;
            for ($i = count(self::$frames) - 1; $i >= 0; $i--) {
                $v = Main::dotGet(self::$frames[$i]['props'], $key, $sentinel);
                if ($v !== $sentinel) { $value = $v; break; }
            }
            if ($value === $sentinel)
                $value = Main::dotGet(self::$globals, $key, $sentinel);
            $current[$key] = $value === $sentinel ? self::ABSENT : $value;
        }

        return Main::hash($current) === $stamp;
    }

    public function __toString(): string {
        if ($this->rendered) return '';
        $this->rendered = true;

        if (self::$boundaries) {
            $i = array_key_last(self::$boundaries);

            if (self::$boundaries[$i]['mode'] === 'full' || Main::dotGet($this->config, 'cache.use', false) === 'inline') {
                // Граница уже травлена живым предком: явно кешируемому потомку нужна своя.
                if (self::liveScope() && $this->explicitlyCached())
                    return $this->output();

                if (!self::isSerializable($this->props))
                    self::$boundaries[$i]['poisoned'] = true;
                return $this->build();
            }

            if (self::isSerializable([$this->props, $this->children])) {
                $token = '<!--VH:'.self::$boundaries[$i]['salt'].':'.(self::$boundaries[$i]['n']++).'-->';
                self::$boundaries[$i]['holes'][$token] = [
                    'name'     => $this->name,
                    'file'     => $this->file,
                    'props'    => $this->props,
                    'children' => $this->children,
                    'override' => $this->override,
                    'seq'      => self::$frameSeq,
                    'live'     => self::liveScope(),
                ];
                $slots = [];
                self::fire('slot_reserve', $slots);
                self::$boundaries[$i]['holes'][$token]['slots'] = $slots;
                return $token;
            }

            if (self::isSerializable($this->props)) {
                return $this->build();
            }

            self::$boundaries[$i]['poisoned'] = true;
            return $this->build();
        }

        return $this->output();
    }

    public function __destruct() {
        if ($this->auto_echo && !$this->rendered) echo $this->__toString();
    }

    public static function get(string $key, $default = null) {
        $sentinel = self::sentinel();
        $foundAt  = null;
        $value    = $sentinel;

        for ($i = count(self::$frames) - 1; $i >= 0; $i--) {
            $v = Main::dotGet(self::$frames[$i]['props'], $key, $sentinel);
            if ($v !== $sentinel) { $value = $v; $foundAt = $i; break; }
        }
        if ($value === $sentinel)
            $value = Main::dotGet(self::$globals, $key, $sentinel);

        if (self::$boundaries) {
            $b    = array_key_last(self::$boundaries);
            $base = self::$boundaries[$b]['base'];
            if (($foundAt === null || $foundAt < $base) && !array_key_exists($key, self::$boundaries[$b]['sets']))
                self::$boundaries[$b]['reads'][$key] = ($value === $sentinel ? self::ABSENT : $value);
        }

        return $value === $sentinel ? $default : $value;
    }

    public static function prop(string $key, $default = null) {
        $at = self::scopeIndex();
        if ($at === null) return $default;

        $sentinel = self::sentinel();
        $value    = Main::dotGet(self::$frames[$at]['props'], $key, $sentinel);

        return $value === $sentinel ? $default : $value;
    }

    public static function props(array $defaults = [], &$rest = null): array {
        $at       = self::scopeIndex();
        $own      = $at === null ? [] : self::$frames[$at]['props'];
        $props    = $own;
        $known    = [];
        $sentinel = self::sentinel();

        foreach (Main::dotFlatten($defaults) as $path => $value) {
            $known[explode('.', $path, 2)[0]] = true;
            if (Main::dotGet($own, $path, $sentinel) === $sentinel)
                Main::dotSet($props, $path, $value);
        }

        $rest = array_diff_key($own, $known);

        return $props;
    }

    public static function hasSlot(string $name = 'default'): bool {
        $at = self::scopeIndex();
        if ($at === null) return false;

        $children = self::$frames[$at]['children'];

        if ($name === 'default' && is_callable($children)) return true;

        return is_array($children) && isset($children[$name]);
    }

    private static function scopeIndex(): ?int {
        if (!self::$scopes) return null;

        $id = self::$scopes[array_key_last(self::$scopes)];
        if ($id === null) return null;

        for ($i = count(self::$frames) - 1; $i >= 0; $i--)
            if ((self::$frames[$i]['id'] ?? null) === $id) return $i;

        return null;
    }

    public static function name(?int $i = null): string {
        $idx = self::frameIndex($i);
        if ($idx === null) return '';
        $name = self::$frames[$idx]['name'];
        $pos  = strpos($name, ':');
        return $pos === false ? $name : substr($name, $pos + 1);
    }

    public static function path(?int $i = null): string {
        $idx = self::frameIndex($i);
        if ($idx === null) return '';
        $file = self::$frames[$idx]['file'] ?? '';
        return $file === '' ? '' : (string) preg_replace('/\.[^.\/\\\\]+$/', '', $file);
    }

    public static function deep(): int {
        return max(0, count(self::$frames) - 1);
    }

    private static function frameIndex(?int $i): ?int {
        $count = count(self::$frames);
        if ($count === 0) return null;
        if ($i === null)  return 0;
        $idx = $count - 1 - $i;
        return ($idx < 0 || $idx >= $count) ? null : $idx;
    }

    public static function set($key, $value = null): void {
        foreach (Main::dotFlatten(is_array($key) ? $key : [$key => $value]) as $path => $v) {
            Main::dotSet(self::$globals, $path, $v);
            if (self::$boundaries)
                self::$boundaries[array_key_last(self::$boundaries)]['sets'][$path] = $v;
        }
    }

    public static function slot(...$args): void {
        if (empty(self::$frames))
            throw new \LogicException(__CLASS__.'::slot() called outside of a render');

        $name     = null;
        $defaults = [];

        if (isset($args[0]) && is_string($args[0])) {
            $name     = $args[0];
            $defaults = (array)($args[1] ?? []);
        } elseif (isset($args[0]) && is_array($args[0])) {
            $defaults = $args[0];
        }

        $at = self::scopeIndex();
        if ($at === null)
            throw new \LogicException(__CLASS__.'::slot() called from a slot of a view created outside of a render');

        $sentinel = self::sentinel();

        foreach (Main::dotFlatten($defaults) as $path => $value)
            if (self::get($path, $sentinel) === $sentinel)
                Main::dotSet(self::$frames[$at]['props'], $path, $value);

        $children = self::$frames[$at]['children'];

        self::$scopes[] = self::$frames[$at]['owner'];

        try {
            if ($name === null) {
                if (is_callable($children))
                    $children();
                elseif (is_array($children) && isset($children['default']))
                    $children['default']();
            } elseif (is_array($children) && isset($children[$name])) {
                $children[$name]();
            }
        } finally {
            array_pop(self::$scopes);
        }
    }

    public static function live(): void {
        $from = PHP_INT_MAX;

        if (self::$frames) {
            $top = array_key_last(self::$frames);
            self::$frames[$top]['live'] = true;
            $from = self::$frames[$top]['id'] ?? 0;
        }

        foreach (array_keys(self::$boundaries) as $i) {
            self::$boundaries[$i]['poisoned'] = true;

            // Дыры, созданные с начала этого узла: его потомки, а не соседи.
            foreach (self::$boundaries[$i]['holes'] as $token => $hole)
                if (($hole['seq'] ?? 0) >= $from)
                    self::$boundaries[$i]['holes'][$token]['live'] = true;
        }

        if (self::$compose !== null) self::$compose['composable'] = false;
    }

    public static function capture(callable $fn): string {
        ob_start();
        try {
            $fn();
        } finally {
            $html = ob_get_clean();
        }
        return $html;
    }

    private static function extList($value, array $fallback): array {
        if ($value === null || $value === '' || $value === []) return $fallback;

        $list = [];
        foreach (is_array($value) ? $value : [$value] as $e) {
            $e = ltrim((string)$e, '.');
            if ($e !== '') $list[] = $e;
        }

        return $list ?: $fallback;
    }

    private static function sentinel(): object {
        static $s = null;
        if ($s === null) $s = new \stdClass();
        return $s;
    }
}
