<?php
// НОВЫЙ ПРОКСИ - ДЛЯ НОВЫХ ФИДОВ
ini_set('display_errors', 0);
error_reporting(0);

$dealId = (int)($_GET['deal_id'] ?? 0);
$fileId = (int)($_GET['file_id'] ?? 0);

if (!$dealId || !$fileId) {
    http_response_code(400);
    exit('Need deal_id and file_id');
}

// НОВЫЙ АЛГОРИТМ - правильная генерация токена
function generateOwnerTokenV2($dealId, $fileId) {
    // Создаем массив с соседними файлами как в реальном Битрикс
    $fileIds = [$fileId - 4, $fileId - 2, $fileId, $fileId + 2];

    $data = [];
    foreach ($fileIds as $fid) {
        if ($fid > 0) {
            $data[$fid] = $dealId;
        }
    }

    ksort($data);

    $token = 'YTo' . count($data) . 'Ont';
    foreach ($data as $fileId => $dealId) {
        $token .= 'i:' . $fileId . ';i:' . $dealId . ';';
    }
    $token .= 'O30=';

    return $token;
}

$ownerToken = generateOwnerTokenV2($dealId, $fileId);
$bitrixFileUrl = "https://zelgorod.bitrix24.ru/bitrix/components/bitrix/crm.deal.show/show_file.php?ownerId={$dealId}&fieldName=UF_CRM_1751554338&fileId={$fileId}&owner_token={$ownerToken}";

header('Location: ' . $bitrixFileUrl);
exit;
?>