<?php
/**
 * api/tariffs_city.php - тарифы одного населённого пункта для главной rt-line.ru (раунд 32, 20.10.2026; на rt-line.ru - раунд 42).
 * Раунд 42 (29.10.2026): файлы - ~/rt-line.ru/data/tariffs/ (tools/gen_tariffs.py), НП - data/address/cities_index.json,
 * кэш - ~/rt-line.ru/cache/tariffs/. Ниже «data/» - это data/tariffs/ (так было на vostok-tarif.store).
 *   GET /api/tariffs_city.php?region=66&city=2988969[&name=Екатеринбург]
 *   → то же, что data/tariffs_TN_66.json["2988969"] (категории тарифов НП), иначе {}
 * Раньше страница качала файл тарифов всей области ради одного НП: Свердловская - 20 МБ (461 НП) без сжатия, 23-37 с.
 * Файл области разбирается один раз: первый запрос после генерации тарифов раскладывает все НП области по маленьким
 * файлам в ~/vostok-tarif.store/tariffs_cache/<регион>/<НП>.json (вне public_html). Сгенерировали тарифы заново (у файла
 * области другое время) - кэш собирается заново сам, ничего запускать не нужно.
 * name - для НП со старым номером (город по IP и окно выбора города берут номер из tariffs/data_new/settlements-index.json,
 * а в файлах тарифов номера из data/cities_index.json): номера в файле нет - НП ищется по названию в этой области
 * (район в скобках не учитывается; одноимённых несколько - самый крупный из тех, у кого есть тарифы).
 * Раунд 35 (23.10.2026): к тарифам НП добавляется список «private» - тарифы для частного сектора из data/private_TN_<рег>.json
 * (tools/gen_private_sector.py из тарифы.xlsb, столбец T «Доступность в Ч/С» = Да). Признак is_private_house - только у них:
 * у остальных тарифов он снимается (генератор ставил его по типу НП - д., с., п.), а тарифы ЧС из обычных списков убираются.
 * Раунд 36 (23.10.2026): НП, которых нет в data/tariffs_TN_<рег>.json (генератор data/ клиента не нашёл их в cities_index:
 * там «д. Назимово», а в xlsb «Назимово» - 2035 НП из 9033), - тарифы из data/extra_TN_<рег>.json (тот же
 * tools/gen_private_sector.py, по строкам тарифы.xlsb); там же номера НП и из cities_index, и из settlements-index.
 * Название НП сравнивается без типа («д.», «рп.», «тер.», «снт») - как в генераторе.
 */
header('Content-Type: application/json; charset=utf-8');
$region = isset($_GET['region']) ? (string)$_GET['region'] : '';
$city = isset($_GET['city']) ? (string)$_GET['city'] : '';
$name = isset($_GET['name']) && is_string($_GET['name']) ? $_GET['name'] : '';
if (!preg_match('/^\d{1,2}$/', $region) || !preg_match('/^\d{1,12}$/', $city)) {
    http_response_code(400);
    echo '{}';
    exit;
}
$region = str_pad($region, 2, '0', STR_PAD_LEFT);
// Файл области - data/tariffs_TN_<рег>.json или tariffs/data/ (туда пишут генераторы клиента), что новее (раунд 34), но только
// в нумерации НП из data/cities_index.json: lib/generate_private_houses.py пишет туда с номерами-хешами - такой не берём (раунд 35)
$TDIR = dirname(dirname(__DIR__)) . '/data/tariffs';   // раунд 42: один каталог тарифов
$cands = array_values(array_filter(array($TDIR . '/tariffs_TN_' . $region . '.json'), 'is_file'));
$index = dirname(dirname(__DIR__)) . '/data/address/cities_index.json';
$priv = $TDIR . '/private_TN_' . $region . '.json';   // тарифы для частного сектора (раунд 35)
$extra = $TDIR . '/extra_TN_' . $region . '.json';    // НП, которых нет в data/ (раунд 36)
if (!$cands && !is_file($extra) && !is_file($priv)) {
    echo '{}';
    exit;
}
usort($cands, function ($a, $b) { return filemtime($b) - filemtime($a); });
// «Екатеринбург», «Берёзовский (р-н Кемеровский)», «д. Назимово», «тер. СНТ Рябинка», «Объездная дорога18 км» →
// «екатеринбург», «березовский», «назимово», «рябинка», «объездная дорога 18 км» (как norm_name в tools/gen_private_sector.py)
function tc_norm($s) {
    $s = str_replace('ё', 'е', mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string)$s)), 'UTF-8'));
    $s = preg_replace('/\s*\([^)]*\)\s*$/u', '', $s);
    for ($i = 0; $i < 3; $i++) {   // «тер. СНТ Рябинка» - два типа подряд
        $t = preg_replace('~^(?:[а-я]{1,6}\.|[а-я]{1,3}/[а-я]{1,3}\.?(?=\s)|ж/д[_ ]?[а-я]{1,5}\.?(?=\s)|(?:снт|днт|тсн|сдт|днп|онт|снтсн|тер)(?=\s))\s*~u', '', $s, 1);
        if ($t === $s) break;
        $s = $t;
    }
    $s = preg_replace('/(?<=[а-я])(?=\d)|(?<=\d)(?=[а-я])/u', ' ', $s);
    return trim(preg_replace('/\s+/u', ' ', $s));
}
// номер первого НП в файле (без разбора всего файла - он бывает на 60+ МБ)
function tc_first_key($f) {
    $h = @fopen($f, 'r');
    $head = $h ? (string)fread($h, 4096) : '';
    if ($h) fclose($h);
    return preg_match('/^\s*\{\s*"(\d{1,12})"/', $head, $m) ? $m[1] : '';
}
$version = implode(':', array_map('filemtime', $cands)) . ':' . (is_file($index) ? filemtime($index) : 0)
    . ':' . (is_file($priv) ? filemtime($priv) : 0) . ':' . (is_file($extra) ? filemtime($extra) : 0) . ':r36';
$dir = dirname(dirname(__DIR__)) . '/cache/tariffs/' . $region;
$stamp = $dir . '/.version';
$fresh = function () use ($stamp, $version) {
    clearstatcache();
    return is_file($stamp) && trim((string)file_get_contents($stamp)) === $version;
};
if (!$fresh()) {
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $lock = @fopen($dir . '/.lock', 'c');
    if ($lock && flock($lock, LOCK_EX)) {
        if (!$fresh()) {   // пока ждали блокировку, кэш мог собрать соседний запрос
            ini_set('memory_limit', '512M');
            $ci = is_file($index) ? json_decode((string)file_get_contents($index), true) : null;
            $known = array();   // номера НП этой области по cities_index
            if (is_array($ci)) {
                foreach ($ci as $c) {
                    if (is_array($c) && (string)(isset($c['region_id']) ? $c['region_id'] : '') === $region) $known[(string)$c['city_id']] = true;
                }
            }
            $src = is_file($TDIR . '/tariffs_TN_' . $region . '.json') ? $TDIR . '/tariffs_TN_' . $region . '.json' : ($cands ? $cands[0] : '');   // ни один не в нашей нумерации
            foreach ($cands as $f) {
                if (!$known || isset($known[tc_first_key($f)])) { $src = $f; break; }
            }
            $all = $src !== '' ? json_decode((string)file_get_contents($src), true) : array();
            if (is_array($all)) {
                $xv = is_file($extra) ? json_decode((string)file_get_contents($extra), true) : null;
                $xCities = is_array($xv) && isset($xv['cities']) && is_array($xv['cities']) ? $xv['cities'] : array();
                $xTariffs = is_array($xv) && isset($xv['tariffs']) && is_array($xv['tariffs']) ? $xv['tariffs'] : array();
                $pv = is_file($priv) ? json_decode((string)file_get_contents($priv), true) : null;
                $pNames = is_array($pv) && isset($pv['_names']) ? array_flip((array)$pv['_names']) : array();
                $pCities = is_array($pv) && isset($pv['cities']) && is_array($pv['cities']) ? $pv['cities'] : array();
                $pTariffs = is_array($pv) && isset($pv['tariffs']) && is_array($pv['tariffs']) ? $pv['tariffs'] : array();   // у НП - номера тарифов
                foreach (glob($dir . '/*.json') ?: array() as $old) @unlink($old);   // НП, которых в новых тарифах нет
                foreach ($all + array_fill_keys(array_keys($xCities + $pCities), array()) as $id => $cats) {
                    if (!preg_match('/^\d{1,12}$/', (string)$id) || !is_array($cats)) continue;
                    if (!$cats && isset($xCities[$id]['c']) && is_array($xCities[$id]['c'])) {   // НП не из data/ - тарифы из extra_TN
                        foreach ($xCities[$id]['c'] as $k => $keys) {
                            $cats[$k] = array();
                            foreach ((array)$keys as $key) {
                                if (!isset($xTariffs[$key]) || !is_array($xTariffs[$key])) continue;
                                $t = array();   // поля - в порядке data/: название НП - после subcluster
                                foreach ($xTariffs[$key] as $f => $v) {
                                    $t[$f] = $v;
                                    if ($f === 'subcluster') $t['_original_city_name'] = (string)$xCities[$id]['n'];
                                }
                                $cats[$k][] = $t;
                            }
                        }
                    }
                    foreach ($cats as $k => $list) {   // обычные тарифы: без признака «частный дом» и без тарифов ЧС
                        if (!is_array($list)) continue;
                        $keep = array();
                        foreach ($list as $t) {
                            if (!is_array($t) || isset($pNames[isset($t['name']) ? (string)$t['name'] : ''])) continue;
                            $t['is_private_house'] = false;
                            $keep[] = $t;
                        }
                        $cats[$k] = $keep;
                    }
                    $own = array();
                    foreach (!empty($pCities[$id]) && is_array($pCities[$id]) ? $pCities[$id] : array() as $tid) {
                        if (isset($pTariffs[$tid]) && is_array($pTariffs[$tid])) $own[] = $pTariffs[$tid];
                    }
                    if ($own) $cats['private'] = $own;
                    file_put_contents($dir . '/' . $id . '.json', json_encode($cats, JSON_UNESCAPED_UNICODE));
                }
                // названия НП этой области с тарифами → номер (одноимённые - самый крупный по числу домов)
                $names = array();
                $best = array();
                if (is_array($ci)) {
                    foreach ($ci as $c) {
                        if (!is_array($c) || (string)(isset($c['region_id']) ? $c['region_id'] : '') !== $region) continue;
                        $id = (string)(isset($c['city_id']) ? $c['city_id'] : '');
                        if (!isset($all[$id]) && !isset($pCities[$id]) && !isset($xCities[$id])) continue;
                        $n = tc_norm(isset($c['city_name']) ? $c['city_name'] : '');
                        $houses = (int)(isset($c['house_count']) ? $c['house_count'] : 0);
                        if ($n !== '' && (!isset($best[$n]) || $houses > $best[$n])) {
                            $best[$n] = $houses;
                            $names[$n] = $id;
                        }
                    }
                }
                file_put_contents($dir . '/.names', json_encode($names, JSON_UNESCAPED_UNICODE));
                file_put_contents($stamp, $version);
            }
        }
        flock($lock, LOCK_UN);
    }
}
$file = $dir . '/' . $city . '.json';
if (!is_file($file) && $name !== '') {
    $names = json_decode((string)@file_get_contents($dir . '/.names'), true);
    $n = tc_norm($name);
    if (is_array($names) && isset($names[$n]) && preg_match('/^\d{1,12}$/', (string)$names[$n])) {
        $file = $dir . '/' . $names[$n] . '.json';
        header('X-City-Id: ' . $names[$n]);   // какой НП подставлен по названию
    }
}
header('Cache-Control: public, max-age=3600');   // как кэш страницы (TARIFFS_CACHE_TTL - 1 час)
if (!is_file($file)) {
    echo '{}';
    exit;
}
if (extension_loaded('zlib') && !ini_get('zlib.output_compression')) ob_start('ob_gzhandler');
readfile($file);
