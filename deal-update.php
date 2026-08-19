<?php
$webhookUrl   = "https://zelgorod.bitrix24.ru/rest/1/2lhj9gt5yrrzzafc/";
$secretKey    = "va32isyiad1cbc0md4gaa0m71m3oa5uk";
$linksFile    = __DIR__ . '/links.json';
$logFile      = __DIR__ . '/deal-update.log';
$lockFile     = __DIR__ . '/deal-update.lock';

function logMessage($message) {
    global $logFile;
    @file_put_contents($logFile, date('Y-m-d H:i:s') . " - " . $message . "\n", FILE_APPEND);
}


function acquireLock($lockFile, $timeout = 10) {
    $fp = fopen($lockFile, 'w');
    if (!$fp) return false;
    
    $start = time();
    while (!flock($fp, LOCK_EX | LOCK_NB)) {
        if (time() - $start > $timeout) {
            logMessage("LOCK TIMEOUT");
            return false;
        }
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

function loadLinks($file) {
    if (!file_exists($file)) return [];
    $content = @file_get_contents($file);
    if ($content === false) return [];
    $data = json_decode($content, true);
    return is_array($data) ? $data : [];
}

function saveLinks($file, $links) {
    return @file_put_contents($file, json_encode($links, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) !== false;
}

$lockFp = acquireLock($lockFile);
if (!$lockFp) {
    logMessage("Could not acquire lock, exiting");
    die("Lock failed");
}

$token = $_POST['auth']['application_token'] ?? '';
if ($token !== $secretKey) {
    releaseLock($lockFp);
    http_response_code(401);
    die('Unauthorized');
}

$dealId = (int)($_POST['data']['FIELDS']['ID'] ?? 0);
if (!$dealId) {
    releaseLock($lockFp);
    die('No deal ID');
}

logMessage("=== START deal {$dealId} ===");

function callBitrix($method, $params = []) {
    global $webhookUrl;
    $ch = curl_init($webhookUrl . $method);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($params),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    return json_decode($res, true);
}

function addComment($dealId, $text) {
    $res = callBitrix('crm.timeline.comment.add', [
        'fields' => ['ENTITY_ID' => $dealId, 'ENTITY_TYPE' => 'deal', 'COMMENT' => $text]
    ]);
    $id = $res['result'] ?? null;
    logMessage($id ? "Comment added {$dealId} ID={$id}" : "Comment FAIL {$dealId}");
    return $id;
}

function deleteComment($id) {
    if (!$id) return;
    callBitrix('crm.timeline.comment.delete', ['id' => $id]);
    logMessage("Deleted comment {$id}");
}

$links = loadLinks($linksFile);

$dealData = callBitrix('crm.deal.get', ['id' => $dealId]);
if (empty($dealData['result'])) {
    releaseLock($lockFp);
    die("Deal not found");
}

$currentDeal = $dealData['result'];
$newLinkedId = (int)($currentDeal['UF_CRM_1751525333'] ?? 0);

logMessage("Field = {$newLinkedId}");

$isTarget = false;
foreach ($links as $src => $data) {
    if (($data['linked_to'] ?? 0) == $dealId && isset($data['source_id']) && $data['source_id'] != $dealId) {
        $isTarget = true;
        logMessage("Deal {$dealId} is TARGET");
        break;
    }
}

if ($isTarget) {
    logMessage("Target deal - skipping");
    releaseLock($lockFp);
    die("Target skip");
}

if (!$newLinkedId) {
    logMessage("Field EMPTY, removing link if exists");
    
    if (isset($links[$dealId])) {
        $oldId = $links[$dealId]['linked_to'];
        deleteComment($links[$dealId]['comment_in_current'] ?? 0);
        deleteComment($links[$dealId]['comment_in_linked'] ?? 0);
        unset($links[$dealId]);
        if (isset($links[$oldId])) {
            unset($links[$oldId]);
        }
        saveLinks($linksFile, $links);
        logMessage("Link REMOVED: {$dealId} -> {$oldId}");
    }
    releaseLock($lockFp);
    die("OK");
}

if (isset($links[$dealId]) && $links[$dealId]['linked_to'] == $newLinkedId) {
    logMessage("Link already exists, skipping");
    releaseLock($lockFp);
    die("Already linked");
}

logMessage("=== CREATING LINK {$dealId} → {$newLinkedId} ===");

if (isset($links[$dealId])) {
    $old = $links[$dealId]['linked_to'];
    deleteComment($links[$dealId]['comment_in_current'] ?? 0);
    deleteComment($links[$dealId]['comment_in_linked'] ?? 0);
    unset($links[$dealId]);
    if (isset($links[$old])) {
        unset($links[$old]);
    }
}

$linkedDeal = callBitrix('crm.deal.get', ['id' => $newLinkedId])['result'] ?? null;
if (!$linkedDeal) {
    releaseLock($lockFp);
    die("Linked deal not found");
}

$responsibleName = 'Не назначен';
$assignedId = $linkedDeal['ASSIGNED_BY_ID'] ?? 0;
if ($assignedId) {
    $userData = callBitrix('user.get', ['id' => $assignedId]);
    if (!empty($userData['result'][0])) {
        $u = $userData['result'][0];
        $responsibleName = trim(($u['NAME'] ?? '') . ' ' . ($u['LAST_NAME'] ?? ''));
        if (empty($responsibleName)) $responsibleName = $u['EMAIL'] ?? 'Менеджер';
    }
}
logMessage("Responsible: {$responsibleName}");

$clientText = 'Клиент не указан';
$contactId = $currentDeal['CONTACT_ID'] ?? 0;
if ($contactId) {
    $contactData = callBitrix('crm.contact.get', ['id' => $contactId]);
    if (!empty($contactData['result'])) {
        $c = $contactData['result'];
        $name = trim(($c['NAME'] ?? '') . ' ' . ($c['LAST_NAME'] ?? ''));
        $phone = '';
        if (!empty($c['PHONE']) && is_array($c['PHONE'])) {
            foreach ($c['PHONE'] as $p) {
                if (!empty($p['VALUE'])) {
                    $phone = $p['VALUE'];
                    break;
                }
            }
        }
        $clientText = $name . ($phone ? ', ' . $phone : '');
        logMessage("Client: {$clientText}");
    }
}

if ($clientText === 'Клиент не указан') {
    $companyId = $currentDeal['COMPANY_ID'] ?? 0;
    if ($companyId) {
        $compData = callBitrix('crm.company.get', ['id' => $companyId]);
        if (!empty($compData['result']['TITLE'])) {
            $clientText = $compData['result']['TITLE'];
            logMessage("Company: {$clientText}");
        }
    }
}

$curLink = "<a href='https://zelgorod.bitrix24.ru/crm/deal/details/{$dealId}/'>" . 
           htmlspecialchars($currentDeal['TITLE'] ?? "Сделка {$dealId}") . "</a>";

$lnkLink = "<a href='https://zelgorod.bitrix24.ru/crm/deal/details/{$newLinkedId}/'>" . 
           htmlspecialchars($linkedDeal['TITLE'] ?? "Сделка {$newLinkedId}") . "</a>";

$commCurrent = $marker . "\n<b>Ссылка на связанную сделку:</b> {$lnkLink}, <b>Ответственный менеджер:</b> {$responsibleName}";
$commLinked  = $marker . "\n<b>Клиент:</b> {$clientText}, <b>Ссылка на связанную сделку:</b> {$curLink}";

$c1 = addComment($dealId, $commCurrent);
$c2 = addComment($newLinkedId, $commLinked);

if ($c1 && $c2) {
    $linksReload = loadLinks($linksFile);
    if (isset($linksReload[$dealId]) && $linksReload[$dealId]['linked_to'] == $newLinkedId) {
        logMessage("Link was created by another process, cleaning up duplicates");
        deleteComment($c1);
        deleteComment($c2);
    } else {
        $linksReload[$dealId] = [
            'linked_to' => $newLinkedId,
            'source_id' => $dealId,
            'created_at' => time(),
            'comment_in_current' => $c1,
            'comment_in_linked'  => $c2
        ];
        $linksReload[$newLinkedId] = [
            'linked_to' => $dealId,
            'source_id' => $dealId,
            'created_at' => time(),
            'comment_in_current' => $c2,
            'comment_in_linked'  => $c1
        ];
        saveLinks($linksFile, $linksReload);
        logMessage("=== LINK CREATED {$dealId} <-> {$newLinkedId} ===");
    }
}

releaseLock($lockFp);
echo "OK";
?>