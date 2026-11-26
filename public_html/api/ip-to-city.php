<?php
// /public_html/api/ip-to-city.php — исправленная структура
header('Content-Type: application/json; charset=utf-8');

$token = "3dca51b5fcbf7d10a45d7f3d67e221fb3f7561cd";
$ip = $_SERVER['HTTP_X_REAL_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'];
$ip = explode(',', $ip)[0];

$url = "https://suggestions.dadata.ru/suggestions/api/4_1/rs/iplocate/address?ip=" . urlencode($ip);

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_HTTPHEADER => [
        "Authorization: Token " . $token,
        "Content-Type: application/json"
    ],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 5
]);
$response = curl_exec($ch);
curl_close($ch);

$settlement = '';
$data = json_decode($response, true);

// Правильный путь: location → data → city/settlement
$locData = $data['location']['data'] ?? [];

if (!empty($locData['settlement'])) {
    $settlement = $locData['settlement'];
} elseif (!empty($locData['city'])) {
    $settlement = $locData['city'];
} elseif (!empty($data['location']['value'])) {
    $settlement = $data['location']['value'];
}

// Исправленная очистка префиксов
$settlement = preg_replace('/^(г|д|с|п|клх|мкр|дер|сл|х|ст|рзд|п\/ст)\.\s+/iu', '', trim($settlement));

// Временно с отладкой
echo json_encode(['settlement' => $settlement]);