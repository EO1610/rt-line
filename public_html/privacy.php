<?php
/**
 * privacy.php - страница «Политика конфиденциальности» rt-line.ru/privacy
 */
header('Content-Type: text/html; charset=UTF-8');
require __DIR__ . '/guard/hook.php';   // Раунд 42: защита от ботов, как на остальных страницах
guard_page();

// Актуальный текст политики
$text = <<<'POLICY'
<h1>Политика конфиденциальности</h1>
<ol class="policy-tree">
    <li>Общие положения
      <ol>
        <li>Настоящая Политика конфиденциальности (далее — «Политика») действует в отношении всей информации, которую Сайт <strong>rt-line.ru</strong> может получить о Пользователе во время использования Сайта, его программ и продуктов.</li>
        <li>Использование Сайта означает безоговорочное согласие Пользователя с настоящей Политикой и указанными в ней условиями обработки его персональных данных.</li>
        <li>В случае несогласия с условиями Политики Пользователь должен прекратить использование Сайта.</li>
        <li>Администрация Сайта оставляет за собой право вносить изменения в настоящую Политику без уведомления Пользователя.</li>
      </ol>
    </li>

    <li>Персональные данные Пользователя
      <ol>
        <li>В рамках настоящей Политики под «персональными данными» понимается любая информация, относящаяся прямо или косвенно к определенному или определяемому Пользователю.</li>
        <li>Сайт может обрабатывать следующие персональные данные Пользователя:
          <ul>
            <li>Фамилия, Имя, Отчество;</li>
            <li>Номер телефона;</li>
            <li>Адрес электронной почты;</li>
            <li>Адрес подключения услуги (регион, город, улица, дом, квартира);</li>
            <li>Технические данные устройства, IP-адрес, информация о браузере.</li>
          </ul>
        </li>
      </ol>
    </li>

    <li>Файлы cookie
      <ol>
        <li>Сайт использует файлы cookie и локальное хранилище браузера: небольшие фрагменты данных, которые браузер сохраняет на устройстве Пользователя.</li>
        <li>Они нужны для работы Сайта (запоминают выбранный город и согласие на использование cookie) и для статистики посещаемости сервисом Яндекс Метрика (ООО «Яндекс»): посещения, переходы, клики и действия на страницах (Вебвизор).</li>
        <li>Продолжая пользоваться Сайтом, Пользователь соглашается с использованием файлов cookie. Отключить или удалить cookie можно в настройках браузера, при этом часть функций Сайта может работать неправильно.</li>
      </ol>
    </li>

    <li>Цели обработки персональных данных
      <ol>
        <li>Идентификация Пользователя для обработки заявок на подключение услуг связи.</li>
        <li>Установление обратной связи: направление уведомлений, запросов, касающихся использования Сайта и оказания услуг.</li>
        <li>Определение места нахождения Пользователя для обеспечения безопасности и предотвращения мошенничества.</li>
        <li>Подтверждение достоверности предоставленных Пользователем данных.</li>
      </ol>
    </li>

    <li>Порядок передачи данных третьим лицам
      <ol>
        <li>Персональные данные Пользователя остаются конфиденциальными и не передаются третьим лицам, за исключением случаев, прямо предусмотренных настоящей Политикой и законодательством РФ.</li>
        <li>«Передача персональных данных: Сайт оказывает техническое содействие ПАО «Ростелеком» в целях оформления заявки на подключение услуг связи. Вся обработка и передача введенных Пользователем данных осуществляются в информационные системы ПАО «Ростелеком» (в том числе ЕИССД) через уполномоченного представителя — ООО «МС Холдинг», действующего на основании агентского договора с ПАО «Ростелеком». Окончательным оператором, ответственным за хранение и обработку данных, является ПАО «Ростелеком». Пользователь дает согласие на указанную передачу данных в целях заключения договора оказания услуг связи.»</li>
        <li>Сайт не продает и не передает персональные данные третьим лицам в маркетинговых целях.</li>
      </ol>
    </li>

    <li>Сроки обработки и хранения данных
      <ol>
        <li>Персональные данные хранятся на Сайте в течение срока, необходимого для обработки заявки, либо до момента отзыва согласия на обработку персональных данных Пользователем.</li>
        <li>После обработки заявки данные могут быть переданы и храниться в системах Партнера в соответствии с их внутренними политиками и законодательством РФ.</li>
      </ol>
    </li>

    <li>Меры защиты данных
      <ol>
        <li>Администрация Сайта принимает необходимые и достаточные организационные и технические меры для защиты персональных данных Пользователя от неправомерного или случайного доступа, уничтожения, изменения, блокирования, копирования, распространения.</li>
      </ol>
    </li>

    <li>Порядок отзыва согласия
      <ol>
        <li>Пользователь может отозвать свое согласие на обработку персональных данных, направив заявление на адрес электронной почты оператора: <a href="mailto:manager@rt-line.ru" style="color: var(--rt-purple); text-decoration: underline;">manager@rt-line.ru</a>.</li>
        <li>Оператор прекращает обработку персональных данных в течение 30 календарных дней с момента получения заявления, за исключением случаев, предусмотренных действующим законодательством.</li>
      </ol>
    </li>

    <li>Контактная информация
      <ol>
        <li>Оператором персональных данных, обрабатывающим данные на Сайте, является лицо, указанное в реквизитах агентского договора с ПАО «Ростелеком». По вопросам обработки персональных данных обращайтесь по электронной почте: <a href="mailto:manager@rt-line.ru" style="color: var(--rt-purple); text-decoration: underline;">manager@rt-line.ru</a>.</li>
      </ol>
    </li>
</ol>
POLICY;
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Политика конфиденциальности - rt-line.ru</title>
    <meta name="description" content="Политика конфиденциальности сайта rt-line.ru: какие данные обрабатываются, зачем, кому передаются и как отозвать согласие.">
    <link rel="canonical" href="https://rt-line.ru/privacy">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        /* как окно политики на главной */
        :root { --bg1: #fafafe; --bg2: #f0ebff; --card: #fff; --ink: #1f1235; --ink2: #3a2a5a; --accent: #7c4dff; --rt-purple: #7c4dff; }
        @media (prefers-color-scheme: dark) {
            :root { --bg1: #0f0a1c; --bg2: #1a1230; --card: #1a1230; --ink: #fff; --ink2: #c4b5e6; --accent: #9b6eff; --rt-purple: #9b6eff; }
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Inter', system-ui, -apple-system, 'Segoe UI', Roboto, Arial, sans-serif;
            background: linear-gradient(135deg, var(--bg1) 0%, var(--bg2) 100%);
            color: var(--ink); line-height: 1.6; padding: 40px 20px; min-height: 100vh;
        }
        .privacy-container {
            max-width: 1000px; margin: 0 auto; background: var(--card); border-radius: 24px;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.08); padding: 40px 48px;
        }
        .back { display: inline-block; margin-bottom: 20px; font-size: 14px; color: var(--accent); text-decoration: none; }
        .back:hover { text-decoration: underline; }
        h1 {
            font-size: 32px; font-weight: 700; color: var(--ink); margin-bottom: 8px; padding-bottom: 16px;
            border-bottom: 3px solid var(--accent); display: inline-block;
        }
        /* разделы «1. Общие положения», пункты «1.1.» */
        ol.policy-tree { list-style: none; counter-reset: sec; }
        ol.policy-tree > li { counter-increment: sec; font-size: 22px; font-weight: 600; color: var(--ink); margin: 28px 0 0; }
        ol.policy-tree > li::before { content: counter(sec) ". "; }
        ol.policy-tree > li > ol { list-style: none; counter-reset: sub; margin-top: 14px; }
        ol.policy-tree > li > ol > li {
            counter-increment: sub; font-size: 15px; font-weight: 400; color: var(--ink2); line-height: 1.55; margin-bottom: 12px;
        }
        ol.policy-tree > li > ol > li::before { content: counter(sec) "." counter(sub) ". "; }
        ol.policy-tree ul { padding-left: 25px; margin: 8px 0 4px; }
        ol.policy-tree ul li { margin-bottom: 6px; }
        strong { color: var(--ink); }
        a { color: var(--accent); overflow-wrap: anywhere; }
        @media (max-width: 768px) {
            body { padding: 16px 12px 32px; }
            .privacy-container { padding: 24px 20px; border-radius: 18px; }
            h1 { font-size: 26px; }
            ol.policy-tree > li { font-size: 19px; }
        }
    </style>
</head>
<body>
    <main class="privacy-container">
        <a class="back" href="/">&larr; На главную</a><br>
        <?= $text ?>
    </main>
</body>
</html>