<?php
/**
 * Страницы городов: rt-line.ru/ekaterinburg, /berezovskii-kemerovskaya и т.п.
 * Раунд 42 (29.10.2026): перенос с vostok-tarif.store - шаблон index.html, список городов data/cities.json.
 *
 * Как это работает:
 *   .htaccess:  RewriteRule ^([a-z0-9-]+)/?$ /city.php?slug=$1 [L,QSA]
 *   Страница города = главная страница сайта (mainpage/index.html) с подстановкой города:
 *   свои <title>, description, canonical, H1, подзаголовок и window.PRESET_CITY
 *   (город + регион, по которым страница сразу грузит тарифы этого города).
 *
 * Отдельные HTML-копии не делаем намеренно: 333 копии главной пришлось бы
 * перегенерировать после каждой правки главной. Здесь правки главной попадают
 * на все страницы городов автоматически.
 *
 * Список городов — cities.json (генерируется build_cities.py из тарифы.xlsb,
 * берутся НП с типом «г.», cityId считается тем же хешем, что в lib/gen_new.py).
 */

// Шаблон — сама главная страница. Любая правка главной автоматически попадает
// на все страницы городов, отдельно их обновлять не нужно.
// Раунд 38: главная сайта - mainpage/index_new.html (клиент 23.10), страницы городов - она же; нет её - прежняя index.html
$TEMPLATE = __DIR__ . '/index.html';
$MANIFEST = __DIR__ . '/data/cities.json';
$SITE = 'https://rt-line.ru';

header('Content-Type: text/html; charset=UTF-8');

$slug = isset($_GET['slug']) ? strtolower(trim($_GET['slug'])) : '';
$slug = preg_replace('~[^a-z0-9-]~', '', $slug);

$manifest = is_file($MANIFEST) ? json_decode(file_get_contents($MANIFEST), true) : null;
$cities = ($manifest && isset($manifest['cities'])) ? $manifest['cities'] : array();

if ($slug === '' || !isset($cities[$slug]) || !is_file($TEMPLATE)) {
    http_response_code(404);
    header('X-Robots-Tag: noindex');
    echo '<!DOCTYPE html><html lang="ru"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<meta name="robots" content="noindex"><title>Страница не найдена — Ростелеком</title>'
        . '<style>body{font-family:Inter,Arial,sans-serif;background:#f7f5ff;color:#1f1235;'
        . 'display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0;padding:24px}'
        . 'div{max-width:520px;text-align:center}a{color:#7c4dff}</style></head><body><div>'
        . '<h1 style="font-size:22px">Такой страницы нет</h1>'
        . '<p>Возможно, город указан с ошибкой. Выберите город на главной странице — '
        . 'мы покажем тарифы, доступные по вашему адресу.</p>'
        . '<p><a href="/">Перейти на главную</a></p></div></body></html>';
    exit;
}

// Раунд 42: защита от ботов - бан-лист (403), визит в журнал, вставка защиты после <head> (guard/hook.php)
require __DIR__ . '/guard/hook.php';
guard_page();

$city = $cities[$slug];
$name = $city['name'];                       // Екатеринбург
$loc = isset($city['loc']) ? $city['loc'] : $name;   // Екатеринбурге (предложный падеж)
$display = isset($city['display']) ? $city['display'] : $name; // как в справочнике НП
$regionName = $city['regionName'];
$url = $SITE . '/' . $slug;

$html = file_get_contents($TEMPLATE);
$e = function ($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); };

// Пути к стилям и картинкам в index.html - от корня сайта (/style.css): страница /ekaterinburg/ со слешем их находит.

// --- <title>
$title = 'Ростелеком в ' . $loc . ' — подключить интернет, ТВ и мобильную связь | Тест-драйв 30 дней';
$html = preg_replace('~<title>.*?</title>~su', '<title>' . $e($title) . '</title>', $html, 1);

// --- description
$descr = 'Подключение домашнего интернета, интерактивного ТВ и мобильной связи Ростелеком в '
    . $loc . '. Проверка адреса онлайн, тарифы для вашего дома, тариф Тест-драйв — первый месяц 0 ₽. '
    . 'Заявка за 2 минуты.';
$html = preg_replace('~<meta\s+name="description"\s+content="[^"]*"\s*/?>~su',
    '<meta name="description" content="' . $e($descr) . '">', $html, 1);

// --- canonical + Open Graph (для превью ссылки в мессенджерах)
$html = preg_replace('~<link\s+rel="canonical"[^>]*>~su',
    '<link rel="canonical" href="' . $e($url) . '"/>' . "\n"
    . '    <meta property="og:type" content="website"/>' . "\n"
    . '    <meta property="og:url" content="' . $e($url) . '"/>' . "\n"
    . '    <meta property="og:title" content="' . $e($title) . '"/>' . "\n"
    . '    <meta property="og:description" content="' . $e($descr) . '"/>', $html, 1);

// --- H1 (скрытый, как на главной)
$html = preg_replace('~<h1\b[^>]*>.*?</h1>~su',
    '<h1 style="position:absolute; width:1px; height:1px; overflow:hidden; clip:rect(0,0,0,0);">'
    . 'Подключение домашнего интернета и ТВ Ростелеком в ' . $e($loc) . '</h1>', $html, 1);

// --- видимый подзаголовок блока тарифов: упоминание города до загрузки JS
$html = str_replace(
    '<p class="section-subtitle">Первый месяц 0 ₽. Доступны тарифы с интернетом, ТВ и мобильной связью</p>',
    '<p class="section-subtitle">Тарифы Ростелеком в ' . $e($loc)
        . ': первый месяц 0 ₽ — интернет, ТВ и мобильная связь</p>',
    $html);

// --- город в шапке сразу, без ожидания JS
$html = str_replace(
    '<i class="fas fa-spinner fa-spin"></i> Определение города...',
    '<i class="fas fa-map-marker-alt"></i> ' . $e($name) . ', ' . $e($regionName),
    $html);

// --- PRESET_CITY: город страницы важнее сохранённого в браузере
$preset = array(
    'slug' => $slug,
    'name' => $display,
    'cityId' => (string)$city['cityId'],
    'regionId' => (string)$city['regionId'],
    'regionName' => $regionName,
);
$presetJs = json_encode($preset, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$inject = "<script>\n"
    . "// Страница города: подставляем город до инициализации главной\n"
    . "window.PRESET_CITY = " . $presetJs . ";\n"
    . "try {\n"
    . "  localStorage.setItem('selectedLocationName', PRESET_CITY.name);\n"
    . "  localStorage.setItem('selectedRegionId', PRESET_CITY.regionId);\n"
    . "  localStorage.setItem('selectedRegionName', PRESET_CITY.regionName);\n"
    . "  localStorage.setItem('selectedSettlementId', PRESET_CITY.cityId);\n"
    . "  localStorage.setItem('selectedSettlementName', PRESET_CITY.name);\n"
    . "} catch (e) {}\n"
    . "</script>\n</head>";
$html = preg_replace('~</head>~su', $inject, $html, 1);

// Регион в родительном падеже: «Ростелеком в других городах Челябинской области»
function regionGenitive($name) {
    $exact = array(
        'Республика Алтай' => 'Республики Алтай',
        'Республика Бурятия' => 'Республики Бурятия',
        'Республика Саха (Якутия)' => 'Республики Саха (Якутия)',
        'Республика Тыва' => 'Республики Тыва',
        'Республика Хакасия' => 'Республики Хакасия',
        'Еврейская автономная область' => 'Еврейской автономной области',
        'Ханты-Мансийский автономный округ' => 'Ханты-Мансийского автономного округа',
        'Ямало-Ненецкий автономный округ' => 'Ямало-Ненецкого автономного округа',
        'Чукотский автономный округ' => 'Чукотского автономного округа',
    );
    if (isset($exact[$name])) return $exact[$name];
    // «Челябинская область» → «Челябинской области», «Хабаровский край» → «Хабаровского края»
    if (mb_substr($name, -8) === ' область') {
        return mb_substr($name, 0, -10) . 'ой области';
    }
    if (mb_substr($name, -5) === ' край') {
        return mb_substr($name, 0, -7) . 'ого края';
    }
    return $name;
}

// --- перелинковка: другие города региона (нужна и людям, и индексации)
$siblings = array();
foreach ($cities as $s => $c) {
    if ($s !== $slug && $c['regionId'] === $city['regionId']) {
        $siblings[$s] = $c['name'];
    }
}
asort($siblings, SORT_LOCALE_STRING);
if ($siblings) {
    $links = array();
    foreach ($siblings as $s => $n) {
        $links[] = '<a href="/' . $e($s) . '">' . $e($n) . '</a>';
    }
    $inner = '<h2 class="city-links__title">Ростелеком в других городах '
        . $e(regionGenitive($regionName)) . '</h2>'
        . '<div class="city-links__list">' . implode(' ', $links) . '</div>';
    $css = '<style>'
        // подтягиваем блок к линии футера (у самого футера padding-top 30px)
        . '.city-links{padding:0 0 18px;margin:-18px 0 0}'
        . '.city-links--standalone{padding:28px 0 36px;background:#faf8ff;border-top:1px solid #ece4ff;margin:0}'
        . '.city-links__title{font-size:16px;font-weight:600;color:#1f1235;margin:0 0 12px}'
        . '.city-links__list{display:flex;flex-wrap:wrap;gap:8px 16px;font-size:13px;line-height:1.6}'
        . '.city-links__list a{color:#5b4a78;text-decoration:none;border-bottom:1px dashed rgba(124,77,255,.4)}'
        . '.city-links__list a:hover{color:#7c4dff}'
        . '</style>';

    // Заказчик (31.07–01.08.2026): блок должен стоять в подвале, сразу под линией
    // футера — то есть внутри <footer>, выше логотипа и контактов.
    $inserted = false;
    $fpos = strpos($html, '<footer');
    if ($fpos !== false) {
        $needle = '<div class="container">';
        $cpos = strpos($html, $needle, $fpos);
        if ($cpos !== false) {
            $at = $cpos + strlen($needle);
            $block = "\n" . '<div class="city-links">' . $inner . '</div>' . $css . "\n";
            $html = substr_replace($html, $block, $at, 0);
            $inserted = true;
        }
    }
    if (!$inserted) {
        // Разметка футера изменилась — кладём отдельной секцией перед последним </body>
        // (внутри главной есть вложенный документ модалки ПДн со своим </body>).
        $block = '<section class="city-links city-links--standalone"><div class="container">'
            . $inner . '</div></section>' . $css;
        $pos = strrpos($html, '</body>');
        $html = ($pos === false) ? $html . $block : substr_replace($html, $block . "\n", $pos, 0);
    }
}

// Страница статична для конкретного города — разрешаем короткое кеширование.
// 60 секунд: правки главной подхватываются почти сразу (важно на стенде при показе).
header('Cache-Control: public, max-age=60');
echo $html;
