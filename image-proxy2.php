<?php
ini_set('display_errors', 0);
error_reporting(0);

$tokenFile = __DIR__ . '/tokens.json';
$debug = isset($_GET['debug']);

$clientId     = 'local.696fb2e48a52a8.61213522';
$clientSecret = '6sCshjlV8smSOC8QyF2xeVg5ES0OG5eC4U9n6yi1fKlE4oVVRo';

if (file_exists($tokenFile)) {
    $tokens = json_decode(file_get_contents($tokenFile), true) ?: [];
    $accessToken  = $tokens['access_token'] ?? '';
    $refreshToken = $tokens['refresh_token'] ?? '';
    $expiresAt    = $tokens['expires_at'] ?? 0;
    $domain       = $tokens['client_endpoint'] ?? $tokens['domain'] ?? 'zelgorod.bitrix24.ru';
    if (strpos($domain, 'http') !== 0) {
        $domain = 'zelgorod.bitrix24.ru';
    } else {
        $domain = parse_url($domain, PHP_URL_HOST) ?: 'zelgorod.bitrix24.ru';
    }

    if ($expiresAt <= 0 && !empty($tokens['expires_in'])) {
        $expiresAt = time() + (int)$tokens['expires_in'];
    }
} else {
    $accessToken = '';
    $refreshToken = '';
    $expiresAt = 0;
    $domain = 'zelgorod.bitrix24.ru';
}

$now = time();
if ($expiresAt <= 0 || $now > $expiresAt - 90) {
    if ($debug) echo "=== Выполняется обновление токена ===\n";

    $ch = curl_init('https://oauth.bitrix24.tech/oauth/token/');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        'grant_type'    => 'refresh_token',
        'client_id'     => $clientId,
        'client_secret' => $clientSecret,
        'refresh_token' => $refreshToken,
    ]));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 40);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($debug) {
        echo "HTTP: $httpCode\n";
        echo htmlspecialchars(substr($response, 0, 1500)) . "\n\n";
    }

    $newTokens = json_decode($response, true);

    if (isset($newTokens['access_token'])) {
        $accessToken  = $newTokens['access_token'];
        $refreshToken = $newTokens['refresh_token'] ?? $refreshToken;
        $expiresAt    = $now + (int)($newTokens['expires_in'] ?? 3600);

        $saveData = $newTokens;
        $saveData['expires_at'] = $expiresAt;
        file_put_contents($tokenFile, json_encode($saveData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        if ($debug) echo "✅ Токен успешно обновлён\n";
    } elseif ($debug) {
        echo "❌ Ошибка обновления токена\n";
    }
}

if ($debug) {
    echo "=== DEBUG ===\n";
    echo "Domain: $domain\n";
    echo "Token ends with: " . substr($accessToken, -20) . "\n";
    echo "Expires in: " . ($expiresAt - $now) . " сек\n\n";
}

$dealId = (int)($_GET['deal_id'] ?? 0);
$fileId = (int)($_GET['file_id'] ?? 0);

if (!$dealId || !$fileId) {
    http_response_code(400);
    exit('Need deal_id and file_id');
}

$dir = __DIR__ . '/image/';
if (!is_dir($dir)) mkdir($dir, 0755, true);

$cacheFile = $dir . $fileId;

if (file_exists($cacheFile)) {
    header('Content-Type: ' . mime_content_type($cacheFile));
    readfile($cacheFile);
    exit;
}

$restUrl = "https://{$domain}/rest/crm.deal.get.json";

$ch = curl_init($restUrl);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
    'auth' => $accessToken,
    'ID'   => $dealId,
]));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 30);

$response = curl_exec($ch);
curl_close($ch);

$data = json_decode($response, true);
$files = $data['result']['UF_CRM_1751554338'] ?? [];

$downloadUrl = null;
foreach ($files as $file) {
    if (isset($file['id']) && (int)$file['id'] === $fileId) {
        $relUrl = $file['downloadUrl'] ?? $file['showUrl'] ?? '';
        $downloadUrl = (strpos($relUrl, 'http') !== 0) 
            ? 'https://' . $domain . $relUrl 
            : $relUrl;
        break;
    }
}

if (!$downloadUrl) {
    header('Content-Type: text/plain; charset=utf-8');
    echo "Файл с id=$fileId не найден в поле UF_CRM_1751554338 сделки $dealId";
    if ($debug) echo "\n\nПолный ответ crm.deal.get:\n" . htmlspecialchars($response);
    exit;
}

if ($debug) {
    echo "=== Скачиваем: " . htmlspecialchars($downloadUrl) . " ===\n";
}

$ch = curl_init($downloadUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 60);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

$content = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: 'image/jpeg';
curl_close($ch);

if ($httpCode !== 200 || empty($content)) {
    http_response_code(502);
    echo "Не удалось скачать файл (HTTP $httpCode)";
    exit;
}

file_put_contents($cacheFile, $content);

header('Content-Type: ' . $contentType);
echo $content;
exit;
?>