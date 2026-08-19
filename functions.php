<?php
// functions.php - общие функции
require_once __DIR__ . '/config.php';

/**
 * Числовой вес уровня лога, чтобы можно было отфильтровать по LOG_LEVEL
 */
function logLevelWeight($level) {
    $weights = ['DEBUG' => 0, 'INFO' => 1, 'WARNING' => 2, 'ERROR' => 3];
    return $weights[$level] ?? 1;
}

/**
 * Логирование
 * Пишет в файл только записи с уровнем >= LOG_LEVEL из config.php,
 * чтобы логи не раздувались, даже если код где-то станет более "разговорчивым".
 */
function logMessage($message, $level = 'INFO') {
    $minLevel = defined('LOG_LEVEL') ? LOG_LEVEL : 'INFO';

    if (logLevelWeight($level) < logLevelWeight($minLevel)) {
        return;
    }

    $date = date('Y-m-d H:i:s');
    $logFile = LOG_DIR . 'log_' . date('Y-m-d') . '.txt';

    if (!is_dir(LOG_DIR)) {
        mkdir(LOG_DIR, 0755, true);
    }

    $logEntry = "[$date] [$level] $message" . PHP_EOL;
    file_put_contents($logFile, $logEntry, FILE_APPEND);

    if (php_sapi_name() === 'cli') {
        echo $logEntry;
    }
}

/**
 * Удаляет файлы логов старше LOG_KEEP_DAYS дней.
 * Вызывается один раз в начале cron.php, чтобы папка logs/ не разрасталась бесконечно.
 */
function cleanupOldLogs() {
    if (!defined('LOG_KEEP_DAYS') || !is_dir(LOG_DIR)) {
        return;
    }

    $files = glob(LOG_DIR . 'log_*.txt');
    if (!$files) {
        return;
    }

    $cutoff = time() - (LOG_KEEP_DAYS * 86400);
    foreach ($files as $file) {
        if (filemtime($file) < $cutoff) {
            @unlink($file);
        }
    }
}

/**
 * Выполнение запроса к API Битрикс24
 */
function bitrixRequest($method, $params = []) {
    $url = BITRIX_WEBHOOK . $method . '/';

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200) {
        logMessage("Ошибка HTTP $httpCode при запросе к Битрикс: $url", 'ERROR');
        return false;
    }

    $result = json_decode($response, true);
    if (!$result || isset($result['error'])) {
        logMessage("Ошибка Битрикс: " . json_encode($result), 'ERROR');
        return false;
    }

    return $result;
}

/**
 * Поиск сделки по ID из поля UF_CRM_1782714332
 */
function findDealByCustomId($customId) {
    if (empty($customId)) {
        return null;
    }

    $params = [
        'filter' => [
            UF_DEAL_ID => $customId
        ],
        'select' => ['ID', 'TITLE', UF_DEAL_ID],
        'order' => ['ID' => 'DESC'],
        'limit' => 1
    ];

    $result = bitrixRequest('crm.deal.list', $params);

    if ($result && isset($result['result']) && count($result['result']) > 0) {
        return $result['result'][0];
    }

    return null;
}

/**
 * Обновление ссылки в сделке по ID сделки
 */
function updateDealLink($dealId, $link, $platform) {
    $fieldMap = [
        'cian' => UF_CIAN,
        'avito' => UF_AVITO,
        'yandex' => UF_YANDEX,
        'domclick' => UF_DOMCLICK
    ];

    $ufField = $fieldMap[$platform] ?? null;
    if (!$ufField) {
        logMessage("Неизвестная платформа: $platform", 'ERROR');
        return false;
    }

    if (!is_numeric($dealId)) {
        logMessage("Некорректный ID сделки: $dealId", 'ERROR');
        return false;
    }

    $params = [
        'ID' => intval($dealId),
        'fields' => [
            $ufField => $link
        ]
    ];

    $result = bitrixRequest('crm.deal.update', $params);

    if ($result && isset($result['result'])) {
        logMessage("Сделка #$dealId обновлена: $ufField = $link", 'INFO');
        return true;
    }

    return false;
}

/**
 * Выполнение HTTP запроса
 */
function httpRequest($url, $method = 'GET', $headers = [], $body = null) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_MAXREDIRS, 5);

    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($body) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
    } elseif ($method === 'GET') {
        curl_setopt($ch, CURLOPT_HTTPGET, true);
    }

    if (!empty($headers)) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($error) {
        logMessage("Ошибка cURL: $error", 'ERROR');
        return false;
    }

    if ($httpCode >= 200 && $httpCode < 300) {
        return $response;
    }

    logMessage("HTTP ошибка $httpCode: " . substr($response, 0, 200), 'ERROR');
    return false;
}
