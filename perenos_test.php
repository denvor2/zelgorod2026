<?php
// =====================================================
// 1. КОНФИГУРАЦИЯ
// =====================================================
$sourceWebhook = 'https://cp.zelgorod.ru/rest/1/vmz59pk3vvkm6j8e/';
$targetWebhook = 'https://zelgorod.bitrix24.ru/rest/1/s2odwtvzkb4zvqa0/';

$testDealId = 8609;

$logFile = __DIR__ . '/perenos_test.log';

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
function downloadFile($url) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    $content = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['content' => $content, 'httpCode' => $httpCode];
}
// =====================================================
// 4. ПОЛУЧАЕМ ДАННЫЕ
// =====================================================
writeLogSection("НАЧАЛО ПЕРЕНОСА СДЕЛКИ #{$testDealId}", $logFile);

$deal = restCall($sourceWebhook . 'crm.deal.get', ['ID' => $testDealId]);

if (isset($deal['error'])) {
    writeLog("❌ Ошибка: " . ($deal['error'] ?? 'Unknown'), $logFile);
    die("Ошибка: " . ($deal['error'] ?? 'Unknown'));
}

if (!$deal || !isset($deal['result'])) {
    writeLog("❌ Сделка #{$testDealId} не найдена", $logFile);
    die("Сделка не найдена");
}

$dealData = $deal['result'];
$elementId = $dealData['UF_ELEMENT_ID'] ?? null;
$contactId = $dealData['CONTACT_ID'] ?? null;

writeLog("✅ Сделка: " . trim($dealData['TITLE']) . " (ID: {$dealData['ID']})", $logFile);
writeLog("📎 UF_ELEMENT_ID: " . ($elementId ?: 'НЕ УКАЗАН'), $logFile);
writeLog("👤 CONTACT_ID: " . ($contactId ?: 'НЕ УКАЗАН'), $logFile);

// 4.2. Объект из инфоблока
$elementData = [];
if ($elementId) {
    writeLog("", $logFile);
    writeLog("📌 Шаг 2: Получение объекта (ID: {$elementId})", $logFile);

    // В коробке UF_ELEMENT_ID часто ссылается на инфоблок. crm.product.get может сработать, если каталог связан.
    $element = restCall($sourceWebhook . 'crm.product.get', ['ID' => $elementId]);

    if (!isset($element['error']) && $element && isset($element['result'])) {
        $elementData = $element['result'];
        writeLog("✅ Объект получен (ID: {$elementData['ID']})", $logFile);
    } else {
        writeLog("⚠️ Объект не найден через crm.product.get", $logFile);
    }
}

// 4.3. Контакт
$contactData = [];
if ($contactId) {
    writeLog("", $logFile);
    writeLog("📌 Шаг 3: Получение контакта (ID: {$contactId})", $logFile);

    $contact = restCall($sourceWebhook . 'crm.contact.get', ['ID' => $contactId]);

    if (!isset($contact['error']) && $contact && isset($contact['result'])) {
        $contactData = $contact['result'];
        writeLog("✅ Контакт: " . trim($contactData['NAME'] . ' ' . $contactData['LAST_NAME']) . " (ID: {$contactData['ID']})", $logFile);
    } else {
        writeLog("⚠️ Контакт не найден", $logFile);
    }
}

// 4.4. Задачи (ИСПРАВЛЕНО: фильтр по UF_CRM_TASK)
writeLog("", $logFile);
writeLog("📌 Шаг 4: Получение задач, привязанных к сделке", $logFile);

$tasks = restCall($sourceWebhook . 'tasks.task.list', [
    'filter' => ['UF_CRM_TASK' => 'D_' . $testDealId],
    'select' => ['ID', 'TITLE', 'DESCRIPTION', 'DEADLINE', 'PRIORITY', 'STATUS', 'RESPONSIBLE_ID', 'CREATED_BY']
]);

$taskList = [];
if ($tasks && isset($tasks['result'])) {
    $taskList = $tasks['result']['tasks'] ?? $tasks['result'] ?? [];
    if (!empty($taskList)) {
        writeLog("✅ Найдено задач: " . count($taskList), $logFile);
    } else {
        writeLog("ℹ️ Задач не найдено", $logFile);
    }
}

// =====================================================
// 5. МАППИНГ ЗНАЧЕНИЙ (ID из коробки → ID в облаке)
// ИСПРАВЛЕНО: Булевые поля теперь маппятся на 'Y' и 'N'
// ИСПРАВЛЕНО: ID списков сверены с JSON облака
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
// 7. СОЗДАЁМ КОНТАКТ
// =====================================================
$newContactId = null;
if (!empty($contactData)) {
    writeLog("", $logFile);
    writeLog("📌 Шаг 5: Создание контакта в облаке", $logFile);

    $contactFields = [
        'NAME' => $contactData['NAME'] ?? '',
        'LAST_NAME' => $contactData['LAST_NAME'] ?? '',
        'SECOND_NAME' => $contactData['SECOND_NAME'] ?? '',
        'PHONE' => $contactData['PHONE'] ?? [],
        'EMAIL' => $contactData['EMAIL'] ?? [],
        'ASSIGNED_BY_ID' => 1,
        'OPENED' => 'Y',
        'COMMENTS' => $contactData['COMMENTS'] ?? '',
    ];

    $newContact = restCall($targetWebhook . 'crm.contact.add', ['fields' => $contactFields]);

    if ($newContact && isset($newContact['result'])) {
        $newContactId = $newContact['result'];
        writeLog("✅ Контакт создан! ID: {$newContactId}", $logFile);
    } else {
        writeLog("❌ Ошибка создания контакта: " . print_r($newContact, true), $logFile);
    }
}

// =====================================================
// 8. МАППИНГ СВОЙСТВ (ПОЛНЫЙ СПИСОК)
// ИСПРАВЛЕНО: Субъекты (114, 279, 287, 296) теперь идут в Адрес (UF_CRM_1751561027)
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
// 9. СОБИРАЕМ ДАННЫЕ
// =====================================================
writeLog("", $logFile);
writeLog("📌 Шаг 6: Сбор данных для сделки", $logFile);

$newDeal = [];
$mappedCount = 0;

$newDeal['TITLE'] = trim($dealData['TITLE'] ?? '');
$newDeal['STAGE_ID'] = $dealData['STAGE_ID'] ?? '2';
$newDeal['OPPORTUNITY'] = $dealData['OPPORTUNITY'] ?? 0;
$newDeal['CURRENCY_ID'] = $dealData['CURRENCY_ID'] ?? 'RUB';
$newDeal['ASSIGNED_BY_ID'] = 1;
$newDeal['OPENED'] = $dealData['OPENED'] ?? 'Y';
$newDeal['CLOSED'] = $dealData['CLOSED'] ?? 'N';
$newDeal['COMMENTS'] = $dealData['COMMENTS'] ?? '';
$newDeal['SOURCE_ID'] = $dealData['SOURCE_ID'] ?? null;
$newDeal['SOURCE_DESCRIPTION'] = $dealData['SOURCE_DESCRIPTION'] ?? '';
$newDeal['ADDITIONAL_INFO'] = $dealData['ADDITIONAL_INFO'] ?? '';
$newDeal['BEGINDATE'] = $dealData['BEGINDATE'] ?? null;
$newDeal['CLOSEDATE'] = $dealData['CLOSEDATE'] ?? null;
$newDeal['TYPE_ID'] = $dealData['TYPE_ID'] ?? null;

if ($newContactId) {
    $newDeal['CONTACT_IDS'] = [$newContactId];
} else {
    $newDeal['CONTACT_IDS'] = [];
}

$newDeal['UTM_SOURCE'] = $dealData['UTM_SOURCE'] ?? '';
$newDeal['UTM_MEDIUM'] = $dealData['UTM_MEDIUM'] ?? '';
$newDeal['UTM_CAMPAIGN'] = $dealData['UTM_CAMPAIGN'] ?? '';
$newDeal['UTM_CONTENT'] = $dealData['UTM_CONTENT'] ?? '';
$newDeal['UTM_TERM'] = $dealData['UTM_TERM'] ?? '';

// =====================================================
// 10. ОБРАБОТКА СВОЙСТВ
// =====================================================
writeLog("", $logFile);
writeLog("📌 Шаг 7: Обработка свойств объекта", $logFile);

foreach ($propertyMapping as $propKey => $config) {
    $ufField = $config['uf'];
    $fieldName = $config['name'] ?? $propKey;
    $mapId = $config['map'] ?? null;
    $isAppend = $config['append'] ?? false;

    $rawValue = getPropValue($elementData, $propKey);
    
    if ($rawValue === null || $rawValue === '') {
        continue;
    }

    // Текстовый маппинг
    if ($mapId === 'text') {
        $value = $textMaps[$mapId][$rawValue] ?? $rawValue;
        if ($isAppend && isset($newDeal[$ufField])) {
            $newDeal[$ufField] .= ', ' . $value;
        } else {
            $newDeal[$ufField] = $value;
        }
        writeLog("   ✅ {$fieldName}: {$value}" . ($isAppend ? ' (добавлено)' : ''), $logFile);
        $mappedCount++;
        continue;
    }

    // Append (добавление к существующему полю)
    if ($isAppend) {
        if (isset($newDeal[$ufField])) {
            $newDeal[$ufField] .= ', ' . $rawValue;
        } else {
            $newDeal[$ufField] = $rawValue;
        }
        writeLog("   ✅ {$fieldName}: {$rawValue} (добавлено)", $logFile);
        $mappedCount++;
        continue;
    }

    // Маппинг ID
    if ($mapId && isset($valueMapping[$mapId])) {
        $mapped = mapValue($mapId, $rawValue, $valueMapping);
        if ($mapped !== null && $mapped !== '') {
            $newDeal[$ufField] = $mapped;
            writeLog("   ✅ {$fieldName}: {$rawValue} → " . (is_array($mapped) ? json_encode($mapped) : $mapped), $logFile);
            $mappedCount++;
        }
        continue;
    }

    // Обычное поле
    $newDeal[$ufField] = $rawValue;
    writeLog("   ✅ {$fieldName}: {$rawValue}", $logFile);
    $mappedCount++;
}

if (!empty($elementId)) {
    $newDeal['UF_CRM_1751521312'] = 'https://cp.zelgorod.ru/crm/product/show/' . $elementId . '/';
    writeLog("   ✅ Ссылка на объект: {$newDeal['UF_CRM_1751521312']}", $logFile);
}

writeLog("", $logFile);
writeLog("   📊 Собрано полей из инфоблока: {$mappedCount}", $logFile);

// =====================================================
// 11. ПЕРЕНОС ФОТО (УНИВЕРСАЛЬНЫЙ МЕТОД)
// =====================================================
writeLog("", $logFile);
writeLog("📌 Шаг 8: Перенос фотографий (универсальный метод)", $logFile);

$photosForCloud = [];

if (!empty($elementId)) {
    $photoCount = 0;
    
    // Получаем ВСЕ данные элемента с файлами
    $elementFull = restCall($sourceWebhook . 'crm.product.get', ['ID' => $elementId]);
    
    if ($elementFull && isset($elementFull['result'])) {
        $elementDataFull = $elementFull['result'];
        writeLog("   ✅ Данные элемента получены через REST", $logFile);
        
        // Все возможные поля с файлами
        $fileFields = [
            'PROPERTY_126' => 'Основные фото',
            'PROPERTY_233' => 'Панорама',
            'PROPERTY_302' => 'Презентация 1',
            'PROPERTY_303' => 'Презентация 2',
            'PROPERTY_304' => 'Презентация 3',
            'PROPERTY_305' => 'Презентация 4',
            'PROPERTY_244' => 'WebDAV',
        ];
        
        foreach ($fileFields as $fieldKey => $fieldName) {
            if (!isset($elementDataFull[$fieldKey])) {
                continue;
            }
            
            $files = $elementDataFull[$fieldKey];
            if (!is_array($files)) {
                $files = [$files];
            }
            
            foreach ($files as $fileInfo) {
                $fileId = null;
                $fileUrl = null;
                
                // Парсим информацию о файле
                if (is_array($fileInfo)) {
                    // Пробуем разные форматы данных
                    if (isset($fileInfo['id'])) {
                        $fileId = $fileInfo['id'];
                    } elseif (isset($fileInfo['value']) && is_array($fileInfo['value']) && isset($fileInfo['value']['id'])) {
                        $fileId = $fileInfo['value']['id'];
                    } elseif (isset($fileInfo['value']) && is_numeric($fileInfo['value'])) {
                        $fileId = $fileInfo['value'];
                    }
                    
                    // Ищем URL
                    if (isset($fileInfo['downloadUrl'])) {
                        $fileUrl = $fileInfo['downloadUrl'];
                    } elseif (isset($fileInfo['url'])) {
                        $fileUrl = $fileInfo['url'];
                    } elseif (isset($fileInfo['value']['downloadUrl'])) {
                        $fileUrl = $fileInfo['value']['downloadUrl'];
                    } elseif (isset($fileInfo['value']['url'])) {
                        $fileUrl = $fileInfo['value']['url'];
                    }
                } elseif (is_numeric($fileInfo)) {
                    $fileId = $fileInfo;
                } else {
                    continue;
                }
                
                if (!$fileId) {
                    continue;
                }
                
                $photoCount++;
                writeLog("   📸 Фото #{$photoCount} (ID: {$fileId}, поле: {$fieldName})", $logFile);
                
                // Если URL не найден в данных элемента, пробуем получить через другие методы
                if (!$fileUrl) {
                    // Способ 1: disk.file.get
                    $diskResponse = restCall($sourceWebhook . 'disk.file.get', ['id' => $fileId]);
                    if ($diskResponse && isset($diskResponse['result']['downloadUrl'])) {
                        $fileUrl = $diskResponse['result']['downloadUrl'];
                        writeLog("      📎 URL получен через disk.file.get", $logFile);
                    }
                }
                
                if (!$fileUrl) {
                    // Способ 2: crm.product.file.get
                    $fileResponse = restCall($sourceWebhook . 'crm.product.file.get', ['ID' => $fileId]);
                    if ($fileResponse && isset($fileResponse['result']['downloadUrl'])) {
                        $fileUrl = $fileResponse['result']['downloadUrl'];
                        writeLog("      📎 URL получен через crm.product.file.get", $logFile);
                    }
                }
                
                if (!$fileUrl) {
                    // Способ 3: Прямой доступ через crm.product.file.download
                    // Это может работать, если у REST есть такой метод
                    $fileUrl = $sourceWebhook . 'crm.product.file.download/?ID=' . $fileId;
                    writeLog("      📎 Используем прямой URL: {$fileUrl}", $logFile);
                }
                
                // Скачиваем файл
                if ($fileUrl) {
                    $ch = curl_init();
                    curl_setopt($ch, CURLOPT_URL, $fileUrl);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
                    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true); // Важно для редиректов
                    
                    // Добавляем заголовки для авторизации (если нужно)
                    // curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer YOUR_TOKEN']);
                    
                    $fileContent = curl_exec($ch);
                    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
                    curl_close($ch);
                    
                    if ($fileContent !== false && $httpCode == 200 && strlen($fileContent) > 100) {
                        // Определяем расширение
                        $extension = 'jpg';
                        $mimeMap = [
                            'image/jpeg' => 'jpg',
                            'image/jpg' => 'jpg',
                            'image/png' => 'png',
                            'image/gif' => 'gif',
                            'image/webp' => 'webp',
                            'image/bmp' => 'bmp',
                            'image/svg+xml' => 'svg',
                            'application/pdf' => 'pdf',
                        ];
                        
                        if ($contentType) {
                            foreach ($mimeMap as $mime => $ext) {
                                if (strpos($contentType, $mime) !== false) {
                                    $extension = $ext;
                                    break;
                                }
                            }
                        }
                        
                        $fileName = "photo_{$fileId}.{$extension}";
                        $photosForCloud[] = [
                            'fileData' => [
                                'fileName' => $fileName,
                                'fileContent' => base64_encode($fileContent)
                            ]
                        ];
                        
                        writeLog("      ✅ Скачано успешно (размер: " . round(strlen($fileContent) / 1024, 2) . " KB, тип: {$contentType})", $logFile);
                    } else {
                        writeLog("      ❌ Ошибка скачивания (HTTP: {$httpCode}, размер: " . strlen($fileContent) . " байт)", $logFile);
                    }
                } else {
                    writeLog("      ❌ Не удалось получить URL для файла", $logFile);
                }
            }
        }
    } else {
        writeLog("   ❌ Не удалось получить данные элемента через REST", $logFile);
    }
}

if (!empty($photosForCloud)) {
    if (count($photosForCloud) > 20) {
        $photosForCloud = array_slice($photosForCloud, 0, 20);
        writeLog("   ⚠️ Количество фото ограничено до 20", $logFile);
    }
    
    $newDeal['UF_CRM_1751554338'] = $photosForCloud;
    writeLog("   📊 Всего фото подготовлено к загрузке: " . count($photosForCloud), $logFile);
} else {
    writeLog("   ℹ️ Фотографий не найдено или не удалось загрузить", $logFile);
}

// =====================================================
// 12. СОЗДАЁМ СДЕЛКУ
// =====================================================
writeLog("", $logFile);
writeLog("📌 Шаг 9: Создание сделки в облаке", $logFile);

$result = restCall($targetWebhook . 'crm.deal.add', [
    'fields' => $newDeal
]);

if (isset($result['error'])) {
    writeLog("❌ ОШИБКА API: " . ($result['error'] ?? 'Unknown'), $logFile);
    if (!empty($result['error_description'])) {
        writeLog("   Описание: " . $result['error_description'], $logFile);
    }
    die("Ошибка при создании сделки. Смотри лог.");
}

if (!$result || !isset($result['result'])) {
    writeLog("❌ Неизвестная ошибка при создании сделки", $logFile);
    die("Ошибка при создании сделки. Смотри лог.");
}

$newDealId = $result['result'];
writeLog("", $logFile);
writeLog("✅✅✅ СДЕЛКА УСПЕШНО СОЗДАНА! ID: {$newDealId} ✅✅✅", $logFile);

// =====================================================
// 13. ПЕРЕНОС КОММЕНТАРИЕВ
// =====================================================
writeLog("", $logFile);
writeLog("📌 Шаг 10: Перенос комментариев к сделке", $logFile);

$comments = restCall($sourceWebhook . 'crm.timeline.comment.list', [
    'filter' => ['ENTITY_ID' => $testDealId, 'ENTITY_TYPE' => 'deal'],
    'order' => ['CREATED' => 'ASC'],
]);

if ($comments && isset($comments['result']) && !empty($comments['result'])) {
    $commentCount = 0;
    foreach ($comments['result'] as $comment) {
        $commentData = [
            'ENTITY_ID' => $newDealId,
            'ENTITY_TYPE' => 'deal',
            'COMMENT' => $comment['COMMENT'] ?? '',
            'AUTHOR_ID' => $comment['AUTHOR_ID'] ?? null,
            'CREATED' => $comment['CREATED'] ?? null,
        ];
        $addComment = restCall($targetWebhook . 'crm.timeline.comment.add', ['fields' => $commentData]);
        if ($addComment && isset($addComment['result'])) {
            $commentCount++;
        }
    }
    writeLog("   📊 Перенесено комментариев: {$commentCount}", $logFile);
} else {
    writeLog("   ℹ️ Комментариев к сделке нет", $logFile);
}
// =====================================================
// 14. ПЕРЕНОС ЗАДАЧ (ИСПРАВЛЕННАЯ ВЕРСИЯ)
// =====================================================
writeLog("", $logFile);
writeLog("📌 Шаг 11: Перенос задач", $logFile);

if (!empty($taskList)) {
    $taskCount = 0;
    foreach ($taskList as $task) {
        $taskId = $task['id'] ?? null;
        if (!$taskId) continue;
        
        writeLog("", $logFile);
        writeLog("   📝 Обработка задачи ID: {$taskId}", $logFile);
        
        // Получаем полную задачу
        $taskFull = restCall($sourceWebhook . 'tasks.task.get', ['taskId' => $taskId]);
        if (!$taskFull || !isset($taskFull['result']['task'])) {
            writeLog("   ❌ Не удалось получить данные задачи ID: {$taskId}", $logFile);
            continue;
        }
        $taskData = $taskFull['result']['task'];
        
        // Логируем полученные данные задачи
        writeLog("   📌 Название: " . ($taskData['title'] ?? 'Нет названия'), $logFile);
        writeLog("   📌 Статус: " . ($taskData['status'] ?? 'Не указан'), $logFile);
        
        // Собираем поля задачи
        $taskFields = [
            'TITLE' => $taskData['title'] ?? 'Задача из сделки',
            'DESCRIPTION' => $taskData['description'] ?? '',
            'RESPONSIBLE_ID' => 1,
            'CREATED_BY' => 1,
            'DEADLINE' => $taskData['deadline'] ?? null,
            'PRIORITY' => $taskData['priority'] ?? 2,
            'UF_CRM_TASK' => ['D_' . $newDealId],
        ];
        
        // Добавляем статус если есть
        if (isset($taskData['status'])) {
            $taskFields['STATUS'] = $taskData['status'];
        }
        
        // Добавляем дату создания если есть
        if (isset($taskData['createdDate'])) {
            $taskFields['CREATED_DATE'] = $taskData['createdDate'];
        }
        
        // Логируем отправляемые данные
        writeLog("   📤 Отправка: " . json_encode($taskFields, JSON_UNESCAPED_UNICODE), $logFile);
        
        $addTask = restCall($targetWebhook . 'tasks.task.add', ['fields' => $taskFields]);
        
        // Проверяем ответ
        if (isset($addTask['error'])) {
            writeLog("   ❌ Ошибка API: " . ($addTask['error'] ?? 'Unknown'), $logFile);
            if (!empty($addTask['error_description'])) {
                writeLog("   📝 Описание: " . $addTask['error_description'], $logFile);
            }
            continue;
        }
        
        // ИЗВЛЕКАЕМ ID НОВОЙ ЗАДАЧИ (исправлено)
        $newTaskId = null;
        if (isset($addTask['result'])) {
            if (is_numeric($addTask['result'])) {
                $newTaskId = $addTask['result'];
            } elseif (is_array($addTask['result'])) {
                // Пробуем разные варианты
                $newTaskId = $addTask['result']['ID'] ?? $addTask['result']['id'] ?? null;
                if (!$newTaskId && isset($addTask['result']['task'])) {
                    $newTaskId = $addTask['result']['task']['ID'] ?? $addTask['result']['task']['id'] ?? null;
                }
                // Если всё ещё null, пробуем взять первый элемент массива
                if (!$newTaskId && !empty($addTask['result'])) {
                    $firstValue = reset($addTask['result']);
                    if (is_numeric($firstValue)) {
                        $newTaskId = $firstValue;
                    }
                }
            }
        }
        
        if (!$newTaskId) {
            writeLog("   ❌ Не удалось получить ID созданной задачи. Ответ: " . json_encode($addTask), $logFile);
            continue;
        }
        
        $taskCount++;
        writeLog("   ✅ Задача #{$taskCount} создана (ID: {$newTaskId})", $logFile);
        
        // ============ ПЕРЕНОС ЗАПИСЕЙ (КОММЕНТАРИЕВ) ============
        writeLog("   📌 Перенос записей к задаче #{$taskId}", $logFile);
        
        $commentCount = 0;
        
        // Пробуем получить комментарии через tasks.task.commentitem.getlist
        $taskComments = restCall($sourceWebhook . 'tasks.task.commentitem.getlist', [
            'taskId' => $taskId
        ]);
        
        if ($taskComments && isset($taskComments['result'])) {
            $comments = $taskComments['result'];
            if (isset($comments['comments'])) {
                $comments = $comments['comments'];
            }
            if (isset($comments['items'])) {
                $comments = $comments['items'];
            }
            
            if (!empty($comments)) {
                writeLog("      📋 Найдено комментариев: " . count($comments), $logFile);
                
                foreach ($comments as $comment) {
                    // Извлекаем текст комментария
                    $commentText = null;
                    if (is_array($comment)) {
                        $commentText = $comment['POST_MESSAGE'] ?? $comment['MESSAGE'] ?? $comment['COMMENT'] ?? $comment['text'] ?? null;
                        // Если есть вложение в виде массива
                        if (!$commentText && isset($comment['FILES'])) {
                            $commentText = "Вложение: " . json_encode($comment['FILES']);
                        }
                    } elseif (is_string($comment)) {
                        $commentText = $comment;
                    }
                    
                    if (!$commentText) {
                        continue;
                    }
                    
                    $commentFields = [
                        'TASKID' => $newTaskId,
                        'POST_MESSAGE' => $commentText,
                        'AUTHOR_ID' => 1,
                    ];
                    
                    $addComment = restCall($targetWebhook . 'tasks.task.commentitem.add', [
                        'taskId' => $newTaskId,
                        'fields' => $commentFields
                    ]);
                    
                    if ($addComment && isset($addComment['result'])) {
                        $commentCount++;
                    }
                }
                writeLog("      ✅ Перенесено записей: {$commentCount}", $logFile);
            } else {
                writeLog("      ℹ️ Записей к задаче нет", $logFile);
            }
        } else {
            // Пробуем альтернативный метод через timeline
            writeLog("      🔄 Пробуем альтернативный метод получения записей", $logFile);
            
            $taskComments = restCall($sourceWebhook . 'crm.timeline.comment.list', [
                'filter' => [
                    'ENTITY_ID' => $taskId,
                    'ENTITY_TYPE' => 'task'
                ],
                'order' => ['CREATED' => 'ASC'],
            ]);
            
            if ($taskComments && isset($taskComments['result']) && !empty($taskComments['result'])) {
                $comments = $taskComments['result'];
                if (!is_array($comments)) {
                    $comments = [$comments];
                }
                
                writeLog("      📋 Найдено записей через timeline: " . count($comments), $logFile);
                
                foreach ($comments as $comment) {
                    $commentText = $comment['COMMENT'] ?? $comment['POST_MESSAGE'] ?? null;
                    if (!$commentText) continue;
                    
                    $commentFields = [
                        'TASKID' => $newTaskId,
                        'POST_MESSAGE' => $commentText,
                        'AUTHOR_ID' => 1,
                    ];
                    
                    $addComment = restCall($targetWebhook . 'tasks.task.commentitem.add', [
                        'taskId' => $newTaskId,
                        'fields' => $commentFields
                    ]);
                    
                    if ($addComment && isset($addComment['result'])) {
                        $commentCount++;
                    }
                }
                writeLog("      ✅ Перенесено записей через timeline: {$commentCount}", $logFile);
            } else {
                // Пробуем третий метод - напрямую через tasks.task.get с полным ответом
                $fullTask = restCall($sourceWebhook . 'tasks.task.get', [
                    'taskId' => $taskId,
                    'select' => ['ID', 'TITLE', 'DESCRIPTION', 'COMMENTS']
                ]);
                
                if ($fullTask && isset($fullTask['result']['task']['COMMENTS'])) {
                    $commentsData = $fullTask['result']['task']['COMMENTS'];
                    if (is_array($commentsData) && !empty($commentsData)) {
                        writeLog("      📋 Найдено записей в поле COMMENTS: " . count($commentsData), $logFile);
                        foreach ($commentsData as $comment) {
                            if (is_string($comment)) {
                                $commentText = $comment;
                                $commentFields = [
                                    'TASKID' => $newTaskId,
                                    'POST_MESSAGE' => $commentText,
                                    'AUTHOR_ID' => 1,
                                ];
                                $addComment = restCall($targetWebhook . 'tasks.task.commentitem.add', [
                                    'taskId' => $newTaskId,
                                    'fields' => $commentFields
                                ]);
                                if ($addComment && isset($addComment['result'])) {
                                    $commentCount++;
                                }
                            }
                        }
                        writeLog("      ✅ Перенесено записей: {$commentCount}", $logFile);
                    }
                }
                
                if ($commentCount == 0) {
                    writeLog("      ℹ️ Записей к задаче нет", $logFile);
                }
            }
        }
        
        // ============ ПЕРЕНОС ФАЙЛОВ ============
        writeLog("   📌 Перенос файлов задачи #{$taskId}", $logFile);
        
        $taskFiles = restCall($sourceWebhook . 'tasks.task.file.getlist', [
            'taskId' => $taskId
        ]);
        
        $filesUploaded = 0;
        
        if ($taskFiles && isset($taskFiles['result'])) {
            $files = $taskFiles['result'];
            if (isset($files['files'])) {
                $files = $files['files'];
            }
            if (isset($files['items'])) {
                $files = $files['items'];
            }
            
            if (!empty($files)) {
                writeLog("      📎 Найдено файлов: " . count($files), $logFile);
                
                foreach ($files as $file) {
                    $fileId = $file['ID'] ?? $file['id'] ?? null;
                    if (!$fileId) continue;
                    
                    writeLog("      📄 Файл ID: {$fileId}, имя: " . ($file['NAME'] ?? $file['name'] ?? 'Без имени'), $logFile);
                    
                    $fileUrl = null;
                    
                    $diskFile = restCall($sourceWebhook . 'disk.file.get', ['id' => $fileId]);
                    if ($diskFile && isset($diskFile['result']['downloadUrl'])) {
                        $fileUrl = $diskFile['result']['downloadUrl'];
                    }
                    
                    if (!$fileUrl) {
                        $fileInfo = restCall($sourceWebhook . 'tasks.task.file.get', [
                            'taskId' => $taskId,
                            'fileId' => $fileId
                        ]);
                        if ($fileInfo && isset($fileInfo['result']['downloadUrl'])) {
                            $fileUrl = $fileInfo['result']['downloadUrl'];
                        }
                    }
                    
                    if (!$fileUrl) {
                        writeLog("      ❌ Не удалось получить URL для файла ID: {$fileId}", $logFile);
                        continue;
                    }
                    
                    $ch = curl_init();
                    curl_setopt($ch, CURLOPT_URL, $fileUrl);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
                    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                    $fileContent = curl_exec($ch);
                    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                    
                    if ($fileContent !== false && $httpCode == 200) {
                        $fileName = $file['NAME'] ?? $file['name'] ?? "file_{$fileId}";
                        $fileContentEncoded = base64_encode($fileContent);
                        
                        $uploadFile = restCall($targetWebhook . 'tasks.task.file.add', [
                            'taskId' => $newTaskId,
                            'file' => [
                                'fileData' => [
                                    'fileName' => $fileName,
                                    'fileContent' => $fileContentEncoded
                                ]
                            ]
                        ]);
                        
                        if ($uploadFile && isset($uploadFile['result'])) {
                            $filesUploaded++;
                            writeLog("      ✅ Файл загружен", $logFile);
                        }
                    }
                }
                writeLog("      📊 Загружено файлов: {$filesUploaded}", $logFile);
            } else {
                writeLog("      ℹ️ Файлов в задаче нет", $logFile);
            }
        } else {
            writeLog("      ℹ️ Файлов в задаче нет", $logFile);
        }
        
        // ============ ПЕРЕНОС ПОДЗАДАЧ ============
        writeLog("   📌 Перенос подзадач #{$taskId}", $logFile);
        
        $subTasks = restCall($sourceWebhook . 'tasks.task.list', [
            'filter' => ['PARENT_ID' => $taskId],
        ]);
        
        if ($subTasks && isset($subTasks['result'])) {
            $subTaskList = $subTasks['result']['tasks'] ?? $subTasks['result'] ?? [];
            if (!empty($subTaskList)) {
                writeLog("      📋 Найдено подзадач: " . count($subTaskList), $logFile);
                
                $subTaskCount = 0;
                foreach ($subTaskList as $subTask) {
                    $subTaskFields = [
                        'TITLE' => $subTask['title'] ?? 'Подзадача',
                        'DESCRIPTION' => $subTask['description'] ?? '',
                        'RESPONSIBLE_ID' => 1,
                        'CREATED_BY' => 1,
                        'PARENT_ID' => $newTaskId,
                        'DEADLINE' => $subTask['deadline'] ?? null,
                        'PRIORITY' => $subTask['priority'] ?? 2,
                    ];
                    
                    if (isset($subTask['status'])) {
                        $subTaskFields['STATUS'] = $subTask['status'];
                    }
                    
                    $addSubTask = restCall($targetWebhook . 'tasks.task.add', ['fields' => $subTaskFields]);
                    
                    // ИЗВЛЕКАЕМ ID ПОДЗАДАЧИ (исправлено)
                    $subTaskNewId = null;
                    if ($addSubTask && isset($addSubTask['result'])) {
                        if (is_numeric($addSubTask['result'])) {
                            $subTaskNewId = $addSubTask['result'];
                        } elseif (is_array($addSubTask['result'])) {
                            $subTaskNewId = $addSubTask['result']['ID'] ?? $addSubTask['result']['id'] ?? null;
                            if (!$subTaskNewId && !empty($addSubTask['result'])) {
                                $firstValue = reset($addSubTask['result']);
                                if (is_numeric($firstValue)) {
                                    $subTaskNewId = $firstValue;
                                }
                            }
                        }
                    }
                    
                    if ($subTaskNewId) {
                        $subTaskCount++;
                        writeLog("      ✅ Подзадача #{$subTaskCount} создана (ID: {$subTaskNewId})", $logFile);
                    } else {
                        writeLog("      ❌ Ошибка создания подзадачи: " . json_encode($addSubTask), $logFile);
                    }
                }
                writeLog("      📊 Создано подзадач: {$subTaskCount}", $logFile);
            } else {
                writeLog("      ℹ️ Подзадач нет", $logFile);
            }
        } else {
            writeLog("      ℹ️ Подзадач нет", $logFile);
        }
    }
    writeLog("", $logFile);
    writeLog("   📊 ИТОГО перенесено задач: {$taskCount}", $logFile);
} else {
    writeLog("   ℹ️ Задач, привязанных к сделке, нет", $logFile);
}
// =====================================================
// 14. ПЕРЕНОС ЗАДАЧ (РАБОЧАЯ ВЕРСИЯ)
// =====================================================
writeLog("", $logFile);
writeLog("📌 Шаг 11: Перенос задач", $logFile);

if (!empty($taskList)) {
    $taskCount = 0;
    foreach ($taskList as $task) {
        $taskId = $task['id'] ?? null;
        if (!$taskId) continue;
        
        writeLog("", $logFile);
        writeLog("   📝 Обработка задачи ID: {$taskId}", $logFile);
        
        // Получаем полную задачу
        $taskFull = restCall($sourceWebhook . 'tasks.task.get', ['taskId' => $taskId]);
        if (!$taskFull || !isset($taskFull['result']['task'])) {
            writeLog("   ❌ Не удалось получить данные задачи ID: {$taskId}", $logFile);
            continue;
        }
        $taskData = $taskFull['result']['task'];
        
        writeLog("   📌 Название: " . ($taskData['title'] ?? 'Нет названия'), $logFile);
        writeLog("   📌 Статус: " . ($taskData['status'] ?? 'Не указан'), $logFile);
        
        // ============ СОБИРАЕМ ВСЕ КОММЕНТАРИИ ============
        $allComments = [];
        
        // 1. Пробуем через sonet.comment.get
        writeLog("   📌 Получение комментариев через sonet...", $logFile);
        
        $sonetComments = restCall($sourceWebhook . 'sonet.comment.get', [
            'entityType' => 'tasks',
            'entityId' => $taskId,
        ]);
        
        if ($sonetComments && isset($sonetComments['result'])) {
            $comments = $sonetComments['result'];
            if (isset($comments['items'])) {
                $comments = $comments['items'];
            }
            if (!empty($comments)) {
                writeLog("      📋 Найдено комментариев в sonet: " . count($comments), $logFile);
                foreach ($comments as $comment) {
                    $text = $comment['MESSAGE'] ?? $comment['TEXT'] ?? $comment['COMMENT'] ?? null;
                    if ($text) {
                        $author = $comment['AUTHOR_NAME'] ?? $comment['CREATED_BY_NAME'] ?? 'Неизвестный';
                        $date = $comment['DATE_CREATE'] ?? $comment['CREATED'] ?? date('Y-m-d H:i:s');
                        $allComments[] = "[{$date}] {$author}: {$text}";
                    }
                }
            }
        }
        
        // 2. Через sonet.log
        if (empty($allComments)) {
            writeLog("      🔄 Пробуем через sonet.log", $logFile);
            
            $sonetLog = restCall($sourceWebhook . 'sonet.log.get', [
                'filter' => [
                    'EVENT_ID' => 'tasks',
                    'SOURCE_ID' => $taskId,
                ],
                'order' => ['LOG_DATE' => 'ASC'],
            ]);
            
            if ($sonetLog && isset($sonetLog['result'])) {
                $items = $sonetLog['result'];
                if (isset($items['items'])) {
                    $items = $items['items'];
                }
                if (!empty($items)) {
                    writeLog("      📋 Найдено записей в sonet.log: " . count($items), $logFile);
                    foreach ($items as $item) {
                        $text = $item['TITLE'] ?? $item['MESSAGE'] ?? null;
                        if ($text) {
                            $author = $item['CREATED_BY_NAME'] ?? 'Неизвестный';
                            $date = $item['LOG_DATE'] ?? date('Y-m-d H:i:s');
                            $allComments[] = "[{$date}] {$author}: {$text}";
                        }
                    }
                }
            }
        }
        
        // 3. Через crm.timeline.comment.list
        if (empty($allComments)) {
            writeLog("      🔄 Пробуем через crm.timeline.comment.list", $logFile);
            
            $timelineComments = restCall($sourceWebhook . 'crm.timeline.comment.list', [
                'filter' => [
                    'ENTITY_ID' => $taskId,
                    'ENTITY_TYPE' => 'TASK'
                ],
                'order' => ['CREATED' => 'ASC'],
            ]);
            
            if ($timelineComments && isset($timelineComments['result']) && !empty($timelineComments['result'])) {
                $comments = $timelineComments['result'];
                if (!is_array($comments)) {
                    $comments = [$comments];
                }
                writeLog("      📋 Найдено записей в timeline: " . count($comments), $logFile);
                foreach ($comments as $comment) {
                    $text = $comment['COMMENT'] ?? $comment['MESSAGE'] ?? null;
                    if ($text) {
                        $author = $comment['AUTHOR_NAME'] ?? 'Неизвестный';
                        $date = $comment['CREATED'] ?? date('Y-m-d H:i:s');
                        $allComments[] = "[{$date}] {$author}: {$text}";
                    }
                }
            }
        }
        
        // 4. Через tasks.task.commentitem.getlist
        if (empty($allComments)) {
            writeLog("      🔄 Пробуем через tasks.task.commentitem.getlist", $logFile);
            
            $taskComments = restCall($sourceWebhook . 'tasks.task.commentitem.getlist', [
                'taskId' => $taskId
            ]);
            
            if ($taskComments && isset($taskComments['result'])) {
                $comments = $taskComments['result'];
                if (isset($comments['comments'])) {
                    $comments = $comments['comments'];
                }
                if (isset($comments['items'])) {
                    $comments = $comments['items'];
                }
                if (!empty($comments)) {
                    writeLog("      📋 Найдено комментариев: " . count($comments), $logFile);
                    foreach ($comments as $comment) {
                        $text = $comment['POST_MESSAGE'] ?? $comment['MESSAGE'] ?? null;
                        if ($text) {
                            $author = $comment['AUTHOR_NAME'] ?? 'Неизвестный';
                            $date = $comment['DATE_CREATE'] ?? date('Y-m-d H:i:s');
                            $allComments[] = "[{$date}] {$author}: {$text}";
                        }
                    }
                }
            }
        }
        
        // 5. Через tasks.task.get с полем COMMENTS
        if (empty($allComments)) {
            $taskFullData = restCall($sourceWebhook . 'tasks.task.get', [
                'taskId' => $taskId,
                'select' => ['ID', 'TITLE', 'DESCRIPTION', 'COMMENTS', 'UF_CRM_TASK']
            ]);
            
            if ($taskFullData && isset($taskFullData['result']['task']['COMMENTS'])) {
                $commentsData = $taskFullData['result']['task']['COMMENTS'];
                if (is_array($commentsData) && !empty($commentsData)) {
                    writeLog("      📋 Найдено комментариев в поле COMMENTS: " . count($commentsData), $logFile);
                    foreach ($commentsData as $key => $val) {
                        if (is_string($val) && !empty($val)) {
                            $allComments[] = "[".date('Y-m-d H:i:s')."] Неизвестный: {$val}";
                        }
                    }
                }
            }
        }
        
        // ============ СОЗДАЕМ ЗАДАЧУ ============
        $description = $taskData['description'] ?? '';
        
        // Добавляем комментарии в описание задачи
        if (!empty($allComments)) {
            $description .= "\n\n--- КОММЕНТАРИИ К ЗАДАЧЕ (" . count($allComments) . " шт.) ---\n";
            $description .= implode("\n", $allComments);
            writeLog("   📊 Собрано комментариев: " . count($allComments), $logFile);
        } else {
            writeLog("   ℹ️ Комментариев к задаче не найдено", $logFile);
        }
        
        $taskFields = [
            'TITLE' => $taskData['title'] ?? 'Задача из сделки',
            'DESCRIPTION' => $description,
            'RESPONSIBLE_ID' => 1,
            'CREATED_BY' => 1,
            'DEADLINE' => $taskData['deadline'] ?? null,
            'PRIORITY' => $taskData['priority'] ?? 2,
            'UF_CRM_TASK' => ['D_' . $newDealId],
        ];
        
        if (isset($taskData['status'])) {
            $taskFields['STATUS'] = $taskData['status'];
        }
        if (isset($taskData['createdDate'])) {
            $taskFields['CREATED_DATE'] = $taskData['createdDate'];
        }
        
        writeLog("   📤 Создание задачи (комментариев: " . count($allComments) . ")", $logFile);
        
        $addTask = restCall($targetWebhook . 'tasks.task.add', ['fields' => $taskFields]);
        
        if (isset($addTask['error'])) {
            writeLog("   ❌ Ошибка API: " . ($addTask['error'] ?? 'Unknown'), $logFile);
            continue;
        }
        
        // Получаем ID новой задачи
        $newTaskId = null;
        if (isset($addTask['result'])) {
            if (is_numeric($addTask['result'])) {
                $newTaskId = $addTask['result'];
            } elseif (is_array($addTask['result'])) {
                $newTaskId = $addTask['result']['ID'] ?? $addTask['result']['id'] ?? null;
                if (!$newTaskId && isset($addTask['result']['task'])) {
                    $newTaskId = $addTask['result']['task']['ID'] ?? $addTask['result']['task']['id'] ?? null;
                }
            }
        }
        
        if (!$newTaskId) {
            writeLog("   ❌ Не удалось получить ID созданной задачи", $logFile);
            continue;
        }
        
        $taskCount++;
        writeLog("   ✅ Задача #{$taskCount} создана (ID: {$newTaskId})", $logFile);
        
        // ============ ПЕРЕНОС ФАЙЛОВ ============
        writeLog("   📌 Перенос файлов задачи #{$taskId}", $logFile);
        
        $taskFiles = restCall($sourceWebhook . 'tasks.task.file.getlist', [
            'taskId' => $taskId
        ]);
        
        $filesUploaded = 0;
        
        if ($taskFiles && isset($taskFiles['result'])) {
            $files = $taskFiles['result'];
            if (isset($files['files'])) {
                $files = $files['files'];
            }
            if (isset($files['items'])) {
                $files = $files['items'];
            }
            
            if (!empty($files)) {
                writeLog("      📎 Найдено файлов: " . count($files), $logFile);
                
                foreach ($files as $file) {
                    $fileId = $file['ID'] ?? $file['id'] ?? null;
                    if (!$fileId) continue;
                    
                    $fileUrl = null;
                    
                    $diskFile = restCall($sourceWebhook . 'disk.file.get', ['id' => $fileId]);
                    if ($diskFile && isset($diskFile['result']['downloadUrl'])) {
                        $fileUrl = $diskFile['result']['downloadUrl'];
                    }
                    
                    if (!$fileUrl) {
                        $fileInfo = restCall($sourceWebhook . 'tasks.task.file.get', [
                            'taskId' => $taskId,
                            'fileId' => $fileId
                        ]);
                        if ($fileInfo && isset($fileInfo['result']['downloadUrl'])) {
                            $fileUrl = $fileInfo['result']['downloadUrl'];
                        }
                    }
                    
                    if (!$fileUrl) {
                        writeLog("      ❌ Не удалось получить URL для файла ID: {$fileId}", $logFile);
                        continue;
                    }
                    
                    $ch = curl_init();
                    curl_setopt($ch, CURLOPT_URL, $fileUrl);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
                    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                    $fileContent = curl_exec($ch);
                    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                    
                    if ($fileContent !== false && $httpCode == 200) {
                        $fileName = $file['NAME'] ?? $file['name'] ?? "file_{$fileId}";
                        $fileContentEncoded = base64_encode($fileContent);
                        
                        $uploadFile = restCall($targetWebhook . 'tasks.task.file.add', [
                            'taskId' => $newTaskId,
                            'file' => [
                                'fileData' => [
                                    'fileName' => $fileName,
                                    'fileContent' => $fileContentEncoded
                                ]
                            ]
                        ]);
                        
                        if ($uploadFile && isset($uploadFile['result'])) {
                            $filesUploaded++;
                            writeLog("      ✅ Файл загружен", $logFile);
                        }
                    }
                }
                writeLog("      📊 Загружено файлов: {$filesUploaded}", $logFile);
            } else {
                writeLog("      ℹ️ Файлов в задаче нет", $logFile);
            }
        } else {
            writeLog("      ℹ️ Файлов в задаче нет", $logFile);
        }
        
        // ============ ПЕРЕНОС ПОДЗАДАЧ ============
        writeLog("   📌 Перенос подзадач #{$taskId}", $logFile);
        
        $subTasks = restCall($sourceWebhook . 'tasks.task.list', [
            'filter' => ['PARENT_ID' => $taskId],
        ]);
        
        if ($subTasks && isset($subTasks['result'])) {
            $subTaskList = $subTasks['result']['tasks'] ?? $subTasks['result'] ?? [];
            if (!empty($subTaskList)) {
                writeLog("      📋 Найдено подзадач: " . count($subTaskList), $logFile);
                
                $subTaskCount = 0;
                foreach ($subTaskList as $subTask) {
                    $subTaskFields = [
                        'TITLE' => $subTask['title'] ?? 'Подзадача',
                        'DESCRIPTION' => $subTask['description'] ?? '',
                        'RESPONSIBLE_ID' => 1,
                        'CREATED_BY' => 1,
                        'PARENT_ID' => $newTaskId,
                        'DEADLINE' => $subTask['deadline'] ?? null,
                        'PRIORITY' => $subTask['priority'] ?? 2,
                    ];
                    
                    if (isset($subTask['status'])) {
                        $subTaskFields['STATUS'] = $subTask['status'];
                    }
                    
                    $addSubTask = restCall($targetWebhook . 'tasks.task.add', ['fields' => $subTaskFields]);
                    
                    $subTaskNewId = null;
                    if ($addSubTask && isset($addSubTask['result'])) {
                        if (is_numeric($addSubTask['result'])) {
                            $subTaskNewId = $addSubTask['result'];
                        } elseif (is_array($addSubTask['result'])) {
                            if (isset($addSubTask['result']['task'])) {
                                $subTaskNewId = $addSubTask['result']['task']['ID'] ?? $addSubTask['result']['task']['id'] ?? null;
                            }
                        }
                    }
                    
                    if ($subTaskNewId || isset($addSubTask['result']['task'])) {
                        $subTaskCount++;
                        if ($subTaskNewId) {
                            writeLog("      ✅ Подзадача #{$subTaskCount} создана (ID: {$subTaskNewId})", $logFile);
                        } else {
                            writeLog("      ✅ Подзадача #{$subTaskCount} создана", $logFile);
                        }
                    } else {
                        writeLog("      ❌ Ошибка создания подзадачи", $logFile);
                    }
                }
                writeLog("      📊 Создано подзадач: {$subTaskCount}", $logFile);
            } else {
                writeLog("      ℹ️ Подзадач нет", $logFile);
            }
        } else {
            writeLog("      ℹ️ Подзадач нет", $logFile);
        }
    }
    writeLog("", $logFile);
    writeLog("   📊 ИТОГО перенесено задач: {$taskCount}", $logFile);
} else {
    writeLog("   ℹ️ Задач, привязанных к сделке, нет", $logFile);
}// =====================================================
// =====================================================
// 14. ПЕРЕНОС ЗАДАЧ (С ПРЯМЫМ SQL)
// =====================================================
writeLog("", $logFile);
writeLog("📌 Шаг 11: Перенос задач", $logFile);

if (!empty($taskList)) {
    $taskCount = 0;
    foreach ($taskList as $task) {
        $taskId = $task['id'] ?? null;
        if (!$taskId) continue;
        
        writeLog("", $logFile);
        writeLog("   📝 Обработка задачи ID: {$taskId}", $logFile);
        
        // Получаем полную задачу через REST
        $taskFull = restCall($sourceWebhook . 'tasks.task.get', ['taskId' => $taskId]);
        if (!$taskFull || !isset($taskFull['result']['task'])) {
            writeLog("   ❌ Не удалось получить данные задачи ID: {$taskId}", $logFile);
            continue;
        }
        $taskData = $taskFull['result']['task'];
        
        writeLog("   📌 Название: " . ($taskData['title'] ?? 'Нет названия'), $logFile);
        writeLog("   📌 Статус: " . ($taskData['status'] ?? 'Не указан'), $logFile);
        
        // ============ ПОЛУЧАЕМ КОММЕНТАРИИ ЧЕРЕЗ SQL ============
        $allComments = [];
        
        // Пробуем получить через прямой запрос к БД (если скрипт запущен на сервере с коробкой)
        if (function_exists('CModule::IncludeModule')) {
            CModule::IncludeModule('tasks');
            CModule::IncludeModule('forum');
            
            // Получаем forum_id из задачи
            $forumId = $taskData['FORUM_ID'] ?? 0;
            $topicId = $taskData['FORUM_TOPIC_ID'] ?? 0;
            
            if ($forumId && $topicId) {
                writeLog("   📌 Получение комментариев через Forum (forum_id: {$forumId}, topic_id: {$topicId})", $logFile);
                
                // Прямой запрос к таблице комментариев форума
                global $DB;
                $sql = "SELECT 
                            fm.POST_MESSAGE as MESSAGE,
                            fm.POST_DATE as DATE,
                            fm.AUTHOR_NAME as AUTHOR
                        FROM 
                            b_forum_message fm
                        WHERE 
                            fm.TOPIC_ID = " . intval($topicId) . "
                            AND fm.FORUM_ID = " . intval($forumId) . "
                            AND fm.APPROVED = 'Y'
                        ORDER BY 
                            fm.POST_DATE ASC";
                
                $res = $DB->Query($sql);
                while ($row = $res->Fetch()) {
                    $author = $row['AUTHOR'] ?: 'Неизвестный';
                    $date = $row['DATE'] ? date('Y-m-d H:i:s', strtotime($row['DATE'])) : date('Y-m-d H:i:s');
                    $allComments[] = "[{$date}] {$author}: " . strip_tags($row['MESSAGE']);
                }
                
                if (!empty($allComments)) {
                    writeLog("      📋 Найдено комментариев через SQL: " . count($allComments), $logFile);
                }
            }
        }
        
        // ============ СОЗДАЕМ ЗАДАЧУ ============
        $description = $taskData['description'] ?? '';
        
        if (!empty($allComments)) {
            $description .= "\n\n--- КОММЕНТАРИИ К ЗАДАЧЕ (" . count($allComments) . " шт.) ---\n";
            $description .= implode("\n", $allComments);
            writeLog("   📊 Собрано комментариев: " . count($allComments), $logFile);
        } else {
            writeLog("   ℹ️ Комментариев к задаче не найдено", $logFile);
        }
        
        $taskFields = [
            'TITLE' => $taskData['title'] ?? 'Задача из сделки',
            'DESCRIPTION' => $description,
            'RESPONSIBLE_ID' => 1,
            'CREATED_BY' => 1,
            'DEADLINE' => $taskData['deadline'] ?? null,
            'PRIORITY' => $taskData['priority'] ?? 2,
            'UF_CRM_TASK' => ['D_' . $newDealId],
        ];
        
        if (isset($taskData['status'])) {
            $taskFields['STATUS'] = $taskData['status'];
        }
        if (isset($taskData['createdDate'])) {
            $taskFields['CREATED_DATE'] = $taskData['createdDate'];
        }
        
        $addTask = restCall($targetWebhook . 'tasks.task.add', ['fields' => $taskFields]);
        
        if (isset($addTask['error'])) {
            writeLog("   ❌ Ошибка API: " . ($addTask['error'] ?? 'Unknown'), $logFile);
            continue;
        }
        
        $newTaskId = null;
        if (isset($addTask['result'])) {
            if (is_numeric($addTask['result'])) {
                $newTaskId = $addTask['result'];
            } elseif (is_array($addTask['result'])) {
                $newTaskId = $addTask['result']['ID'] ?? $addTask['result']['id'] ?? null;
                if (!$newTaskId && isset($addTask['result']['task'])) {
                    $newTaskId = $addTask['result']['task']['ID'] ?? $addTask['result']['task']['id'] ?? null;
                }
            }
        }
        
        if (!$newTaskId) {
            writeLog("   ❌ Не удалось получить ID созданной задачи", $logFile);
            continue;
        }
        
        $taskCount++;
        writeLog("   ✅ Задача #{$taskCount} создана (ID: {$newTaskId})", $logFile);
        
        // ============ ПЕРЕНОС ПОДЗАДАЧ ============
        $subTasks = restCall($sourceWebhook . 'tasks.task.list', [
            'filter' => ['PARENT_ID' => $taskId],
        ]);
        
        if ($subTasks && isset($subTasks['result'])) {
            $subTaskList = $subTasks['result']['tasks'] ?? $subTasks['result'] ?? [];
            if (!empty($subTaskList)) {
                writeLog("   📌 Перенос подзадач #{$taskId}", $logFile);
                writeLog("      📋 Найдено подзадач: " . count($subTaskList), $logFile);
                
                $subTaskCount = 0;
                foreach ($subTaskList as $subTask) {
                    $subTaskFields = [
                        'TITLE' => $subTask['title'] ?? 'Подзадача',
                        'DESCRIPTION' => $subTask['description'] ?? '',
                        'RESPONSIBLE_ID' => 1,
                        'CREATED_BY' => 1,
                        'PARENT_ID' => $newTaskId,
                        'DEADLINE' => $subTask['deadline'] ?? null,
                        'PRIORITY' => $subTask['priority'] ?? 2,
                    ];
                    
                    if (isset($subTask['status'])) {
                        $subTaskFields['STATUS'] = $subTask['status'];
                    }
                    
                    $addSubTask = restCall($targetWebhook . 'tasks.task.add', ['fields' => $subTaskFields]);
                    
                    if ($addSubTask && isset($addSubTask['result'])) {
                        $subTaskCount++;
                        if (is_array($addSubTask['result'])) {
                            $subId = $addSubTask['result']['ID'] ?? $addSubTask['result']['id'] ?? 'created';
                        } else {
                            $subId = $addSubTask['result'];
                        }
                        writeLog("      ✅ Подзадача #{$subTaskCount} создана (ID: {$subId})", $logFile);
                    }
                }
                writeLog("      📊 Создано подзадач: {$subTaskCount}", $logFile);
            }
        }
    }
    writeLog("", $logFile);
    writeLog("   📊 ИТОГО перенесено задач: {$taskCount}", $logFile);
} else {
    writeLog("   ℹ️ Задач, привязанных к сделке, нет", $logFile);
}
// =====================================================
// 15. ФИНИШ
// =====================================================
writeLog("", $logFile);
writeLog("🏁🏁🏁 ПЕРЕНОС СДЕЛКИ ЗАВЕРШЁН! 🏁🏁🏁", $logFile);
writeLog("   🆔 Новая сделка ID: {$newDealId}", $logFile);
writeLog("=== КОНЕЦ ПЕРЕНОСА ===", $logFile);

echo "✅ Сделка создана! ID: {$newDealId}\n";
echo "📋 Логи записаны в файл: {$logFile}\n";