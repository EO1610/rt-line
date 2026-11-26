<?php
// debug_index.php
header('Content-Type: text/plain; charset=utf-8');

$region_id = '03';
$addr_file = __DIR__ . "/addresses_from_region/addresses_{$region_id}.xml";
$house_file = __DIR__ . "/houses_from_region/houses_{$region_id}.xml";

echo "=== ДИАГНОСТИКА РЕГИОНА {$region_id} ===\n\n";

// 1. Проверяем файлы
echo "1. Проверка файлов:\n";
echo "   addresses: " . (file_exists($addr_file) ? "ОК (" . filesize($addr_file) . " байт)" : "НЕ НАЙДЕН") . "\n";
echo "   houses: " . (file_exists($house_file) ? "ОК (" . filesize($house_file) . " байт)" : "НЕ НАЙДЕН") . "\n\n";

if (!file_exists($addr_file) || !file_exists($house_file)) {
    die("Файлы не найдены. Проверьте пути.\n");
}

// 2. Смотрим структуру addresses XML
echo "2. Структура addresses XML (первые 3 тега):\n";
$addrXml = simplexml_load_file($addr_file);
$rootName = $addrXml->getName();
echo "   Корневой тег: <{$rootName}>\n";

$addrCount = 0;
$sampleAddr = null;
$addrMap = [];
$parentIds = [];

foreach ($addrXml->children() as $child) {
    $addrCount++;
    if ($addrCount <= 3) {
        echo "   Тег #{$addrCount}: <{$child->getName()}>\n";
        foreach ($child->children() as $field) {
            echo "     - {$field->getName()}: " . mb_substr((string)$field, 0, 40) . "\n";
        }
    }
    
    // Собираем карту
    $id = (string)($child->AddrObjectId ?? $child->AddrObjId ?? $child->ID ?? '');
    $name = (string)($child->NameAddrObject ?? $child->Name ?? '');
    $abbr = (string)($child->AbbrNameObject ?? $child->ShortName ?? '');
    $parentId = (string)($child->ParentId ?? $child->ParentID ?? '');
    
    if ($id) {
        $addrMap[$id] = ['name' => $abbr . ' ' . $name, 'parentId' => $parentId];
        if ($parentId) $parentIds[$parentId] = true;
    }
}

echo "\n   Всего адресных объектов: {$addrCount}\n";
echo "   Уникальных ID в карте: " . count($addrMap) . "\n";
echo "   Уникальных ParentId (ссылок на города): " . count($parentIds) . "\n\n";

// 3. Смотрим структуру houses XML
echo "3. Структура houses XML (первые 3 тега):\n";
$houseXml = simplexml_load_file($house_file);
$houseRootName = $houseXml->getName();
echo "   Корневой тег: <{$houseRootName}>\n";

$houseCount = 0;
$sampleStreetIds = [];
$matchedCount = 0;
$unmatchedCount = 0;

foreach ($houseXml->children() as $child) {
    $houseCount++;
    if ($houseCount <= 3) {
        echo "   Тег #{$houseCount}: <{$child->getName()}>\n";
        foreach ($child->children() as $field) {
            echo "     - {$field->getName()}: " . mb_substr((string)$field, 0, 40) . "\n";
        }
    }
    
    $streetId = (string)($child->StreetId ?? $child->StreetID ?? '');
    $houseNum = (string)($child->House ?? $child->HouseNum ?? '');
    
    if ($streetId) {
        $sampleStreetIds[] = $streetId;
        if (isset($addrMap[$streetId])) {
            $matchedCount++;
        } else {
            $unmatchedCount++;
        }
    }
}

echo "\n   Всего домов: {$houseCount}\n";
echo "   Совпало StreetId с адресами: {$matchedCount}\n";
echo "   НЕ совпало StreetId: {$unmatchedCount}\n\n";

// 4. Проверяем несовпадения
if ($unmatchedCount > 0 && count($sampleStreetIds) > 0) {
    echo "4. Примеры StreetId из домов (первые 5):\n";
    foreach (array_slice($sampleStreetIds, 0, 5) as $sid) {
        $inMap = isset($addrMap[$sid]) ? "ЕСТЬ в addrMap" : "НЕТ в addrMap";
        echo "   StreetId='{$sid}' — {$inMap}\n";
    }
    
    echo "\n   Примеры ID из addrMap (первые 5):\n";
    $mapKeys = array_slice(array_keys($addrMap), 0, 5);
    foreach ($mapKeys as $k) {
        echo "   AddrObjectId='{$k}' => {$addrMap[$k]['name']}\n";
    }
}

// 5. Проверяем ParentId
echo "\n5. Проверка ParentId у улиц:\n";
$streetWithParent = 0;
$streetWithoutParent = 0;
$parentNotFound = 0;

foreach ($addrMap as $id => $info) {
    // Примерно считаем улицами объекты, на которые ссылаются дома
    // Но для простоты проверим первые 100 объектов
}

// Покажем несколько улиц и их ParentId
echo "   Примеры объектов и их ParentId:\n";
$shown = 0;
foreach ($addrMap as $id => $info) {
    if ($shown >= 5) break;
    $parentExists = isset($addrMap[$info['parentId']]) ? "ОК" : "НЕ НАЙДЕН";
    echo "   ID={$id}, name='{$info['name']}', ParentId='{$info['parentId']}' ({$parentExists})\n";
    $shown++;
}

echo "\n=== КОНЕЦ ДИАГНОСТИКИ ===\n";