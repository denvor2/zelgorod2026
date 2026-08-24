<?php
$sourceWebhook = 'https://cp.zelgorod.ru/rest/1/vmz59pk3vvkm6j8e/';
$targetWebhook = 'https://zelgorod.bitrix24.ru/rest/1/s2odwtvzkb4zvqa0/';

$logFile = __DIR__ . '/perenos_contacts.log';
$limit = 100; // Количество контактов за одну итерацию
$pause = 200000; 

if (file_exists($_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_before.php')) {
    define('BX_CRONTAB', true);
    require_once($_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_before.php');
    CModule::IncludeModule('crm');
    CModule::IncludeModule('iblock');
} else {
    die("Ядро Bitrix не найдено. Скрипт должен запускаться на сервере с коробкой.\n");
}

function writeLog($message, $logFile) {
    $timestamp = date('Y-m-d H:i:s');
    if (is_array($message) || is_object($message)) {
        $message = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
    $logMessage = "[$timestamp] $message\n";
    file_put_contents($logFile, $logMessage, FILE_APPEND);
}

function restCall($url, $params = [], $method = 'POST') {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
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
    curl_close($ch);
    if ($error) {
        return ['error' => $error];
    }
    return json_decode($response, true);
}

writeLog("", $logFile);
writeLog("=== НАЧАЛО ПЕРЕНОСА КОНТАКТОВ ===", $logFile);

$offset = 0;
$totalContacts = 0;
$createdCount = 0;
$errorCount = 0;

do {
    // Получаем контакты через CCrmContact
    $arFilter = []; 
    $arSelect = [
        'ID', 'NAME', 'LAST_NAME', 'SECOND_NAME',
        'PHONE', 'EMAIL', 'COMMENTS', 'ASSIGNED_BY_ID',
        'OPENED', 'TYPE_ID', 'SOURCE_ID', 'SOURCE_DESCRIPTION',
        'POST', 'ADDRESS', 'ADDRESS_2', 'ADDRESS_CITY',
        'ADDRESS_POSTAL_CODE', 'ADDRESS_REGION', 'ADDRESS_PROVINCE',
        'ADDRESS_COUNTRY', 'ADDRESS_COUNTRY_CODE',
        'BIRTHDATE', 'HONORIFIC', 'COMPANY_ID', 'COMPANY_TITLE'
    ];

    $arOrder = ['ID' => 'ASC'];
    $arNavParams = [
        'nTopCount' => $limit,
        'nOffset' => $offset
    ];

    $dbContacts = CCrmContact::GetList($arOrder, $arFilter, $arSelect, $arNavParams);
    $contacts = [];
    while ($arContact = $dbContacts->Fetch()) {
        $contacts[] = $arContact;
    }

    if (empty($contacts)) {
        break;
    }

    writeLog("📦 Получено контактов: " . count($contacts) . " (offset: $offset)", $logFile);

    // ОТПРАВКА В ОБЛАКО
    foreach ($contacts as $contact) {
        $fields = [
            'NAME' => $contact['NAME'] ?? '',
            'LAST_NAME' => $contact['LAST_NAME'] ?? '',
            'SECOND_NAME' => $contact['SECOND_NAME'] ?? '',
            'COMMENTS' => $contact['COMMENTS'] ?? '',
            'ASSIGNED_BY_ID' => 1,
            'OPENED' => $contact['OPENED'] ?? 'Y',
            'TYPE_ID' => $contact['TYPE_ID'] ?? null,
            'SOURCE_ID' => $contact['SOURCE_ID'] ?? null,
            'SOURCE_DESCRIPTION' => $contact['SOURCE_DESCRIPTION'] ?? '',
            'POST' => $contact['POST'] ?? '',
            'ADDRESS' => $contact['ADDRESS'] ?? '',
            'ADDRESS_2' => $contact['ADDRESS_2'] ?? '',
            'ADDRESS_CITY' => $contact['ADDRESS_CITY'] ?? '',
            'ADDRESS_POSTAL_CODE' => $contact['ADDRESS_POSTAL_CODE'] ?? '',
            'ADDRESS_REGION' => $contact['ADDRESS_REGION'] ?? '',
            'ADDRESS_PROVINCE' => $contact['ADDRESS_PROVINCE'] ?? '',
            'ADDRESS_COUNTRY' => $contact['ADDRESS_COUNTRY'] ?? '',
            'BIRTHDATE' => $contact['BIRTHDATE'] ?? '',
            'HONORIFIC' => $contact['HONORIFIC'] ?? '',
            'COMPANY_TITLE' => $contact['COMPANY_TITLE'] ?? '',
        ];

        // Телефоны
        if (!empty($contact['PHONE'])) {
            $phones = [];
            if (is_array($contact['PHONE'])) {
                foreach ($contact['PHONE'] as $phone) {
                    $phones[] = ['VALUE' => $phone['VALUE'], 'VALUE_TYPE' => $phone['VALUE_TYPE'] ?? 'WORK'];
                }
            } else {
                $phones[] = ['VALUE' => $contact['PHONE'], 'VALUE_TYPE' => 'WORK'];
            }
            $fields['PHONE'] = $phones;
        }

        // Email
        if (!empty($contact['EMAIL'])) {
            $emails = [];
            if (is_array($contact['EMAIL'])) {
                foreach ($contact['EMAIL'] as $email) {
                    $emails[] = ['VALUE' => $email['VALUE'], 'VALUE_TYPE' => $email['VALUE_TYPE'] ?? 'WORK'];
                }
            } else {
                $emails[] = ['VALUE' => $contact['EMAIL'], 'VALUE_TYPE' => 'WORK'];
            }
            $fields['EMAIL'] = $emails;
        }

        // Отправка
        $result = restCall($targetWebhook . 'crm.contact.add', ['fields' => $fields]);

        if (isset($result['error'])) {
            $errorCount++;
            writeLog("Ошибка создания контакта ID {$contact['ID']}: " . ($result['error'] ?? 'Unknown'), $logFile);
            if (!empty($result['error_description'])) {
                writeLog("Описание: " . $result['error_description'], $logFile);
            }
        } else {
            $newId = $result['result'] ?? 'unknown';
            $createdCount++;
            writeLog("Контакт {$contact['NAME']} {$contact['LAST_NAME']} (ID: {$contact['ID']}) → облачный ID: {$newId}", $logFile);
        }

        // Пауза
        usleep($pause);
    }

    $totalContacts += count($contacts);
    $offset += $limit;

} while (count($contacts) == $limit);

writeLog("", $logFile);
writeLog("ПЕРЕНОС КОНТАКТОВ ЗАВЕРШЁН!", $logFile);
writeLog("   Всего обработано: {$totalContacts}", $logFile);
writeLog("   Создано: {$createdCount}", $logFile);
writeLog("   Ошибок: {$errorCount}", $logFile);
writeLog("=== КОНЕЦ ПЕРЕНОСА ===", $logFile);

echo "Перенос контактов завершён!\n";
echo "Логи записаны в файл: {$logFile}\n";
echo " Всего: {$totalContacts}, Создано: {$createdCount}, Ошибок: {$errorCount}\n";