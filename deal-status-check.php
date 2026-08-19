<?php
ini_set('display_errors', 0);
error_reporting(0);

define('BITRIX_WEBHOOK', 'https://zelgorod.bitrix24.ru/rest/1/s2odwtvzkb4zvqa0/');
define('LOG_FILE', __DIR__ . '/deal-status.log');
define('LOCK_FILE', __DIR__ . '/deal-status-check.lock');

$SCHEDULED_FILE = __DIR__ . '/scheduled_tasks.json';

function logMessage($message) {
    $timestamp = date('Y-m-d H:i:s');
    $logEntry = "[{$timestamp}] [CHECK] {$message}\n";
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

function getStageId($categoryId, $stageCode) {
    if ($categoryId == 0) {
        return $stageCode;
    }
    return 'C' . $categoryId . ':' . $stageCode;
}

function setDealStatus($dealId, $categoryId, $stageCode) {
    $stageId = getStageId($categoryId, $stageCode);
    logMessage("Смена статуса сделки {$dealId} на {$stageId}");
    
    $result = makeBitrixRequest('crm.deal.update', [
        'id' => $dealId,
        'fields' => ['STAGE_ID' => $stageId]
    ]);
    
    if (isset($result['error'])) {
        logMessage("Ошибка: " . ($result['error_description'] ?? $result['error']));
        return false;
    }
    
    logMessage("Статус изменён");
    return true;
}

function acquireLock($lockFile, $timeout = 30) {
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

$lockFp = acquireLock(LOCK_FILE);
if (!$lockFp) {
    logMessage("Блокировка не получена");
    exit;
}

logMessage("=== ПРОВЕРКА ===");

if (!file_exists($SCHEDULED_FILE)) {
    logMessage("Нет задач");
    releaseLock($lockFp);
    exit;
}

$tasks = json_decode(file_get_contents($SCHEDULED_FILE), true) ?: [];
$now = time();
$changed = 0;

foreach ($tasks as $dealId => $task) {
    if ($task['expires_at'] <= $now) {
        logMessage("Сделка {$dealId}: время истекло");
        
        $categoryId = $task['category_id'];
        
        if (setDealStatus($dealId, $categoryId, 'NEW')) {
            makeBitrixRequest('crm.timeline.comment.add', [
                'fields' => [
                    'ENTITY_ID' => $dealId,
                    'ENTITY_TYPE' => 'deal',
                    'COMMENT' => "Автоматическая смена статуса: время ответственного истекло"
                ]
            ]);
            $changed++;
            unset($tasks[$dealId]);
        }
    }
}

file_put_contents($SCHEDULED_FILE, json_encode($tasks, JSON_PRETTY_PRINT));

logMessage("Изменено: {$changed}, осталось: " . count($tasks));
releaseLock($lockFp);
echo "OK";
?>