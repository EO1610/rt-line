<?php
/**
 * tools/build_sitemap.php - карта сайта rt-line.ru: главная + страницы городов из public_html/data/cities.json
 * (раунд 42, 29.10.2026; прежде - build_sitemap.php vostok-tarif.store). Запуск после изменения списка городов:
 *     /usr/local/bin/php8.5 ~/rt-line.ru/tools/build_sitemap.php
 * Пишет public_html/sitemap.xml.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$ROOT = dirname(__DIR__) . '/public_html';
$SITE = 'https://rt-line.ru';

$manifest = json_decode((string)file_get_contents($ROOT . '/data/cities.json'), true);
$cities = isset($manifest['cities']) ? $manifest['cities'] : array();
if (!$cities) {
    echo "data/cities.json пуст или не читается\n";
    exit(1);
}

$today = date('Y-m-d');
$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
     . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n"
     . '    xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n"
     . "  <url>\n"
     . "    <loc>$SITE/</loc>\n"
     . "    <lastmod>$today</lastmod>\n"
     . "    <priority>1.0</priority>\n"
     . "    <changefreq>daily</changefreq>\n"
     . "    <image:image>\n"
     . "      <image:loc>$SITE/images/logo_white_80.webp</image:loc>\n"
     . "    </image:image>\n"
     . "    <image:image>\n"
     . "      <image:loc>$SITE/images/rt-logo60.webp</image:loc>\n"
     . "    </image:image>\n"
     . "  </url>\n";

foreach ($cities as $slug => $c) {
    $xml .= "  <url>\n"
          . "    <loc>$SITE/" . htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') . "</loc>\n"
          . "    <lastmod>$today</lastmod>\n"
          . "    <priority>0.8</priority>\n"
          . "    <changefreq>weekly</changefreq>\n"
          . "  </url>\n";
}
$xml .= "</urlset>\n";

file_put_contents($ROOT . '/sitemap.xml.tmp', $xml);
rename($ROOT . '/sitemap.xml.tmp', $ROOT . '/sitemap.xml');
echo 'sitemap.xml: ' . (count($cities) + 1) . " URL (главная + " . count($cities) . " городов)\n";
