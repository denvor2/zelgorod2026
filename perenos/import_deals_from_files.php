<?php
// =====================================================
// 1. КОНФИГУРАЦИЯ
// =====================================================
$targetWebhook = 'https://zelgorod.bitrix24.ru/rest/1/s2odwtvzkb4zvqa0/';
$importDir = __DIR__ . '/exports/';
$logFile = __DIR__ . '/import_deals.log';

// =====================================================
// 2. МАППИНГ (скопировать из основного скрипта)
// =====================================================
// Вставьте сюда полные массивы $stageMapping, $valueMapping, $propertyMapping, $textMaps
// (из вашего скрипта)

// =====================================================
// 3. ЛОГИРОВАНИЕ
// =====================================================
function writeLog($message, $logFile) {
    $timestamp = date('Y-m-d H:i:s');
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

// =====================================================
// 4. ПОЛУЧЕНИЕ СПИСКА ФАЙЛОВ ДЛЯ ИМПОРТА
// =====================================================
$files = glob($importDir . 'deals_*.json');
if (empty($files)) {
    die("Нет файлов для импорта.\n");
}

// Сортируем по дате (самые старые первыми)
sort($files);

foreach ($files as $dealFile) {
    $timestamp = preg_replace('/^.+deals_(\d{8}_\d{6})\.json$/', '$1', $dealFile);
    $taskFile = $importDir . "tasks_{$timestamp}.json";
    $commentFile = $importDir . "deal_comments_{$timestamp}.json";

    if (!file_exists($taskFile) || !file_exists($commentFile)) {
        writeLog("Пропускаем $dealFile: отсутствуют парные файлы задач или комментариев.", $logFile);
        continue;
    }

    $dealsData = json_decode(file_get_contents($dealFile), true)['items'] ?? [];
    $tasksData = json_decode(file_get_contents($taskFile), true)['items'] ?? [];
    $commentsData = json_decode(file_get_contents($commentFile), true)['items'] ?? [];

    writeLog("Начало импорта пакета $timestamp. Сделок: " . count($dealsData), $logFile);

    // Для удобства создадим ассоциативные массивы по deal_id
    $tasksMap = [];
    foreach ($tasksData as $item) {
        $tasksMap[$item['deal_id']] = $item['tasks'];
    }
    $commentsMap = [];
    foreach ($commentsData as $item) {
        $commentsMap[$item['deal_id']] = $item['comments'];
    }

    foreach ($dealsData as $idx => $dealItem) {
        $dealData = $dealItem['deal'];
        $objectData = $dealItem['object'];
        $contactData = $dealItem['contact'];

        $dealId = $dealData['ID'];
        writeLog("Импорт сделки ID $dealId ($idx+1 из " . count($dealsData) . ")", $logFile);

        // 4.1. Создание контакта (если есть)
        $newContactId = null;
        if ($contactData) {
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
            $result = restCall($targetWebhook . 'crm.contact.add', ['fields' => $contactFields]);
            if (isset($result['result'])) {
                $newContactId = $result['result'];
                writeLog("Контакт создан ID: $newContactId", $logFile);
            } else {
                writeLog("Ошибка создания контакта: " . json_encode($result), $logFile);
            }
        }

        // 4.2. Подготовка полей сделки
        $newDeal = [];
        $newDeal['TITLE'] = $dealData['TITLE'] ?? '';
        // Статус
        $sourceStageId = $dealData['STAGE_ID'] ?? '';
        if (isset($stageMapping[$sourceStageId])) {
            $newDeal['STAGE_ID'] = $stageMapping[$sourceStageId];
        } else {
            $newDeal['STAGE_ID'] = '101';
        }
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
        $newDeal['CONTACT_IDS'] = $newContactId ? [$newContactId] : [];
        $newDeal['UTM_SOURCE'] = $dealData['UTM_SOURCE'] ?? '';
        $newDeal['UTM_MEDIUM'] = $dealData['UTM_MEDIUM'] ?? '';
        $newDeal['UTM_CAMPAIGN'] = $dealData['UTM_CAMPAIGN'] ?? '';
        $newDeal['UTM_CONTENT'] = $dealData['UTM_CONTENT'] ?? '';
        $newDeal['UTM_TERM'] = $dealData['UTM_TERM'] ?? '';

        // Маппинг свойств объекта
        $elementData = $objectData ?? [];
        // Используем те же функции из основного скрипта (getPropValue, mapValue) – их нужно скопировать
        // или встроить логику.

        // ...

        // 4.3. Фото объекта (из objectData['_FILES'])
        $photos = $objectData['_FILES'] ?? [];
        if (!empty($photos)) {
            $photosForCloud = [];
            foreach ($photos as $photo) {
                $photosForCloud[] = [
                    'fileData' => [
                        'fileName' => $photo['name'],
                        'fileContent' => $photo['content'], 
                    ]
                ];
            }
            if (count($photosForCloud) > 20) $photosForCloud = array_slice($photosForCloud, 0, 20);
            $newDeal['UF_CRM_1751554338'] = $photosForCloud;
        }

        // 4.4. Создание сделки
        $result = restCall($targetWebhook . 'crm.deal.add', ['fields' => $newDeal]);
        if (isset($result['error'])) {
            writeLog("Ошибка создания сделки: " . json_encode($result), $logFile);
            continue;
        }
        $newDealId = $result['result'];
        writeLog("Сделка создана ID: $newDealId", $logFile);

        // 4.5. Задачи
        $tasks = $tasksMap[$dealId] ?? [];
        foreach ($tasks as $taskData) {
            $taskFields = [
                'TITLE' => $taskData['TITLE'] ?? 'Задача',
                'DESCRIPTION' => $taskData['DESCRIPTION'] ?? '',
                'RESPONSIBLE_ID' => 1,
                'CREATED_BY' => 1,
                'DEADLINE' => $taskData['DEADLINE'] ?? null,
                'PRIORITY' => $taskData['PRIORITY'] ?? 2,
                'UF_CRM_TASK' => ['D_' . $newDealId],
                'STATUS' => $taskData['STATUS'] ?? 2,
                'CREATED_DATE' => $taskData['CREATED_DATE'] ?? null,
            ];
            // Комментарии добавим в DESCRIPTION
            $comments = $taskData['_COMMENTS'] ?? [];
            if ($comments) {
                $texts = [];
                foreach ($comments as $c) {
                    $texts[] = "[{$c['date']}] {$c['author']}: " . strip_tags($c['text']);
                }
                $taskFields['DESCRIPTION'] .= "\n\n--- КОММЕНТАРИИ ---\n" . implode("\n", $texts);
            }

            $resultTask = restCall($targetWebhook . 'tasks.task.add', ['fields' => $taskFields]);
            if (isset($resultTask['result'])) {
                $newTaskId = $resultTask['result'];
                writeLog("Задача создана ID: $newTaskId", $logFile);

                // Файлы задачи
                $files = $taskData['_FILES'] ?? [];
                foreach ($files as $file) {
                    $uploadResult = restCall($targetWebhook . 'tasks.task.file.add', [
                        'taskId' => $newTaskId,
                        'file' => [
                            'fileData' => [
                                'fileName' => $file['name'],
                                'fileContent' => $file['content'],
                            ]
                        ]
                    ]);
                    if (isset($uploadResult['result'])) {
                        writeLog("Файл задачи загружен", $logFile);
                    } else {
                        writeLog("Ошибка загрузки файла задачи: " . json_encode($uploadResult), $logFile);
                    }
                }
            } else {
                writeLog("Ошибка создания задачи: " . json_encode($resultTask), $logFile);
            }
        }

        // 4.6. Комментарии к сделке
        $dealComments = $commentsMap[$dealId] ?? [];
        foreach ($dealComments as $comment) {
            $commentData = [
                'ENTITY_ID' => $newDealId,
                'ENTITY_TYPE' => 'deal',
                'COMMENT' => $comment['COMMENT'] ?? '',
                'AUTHOR_ID' => $comment['AUTHOR_ID'] ?? null,
                'CREATED' => $comment['CREATED'] ?? null,
            ];
            $resultComment = restCall($targetWebhook . 'crm.timeline.comment.add', ['fields' => $commentData]);
            if (!isset($resultComment['result'])) {
                writeLog("Ошибка добавления комментария: " . json_encode($resultComment), $logFile);
            }
        }

        // Пауза между сделками
        usleep(200000); // 0.2 сек
    }

    // После успешного импорта пакета – перемещаем файлы в архив 
    $archiveDir = $importDir . 'archive/';
    if (!is_dir($archiveDir)) mkdir($archiveDir, 0755, true);
    rename($dealFile, $archiveDir . basename($dealFile));
    rename($taskFile, $archiveDir . basename($taskFile));
    rename($commentFile, $archiveDir . basename($commentFile));
    writeLog("Пакет $timestamp импортирован, файлы перемещены в архив.", $logFile);
}

writeLog("Импорт завершён.", $logFile);
echo "Импорт завершён.\n";