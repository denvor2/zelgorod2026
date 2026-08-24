<?php
// =====================================================
// 0. ПОДКЛЮЧЕНИЕ ЯДРА BITRIX
// =====================================================
if (file_exists($_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_before.php')) {
    define('BX_CRONTAB', true);
    require_once($_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_before.php');
    CModule::IncludeModule('iblock');
    CModule::IncludeModule('crm');
    CModule::IncludeModule('forum');
    CModule::IncludeModule('socialnetwork');
    CModule::IncludeModule('tasks');
}

// =====================================================
// 1. КОНФИГУРАЦИЯ
// =====================================================
$sourceWebhook = 'https://cp.zelgorod.ru/rest/1/vmz59pk3vvkm6j8e/';

// Файлы для хранения данных
$dealsFile = __DIR__ . '/deals_data.json';
$tasksFile = __DIR__ . '/tasks_data.json';
$commentsFile = __DIR__ . '/deal_comments.json';
$stateFile = __DIR__ . '/last_exported_deal_id.txt';

// Сколько сделок обрабатывать за один запуск
$exportLimit = 5000;

// Лог
$logFile = __DIR__ . '/export_deals.log';

// =====================================================
// 2. ЛОГИРОВАНИЕ
// =====================================================
function writeLog($message, $logFile) {
    $timestamp = date('Y-m-d H:i:s');
    if (is_array($message) || is_object($message)) {
        $message = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
    $logMessage = "[$timestamp] $message\n";
    file_put_contents($logFile, $logMessage, FILE_APPEND);
}

function writeLogSection($title, $logFile) {
    writeLog("", $logFile);
    writeLog("=== " . str_repeat("=", 50), $logFile);
    writeLog("=== " . $title, $logFile);
    writeLog("=== " . str_repeat("=", 50), $logFile);
}

// =====================================================
// 3. REST
// =====================================================
function restCall($url, $params = [], $method = 'POST') {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);

    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
    } else {
        curl_setopt($ch, CURLOPT_URL, $url . '?' . http_build_query($params));
    }

    $response = curl_exec($ch);
    $error = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($error) {
        return ['error' => $error, 'http_code' => $httpCode];
    }
    return json_decode($response, true);
}

// =====================================================
// 5. МАППИНГ ЗНАЧЕНИЙ
// =====================================================
$valueMapping = [
    // Тип объекта (278, 286) -> UF_CRM_1751525313
    '278' => [564 => 439, 597 => 441, 598 => 1021, 599 => 1019, 600 => 1027, 601 => 1023],
    '286' => [578 => 439, 579 => 441, 580 => 1021, 581 => 1019, 582 => 1027, 583 => 1023],
    
    // Количество комнат (274, 282, 290) -> UF_CRM_1755596129919
    '274' => [558 => 219, 559 => 221, 560 => 223, 561 => 225, 562 => 227],
    '282' => [573 => 219, 574 => 221, 575 => 223, 576 => 225, 577 => 227],
    '290' => [588 => 219, 589 => 221, 590 => 223, 591 => 225, 592 => 227],
    
    // Балкон (234) -> UF_CRM_1754914000616
    '234' => [534 => 155, 535 => 183, 536 => 185, 537 => 157, 538 => 189, 539 => 191, 540 => 195, 541 => 197, 549 => 199, 621 => 193, 622 => 187, 543 => 181],
    
    // Куда выходят окна (141) -> UF_CRM_1755516678907
    '141' => [339 => 169, 340 => 167, 341 => 171, 551 => 169],
    
    // Количество лифтов (180) -> UF_CRM_1755517959752
    '180' => [417 => 201, 418 => 203, 419 => 209, 443 => 205, 444 => 211],
    
    // Свободна (145) -> UF_CRM_1755599105625
    '145' => [351 => 261, 352 => 263],
    
    // Доля (146) -> UF_CRM_1755599251722
    '146' => [353 => 265, 354 => 267, 355 => 269, 356 => 271, 357 => 273, 358 => 275, 359 => 277, 360 => 279, 361 => 281, 545 => 283, 546 => 285, 547 => 287, 719 => 289],
    
    // Статус / Апартаменты (338) -> UF_CRM_1755600351658
    '338' => [702 => 293, 703 => 291],
    
    // Материал дома (155, 137, 215) -> UF_CRM_1751522132
    '155' => [378 => 391, 379 => 371, 380 => 375, 611 => 391, 612 => 371, 613 => 385, 614 => 365],
    '137' => [332 => 383, 333 => 371, 334 => 1707, 619 => 1711, 620 => 1723],
    '215' => [499 => 371, 500 => 383, 501 => 1707, 502 => 1711, 503 => 1723, 504 => 395],
    
    // Материал стен (299) -> UF_CRM_1751521853
    '299' => [602 => 241, 603 => 237, 604 => 259, 605 => 235, 606 => 257, 607 => 243, 608 => 239, 609 => 253, 610 => 251],
    
    // Санузел (140, 179) -> UF_CRM_1751523440
    '140' => [337 => 165, 338 => 163, 529 => 1335, 530 => 1331, 531 => 1333, 532 => 1337, 533 => 1339],
    '179' => [410 => 163, 411 => 165, 412 => 165],
    
    // Состояние / Ремонт (142) -> UF_CRM_1751521671
    '142' => [342 => 471, 343 => 177, 344 => 173, 345 => 177, 346 => 151, 347 => 179, 348 => 151, 349 => 175, 350 => 179, 712 => 173, 713 => 177, 714 => 1405],
    
    // Категория земли (192) -> UF_CRM_1751522199
    '192' => [447 => 405, 448 => 407, 449 => 409],
    
    // Газ (151, 166) -> UF_CRM_1755687126
    '151' => [362 => 351, 363 => 347, 364 => 345, 365 => 345, 366 => 351],
    '166' => [400 => 351, 401 => 345],
    
    // Свет (152, 167) -> UF_CRM_1755688569
    '152' => [368 => 429, 369 => 433, 370 => 431],
    '167' => [402 => 431, 403 => 429, 404 => 433],
    
    // Вода (153, 168) -> UF_CRM_1755687381
    '153' => [371 => 361, 372 => 363, 373 => 359, 374 => 361],
    '168' => [406 => 361, 407 => 359],
    
    // Канализация (209) -> UF_CRM_1755687287
    '209' => [486 => 353],
    
    // Реклама (188) -> UF_CRM_1756122734986
    '188' => [438 => 985, 442 => 987, 523 => 989, 615 => 991, 526 => 993, 521 => 995],
    
    // Тип здания (200) -> UF_CRM_1756122250407
    '200' => [461 => 845, 462 => 939, 463 => 921, 464 => 927, 465 => 911, 516 => 911, 517 => 843, 518 => 903, 519 => 903, 520 => 903],
    
    // Вход (202, 341) -> UF_CRM_1756121348369
    '202' => [472 => 815, 473 => 811],
    '341' => [715 => 815, 716 => 813],
    
    // Класс БЦ (214) -> UF_CRM_1762522717
    '214' => [493 => 1651, 494 => 1653, 495 => 1655, 496 => 1659, 497 => 1661],
    
    // Тип НДС (339) -> UF_CRM_1761832720
    '339' => [704 => 1411, 706 => 1413],
    
    // Тип парковки (340) -> UF_CRM_1762517314
    '340' => [707 => 1663, 708 => 1635, 709 => 1633, 710 => 1631, 711 => 1631],
    
    // Тип аренды (342) -> UF_CRM_1763039114
    '342' => [717 => 1691, 718 => 1689],
    
    // Операция / Тип договора (127) -> UF_CRM_1756122509790
    '127' => [331 => 983, 330 => 983, 328 => 981, 329 => 981],

    // --- ДОБАВЛЕНЫ НОВЫЕ ПОЛЯ ИЗ ФАЙЛА ---
    // Разрешенное использование земли (156) -> UF_CRM_1755687998
    '156' => [
        381 => 415, 525 => 415,  // Садоводство
        382 => 427,              // Иное
        383 => 423,              // Огородничество
        384 => 419,              // ЛПХ
        385 => 421,              // ИЖС
        527 => 417, 616 => 417, 617 => 417,  // Дачное хозяйство
        550 => 427,              // Иное 
        553 => 425,              // Фермерское хозяйство
    ],
    // Рекомендуемое назначение (201) -> UF_CRM_1761833496
    '201' => [
        466 => 1623,  // Банк
        467 => 1455,  // Продукты
        468 => 1441,  // Салон красоты
        469 => 1625,  // Турагентство
        470 => 1451,  // Медицинский центр
        471 => 1823,  // Шоу-рум
    ],

    // --- БУЛЕВЫЕ ПОЛЯ (Галочки) ---
    '256' => [555 => 'N', 554 => 'Y'], // Торг
    '257' => [556 => 'Y', 557 => 'N'], // Ипотека
    '181' => [420 => 'Y', 421 => 'N'], // Холодильник
    '182' => [422 => 'Y', 423 => 'N'], // Телевизор
    '183' => [424 => 'Y', 425 => 'N'], // Стиральная машина
    '184' => [426 => 'Y', 427 => 'N'], // Интернет
    '185' => [428 => 'Y', 429 => 'N'], // Мебель
    '328' => [692 => 'Y', 693 => 'N'], // Посудомоечная машина
    '329' => [694 => 'Y', 695 => 'N'], // Встроенная техника
    '330' => [696 => 'Y', 697 => 'N'], // Проживание с детьми
    '331' => [698 => 'Y', 699 => 'N'], // Проживание с животными
    '332' => [700 => 'Y', 701 => 'N'], // Мебель на кухне
    '186' => [430 => 'Y', 431 => 'N'], // Возможность регистрации
    '205' => [478 => 'Y', 479 => 'N'], // Кондиционирование
    '190' => [445 => 'Y'],             // Выгружать в рекламу
    '187' => [432 => 'Y', 433 => 'N', 618 => 'N'], // Вторичка
];

// =====================================================
// 6. ВСПОМОГАТЕЛЬНЫЕ ФУНКЦИИ
// =====================================================
function getPropValue($data, $key) {
    if (!isset($data[$key])) return null;
    $value = $data[$key];
    if (is_array($value) && isset($value['value'])) {
        return $value['value'];
    }
    if (is_array($value) && isset($value[0]['value'])) {
        $result = [];
        foreach ($value as $item) {
            $result[] = $item['value'];
        }
        return $result;
    }
    return $value;
}

function mapValue($propId, $value, $mapping) {
    if ($value === null || $value === '') return null;
    if (is_array($value)) {
        $result = [];
        foreach ($value as $item) {
            if (isset($mapping[$propId][$item])) {
                $result[] = $mapping[$propId][$item];
            }
        }
        return !empty($result) ? $result : null;
    }
    return $mapping[$propId][$value] ?? null;
}

// =====================================================
// 8. МАППИНГ СВОЙСТВ
// =====================================================
$propertyMapping = [
    // === ГЕОГРАФИЯ ===
    'PROPERTY_114' => ['uf' => 'UF_CRM_1751561027', 'name' => 'Субъект', 'map' => 'text', 'append' => true],
    'PROPERTY_116' => ['uf' => 'UF_CRM_1751521561', 'name' => 'Населенный пункт', 'map' => 'text'],
    'PROPERTY_118' => ['uf' => 'UF_CRM_1751561027', 'name' => 'Улица', 'map' => 'append'],
    'PROPERTY_119' => ['uf' => 'UF_CRM_1751521561', 'name' => 'Номер дома', 'map' => 'append'],
    'PROPERTY_121' => ['uf' => 'UF_CRM_1756121235', 'name' => 'Квартира', 'map' => 'append'],
    'PROPERTY_122' => ['uf' => 'UF_CRM_1751521578', 'name' => 'Номер участка', 'map' => 'append'],
    'PROPERTY_279' => ['uf' => 'UF_CRM_1751561027', 'name' => 'Субъект (2)', 'map' => 'text', 'append' => true],
    'PROPERTY_287' => ['uf' => 'UF_CRM_1751561027', 'name' => 'Субъект (3)', 'map' => 'text', 'append' => true],
    'PROPERTY_296' => ['uf' => 'UF_CRM_1751561027', 'name' => 'Субъект (1)', 'map' => 'text', 'append' => true],
    'PROPERTY_316' => ['uf' => 'UF_CRM_1751561027', 'name' => 'Шоссе', 'map' => 'text', 'append' => true],
    'PROPERTY_317' => ['uf' => 'UF_CRM_1751561027', 'name' => 'Микрорайон', 'map' => 'text', 'append' => true],
    
    // === ЦЕНЫ ===
    'PROPERTY_128' => ['uf' => 'UF_CRM_1751523110', 'name' => 'Цена продажи'],
    'PROPERTY_159' => ['uf' => 'UF_CRM_1751523466', 'name' => 'Цена не более'],
    
    // === ЭТАЖИ ===
    'PROPERTY_129' => ['uf' => 'UF_CRM_1751522306', 'name' => 'Этаж'],
    'PROPERTY_130' => ['uf' => 'UF_CRM_1751522330', 'name' => 'Этажность'],
    
    // === ПЛОЩАДИ ===
    'PROPERTY_131' => ['uf' => 'UF_CRM_1751521745', 'name' => 'Общая площадь'],
    'PROPERTY_132' => ['uf' => 'UF_CRM_1751522391', 'name' => 'Жилая площадь'],
    'PROPERTY_133' => ['uf' => 'UF_CRM_1751522418', 'name' => 'Кухня площадь'],
    'PROPERTY_136' => ['uf' => 'UF_CRM_1751522464', 'name' => 'Высота потолка'],
    'PROPERTY_147' => ['uf' => 'UF_CRM_1751521698', 'name' => 'Площадь участка'],
    'PROPERTY_148' => ['uf' => 'UF_CRM_1751964284577', 'name' => 'Площадь дома'],
    'PROPERTY_163' => ['uf' => 'UF_CRM_1751521723', 'name' => 'Площадь комм.недв.'],
    
    // === КОМНАТЫ ===
    'PROPERTY_134' => ['uf' => 'UF_CRM_1755596129919', 'name' => 'Количество комнат'],
    'PROPERTY_274' => ['uf' => 'UF_CRM_1755596129919', 'name' => 'Комнат (1)', 'map' => '274'],
    'PROPERTY_282' => ['uf' => 'UF_CRM_1755596129919', 'name' => 'Комнат (2)', 'map' => '282'],
    'PROPERTY_290' => ['uf' => 'UF_CRM_1755596129919', 'name' => 'Комнат (3)', 'map' => '290'],
    
    // === ТИПЫ ===
    'PROPERTY_137' => ['uf' => 'UF_CRM_1751522132', 'name' => 'Тип дома', 'map' => '137'],
    'PROPERTY_215' => ['uf' => 'UF_CRM_1751522132', 'name' => 'Тип дома', 'map' => '215'],
    'PROPERTY_278' => ['uf' => 'UF_CRM_1751525313', 'name' => 'Тип объекта (2)', 'map' => '278'],
    'PROPERTY_286' => ['uf' => 'UF_CRM_1751525313', 'name' => 'Тип объекта (3)', 'map' => '286'],
    
    // === КОММУНИКАЦИИ ===
    'PROPERTY_151' => ['uf' => 'UF_CRM_1755687126', 'name' => 'Газ', 'map' => '151'],
    'PROPERTY_152' => ['uf' => 'UF_CRM_1755688569', 'name' => 'Свет', 'map' => '152'],
    'PROPERTY_153' => ['uf' => 'UF_CRM_1755687381', 'name' => 'Вода', 'map' => '153'],
    'PROPERTY_166' => ['uf' => 'UF_CRM_1755687126', 'name' => 'Газ', 'map' => '166'],
    'PROPERTY_167' => ['uf' => 'UF_CRM_1755688569', 'name' => 'Свет', 'map' => '167'],
    'PROPERTY_168' => ['uf' => 'UF_CRM_1755687381', 'name' => 'Вода', 'map' => '168'],
    'PROPERTY_209' => ['uf' => 'UF_CRM_1755687287', 'name' => 'Канализация', 'map' => '209'],
    
    // === МАТЕРИАЛЫ ===
    'PROPERTY_155' => ['uf' => 'UF_CRM_1751522132', 'name' => 'Материал дома', 'map' => '155'],
    'PROPERTY_299' => ['uf' => 'UF_CRM_1751521853', 'name' => 'Материал стен', 'map' => '299'],
    
    // === СОСТОЯНИЕ ===
    'PROPERTY_142' => ['uf' => 'UF_CRM_1751521671', 'name' => 'Состояние / Ремонт', 'map' => '142'],
    
    // === САНУЗЕЛ ===
    'PROPERTY_140' => ['uf' => 'UF_CRM_1751523440', 'name' => 'Санузел', 'map' => '140'],
    'PROPERTY_179' => ['uf' => 'UF_CRM_1751523440', 'name' => 'Санузел', 'map' => '179'],
    
    // === БАЛКОН ===
    'PROPERTY_234' => ['uf' => 'UF_CRM_1754914000616', 'name' => 'Балкон (новый)', 'map' => '234'],
    
    // === ОКНА ===
    'PROPERTY_141' => ['uf' => 'UF_CRM_1755516678907', 'name' => 'Куда выходят окна', 'map' => '141'],
    
    // === ХАРАКТЕРИСТИКИ ===
    'PROPERTY_145' => ['uf' => 'UF_CRM_1755599105625', 'name' => 'Свободна', 'map' => '145'],
    'PROPERTY_146' => ['uf' => 'UF_CRM_1755599251722', 'name' => 'Доля', 'map' => '146'],
    'PROPERTY_180' => ['uf' => 'UF_CRM_1755517959752', 'name' => 'Количество лифтов', 'map' => '180'],
    'PROPERTY_187' => ['uf' => 'UF_CRM_1751522732', 'name' => 'Вторичка', 'map' => '187'],
    'PROPERTY_338' => ['uf' => 'UF_CRM_1755600351658', 'name' => 'Апартаменты', 'map' => '338'],
    
    // === УДОБСТВА (Булевые) ===
    'PROPERTY_181' => ['uf' => 'UF_CRM_1751522857', 'name' => 'Холодильник', 'map' => '181'],
    'PROPERTY_182' => ['uf' => 'UF_CRM_1751522873', 'name' => 'Телевизор', 'map' => '182'],
    'PROPERTY_183' => ['uf' => 'UF_CRM_1751522888', 'name' => 'Стиральная машина', 'map' => '183'],
    'PROPERTY_184' => ['uf' => 'UF_CRM_1751522910', 'name' => 'Интернет', 'map' => '184'],
    'PROPERTY_185' => ['uf' => 'UF_CRM_1751523003', 'name' => 'Мебель', 'map' => '185'],
    'PROPERTY_328' => ['uf' => 'UF_CRM_1751523018', 'name' => 'Посудомоечная машина', 'map' => '328'],
    'PROPERTY_329' => ['uf' => 'UF_CRM_1751523036', 'name' => 'Встроенная техника', 'map' => '329'],
    'PROPERTY_330' => ['uf' => 'UF_CRM_1751523051', 'name' => 'Проживание с детьми', 'map' => '330'],
    'PROPERTY_331' => ['uf' => 'UF_CRM_1751523072', 'name' => 'Проживание с животными', 'map' => '331'],
    'PROPERTY_332' => ['uf' => 'UF_CRM_1751523089', 'name' => 'Мебель на кухне', 'map' => '332'],
    
    // === ЦЕНЫ/ФИНАНСЫ ===
    'PROPERTY_256' => ['uf' => 'UF_CRM_1751523209', 'name' => 'Торг', 'map' => '256'],
    'PROPERTY_257' => ['uf' => 'UF_CRM_1751523184', 'name' => 'Ипотека', 'map' => '257'],
    
    // === РЕКЛАМА ===
    'PROPERTY_188' => ['uf' => 'UF_CRM_1756122734986', 'name' => 'Реклама', 'map' => '188'],
    'PROPERTY_190' => ['uf' => 'UF_CRM_1751525957', 'name' => 'Выгружать на рекламные площадки', 'map' => '190'],
    
    // === КАТЕГОРИИ ===
    'PROPERTY_192' => ['uf' => 'UF_CRM_1751522199', 'name' => 'Категория земли', 'map' => '192'],
    'PROPERTY_200' => ['uf' => 'UF_CRM_1756122250407', 'name' => 'Тип здания', 'map' => '200'],
    
    // === ВХОД ===
    'PROPERTY_202' => ['uf' => 'UF_CRM_1756121348369', 'name' => 'Вход в помещение', 'map' => '202'],
    'PROPERTY_341' => ['uf' => 'UF_CRM_1756121348369', 'name' => 'Вход', 'map' => '341'],
    'PROPERTY_339' => ['uf' => 'UF_CRM_1761832720', 'name' => 'Тип НДС', 'map' => '339'],
    'PROPERTY_340' => ['uf' => 'UF_CRM_1762517314', 'name' => 'Тип парковки', 'map' => '340'],
    'PROPERTY_342' => ['uf' => 'UF_CRM_1763039114', 'name' => 'Тип аренды', 'map' => '342'],
    'PROPERTY_127' => ['uf' => 'UF_CRM_1756122509790', 'name' => 'Операция', 'map' => '127'],
    'PROPERTY_214' => ['uf' => 'UF_CRM_1762522717', 'name' => 'Класс БЦ', 'map' => '214'],
    'PROPERTY_205' => ['uf' => 'UF_CRM_1751522831', 'name' => 'Кондиционирование', 'map' => '205'],
    'PROPERTY_186' => ['uf' => 'UF_CRM_1751522732', 'name' => 'Регистрация', 'map' => '186'],
    'PROPERTY_198' => ['uf' => 'UF_CRM_1751523616', 'name' => 'Описание для рекламы'],
    'PROPERTY_160' => ['uf' => 'COMMENTS', 'name' => 'Комментарии'],

    // === ДОБАВЛЕНЫ НОВЫЕ ПОЛЯ ===
    'PROPERTY_156' => ['uf' => 'UF_CRM_1755687998', 'name' => 'Разрешенное использование земли', 'map' => '156'],
    'PROPERTY_201' => ['uf' => 'UF_CRM_1761833496', 'name' => 'Рекомендуемое назначение', 'map' => '201'],
];

$textMaps = [
    '114' => [413 => 'Москва', 414 => 'Московская область', 415 => 'Тверская область', 548 => 'Краснодарский край', 623 => 'Калужская область', 624 => 'Ярославская область', 720 => 'Волгоградская область', 728 => 'Ростовская область', 730 => 'Нижегородская область'],
    '116' => [1097 => 'Бирево', 1223 => 'Стрелково'],
    '279' => [569 => 'Москва', 570 => 'Московская область', 571 => 'Тверская область', 572 => 'Краснодарский край'],
    '287' => [584 => 'Москва', 585 => 'Московская область', 586 => 'Тверская область', 587 => 'Краснодарский край'],
    '296' => [593 => 'Москва', 594 => 'Московская область', 595 => 'Тверская область', 596 => 'Краснодарский край', 625 => 'Ярославская область'],
    '316' => [626 => 'Алтуфьевское', 627 => 'Большое Московское кольцо', 628 => 'Боровское', 629 => 'Быковское', 630 => 'Варшавское', 631 => 'Внуковское', 632 => 'Володарское', 633 => 'Волоколамское', 634 => 'Горьковское', 635 => 'Дмитровское', 636 => 'Домодедовское', 637 => 'Егорьевское', 638 => 'Ильинское', 639 => 'Калужское', 640 => 'Каспий', 641 => 'Каширское', 642 => 'Киевское', 643 => 'Кудиновское', 644 => 'Куркинское', 645 => 'Ленинградское', 646 => 'Малое Московское кольцо', 647 => 'Машкинское', 648 => 'Международное', 649 => 'Минское', 650 => 'Можайское', 651 => 'Монинское', 652 => 'Москва - Аэропорт Домодедово, А-105', 653 => 'Москва-Санкт-Петербург, M-11', 654 => 'Новокаширское', 655 => 'Новорижское', 656 => 'Новорязанское', 657 => 'Новосходненское', 658 => 'Новоугличское', 659 => 'Носовихинское', 660 => 'Осташковское', 661 => 'Подушкинское', 662 => 'Путилковское', 663 => 'Пятницкое', 664 => 'Рогачевское', 665 => 'Рублево-Успенское', 666 => 'Рублевское', 667 => 'Рязанское', 668 => 'Северный объезд Одинцова', 669 => 'Сергиев Посад - Череповец', 670 => 'Симферопольское', 671 => 'Сколковское', 672 => 'Фряновское', 673 => 'Шереметьевское', 674 => 'Щелковское', 675 => 'Ярославское', 724 => 'Георгиевское'],
    '317' => [676 => 'Лесхоза', 677 => 'Кутузовский', 678 => 'Майданово', 679 => 'Школьный', 680 => 'Военный городок', 681 => 'Велтон Парк Новая Сходня', 682 => 'Рекинцо', 683 => 'Рекинцо-2', 684 => 'Поваровка', 685 => 'Механического завода №1', 686 => 'Сходня', 687 => 'Новые дома', 688 => 'Агробиостанция', 689 => '1-й Поселок', 690 => '2-й Поселок', 691 => 'Локомотивный', 721 => '1-ый микрорайон', 722 => 'Клин-9', 729 => 'городок Клин-5']
];


// =====================================================
// 4. ПОЛУЧЕНИЕ СДЕЛОК ПАЧКАМИ
// =====================================================
writeLogSection("ЭКСПОРТ СДЕЛОК В ФАЙЛЫ", $logFile);

// Читаем последний обработанный ID
$lastDealId = 0;
if (file_exists($stateFile)) {
    $lastDealId = (int) file_get_contents($stateFile);
}
writeLog("Старт с ID > {$lastDealId}, лимит: {$exportLimit}", $logFile);

$arFilter = ['>ID' => $lastDealId];
$arOrder = ['ID' => 'ASC'];
$dbDeals = CCrmDeal::GetListEx($arOrder, $arFilter, false, ['nTopCount' => $exportLimit], ['ID', 'TITLE', 'STAGE_ID', 'CONTACT_ID', 'OPPORTUNITY', 'CURRENCY_ID', 'ASSIGNED_BY_ID', 'OPENED', 'CLOSED', 'COMMENTS', 'SOURCE_ID', 'SOURCE_DESCRIPTION', 'ADDITIONAL_INFO', 'BEGINDATE', 'CLOSEDATE', 'TYPE_ID', 'UTM_SOURCE', 'UTM_MEDIUM', 'UTM_CAMPAIGN', 'UTM_CONTENT', 'UTM_TERM', 'UF_ELEMENT_ID']);

$dealsProcessed = 0;
$maxDealId = $lastDealId;

while ($deal = $dbDeals->Fetch()) {
    $dealId = $deal['ID'];
    $maxDealId = max($maxDealId, $dealId);
    $dealsProcessed++;

    writeLog("", $logFile);
    writeLog("Обработка сделки ID: {$dealId}", $logFile);

    // ---- Получение объекта (как в вашем скрипте) ----
    $elementId = $deal['UF_ELEMENT_ID'] ?? null;
    $elementData = [];
    if ($elementId) {
        $element = restCall($sourceWebhook . 'crm.product.get', ['ID' => $elementId]);
        if (!isset($element['error']) && $element && isset($element['result'])) {
            $elementData = $element['result'];
        }
    }

    // ---- Получение контакта ----
    $contactId = $deal['CONTACT_ID'] ?? null;
    $contactData = [];
    if ($contactId) {
        $contact = restCall($sourceWebhook . 'crm.contact.get', ['ID' => $contactId]);
        if (!isset($contact['error']) && $contact && isset($contact['result'])) {
            $contactData = $contact['result'];
        }
    }

    // ---- Получение задач ----
    $tasks = restCall($sourceWebhook . 'tasks.task.list', [
        'filter' => ['UF_CRM_TASK' => 'D_' . $dealId],
        'select' => ['ID', 'TITLE', 'DESCRIPTION', 'DEADLINE', 'PRIORITY', 'STATUS', 'RESPONSIBLE_ID', 'CREATED_BY']
    ]);
    $taskList = [];
    if ($tasks && isset($tasks['result'])) {
        $taskList = $tasks['result']['tasks'] ?? $tasks['result'] ?? [];
    }

    // ---- Сбор данных сделки (как в вашем скрипте) ----
    $newDeal = [];
    $newDeal['TITLE'] = trim($deal['TITLE'] ?? '');
    $sourceStageId = $deal['STAGE_ID'] ?? '';
    if (isset($stageMapping[$sourceStageId])) {
        $newDeal['STAGE_ID'] = $stageMapping[$sourceStageId];
    } else {
        $newDeal['STAGE_ID'] = '101';
    }
    $newDeal['OPPORTUNITY'] = $deal['OPPORTUNITY'] ?? 0;
    $newDeal['CURRENCY_ID'] = $deal['CURRENCY_ID'] ?? 'RUB';
    $newDeal['ASSIGNED_BY_ID'] = 1;
    $newDeal['OPENED'] = $deal['OPENED'] ?? 'Y';
    $newDeal['CLOSED'] = $deal['CLOSED'] ?? 'N';
    $newDeal['COMMENTS'] = $deal['COMMENTS'] ?? '';
    $newDeal['SOURCE_ID'] = $deal['SOURCE_ID'] ?? null;
    $newDeal['SOURCE_DESCRIPTION'] = $deal['SOURCE_DESCRIPTION'] ?? '';
    $newDeal['ADDITIONAL_INFO'] = $deal['ADDITIONAL_INFO'] ?? '';
    $newDeal['BEGINDATE'] = $deal['BEGINDATE'] ?? null;
    $newDeal['CLOSEDATE'] = $deal['CLOSEDATE'] ?? null;
    $newDeal['TYPE_ID'] = $deal['TYPE_ID'] ?? null;
    $newDeal['CONTACT_IDS'] = []; // контакт будет добавлен отдельно
    $newDeal['UTM_SOURCE'] = $deal['UTM_SOURCE'] ?? '';
    $newDeal['UTM_MEDIUM'] = $deal['UTM_MEDIUM'] ?? '';
    $newDeal['UTM_CAMPAIGN'] = $deal['UTM_CAMPAIGN'] ?? '';
    $newDeal['UTM_CONTENT'] = $deal['UTM_CONTENT'] ?? '';
    $newDeal['UTM_TERM'] = $deal['UTM_TERM'] ?? '';

    // ---- Обработка свойств объекта ----
    foreach ($propertyMapping as $propKey => $config) {
        $ufField = $config['uf'];
        $fieldName = $config['name'] ?? $propKey;
        $mapId = $config['map'] ?? null;
        $isAppend = $config['append'] ?? false;

        $rawValue = getPropValue($elementData, $propKey);
        if ($rawValue === null || $rawValue === '') continue;

        if ($mapId === 'text') {
            $value = $textMaps[$mapId][$rawValue] ?? $rawValue;
            if ($isAppend && isset($newDeal[$ufField])) {
                $newDeal[$ufField] .= ', ' . $value;
            } else {
                $newDeal[$ufField] = $value;
            }
            continue;
        }

        if ($isAppend) {
            if (isset($newDeal[$ufField])) {
                $newDeal[$ufField] .= ', ' . $rawValue;
            } else {
                $newDeal[$ufField] = $rawValue;
            }
            continue;
        }

        if ($mapId && isset($valueMapping[$mapId])) {
            $mapped = mapValue($mapId, $rawValue, $valueMapping);
            if ($mapped !== null && $mapped !== '') {
                $newDeal[$ufField] = $mapped;
            }
            continue;
        }

        $newDeal[$ufField] = $rawValue;
    }

    // ---- Есть свет ----
    $lightValues = ['368', '369', '403', '404'];
    $hasLight = null;
    foreach (['PROPERTY_152', 'PROPERTY_167'] as $propKey) {
        $val = getPropValue($elementData, $propKey);
        if ($val !== null) {
            if (in_array($val, $lightValues)) {
                $hasLight = 'Y';
                break;
            } elseif ($val == '370' || $val == '402') {
                $hasLight = 'N';
                break;
            }
        }
    }
    if ($hasLight !== null) {
        $newDeal['UF_CRM_1762516317'] = $hasLight;
    }

    // ---- Ссылка на объект ----
    if (!empty($elementId)) {
        $newDeal['UF_CRM_1751521312'] = 'https://cp.zelgorod.ru/crm/product/show/' . $elementId . '/';
    }

    // ---- ФОТО (через ядро) ----
    $photosForCloud = [];
    if (!empty($elementId) && function_exists('CIBlockElement::GetProperty')) {
        $filePropIds = [
            126 => 'MORE_PHOTO',
            233 => 'PHOTO_PANORAMA',
            302 => 'FILE_1',
            303 => 'FILE_2',
            304 => 'FILE_3',
            305 => 'FILE_4',
            244 => 'FILE_WEBDAV',
        ];
        foreach ($filePropIds as $propId => $propName) {
            $rsProp = CIBlockElement::GetProperty(30, $elementId, [], ['ID' => $propId]);
            while ($arProp = $rsProp->Fetch()) {
                $fileId = $arProp['VALUE'];
                if (empty($fileId)) continue;
                $fileArray = CFile::GetFileArray($fileId);
                if (!$fileArray) continue;
                $fullPath = $_SERVER['DOCUMENT_ROOT'] . $fileArray['SRC'];
                if (!file_exists($fullPath)) continue;
                $content = file_get_contents($fullPath);
                if ($content === false) continue;
                $extension = pathinfo($fileArray['ORIGINAL_NAME'], PATHINFO_EXTENSION) ?: 'jpg';
                $fileName = "photo_{$fileId}.{$extension}";
                $photosForCloud[] = [
                    'fileData' => [
                        'fileName' => $fileName,
                        'fileContent' => base64_encode($content)
                    ]
                ];
            }
        }
        if (count($photosForCloud) > 20) {
            $photosForCloud = array_slice($photosForCloud, 0, 20);
        }
    }
    if (!empty($photosForCloud)) {
        $newDeal['UF_CRM_1751554338'] = $photosForCloud;
    }

    // ---- Запись сделки в файл ----
    $dealRecord = [
        'deal' => $newDeal,
        'object' => $elementData,
        'contact' => $contactData,
        'photos' => $photosForCloud,
        'deal_id' => $dealId,
    ];
    file_put_contents($dealsFile, json_encode($dealRecord, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);

    // ---- Комментарии к сделке ----
    $comments = restCall($sourceWebhook . 'crm.timeline.comment.list', [
        'filter' => ['ENTITY_ID' => $dealId, 'ENTITY_TYPE' => 'deal'],
        'order' => ['CREATED' => 'ASC'],
    ]);
    if ($comments && isset($comments['result']) && !empty($comments['result'])) {
        foreach ($comments['result'] as $comment) {
            $commentRecord = [
                'deal_id' => $dealId,
                'comment' => $comment,
            ];
            file_put_contents($commentsFile, json_encode($commentRecord, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
        }
    }

    // ---- Задачи ----
    if (!empty($taskList)) {
        foreach ($taskList as $task) {
            $taskId = $task['id'] ?? null;
            if (!$taskId) continue;
            $taskFull = restCall($sourceWebhook . 'tasks.task.get', ['taskId' => $taskId]);
            if (!$taskFull || !isset($taskFull['result']['task'])) continue;
            $taskData = $taskFull['result']['task'];

            // Получаем комментарии к задаче через ядро
            $taskComments = [];
            $forumId = $taskData['FORUM_ID'] ?? null;
            $topicId = $taskData['FORUM_TOPIC_ID'] ?? null;
            if ($forumId && $topicId && class_exists('CForumMessage')) {
                $arOrder = ['ID' => 'ASC'];
                $arFilter = ['TOPIC_ID' => $topicId, 'FORUM_ID' => $forumId, 'APPROVED' => 'Y'];
                $dbMessages = CForumMessage::GetList($arOrder, $arFilter);
                while ($arMessage = $dbMessages->GetNext()) {
                    $text = $arMessage['POST_MESSAGE'] ?? '';
                    if (empty($text)) continue;
                    $author = $arMessage['AUTHOR_NAME'] ?: 'Неизвестный';
                    $date = $arMessage['POST_DATE'] ? date('Y-m-d H:i:s', MakeTimeStamp($arMessage['POST_DATE'])) : date('Y-m-d H:i:s');
                    $taskComments[] = ['date' => $date, 'author' => $author, 'text' => strip_tags($text)];
                }
            }
            if (empty($taskComments) && class_exists('CSocNetLog')) {
                $arLogFilter = ['EVENT_ID' => 'tasks', 'SOURCE_ID' => $taskId];
                $dbLog = CSocNetLog::GetList(['LOG_DATE' => 'ASC'], $arLogFilter, false, false, ['ID']);
                if ($arLog = $dbLog->Fetch()) {
                    $arCommentFilter = ['LOG_ID' => $arLog['ID']];
                    $dbComments = CSocNetLogComment::GetList(['LOG_DATE' => 'ASC'], $arCommentFilter, false, false, ['LOG_DATE', 'MESSAGE', 'CREATED_BY_NAME']);
                    while ($arComment = $dbComments->Fetch()) {
                        $text = $arComment['MESSAGE'] ?? '';
                        if (empty($text)) continue;
                        $author = $arComment['CREATED_BY_NAME'] ?: 'Неизвестный';
                        $date = $arComment['LOG_DATE'] ? date('Y-m-d H:i:s', MakeTimeStamp($arComment['LOG_DATE'])) : date('Y-m-d H:i:s');
                        $taskComments[] = ['date' => $date, 'author' => $author, 'text' => strip_tags($text)];
                    }
                }
            }

            // Получаем файлы задачи через ядро
            $taskFiles = [];
            if (class_exists('CTaskFiles')) {
                $arFilter = ['TASK_ID' => $taskId];
                $dbFiles = CTaskFiles::GetList([], $arFilter);
                while ($arFile = $dbFiles->Fetch()) {
                    $fileId = $arFile['FILE_ID'];
                    if (empty($fileId)) continue;
                    $fileArray = CFile::GetFileArray($fileId);
                    if (!$fileArray) continue;
                    $fullPath = $_SERVER['DOCUMENT_ROOT'] . $fileArray['SRC'];
                    if (!file_exists($fullPath)) continue;
                    $content = file_get_contents($fullPath);
                    if ($content === false) continue;
                    $taskFiles[] = [
                        'name' => $fileArray['ORIGINAL_NAME'] ?: "file_{$fileId}",
                        'content' => base64_encode($content),
                    ];
                }
            }

            // Записываем задачу в файл
            $taskRecord = [
                'deal_id' => $dealId,
                'task' => $taskData,
                'comments' => $taskComments,
                'files' => $taskFiles,
            ];
            file_put_contents($tasksFile, json_encode($taskRecord, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
        }
    }

    // Логируем прогресс (каждые 100 сделок)
    if ($dealsProcessed % 100 == 0) {
        writeLog("Обработано {$dealsProcessed} сделок, текущий ID: {$dealId}", $logFile);
    }
}

// Сохраняем последний обработанный ID
if ($maxDealId > $lastDealId) {
    file_put_contents($stateFile, $maxDealId);
}

writeLog("", $logFile);
writeLog("ЭКСПОРТ ЗАВЕРШЁН. Обработано сделок: {$dealsProcessed}, последний ID: {$maxDealId}", $logFile);
writeLog("=== КОНЕЦ ЭКСПОРТА ===", $logFile);

echo "Экспорт завершён! Обработано сделок: {$dealsProcessed}\n";
echo "Данные сохранены в файлы:\n";
echo "   - {$dealsFile}\n";
echo "   - {$tasksFile}\n";
echo "   - {$commentsFile}\n";
echo "Состояние сохранено в: {$stateFile}\n";