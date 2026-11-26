<?php
// api/api_search_address.php - умный поиск адреса для главной rt-line.ru (с vostok-tarif.store).
// Раунд 42 (29.10.2026): адреса - ~/rt-line.ru/data/address/ (cities_index.json, idx_<рег>_<НП>.json), кэш - cache/address/.
// Раунд 32 (20.10.2026): переписан поиск клиента, данные и ответ - прежние (data/cities_index.json, data/idx_<рег>_<НП>.json;
// [{label, region_id, city_id, city_name, street_id, house_id, flat, type}] + city, street, house). Что было не так:
//  - «Екатеринбург Ленина 5» - «ничего не найдено»: три слова и число в конце считались «улица дом квартира» (дом «ленина»,
//    квартира 5); теперь дом и квартира - с конца: «… 5» - дом 5, «… 5 12» и «… 5а 12» - дом и квартира;
//  - номер дома искался подстрокой: на «Малышева 1» - дома 145Б, 101, 128А; теперь сначала точный номер, потом начинающиеся с него;
//  - «ул.», «д.», «кв.», «г.» и т.п. в запросе мешали (их нет в названиях) - не учитываются; ё = е;
//  - страница берёт из подсказки city, street, house, а их не было: в подтверждении было «, , д. <номер ЕИССД>»;
//  - каждый запрос разбирал весь список НП страны (34 тыс.) - список НП области кэшируется
//    (~/rt-line.ru/cache/address/, сам обновляется при новом cities_index.json).
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

function sa_norm($s) {
    return str_replace('ё', 'е', mb_strtolower(trim((string)$s), 'UTF-8'));
}
function sa_house($s) {   // «20 Б» → «20б»
    return preg_replace('/\s+/u', '', sa_norm($s));
}

$q = sa_norm(isset($_GET['q']) ? $_GET['q'] : '');
$region = trim(isset($_GET['region']) ? (string)$_GET['region'] : '');
if (mb_strlen($q) < 2 || !preg_match('/^\d{1,2}$/', $region)) {
    echo json_encode([]);
    exit;
}
$region = str_pad($region, 2, '0', STR_PAD_LEFT);
$base_dir = dirname(dirname(__DIR__)) . '/data/address/';
$cities_index_file = $base_dir . 'cities_index.json';
if (!file_exists($cities_index_file)) {
    echo json_encode([]);
    exit;
}

// 1. Разбор запроса: слова улицы/НП, дом и квартира - с конца
$noise = ['г', 'город', 'ул', 'улица', 'д', 'дом', 'кв', 'квартира', 'пр', 'пр-кт', 'проспект', 'пер', 'переулок',
          'б-р', 'бульвар', 'пл', 'площадь', 'ш', 'шоссе', 'мкр', 'микрорайон', 'обл', 'область', 'р-н', 'район'];
$tokens = array_values(array_filter(preg_split('/[\s,.;]+/u', $q), function ($t) use ($noise) {
    return $t !== '' && !in_array($t, $noise, true);
}));
$houseRe = '/^\d+[а-я]?(?:[\/к]\d+[а-я]?)?$/u';
$flat = null;
$houseQuery = null;
$n = count($tokens);
if ($n >= 2 && ctype_digit($tokens[$n - 1]) && preg_match($houseRe, $tokens[$n - 2]) && $n >= 3) {
    $flat = array_pop($tokens);
    $houseQuery = sa_house(array_pop($tokens));
} elseif ($n >= 2 && preg_match($houseRe, $tokens[$n - 1])) {
    $houseQuery = sa_house(array_pop($tokens));
}
$queryWords = array_values(array_filter($tokens, function ($w) { return mb_strlen($w) >= 2; }));
if (!$queryWords) {
    echo json_encode([]);
    exit;
}

// 2. НП области (по числу домов, крупные первыми) - из кэша; новый cities_index.json - кэш пересобирается
$cacheDir = dirname(dirname(__DIR__)) . '/cache/address';
if (!is_dir($cacheDir) || !is_writable($cacheDir)) $cacheDir = sys_get_temp_dir() . '/rtline_address_cache';
$cacheFile = $cacheDir . '/cities_' . $region . '.json';
$cities = null;
if (is_file($cacheFile) && filemtime($cacheFile) >= filemtime($cities_index_file)) {
    $cities = json_decode((string)file_get_contents($cacheFile), true);
}
if (!is_array($cities)) {
    $all = json_decode((string)file_get_contents($cities_index_file), true);
    $cities = [];
    foreach ((array)$all as $info) {
        if (!is_array($info) || (string)(isset($info['region_id']) ? $info['region_id'] : '') !== $region) continue;
        $cities[] = [(string)$info['city_id'], (string)$info['city_name'], (int)(isset($info['house_count']) ? $info['house_count'] : 0)];
    }
    usort($cities, function ($a, $b) { return $b[2] <=> $a[2]; });
    if (!is_dir($cacheDir)) @mkdir($cacheDir, 0755, true);
    @file_put_contents($cacheFile . '.tmp', json_encode($cities, JSON_UNESCAPED_UNICODE));
    @rename($cacheFile . '.tmp', $cacheFile);
}

// где искать: НП, в названии которых есть слово запроса, и 30 крупнейших НП области (запрос вида «ленина 5», а «малышева» -
// и улица Екатеринбурга, и посёлок Малышева) - крупные первыми; каждое слово всё равно должно найтись в НП или улице
$filesToSearch = [];
foreach ($cities as $i => $c) {
    $take = $i < 30;
    if (!$take) {
        $cn = sa_norm($c[1]);
        foreach ($queryWords as $w) {
            if (mb_strpos($cn, $w) !== false) { $take = true; break; }
        }
    }
    if ($take) $filesToSearch[] = $c;
}

// 3. Поиск домов: каждое слово - в названии НП или улицы; дом - точный номер (0), начинается с него (1), без номера (2)
$found = [];
$exact = 0;
$scanned = 0;
foreach ($filesToSearch as $order => $c) {
    if ($exact >= 10 || ($scanned >= 12 && count($found) >= 10)) break;
    $file = $base_dir . 'idx_' . $region . '_' . $c[0] . '.json';
    if (!is_file($file)) continue;
    $cityData = json_decode((string)file_get_contents($file), true);
    $scanned++;
    if (!$cityData || !isset($cityData['houses'])) continue;
    $cityName = $cityData['city_name'];
    $cityN = sa_norm($cityName);
    $streetWords = array_values(array_filter($queryWords, function ($w) use ($cityN) { return mb_strpos($cityN, $w) === false; }));
    $seenStreet = [];
    foreach ($cityData['houses'] as $house) {
        $streetN = isset($seenStreet[$house[0]]) ? $seenStreet[$house[0]] : ($seenStreet[$house[0]] = sa_norm($house[1] . ' ' . $house[2]));
        $ok = true;
        foreach ($streetWords as $w) {
            if (mb_strpos($streetN, $w) === false) { $ok = false; break; }
        }
        if (!$ok) continue;
        $rank = 2;
        if ($houseQuery !== null) {
            $hn = sa_house($house[4]);
            if ($hn === $houseQuery) $rank = 0;
            elseif (mb_strpos($hn, $houseQuery) === 0) $rank = 1;
            else continue;
        }
        if ($rank === 0) $exact++;
        $num = (int)$house[4];   // номера вида «0 1» в данных - в конец
        $found[] = [$rank, $order, $house[2], $num > 0 ? $num : PHP_INT_MAX, $house[4], $cityData, $house];
        if (count($found) > 400) break;   // дальше - всё равно ниже первых 10
    }
}
usort($found, function ($a, $b) {
    return [$a[0], $a[1], $a[2], $a[3], $a[4]] <=> [$b[0], $b[1], $b[2], $b[3], $b[4]];
});

$results = [];
foreach (array_slice($found, 0, 10) as $f) {
    $cityData = $f[5];
    $house = $f[6];
    $label = $cityData['city_name'] . ', ' . $house[2] . ', д. ' . $house[4];
    if ($flat) $label .= ', кв. ' . $flat;
    $results[] = [
        'label' => $label,
        'region_id' => $region,
        'city_id' => $cityData['city_id'],
        'city_name' => $cityData['city_name'],
        'city' => $cityData['city_name'],   // раунд 32: эти три поля страница берёт для подтверждения адреса и заявки
        'street' => $house[2],
        'house' => $house[4],
        'street_id' => $house[0],
        'house_id' => $house[3],
        'flat' => $flat,
        'type' => 'house',
    ];
}
echo json_encode($results);
