<?php
ini_set('display_errors', 0);
error_reporting(0);

define('BITRIX_WEBHOOK', 'https://zelgorod.bitrix24.ru/rest/1/s2odwtvzkb4zvqa0/');
define('LOG_FILE', __DIR__ . '/deal-status.log');

define('SETTINGS_LIST_ID', 39);
define('SETTINGS_ELEMENT_ID', 41);
define('SETTINGS_PROPERTY_ID', 143);

$ALLOWED_CATEGORIES = [0, 59, 71, 63, 31, 73];

$SCHEDULED_FILE = __DIR__ . '/scheduled_tasks.json';

function logMessage($message) {
    $timestamp = date('Y-m-d H:i:s');
    $logEntry = "[{$timestamp}] {$message}\n";
    @file_put_contents(LOG_FILE, $logEntry, FILE_APPEND);
}

function makeBitrixRequest($method, $params = []) {
    $url = BITRIX_WEBHOOK . $method;
    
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

function getAssignedMinutes() {
    logMessage("Получение времени из списка");
    
    $response = makeBitrixRequest('lists.element.get', [
        'IBLOCK_TYPE_ID' => 'lists',
        'IBLOCK_ID' => SETTINGS_LIST_ID,
        'ELEMENT_ID' => SETTINGS_ELEMENT_ID
    ]);
    
    if ($response && isset($response['result'][0])) {
        $element = $response['result'][0];
        $propKey = 'PROPERTY_' . SETTINGS_PROPERTY_ID;
        
        if (isset($element[$propKey])) {
            $prop = $element[$propKey];
            if (is_array($prop)) {
                $minutes = (int)reset($prop);
            } else {
                $minutes = (int)$prop;
            }
            
            if ($minutes > 0) {
                logMessage("Время из списка: {$minutes} минут");
                return $minutes;
            }
        }
    }
    
    logMessage("Время не получено, использую 180 минут");
    return 180;
}

// Функция формирования правильного статуса в зависимости от категории
function getStageId($categoryId, $stageCode) {
    // Для категории 0 (Покупка квартиры/комнаты) - без префикса
    if ($categoryId == 0) {
        return $stageCode;
    }
    // Для остальных категорий - с префиксом C{ID}:
    return 'C' . $categoryId . ':' . $stageCode;
}

function setDealStatus($dealId, $categoryId, $stageCode) {
    $stageId = getStageId($categoryId, $stageCode);
    logMessage("Установка статуса: {$stageId} (категория {$categoryId})");
    
    $result = makeBitrixRequest('crm.deal.update', [
        'id' => $dealId,
        'fields' => ['STAGE_ID' => $stageId]
    ]);
    
    if (isset($result['error'])) {
        logMessage("Ошибка: " . ($result['error_description'] ?? $result['error']));
        return false;
    }
    
    logMessage("Статус установлен");
    return true;
}

function assignManager($dealId, $managerId) {
    logMessage("Назначение ответственного менеджера ID: {$managerId}");
    
    $result = makeBitrixRequest('crm.deal.update', [
        'id' => $dealId,
        'fields' => ['ASSIGNED_BY_ID' => $managerId]
    ]);
    
    if (isset($result['error'])) {
        logMessage("Ошибка: " . ($result['error_description'] ?? $result['error']));
        return false;
    }
    
    logMessage("Менеджер назначен");
    return true;
}

function scheduleTask($dealId, $expiresAt, $categoryId) {
    global $SCHEDULED_FILE;
    
    $tasks = [];
    if (file_exists($SCHEDULED_FILE)) {
        $tasks = json_decode(file_get_contents($SCHEDULED_FILE), true) ?: [];
    }
    
    $tasks[$dealId] = [
        'deal_id' => $dealId,
        'expires_at' => $expiresAt,
        'category_id' => $categoryId,
        'created_at' => time()
    ];
    
    file_put_contents($SCHEDULED_FILE, json_encode($tasks, JSON_PRETTY_PRINT));
    logMessage("Задача сохранена, смена статуса в " . date('Y-m-d H:i:s', $expiresAt));
}

function processNewDeal($dealId) {
    logMessage("=== НОВАЯ СДЕЛКА {$dealId} ===");
    
    global $ALLOWED_CATEGORIES;
    
    $dealData = makeBitrixRequest('crm.deal.get', ['id' => $dealId]);
    if (empty($dealData['result'])) {
        logMessage("Сделка не найдена");
        return false;
    }
    $deal = $dealData['result'];
    
    $categoryId = (int)($deal['CATEGORY_ID'] ?? 0);
    if (!in_array($categoryId, $ALLOWED_CATEGORIES)) {
        logMessage("Категория {$categoryId} не в списке");
        return false;
    }
    
    $linkedDealId = (int)($deal['UF_CRM_1751525333'] ?? 0);
    if (!$linkedDealId) {
        logMessage("Нет связанной сделки");
        return false;
    }
    
    $linkedDealData = makeBitrixRequest('crm.deal.get', ['id' => $linkedDealId]);
    if (empty($linkedDealData['result'])) {
        logMessage("Связанная сделка не найдена");
        return false;
    }
    
    $linkedDeal = $linkedDealData['result'];
    $managerId = (int)($linkedDeal['ASSIGNED_BY_ID'] ?? 0);
    
    if (!$managerId) {
        logMessage("Нет ответственного в связанной сделке");
        return false;
    }
    
    $minutes = getAssignedMinutes();
    $expiresAt = time() + ($minutes * 60);
    
    logMessage("Время до смены: {$minutes} минут");
    
    // Устанавливаем статус "Назначен ответственный" (PREPARATION)
    if (!setDealStatus($dealId, $categoryId, 'PREPARATION')) {
        return false;
    }
    
    // Назначаем менеджера
    if (!assignManager($dealId, $managerId)) {
        return false;
    }
    
    scheduleTask($dealId, $expiresAt, $categoryId);
    
    $managerName = '';
    $userData = makeBitrixRequest('user.get', ['id' => $managerId]);
    if (!empty($userData['result'][0])) {
        $managerName = trim(($userData['result'][0]['NAME'] ?? '') . ' ' . ($userData['result'][0]['LAST_NAME'] ?? ''));
    }
    
    makeBitrixRequest('crm.timeline.comment.add', [
        'fields' => [
            'ENTITY_ID' => $dealId,
            'ENTITY_TYPE' => 'deal',
            'COMMENT' => "Назначен ответственный: {$managerName}\nСтатус сменится на \"Нераспределенная\" через {$minutes} минут"
        ]
    ]);
    
    logMessage("=== УСПЕШНО ===");
    return true;
}

$isWebhook = isset($_POST['event']) || isset($_POST['auth']);

if (!$isWebhook) {
    $dealId = (int)($_GET['deal_id'] ?? 0);
    if ($dealId) processNewDeal($dealId);
    exit;
}

$event = $_POST['event'] ?? '';
if ($event !== 'ONCRMDEALADD') {
    die('Not a create event');
}

$dealId = (int)($_POST['data']['FIELDS']['ID'] ?? 0);
if (!$dealId) {
    die('No deal ID');
}

$result = processNewDeal($dealId);
echo $result ? "OK" : "ERROR";
?>