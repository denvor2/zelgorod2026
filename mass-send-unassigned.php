<?php
ini_set('display_errors', 0);
error_reporting(0);

$tokenFile = __DIR__ . '/tokens.json';
$logFile   = __DIR__ . '/mass-send.log';
$lockFile  = __DIR__ . '/mass-send.lock';

$WEBHOOK = "https://zelgorod.bitrix24.ru/rest/25/xdjlf00ieaozkc9z/";

$SCHEDULED_FILE = __DIR__ . '/mass_send_tasks.json';

function logMessage($message) {
    global $logFile;
    $timestamp = date('Y-m-d H:i:s');
    $logEntry = "[{$timestamp}] [MASS] {$message}\n";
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

// Отправка в чат
function sendToManagerChat($chatId, $messageText) {
    global $WEBHOOK;

    logMessage("Отправка в чат менеджера: {$chatId}");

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
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $result = json_decode($response, true);

    if (isset($result['result'])) {
        logMessage("Сообщение отправлено в чат менеджера {$chatId}");
        return true;
    } else {
        logMessage("Ошибка отправки: " . ($result['error_description'] ?? json_encode($result)));
        return false;
    }
}

// Получаем всех менеджеров
function getManagersForMassSend() {
    $users = makeBitrixRequest('user.get', [
        'FILTER' => ['ACTIVE' => 'Y'],
        'SELECT' => ['ID', 'NAME', 'LAST_NAME', 'UF_USR_1780308614804', 'UF_USR_1778852417589', 'UF_USR_1781087397169']
    ]);

    $managers = [];
    foreach ($users['result'] as $u) {
        $chatId     = (int)($u['UF_USR_1780308614804'] ?? 0);
        $messengers = $u['UF_USR_1778852417589'] ?? [];
        $flagField  = $u['UF_USR_1781087397169'] ?? 0;

        // Правильная обработка поля "Да/Нет" или списка
        $flag = 0;
        if (is_array($flagField)) {
            $flag = (int)reset($flagField);        // берём первое значение
        } else {
            $flag = (int)$flagField;
        }

        if ($chatId > 0 && 
            in_array(1839, (array)$messengers) && 
            $flag === 1843) {
            
            $managers[] = [
                'name'    => trim($u['NAME'] . ' ' . $u['LAST_NAME']),
                'chat_id' => $chatId
            ];
        }
    }
    
    logMessage("Найдено менеджеров для рассылки: " . count($managers));
    return $managers;
}

function scheduleMassSend($dealId) {
    global $SCHEDULED_FILE;
    
    $tasks = file_exists($SCHEDULED_FILE) ? json_decode(file_get_contents($SCHEDULED_FILE), true) ?: [] : [];
    
    // Если задача уже есть — просто обновляем время (откладываем ещё на 5 минут)
    if (isset($tasks[$dealId])) {
        $tasks[$dealId]['execute_at'] = time() + 300;
        logMessage("Задача для сделки {$dealId} уже существует — обновили время выполнения (ещё 5 минут)");
    } else {
        $tasks[$dealId] = [
            'deal_id' => $dealId,
            'execute_at' => time() + 300,
            'created_at' => time()
        ];
        logMessage("Новая задача на рассылку сохранена для сделки {$dealId} (через 5 минут)");
    }

    file_put_contents($SCHEDULED_FILE, json_encode($tasks, JSON_PRETTY_PRINT));
}

// ====================== ЗАПУСК ======================
$isWebhook = isset($_POST['event']) || isset($_POST['auth']);

if (!$isWebhook) {
    $dealId = (int)($_GET['deal_id'] ?? 0);
    if ($dealId) scheduleMassSend($dealId);
    else echo "Usage: ?deal_id=XXX";
    exit;
}

$lockFp = acquireLock($lockFile);
if (!$lockFp) die("Lock failed");

$event = $_POST['event'] ?? '';
$dealId = (int)($_POST['data']['FIELDS']['ID'] ?? 0);

logMessage("Событие: {$event} | Сделка: {$dealId}");

if ($dealId) {
    $dealData = makeBitrixRequest('crm.deal.get', ['id' => $dealId]);
    if (!empty($dealData['result'])) {
        $stageId = $dealData['result']['STAGE_ID'] ?? '';
        logMessage("Актуальная стадия: {$stageId}");

        // Правильная проверка "Нераспределенная"
        $isUnassigned = false;
        if ($stageId === 'NEW' || preg_match('/^C\d+:NEW$/', $stageId)) {
            $isUnassigned = true;
        }

        if ($isUnassigned) {
            scheduleMassSend($dealId);
        } else {
            logMessage("Стадия {$stageId} — рассылка не требуется");
        }
    }
}

releaseLock($lockFp);
echo "OK";

function acquireLock($lockFile, $timeout = 10) {
    $fp = fopen($lockFile, 'w');
    if (!$fp) return false;
    $start = time();
    while (!flock($fp, LOCK_EX | LOCK_NB)) {
        if (time() - $start > $timeout) return false;
        usleep(100000);
    }
    return $fp;
}

function releaseLock($fp) {
    if ($fp) {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}
?>