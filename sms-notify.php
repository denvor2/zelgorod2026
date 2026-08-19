<?php
ini_set('display_errors', 0);
error_reporting(0);

$tokenFile = __DIR__ . '/tokens.json';
$logFile   = __DIR__ . '/sms-notify.log';
$lockFile  = __DIR__ . '/sms-notify.lock';

$webhookUrl = "https://zelgorod.bitrix24.ru/rest/1/lxp9l9nvq524weq7z8ejq1l7mnc2jzcv/";

$clientId     = 'local.6a1419fe85b040.78824387';
$clientSecret = 'TV3T7M5lgqbu31Sm2Qcq45U2Bb8GVTJjFVyCvjLzt3g4NzQ1Es';

$TARGETSMS_LOGIN = 'zelgorod';   
$TARGETSMS_PASSWORD = 's1word';   
$TARGETSMS_SENDER = 'zelgorod.ru';    

$ALLOWED_CATEGORIES = [0, 59, 71, 63, 31, 73];
$CATEGORY_NAMES = [
    0  => 'Покупка квартиры/комнаты',
    59 => 'Покупка загородной',
    71 => 'Продажа коммерции',
    63 => 'Аренда квартиры/комнаты',
    31 => 'Аренда загородной',
    73 => 'Аренда коммерции'
];

function logMessage($message) {
    global $logFile;
    $timestamp = date('Y-m-d H:i:s');
    $logEntry = "[{$timestamp}] {$message}\n";
    @file_put_contents($logFile, $logEntry, FILE_APPEND);
    error_log($logEntry);
}

function getAccessToken() {
    global $tokenFile, $clientId, $clientSecret;
    if (!file_exists($tokenFile)) return null;

    $tokens = json_decode(file_get_contents($tokenFile), true) ?: [];
    $accessToken  = $tokens['access_token'] ?? '';
    $refreshToken = $tokens['refresh_token'] ?? '';
    $expiresAt    = $tokens['expires_at'] ?? 0;

    $now = time();
    if ($expiresAt <= 0 || $now > $expiresAt - 300) {
        $ch = curl_init('https://oauth.bitrix24.tech/oauth/token/');
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
            'grant_type'    => 'refresh_token',
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'refresh_token' => $refreshToken,
        ]));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $response = curl_exec($ch);
        curl_close($ch);

        $newTokens = json_decode($response, true);
        if (isset($newTokens['access_token'])) {
            $accessToken = $newTokens['access_token'];
            $saveData = $newTokens;
            $saveData['expires_at'] = time() + ($newTokens['expires_in'] ?? 3600);
            file_put_contents($tokenFile, json_encode($saveData, JSON_PRETTY_PRINT));
        }
    }
    return $accessToken;
}

function callBitrixOAuth($method, $params = []) {
    $accessToken = getAccessToken();
    if (!$accessToken) return ['error' => 'No access token'];
    
    $params['auth'] = $accessToken;
    $url = "https://zelgorod.bitrix24.ru/rest/{$method}";
    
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

function formatPhone($phone) {
    if (empty($phone)) return null;
    
    $clean = preg_replace('/[^0-9]/', '', $phone);
    
    if (strlen($clean) == 11 && $clean[0] == '8') {
        return '+7' . substr($clean, 1);
    } elseif (strlen($clean) == 10) {
        return '+7' . $clean;
    } elseif (strlen($clean) == 11 && $clean[0] == '7') {
        return '+' . $clean;
    } elseif (strlen($clean) == 12 && $clean[0] == '7') {
        return '+' . $clean;
    }
    
    return '+' . $clean;
}

function sendSms($phone, $message, $recipientType) {
    global $TARGETSMS_LOGIN, $TARGETSMS_PASSWORD, $TARGETSMS_SENDER;

    $phone = formatPhone($phone);
    if (!$phone) {
        logMessage("Не удалось отформатировать номер телефона");
        return false;
    }

    $phoneForSend = ltrim($phone, '+');
    
    logMessage("Отправка СМС {$recipientType} на номер: {$phoneForSend}");
    logMessage("Текст: {$message}");
    
    $url = 'https://sms.targetsms.ru/sendsms.php?' . http_build_query([
        'user'  => $TARGETSMS_LOGIN,
        'pwd'   => $TARGETSMS_PASSWORD,
        'sadr'  => $TARGETSMS_SENDER,
        'dadr'  => $phoneForSend,
        'text'  => $message
    ]);
    
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    logMessage("HTTP код: {$httpCode}");
    logMessage("Ответ сервера: " . trim($response));
    
    if ($response === false) {
        logMessage("CURL ошибка");
        return false;
    }
    
    $response = trim($response);
    
    if (strpos($response, 'ERROR') !== false || strpos($response, 'error') !== false) {
        logMessage("Ошибка TargetSMS: " . $response);
        return false;
    }
    
    if (is_numeric($response) && $response > 0) {
        logMessage("СМС {$recipientType} отправлено успешно (ID: {$response})");
        return true;
    }
    
    logMessage("СМС {$recipientType} отправлено (ответ: {$response})");
    return true;
}

function getClientPhone($deal) {
    $contactId = $deal['CONTACT_ID'] ?? 0;
    if (!$contactId) return null;
    
    $contactData = callBitrixOAuth('crm.contact.get', ['id' => $contactId]);
    if (empty($contactData['result'])) return null;
    
    $contact = $contactData['result'];
    foreach ($contact['PHONE'] ?? [] as $p) {
        if (!empty($p['VALUE'])) {
            return $p['VALUE'];
        }
    }
    return null;
}

function getClientName($deal) {
    $contactId = $deal['CONTACT_ID'] ?? 0;
    if (!$contactId) return 'Клиент';
    
    $contactData = callBitrixOAuth('crm.contact.get', ['id' => $contactId]);
    if (empty($contactData['result'])) return 'Клиент';
    
    $contact = $contactData['result'];
    $name = trim(($contact['NAME'] ?? '') . ' ' . ($contact['LAST_NAME'] ?? ''));
    return $name ?: 'Клиент';
}

function getManagerPhone($userId) {
    $userData = callBitrixOAuth('user.get', ['id' => $userId]);
    if (empty($userData['result'][0])) {
        logMessage("Пользователь ID {$userId} не найден");
        return null;
    }
    
    $user = $userData['result'][0];
    
    logMessage("Поиск телефона для менеджера ID {$userId} ({$user['NAME']} {$user['LAST_NAME']})");

    $possiblePhones = [
        $user['PERSONAL_MOBILE'] ?? '',
        $user['PERSONAL_PHONE'] ?? '',
        $user['WORK_PHONE'] ?? '',
        $user['UF_PHONE'] ?? '',
        $user['PHONE'] ?? ''
    ];
    
    foreach ($possiblePhones as $ph) {
        if (!empty($ph)) {
            $clean = preg_replace('/[^0-9]/', '', $ph);
            if (strlen($clean) >= 10) {
                logMessage("Найден телефон: {$ph}");
                return $ph;
            }
        }
    }
    
    logMessage("Телефон менеджера не найден ни в одном поле");
    return null;
}

function processDeal($dealId) {
    logMessage("=== НАЧАЛО ОБРАБОТКИ СДЕЛКИ {$dealId} ===");
    
    global $ALLOWED_CATEGORIES, $CATEGORY_NAMES;

    $dealData = callBitrixOAuth('crm.deal.get', ['id' => $dealId]);
    if (empty($dealData['result'])) {
        logMessage("Сделка не найдена");
        return false;
    }
    $deal = $dealData['result'];
    $sendOption = (int)($deal['UF_CRM_1755686152'] ?? 0);
    logMessage("Опция отправки: {$sendOption}");
    
    $sendToClient = ($sendOption == 321 || $sendOption == 325);
    $sendToManager = ($sendOption == 319 || $sendOption == 325);
    
    if (!$sendToClient && !$sendToManager) {
        logMessage("Отправка СМС не требуется");
        return false;
    }
    $categoryId = (int)($deal['CATEGORY_ID'] ?? 0);
    if (!in_array($categoryId, $ALLOWED_CATEGORIES)) {
        logMessage("Категория {$categoryId} не разрешена");
        return false;
    }
    logMessage("Категория разрешена: " . ($CATEGORY_NAMES[$categoryId] ?? $categoryId));
    $linkedDealId = (int)($deal['UF_CRM_1751525333'] ?? 0);
    if (!$linkedDealId) {
        logMessage("Нет связанной сделки");
        return false;
    }
    logMessage("ID связанной сделки: {$linkedDealId}");

    $linkedDealData = callBitrixOAuth('crm.deal.get', ['id' => $linkedDealId]);
    if (empty($linkedDealData['result'])) {
        logMessage("Связанная сделка не найдена");
        return false;
    }
    $linkedDeal = $linkedDealData['result'];
    $objectTitle = $linkedDeal['TITLE'] ?? "Объект {$linkedDealId}";
    
    $managerId = (int)($linkedDeal['ASSIGNED_BY_ID'] ?? $linkedDeal['ASSIGNED_ID'] ?? 0);
    $managerName = 'Не назначен';
    $managerPhone = null;
    
    if ($managerId) {
        $userData = callBitrixOAuth('user.get', ['id' => $managerId]);
        if (!empty($userData['result'][0])) {
            $user = $userData['result'][0];
            $managerName = trim(($user['NAME'] ?? '') . ' ' . ($user['LAST_NAME'] ?? ''));
            if (empty($managerName)) $managerName = 'Менеджер';
            $managerPhone = getManagerPhone($managerId);
            if ($managerPhone) {
                logMessage("Телефон менеджера найден: {$managerPhone}");
            } else {
                logMessage("ВНИМАНИЕ: У менеджера {$managerName} не заполнен номер телефона!");
            }
            $messengers = $user['UF_USR_1778852417589'] ?? [];
            logMessage("Мессенджеры менеджера: " . implode(', ', (array)$messengers));
            
            if ($sendToManager && !in_array(1841, (array)$messengers)) {
                logMessage("Менеджер не использует СМС (выбран мессенджер с кодом: " . implode(', ', (array)$messengers) . ")");
                $sendToManager = false;
            }
        }
    }

    $clientName = getClientName($deal);
    $clientPhone = getClientPhone($deal);
    if (empty($clientPhone)) {
        $clientPhone = null;
        logMessage("ВНИМАНИЕ: У клиента {$clientName} не заполнен номер телефона!");
    } else {
        logMessage("Телефон клиента: {$clientPhone}");
    }

    $smsTextForClient = "{$objectTitle} занимается {$managerName}";
    if ($managerPhone) {
        $formattedManagerPhone = formatPhone($managerPhone);
        $smsTextForClient .= " {$formattedManagerPhone}";
    } else {
        $smsTextForClient .= " (телефон не указан)";
    }

    $smsTextForManager = "По {$objectTitle} звонил {$clientName}";
    if ($clientPhone) {
        $formattedClientPhone = formatPhone($clientPhone);
        $smsTextForManager .= " {$formattedClientPhone}";
    } else {
        $smsTextForManager .= " (телефон не указан)";
    }
    
    logMessage("Текст для клиента: {$smsTextForClient}");
    logMessage("Текст для риэлтора: {$smsTextForManager}");
    
    $success = false;
    $timelineMessages = [];

    if ($sendToManager && $managerId && $managerPhone) {
        logMessage("--- Отправка риэлтору ---");
        if (sendSms($managerPhone, $smsTextForManager, 'риэлтору')) {
            $timelineMessages[] = "СМС уведомление отправлено риэлтору {$managerName} с текстом: {$smsTextForManager}";
            $success = true;
        } else {
            $timelineMessages[] = "Ошибка отправки СМС риэлтору {$managerName}";
        }
    } elseif ($sendToManager && !$managerPhone) {
        $timelineMessages[] = "Не удалось отправить СМС риэлтору: не найден номер телефона в профиле";
    }

    if ($sendToClient && $clientPhone) {
        logMessage("--- Отправка клиенту ---");
        if (sendSms($clientPhone, $smsTextForClient, 'клиенту')) {
            $timelineMessages[] = "СМС уведомление отправлено клиенту {$clientName} с текстом: {$smsTextForClient}";
            $success = true;
        } else {
            $timelineMessages[] = "Ошибка отправки СМС клиенту {$clientName}";
        }
    } elseif ($sendToClient && !$clientPhone) {
        $timelineMessages[] = "Не удалось отправить СМС клиенту: не найден номер телефона";
    }

    foreach ($timelineMessages as $msg) {
        callBitrixOAuth('crm.timeline.comment.add', [
            'fields' => [
                'ENTITY_ID' => $dealId,
                'ENTITY_TYPE' => 'deal',
                'COMMENT' => $msg
            ]
        ]);
    }

    logMessage($success ? "=== УСПЕШНО ===" : "=== НЕУДАЧА ===");
    return $success;
}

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

$isWebhook = isset($_POST['event']) || isset($_POST['auth']);

if (!$isWebhook) {
    $dealId = (int)($_GET['deal_id'] ?? 0);
    if ($dealId) processDeal($dealId);
    else echo "Usage: ?deal_id=XXX";
    exit;
}

$lockFp = acquireLock($lockFile);
if (!$lockFp) die("Lock failed");

$event = $_POST['event'] ?? '';
if ($event !== 'ONCRMDEALADD') {
    releaseLock($lockFp);
    die('Not a create event');
}

$dealId = (int)($_POST['data']['FIELDS']['ID'] ?? 0);
if (!$dealId) {
    releaseLock($lockFp);
    die('No deal ID');
}

$result = processDeal($dealId);
releaseLock($lockFp);

echo $result ? "OK" : "ERROR";
?>