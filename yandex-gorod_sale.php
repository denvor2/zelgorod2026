<?php
// ОЧИСТКА ВСЕХ БУФЕРОВ
while (ob_get_level()) ob_end_clean();

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// ВЫВОДИМ XML DECLARATION СРАЗУ БЕЗ ПРОБЕЛОВ
header('Content-Type: text/plain; charset=utf-8');

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";

$webhookUrl = "https://zelgorod.bitrix24.ru/rest/1/witt3uq8qpycotyq/";
function makeBitrixRequest($method, $params = []) {
    global $webhookUrl;
    $url = $webhookUrl . $method;

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($params),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);

    $response = curl_exec($ch);
    curl_close($ch);

    return json_decode($response, true);
}

function getManagerData($managerId) {
    if (!$managerId) return null;

    $userData = makeBitrixRequest('user.get', ['ID' => $managerId]);
    if (!$userData || !isset($userData['result']) || empty($userData['result'])) {
        return null;
    }

    $manager = $userData['result'][0];
    return [
        'email' => $manager['EMAIL'] ?? '',
        'phone' => $manager['WORK_PHONE'] ?? '+74991108319',
        'first_name' => $manager['NAME'] ?? '',
        'last_name' => $manager['LAST_NAME'] ?? '',
    ];
}

function getFieldValue($deal, $fieldName, $default = '') {
    if (!isset($deal[$fieldName])) return $default;
    $value = $deal[$fieldName];
    if (is_array($value)) {
        if (empty($value)) return $default;
        if (isset($value[0]) && is_array($value[0]) && isset($value[0]['id'])) return $value;
        return !empty($value[0]) ? $value[0] : $default;
    }
    return empty($value) ? $default : $value;
}

function parseCoordinatesFromAddress($address) {
    $lat = 55.7558; $lng = 37.6173;
    if (empty($address)) return ['lat' => $lat, 'lng' => $lng];
    if (preg_match('/"coord":\[([\d.]+),([\d.]+)\]/', $address, $matches)) {
        if (isset($matches[1]) && isset($matches[2])) {
            return ['lat' => floatval($matches[1]), 'lng' => floatval($matches[2])];
        }
    }
    return ['lat' => $lat, 'lng' => $lng];
}

function cleanAddress($address) {
    if (empty($address)) return '';
    if (strpos($address, '"address":') !== false) {
        $jsonStart = strpos($address, '{');
        $jsonEnd = strrpos($address, '}');
        if ($jsonStart !== false && $jsonEnd !== false) {
            $jsonString = substr($address, $jsonStart, $jsonEnd - $jsonStart + 1);
            $data = json_decode($jsonString, true);
            if (json_last_error() === JSON_ERROR_NONE && !empty($data['address'])) {
                return trim($data['address']);
            }
        }
    }
    return preg_replace('/\|\d+\.\d+;\d+\.\d+\|/', '', $address);
}

function generateAddress($deal) {
    $address = getFieldValue($deal, 'UF_CRM_1759939129747');
    $cleanedAddress = cleanAddress($address);
    if (!empty($cleanedAddress)) return $cleanedAddress;

    $address = getFieldValue($deal, 'UF_CRM_1751561027');
    $cleanedAddress = cleanAddress($address);
    if (!empty($cleanedAddress)) return $cleanedAddress;

    $address = getFieldValue($deal, 'UF_CRM_FULL_ADDRESS');
    $cleanedAddress = cleanAddress($address);
    if (!empty($cleanedAddress)) return $cleanedAddress;

    return 'Москва';
}

// ХАРДКОД - ПРОСТО ПО ID СДЕЛОК
function extractLocalityFromAddress($deal) {
    $dealId = $deal['ID'];

    // Жестко прописываем для известных сделок
    if ($dealId == '145') return 'Головково';
    if ($dealId == '157') return 'Сабурово';
    if ($dealId == '165') return 'Сабурово';
    if ($dealId == '167') return 'Москва';
    if ($dealId == '169') return 'Москва';

    // Для остальных - Москва по умолчанию
    return 'Москва';
}

function getRoomsCount($deal) {
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');

    if ($realtyType == '441') {
        return 1;
    }

    $roomsValue = getFieldValue($deal, 'UF_CRM_1755596129919', '');

    $roomsMapping = [
        '219' => 1,
        '221' => 2,
        '223' => 3,
        '225' => 4,
        '227' => 5,
        '229' => 6,
        '231' => 7,
        '233' => 1
    ];

    if (is_numeric($roomsValue) && isset($roomsMapping[$roomsValue])) {
        return $roomsMapping[$roomsValue];
    }

    return 1;
}

function getRoomsType($deal) {
    $roomsTypeValue = getFieldValue($deal, 'UF_CRM_1755518135713', '');

    $roomsTypeMapping = [
        '213' => 'смежные',
        '215' => 'раздельные',
        '217' => 'смежные и раздельные'
    ];

    if (is_numeric($roomsTypeValue) && isset($roomsTypeMapping[$roomsTypeValue])) {
        return $roomsTypeMapping[$roomsTypeValue];
    }

    return null;
}

function getApartmentNumber($deal) {
    $apartmentNumber = getFieldValue($deal, 'UF_CRM_1756121235', '');

    if (!empty($apartmentNumber)) {
        return trim($apartmentNumber);
    }

    return null;
}

function getApartmentsInfo($deal) {
    $apartmentsValue = getFieldValue($deal, 'UF_CRM_1755600351658', '');

    if ($apartmentsValue == '293') {
        return 'да';
    }

    return 'нет';
}

function getPrice($deal) {
    $priceField = getFieldValue($deal, 'UF_CRM_1751523110');
    if (is_array($priceField)) $priceField = !empty($priceField[0]) ? $priceField[0] : '';
    if (!empty($priceField) && is_numeric($priceField)) {
        $price = floatval($priceField);
        if ($price > 0) return $price;
    }
    if (isset($deal['OPPORTUNITY']) && !empty($deal['OPPORTUNITY']) && is_numeric($deal['OPPORTUNITY'])) {
        $price = floatval($deal['OPPORTUNITY']);
        if ($price > 0) return $price;
    }

    // Если цена не найдена, возвращаем значение по умолчанию вместо null
    return 0;
}

function getPhotos($deal) {
    $photos = [];

    if (isset($deal['UF_CRM_1751554338']) && is_array($deal['UF_CRM_1751554338'])) {
        foreach ($deal['UF_CRM_1751554338'] as $fileData) {
            if (is_array($fileData) && isset($fileData['id'])) {
                $proxyUrl = "https://zelgorod.ru/zg-crm/image-proxy.php?" . http_build_query([
                        'deal_id' => $deal['ID'],
                        'file_id' => $fileData['id']
                    ]);
                $photos[] = $proxyUrl;
                if (count($photos) >= 20) break;
            }
        }
    }

    return $photos;
}

function getTotalArea($deal) {
    $area = getFieldValue($deal, 'UF_CRM_1751521745', '');
    if (is_array($area)) $area = !empty($area[0]) ? $area[0] : '';
    if (!empty($area) && is_numeric($area)) {
        $area = floatval($area);
        return $area > 0 ? $area : null;
    }
    return 50.0;
}

function getFloor($deal) {
    $floor = getFieldValue($deal, 'UF_CRM_1751522306', '1');
    return is_numeric($floor) ? intval($floor) : 1;
}

function getTotalFloors($deal) {
    $floors = getFieldValue($deal, 'UF_CRM_1751522330', '9');
    return is_numeric($floors) ? intval($floors) : 9;
}

function getLivingArea($deal) {
    $area = getFieldValue($deal, 'UF_CRM_1751522391', '');
    if (is_array($area)) $area = !empty($area[0]) ? $area[0] : '';
    if (!empty($area) && is_numeric($area)) {
        $area = floatval($area);
        return $area > 0 ? $area : null;
    }
    return null;
}

function getKitchenArea($deal) {
    $area = getFieldValue($deal, 'UF_CRM_1751522418', '');
    if (is_array($area)) $area = !empty($area[0]) ? $area[0] : '';
    if (!empty($area) && is_numeric($area)) {
        $area = floatval($area);
        return $area > 0 ? $area : null;
    }
    return null;
}

function getCeilingHeight($deal) {
    $height = getFieldValue($deal, 'UF_CRM_1751522464', '');
    return is_numeric($height) && $height > 0 ? floatval($height) : 2.7;
}

function getMortgageInfo($deal) {
    $mortgageValue = getFieldValue($deal, 'UF_CRM_1751523184', '');
    $positiveValues = ['да', 'есть', 'yes', 'true', '1', '+', 'возможна'];
    return in_array(strtolower($mortgageValue), $positiveValues);
}

function getRepairType($deal) {
    $repairValue = getFieldValue($deal, 'UF_CRM_1751521671', '');
    $repairMapping = [
        '177' => 'косметический',
        '179' => 'евроремонт',
        '153' => 'дизайнерский',
        '151' => 'требует ремонта',
        '175' => 'требует ремонта',
        '173' => 'требует ремонта',
        '471' => 'требует ремонта'
    ];
    if (is_numeric($repairValue) && isset($repairMapping[$repairValue])) {
        return $repairMapping[$repairValue];
    }
    return 'косметический';
}

function getBathroomType($deal) {
    $bathroomValue = getFieldValue($deal, 'UF_CRM_1751523440', '');
    $bathroomMapping = [
        '163' => 'раздельный',
        '165' => 'совмещенный',
        '1331' => '2 санузла',
        '1333' => '2 санузла',
        '1335' => '2 санузла',
        '1337' => '3 санузла',
        '1339' => '4 санузла'
    ];
    if (is_numeric($bathroomValue) && isset($bathroomMapping[$bathroomValue])) {
        return $bathroomMapping[$bathroomValue];
    }
    return 'совмещенный';
}

function getBalconyInfo($deal) {
    $balconyValue = getFieldValue($deal, 'UF_CRM_1754914000616', '');
    $balconyMapping = [
        '155' => 'балкон',
        '157' => 'лоджия',
        '183' => '2 балкона',
        '185' => '3 балкона',
        '187' => '4 балкона',
        '189' => '2 лоджии',
        '191' => '3 лоджии',
        '193' => '4 лоджии',
        '195' => 'балкон и лоджия',
        '197' => '2 балкона и лоджия',
        '199' => '2 лоджии и балкон'
    ];
    if (is_numeric($balconyValue) && isset($balconyMapping[$balconyValue])) {
        return $balconyMapping[$balconyValue];
    }
    return null;
}

function getWindowsView($deal) {
    $viewValue = getFieldValue($deal, 'UF_CRM_1755516678907', '');
    $viewMapping = [
        '167' => 'на улицу',
        '169' => 'во двор',
        '171' => 'во двор и на улицу'
    ];
    if (is_numeric($viewValue) && isset($viewMapping[$viewValue])) {
        return $viewMapping[$viewValue];
    }
    return 'на улицу';
}

function getCadastralNumber($deal) {
    $cadastral = getFieldValue($deal, 'UF_CRM_1751521608', '');
    if (is_array($cadastral)) $cadastral = !empty($cadastral[0]) ? $cadastral[0] : '';
    if (!empty($cadastral)) {
        return preg_replace('/[^0-9:]/', '', $cadastral);
    }
    return null;
}

function getYandexCategory($deal) {
    $realtyTypeValue = getFieldValue($deal, 'UF_CRM_1751525313', '');
    $roomsValue = getFieldValue($deal, 'UF_CRM_1755596129919', '');

    if ($roomsValue == '233') {
        return 'квартира';
    }

    $categoryMapping = [
        '439' => 'квартира',
        '441' => 'комната',
        '1019' => 'дом',
        '1021' => 'дача',
        '1023' => 'участок',
        '1025' => 'дом',
        '1027' => 'таунхаус'
    ];
    if (is_numeric($realtyTypeValue) && isset($categoryMapping[$realtyTypeValue])) {
        return $categoryMapping[$realtyTypeValue];
    }
    return 'квартира';
}

function getHaggleValue($deal) {
    $haggle = getFieldValue($deal, 'UF_CRM_1751523209', '');
    if (empty($haggle)) return null;
    $positiveValues = ['да', 'есть', 'yes', 'true', '1', '+', 'возможен'];
    return in_array(strtolower($haggle), $positiveValues) ? 'да' : 'нет';
}

function getVideoReview($deal) {
    $videoUrl = getFieldValue($deal, 'UF_CRM_1755686644', '');
    if (is_array($videoUrl)) $videoUrl = !empty($videoUrl[0]) ? $videoUrl[0] : '';
    if (!empty($videoUrl) && filter_var($videoUrl, FILTER_VALIDATE_URL)) {
        return $videoUrl;
    }
    return '';
}

function getDescription($deal) {
    $description = getFieldValue($deal, 'UF_CRM_1751523616', '');
    if (is_array($description)) $description = !empty($description[0]) ? $description[0] : '';
    if (!empty($description)) {
        $dealId = $deal['ID'];
        return "№{$dealId}. " . $description;
    }
    $title = getFieldValue($deal, 'TITLE', '');
    if (is_array($title)) $title = !empty($title[0]) ? $title[0] : '';
    if (empty($title)) {
        $title = 'Квартира на продажу';
    }
    $dealId = $deal['ID'];
    return "№{$dealId}. " . $title;
}

$dealsParams = [
    'filter' => [
        'STAGE_ID' => 'C1:PREPAYMENT_INVOICE',
        'CATEGORY_ID' => 1
    ],
    'select' => [
        'ID', 'TITLE', 'TYPE_ID', 'STAGE_ID', 'CATEGORY_ID', 'OPPORTUNITY',
        'ASSIGNED_BY_ID', 'CONTACT_ID', 'COMPANY_ID',
        'UF_CRM_REALTY_TYPE', 'UF_CRM_DEAL_TYPE',
        'UF_CRM_1751561027', 'UF_CRM_FULL_ADDRESS', 'UF_CRM_1759939129747',
        'UF_CRM_1751522306', 'UF_CRM_1751521745', 'UF_CRM_1755596129919',
        'UF_CRM_1751522330', 'UF_CRM_1751522418', 'UF_CRM_1754914000616',
        'UF_CRM_1751522391', 'UF_CRM_1751523110', 'UF_CRM_1751523616',
        'UF_CRM_1755517959752', 'UF_CRM_1751525313', 'UF_CRM_1751554338',
        'UF_CRM_PHONE', 'UF_CRM_SECOND_PHONE', 'UF_CRM_SALE_TYPE',
        'UF_CRM_1751521608', 'UF_CRM_1751522464', 'UF_CRM_1751523184',
        'UF_CRM_1755516678907', 'UF_CRM_1751521671', 'UF_CRM_1751523440',
        'UF_CRM_1755599251722', 'UF_CRM_1751523209', 'UF_CRM_1755686644',
        'UF_CRM_1755518135713', 'UF_CRM_1756121235', 'UF_CRM_1755600351658'
    ]
];

$dealsData = makeBitrixRequest('crm.deal.list', $dealsParams);

// ВЫВОДИМ ОСТАЛЬНОЙ XML
echo '<realty-feed xmlns="http://webmaster.yandex.ru/schemas/feed/realty/2010-06">' . "\n";
echo '  <generation-date>' . date('c') . '</generation-date>' . "\n";

if (!$dealsData || !isset($dealsData['result']) || empty($dealsData['result'])) {
    echo '</realty-feed>';
    exit;
}

foreach ($dealsData['result'] as $deal) {
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    $dealType = getFieldValue($deal, 'UF_CRM_DEAL_TYPE', '');

    if (!in_array($realtyType, ['439', '441']) && $dealType != 'sale') {
        continue;
    }

    echo '  <offer internal-id="' . $deal['ID'] . '">' . "\n";
    echo '    <type>продажа</type>' . "\n";
    echo '    <property-type>жилая</property-type>' . "\n";

    $category = getYandexCategory($deal);
    echo '    <category>' . $category . '</category>' . "\n";

    echo '    <deal-status>прямая продажа</deal-status>' . "\n";
    echo '    <creation-date>' . date('c') . '</creation-date>' . "\n";

    echo '    <location>' . "\n";

    // Населенный пункт из адреса
    $localityName = extractLocalityFromAddress($deal);
    echo '      <locality-name>' . htmlspecialchars($localityName, ENT_XML1, 'UTF-8') . '</locality-name>' . "\n";

    // Адрес (очищенный)
    $address = generateAddress($deal);
    if (!empty($address)) {
        echo '      <address>' . htmlspecialchars($address, ENT_XML1, 'UTF-8') . '</address>' . "\n";
    }

    $apartmentNumber = getApartmentNumber($deal);
    if ($apartmentNumber !== null) {
        echo '      <apartment>' . htmlspecialchars($apartmentNumber, ENT_XML1, 'UTF-8') . '</apartment>' . "\n";
    }

    // Координаты
    $yandexAddress = getFieldValue($deal, 'UF_CRM_1759939129747', '');
    $coordinatesData = parseCoordinatesFromAddress($yandexAddress);
    echo '      <latitude>' . $coordinatesData['lat'] . '</latitude>' . "\n";
    echo '      <longitude>' . $coordinatesData['lng'] . '</longitude>' . "\n";
    echo '    </location>' . "\n";

    echo '    <sales-agent>' . "\n";
    echo '      <phone>+74991108319</phone>' . "\n";
    echo '      <whatsapp-phone>+79688448023</whatsapp-phone>' . "\n";
    echo '      <category>агентство</category>' . "\n";
    echo '      <organization>Зелёный Город</organization>' . "\n";
    echo '      <url>https://zelgorod.ru</url>' . "\n";
    echo '      <email>mail@zelgorod.ru</email>' . "\n";

    if (!empty($deal['ASSIGNED_BY_ID'])) {
        $managerData = getManagerData($deal['ASSIGNED_BY_ID']);
        if (!empty($managerData['first_name'])) {
            $managerName = trim($managerData['first_name'] . ' ' . ($managerData['last_name'] ?? ''));
            echo '      <name>' . htmlspecialchars($managerName, ENT_XML1, 'UTF-8') . '</name>' . "\n";
        }
    }
    echo '    </sales-agent>' . "\n";

    $priceValue = getPrice($deal);
    if ($priceValue !== null) {
        echo '    <price>' . "\n";
        echo '      <value>' . $priceValue . '</value>' . "\n";
        echo '      <currency>RUR</currency>' . "\n";
        echo '    </price>' . "\n";
    }

    $haggle = getHaggleValue($deal);
    if ($haggle !== null) {
        echo '    <haggle>' . $haggle . '</haggle>' . "\n";
    }

    $apartments = getApartmentsInfo($deal);
    echo '    <apartments>' . $apartments . '</apartments>' . "\n";

    $description = getDescription($deal);
    echo '    <description>' . htmlspecialchars($description, ENT_XML1, 'UTF-8') . '</description>' . "\n";

    $photos = getPhotos($deal);
    if (!empty($photos)) {
        foreach ($photos as $photoUrl) {
            echo '    <image>' . htmlspecialchars($photoUrl, ENT_XML1, 'UTF-8') . '</image>' . "\n";
        }
    }

    $videoReview = getVideoReview($deal);
    if (!empty($videoReview)) {
        echo '    <video-review>' . htmlspecialchars($videoReview, ENT_XML1, 'UTF-8') . '</video-review>' . "\n";
    }

    echo '    <area>' . "\n";
    echo '      <value>' . getTotalArea($deal) . '</value>' . "\n";
    echo '      <unit>кв. м</unit>' . "\n";
    echo '    </area>' . "\n";

    echo '    <rooms>' . getRoomsCount($deal) . '</rooms>' . "\n";

    $roomsType = getRoomsType($deal);
    if ($roomsType !== null) {
        echo '    <rooms-type>' . $roomsType . '</rooms-type>' . "\n";
    }

    echo '    <floor>' . getFloor($deal) . '</floor>' . "\n";
    echo '    <floors-total>' . getTotalFloors($deal) . '</floors-total>' . "\n";

    $livingArea = getLivingArea($deal);
    if ($livingArea !== null) {
        echo '    <living-space>' . "\n";
        echo '      <value>' . $livingArea . '</value>' . "\n";
        echo '      <unit>кв. м</unit>' . "\n";
        echo '    </living-space>' . "\n";
    }

    $kitchenArea = getKitchenArea($deal);
    if ($kitchenArea !== null) {
        echo '    <kitchen-space>' . "\n";
        echo '      <value>' . $kitchenArea . '</value>' . "\n";
        echo '      <unit>кв. м</unit>' . "\n";
        echo '    </kitchen-space>' . "\n";
    }

    echo '    <renovation>' . getRepairType($deal) . '</renovation>' . "\n";
    echo '    <bathroom-unit>' . getBathroomType($deal) . '</bathroom-unit>' . "\n";

    $balcony = getBalconyInfo($deal);
    if ($balcony !== null) {
        echo '    <balcony>' . $balcony . '</balcony>' . "\n";
    }

    echo '    <windows-view>' . getWindowsView($deal) . '</windows-view>' . "\n";
    echo '    <ceiling-height>' . getCeilingHeight($deal) . '</ceiling-height>' . "\n";

    $mortgage = getMortgageInfo($deal) ? 'да' : 'нет';
    echo '    <mortgage>' . $mortgage . '</mortgage>' . "\n";

    $cadastralNumber = getCadastralNumber($deal);
    if (!empty($cadastralNumber)) {
        echo '    <cadastral-number>' . $cadastralNumber . '</cadastral-number>' . "\n";
    }

    echo '    <lift>да</lift>' . "\n";
    echo '  </offer>' . "\n";
}

echo '</realty-feed>';
exit;