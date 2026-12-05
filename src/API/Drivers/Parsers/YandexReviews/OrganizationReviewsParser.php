<?php

namespace ST_system\API\Drivers\Parsers\YandexReviews;

use ST_system\API\Drivers\Parsers\DefaultParser;
use ST_system\HTTP\WebClient;

final class OrganizationReviewsParser extends DefaultParser {

    private const RANKINGS = ['by_relevance_org', 'by_time', 'by_rating_asc', 'by_rating_desc'];
    private const PAGE_SIZE = 50;

    /** Признаки страницы капчи: адрес /showcaptcha, форма /checkcaptcha, разметка SmartCaptcha. */
    private const CAPTCHA_PATTERN = '~/(?:show|check)captcha|CheckboxCaptcha|AdvancedCaptcha~i';

    /** @var callable|null fn(array $pageReviews, int $page): bool - true останавливает загрузку следующих страниц */
    private $stopWhen = null;

    /**
     * Условие остановки сбора страниц: вызывается после каждой загруженной страницы по порядку.
     * Нужно для дозагрузки только нового: сортировка by_time и остановка на уже известном отзыве.
     * Действует на последующие fetch(), null снимает.
     */
    public function stopWhen(?callable $fn): self {
        $this->stopWhen = $fn;
        return $this;
    }

    protected static function getDefaultConfig(): array {
        return array_merge(parent::getDefaultConfig(), [
            'delay'           => 3000,
            'api'             => true,
            'base_url'        => 'https://yandex.ru',
            'max_pages'       => 0,
            'timeout'         => 15.0,
            'connect_timeout' => 5.0,
            'http_cache'      => false,
        ]);
    }

    protected function __init(): void {
        parent::__init();

        $explicitPage = false;
        $cookies      = [];

        $this->on('before_fetch', function($input) use (&$explicitPage, &$cookies) {
            $cookies = [];

            if (!is_array($input) || $input === [] || \ST_system\Main::arrayIsList($input))
                throw new \InvalidArgumentException("YandexReviews: fetch() принимает ассоциативный массив ['organization_id' => ...]");

            if (!isset($input['organization_id']) || !is_scalar($input['organization_id']) || $input['organization_id'] === '')
                throw new \InvalidArgumentException("YandexReviews: 'organization_id' обязателен и должен быть скалярным значением");

            if (!preg_match('/^\d+$/', (string)$input['organization_id']))
                throw new \InvalidArgumentException("YandexReviews: 'organization_id' должен состоять из цифр");

            if (isset($input['slug']) && (!is_scalar($input['slug']) || !preg_match('/^[^\/?#\s]+$/u', (string)$input['slug'])))
                throw new \InvalidArgumentException("YandexReviews: некорректный 'slug'");

            if (isset($input['ranking']) && !in_array($input['ranking'], self::RANKINGS, true))
                throw new \InvalidArgumentException("YandexReviews: 'ranking' должен быть одним из: " . implode(', ', self::RANKINGS));

            if (isset($input['page']) && (!is_numeric($input['page']) || (int)$input['page'] < 1))
                throw new \InvalidArgumentException("YandexReviews: 'page' должен быть целым числом >= 1");

            $explicitPage = isset($input['page']);
        });

        $this->on('before_fetch_one', function(&$input) {
            $input['page']    = (int)($input['page'] ?? 1);
            $input['ranking'] = $input['ranking'] ?? self::RANKINGS[0];
        });

        $this->on('after_response', function(&$data, &$response) use (&$cookies) {
            self::assertPage($response, $data['url']);
            $cookies[$data['url']] = self::cookieHeader((array)($response['headers']['set-cookie'] ?? []));
        });

        $this->on('after_fetch_one', function(&$one) use (&$explicitPage, &$cookies) {
            $one = $this->assemble($one['input'], $one['data'], $cookies[$one['input']['url']] ?? '', $explicitPage);
        });

        $this->on('after_fetch', function(&$results) {
            $results = $results[0] ?? [];
        });
    }

    /** Slug организации в адресе не нужен: Яндекс отдаёт ту же страницу по одному id. */
    protected function getTemplate(): string {
        return self::baseUrl() . '/maps/org/{organization_id}/reviews/?page={page}';
    }

    protected function getSchema(): array {
        $text = fn($n) => $n ? trim($n->textContent) : null;

        return [
            'state' => [
                '@xpath'   => '//script[contains(concat(" ",normalize-space(@class)," ")," state-view ")]',
                '@array'   => false,
                '@extract' => fn($n) => $n ? self::compactState(json_decode(self::decodeEntities($n->textContent), true)) : null,
            ],
            'dom' => [
                '@xpath'   => '//div[@itemprop="review"]',
                '@extract' => [
                    'author' => [
                        '@xpath'   => '//*[@itemprop="author"]//*[@itemprop="name"]',
                        '@array'   => false,
                        '@extract' => $text,
                    ],
                    'author_url' => [
                        '@xpath'   => '//a[contains(@class,"business-review-view__link")]/@href',
                        '@array'   => false,
                        '@extract' => fn($n) => $n ? $n->nodeValue : null,
                    ],
                    'avatar' => [
                        '@xpath'   => '//*[@itemprop="author"]/meta[@itemprop="image"]/@content',
                        '@array'   => false,
                        '@extract' => fn($n) => $n ? $n->nodeValue : null,
                    ],
                    'level' => [
                        '@xpath'   => '//div[contains(@class,"business-review-view__author-caption")]',
                        '@array'   => false,
                        '@extract' => $text,
                    ],
                    'rating' => [
                        '@xpath'   => '//meta[@itemprop="ratingValue"]/@content',
                        '@array'   => false,
                        '@extract' => fn($n) => $n ? (float)$n->nodeValue : null,
                    ],
                    'date' => [
                        '@xpath'   => '//meta[@itemprop="datePublished"]/@content',
                        '@array'   => false,
                        '@extract' => fn($n) => $n ? $n->nodeValue : null,
                    ],
                    'text' => [
                        '@xpath'   => '//*[contains(@class,"spoiler-view__text-container")]',
                        '@array'   => false,
                        '@extract' => $text,
                    ],
                ],
            ],
        ];
    }

    private static function baseUrl(): string {
        return rtrim((string)static::config('base_url'), '/');
    }

    /**
     * Ответ страницы - это страница организации, а не капча и не ошибка. Капчу Яндекс отдаёт со
     * статусом 200 (после редиректа на /showcaptcha), поэтому статуса недостаточно.
     */
    private static function assertPage(array $response, string $url): void {
        $status    = (int)($response['status'] ?? 0);
        $effective = (string)($response['effective_url'] ?? $url);
        $body      = $response['body'] ?? null;

        if (preg_match(self::CAPTCHA_PATTERN, $effective) || (is_string($body) && preg_match(self::CAPTCHA_PATTERN, $body)))
            throw new \RuntimeException("YandexReviews: Яндекс показал капчу вместо '{$url}' - запросы с этого адреса временно ограничены");

        if ($status === 429)
            throw new \RuntimeException("YandexReviews: Яндекс ограничил частоту запросов (HTTP 429) на '{$url}'");

        if ($status >= 400)
            throw new \RuntimeException("YandexReviews: '{$url}' ответил HTTP {$status}");
    }

    /** Ни state-view, ни microdata: страница не та (вёрстка изменилась или подменена). */
    private static function assertHasData(array $data, string $url): void {
        if (($data['state'] ?? null) === null && empty($data['dom']))
            throw new \RuntimeException("YandexReviews: на странице '{$url}' нет данных отзывов - вёрстка Яндекса изменилась или ответ подменён");
    }

    /** Загрузчик DOM кодирует не-ASCII числовыми сущностями, а внутри <script> они не раскрываются. */
    private static function decodeEntities(string $s): string {
        return preg_replace_callback('/&#(\d+);/', fn($m) => mb_chr((int)$m[1], 'UTF-8'), $s);
    }

    /** Оставляет из state-view только нужное: сам JSON страницы весит сотни килобайт. */
    private static function compactState($state): ?array {
        $item = $state['stack'][0]['results']['items'][0] ?? null;
        if (!is_array($item)) return null;

        $results = $item['reviewResults'] ?? [];

        return [
            'csrf'         => $state['config']['csrfToken'] ?? null,
            'session'      => $state['config']['counters']['analytics']['sessionId'] ?? null,
            'req'          => $item['requestId'] ?? null,
            'organization' => [
                'id'      => $item['id'] ?? null,
                'slug'    => $item['seoname'] ?? null,
                'title'   => $item['title'] ?? null,
                'address' => $item['fullAddress'] ?? null,
                'rating'       => $item['ratingData']['ratingValue'] ?? null,
                'rating_count' => $item['ratingData']['ratingCount'] ?? null,
                'reviews_count' => $item['ratingData']['reviewCount'] ?? null,
            ],
            'params'  => $results['params']  ?? [],
            'reviews' => $results['reviews'] ?? [],
            'tags'    => $results['tags']    ?? [],
            'aspects' => array_map([self::class, 'normalizeAspect'], array_values(array_filter((array)($results['aspects'] ?? []), 'is_array'))),
        ];
    }

    /** Аспект без фото и служебных полей. Доля положительных на Яндексе - positive / (positive + negative). */
    private static function normalizeAspect(array $a): array {
        return [
            'text'     => isset($a['text']) ? (string)$a['text'] : null,
            'count'    => (int)($a['count'] ?? 0),
            'positive' => (int)($a['positive'] ?? 0),
            'neutral'  => (int)($a['neutral'] ?? 0),
            'negative' => (int)($a['negative'] ?? 0),
        ];
    }

    private function assemble(array $input, array $data, string $cookie, bool $explicitPage): array {
        $slug    = isset($input['slug']) ? (string)$input['slug'] : null;
        $orgId   = (string)$input['organization_id'];
        $page    = (int)$input['page'];
        $ranking = (string)$input['ranking'];
        $state   = $data['state'] ?? null;

        self::assertHasData($data, (string)$input['url']);

        [$firstReviews, $firstSource] = self::pageReviews($data);

        $total  = max(1, (int)($state['params']['totalPages'] ?? 1));
        $limit  = (int)static::config('max_pages');
        $last   = $limit > 0 ? min($total, $limit) : $total;
        $wanted = $explicitPage ? [$page] : range(1, $last);

        $byPage    = [];
        $source    = $firstSource;
        $relevance = $ranking === self::RANKINGS[0];
        $stop      = $this->stopWhen;

        // Страница из HTML уже в порядке by_relevance_org: остановка на ней - до любых запросов
        if ($relevance && $stop && in_array($page, $wanted, true) && $stop($firstReviews, $page))
            $wanted = [$page];

        // 1. API с токеном: страницы, которых нет в загруженном HTML, и любая нестандартная сортировка
        $needApi = $relevance ? array_values(array_diff($wanted, [$page])) : $wanted;
        $apiOk   = false;
        if ($needApi && static::config('api') && $state && $state['csrf'] && $state['session'] && $state['req']
            && preg_match('/(^|;\s*)i=/', $cookie)) {
            $apiOk = true;
            foreach ($needApi as $p) {
                if ($byPage) usleep((int)static::config('delay') * 1000);
                $apiReviews = $this->callApi($state, $cookie, $input['url'], $orgId, $p, $ranking);
                if ($apiReviews === null) { $byPage = []; $apiOk = false; break; }
                $byPage[$p] = $apiReviews;
                if ($stop && $stop($apiReviews, $p)) break;
            }
            if ($apiOk) $source = 'api';
        }

        // 2. Запасной путь: SSR-страницы ?page=N (state-view, а при его отсутствии - DOM). Они всегда в
        // порядке by_relevance_org: для другой сортировки остановка невозможна, порядок выставляется локально
        $sorted = false;
        if (!$apiOk) {
            $byPage = [];
            foreach ($wanted as $p) {
                if ($p === $page) {
                    $byPage[$p] = $firstReviews;
                    continue;
                }
                usleep((int)static::config('delay') * 1000);
                $loaded = $this->loadSsrPage($orgId, $p);
                $byPage[$p] = $loaded[0];
                if ($loaded[1] === 'dom') $source = 'dom';
                if ($relevance && $stop && $stop($loaded[0], $p)) break;
            }
            $sorted = !$relevance;
        } elseif ($relevance && in_array($page, $wanted, true)) {
            $byPage[$page] = $firstReviews;
        }

        ksort($byPage);
        $reviews = array_merge(...array_values($byPage ?: [[]]));
        if ($sorted) $reviews = self::sortReviews($reviews, $ranking);

        return [
            'organization' => ($state['organization'] ?? []) + ['id' => $orgId, 'slug' => $slug],
            'aspects'      => $state['aspects'] ?? [],
            'tags'         => $state['tags'] ?? [],
            'ranking'      => $ranking,
            'pages'        => ['total' => $total, 'loaded' => array_keys($byPage)],
            'source'       => $source,
            'reviews'      => $reviews,
            'relevant'     => $firstReviews,
        ];
    }

    /** Нормализованные отзывы страницы из state-view, иначе из DOM. @return array{0: array, 1: string} */
    private static function pageReviews(array $data): array {
        $raw = $data['state']['reviews'] ?? [];
        if ($raw)
            return [array_map([self::class, 'normalizeJson'], $raw), 'state'];

        // state-view есть, но отзывов нет (организация без отзывов) - источник всё равно state
        return [array_map([self::class, 'normalizeDom'], $data['dom'] ?? []), isset($data['state']) ? 'state' : 'dom'];
    }

    private static function normalizeJson(array $r): array {
        $reply = $r['businessComment'] ?? null;

        return [
            'id'     => $r['reviewId'] ?? null,
            'author' => [
                'name'   => $r['author']['name'] ?? null,
                'id'     => $r['author']['publicId'] ?? null,
                'avatar' => !empty($r['author']['avatarUrl']) ? str_replace('{size}', 'islands-200', $r['author']['avatarUrl']) : null,
                'level'  => $r['author']['professionLevel'] ?? null,
            ],
            'rating'   => isset($r['rating']) ? (float)$r['rating'] : null,
            'date'     => $r['updatedTime'] ?? null,
            'text'     => $r['text'] ?? null,
            'reply'    => $reply ? ['text' => $reply['text'] ?? null, 'date' => $reply['updatedTime'] ?? null] : null,
            'likes'    => (int)($r['reactions']['likes'] ?? 0),
            'dislikes' => (int)($r['reactions']['dislikes'] ?? 0),
            'photos'   => array_map(fn($p) => [
                'id'  => $p['id'] ?? null,
                'url' => isset($p['urlTemplate']) ? str_replace('{size}', 'XXL', $p['urlTemplate']) : null,
            ], (array)($r['photos'] ?? [])),
            'pinned'   => (bool)($r['pinned'] ?? false),
        ];
    }

    private static function normalizeDom(array $r): array {
        $authorId = $r['author_url'] && preg_match('~/user/([^/?#]+)~', $r['author_url'], $m) ? $m[1] : null;

        return [
            'id'     => null,
            'author' => [
                'name'   => $r['author'],
                'id'     => $authorId,
                'avatar' => $r['avatar'] ? preg_replace('~/islands-\d+$~', '/islands-200', $r['avatar']) : null,
                'level'  => $r['level'],
            ],
            'rating'   => $r['rating'],
            'date'     => $r['date'],
            'text'     => $r['text'],
            'reply'    => null,
            'likes'    => 0,
            'dislikes' => 0,
            'photos'   => [],
            'pinned'   => false,
        ];
    }

    private static function sortReviews(array $reviews, string $ranking): array {
        usort($reviews, function($a, $b) use ($ranking) {
            switch ($ranking) {
                case 'by_time':        return strcmp((string)$b['date'], (string)$a['date']);
                case 'by_rating_asc':  return ($a['rating'] ?? 0) <=> ($b['rating'] ?? 0);
                case 'by_rating_desc': return ($b['rating'] ?? 0) <=> ($a['rating'] ?? 0);
                default:               return 0;
            }
        });
        return $reviews;
    }

    private static function cookieHeader(array $setCookie): string {
        $pairs = [];
        foreach ($setCookie as $line) {
            $pair = trim(explode(';', (string)$line, 2)[0]);
            if (preg_match('/^[^=]+=.+$/', $pair))
                $pairs[] = $pair;
        }
        return implode('; ', $pairs);
    }

    /** Подпись `s` запроса Яндекс Карт: DJB2-xor от строки запроса с параметрами в алфавитном порядке. */
    private static function sign(string $query): string {
        $h = 5381;
        for ($i = 0, $n = strlen($query); $i < $n; $i++)
            $h = (($h * 33) ^ ord($query[$i])) & 0xFFFFFFFF;
        return (string)$h;
    }

    /** Ответ с телом или null, если запрос не дошёл (сеть, таймаут). Статус проверяет вызывающий. */
    private function httpGet(string $url, array $headers): ?array {
        try {
            $res = WebClient::create($url, [
                'verify'           => stripos($url, 'https://') === 0,
                'headers'          => $headers,
                'follow_redirects' => true,
                'exception'        => false,
                'timeout'          => (float)static::config('timeout'),
                'connect_timeout'  => (float)static::config('connect_timeout'),
            ])->send()[0] ?? null;
        } catch (\Throwable $e) {
            return null;
        }

        if (!$res || ($res['errno'] ?? 0) !== 0 || !is_string($res['body'] ?? null))
            return null;

        return $res;
    }

    private function callApi(array $state, string $cookie, string $referer, string $orgId, int $page, string $ranking): ?array {
        $query = [
            'ajax'       => '1',
            'businessId' => $orgId,
            'csrfToken'  => $state['csrf'],
            'locale'     => 'ru_RU',
            'page'       => (string)$page,
            'pageSize'   => (string)self::PAGE_SIZE,
            'ranking'    => $ranking,
            'reqId'      => $state['req'],
            'sessionId'  => $state['session'],
        ];
        ksort($query);
        $qs = http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        $headers = array_diff_key((array)static::config('headers'), array_flip(['upgrade-insecure-requests', 'sec-fetch-user']));
        $headers = array_merge($headers, [
            'accept'           => 'application/json, text/plain, */*',
            'referer'          => $referer,
            'x-requested-with' => 'XMLHttpRequest',
            'sec-fetch-dest'   => 'empty',
            'sec-fetch-mode'   => 'cors',
            'sec-fetch-site'   => 'same-origin',
            'cookie'           => $cookie,
        ]);

        $url = self::baseUrl() . '/maps/api/business/fetchReviews?' . $qs . '&s=' . self::sign($qs);

        $raw = null;
        for ($attempt = 0; $attempt < 2 && !is_array($raw); $attempt++) {
            if ($attempt) usleep((int)static::config('delay') * 1000);
            $res = $this->httpGet($url, $headers);
            $ok  = $res && ($res['status'] ?? 0) < 400;
            $raw = $ok ? (json_decode($res['body'], true)['data']['reviews'] ?? null) : null;
        }

        return is_array($raw) ? array_map([self::class, 'normalizeJson'], $raw) : null;
    }

    /** @return array{0: array, 1: string} */
    private function loadSsrPage(string $orgId, int $page): array {
        $url = str_replace(['{organization_id}', '{page}'], [$orgId, $page], $this->getTemplate());
        $res = $this->httpGet($url, (array)static::config('headers'));

        if (!$res)
            throw new \RuntimeException("YandexReviews: не удалось загрузить '{$url}' (сеть или таймаут)");

        self::assertPage($res, $url);

        $resource = $res['data'] ?? null;
        if (!$resource)
            throw new \RuntimeException("YandexReviews: '{$url}' вернул пустой ответ");

        $data = $resource->extract($this->getSchema(), ['url' => $url]);
        self::assertHasData($data, $url);

        return self::pageReviews($data);
    }
}
