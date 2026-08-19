<?php
header('Content-Type: text/html; charset=utf-8');
$data = array_merge($_GET, $_POST);

echo "<pre>";
echo "Полученные данные:\n";
var_dump($data);
echo "</pre>";
if (isset($data['code'])) {
    echo "<h2>Получен code = " . $data['code'] . "</h2>";
    exit;
}
if (isset($data['auth'])) {
    $auth = $data['auth'];

    $tokens = [
        'access_token' => $auth['access_token'] ?? '',
        'refresh_token' => $auth['refresh_token'] ?? '',
        'expires_in' => $auth['expires_in'] ?? '',
        'domain' => $auth['domain'] ?? '',
        'client_endpoint' => $auth['client_endpoint'] ?? '',
        'member_id' => $auth['member_id'] ?? '',
    ];

    file_put_contents(__DIR__ . '/tokens.json', json_encode($tokens, JSON_PRETTY_PRINT));
    echo "<p>Токены сохранены в tokens.json</p>";
    echo "<pre>" . print_r($tokens, true) . "</pre>";
    echo "<p>access_token = " . $tokens['access_token'] . "</p>";
    exit;
}

echo "Нет code или auth — это не установка и не авторизация.";
exit;
?>