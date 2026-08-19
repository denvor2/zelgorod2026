<?php
ini_set('display_errors', 0);
error_reporting(0);

$tokenFile = __DIR__ . '/tokens.json';
$logFile   = __DIR__ . '/mass-send.log';
$SCHEDULED_FILE = __DIR__ . '/mass_send_tasks.json';

$WEBHOOK = "https://zelgorod.bitrix24.ru/rest/25/xdjlf00ieaozkc9z/";   // ← Тот же, который работает у тебя

function logMessage($message) {
    global $logFile;
    $timestamp = date('Y-m-d H:i:s');
    $logEntry = "[{$timestamp}] [MASS-CHECK] {$message}\n";
    @file_put_contents($logFile, $logEntry, FILE_APPEND);
    error_log($logEntry);
}

function makeBitrixRequest($method, $params = []) {
    global $WEBHOOK;
    $url = $WEBHOOK . $method;
    
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($params),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    
    return json_decode($res, true);
}

function sendToManagerChat($chatId, $messageText) {
    global $WEBHOOK;
    $url = rtrim($WEBHOOK, '/') . '/im.message.add';
    $post = [
        'DIALOG_ID' => 'chat' . (int)$chatId,
        'MESSAGE'   => trim($messageText),
        'SYSTEM'    => 'N',
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($post),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $response = curl_exec($ch);
    curl_close($ch);

    $result = json_decode($response, true);

    if (isset($result['result'])) {
        logMessage("Сообщение отправлено в чат {$chatId}");
        return true;
    } else {
        logMessage("Ошибка отправки: " . ($result['error_description'] ?? json_encode($result)));
        return false;
    }
}

function getManagersForMassSend() {
    $users = makeBitrixRequest('user.get', [
        'FILTER' => ['ACTIVE' => 'Y'],
        'SELECT' => ['ID', 'NAME', 'LAST_NAME', 'UF_USR_1780308614804', 'UF_USR_1778852417589', 'UF_USR_1781087397169']
    ]);

    $managers = [];
    foreach ($users['result'] as $u) {
        $chatId = (int)($u['UF_USR_1780308614804'] ?? 0);
        $messengers = $u['UF_USR_1778852417589'] ?? [];
        $flagField  = $u['UF_USR_1781087397169'] ?? 0;
        $flag = is_array($flagField) ? (int)reset($flagField) : (int)$flagField;

        if ($chatId > 0 && in_array(1839, (array)$messengers) && $flag === 1843) {
            $managers[] = [
                'name'    => trim($u['NAME'] . ' ' . $u['LAST_NAME']),
                'chat_id' => $chatId
            ];
        }
    }
    logMessage("Найдено менеджеров для рассылки: " . count($managers));
    return $managers;
}

// ====================== ЗАПУСК ======================
$tasks = file_exists($SCHEDULED_FILE) ? json_decode(file_get_contents($SCHEDULED_FILE), true) ?: [] : [];
$now = time();
$executed = 0;

foreach ($tasks as $dealId => $task) {
    if ($task['execute_at'] <= $now) {
        logMessage("Выполняем проверку для сделки {$dealId}");

        $dealData = makeBitrixRequest('crm.deal.get', ['id' => $dealId]);
        if (empty($dealData['result'])) {
            logMessage("Сделка {$dealId} не найдена");
            unset($tasks[$dealId]);
            continue;
        }

        $deal = $dealData['result'];
        $stageId = $deal['STAGE_ID'] ?? '';

        logMessage("Текущая стадия: {$stageId}");

        // Проверка — всё ещё "Нераспределенная"?
        $isStillUnassigned = ($stageId === 'NEW' || preg_match('/^C\d+:NEW$/', $stageId));

        if (!$isStillUnassigned) {
            logMessage("Статус уже изменён → рассылка отменяется");
            unset($tasks[$dealId]);
            continue;
        }

        // Если всё ещё нераспределенная — отправляем рассылку
        logMessage("Статус всё ещё 'Нераспределенная' → выполняем рассылку");

        $dealTitle = $deal['TITLE'] ?? "Сделка {$dealId}";
        $dealLink = "https://zelgorod.bitrix24.ru/crm/deal/details/{$dealId}/";

        $clientName = 'Клиент';
        $clientPhone = '';
        if (!empty($deal['CONTACT_ID'])) {
            $cData = makeBitrixRequest('crm.contact.get', ['id' => $deal['CONTACT_ID']]);
            if (!empty($cData['result'])) {
                $c = $cData['result'];
                $clientName = trim($c['NAME'] . ' ' . $c['LAST_NAME']);
                foreach ($c['PHONE'] ?? [] as $p) {
                    if (!empty($p['VALUE'])) {
                        $clientPhone = $p['VALUE'];
                        break;
                    }
                }
            }
        }

        $text = "Внимание! Поступила сделка №{$dealId}\n";
        $text .= "{$dealTitle}\n";
        $text .= "Клиент: {$clientName} {$clientPhone}\n";
        $text .= "Ссылка: {$dealLink}";

        $managers = getManagersForMassSend();
        $sent = 0;
        foreach ($managers as $m) {
            if (sendToManagerChat($m['chat_id'], $text)) {
                $sent++;
                logMessage("Отправлено менеджеру: {$m['name']}");
            } else {
                logMessage("Не удалось отправить менеджеру: {$m['name']}");
            }
        }

        makeBitrixRequest('crm.timeline.comment.add', [
            'fields' => [
                'ENTITY_ID' => $dealId,
                'ENTITY_TYPE' => 'deal',
                'COMMENT' => "Массовая рассылка выполнена ({$sent} менеджеров)"
            ]
        ]);

        unset($tasks[$dealId]);
        $executed++;
        logMessage("Рассылка завершена. Отправлено {$sent} сообщений.");
    }
}

file_put_contents($SCHEDULED_FILE, json_encode($tasks, JSON_PRETTY_PRINT));
logMessage("Выполнено рассылок за проход: {$executed}");
echo "OK";
?>