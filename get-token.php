<?php
$clientId = 'local.696f6b16aa2eb0.50395693';
$clientSecret = 'DZ3oBiLFqSQgN7B1PMlcP9i43q6fzcjJE2V4vRDKIBiRj97LaT';

// Вставь сюда code из твоего URL
$code = '4d6f6f69007ffc4c00793b2600000001201c072d4ca69d3f0aec3a669341403f02508b';

$redirectUri = 'https://zelgorod.ru/zg-crm/install-app.php';  // или тот, что ты указала в приложении

$ch = curl_init('https://oauth.bitrix24.ru/oauth/token/');
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
    'grant_type'    => 'authorization_code',
    'client_id'     => $clientId,
    'client_secret' => $clientSecret,
    'code'          => $code,
    'redirect_uri'  => $redirectUri,
]));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$response = curl_exec($ch);
curl_close($ch);

$tokens = json_decode($response, true);

echo "<pre>";
echo "Ответ от Bitrix:\n";
var_dump($tokens);
echo "</pre>";

if (isset($tokens['access_token'])) {
    echo "\nСохрани эти данные:\n";
    echo "access_token: " . $tokens['access_token'] . "\n";
    echo "refresh_token: " . $tokens['refresh_token'] . "\n";
    echo "expires_in: " . $tokens['expires_in'] . " секунд\n";
    echo "scope: " . $tokens['scope'] . "\n";
} else {
    echo "Ошибка: " . print_r($tokens, true);
}
?>