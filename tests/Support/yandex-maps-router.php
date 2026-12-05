<?php

// Роутер встроенного сервера: изображает Яндекс Карты для OrganizationReviewsParser.
//
// /maps/org/{id}/reviews/?page=N - страница отзывов организации по id:
//   100 - нормальная (3 страницы по 2 отзыва, cookie i, токены в state-view);
//   200 - редирект на /showcaptcha, где страница капчи со статусом 200;
//   429 - ответ 429;
//   300 - страница без state-view и microdata;
//   400 - организация без отзывов.
// /maps/api/business/fetchReviews?page=N - JSON API страницы N.

$path  = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$page  = max(1, (int)($_GET['page'] ?? 1));
$total = 3;

$review = function (int $page, int $n): array {
    return [
        'reviewId'    => "r{$page}-{$n}",
        'author'      => ['name' => "Автор {$page}-{$n}", 'publicId' => "u{$page}{$n}", 'avatarUrl' => 'https://avatars.example/{size}', 'professionLevel' => 'Знаток города 3 уровня'],
        'rating'      => 6 - $n,
        'updatedTime' => sprintf('2026-0%d-1%dT10:00:00.000Z', 9 - $page, $n),
        'text'        => "Отзыв {$page}-{$n}",
        'reactions'   => ['likes' => $n, 'dislikes' => 0],
        'photos'      => [],
        'businessComment' => $n === 1 ? ['text' => 'Спасибо!', 'updatedTime' => '2026-09-01T00:00:00.000Z'] : null,
    ];
};

$statePage = function (string $id, int $page, array $reviews, int $total, int $count) {
    $state = [
        'config' => ['csrfToken' => 'csrf-1', 'counters' => ['analytics' => ['sessionId' => 'sess-1']]],
        'stack'  => [['results' => ['items' => [[
            'id'          => $id,
            'seoname'     => 'barber',
            'title'       => 'Барбершоп',
            'fullAddress' => 'Москва, улица, 1',
            'requestId'   => 'req-1',
            'ratingData'  => ['ratingValue' => 4.9, 'ratingCount' => 10, 'reviewCount' => $count],
            'reviewResults' => [
                'params'  => ['totalPages' => $total],
                'reviews' => $reviews,
                'tags'    => [],
                'aspects' => [['id' => '1', 'text' => 'Персонал', 'count' => 6, 'positive' => 5, 'neutral' => 0, 'negative' => 1, 'photos' => [['link' => 'x']]]],
            ],
        ]]]]],
    ];

    header('Content-Type: text/html; charset=utf-8');
    header('Set-Cookie: i=cookie-i; path=/');
    echo '<!DOCTYPE html><html><head><title>Отзывы</title></head><body>'
        .'<script type="application/json" class="state-view">'.json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).'</script>'
        .'</body></html>';
};

if (preg_match('#^/maps/org/(\d+)/reviews/$#', $path, $m)) {
    switch ($m[1]) {
        case '100':
            $statePage('100', $page, [$review($page, 1), $review($page, 2)], $total, 6);
            return true;
        case '400':
            $statePage('400', 1, [], 1, 0);
            return true;
        case '200':
            header('Location: /showcaptcha?retpath=x');
            http_response_code(302);
            return true;
        case '429':
            http_response_code(429);
            header('Content-Type: text/html; charset=utf-8');
            echo '<html><body>limited</body></html>';
            return true;
        case '300':
            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><html><body><p>Пусто</p></body></html>';
            return true;
    }
}

if ($path === '/showcaptcha') {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html><body><form method="POST" action="/checkcaptcha?key=1"><div class="CheckboxCaptcha"></div></form></body></html>';
    return true;
}

if ($path === '/maps/api/business/fetchReviews') {
    if (strpos($_SERVER['HTTP_COOKIE'] ?? '', 'i=cookie-i') === false) {
        http_response_code(403);
        return true;
    }

    header('Content-Type: application/json');
    echo json_encode(['data' => ['reviews' => [$review($page, 1), $review($page, 2)]]], JSON_UNESCAPED_UNICODE);
    return true;
}

http_response_code(404);
return true;
