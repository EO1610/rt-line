<?php
// Раунд 44 (01.11.2026): перенесено с vostok-tarif.store/public_html/lib/ в ~/rt-line.ru/lib/ (вне public_html).
// Запуск из консоли:  /usr/local/bin/php8.5 ~/rt-line.ru/lib/build_cities_index.php
// idx_* и cities_index.json - ~/rt-line.ru/data/address/; --out=<каталог> - взять idx_* и записать туда (проверка)
header('Content-Type: text/plain; charset=utf-8');
set_time_limit(60);

$base_dir = dirname(__DIR__) . '/data/address/';   // ~/rt-line.ru/data/address/ - адреса сайта
if (PHP_SAPI === 'cli') {
    foreach (array_slice($argv, 1) as $a) if (strpos($a, '--out=') === 0) $base_dir = rtrim(substr($a, 6), '/') . '/';
}
$files = glob($base_dir . 'idx_*.json');

if (!$files) {
    die("Файлы idx_*.json не найдены в {$base_dir}\n");
}

$citiesIndex = [];

foreach ($files as $file) {
    $basename = basename($file); // idx_66_12345.json
    if (preg_match('/^idx_(\d+)_(\d+)\.json$/', $basename, $m)) {
        $regionId = $m[1];
        $cityId = $m[2];
        $fileKey = "{$regionId}_{$cityId}";
        
        $data = json_decode(file_get_contents($file), true);
        if ($data && isset($data['city_name'])) {
            $citiesIndex[$fileKey] = [
                'region_id' => $regionId,
                'city_id' => $cityId,
                'city_name' => $data['city_name'],
                'house_count' => isset($data['houses']) ? count($data['houses']) : 0
            ];
        }
    }
}

$output = $base_dir . 'cities_index.json';
if (file_put_contents($output, json_encode($citiesIndex, JSON_UNESCAPED_UNICODE)) !== false) {
    chmod($output, 0644);
    echo "✅ Создан cities_index.json с " . count($citiesIndex) . " городами\n";
    echo "Размер: " . round(filesize($output) / 1024, 2) . " КБ\n";
    
    // Покажем несколько примеров
    $sample = array_slice($citiesIndex, 0, 5);
    echo "\nПримеры:\n";
    foreach ($sample as $key => $info) {
        echo "  {$key}: {$info['city_name']} ({$info['house_count']} домов)\n";
    }
} else {
    echo "❌ Ошибка записи файла\n";
}