<?php

class BitrixAPI {

    private $tokenFile;

    private $clientId;

    private $clientSecret;

    private $domain;

    

    public function __construct() {

        $this->tokenFile = __DIR__ . '/tokens.json';

        $this->clientId = 'local.6a7bf01169ac87.35225478';

        $this->clientSecret = 'iv6IpXpPfh257G3AK84mZKjbmy7iNvRuaRstYBl1eI0H37TRQp';

        $this->domain = 'cp.zelgorod.ru';

    }

    

    public function getAccessToken() {


        if (!file_exists($this->tokenFile)) {

            $this->logMessage("Файл токенов не найден");

            return null;

        }

        

        $tokens = json_decode(file_get_contents($this->tokenFile), true) ?: [];

        $accessToken = $tokens['access_token'] ?? '';

        $refreshToken = $tokens['refresh_token'] ?? '';

        $expiresAt = $tokens['expires_at'] ?? 0;

        

        $domain = $tokens['client_endpoint'] ?? $tokens['domain'] ?? 'zelgorod.bitrix24.ru';

        if (strpos($domain, 'http') !== 0) {

            $this->domain = 'zelgorod.bitrix24.ru';

        } else {

            $this->domain = parse_url($domain, PHP_URL_HOST) ?: 'zelgorod.bitrix24.ru';

        }

        

        if ($expiresAt <= 0 && !empty($tokens['expires_in'])) {

            $expiresAt = time() + (int)$tokens['expires_in'];

        }

        

        $now = time();

        

        if ($expiresAt <= 0 || $now > $expiresAt - 90) {

            $this->logMessage("=== Выполняется обновление токена ===");

            

            $ch = curl_init('https://oauth.cp.zelgorod.ru/oauth/token/');

            curl_setopt($ch, CURLOPT_POST, true);

            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([

                'grant_type'    => 'refresh_token',

                'client_id'     => $this->clientId,

                'client_secret' => $this->clientSecret,

                'refresh_token' => $refreshToken,

            ]));

            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

            curl_setopt($ch, CURLOPT_TIMEOUT, 40);

            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

            

            $response = curl_exec($ch);

            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

            curl_close($ch);

            

            $this->logMessage("HTTP: {$httpCode}");

            

            $newTokens = json_decode($response, true);

            

            if (isset($newTokens['access_token'])) {

                $accessToken = $newTokens['access_token'];

                $refreshToken = $newTokens['refresh_token'] ?? $refreshToken;

                $expiresAt = $now + (int)($newTokens['expires_in'] ?? 3600);

                

                $saveData = $newTokens;

                $saveData['expires_at'] = $expiresAt;

                file_put_contents($this->tokenFile, json_encode($saveData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                

                $this->logMessage("Токен успешно обновлён");

            } else {

                $this->logMessage("Ошибка обновления токена");

                return null;

            }

        }

        

        return $accessToken;

    }

    


    public function getDealFile($dealId, $fileId) {
    $token = $this->getAccessToken();
    if (!$token) {
        return ['error' => 'No access token'];
    }

    $restUrl = "https://{$this->domain}/rest/crm.deal.get.json";

    $ch = curl_init($restUrl);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        'auth' => $token,
        'ID'   => $dealId,
    ]));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

    $response = curl_exec($ch);
    curl_close($ch);

    $data = json_decode($response, true);
    $files = $data['result'][BITRIX_FILE_FIELD] ?? [];

    $downloadUrl = null;
    foreach ($files as $file) {
        if (isset($file['id']) && (int)$file['id'] === $fileId) {
            $relUrl = $file['downloadUrl'] ?? $file['showUrl'] ?? '';
            $downloadUrl = (strpos($relUrl, 'http') !== 0) 
                ? 'https://' . $this->domain . $relUrl 
                : $relUrl;
            break;
        }
    }

    if (!$downloadUrl) {
        return ['error' => "Файл с id={$fileId} не найден"];
    }

    $ch = curl_init($downloadUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

    $content = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200 || empty($content)) {
        return ['error' => "Не удалось скачать файл (HTTP {$httpCode})"];
    }

    if (class_exists('Imagick')) {
        try {
            $imagick = new Imagick();
            $imagick->readImageBlob($content);
            $imagick->autoOrient();         
            $content = $imagick->getImageBlob();
            $imagick->clear();
            logMessage("Imagick: autoOrient применён успешно");
        } catch (Exception $e) {
            logMessage("Imagick autoOrient ошибка: " . $e->getMessage());
        }
    } else {
        logMessage("Imagick не доступен — ориентация не исправлена");
    }

    return ['success' => true, 'content' => $content];
}

    

    public function call($method, $params = []) {

        $token = $this->getAccessToken();

        if (!$token) {

            return ['error' => 'No access token'];

        }

        

        $url = "https://{$this->domain}/rest/{$method}.json";

        $params['auth'] = $token;

        

        $ch = curl_init($url);

        curl_setopt($ch, CURLOPT_POST, true);

        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        curl_setopt($ch, CURLOPT_TIMEOUT, 60);

        

        $response = curl_exec($ch);

        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        curl_close($ch);

        

        $this->logMessage("API call: {$method} -> HTTP {$httpCode}");

        

        return json_decode($response, true);

    }

    

    public function getDeal($dealId) {

        return $this->call('crm.deal.get', ['id' => $dealId]);

    }

    

    public function updateDeal($dealId, $fields) {

        return $this->call('crm.deal.update', ['id' => $dealId, 'fields' => $fields]);

    }

    

    private function logMessage($message) {

        $logFile = __DIR__ . '/logs/bitrix-api.log';

        $timestamp = date('Y-m-d H:i:s');

        file_put_contents($logFile, "[{$timestamp}] {$message}\n", FILE_APPEND);

    }

}
define('BITRIX_FILE_FIELD', 'UF_CRM_1751554338');

?>