<!-- DOCGEN:START -->
# Yclients.php
<!-- DOCGEN:END -->

`final class Yclients extends IntegrationDriver` (`ST_system\API\Drivers\CRM\Yclients`) - REST API [yclients](https://developers.yclients.com/): филиалы сети, сотрудники, букформы (ссылки на онлайн-запись). Общий HTTP/событийный пайплайн - в [`IntegrationDriver`](../../IntegrationDriver.php.md).

## Конструктор

```php
Yclients::create([
    'partner_token' => '...',              // токен партнёра
    'app_token'     => '...',              // второй токен способа partner-api
    'user_token'    => '...',              // второй токен способа api
    'api'           => Yclients::API_PARTNER, // по умолчанию; или Yclients::API_LEGACY
    'endpoint'      => '',                 // свой адрес вместо адреса способа
]);
```

| Способ | Значение | Адрес | Закрытые методы |
|---|---|---|---|
| `API_PARTNER` | `partner-api` | `https://partner-api.yclients.ru/api/v1` | `Bearer app_token` |
| `API_LEGACY` | `api` | `https://api.yclients.com/api/v1` | `Bearer partner_token, User user_token` |

Открытым методам в обоих способах хватает `Bearer partner_token`. Прежнюю схему (`api`) yclients отключает 2027-01-25. Неизвестное значение `api` - `\InvalidArgumentException`, пустое - способ по умолчанию.

## Конфиг

`timeout` - 15 с, `connect_timeout` - 5 с, `delay_ms` - 300 (пауза между запросами, общая на процесс).

## Методы

| Метод | Доступ | Что делает |
|---|---|---|
| `companies(int $groupId, bool $forms = false)` | открытый | филиалы сети, все страницы; с `$forms` - ещё `bookforms` |
| `staff(int $companyId)` | закрытый | сотрудники филиала, в том числе уволенные и скрытые от записи |
| `bookingForms(int $companyId)` | закрытый | букформы филиала |
| `createBookingForm(int $companyId, string $title, ?int $staffId = null)` | закрытый | создаёт букформу и возвращает её номер; `$staffId` - запись только к этому сотруднику |
| `formGroup(int $formId)` | открытый | ID сети букформы с выбором филиала, у букформы одного филиала - 0 |
| `userToken(string $login, string $password)` | открытый | токен пользователя по логину и паролю, только способ `api`; смена пароля отменяет токен |

Те же эндпоинты доступны и через `call()`: `companies`, `company/{company_id}/staff/`, `company/{company_id}/booking_forms/`, `company/{company_id}/booking_forms/create`, `bookform/{id}`, `auth`. Схема `params` пропускает только перечисленные поля.

## Ошибки

Ошибка сети, статус не 2xx и `success = false` - `\Exception`, как у других драйверов. Код исключения - HTTP-статус ответа, 0 - ответа нет или ошибка на нашей стороне (например, не задан токен).
