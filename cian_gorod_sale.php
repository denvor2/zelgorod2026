<?php
// ОЧИСТКА ВСЕХ БУФЕРОВ
while (ob_get_level()) ob_end_clean();

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

header('Content-Type: application/xml; charset=utf-8');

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

function getFieldArray($deal, $fieldName) {
    if (!isset($deal[$fieldName])) return [];
    $value = $deal[$fieldName];
    return is_array($value) ? $value : (!empty($value) ? [$value] : []);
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

    return $address;
}

function parseCoordinatesFromAddress($address) {
    if (empty($address)) return ['lat' => 55.7558, 'lng' => 37.6173];

    if (preg_match('/"coord":\[([\d.]+),([\d.]+)\]/', $address, $matches)) {
        if (isset($matches[1]) && isset($matches[2])) {
            return ['lat' => floatval($matches[1]), 'lng' => floatval($matches[2])];
        }
    }

    return ['lat' => 55.7558, 'lng' => 37.6173];
}

function generateAddress($deal) {
    $address = getFieldValue($deal, 'UF_CRM_1759939129747');
    $cleanedAddress = cleanAddress($address);
    if (!empty($cleanedAddress)) return $cleanedAddress;

    $settlementName = getFieldValue($deal, 'UF_CRM_1755690810');
    if (!empty($settlementName)) return "Московская область, " . $settlementName;

    return '';
}

function formatPhoneForDisplay($phone) {
    if (empty($phone)) return '';

    $cleanedPhone = preg_replace('/[^0-9]/', '', $phone);

    if (strlen($cleanedPhone) == 11 && ($cleanedPhone[0] == '7' || $cleanedPhone[0] == '8')) {
        $cleanedPhone = substr($cleanedPhone, 1);
    }

    if (strlen($cleanedPhone) == 10) {
        $areaCode = substr($cleanedPhone, 0, 3);
        $firstPart = substr($cleanedPhone, 3, 3);
        $secondPart = substr($cleanedPhone, 6, 2);
        $thirdPart = substr($cleanedPhone, 8, 2);

        return " ($areaCode) $firstPart-$secondPart-$thirdPart";
    }

    return $phone;
}

// ФУНКЦИЯ ДЛЯ АГЕНТА С ПРЯМОЙ ССЫЛКОЙ НА ФОТО
function getAgentInfo($deal) {
    $managerId = getFieldValue($deal, 'ASSIGNED_BY_ID');
    if (!$managerId) return null;

    $userData = makeBitrixRequest('user.get', [
        'ID' => $managerId,
        'SELECT' => ['ID', 'NAME', 'LAST_NAME', 'PERSONAL_MOBILE', 'WORK_PHONE', 'PERSONAL_PHONE', 'UF_PHONE_INNER', 'PERSONAL_PHOTO']
    ]);

    if (!$userData || !isset($userData['result'][0])) return null;

    $manager = $userData['result'][0];

    $mainPhone = '';
    $phoneFields = ['PERSONAL_MOBILE', 'WORK_PHONE', 'PERSONAL_PHONE', 'UF_PHONE_INNER'];

    foreach ($phoneFields as $field) {
        if (!empty($manager[$field])) {
            $phone = $manager[$field];
            $formattedPhone = formatPhoneForDisplay($phone);
            if ($formattedPhone) {
                $mainPhone = $formattedPhone;
                break;
            }
        }
    }

    // ФОТО АГЕНТА - ПРЯМАЯ ССЫЛКА ЧЕРЕЗ ДИРЕКТ CDN
    $photoUrl = '';
    if (!empty($manager['PERSONAL_PHOTO'])) {
        if (is_numeric($manager['PERSONAL_PHOTO'])) {
            $fileData = makeBitrixRequest('disk.file.get', ['ID' => $manager['PERSONAL_PHOTO']]);
            if ($fileData && isset($fileData['result']['DOWNLOAD_URL'])) {
                $photoUrl = $fileData['result']['DOWNLOAD_URL'];
            }
        } else {
            $photoUrl = $manager['PERSONAL_PHOTO'];
        }
    }

    return [
        'phone' => $mainPhone ?: '+7 (499) 110-83-19',
        'first_name' => $manager['NAME'] ?? 'Менеджер',
        'last_name' => $manager['LAST_NAME'] ?? '',
        'photo' => $photoUrl
    ];
}

function getCianResidentialCategory($deal) {
    $realtyTypeValue = getFieldValue($deal, 'UF_CRM_1751525313', '');

    $categoryMapping = [
        '439' => 'flatRent',  // Квартира
        '441' => 'roomRent',  // Комната
    ];

    if (is_numeric($realtyTypeValue) && isset($categoryMapping[$realtyTypeValue])) {
        return $categoryMapping[$realtyTypeValue];
    }

    return 'flatRent';
}

function getUniversalCadastralNumber($deal) {
    $cadastral = getFieldValue($deal, 'UF_CRM_1751521608', '');
    
    if (is_array($cadastral)) {
        $cadastral = !empty($cadastral[0]) ? $cadastral[0] : '';
    }
    
    if (!empty($cadastral)) {
        return preg_replace('/[^0-9:]/', '', $cadastral);
    }
    
    return null;
}

// ФУНКЦИИ ДЛЯ САНУЗЛОВ (ЖИЛАЯ АРЕНДА)
function getSeparateWcsCount($deal) {
    $bathroomId = getFieldValue($deal, 'UF_CRM_1751523440', '');
    if (is_array($bathroomId)) $bathroomId = !empty($bathroomId[0]) ? $bathroomId[0] : '';

    $separateMapping = [
        '163' => 1,   // 1Р
        '1331' => 2,  // 2Р
        '1335' => 1,  // 1Р+1С → 1 раздельный
        '1337' => 2,  // 2Р+1С → 2 раздельных
        '1339' => 2   // 2Р+2С → 2 раздельных
    ];

    return $separateMapping[$bathroomId] ?? 0;
}

function getCombinedWcsCount($deal) {
    $bathroomId = getFieldValue($deal, 'UF_CRM_1751523440', '');
    if (is_array($bathroomId)) $bathroomId = !empty($bathroomId[0]) ? $bathroomId[0] : '';

    $combinedMapping = [
        '165' => 1,   // 1С
        '1333' => 2,  // 2С
        '1335' => 1,  // 1Р+1С → 1 совмещенный
        '1337' => 1,  // 2Р+1С → 1 совмещенный
        '1339' => 2   // 2Р+2С → 2 совмещенных
    ];

    return $combinedMapping[$bathroomId] ?? 0;
}

// ОБЩЕЕ КОЛИЧЕСТВО САНУЗЛОВ
function getBathroomsCount($deal) {
    $separateCount = getSeparateWcsCount($deal);
    $combinedCount = getCombinedWcsCount($deal);

    $totalBathrooms = $separateCount + $combinedCount;
    return $totalBathrooms > 0 ? $totalBathrooms : 1;
}

// ФУНКЦИИ ДЛЯ ЖИЛОЙ АРЕНДА
function getRoomsCount($deal) {
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    if ($realtyType == '441') {
        return 1;
    }
    $roomsValue = getFieldValue($deal, 'UF_CRM_1755596129919', '219');
    if (is_array($roomsValue)) {
        $roomsValue = !empty($roomsValue[0]) ? $roomsValue[0] : '219';
    }

    $roomsMapping = [
        '219' => 1,  // 1 комната
        '221' => 2,  // 2 комнаты
        '223' => 3,  // 3 комнаты
        '225' => 4,  // 4 комнаты
        '227' => 5,  // 5 комнат
        '229' => 6,  // 6 комнат
        '233' => 7, // Студия 
        '231' => 7, // Свободная планировка
    ];

    return isset($roomsMapping[$roomsValue]) ? $roomsMapping[$roomsValue] : 1;
}

function getLoggiasCount($deal) {
    $balconyValue = getFieldValue($deal, 'UF_CRM_1754914000616', '');

    // Маппинг ID на количество лоджий
    $loggiasMapping = [
        '157' => 1, // 1 л
        '193' => 4, // 4 л
        '189' => 2, // 1б+1л → 1 лоджия
        '191' => 3, // 2б+1л → 1 лоджия
        '195' => 1, // 4 л
        '197' => 1, // 1б+1л → 1 лоджия
        '199' => 2, // 2б+1л → 1 лоджия
    ];

    if (is_numeric($balconyValue) && isset($loggiasMapping[$balconyValue])) {
        return $loggiasMapping[$balconyValue];
    }

    return 0;
}

function getBalconiesCount($deal) {
    $balconyValue = getFieldValue($deal, 'UF_CRM_1754914000616', '');

    // Маппинг ID на количество балконов
    $balconiesMapping = [
         '155' => 1, // 1 л
        '183' => 2, // 2 л
        '185' => 3, // 3 л
        '187' => 4, // 4 л
        '195' => 1, // 4 л
        '197' => 2, // 1б+1л → 1 лоджия
        '199' => 1, // 2б+1л → 1 лоджия
    ];

    if (is_numeric($balconyValue) && isset($balconiesMapping[$balconyValue])) {
        return $balconiesMapping[$balconyValue];
    }

    return 0;
}

function getWindowsViewType($deal) {
    $viewValue = getFieldValue($deal, 'UF_CRM_1755516678907', '');

    $mapping = [
        '167' => 'street',
        '169' => 'yard',
        '171' => 'yardAndStreet',
    ];

    $viewLower = strtolower($viewValue);
    foreach ($mapping as $key => $value) {
        if (strpos($viewLower, $key) !== false) {
            return $value;
        }
    }

    return 'street';
}

function getRepairType($deal) {
    $repairValue = getFieldValue($deal, 'UF_CRM_1751521671', '');

    $repairMapping = [
        '177' => 'cosmetic',       // Типовой ремонт → cosmetic
        '179' => 'euro',           // Евроремонт → euro
        '153' => 'design',         // Дизайнерский ремонт → design
        '151' => 'cosmetic',       // Требуется косметический ремонт → cosmetic
        '175' => 'no',             // Требуется капитальный ремонт → no
        '173' => 'no',             // Под чистовую отделку → no
        '471' => 'no'              // Без ремонта → no
    ];

    if (is_numeric($repairValue) && isset($repairMapping[$repairValue])) {
        return $repairMapping[$repairValue];
    }

    $textMapping = [
        'евроремонт' => 'euro',
        'дизайнерский' => 'design',
        'косметический' => 'cosmetic',
        'типовой' => 'cosmetic',
        'черновая' => 'no',
        'без ремонта' => 'no',
        'требует ремонта' => 'no'
    ];

    $repairLower = strtolower($repairValue);
    foreach ($textMapping as $key => $value) {
        if (strpos($repairLower, $key) !== false) {
            return $value;
        }
    }

    return 'cosmetic';
}

function getBedsCount($deal) {
    $bedsValue = getFieldValue($deal, 'UF_CRM_1762866871', '1');
    
    if (is_array($bedsValue)) {
        $bedsValue = !empty($bedsValue[0]) ? $bedsValue[0] : '1';
    }
    
    $beds = 1;
    
    if (is_numeric($bedsValue)) {
        $beds = intval($bedsValue);
    } elseif (is_string($bedsValue)) {
        if (preg_match('/(\d+)/', $bedsValue, $matches)) {
            $beds = intval($matches[1]);
        }
    }
    
    if ($beds <= 0) {
        $beds = 1;
    } elseif ($beds > 10) {
        $beds = 10;
    }
    
    return $beds;
}

// ОБЩИЕ ФУНКЦИИ
function getPhotos($deal) {
    $photos = [];
    $photosData = getFieldValue($deal, 'UF_CRM_1751554338', []);

    if (is_array($photosData)) {
        foreach ($photosData as $fileData) {
            if (is_array($fileData) && isset($fileData['id'])) {
                $fileResult = makeBitrixRequest('disk.file.get', ['ID' => $fileData['id']]);
                if ($fileResult && isset($fileResult['result']['DOWNLOAD_URL'])) {
                    $photos[] = $fileResult['result']['DOWNLOAD_URL'];
                } else {
                    $proxyUrl = "https://zelgorod.ru/zg-crm/image-proxy.php?" . http_build_query([
                            'deal_id' => $deal['ID'],
                            'file_id' => $fileData['id']
                        ]);
                    $photos[] = $proxyUrl;
                }
            }
        }
    }

    return $photos;
}

function getPrice($deal) {
    $priceField = getFieldValue($deal, 'UF_CRM_1751523110');
    if (is_array($priceField)) $priceField = !empty($priceField[0]) ? $priceField[0] : '';
    if (!empty($priceField) && is_numeric($priceField) && $priceField > 0) {
        return floatval($priceField);
    }

    $opportunity = getFieldValue($deal, 'OPPORTUNITY');
    if (!empty($opportunity) && is_numeric($opportunity) && $opportunity > 0) {
        return floatval($opportunity);
    }

    return null;
}

function getTotalArea($deal) {
    $area = getFieldValue($deal, 'UF_CRM_1751521745', '');
    if (is_array($area)) $area = !empty($area[0]) ? $area[0] : '';
    return (!empty($area) && is_numeric($area) && $area > 0) ? floatval($area) : 0;
}

function getFloor($deal) {
    $floor = getFieldValue($deal, 'UF_CRM_1751522306', '1');
    return is_numeric($floor) ? intval($floor) : 1;
}

function getTotalFloors($deal) {
    $floors = getFieldValue($deal, 'UF_CRM_1751522330', '1');
    return is_numeric($floors) ? intval($floors) : 1;
}

function getCeilingHeight($deal) {
    $height = getFieldValue($deal, 'UF_CRM_1751522464', '');
    return is_numeric($height) && $height > 0 ? floatval($height) : 3.0;
}

function getDescription($deal) {
    $description = getFieldValue($deal, 'UF_CRM_1751523616', '');
    if (empty($description)) {
        $description = getFieldValue($deal, 'TITLE', 'Объект недвижимости');
    }
    $description = str_replace(['[', ']'], '', $description);
    $description = str_replace(['&', '№', '/', '\\', '–'], ['и', 'номер', '', '', '-'], $description);
    $description = "№" . $deal['ID'] . ". " . $description;

    if (strlen($description) > 3000) {
        $description = substr($description, 0, 2997) . '...';
    }

    return $description;
}

function getCadastralNumber($deal) {
    $cadastral = getFieldValue($deal, 'UF_CRM_1751521608', '');
    if (is_array($cadastral)) $cadastral = !empty($cadastral[0]) ? $cadastral[0] : '';
    if (!empty($cadastral)) {
        return preg_replace('/[^0-9:]/', '', $cadastral);
    }
    return null;
}

// НОВЫЕ ФУНКЦИИ ДЛЯ ДОБАВЛЕННЫХ ПОЛЕЙ
function getBooleanFieldValue($deal, $fieldName) {
    $value = getFieldValue($deal, $fieldName, '');
    if (is_array($value)) $value = !empty($value[0]) ? $value[0] : '';
    
    $positiveValues = ['да', 'есть', 'yes', 'true', '1', '+', 'y', 'д'];
    $lowerValue = strtolower($value);
    
    return in_array($lowerValue, $positiveValues);
}

function getHasInternet($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751522910');
}

function getHasKitchenFurniture($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751523089');
}

function getHasConditioner($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751522831');
}

function getHasShower($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1762853305');
}

function getHasBathtub($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1762853273');
}

function getHasRamp($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1762853215');
}

function getHasFurniture($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751523003');
}

function getHasDishwasher($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751523018');
}

function getPetsAllowed($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751523072');
}

function getChildrenAllowed($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751523051');
}

function getHasWasher($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751522888');
}

function getHasTv($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751522873');
}

function getBargainAllowed($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751523209');
}

function getAgentEmail($managerId) {
    if (!$managerId) return 'mail@zelgorod.ru'; // fallback email
    
    $userData = makeBitrixRequest('user.get', [
        'ID' => $managerId,
        'SELECT' => ['EMAIL']
    ]);
    
    if ($userData && isset($userData['result'][0]['EMAIL']) && !empty($userData['result'][0]['EMAIL'])) {
        return $userData['result'][0]['EMAIL'];
    }
    
    return 'mail@zelgorod.ru';
}

function getRoomArea($deal) {
    $roomArea = getFieldValue($deal, 'UF_CRM_1755781761', '');
    if (is_array($roomArea)) $roomArea = !empty($roomArea[0]) ? $roomArea[0] : '';
    return (!empty($roomArea) && is_numeric($roomArea) && $roomArea > 0) ? floatval($roomArea) : null;
}

function getShouldPublish($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1751525957', '');
    $positiveValues = ['да', 'yes', 'true', '1', '+', 'y', 'д'];
    $lowerValue = strtolower($value);
    
    return in_array($lowerValue, $positiveValues);
}

function getMaterialTypeForFlat($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1751522132', '');
    $mapping = [
        '365' => 'aerocreteBlock',
        '367' => 'arbolit',
        '369' => 'boards',
        '371' => 'brick',
        '373' => 'expandedClayConcrete',
        '375' => 'foamConcreteBlock',
        '377' => 'gasSilicateBlock',
        '379' => 'gluedLaminatedTimber',
        '381' => 'metalFrame',
        '383' => 'monolith',
        '385' => 'reinforcedConcretePanels',
        '387' => 'sipPanels',
        '389' => 'slagConcrete',
        '391' => 'solidWood',
        '393' => 'wireframe',
        '395' => 'wood'
    ];
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getPromotionType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1756124608986', '');
    
    $mapping = [
        '1643' => 'noPromotion',  // noPromotion
        '1009' => 'premium',      // premium
        '1011' => 'standard',     // standard
        '1641' => 'top'           // top
    ];
    
    return isset($mapping[$value]) ? $mapping[$value] : 'noPromotion'; 
}

function getIsApartments($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1755600351658', '');

    if ($value == '293') {
        return 'true';
    } elseif ($value == '291') {
        return 'false';
    }

    return 'false';
}

function getApartment($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1756121235', '');
    
    if (empty($value)) {
        return null;
    }
    
    return htmlspecialchars($value, ENT_XML1, 'UTF-8');
}

function getLivingArea($deal) {
    $livingArea = getFieldValue($deal, 'UF_CRM_1751522391', '');
    if (is_array($livingArea)) $livingArea = !empty($livingArea[0]) ? $livingArea[0] : '';
    return (!empty($livingArea) && is_numeric($livingArea) && $livingArea > 0) ? floatval($livingArea) : null;
}

function getKitchenAreaForRoom($deal) {
    $kitchenArea = getFieldValue($deal, 'UF_CRM_1751522418', '');
    if (is_array($kitchenArea)) $kitchenArea = !empty($kitchenArea[0]) ? $kitchenArea[0] : '';
    return (!empty($kitchenArea) && is_numeric($kitchenArea) && $kitchenArea > 0) ? floatval($kitchenArea) : null;
}

function getTotalRoomsForRoom($deal) {
    $roomsValue = getFieldValue($deal, 'UF_CRM_1755596129919', '219');
    $roomsMapping = [
        '219' => 1,  // 1-219 → 1 комната
        '221' => 2,  // 2-221 → 2 комнаты
        '223' => 3,  // 3-223 → 3 комнаты
        '225' => 4,  // 4-225 → 4 комнаты
        '227' => 5,  // 5-227 → 5 комнат
        '229' => 6,  // 6-229 → 6 комнат
        '233' => 1   // 1-233 → 1 комната 
    ];
    
    return isset($roomsMapping[$roomsValue]) ? $roomsMapping[$roomsValue] : 1;
}

function getIsInHiddenBase($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1766594269', '');
    
    // Проверяем значение флажка
    if (is_array($value)) {
        $value = !empty($value[0]) ? $value[0] : '';
    }
    
    $positiveValues = ['да', 'есть', 'yes', 'true', '1', '+', 'y', 'д', '1615']; // 1615 - ID для "Да" в Битриксе
    
    if (in_array(strtolower($value), $positiveValues) || $value === '1615') {
        return 'true';
    }
    
    return 'false';
}

function getHasFridge($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1751522857', '');
    
    if (is_array($value)) {
        $value = !empty($value[0]) ? $value[0] : '';
    }
    
    $positiveValues = ['да', 'есть', 'yes', 'true', '1', '+', 'y', 'д']; 
    
    if (in_array(strtolower($value), $positiveValues) || $value === '1527') {
        return 'true';
    }
    
    return 'false';
}

function getHasKitchenFurnitureBool($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751523089');
}

function getHasDishwasherBool($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751523018');
}

function getHasWasherBool($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751522888');
}

function getRoomType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1755518135713', '');
    $mapping = [
        '217' => 'both',
        '213' => 'combined',
        '215' => 'separate'
    ];
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getLeaseTermType($deal) {
    $leaseTermType = getFieldValue($deal, 'UF_CRM_1762855333', '');
    if (is_array($leaseTermType)) $leaseTermType = !empty($leaseTermType[0]) ? $leaseTermType[0] : '';
    
    $leaseTermTypeMapping = [
        '1669' => 'fewMonths',
        '1671' => 'longTerm'
    ];
    return isset($leaseTermTypeMapping[$leaseTermType]) ? $leaseTermTypeMapping[$leaseTermType] : null;
}

function getPrepayMonths($deal) {
    $prepay = getFieldValue($deal, 'UF_CRM_1762850323', '');
    if (is_array($prepay)) $prepay = !empty($prepay[0]) ? $prepay[0] : '';
    return (!empty($prepay) && is_numeric($prepay) && $prepay > 0) ? intval($prepay) : null;
}

function getDeposit($deal) {
    $deposit = getFieldValue($deal, 'UF_CRM_1762856055', '');
    if (is_array($deposit)) $deposit = !empty($deposit[0]) ? $deposit[0] : '';
    return (!empty($deposit) && is_numeric($deposit) && $deposit > 0) ? floatval($deposit) : null;
}

function getClientFee($deal) {
    $agentFee = getFieldValue($deal, 'UF_CRM_1762856577', '');
    if (is_array($agentFee)) $agentFee = !empty($agentFee[0]) ? $agentFee[0] : '';
    return (!empty($agentFee) && is_numeric($agentFee) && $agentFee > 0) ? floatval($agentFee) : null;
}

function getAgentBonus($deal) {
    $bonusPercent = getFieldValue($deal, 'UF_CRM_1751523153', '');
    if (!empty($bonusPercent) && is_numeric($bonusPercent) && $bonusPercent > 0) {
        return floatval($bonusPercent);
    }
    $bonusFixed = getFieldValue($deal, 'UF_CRM_1751523129', '');
    if (!empty($bonusFixed) && is_numeric($bonusFixed) && $bonusFixed > 0) {
        return floatval($bonusFixed);
    }
    
    return null;
}

function getHasGracePeriod($deal) {
    $hasGracePeriod = getFieldValue($deal, 'UF_CRM_1763039492', '');
    $value = mb_strtolower(trim($hasGracePeriod));
    if ($value === 'да' || $value === 'yes' || $value === 'true' || $value === '1') {
        return 'true';
    }
    
    return 'false';
}

// ОСНОВНОЙ КОД
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<feed>' . "\n";
echo '  <feed_version>2</feed_version>' . "\n";

// Загружаем только жилую недвижимость (воронка 29)
$dealsParams = [
    'filter' => [
        'CATEGORY_ID' => 1, // Только жилая недвижимость
        '!STAGE_ID' => 'LOSE'
    ],
    'select' => [
        'ID', 'TITLE', 'STAGE_ID', 'CATEGORY_ID', 'OPPORTUNITY', 'ASSIGNED_BY_ID',
        // Общие поля для всех типов
        'UF_CRM_1751525313', 'UF_CRM_1751523110', 'UF_CRM_1751521745',
        'UF_CRM_1751523616', 'UF_CRM_1751554338', 'UF_CRM_1759939129747',
        'UF_CRM_1751523209', 'UF_CRM_1751521608', 'UF_CRM_1751521698',
        'UF_CRM_1751522306', 'UF_CRM_1751522330', 'UF_CRM_1751522464',
        'UF_CRM_1751523003', 'UF_CRM_1755686644',
        // Поля для жилой аренды
        'UF_CRM_1755596129919', 'UF_CRM_1751522418', 'UF_CRM_1754914000616',
        'UF_CRM_1751522391', 'UF_CRM_1755517959752', 'UF_CRM_PHONE',
        'UF_CRM_SECOND_PHONE', 'UF_CRM_SALE_TYPE', 'UF_CRM_1751523184',
        'UF_CRM_1755516678907', 'UF_CRM_1751523440', 'UF_CRM_1755599251722',
        'UF_CRM_1755518135713', // RoomType
        // Новые общие поля
        'UF_CRM_1751522910', 'UF_CRM_1751523089', 'UF_CRM_1751522831',
        'UF_CRM_1762853305', 'UF_CRM_1762853273', 'UF_CRM_1762853215',
        'UF_CRM_1751523018', 'UF_CRM_1751523072', 'UF_CRM_1751523051',
        'UF_CRM_1751522888', 'UF_CRM_1751522873',
        'UF_CRM_1762856055', 'UF_CRM_1762856577', 'UF_CRM_1755781761',
        'UF_CRM_1762850323', // PrepayMonths
        'UF_CRM_1751523153', // AgentBonus процент
        'UF_CRM_1751523129', // AgentBonus фиксированная сумма
        'UF_CRM_1751525957',
        'UF_CRM_1755600351658',
        'UF_CRM_1762866871',
        'UF_CRM_1766594269',
        'UF_CRM_1751522857',
        'UF_CRM_1756124608986',
        'UF_CRM_1756121235',
        'UF_CRM_1751521671', // Ремонт
        'UF_CRM_1751522132', // Материал стен
        'UF_CRM_1762855333', // Срок аренды
        'UF_CRM_1763039492', // Льготный период
    ],
    'order' => ['ID' => 'DESC']
];

$dealsData = makeBitrixRequest('crm.deal.list', $dealsParams);

if ($dealsData && isset($dealsData['result']) && !empty($dealsData['result'])) {
    foreach ($dealsData['result'] as $deal) {
        $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
        
        // Фильтруем только квартиры (439) и комнаты (441)
        if (!in_array($realtyType, ['439', '441'])) {
            continue;
        }
        
        $address = getFieldValue($deal, 'UF_CRM_1759939129747', '');
        $cleanedAddress = cleanAddress($address);
        $coordinates = parseCoordinatesFromAddress($address);
        $price = getPrice($deal);

        if ($price === null || $price <= 0) continue;

        echo '  <object>' . "\n";
        echo '    <Category>' . getCianResidentialCategory($deal) . '</Category>' . "\n";
        echo '    <ExternalId>' . $deal['ID'] . '</ExternalId>' . "\n";
        
        if ($realtyType == '441') {
            echo '    <RoomsForSaleCount>1</RoomsForSaleCount>' . "\n";
        }
        
        $roomType = getRoomType($deal);
        if ($roomType !== null) {
            echo '    <RoomType>' . $roomType . '</RoomType>' . "\n";
        }

        $description = getDescription($deal);
        echo '    <Description>' . htmlspecialchars($description, ENT_XML1, 'UTF-8') . '</Description>' . "\n";

        if ($realtyType == '439') { // Квартира
            $roomCount = getRoomsCount($deal);
            echo '    <FlatRoomsCount>' . $roomCount . '</FlatRoomsCount>' . "\n";
        }
        
        if ($realtyType == '441') { // Комната
            $roomArea = getRoomArea($deal);
            if ($roomArea !== null) {
                echo '    <RoomArea>' . $roomArea . '</RoomArea>' . "\n";
            }
        }
        if (!empty($cleanedAddress)) {
            echo '    <Address>' . htmlspecialchars($cleanedAddress, ENT_XML1, 'UTF-8') . '</Address>' . "\n";
        }
        echo '    <Coordinates>' . "\n";
        echo '      <Lat>' . $coordinates['lat'] . '</Lat>' . "\n";
        echo '      <Lng>' . $coordinates['lng'] . '</Lng>' . "\n";
        echo '    </Coordinates>' . "\n";

        // Кадастровый номер
        $cadastralNumber = getUniversalCadastralNumber($deal);
        if (!empty($cadastralNumber)) {
            echo '    <CadastralNumber>' . $cadastralNumber . '</CadastralNumber>' . "\n";
        }
        
        // Телефоны
        echo '    <Phones>' . "\n";
        echo '      <PhoneSchema>' . "\n";
        echo '        <CountryCode>+7</CountryCode>' . "\n";
        echo '        <Number>4991108319</Number>' . "\n";
        echo '      </PhoneSchema>' . "\n";
        echo '    </Phones>' . "\n";
        
        if ($realtyType == '439') { // Квартира
            echo '    <IsApartments>' . getIsApartments($deal) . '</IsApartments>' . "\n";
        }
        
        if ($realtyType == '441') { // Комната
            echo '    <RoomsCount>' . getTotalRoomsForRoom($deal) . '</RoomsCount>' . "\n";
        }

        $totalAreaValue = getTotalArea($deal);
        if ($totalAreaValue !== null && $totalAreaValue > 0) {
            echo '    <TotalArea>' . $totalAreaValue . '</TotalArea>' . "\n";
        }

        echo '    <FloorNumber>' . getFloor($deal) . '</FloorNumber>' . "\n";

        // Информация о субагенте
        $agentInfo = getAgentInfo($deal);
        if ($agentInfo) {
            echo '    <SubAgent>' . "\n";
            // Получаем ID менеджера
            $managerId = getFieldValue($deal, 'ASSIGNED_BY_ID');
            $agentEmail = getAgentEmail($managerId);
            echo '      <Email>' . $agentEmail . '</Email>' . "\n";
            echo '      <Phone>' . $agentInfo['phone'] . '</Phone>' . "\n";
            if (!empty($agentInfo['first_name'])) {
                echo '      <FirstName>' . $agentInfo['first_name'] . '</FirstName>' . "\n";
            }
            if (!empty($agentInfo['last_name'])) {
                echo '      <LastName>' . $agentInfo['last_name'] . '</LastName>' . "\n";
            }
            if (!empty($agentInfo['photo'])) {
                echo '      <AvatarUrl>' . htmlspecialchars($agentInfo['photo'], ENT_XML1, 'UTF-8') . '</AvatarUrl>' . "\n";
            }
            echo '    </SubAgent>' . "\n";
        }
        
        if ($realtyType == '439') { // Квартира
            $livingArea = getLivingArea($deal);
            if ($livingArea !== null) {
                echo '    <LivingArea>' . $livingArea . '</LivingArea>' . "\n";
            }
            
            $kitchenArea = getFieldValue($deal, 'UF_CRM_1751522418', '');
            if (!empty($kitchenArea) && is_numeric($kitchenArea)) {
                echo '    <KitchenArea>' . floatval($kitchenArea) . '</KitchenArea>' . "\n";
            }
        }
        
        if ($realtyType == '441') { // Комната
            $kitchenArea = getKitchenAreaForRoom($deal);
            if ($kitchenArea !== null) {
                echo '    <KitchenArea>' . $kitchenArea . '</KitchenArea>' . "\n";
            }
        }
        
        $loggiasCount = getLoggiasCount($deal);
        if ($loggiasCount > 0) {
            echo '    <LoggiasCount>' . $loggiasCount . '</LoggiasCount>' . "\n";
        }

        echo '    <IsInHiddenBase>' . getIsInHiddenBase($deal) . '</IsInHiddenBase>' . "\n";
        
        $balconiesCount = getBalconiesCount($deal);
        if ($balconiesCount > 0) {
            echo '    <BalconiesCount>' . $balconiesCount . '</BalconiesCount>' . "\n";
        }
        
        $windowsViewType = getWindowsViewType($deal);
        echo '    <WindowsViewType>' . $windowsViewType . '</WindowsViewType>' . "\n";

        $separateWcsCount = getSeparateWcsCount($deal);
        $combinedWcsCount = getCombinedWcsCount($deal);
        
        if ($separateWcsCount > 0) {
            echo '    <SeparateWcsCount>' . $separateWcsCount . '</SeparateWcsCount>' . "\n";
        }
        if ($combinedWcsCount > 0) {
            echo '    <CombinedWcsCount>' . $combinedWcsCount . '</CombinedWcsCount>' . "\n";
        }
        
        $repairType = getRepairType($deal);
        echo '    <RepairType>' . $repairType . '</RepairType>' . "\n";

        // Условия проживания
        $hasInternet = getHasInternet($deal);
        if ($hasInternet) {
            echo '    <HasInternet>true</HasInternet>' . "\n";
        }
        
        $hasFurniture = getHasFurniture($deal);
        echo '    <HasFurniture>' . ($hasFurniture ? 'true' : 'false') . '</HasFurniture>' . "\n";
        
        $hasTv = getHasTv($deal);
        if ($hasTv) {
            echo '    <HasTv>true</HasTv>' . "\n";
        }
        
        $hasConditioner = getHasConditioner($deal);
        if ($hasConditioner) {
            echo '    <HasConditioner>true</HasConditioner>' . "\n";
        }
        
        $hasRamp = getHasRamp($deal);
        if ($hasRamp) {
            echo '    <HasRamp>true</HasRamp>' . "\n";
        }
        
        $hasBathtub = getHasBathtub($deal);
        if ($hasBathtub) {
            echo '    <HasBathtub>true</HasBathtub>' . "\n";
        }
        
        $hasShower = getHasShower($deal);
        if ($hasShower) {
            echo '    <HasShower>true</HasShower>' . "\n";
        }
        
        $petsAllowed = getPetsAllowed($deal);
        echo '    <PetsAllowed>' . ($petsAllowed ? 'true' : 'false') . '</PetsAllowed>' . "\n";
        
        $hasFridge = getHasFridge($deal);
        echo '    <HasFridge>' . $hasFridge . '</HasFridge>' . "\n";
        
        $childrenAllowed = getChildrenAllowed($deal);
        echo '    <ChildrenAllowed>' . ($childrenAllowed ? 'true' : 'false') . '</ChildrenAllowed>' . "\n";
        
        if ($realtyType == '439') { // Квартира
            $hasKitchenFurniture = getHasKitchenFurnitureBool($deal);
            echo '    <HasKitchenFurniture>' . ($hasKitchenFurniture ? 'true' : 'false') . '</HasKitchenFurniture>' . "\n";
            
            $hasDishwasher = getHasDishwasherBool($deal);
            echo '    <HasDishwasher>' . ($hasDishwasher ? 'true' : 'false') . '</HasDishwasher>' . "\n";
            
            $hasWasher = getHasWasherBool($deal);
            echo '    <HasWasher>' . ($hasWasher ? 'true' : 'false') . '</HasWasher>' . "\n";
        }
        
        if ($realtyType == '441') { // Комната
            $hasKitchenFurniture = getHasKitchenFurniture($deal);
            if ($hasKitchenFurniture) {
                echo '    <HasKitchenFurniture>true</HasKitchenFurniture>' . "\n";
            }
            
            $hasWasher = getHasWasher($deal);
            if ($hasWasher) {
                echo '    <HasWasher>true</HasWasher>' . "\n";
            }
            
            $hasDishwasher = getHasDishwasher($deal);
            if ($hasDishwasher) {
                echo '    <HasDishwasher>true</HasDishwasher>' . "\n";
            }
        }
        
        // Здание
        echo '    <Building>' . "\n";
        echo '      <FloorsCount>' . getTotalFloors($deal) . '</FloorsCount>' . "\n";
        echo '      <CeilingHeight>' . getCeilingHeight($deal) . '</CeilingHeight>' . "\n";
        
        // Лифты
        $passengerLiftsCount = 1; // Значение по умолчанию
        $cargoLiftsCount = 0;
        
        $elevatorsValue = getFieldValue($deal, 'UF_CRM_1755517959752', '');
        if (is_numeric($elevatorsValue)) {
            $cargoLiftsMapping = ['203' => 1, '207' => 2, '209' => 1, '211' => 2];
            $passengerLiftsMapping = ['201' => 1, '205' => 2, '209' => 1, '211' => 2];
            $cargoLiftsCount = $cargoLiftsMapping[$elevatorsValue] ?? 0;
            $passengerLiftsCount = $passengerLiftsMapping[$elevatorsValue] ?? 1;
        }
        
        echo '      <PassengerLiftsCount>' . $passengerLiftsCount . '</PassengerLiftsCount>' . "\n";
        if ($cargoLiftsCount > 0) {
            echo '      <CargoLiftsCount>' . $cargoLiftsCount . '</CargoLiftsCount>' . "\n";
        }
        
        // MaterialType для квартиры
        $materialType = getMaterialTypeForFlat($deal);
        if ($materialType !== null) {
            echo '      <MaterialType>' . $materialType . '</MaterialType>' . "\n";
        }
        
        // Лифты в правильном формате
        if ($cargoLiftsCount > 0 || $passengerLiftsCount > 0) {
            echo '      <LiftTypes>' . "\n";
            if ($passengerLiftsCount > 0) {
                echo '        <LiftTypeSchema>' . "\n";
                echo '          <Type>passenger</Type>' . "\n";
                echo '          <Count>' . $passengerLiftsCount . '</Count>' . "\n";
                echo '        </LiftTypeSchema>' . "\n";
            }
            if ($cargoLiftsCount > 0) {
                echo '        <LiftTypeSchema>' . "\n";
                echo '          <Type>cargo</Type>' . "\n";
                echo '          <Count>' . $cargoLiftsCount . '</Count>' . "\n";
                echo '        </LiftTypeSchema>' . "\n";
            }
            echo '      </LiftTypes>' . "\n";
        }
        
        echo '    </Building>' . "\n";
        
        $apartment = getApartment($deal);
        if ($apartment !== null) {
            echo '    <Apartment>' . $apartment . '</Apartment>' . "\n";
        }

        // Фотографии
        $photos = getPhotos($deal);
        if (!empty($photos)) {
            echo '    <Photos>' . "\n";
            foreach ($photos as $index => $photoUrl) {
                echo '      <PhotoSchema>' . "\n";
                echo '        <FullUrl>' . htmlspecialchars($photoUrl, ENT_XML1, 'UTF-8') . '</FullUrl>' . "\n";
                echo '        <IsDefault>' . ($index === 0 ? 'true' : 'false') . '</IsDefault>' . "\n";
                echo '      </PhotoSchema>' . "\n";
            }
            echo '    </Photos>' . "\n";
        }

        // Видео
        $videoUrl = getFieldValue($deal, 'UF_CRM_1755686644', '');
        if (!empty($videoUrl)) {
            echo '    <Videos>' . "\n";
            echo '      <VideoSchema>' . "\n";
            echo '        <Url>' . htmlspecialchars($videoUrl, ENT_XML1, 'UTF-8') . '</Url>' . "\n";
            echo '      </VideoSchema>' . "\n";
            echo '    </Videos>' . "\n";
        }

        // Условия сделки
        echo '    <BargainTerms>' . "\n";
        echo '      <Price>' . $price . '</Price>' . "\n";
        echo '      <Currency>rur</Currency>' . "\n";

        echo '      <UtilitiesTerms>' . "\n";
        echo '        <IncludedInPrice>false</IncludedInPrice>' . "\n";
        echo '      </UtilitiesTerms>' . "\n";

        $bargainAllowed = getBargainAllowed($deal);
        echo '      <BargainAllowed>' . ($bargainAllowed ? 'true' : 'false') . '</BargainAllowed>' . "\n";

        $leaseTermType = getLeaseTermType($deal);
        if ($leaseTermType !== null) {
            echo '      <LeaseTermType>' . $leaseTermType . '</LeaseTermType>' . "\n";
        } else {
            echo '      <LeaseTermType>longTerm</LeaseTermType>' . "\n";
        }

        $prepayMonths = getPrepayMonths($deal);
        if ($prepayMonths !== null) {
            echo '      <PrepayMonths>' . $prepayMonths . '</PrepayMonths>' . "\n";
        }

        $deposit = getDeposit($deal);
        if ($deposit !== null) {
            echo '      <Deposit>' . $deposit . '</Deposit>' . "\n";
        }

        $clientFee = getClientFee($deal);
        if ($clientFee !== null) {
            echo '      <ClientFee>' . $clientFee . '</ClientFee>' . "\n";
        } else {
            echo '      <ClientFee>100</ClientFee>' . "\n";
        }

        echo '      <AgentFee>100</AgentFee>' . "\n";

        $agentBonus = getAgentBonus($deal);
        if ($agentBonus !== null) {
            echo '      <AgentBonus>' . "\n";
            echo '        <Value>' . $agentBonus . '</Value>' . "\n";
            
            $bonusPercent = getFieldValue($deal, 'UF_CRM_1751523153', '');
            $bonusFixed = getFieldValue($deal, 'UF_CRM_1751523129', '');
            
            if (!empty($bonusFixed) && empty($bonusPercent)) {
                echo '        <PaymentType>fixed</PaymentType>' . "\n";
                echo '        <Currency>rur</Currency>' . "\n";
            } elseif (!empty($bonusPercent)) {
                echo '        <PaymentType>percent</PaymentType>' . "\n";
            } else {
                echo '        <PaymentType>percent</PaymentType>' . "\n";
            }
            echo '      </AgentBonus>' . "\n";
        }

        // Для комнат: тип арендаторов
        if ($realtyType == '441') { // Комната
            echo '      <TenantsType>any</TenantsType>' . "\n";
        }

        $hasGracePeriod = getHasGracePeriod($deal);
        echo '      <HasGracePeriod>' . $hasGracePeriod . '</HasGracePeriod>' . "\n";

        echo '    </BargainTerms>' . "\n";

        $shouldPublish = getShouldPublish($deal);
        if ($shouldPublish) {
            echo '    <PublishTerms>' . "\n";
            echo '      <Terms>' . "\n";
            echo '        <PublishTermSchema>' . "\n";
            echo '          <IgnoreServicePackages>false</IgnoreServicePackages>' . "\n";
            echo '        </PublishTermSchema>' . "\n";
            echo '      </Terms>' . "\n";
            
            echo '      <PromotionType>' . getPromotionType($deal) . '</PromotionType>' . "\n";
            echo '    </PublishTerms>' . "\n";
        }

        echo '  </object>' . "\n";
    }
}

echo '</feed>';