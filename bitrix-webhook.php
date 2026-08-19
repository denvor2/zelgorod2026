<?php
require_once __DIR__ . '/bitrix_api.php';

define('LOG_FILE', __DIR__ . '/logs/bitrix-webhook.log');
define('TEMP_DIR', __DIR__ . '/temp/');
define('WATERMARKS_DIR', __DIR__ . '/watermarks/');
define('WATERMARK_FLAG_FIELD', 'UF_CRM_1776760146');

ini_set('memory_limit', '512M');
ini_set('max_execution_time', 300);

if (!file_exists(__DIR__ . '/logs')) mkdir(__DIR__ . '/logs', 0777, true);
if (!file_exists(TEMP_DIR)) mkdir(TEMP_DIR, 0777, true);

$secretKey = $_GET['secret'] ?? '';
$allowedSecrets = [
    'blhqdmv2ci8f8f5h',
    'vihul6ai9u8f9wd2jq6p1u0cj8pedyk7'
];

if (!in_array($secretKey, $allowedSecrets)) {
    logMessage("Неверный секретный ключ: {$secretKey}");
    http_response_code(403);
    exit('Forbidden');
}

logMessage('========== НОВЫЙ ЗАПРОС ==========');
logMessage("Секретный ключ: {$secretKey}");

$inputData = $_POST ?: json_decode(file_get_contents('php://input'), true) ?: [];
logMessage('INPUT: ' . json_encode($inputData));

$dealId = 0;
$event = $inputData['event'] ?? '';

if (isset($inputData['data']['FIELDS']['ID'])) {
    $dealId = (int)$inputData['data']['FIELDS']['ID'];
} elseif (isset($inputData['FIELDS']['ID'])) {
    $dealId = (int)$inputData['FIELDS']['ID'];
} elseif (isset($inputData['ID'])) {
    $dealId = (int)$inputData['ID'];
}

if (!$dealId) {
    logMessage("ID не найден");
    echo json_encode(['error' => 'No deal ID']);
    exit;
}

logMessage("Событие: {$event}, Сделка ID: {$dealId}");

if ($event === 'ONCRMDEALADD') {
    logMessage("Это создание новой сделки, ждём 3 секунды...");
    sleep(3);
}

$lockFile = TEMP_DIR . "lock_deal_{$dealId}.lock";
$currentTime = time();

if (file_exists($lockFile)) {
    $lockTime = (int)file_get_contents($lockFile);
    if ($currentTime - $lockTime < 30) {
        logMessage("Сделка {$dealId} уже обрабатывается, пропускаем");
        echo json_encode(['status' => 'locked']);
        exit;
    } else {
        @unlink($lockFile);
    }
}
file_put_contents($lockFile, $currentTime);

$api = new BitrixAPI();
$dealData = $api->getDeal($dealId);

if (isset($dealData['error'])) {
    logMessage("Ошибка получения сделки: " . json_encode($dealData));
    @unlink($lockFile);
    echo json_encode(['error' => $dealData['error']]);
    exit;
}

$deal = $dealData['result'];
logMessage("Сделка получена: {$deal['TITLE']}");

$needWatermark = $deal[WATERMARK_FLAG_FIELD] ?? '';
$needWatermark = ($needWatermark === 'Y' || $needWatermark === true || $needWatermark === 1 || $needWatermark === '1');

logMessage("Флаг 'наносить водяной знак': " . ($needWatermark ? 'ДА' : 'НЕТ'));

if (!$needWatermark) {
    logMessage("Водяной знак не требуется, пропускаем");
    @unlink($lockFile);
    echo json_encode(['status' => 'skipped']);
    exit;
}

$api->updateDeal($dealId, [WATERMARK_FLAG_FIELD => 'N']);
logMessage("Флаг снят");

$fileInfoArray = $deal[BITRIX_FILE_FIELD] ?? [];

if (empty($fileInfoArray)) {
    logMessage("Нет файлов для обработки");
    @unlink($lockFile);
    echo json_encode(['status' => 'no_photos']);
    exit;
}

logMessage("Всего файлов в сделке: " . count($fileInfoArray));

$originalFiles = [];
$alreadyWatermarked = [];

// ===== УЛУЧШЕННАЯ ПРОВЕРКА УЖЕ ОБРАБОТАННЫХ ФАЙЛОВ =====
foreach ($fileInfoArray as $item) {
    if (!is_array($item) || !isset($item['id'])) continue;
   
    $fileId = (int)$item['id'];
    $fileName = $item['fileName'] ?? $item['name'] ?? '';
    $downloadUrl = $item['downloadUrl'] ?? '';
    
    $isWatermarked = false;
    
    // Проверка по имени файла
    if (strpos($fileName, 'watermarked_') !== false) {
        $isWatermarked = true;
        logMessage("Файл ID {$fileId} имеет 'watermarked_' в имени: {$fileName}");
    }
    
    // Проверка по URL
    if (strpos($downloadUrl, 'watermarked') !== false) {
        $isWatermarked = true;
        logMessage("Файл ID {$fileId} имеет 'watermarked' в URL");
    }
    
    // Проверка по формату имени (watermarked_время_айди.jpg)
    if (!$isWatermarked && preg_match('/watermarked_\d+_\d+\.jpg/', $fileName)) {
        $isWatermarked = true;
        logMessage("Файл ID {$fileId} соответствует формату watermarked_*_*");
    }
    
    if ($isWatermarked) {
        $alreadyWatermarked[] = $item;
        logMessage("Уже обработанный файл: ID {$fileId}, имя: {$fileName}");
    } else {
        $originalFiles[] = $item;
        logMessage("Исходный файл для обработки: ID {$fileId}, имя: {$fileName}");
    }
}

if (empty($originalFiles)) {
    logMessage("Нет исходных файлов для обработки");
    @unlink($lockFile);
    echo json_encode(['status' => 'no_original_files']);
    exit;
}

logMessage("Исходных файлов для обработки: " . count($originalFiles));

$settings = getWatermarkSettings();

$watermarkFile = $settings['watermark'] 
    ? WATERMARKS_DIR . $settings['watermark'] 
    : getDefaultWatermark();

if (!$watermarkFile || !file_exists($watermarkFile)) {
    logMessage('Водяной знак не найден');
    @unlink($lockFile);
    exit('No watermark');
}

$watermarkConfig = [
    'size'     => $settings['size'],
    'opacity'  => $settings['opacity'],
    'position' => $settings['position']
];

logMessage("Глобальные настройки: размер={$watermarkConfig['size']}%, прозрачность={$watermarkConfig['opacity']}%, позиция={$watermarkConfig['position']}");

$newWatermarkedFiles = [];
$processedCount = 0;

foreach ($originalFiles as $file) {
    $fileId = $file['id'];
    $fileName = $file['fileName'] ?? $file['name'] ?? '';
    
    // ДОПОЛНИТЕЛЬНАЯ ЗАЩИТА перед обработкой
    if (strpos($fileName, 'watermarked_') !== false) {
        logMessage("Пропускаем файл ID {$fileId}, так как имя содержит 'watermarked_'");
        continue;
    }
    
    logMessage("--- Обработка исходного файла ID: {$fileId}, имя: {$fileName} ---");
    
    $fileResult = $api->getDealFile($dealId, $fileId);
   
    if (isset($fileResult['error'])) {
        logMessage("Ошибка получения файла: " . $fileResult['error']);
        continue;
    }
   
    $fileContent = $fileResult['content'];
    $originalSize = round(strlen($fileContent)/1024, 2);
    logMessage("Файл получен, исходный размер: {$originalSize} KB");
    
    $tempInput = TEMP_DIR . 'input_' . $fileId . '.jpg';
    file_put_contents($tempInput, $fileContent);
    
    $tempResized = TEMP_DIR . 'resized_' . $fileId . '.jpg';
    if (!resizeAndOptimize($tempInput, $tempResized)) {
        logMessage("Ошибка ресайза файла {$fileId}");
        @unlink($tempInput);
        continue;
    }

    $watermarkedContent = applyWatermarkToFile($tempResized, $watermarkFile, $watermarkConfig);
   
    if (!$watermarkedContent) {
        logMessage("Ошибка наложения водяного знака");
        @unlink($tempInput);
        @unlink($tempResized);
        continue;
    }
   
    $newSize = round(strlen($watermarkedContent)/1024, 2);
    logMessage("Водяной знак наложен, итоговый размер: {$newSize} KB");
    
    $newFileName = 'watermarked_' . time() . '_' . $fileId . '.jpg';
    $newWatermarkedFiles[] = [
        'fileData' => [$newFileName, base64_encode($watermarkedContent)]
    ];
   
    $processedCount++;
    @unlink($tempInput);
    @unlink($tempResized);
}

if (!empty($newWatermarkedFiles)) {
    $currentFiles = $deal[BITRIX_FILE_FIELD] ?? [];
   
    foreach ($newWatermarkedFiles as $newFile) {
        $currentFiles[] = $newFile;
    }
    
    $updateResult = $api->updateDeal($dealId, [
        BITRIX_FILE_FIELD => $currentFiles
    ]);
   
    if (!isset($updateResult['error'])) {
        logMessage("Добавлено {$processedCount} файлов с водяным знаком (старые сохранены)");
    } else {
        logMessage("Ошибка обновления: " . json_encode($updateResult));
    }
} else {
    logMessage("Нет файлов для добавления");
}

logMessage("========== ИТОГО: обработано {$processedCount} файлов ==========");
@unlink($lockFile);
echo json_encode(['success' => true, 'processed' => $processedCount]);

function getWatermarkSettings() {
    $settingsFile = __DIR__ . '/settings.json';
    $default = [
        'watermark' => '',
        'size'      => 18,
        'opacity'   => 100,
        'position'  => 'center'
    ];
    
    if (!file_exists($settingsFile)) {
        return $default;
    }
    
    $settings = json_decode(file_get_contents($settingsFile), true);
    return is_array($settings) ? array_merge($default, $settings) : $default;
}

function getDefaultWatermark() {
    $files = glob(WATERMARKS_DIR . '*.{png,jpg,jpeg}', GLOB_BRACE);
    return !empty($files) ? $files[0] : null;
}

function resizeAndOptimize($inputPath, $outputPath) {
    $maxSize = 1600;
    $quality = 78;

    logMessage("=== НАЧАЛО РЕСАЙЗА ===");
    
    $imageInfo = getimagesize($inputPath);
    if (!$imageInfo) {
        logMessage("Не удалось прочитать изображение: {$inputPath}");
        return false;
    }

    logMessage("MIME: " . $imageInfo['mime']);

    $orientation = null;
    if (function_exists('exif_read_data')) {
        $exif = @exif_read_data($inputPath);
        if ($exif && isset($exif['Orientation'])) {
            $orientation = (int)$exif['Orientation'];
            logMessage("EXIF Orientation: {$orientation}");
        }
    }

    switch ($imageInfo['mime']) {
        case 'image/jpeg':
            $source = imagecreatefromjpeg($inputPath);
            break;
        case 'image/png':
            $source = imagecreatefrompng($inputPath);
            break;
        default:
            $source = imagecreatefromstring(file_get_contents($inputPath));
    }

    if (!$source) {
        logMessage("Не удалось загрузить изображение");
        return false;
    }

    $width = imagesx($source);
    $height = imagesy($source);
    logMessage("До поворота: {$width}x{$height}");
    
    if ($width > $height) {
        $newWidth = $maxSize;
        $newHeight = (int)($height * ($maxSize / $width));
    } else {
        $newHeight = $maxSize;
        $newWidth = (int)($width * ($maxSize / $height));
    }
    
    logMessage("Предварительный ресайз до: {$newWidth}x{$newHeight}");
    
    $resized = imagecreatetruecolor($newWidth, $newHeight);
    if (!$resized) {
        logMessage("Не удалось создать ресурс для ресайза");
        imagedestroy($source);
        return false;
    }
    
    imagecopyresampled($resized, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

    imagedestroy($source);

    $rotated = false;
    if ($orientation !== null) {
        $width = $newWidth;
        $height = $newHeight;
        
        switch ($orientation) {
            case 3:
                logMessage("Поворот на 180°");
                $resized = imagerotate($resized, 180, 0);
                $rotated = true;
                break;
            case 6:
                logMessage("Поворот на 90° по часовой стрелке");
                $resized = imagerotate($resized, -90, 0);
                $rotated = true;
                break;
            case 8:
                logMessage("Поворот на 90° против часовой стрелки");
                $resized = imagerotate($resized, 90, 0);
                $rotated = true;
                break;
        }
        
        if ($rotated) {
            $width = imagesx($resized);
            $height = imagesy($resized);
            logMessage("После поворота: {$width}x{$height}");
        }
    }

    $saveResult = imagejpeg($resized, $outputPath, $quality);
    
    if (!$saveResult) {
        logMessage("Ошибка сохранения JPEG");
        imagedestroy($resized);
        return false;
    }
    
    imagedestroy($resized);
    
    $fileSize = round(filesize($outputPath) / 1024, 2);
    logMessage("Ресайз выполнен: размер: {$fileSize} KB");
    logMessage("=== КОНЕЦ РЕСАЙЗА ===");
    
    return true;
}

function applyWatermarkToFile($inputPath, $watermarkPath, $config) {
    logMessage("=== НАЧАЛО НАЛОЖЕНИЯ ВОДЯНОГО ЗНАКА ===");
    
    $imageInfo = getimagesize($inputPath);
    if (!$imageInfo) {
        logMessage("Не удалось прочитать изображение для водяного знака");
        return false;
    }

    switch ($imageInfo['mime']) {
        case 'image/jpeg':
            $image = imagecreatefromjpeg($inputPath);
            break;
        case 'image/png':
            $image = imagecreatefrompng($inputPath);
            break;
        default:
            $image = imagecreatefromstring(file_get_contents($inputPath));
    }
   
    if (!$image) {
        logMessage("Не удалось загрузить изображение для водяного знака");
        return false;
    }

    $watermark = imagecreatefrompng($watermarkPath);
    if (!$watermark) {
        logMessage("Не удалось загрузить водяной знак");
        imagedestroy($image);
        return false;
    }

    imagealphablending($watermark, true);
    imagesavealpha($watermark, true);

    $imgWidth = imagesx($image);
    $imgHeight = imagesy($image);
    $wmWidth = imagesx($watermark);
    $wmHeight = imagesy($watermark);
    
    logMessage("Изображение: {$imgWidth}x{$imgHeight}, Водяной знак: {$wmWidth}x{$wmHeight}");

    $longSide = max($imgWidth, $imgHeight);
    $newWmWidth = intval($longSide * $config['size'] / 100);
    $newWmHeight = intval($wmHeight * ($newWmWidth / $wmWidth));
    
    logMessage("Размер водяного знака (от большей стороны {$longSide}): {$newWmWidth}x{$newWmHeight}");

    $resizedWm = imagecreatetruecolor($newWmWidth, $newWmHeight);
    imagealphablending($resizedWm, false);
    imagesavealpha($resizedWm, true);

    $transparent = imagecolorallocatealpha($resizedWm, 0, 0, 0, 127);
    imagefilledrectangle($resizedWm, 0, 0, $newWmWidth, $newWmHeight, $transparent);
    imagecopyresampled($resizedWm, $watermark, 0, 0, 0, 0, $newWmWidth, $newWmHeight, $wmWidth, $wmHeight);

    switch ($config['position']) {
        case 'top-left':    $x = 20; $y = 20; break;
        case 'top-right':   $x = $imgWidth - $newWmWidth - 20; $y = 20; break;
        case 'bottom-left': $x = 20; $y = $imgHeight - $newWmHeight - 20; break;
        case 'bottom-right':$x = $imgWidth - $newWmWidth - 20; $y = $imgHeight - $newWmHeight - 20; break;
        case 'center':
        default:            $x = ($imgWidth - $newWmWidth) / 2; $y = ($imgHeight - $newWmHeight) / 2; break;
    }

    $opacity = $config['opacity'];
    
    if ($opacity >= 100) {
        imagecopy($image, $resizedWm, $x, $y, 0, 0, $newWmWidth, $newWmHeight);
    } else {
        imagecopymerge($image, $resizedWm, $x, $y, 0, 0, $newWmWidth, $newWmHeight, 100 - $opacity);
    }
    
    ob_start();
    $success = imagejpeg($image, null, 90);
    $content = ob_get_clean();
    
    if (!$success || empty($content)) {
        logMessage("Ошибка при сохранении результата");
        imagedestroy($image);
        imagedestroy($watermark);
        imagedestroy($resizedWm);
        return false;
    }

    imagedestroy($image);
    imagedestroy($watermark);
    imagedestroy($resizedWm);
    
    logMessage("Водяной знак успешно наложен");
    logMessage("=== КОНЕЦ НАЛОЖЕНИЯ ===");
    
    return $content;
}

function logMessage($message) {
    $timestamp = date('Y-m-d H:i:s');
    file_put_contents(LOG_FILE, "[{$timestamp}] {$message}\n", FILE_APPEND);
}
?>