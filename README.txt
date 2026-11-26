rt-line.ru - что где лежит (перенос с vostok-tarif.store, 29.10.2026; адресные справочники - 01.11.2026)

public_html/                  то, что открывается в браузере
    index.html, style.css     главная (она же шаблон страниц городов)
    city.php                  страницы городов: rt-line.ru/ekaterinburg и т.п. (список - data/cities.json)
    privacy.php               политика конфиденциальности: rt-line.ru/privacy
    images/                   логотипы, иконки
    api/                      обработчики главной (вызывает сама страница):
        tariffs_city.php          тарифы населённого пункта (из ~/rt-line.ru/data/tariffs)
        api_search_address.php    адрес одной строкой (из ~/rt-line.ru/data/address)
        api_check_txv_new.php     проверка подключения по адресу в ЕИССД (сертификаты - ~/rt-line.ru/ssl_certs)
        api_check_txv.php         прежняя проверка (база адресов MySQL i9505596_eissd)
        bot.php                   заявка: Telegram, почта и файл ~/rt-line.ru/orders/applications.json
        ip-to-city.php            город по IP (DaData)
        chat_send.php, chat_poll.php  чат посетителя (база MySQL i9505596_chat; на страницу подключается отдельно)
    admin/chat.php            чат: страница оператора (с паролем), rt-line.ru/admin/chat.php; ссылка на неё - в Telegram при новом чате
    guard/                    защита от ботов (как на sim-t2.ru и vostok-tarif.ru): панель rt-line.ru/guard/panel.php - пароль тот же,
                              журнал, бан-лист и настройки общие для трёх сайтов (~/guard_shared); заявка = целевое действие.
                              config.php - только на сервере (при обновлении кода не перезаписывается)
    data/                     списки городов для страницы: cities.json (страницы городов), settlements-index.json (окно выбора города)
    .htaccess                 www → без www, главная через защиту (guard/gate.php), /privacy, страницы городов
    robots.txt, sitemap.xml   для поисковиков (sitemap.xml пересобирает tools/build_sitemap.php)

data/                         данные сайта, из браузера не видны
    tariffs/                  тарифы: tariffs_TN_<рег>.json, private_TN_<рег>.json (частный сектор), extra_TN_<рег>.json - пишет tools/gen_tariffs.py
    address/                  адреса: cities_index.json и idx_<рег>_<НП>.json - собирают lib/build_search_index.php и
                              lib/build_cities_index.php из справочников ЕИССД (ниже, lib/)

tools/                        скрипты
    тарифы.xlsb               прайс: новый класть сюда
    gen_tariffs.py            все тарифы из тарифы.xlsb одним запуском (вместо generate_tariffs_from_xlsb.py и gen_private_sector.py):
                                  python3 ~/rt-line.ru/tools/gen_tariffs.py
                              ~2 мин; сайт берёт новые тарифы сам. Проверить без записи: --dry-run
    build_sitemap.php         карта сайта: /usr/local/bin/php8.5 ~/rt-line.ru/tools/build_sitemap.php

orders/applications.json      заявки с сайта (CRM, вкладка «Подключение к интернету», забирает их раз в минуту)
logs/                         журналы: ошибки PHP, бот, попытки ботов
cache/                        кэш тарифов и адресов - собирается сам, можно удалять
lib/                          код вне public_html (из браузера не виден)
    phpmailer/                отправка почты для bot.php
    адресные справочники ЕИССД - как были на vostok-tarif.store/public_html/lib, запуск - из консоли:
    cities_from_region/       GetAddressInfoAgent.php → cities_<рег>.xml (НП)
    addresses_from_region/    GetAddressInfoAgent.php → addresses_<рег>.xml (НП и улицы)
    houses_from_region/       GetAddressHouseInfoAgent.php → houses_<рег>.xml (дома)
    build_search_index.php    addresses_* + houses_* → data/address/idx_<рег>_<НП>.json
    build_cities_index.php    idx_* → data/address/cities_index.json
    regions.php               28 регионов (у каждого скрипта свой такой же список)
    Обновить адреса (у скриптов можно указать регионы: ... 66 74; без них - все 28):
        cd ~/rt-line.ru/lib
        nohup /usr/local/bin/php8.5 addresses_from_region/GetAddressInfoAgent.php > ~/rt-line.ru/logs/eissd_addresses.log 2>&1 &
        nohup /usr/local/bin/php8.5 houses_from_region/GetAddressHouseInfoAgent.php > ~/rt-line.ru/logs/eissd_houses.log 2>&1 &
            (ЕИССД отвечает долго - nohup, чтобы не оборвалось с закрытием консоли; прежний XML остаётся копией _backup_;
             сборку - когда в конце обоих журналов будет «Время окончания»)
        /usr/local/bin/php8.5 build_search_index.php     ~1,5 мин, сайт берёт новые адреса сам
        /usr/local/bin/php8.5 build_cities_index.php
        python3 ~/rt-line.ru/tools/gen_tariffs.py         номера НП тарифов - из cities_index.json
ssl_certs/                    сертификаты ЕИССД
guard_data/                   прежняя база защиты (создана 29.10) - не используется: журнал защиты общий, ~/guard_shared
