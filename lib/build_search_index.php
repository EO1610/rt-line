<?php
// Раунд 44 (01.11.2026): перенесено с vostok-tarif.store/public_html/lib/ в ~/rt-line.ru/lib/ (вне public_html).
// Запуск из консоли:  /usr/local/bin/php8.5 ~/rt-line.ru/lib/build_search_index.php [регионы]   (без регионов - все)
// XML - lib/addresses_from_region/ и lib/houses_from_region/ (туда пишут агенты), idx_* - ~/rt-line.ru/data/address/.
// --out=<каталог> - idx_* туда (проверка, сайт не трогается)
header('Content-Type: text/plain; charset=utf-8');

if (function_exists('ob_get_level') && ob_get_level()) {
    @ob_end_flush();
}
if (function_exists('ob_implicit_flush')) {
    @ob_implicit_flush(true);
}

set_time_limit(0);
ini_set('memory_limit', '2048M');
@ini_set('output_buffering', 'off');

$regions = array(
    '03' => 'Бурятия Республика',
    '04' => 'Алтай Республика',
    '14' => 'Саха (Якутия) Республика',
    '17' => 'Тыва Республика',
    '19' => 'Хакасия Республика',
    '22' => 'Алтайский край',
    '24' => 'Красноярский край',
    '25' => 'Приморский край',
    '27' => 'Хабаровский край',
    '28' => 'Амурская область',
    '38' => 'Иркутская область',
    '41' => 'Камчатский край',
    '42' => 'Кемеровская область',
    '45' => 'Курганская область',
    '49' => 'Магаданская область',
    '54' => 'Новосибирская область',
    '55' => 'Омская область',
    '59' => 'Пермский край',
    '65' => 'Сахалинская область',
    '66' => 'Свердловская область',
    '70' => 'Томская область',
    '72' => 'Тюменская область',
    '74' => 'Челябинская область',
    '75' => 'Забайкальский край',
    '79' => 'Еврейская автономная область',
    '86' => 'Ханты-Мансийский автономный округ',
    '87' => 'Чукотский автономный округ',
    '89' => 'Ямало-Ненецкий автономный округ'
);

$base_dir      = dirname(__DIR__) . '/data/address/';   // ~/rt-line.ru/data/address/ - адреса сайта
$addresses_dir = __DIR__ . '/addresses_from_region/';
$houses_dir    = __DIR__ . '/houses_from_region/';
// Раунд 44: из консоли - только перечисленные регионы и/или другой каталог для idx_*
if (PHP_SAPI === 'cli') {
    $only = array();
    foreach (array_slice($argv, 1) as $a) {
        if (strpos($a, '--out=') === 0) $base_dir = rtrim(substr($a, 6), '/') . '/';
        else $only[] = $a;
    }
    if ($only) $regions = array_intersect_key($regions, array_flip($only));
    if (!$regions) die("ERROR: таких регионов нет в списке\n");
    if (!is_dir($base_dir)) die("ERROR: нет каталога {$base_dir}\n");
}

foreach ($regions as $region_id => $region_name) {
    echo "[" . date('H:i:s') . "] Регион [{$region_id}]... ";
    flush();

    $addr_file  = $addresses_dir . "addresses_{$region_id}.xml";
    $house_file = $houses_dir    . "houses_{$region_id}.xml";

    if (!file_exists($addr_file) || !file_exists($house_file)) {
        echo "ПРОПУЩЕНО\n";
        flush();
        continue;
    }

    libxml_use_internal_errors(true);

    $addresses = simplexml_load_file($addr_file, 'SimpleXMLElement', LIBXML_NOCDATA);
    if ($addresses === false) {
        echo "ОШИБКА: не удалось прочитать {$addr_file}\n";
        foreach (libxml_get_errors() as $err) {
            echo "  XML: " . trim($err->message) . " (строка {$err->line})\n";
        }
        libxml_clear_errors();
        flush();
        continue;
    }

    $addrMap = array();
    foreach ($addresses->xpath('//address') as $addr) {
        $id = isset($addr->AddrObjectId) ? (string)$addr->AddrObjectId : '';
        if ($id === '') continue;

        $abbr   = isset($addr->AbbrNameObject) ? (string)$addr->AbbrNameObject : '';
        $name   = isset($addr->NameAddrObject) ? (string)$addr->NameAddrObject : '';
        $parent = isset($addr->ParentId)       ? (string)$addr->ParentId       : '';

        $addrMap[$id] = array(
            'name'     => trim($abbr . ' ' . $name),
            'parentId' => $parent
        );
    }

    $houses = simplexml_load_file($house_file, 'SimpleXMLElement', LIBXML_NOCDATA);
    if ($houses === false) {
        echo "ОШИБКА: не удалось прочитать {$house_file}\n";
        foreach (libxml_get_errors() as $err) {
            echo "  XML: " . trim($err->message) . " (строка {$err->line})\n";
        }
        libxml_clear_errors();
        flush();
        continue;
    }

    // Группируем дома по городам
    $citiesIndex = array();

    foreach ($houses->xpath('//AddressHouse') as $house) {
        $houseId  = isset($house->HouseId)  ? (string)$house->HouseId  : '';
        $streetId = isset($house->StreetId) ? (string)$house->StreetId : '';
        $houseNum = isset($house->House)    ? trim((string)$house->House) : '';

        if ($houseId === '' || $streetId === '' || !isset($addrMap[$streetId])) continue;

        $streetInfo = $addrMap[$streetId];
        $cityId     = $streetInfo['parentId'];
        if ($cityId === '' || !isset($addrMap[$cityId])) continue;

        $cityInfo = $addrMap[$cityId];

        $cleanCityName   = preg_replace('/^(г\.|город\s|р-н\.|район\s|с\.|селение\s|п\.|поселок\s|пгт\.)/iu', '', $cityInfo['name']);
        $cleanStreetName = preg_replace('/^(ул\.|улица\s|пр-кт\.|проспект\s|пер\.|переулок\s|пр\.|проезд\s|алл\.|аллея\s)/iu', '', $streetInfo['name']);

        // Ключ для файла: регион_городID.json
        $cityKey = $region_id . '_' . $cityId;
        if (!isset($citiesIndex[$cityKey])) {
            $citiesIndex[$cityKey] = array(
                'region_id' => $region_id,
                'city_id'   => $cityId,
                'city_name' => trim($cleanCityName),
                'houses'    => array()
            );
        }

        $citiesIndex[$cityKey]['houses'][] = array(
            $streetId,
            trim($cleanStreetName),
            trim($streetInfo['name']),
            $houseId,
            $houseNum
        );
    }

    // Сохраняем каждый город в отдельный файл
    $savedCount  = 0;
    $totalCities = count($citiesIndex);

    foreach ($citiesIndex as $cityKey => $cityData) {
        $output_file = $base_dir . "idx_{$cityKey}.json";
        $json = json_encode($cityData, JSON_UNESCAPED_UNICODE);

        if ($json === false) {
            $errMsg = function_exists('json_last_error_msg') ? json_last_error_msg() : ('code ' . json_last_error());
            echo "  JSON error for {$cityKey}: {$errMsg}\n";
            continue;
        }

        if (file_put_contents($output_file, $json) !== false) {
            @chmod($output_file, 0644);
            $savedCount++;
        } else {
            echo "  Не удалось записать {$output_file}\n";
        }
    }

    echo "ГОТОВО: {$savedCount} из {$totalCities} городов\n";
    flush();

    unset($addresses, $houses, $addrMap, $citiesIndex);
    if (function_exists('gc_collect_cycles')) {
        gc_collect_cycles();
    }
}

echo "\nЗавершено: " . date('H:i:s') . "\n";