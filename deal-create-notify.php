<?php
ini_set('display_errors', 0);
error_reporting(0);

$tokenFile = __DIR__ . '/tokens.json';
$logFile   = __DIR__ . '/deal-notify.log';
$lockFile  = __DIR__ . '/deal-notify.lock';

$webhookUrl = "https://zelgorod.bitrix24.ru/rest/25/xdjlf00ieaozkc9z/";

$clientId     = 'local.6a1419fe85b040.78824387';
$clientSecret = 'TV3T7M5lgqbu31Sm2Qcq45U2Bb8GVTJjFVyCvjLzt3g4NzQ1Es';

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

function sendToManagerChat($chatId, $messageText) {
    global $webhookUrl;

    logMessage("Отправка в чат менеджера: {$chatId}");

    $url = rtrim($webhookUrl, '/') . '/im.message.add';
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

function processDeal($dealId) {
    logMessage("=== PROCESSING DEAL {$dealId} ===");
    sleep(2);

    global $ALLOWED_CATEGORIES;

    $dealData = callBitrixOAuth('crm.deal.get', ['id' => $dealId]);
    if (empty($dealData['result'])) {
        logMessage("Deal not found");
        return false;
    }

    $deal = $dealData['result'];

    $sendOption = (int)($deal['UF_CRM_1755686152'] ?? 0);
    logMessage("Значение поля отправки (UF_CRM_1755686152): {$sendOption}");

    if (!in_array($sendOption, [325, 319])) {
        logMessage("Отправка риэлтору запрещена по настройке поля (значение {$sendOption})");
        return false;
    }

    $categoryId = (int)($deal['CATEGORY_ID'] ?? 0);
    if (!in_array($categoryId, $ALLOWED_CATEGORIES)) {
        logMessage("Category not allowed");
        return false;
    }

    $linkedDealId = (int)($deal['UF_CRM_1751525333'] ?? 0);
    if (!$linkedDealId) {
        logMessage("No linked deal");
        return false;
    }

    $linkedDealData = callBitrixOAuth('crm.deal.get', ['id' => $linkedDealId]);
    if (empty($linkedDealData['result'])) {
        logMessage("Linked deal not found");
        return false;
    }

    $linkedDeal = $linkedDealData['result'];

    $responsibleId = (int)($linkedDeal['ASSIGNED_BY_ID'] ?? $linkedDeal['ASSIGNED_ID'] ?? 0);
    if (!$responsibleId) {
        logMessage("No responsible found");
        return false;
    }

    $userData = callBitrixOAuth('user.get', ['ID' => $responsibleId]);
    if (empty($userData['result'][0])) {
        logMessage("User not found");
        return false;
    }

    $user = $userData['result'][0];
    $userName = trim(($user['NAME'] ?? '') . ' ' . ($user['LAST_NAME'] ?? ''));

    $messengers = $user['UF_USR_1778852417589'] ?? [];
    if (!in_array(1839, (array)$messengers)) {
        logMessage("Менеджер {$userName} не использует Макс");
        return false;
    }

    $chatId = (int)($user['UF_USR_1780308614804'] ?? 0);
    if ($chatId <= 0) {
        logMessage("У менеджера {$userName} не заполнено поле UF_USR_1780308614804 с ID чата");
        return false;
    }

    logMessage("Отправляем менеджеру: {$userName} | Чат: {$chatId}");

    $clientName = 'Клиент';
    $clientPhone = '';
    if (!empty($deal['CONTACT_ID'])) {
        $contactData = callBitrixOAuth('crm.contact.get', ['id' => $deal['CONTACT_ID']]);
        if (!empty($contactData['result'])) {
            $c = $contactData['result'];
            $clientName = trim(($c['NAME'] ?? '') . ' ' . ($c['LAST_NAME'] ?? ''));
            foreach ($c['PHONE'] ?? [] as $p) {
                if (!empty($p['VALUE'])) {
                    $clientPhone = $p['VALUE'];
                    break;
                }
            }
        }
    }

    $objectTitle = $linkedDeal['TITLE'] ?? "Объект {$linkedDealId}";
    $messageText = "По {$objectTitle} звонил {$clientName} {$clientPhone}";

    $sendResult = sendToManagerChat($chatId, $messageText);

    if ($sendResult) {
        $comment = "Уведомление отправлено в MAX менеджеру {$userName}\n{$messageText}";
        callBitrixOAuth('crm.timeline.comment.add', [
            'fields' => [
                'ENTITY_ID' => $dealId,
                'ENTITY_TYPE' => 'deal',
                'COMMENT' => $comment
            ]
        ]);
        logMessage("SUCCESS: Notification sent to {$userName}");
        return true;
    }

    return false;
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