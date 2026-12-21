<?php

namespace ST_system\API\Drivers\CRM;

use ST_system\API\IntegrationDriver;

/**
 * REST API yclients (developers.yclients.com): филиалы сети, сотрудники, букформы (ссылки на
 * онлайн-запись). Способ подключения выбирается у экземпляра, по умолчанию - partner-api:
 *
 *   Yclients::create(['partner_token' => ..., 'app_token' => ...])->companies(123);
 *   Yclients::create(['api' => Yclients::API_LEGACY, 'partner_token' => ..., 'user_token' => ...]);
 *
 * endpoint - свой адрес вместо адреса способа. Методам с meta.private нужен второй токен способа
 * (app_token или user_token), остальным хватает токена партнёра.
 *
 * Ошибка сети, статус не 2xx и success = false - \Exception, код - HTTP-статус ответа (0 - ответа нет).
 */
final class Yclients extends IntegrationDriver {

    /** partner-api.yclients.ru: JWT партнёра или JWT приложения, смотря по методу. */
    public const API_PARTNER = 'partner-api';

    /** api.yclients.com: токен партнёра и токен пользователя в одном заголовке. Прежняя схема, yclients отключает её 2027-01-25. */
    public const API_LEGACY = 'api';

    private const ENDPOINTS = [
        self::API_PARTNER => 'https://partner-api.yclients.ru/api/v1',
        self::API_LEGACY  => 'https://api.yclients.com/api/v1',
    ];

    /** Записей на страницу списка филиалов. */
    private const PER_PAGE = 100;

    private string $api = self::API_PARTNER;

    private string $endpoint = '';

    /** @var array<string, string> partner_token, app_token, user_token */
    private array $tokens = [];

    /** Время последнего запроса: пауза delay_ms общая на процесс. */
    private static float $lastRequest = 0.0;

    protected static function getDefaultConfig(): array {
        return ['timeout' => 15.0, 'connect_timeout' => 5.0, 'delay_ms' => 300];
    }

    protected function getEndpoint(): string {
        return $this->endpoint;
    }

    protected function __init(): void {
        $this->on('__construct', function (array $params = []): void {
            $api = trim((string) ($params['api'] ?? '')) ?: self::API_PARTNER;

            if (!isset(self::ENDPOINTS[$api]))
                throw new \InvalidArgumentException("Неизвестный способ подключения yclients '{$api}': ".implode(' или ', array_keys(self::ENDPOINTS)).'.');

            $this->api      = $api;
            $this->endpoint = rtrim((string) ($params['endpoint'] ?? ''), '/') ?: self::ENDPOINTS[$api];

            foreach (['partner_token', 'app_token', 'user_token'] as $name)
                $this->tokens[$name] = trim((string) ($params[$name] ?? ''));

            // Метод запоминает адрес при регистрации, поэтому она здесь: до параметров адрес неизвестен
            $this->registerMethods();
        });

        // Список и создание букформ живут по одному адресу, а метод драйвера - это путь
        $this->on('build_url', function (string &$url): void {
            $url = (string) preg_replace('~/booking_forms/create$~', '/booking_forms/', $url);
        });

        $this->on('before_curl_init', function (string $url, string $method, array &$params, array &$config): void {
            $config['content_type'] = 'application/json';
            $config['headers'] = [
                'Accept'        => 'application/vnd.yclients.v2+json',
                'Authorization' => $this->authorization((bool) ($config['meta']['private'] ?? false)),
            ] + $config['headers'];

            $this->throttle();
        });

        $this->on('prepare_response', function (string $method, array $params, array &$raw): void {
            $status = (int) $raw['http_code'];

            if ($raw['error'] === '' && $status >= 200 && $status < 300)
                return;

            $body = is_string($raw['response']) ? json_decode($raw['response'], true) : null;
            $message = $raw['error'] !== '' ? $raw['error'] : ($body['meta']['message'] ?? null);

            throw new \Exception(
                "yclients, {$method}: ".(is_string($message) && $message !== '' ? $message : 'ответ без описания ошибки')." (HTTP {$status})",
                $raw['error'] !== '' ? 0 : $status
            );
        });

        $this->on('response', function (string $method, array $params, $response): void {
            if (!is_array($response) || ($response['success'] ?? false) !== true) {
                $message = is_array($response) ? ($response['meta']['message'] ?? null) : null;

                throw new \Exception("yclients, {$method}: ".(is_string($message) ? $message : 'неожиданный ответ'));
            }
        });
    }

    /**
     * Филиалы сети, все страницы: id, title, city, address, coordinate_lat, coordinate_lon, phone,
     * schedule; с $forms - ещё bookforms [{id, title, is_default, url}].
     *
     * @return array<int, array<string, mixed>>
     */
    public function companies(int $groupId, bool $forms = false): array {
        $companies = [];

        for ($page = 1; ; $page++) {
            $chunk = $this->rows('companies', ['group_id' => $groupId, 'count' => self::PER_PAGE, 'page' => $page] + ($forms ? ['showBookforms' => 1] : []));
            $known = count($companies);

            foreach ($chunk as $company)
                if ((int) ($company['id'] ?? 0) > 0)
                    $companies[(int) $company['id']] = $company;

            // Полная страница без новых филиалов: сервер не листает, дальше было бы то же самое
            if (count($chunk) < self::PER_PAGE || count($companies) === $known)
                return array_values($companies);
        }
    }

    /**
     * Сотрудники филиала, в том числе уволенные и скрытые от онлайн-записи.
     *
     * @return array<int, array<string, mixed>>
     */
    public function staff(int $companyId): array {
        return $this->rows('company/{company_id}/staff/', ['company_id' => (string) $companyId]);
    }

    /**
     * Букформы филиала: id, title, is_default, master_step_default, service_step_default...
     *
     * @return array<int, array<string, mixed>>
     */
    public function bookingForms(int $companyId): array {
        return $this->rows('company/{company_id}/booking_forms/', ['company_id' => (string) $companyId]);
    }

    /** Создать букформу филиала и вернуть её номер; $staffId - запись только к этому сотруднику. */
    public function createBookingForm(int $companyId, string $title, ?int $staffId = null): int {
        $response = $this->call('company/{company_id}/booking_forms/create', ['company_id' => (string) $companyId, 'title' => $title]
            + ($staffId === null ? [] : ['master_step_default' => $staffId, 'master_step_hide' => true]));

        $id = (int) ($response['data']['id'] ?? 0);

        if ($id <= 0)
            throw new \Exception('yclients не вернул номер созданной букформы.');

        return $id;
    }

    /** Сеть букформы: с выбором филиала - ID сети, у букформы одного филиала - 0. */
    public function formGroup(int $formId): int {
        return (int) ($this->call('bookform/{id}', ['id' => (string) $formId])['data']['group_id'] ?? 0);
    }

    /** Токен пользователя по логину и паролю: только способ api. Смена пароля отменяет токен. */
    public function userToken(string $login, string $password): string {
        if ($this->api !== self::API_LEGACY)
            throw new \Exception('Вход по логину и паролю есть только у способа '.self::API_LEGACY.'.');

        $token = $this->call('auth', ['login' => $login, 'password' => $password])['data']['user_token'] ?? null;

        if (!is_string($token) || $token === '')
            throw new \Exception('yclients не вернул токен пользователя.');

        return $token;
    }

    /** Заголовок Authorization; $private - метод с закрытыми данными филиала. */
    private function authorization(bool $private): string {
        if (!$private)
            return 'Bearer '.$this->token('partner_token');

        if ($this->api === self::API_PARTNER)
            return 'Bearer '.$this->token('app_token');

        return 'Bearer '.$this->token('partner_token').', User '.$this->token('user_token');
    }

    private function token(string $name): string {
        if (($this->tokens[$name] ?? '') === '')
            throw new \Exception("Не задан токен yclients: {$name}.");

        return $this->tokens[$name];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<int, array<string, mixed>>
     */
    private function rows(string $method, array $params): array {
        $data = $this->call($method, $params)['data'] ?? null;

        if (!is_array($data))
            throw new \Exception("yclients, {$method}: в ответе нет списка.");

        return array_values(array_filter($data, 'is_array'));
    }

    private function registerMethods(): void {
        $this->registerMethodsMap([
            'companies' => [
                'params' => [
                    'group_id'      => 'required|int',
                    'showBookforms' => 'nullable|int',
                    'count'         => 'required|int',
                    'page'          => 'required|int',
                ],
            ],
            'company/{company_id}/staff/'         => ['meta' => ['private' => true]],
            'company/{company_id}/booking_forms/' => ['meta' => ['private' => true]],
            // Схема params пропускает только перечисленные поля: новое поле запроса добавить и сюда
            'company/{company_id}/booking_forms/create' => [
                'method' => 'POST',
                'params' => [
                    'title'               => 'required|string',
                    'master_step_default' => 'nullable|int',
                    'master_step_hide'    => 'nullable|bool',
                ],
                'meta' => ['private' => true],
            ],
            'bookform/{id}' => [],
            'auth' => ['method' => 'POST', 'params' => ['login' => 'required|string', 'password' => 'required|string']],
        ]);
    }

    private function throttle(): void {
        $wait = self::$lastRequest + ((int) static::config('delay_ms')) / 1000 - microtime(true);

        if ($wait > 0)
            usleep((int) ($wait * 1000000));

        self::$lastRequest = microtime(true);
    }
}
