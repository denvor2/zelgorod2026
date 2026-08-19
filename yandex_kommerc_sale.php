<?php
// ОЧИСТКА ВСЕХ БУФЕРОВ
while (ob_get_level()) ob_end_clean();

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// ВЫВОДИМ XML DECLARATION СРАЗУ БЕЗ ПРОБЕЛОВ
header('Content-Type: text/xml; charset=utf-8');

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
    $error = curl_error($ch);
    curl_close($ch);
    
    if ($error) {
        error_log("CURL Error: " . $error);
        return false;
    }

    $decoded = json_decode($response, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        error_log("JSON Error: " . json_last_error_msg());
        return false;
    }

    return $decoded;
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

function getLocalityFromAddress($address) {
    $cleanedAddress = cleanAddress($address);

    if (strpos($cleanedAddress, 'Москва') !== false) {
        return 'Москва';
    } elseif (strpos($cleanedAddress, 'Зеленоград') !== false) {
        return 'Зеленоград';
    } elseif (strpos($cleanedAddress, 'Солнечногорск') !== false) {
        return 'Солнечногорск';
    } elseif (strpos($cleanedAddress, 'Московская область') !== false) {
        return 'Московская область';
    }

    return 'Москва';
}

// ========== КОММЕРЧЕСКАЯ НЕДВИЖИМОСТЬ ==========
function getCommercialType($deal) {
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');

    $commercialMapping = [
        '1029' => 'garage',
        '1031' => 'business',
        '1033' => 'free purpose',
        '1035' => 'land',
        '1037' => 'office',
        '1039' => 'free purpose',
        '1041' => 'manufacturing',
        '1043' => 'warehouse',
        '1045' => 'retail'
    ];

    return isset($commercialMapping[$realtyType]) ? $commercialMapping[$realtyType] : 'free purpose';
}

function getCommercialBuildingType($deal) {
    $buildingType = getFieldValue($deal, 'UF_CRM_1756122250407', '');

    $buildingMapping = [
        '845' => 'business center',
        '927' => 'detached building',
        '921' => 'shopping center',
        '939' => 'warehouse',
        '859' => 'manufacturing',
        '857' => 'free purpose'
    ];

    return isset($buildingMapping[$buildingType]) ? $buildingMapping[$buildingType] : 'detached building';
}

// ========== ГАРАЖИ ==========
function getGarageType($deal) {
    $garageType = getFieldValue($deal, 'UF_CRM_1761312547', '');
    $mapping = [
        '1341' => 'box',
        '1343' => 'garage', 
        '1345' => 'parking place'
    ];
    return isset($mapping[$garageType]) ? $mapping[$garageType] : 'garage';
}

function getOwnershipType($deal) {
    $garageStatus = getFieldValue($deal, 'UF_CRM_1761312682', '');
    
    $mapping = [
        '1359' => 'by proxy',       // по доверенности
        '1361' => 'cooperative',    // кооператив
        '1363' => 'private'         // собственность
    ];
    
    return isset($mapping[$garageStatus]) ? $mapping[$garageStatus] : null;
}

function getGarageName($deal) {
    return getFieldValue($deal, 'UF_CRM_1762338485', '');
}

function getParkingType($deal) {
    $garageType = getGarageType($deal);
    
    if (!empty($garageType)) {
        $location = getFieldValue($deal, 'UF_CRM_1762517314', '');
        if (!empty($location)) {
            $mapping = [
                '1639' => 'underground',
                '1631' => 'ground', 
                '1633' => 'multilevel',
                '1663' => 'нет'
            ];
            return isset($mapping[$location]) ? $mapping[$location] : 'ground';
        }
    }
    return null;
}
function getBuildingType($deal) {
    $garageType = getGarageType($deal);
    
    if ($garageType == 'garage') {
        $oldMaterial = getFieldValue($deal, 'UF_CRM_1762338770', '');
        $oldMapping = [
            '1613' => 'brick',
            '1615' => 'ferroconcrete',
            '1617' => 'metal'
        ];
        
        if (isset($oldMapping[$oldMaterial])) {
            return $oldMapping[$oldMaterial];
        }
        
        return 'metal';
    }
}

// ========== ГОД ПОСТРОЙКИ ==========
function getConstructionYear($deal) {
    $year = getFieldValue($deal, 'UF_CRM_1755686836', '');
    
    if (is_numeric($year) && $year >= 1900 && $year <= date('Y')) {
        return intval($year);
    }
    
    return null;
}

// ========== ПОЛУЧЕНИЕ МАССИВА ИНФРАСТРУКТУРЫ ==========
function getInfrastructureArray($deal) {
    if (!isset($deal['UF_CRM_1761313803'])) {
        return [];
    }
    
    $infrastructure = $deal['UF_CRM_1761313803'];
    if (empty($infrastructure)) {
        return [];
    }
    if (is_string($infrastructure)) {
        if (preg_match('/^\d+$/', $infrastructure)) {
            return [$infrastructure];
        }
        if (strpos($infrastructure, ',') !== false) {
            $ids = explode(',', $infrastructure);
            $ids = array_map('trim', $ids);
            return array_filter($ids, function($id) {
                return preg_match('/^\d+$/', $id);
            });
        }
        return [];
    }
    
    if (is_array($infrastructure)) {
        $result = [];
        
        foreach ($infrastructure as $item) {
            if (is_string($item) && preg_match('/^\d+$/', $item)) {
                $result[] = $item;
            }
            elseif (is_numeric($item)) {
                $result[] = (string)$item;
            }
            elseif (is_array($item) && isset($item['id'])) {
                continue;
            }
        }
        
        return $result;
    }
    
    return [];
}

// ========== ИНФРАСТРУКТУРА ==========
function getInfrastructureFeatures($deal) {
    $features = [];
    $infrastructureIds = getInfrastructureArray($deal);
    foreach ($infrastructureIds as $item) {
        if ($item == '1387') $features['car-wash'] = 'да';
        if ($item == '1389') $features['auto-repair'] = 'да';
        if ($item == '1393') $features['inspection-pit'] = 'да';
        if ($item == '1395') $features['cctv'] = 'да';
        if ($item == '1397') $features['security'] = 'да';
        if ($item == '1399') $features['automatic-gates'] = 'да';
        if ($item == '1403') $features['cellar'] = 'да';
    }
    
    if (!isset($features['car-wash'])) $features['car-wash'] = 'нет';
    if (!isset($features['auto-repair'])) $features['auto-repair'] = 'нет';
    if (!isset($features['inspection-pit'])) $features['inspection-pit'] = 'нет';
    if (!isset($features['cctv'])) $features['cctv'] = 'нет';
    if (!isset($features['security'])) $features['security'] = 'нет';
    if (!isset($features['automatic-gates'])) $features['automatic-gates'] = 'нет';
    if (!isset($features['cellar'])) $features['cellar'] = 'нет';
    
    return $features;
}

// ========== ОСНОВНАЯ ФУНКЦИЯ ДЛЯ БУЛЕВЫХ ЗНАЧЕНИЙ ==========
function getBooleanValue($value) {
    if (empty($value) && $value !== '0' && $value !== 0) {
        return null;
    }
    
    $negativeValues = ['нет', 'no', 'false', '0', '-', '327', '431', '954', '959'];
    $valueStr = strval($value);
    
    if (in_array(mb_strtolower($valueStr), array_map('mb_strtolower', $negativeValues))) {
        return 'нет';
    }
    
    $positiveValues = ['да', 'есть', 'yes', 'true', '1', '+', 'возможен', '947', '941', '429', '433', '1619'];
    
    if (in_array(mb_strtolower($valueStr), array_map('mb_strtolower', $positiveValues))) {
        return 'да';
    }
    return 'нет';
}

function getBooleanDigitValue($value) {
    $boolValue = getBooleanValue($value);
    return ($boolValue === 'да') ? 1 : 0;
}

// ========== КОММУНИКАЦИИ ДЛЯ ГАРАЖЕЙ ==========

function getElectricitySupplyGarage($deal) {
    $electricity = getFieldValue($deal, 'UF_CRM_1755688569', '');
    
    if (empty($electricity)) {
        return 'нет';
    }
    
    if ($electricity == '429' || $electricity == '433') {
        return 'да';
    }
    if ($electricity == '431') {
        return 'нет';
    }
    
    return 'нет';
}

// ========== OPEN-PLAN ==========
function getOpenPlanBoolean($deal) {
    $layoutValue = getFieldValue($deal, 'UF_CRM_1756121480', '');
    if ($layoutValue == '809') {
        return 'да';
    }
    
    return 'нет';
}

// ========== ПОЖАРНАЯ СИГНАЛИЗАЦИЯ ==========
function getFireAlarmBoolean($deal) {
    $fireSystem = getFieldValue($deal, 'UF_CRM_1756122373169', '');
    if (empty($fireSystem) || $fireSystem == '0') {
        return null;
    }
    if ($fireSystem == '959') {
        return 'нет';
    }
    return 'да';
}

// ========== ДОСТУП ==========
function getAccessControlSystemBoolean($deal) {
    $access = getFieldValue($deal, 'UF_CRM_1761832404', '');
    if ($access == '1409') {
        return 'да';
    }
    
    return 'нет';
}

// ========== ПРОВЕРКА ПОЛЕЙ ИНФРАСТРУКТУРЫ ==========
function checkInfrastructureField($deal, $id) {
    $infrastructureIds = getInfrastructureArray($deal);
    
    foreach ($infrastructureIds as $item) {
        if ($item == $id) {
            return 'да';
        }
    }
    
    return 'нет';
}

// ========== ОТОПЛЕНИЕ ==========
function getHeatingSupplyBoolean($deal) {
    $heating = getFieldValue($deal, 'UF_CRM_1755687002', '');
    
    if (empty($heating)) {
        return 'нет';
    }
    
    if ($heating == '327') {
        return 'нет';
    }
    
    return 'да';
}

// ========== ЭЛЕКТРИЧЕСТВО ==========
function getElectricitySupplyBoolean($deal) {
    $commercialType = getCommercialType($deal);
    
    if ($commercialType == 'land') {
        $electricity = getFieldValue($deal, 'UF_CRM_1755688569', '');
        
        if (empty($electricity)) {
            return 'нет';
        }
        
        if ($electricity == '429' || $electricity == '433') {
            return 'да';
        }
        if ($electricity == '431') {
            return 'нет';
        }
        
        return 'нет';
    } else {
        $electricity = getFieldValue($deal, 'UF_CRM_1755688569', '');
        
        if (empty($electricity)) {
            return 'нет';
        }
        if ($electricity == '429' || $electricity == '433') {
            return 'да';
        }
        if ($electricity == '431') {
            return 'нет';
        }
        
        return 'нет';
    }
}

// ========== ВОДОСНАБЖЕНИЕ ==========
function getWaterSupplyBoolean($deal) {
    $commercialType = getCommercialType($deal);
    
    if ($commercialType == 'land') {
        $water = getFieldValue($deal, 'UF_CRM_1762001195', '');
        
        if (empty($water)) {
            return 'нет';
        }
        
        if ($water == '1583' || $water == '1585') {
            return 'да';
        }
        if ($water == '1587') {
            return 'нет';
        }
        
        return 'нет';
    } else {
        $water = getFieldValue($deal, 'UF_CRM_1755687381', '');
        
        if (empty($water)) {
            return 'нет';
        }
        
        return 'да';
    }
}

function getAirConditionerBoolean($deal) {
    $ac = getFieldValue($deal, 'UF_CRM_1756122333276', '');
    
    if (empty($ac)) {
        return 'нет';
    }
    if ($ac == '947' || $ac == '949') {
        return 'да';
    }
    if ($ac == '951') {
        return 'нет';
    }
    
    return 'нет';
}

// ========== ЛИФТЫ ==========
function getLiftBoolean($deal) {
    $elevatorsValue = getFieldValue($deal, 'UF_CRM_1755517959752', '');
    
    if (!empty($elevatorsValue) && $elevatorsValue != '0') {
        return 'да';
    }
    
    return 'нет';
}

// ========== ДАННЫЕ МЕНЕДЖЕРА ==========
function getManagerPhone($assignedById) {
    if (empty($assignedById)) return '+74991108319';
    
    $userData = makeBitrixRequest('user.get', [
        'ID' => $assignedById,
        'SELECT' => ['PERSONAL_MOBILE', 'WORK_PHONE', 'PERSONAL_PHONE', 'UF_PHONE_INNER']
    ]);
    
    if ($userData && isset($userData['result'][0])) {
        $user = $userData['result'][0];
        
        $phoneFields = ['PERSONAL_MOBILE', 'WORK_PHONE', 'PERSONAL_PHONE', 'UF_PHONE_INNER'];
        
        foreach ($phoneFields as $field) {
            if (!empty($user[$field])) {
                $phone = trim($user[$field]);
                $cleanedPhone = preg_replace('/[^0-9]/', '', $phone);
                
                if (!empty($cleanedPhone)) {
                    if (strlen($cleanedPhone) == 10) {
                        return '+7' . $cleanedPhone;
                    } elseif (strlen($cleanedPhone) == 11 && ($cleanedPhone[0] == '7' || $cleanedPhone[0] == '8')) {
                        return '+7' . substr($cleanedPhone, 1);
                    } else {
                        return $phone; 
                    }
                }
            }
        }
    }
    
    return '+74991108319';
}
function getAgentPhoto($assignedById) {
    if (empty($assignedById)) return '';
    
    $userData = makeBitrixRequest('user.get', [
        'ID' => $assignedById
    ]);
    
    if ($userData && isset($userData['result'][0]['PERSONAL_PHOTO'])) {
        $photoData = $userData['result'][0]['PERSONAL_PHOTO'];
        
        if (is_numeric($photoData)) {
            $fileId = $photoData;
            return "https://zelgorod.bitrix24.ru/b33434782/resize_cache/605/{$fileId}";
        }
        if (is_array($photoData) && isset($photoData['id'])) {
            $fileId = $photoData['id'];
            return "https://zelgorod.bitrix24.ru/b33434782/resize_cache/605/{$fileId}";
        }
        
        if (is_string($photoData) && is_numeric($photoData)) {
            $fileId = $photoData;
            return "https://zelgorod.bitrix24.ru/b33434782/resize_cache/605/{$fileId}";
        }
        
        if (is_string($photoData)) {
            $photoData = str_replace('&amp;', '&', $photoData);
            
            if (filter_var($photoData, FILTER_VALIDATE_URL)) {
                if (strpos($photoData, 'load_file.php') !== false) {
                    if (preg_match('/id=(\d+)/', $photoData, $matches)) {
                        $fileId = $matches[1];
                        return "https://zelgorod.bitrix24.ru/b33434782/resize_cache/605/{$fileId}";
                    }
                }
                return $photoData;
            }
            if (is_numeric($photoData)) {
                return "https://zelgorod.bitrix24.ru/b33434782/resize_cache/605/{$photoData}";
            }
        }
    }
    
    return '';
}

function getAgentName($assignedById) {
    if (empty($assignedById)) return 'Менеджер по недвижимости';
    
    $userData = makeBitrixRequest('user.get', [
        'ID' => $assignedById
    ]);
    
    if ($userData && isset($userData['result'][0])) {
        $user = $userData['result'][0];
        $name = '';
        if (!empty($user['NAME'])) $name .= $user['NAME'];
        if (!empty($user['LAST_NAME'])) {
            if (!empty($name)) $name .= ' ';
            $name .= $user['LAST_NAME'];
        }
        if (!empty($user['SECOND_NAME'])) {
            if (!empty($name)) $name .= ' ';
            $name .= $user['SECOND_NAME'];
        }
        
        return !empty($name) ? $name : 'Менеджер по недвижимости';
    }
    
    return 'Менеджер по недвижимости';
}

// ========== РЕМОНТ И ОТДЕЛКА ==========
function getRepairType($deal) {
    $repairValue = getFieldValue($deal, 'UF_CRM_1751521671', '');
    $repairMapping = [
        '177' => 'хороший',
        '179' => 'евро', 
        '153' => 'дизайнерский',
        '151' => 'требует ремонта',
        '175' => 'требует ремонта',
        '173' => 'черновая отделка',
        '471' => 'требует ремонта',
        '1405' => 'с отделкой'
    ];
    return isset($repairMapping[$repairValue]) ? $repairMapping[$repairValue] : 'хороший';
}

function getQuality($deal) {
    $repairValue = getFieldValue($deal, 'UF_CRM_1751521671', '');
    $qualityMapping = [
        '177' => 'хорошее',
        '179' => 'отличное',
        '153' => 'отличное', 
        '151' => 'плохое',
        '175' => 'плохое',
        '173' => 'нормальное',
        '471' => 'плохое',
        '1405' => 'хорошее'
    ];
    return isset($qualityMapping[$repairValue]) ? $qualityMapping[$repairValue] : 'хорошее';
}

// ========== ОСТАЛЬНЫЕ ФУНКЦИИ ==========
function getEntranceType($deal) {
    $entranceValue = getFieldValue($deal, 'UF_CRM_1756121348369', '');
    $entranceMapping = [
        '811' => 'common',
        '813' => 'common',
        '815' => 'separate',
        '817' => 'separate'
    ];
    return isset($entranceMapping[$entranceValue]) ? $entranceMapping[$entranceValue] : 'common';
}

function getWindowType($deal) {
    $windowsValue = getFieldValue($deal, 'UF_CRM_1756121392241', '');
    
    $windowMapping = [
        '819' => 'витринные',
        '821' => 'обычные'
    ];
    
    return isset($windowMapping[$windowsValue]) ? $windowMapping[$windowsValue] : 'обычные';
}

function getRoomFurnitureBoolean($deal) {
    $furnitureValue = getFieldValue($deal, 'UF_CRM_1751523003', '');
    
    if (empty($furnitureValue) && $furnitureValue !== '0' && $furnitureValue !== 0) {
        return 'нет';
    }
    
    $valueStr = strval($furnitureValue);
    $positiveValues = ['1', 'y', 'да', 'есть', 'yes', 'true', '+', 'возможен', '947', '941', '429', '433', '1619'];
    
    if (in_array(mb_strtolower($valueStr), array_map('mb_strtolower', $positiveValues))) {
        return 'да';
    }
    
    $negativeValues = ['0', 'n', 'нет', 'no', 'false', '-', '327', '431', '954', '959'];
    
    if (in_array(mb_strtolower($valueStr), array_map('mb_strtolower', $negativeValues))) {
        return 'нет';
    }
    
    if ($furnitureValue === true || $furnitureValue === 1 || $furnitureValue === '1') {
        return 'да';
    }
    
    if ($furnitureValue === false || $furnitureValue === 0 || $furnitureValue === '0') {
        return 'нет';
    }
    
    if (is_array($furnitureValue) && !empty($furnitureValue)) {
        $firstValue = strval($furnitureValue[0]);
        if (in_array(mb_strtolower($firstValue), array_map('mb_strtolower', $positiveValues))) {
            return 'да';
        }
        return 'нет';
    }
    
    return 'нет';
}
// ========== PURPOSE (НАЗНАЧЕНИЕ) ==========
function getPurposeValue($deal) {
    $purposeId = getFieldValue($deal, 'UF_CRM_1761833496', '');
    
    $purposeMapping = [
        '1437' => 'food store',
        '1441' => 'beauty shop',
        '1443' => 'cafe',
        '1451' => 'medical center',
        '1455' => 'food store',
        '1475' => 'food store',
        '1481' => 'food store',
        '1623' => 'bank',
        '1625' => 'touragency'
    ];
    
    return isset($purposeMapping[$purposeId]) ? $purposeMapping[$purposeId] : '';
}

// ========== ИНТЕРНЕТ ==========
function getInternetBoolean($deal) {
    $internetValue = getFieldValue($deal, 'UF_CRM_1751522910', ''); 
    
    if (empty($internetValue) && $internetValue !== '0' && $internetValue !== 0) {
        return 'нет';
    }
    $valueStr = strval($internetValue);
    $positiveValues = ['1', 'y', 'да', 'есть', 'yes', 'true', '+', 'возможен', '947', '941', '429', '433', '1619'];
    
    if (in_array(mb_strtolower($valueStr), array_map('mb_strtolower', $positiveValues))) {
        return 'да';
    }
    $negativeValues = ['0', 'n', 'нет', 'no', 'false', '-', '327', '431', '954', '959'];
    
    if (in_array(mb_strtolower($valueStr), array_map('mb_strtolower', $negativeValues))) {
        return 'нет';
    }
    if ($internetValue === true || $internetValue === 1 || $internetValue === '1') {
        return 'да';
    }
    
    if ($internetValue === false || $internetValue === 0 || $internetValue === '0') {
        return 'нет';
    }
    if (is_array($internetValue) && !empty($internetValue)) {
        $firstValue = strval($internetValue[0]);
        if (in_array(mb_strtolower($firstValue), array_map('mb_strtolower', $positiveValues))) {
            return 'да';
        }
        return 'нет';
    }
    return 'нет';
}

// ========== КАНАЛИЗАЦИЯ ==========
function getSewerageSupplyBoolean($deal) {
    $commercialType = getCommercialType($deal);
    
    if ($commercialType == 'land') {
        $sewerage = getFieldValue($deal, 'UF_CRM_1762001037', '');
        
        if (empty($sewerage)) {
            return 'нет';
        }
        
        if ($sewerage == '1569' || $sewerage == '1571') {
            return 'да';
        }
        if ($sewerage == '1573') {
            return 'нет';
        }
        
        return 'нет';
    } else {
        $sewerage = getFieldValue($deal, 'UF_CRM_1755687287', '');
        
        if (empty($sewerage)) {
            return 'нет';
        }
        
        return 'да';
    }
}

// ========== ELECTRIC CAPACITY (МОЩНОСТЬ) ==========
function getElectricCapacity($deal) {
    $capacity = getFieldValue($deal, 'UF_CRM_1762000596', '');
    
    if (!empty($capacity) && is_numeric($capacity) && $capacity > 0) {
        return floatval($capacity);
    }
    
    return null;
}

// ========== ЗЕМЛЯ ==========
function getLandPlotType($deal) {
    $plotType = getFieldValue($deal, 'UF_CRM_1756122434291', '');
    
    $plotMapping = [
        '971' => 'в собственности',
        '973' => 'в аренде'
    ];
    
    return isset($plotMapping[$plotType]) ? $plotMapping[$plotType] : 'в собственности';
}

// ========== ВИД ИЗ ОКНА ==========
function getWindowViewCorrected($deal) {
    $viewValue = getFieldValue($deal, 'UF_CRM_1755516678907', '');
    $viewMapping = [
        '167' => 'на улицу',      
        '169' => 'во двор',          
        '171' => 'во двор и на улицу' 
    ];
    
    if (isset($viewMapping[$viewValue])) {
        return $viewMapping[$viewValue];
    }
    
    $viewLower = mb_strtolower(strval($viewValue));
    if (strpos($viewLower, 'улица') !== false && strpos($viewLower, 'двор') !== false) {
        return 'во двор и на улицу';
    } elseif (strpos($viewLower, 'улица') !== false) {
        return 'на улицу';
    } elseif (strpos($viewLower, 'двор') !== false) {
        return 'во двор';
    }
    
    return 'на улицу';
}

// ========== ВЕНТИЛЯЦИЯ ==========
function getVentilationBoolean($deal) {
    $ventilation = getFieldValue($deal, 'UF_CRM_1756122307056', '');
    if (empty($ventilation)) {
        return 'нет';
    }
    if ($ventilation == '945') {
        return 'нет';
    }
    return 'да';
}

// ========== ПАРКОВКА ==========
function getParkingBoolean($deal) {
    return checkInfrastructureField($deal, '1701');
}

// ========== ОХРАНА ТЕРРИТОРИИ ==========
function getGuardedBuildingBoolean($deal) {
    return checkInfrastructureField($deal, '1397');
}

// ========== ГАЗОСНАБЖЕНИЕ ==========
function getGasSupplyBoolean($deal) {
    $commercialType = getCommercialType($deal);
    
    if ($commercialType == 'land') {
        $gas = getFieldValue($deal, 'UF_CRM_1762000850', '');
        
        if (empty($gas)) {
            return null;
        }
        
        if ($gas == '1553' || $gas == '1555') {
            return 'да';
        }
        if ($gas == '1557') {
            return 'нет';
        }
        
        return null;
    } else {
        $gas = getFieldValue($deal, 'UF_CRM_1762000850', '');
        
        if (empty($gas)) {
            return null;
        }
        $yesIds = ['1553', '1555'];
        $noIds = ['1557'];
        if (in_array($gas, $yesIds)) {
            return 'да';
        } elseif (in_array($gas, $noIds)) {
            return 'нет';
        }
        return getBooleanValue($gas);
    }
}

// ========== ОБЩИЕ ФУНКЦИИ ==========
function getPhotos($deal) {
    $photos = [];
    $photoField = getFieldValue($deal, 'UF_CRM_1751554338', []);

    if (is_array($photoField)) {
        foreach ($photoField as $fileData) {
            if (is_array($fileData) && isset($fileData['id'])) {
                $proxyUrl = "https://zelgorod.ru/zg-crm/image-proxy2.php?" . http_build_query([
                        'deal_id' => $deal['ID'],
                        'file_id' => $fileData['id']
                    ]);
                $photos[] = $proxyUrl;
            }
        }
    }

    return $photos;
}

function getBitrixFileViewUrl($fileId) {
    $fileResult = makeBitrixRequest('disk.file.get', ['ID' => $fileId]);
    
    if ($fileResult && isset($fileResult['result'])) {
        $file = $fileResult['result'];
        if (isset($file['VIEW_URL'])) {
            return $file['VIEW_URL'];
        }
        if (isset($file['DOWNLOAD_URL'])) {
            $downloadUrl = $file['DOWNLOAD_URL'];
            $viewUrl = str_replace('/download/', '/view/', $downloadUrl);
            if ($viewUrl !== $downloadUrl) {
                return $viewUrl;
            }
            return $downloadUrl;
        }
        if (isset($file['ID'])) {
            return "https://zelgorod.bitrix24.ru/disk/showFile/{$file['ID']}/";
        }
    }
    
    return false;
}

function getPrice($deal) {
    $priceField = getFieldValue($deal, 'UF_CRM_1751523110', 0);
    if (!empty($priceField) && is_numeric($priceField) && $priceField > 0) {
        return floatval($priceField);
    }

    $opportunity = getFieldValue($deal, 'OPPORTUNITY', 0);
    if (!empty($opportunity) && is_numeric($opportunity) && $opportunity > 0) {
        return floatval($opportunity);
    }

    return 0;
}

// ========== ПЛОЩАДЬ ==========
function getTotalArea($deal) {
    $commercialType = getCommercialType($deal);
    if ($commercialType == 'land') {
        $area = getFieldValue($deal, 'UF_CRM_1751521698', '');
    } 
    else {
        $area = getFieldValue($deal, 'UF_CRM_1751521745', '');
    }
    
    return (!empty($area) && is_numeric($area) && $area > 0) ? floatval($area) : 0;
}

function getPlotArea($deal) {
    $area = getFieldValue($deal, 'UF_CRM_1751521698', '');
    return (!empty($area) && is_numeric($area) && $area > 0) ? floatval($area) : 0;
}

function getHouseArea($deal) {
    $area = getFieldValue($deal, 'UF_CRM_1751964284577', '');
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

function getHaggleValue($deal) {
    $haggle = getFieldValue($deal, 'UF_CRM_1751523209', '');
    if (empty($haggle)) return null;
    return getBooleanValue($haggle);
}

function getVideoReview($deal) {
    $videoUrl = getFieldValue($deal, 'UF_CRM_1755686644', '');
    
    if (!empty($videoUrl) && filter_var($videoUrl, FILTER_VALIDATE_URL)) {
        return $videoUrl;
    }
    
    return '';
}

function getShowByVideoCallBoolean($deal){
    $show_by_video_call = getFieldValue($deal, 'UF_CRM_1762343493', '');
    
    if ($show_by_video_call == '1619') {
        return 'да';
    } elseif ($show_by_video_call == '1621') {
        return 'нет';
    }
    
    return 'нет';
}

function getDescription($deal) {
    $description = getFieldValue($deal, 'UF_CRM_1751523616', '');
    if (empty($description)) {
        $description = getFieldValue($deal, 'TITLE', 'Коммерческая недвижимость');
        if(empty($description)){
            $description = 'Коммерческая недвижимость';
        }  
    }

    if (mb_strlen($description) > 1000) {
        $description = mb_substr($description, 0, 997) . '...';
    }
    
    $description = "№" . getFieldValue($deal, 'ID', '') . " " . $description;

    return $description;
}

function getCadastralNumber($deal) {
    $commercialType = getCommercialType($deal);
    
    if ($commercialType == 'land') {
        $cadastral = getFieldValue($deal, 'UF_CRM_1759148081', '');
    } else {

        $cadastral = getFieldValue($deal, 'UF_CRM_1762344128', '');
    }
    
    if (!empty($cadastral)) {
        return preg_replace('/[^0-9:]/', '', $cadastral);
    }
    
    return null;
}

// ========== ТИП СДЕЛКИ ==========
function getDealType($deal) {
    return 'продажа';
}

// ========== КЛАСС ОФИСА ==========
function getOfficeClass($deal) {
    $officeClass = getFieldValue($deal, 'UF_CRM_1762522717', '');
    
    $classMapping = [
        '1651' => 'A',
        '1653' => 'A+',
        '1655' => 'B',
        '1657' => 'B',
        '1659' => 'B+',
        '1661' => 'C'
    ];
    
    return isset($classMapping[$officeClass]) ? $classMapping[$officeClass] : '';
}

// ========== ТИП АРЕНДЫ ==========
function getDealStatus($deal) {
    $rentType = getFieldValue($deal, 'UF_CRM_1763039114', '');
    
    $rentMapping = [
        '1689' => 'direct rent',
        '1691' => 'subrent'
    ];
    
    return isset($rentMapping[$rentType]) ? $rentMapping[$rentType] : 'direct rent';
}

// ========== ПОЛУЧАЕМ СДЕЛКИ ==========
$dealsParams = [
    'filter' => [
        'CATEGORY_ID' => 69,
        '!STAGE_ID' => 'LOSE'
    ],
    'select' => [
        'ID', 'TITLE', 'STAGE_ID', 'CATEGORY_ID', 'OPPORTUNITY', 'ASSIGNED_BY_ID',
        
        // Основные поля
        'UF_CRM_1751525313', // Тип недвижимости
        'UF_CRM_1751523110', // Цена
        'UF_CRM_1751521745', // Площадь
        'UF_CRM_1751964284577', // Площадь дома
        'UF_CRM_1751523616', // Описание
        'UF_CRM_1751554338', // Фото
        'UF_CRM_1759939129747', // Адрес
        'UF_CRM_1751523209', // Торг
        'UF_CRM_1759148081',// Кадастровый номер
        'UF_CRM_1762344128',
        'UF_CRM_1751521698', // Площадь участка
        'UF_CRM_1751522306', // Этаж
        'UF_CRM_1751522330', // Этажность
        'UF_CRM_1751522464', // Высота потолков
        'UF_CRM_1751523003', // Мебель
        'UF_CRM_1755686644', // Видео
        'UF_CRM_1755686836',// Год постройки
        'UF_CRM_1751521698',
        'UF_CRM_1751522910',
        
        // Поля для коммерческой недвижимости
        'UF_CRM_1751521671', // Тип ремонта
        'UF_CRM_1756121480', // Планировка
        'UF_CRM_1756121348369', // Вход
        'UF_CRM_1756121392241', // Тип окон
        'UF_CRM_1755516678907', // Вид из окна
        'UF_CRM_1756122250407', // Тип здания
        'UF_CRM_1756122396875', // Назначение
        'UF_CRM_1761832404', // Доступ
        'UF_CRM_1756122333276', // Кондиционирование
        'UF_CRM_1756122307056', // Вентиляция
        'UF_CRM_1755687002', // Отопление
        'UF_CRM_1755688569', // Электричество
        'UF_CRM_1755687381', // Водоснабжение
        'UF_CRM_1755687287', // Канализация
        'UF_CRM_1762343940', // Интернет
        'UF_CRM_1756122373169', // Пожарная сигнализация
        
        // Поля для земли
        'UF_CRM_1756122434291', // Тип участка
        'UF_CRM_1761996535', // Статус земли
        'UF_CRM_1761996872', // Разрешенное использование
        'UF_CRM_1762001195', // Водоснабжение для земли
        'UF_CRM_1762001122', // Тип канализации для земли
        'UF_CRM_1762001037', // Канализация для земли
        'UF_CRM_1762000850', // Газоснабжение для земли
        'UF_CRM_1762000547', // Электричество для земли
        
        // Поля для гаражей
        'UF_CRM_1761312547', // Тип гаража
        'UF_CRM_1762338485', // Название ГСК
        'UF_CRM_1762517314', // Расположение
        'UF_CRM_1761312900', // Материал (старое поле)
        'UF_CRM_1762338770', // Материал стен
        'UF_CRM_1761313803', // Инфраструктура
        'UF_CRM_1762343493', // Показ по видеосвязи
        'UF_CRM_1755517959752', // Количество лифтов
        'UF_CRM_1761312610', // Тип строения гаража
        'UF_CRM_1761312682',
        // Новые поля
        'UF_CRM_1756122509790', // Тип сделки
        'UF_CRM_1762522717', // Класс офиса
        'UF_CRM_1763039114', // Тип аренды
        'UF_CRM_1761833496', // Назначение (purpose)
        'UF_CRM_1762000596', // Мощность (electric capacity)
    ],
    'order' => ['ID' => 'DESC'],
    'start' => -1
];

$dealsData = makeBitrixRequest('crm.deal.list', $dealsParams);

// ========== ВЫВОДИМ XML ==========
echo '<realty-feed xmlns="http://webmaster.yandex.ru/schemas/feed/realty/2010-06">' . "\n";
echo '  <generation-date>' . date('c') . '</generation-date>' . "\n";

if ($dealsData && isset($dealsData['result']) && !empty($dealsData['result'])) {
    foreach ($dealsData['result'] as $deal) {
        
        $commercialType = getCommercialType($deal);
        $address = getFieldValue($deal, 'UF_CRM_1759939129747', '');
        $cleanedAddress = cleanAddress($address);
        $coordinates = parseCoordinatesFromAddress($address);
        $localityName = getLocalityFromAddress($address);
        $price = getPrice($deal);
        $dealType = getDealType($deal);
        if ($price <= 0) {
            continue;
        }
        $requiredFields = [
            'address' => $cleanedAddress,
            'area' => getTotalArea($deal)
        ];
        
        $isValid = true;
        foreach ($requiredFields as $fieldName => $value) {
            if (empty($value)) {
                $isValid = false;
                break;
            }
        }
        
        if (!$isValid) {
            continue;
        }

        echo '  <offer internal-id="' . $deal['ID'] . '">' . "\n";
        echo '    <type>' . $dealType . '</type>' . "\n";
        
        // ========== PURPOSE ==========
        $purpose = getPurposeValue($deal);
        if (!empty($purpose)) {
            echo '    <purpose>' . $purpose . '</purpose>' . "\n";
        }
        
        // ========== ТИП СДЕЛКИ ДЛЯ АРЕНДЫ ==========
        if ($dealType == 'аренда') {
            echo '    <deal-status>' . getDealStatus($deal) . '</deal-status>' . "\n";
        }
        
        // ========== ОБРАБОТКА ГАРАЖЕЙ ==========
    if ($commercialType == 'garage') {
        echo '    <category>garage</category>' . "\n";
        echo '    <garage-type>' . getGarageType($deal) . '</garage-type>' . "\n";
    $ownershipType = getOwnershipType($deal);
    if ($ownershipType !== null) {
        echo '    <ownership-type>' . $ownershipType . '</ownership-type>' . "\n";
    }
        
        $garageName = getGarageName($deal);
        if (!empty($garageName)) {
            echo '    <garage-name>' . htmlspecialchars($garageName, ENT_XML1, 'UTF-8') . '</garage-name>' . "\n";
        }
        
        $parkingType = getParkingType($deal);
        if ($parkingType !== null) {
            echo '    <parking-type>' . $parkingType . '</parking-type>' . "\n";
        }
        
        $buildingType = getBuildingType($deal);
        if ($buildingType !== null) {
            echo '    <building-type>' . $buildingType . '</building-type>' . "\n";
        }
        
        
        $constructionYear = getConstructionYear($deal);
        if ($constructionYear !== null) {
            echo '    <built-year>' . $constructionYear . '</built-year>' . "\n";
        }
        
        $electricitySupplyGarage = getElectricitySupplyGarage($deal);
        if ($electricitySupplyGarage !== null) {
            echo '    <electricity-supply>' . $electricitySupplyGarage . '</electricity-supply>' . "\n";
        }
        
        $waterSupply = getWaterSupplyBoolean($deal);
        if ($waterSupply !== null) {
            echo '    <water-supply>' . $waterSupply . '</water-supply>' . "\n";
        }

        $sewerageSupply = getSewerageSupplyBoolean($deal);
        if ($sewerageSupply !== null) {
            echo '    <sewerage-supply>' . $sewerageSupply . '</sewerage-supply>' . "\n";
        }
        $fireAlarm = getFireAlarmBoolean($deal);
        if ($fireAlarm !== null) {
            echo '    <fire-alarm>' . $fireAlarm . '</fire-alarm>' . "\n";
        }
            
            // ИНФРАСТРУКТУРА ДЛЯ ГАРАЖЕЙ
            $infrastructureFeatures = getInfrastructureFeatures($deal);
            
            // Автомойка
            echo '    <car-wash>' . ($infrastructureFeatures['car-wash'] ?? 'нет') . '</car-wash>' . "\n";
            
            // Автомастерская
            echo '    <auto-repair>' . ($infrastructureFeatures['auto-repair'] ?? 'нет') . '</auto-repair>' . "\n";
            
            // Смотровая яма
            echo '    <inspection-pit>' . ($infrastructureFeatures['inspection-pit'] ?? 'нет') . '</inspection-pit>' . "\n";
            
            // Видеонаблюдение
            echo '    <cctv>' . ($infrastructureFeatures['cctv'] ?? 'нет') . '</cctv>' . "\n";
            
            // Охрана
            echo '    <security>' . ($infrastructureFeatures['security'] ?? 'нет') . '</security>' . "\n";
            
            // Автоматические ворота
            echo '    <automatic-gates>' . ($infrastructureFeatures['automatic-gates'] ?? 'нет') . '</automatic-gates>' . "\n";
            
            // Погреб
            echo '    <cellar>' . ($infrastructureFeatures['cellar'] ?? 'нет') . '</cellar>' . "\n";
            
            // Пропускная система
            echo '    <access-control-system>' . getAccessControlSystemBoolean($deal) . '</access-control-system>' . "\n";
            
        } else {
            // ========== КОММЕРЧЕСКАЯ НЕДВИЖИМОСТЬ ==========
            echo '    <category>commercial</category>' . "\n";
            echo '    <commercial-type>' . $commercialType . '</commercial-type>' . "\n";
            
            if ($commercialType != 'land') {
                echo '    <commercial-building-type>' . getCommercialBuildingType($deal) . '</commercial-building-type>' . "\n";
                
                $constructionYear = getConstructionYear($deal);
                if ($constructionYear !== null) {
                    echo '    <built-year>' . $constructionYear . '</built-year>' . "\n";
                }
                
                // КЛАСС ОФИСА (для офисов, свободного назначения и земли)
                if (in_array($commercialType, ['office', 'free purpose', 'land'])) {
                    $officeClass = getOfficeClass($deal);
                    if (!empty($officeClass)) {
                        echo '    <office-class>' . $officeClass . '</office-class>' . "\n";
                    }
                }
            }
            
            // ========== ОСНОВНЫЕ ХАРАКТЕРИСТИКИ ==========
            if ($commercialType != 'land') {
                $repairType = getRepairType($deal);
                echo '    <renovation>' . $repairType . '</renovation>' . "\n";

                $quality = getQuality($deal);
                echo '    <quality>' . $quality . '</quality>' . "\n";

                $ceilingHeight = getCeilingHeight($deal);
                echo '    <ceiling-height>' . $ceilingHeight . '</ceiling-height>' . "\n";

                // ЭТАЖИ
                if (in_array($commercialType, ['office', 'free purpose', 'legal address', 'retail', 'manufacturing', 'warehouse'])) {
                    echo '    <floor>' . getFloor($deal) . '</floor>' . "\n";
                    echo '    <floors-total>' . getTotalFloors($deal) . '</floors-total>' . "\n";
                }

                // ДОПОЛНИТЕЛЬНЫЕ ХАРАКТЕРИСТИКИ
                $openPlan = getOpenPlanBoolean($deal);
                echo '    <open-plan>' . $openPlan . '</open-plan>' . "\n";

                $entranceType = getEntranceType($deal);
                echo '    <entrance-type>' . $entranceType . '</entrance-type>' . "\n";

                $windowType = getWindowType($deal);
                echo '    <window-type>' . $windowType . '</window-type>' . "\n";

                $windowView = getWindowViewCorrected($deal);
                echo '    <window-view>' . $windowView . '</window-view>' . "\n";

                // ========== КОММУНИКАЦИИ ==========
                $waterSupply = getWaterSupplyBoolean($deal);
                if ($waterSupply !== null) {
                    echo '    <water-supply>' . $waterSupply . '</water-supply>' . "\n";
                }
                
                $sewerageSupply = getSewerageSupplyBoolean($deal);
                if ($sewerageSupply !== null) {
                    echo '    <sewerage-supply>' . $sewerageSupply . '</sewerage-supply>' . "\n";
                }
                
                $electricitySupply = getElectricitySupplyBoolean($deal);
                if ($electricitySupply !== null) {
                    echo '    <electricity-supply>' . $electricitySupply . '</electricity-supply>' . "\n";
                }
                
                $heatingSupply = getHeatingSupplyBoolean($deal);
                if ($heatingSupply !== null) {
                    echo '    <heating-supply>' . $heatingSupply . '</heating-supply>' . "\n";
                }
                
                $airConditioner = getAirConditionerBoolean($deal);
                if ($airConditioner !== null) {
                    echo '    <air-conditioner>' . $airConditioner . '</air-conditioner>' . "\n";
                }
                
                $ventilation = getVentilationBoolean($deal);
                if ($ventilation !== null) {
                    echo '    <ventilation>' . $ventilation . '</ventilation>' . "\n";
                }

                // ПОЖАРНАЯ СИГНАЛИЗАЦИЯ
                $fireAlarm = getFireAlarmBoolean($deal);
                if ($fireAlarm !== null) {
                    echo '    <fire-alarm>' . $fireAlarm . '</fire-alarm>' . "\n";
                }
                
                // ИНТЕРНЕТ
                $internet = getInternetBoolean($deal);
                if ($internet !== null) {
                    echo '    <internet>' . $internet . '</internet>' . "\n";
                }

                // ДОСТУП И ОХРАНА
                $accessControlSystem = getAccessControlSystemBoolean($deal);
                echo '    <access-control-system>' . $accessControlSystem . '</access-control-system>' . "\n";
                
                // ОХРАНА ТЕРРИТОРИИ
                $guardedBuilding = getGuardedBuildingBoolean($deal);
                echo '    <guarded-building>' . $guardedBuilding . '</guarded-building>' . "\n";
                
                // ОХРАНА (security)
                $security = checkInfrastructureField($deal, '1397');
                echo '    <security>' . $security . '</security>' . "\n";
                
                // ПАРКОВКА
                $parking = getParkingBoolean($deal);
                echo '    <parking>' . $parking . '</parking>' . "\n";
                
                // ЛИФТ
                $lift = getLiftBoolean($deal);
                echo '    <lift>' . $lift . '</lift>' . "\n";
            
                // МЕБЕЛЬ (для всего кроме земли и гаража)
                if ($commercialType != 'land' && $commercialType != 'garage') {
                    $roomFurniture = getRoomFurnitureBoolean($deal);
                    echo '    <room-furniture>' . $roomFurniture . '</room-furniture>' . "\n";
                }
                
                // ГАЗОСНАБЖЕНИЕ
                $gasSupply = getGasSupplyBoolean($deal);
                if ($gasSupply !== null) {
                    echo '    <gas-supply>' . $gasSupply . '</gas-supply>' . "\n";
                }
            }
            // ========== ОСОБЕННОСТИ ДЛЯ ЗЕМЛИ ==========
            if ($commercialType == 'land') {
                $plotType = getLandPlotType($deal);
                $description .= " Тип участка: " . $plotType . ".";
                
                $houseArea = getHouseArea($deal);
                if ($houseArea > 0) {
                    echo '    <house-area>' . $houseArea . '</house-area>' . "\n";
                }
                
                if ($houseArea > 0) {
                    $constructionYear = getConstructionYear($deal);
                    if ($constructionYear !== null) {
                        echo '    <built-year>' . $constructionYear . '</built-year>' . "\n";
                    }
                }
                
                // КОММУНИКАЦИИ ДЛЯ ЗЕМЛИ
                $waterSupply = getWaterSupplyBoolean($deal);
                if ($waterSupply !== null) {
                    echo '    <water-supply>' . $waterSupply . '</water-supply>' . "\n";
                }
                
                $sewerageSupply = getSewerageSupplyBoolean($deal);
                if ($sewerageSupply !== null) {
                    echo '    <sewerage-supply>' . $sewerageSupply . '</sewerage-supply>' . "\n";
                }
                
                $electricitySupply = getElectricitySupplyBoolean($deal);
                if ($electricitySupply !== null) {
                    echo '    <electricity-supply>' . $electricitySupply . '</electricity-supply>' . "\n";
                }
                
                $gasSupply = getGasSupplyBoolean($deal);
                if ($gasSupply !== null) {
                    echo '    <gas-supply>' . $gasSupply . '</gas-supply>' . "\n";
                }
            }
        }

        // ========== ELECTRIC CAPACITY (для всех типов) ==========
        $electricCapacity = getElectricCapacity($deal);
        if ($electricCapacity !== null) {
            echo '    <electric-capacity>' . $electricCapacity . '</electric-capacity>' . "\n";
        }

        // ========== ОБЩИЕ ПОЛЯ ДЛЯ ВСЕХ ==========
        echo '    <creation-date>' . date('c') . '</creation-date>' . "\n";

        // ЛОКАЦИЯ
        echo '    <location>' . "\n";
        echo '      <country>Россия</country>' . "\n";
        echo '      <locality-name>' . htmlspecialchars($localityName, ENT_XML1, 'UTF-8') . '</locality-name>' . "\n";

        if (!empty($cleanedAddress)) {
            echo '      <address>' . htmlspecialchars($cleanedAddress, ENT_XML1, 'UTF-8') . '</address>' . "\n";
        } else {
            echo '      <address>Москва</address>' . "\n";
        }

        echo '      <latitude>' . $coordinates['lat'] . '</latitude>' . "\n";
        echo '      <longitude>' . $coordinates['lng'] . '</longitude>' . "\n";
        echo '    </location>' . "\n";

        // ПРОДАВЕЦ 
        $assignedById = getFieldValue($deal, 'ASSIGNED_BY_ID', '');
        $agentPhoto = getAgentPhoto($assignedById);
        $agentName = getAgentName($assignedById);
        $agentPhone = getManagerPhone($assignedById);
        
        echo '    <sales-agent>' . "\n";
        echo '      <phone>' . htmlspecialchars($agentPhone, ENT_XML1, 'UTF-8') . '</phone>' . "\n";
        echo '      <whatsapp-phone>+79688448023</whatsapp-phone>' . "\n";
        echo '      <category>агентство</category>' . "\n";
        echo '      <organization>Зелёный Город</organization>' . "\n";
        echo '      <url>https://zelgorod.ru</url>' . "\n";
        echo '      <email>mail@zelgorod.ru</email>' . "\n";
        if (!empty($agentPhoto)) {
            echo '      <photo>' . htmlspecialchars($agentPhoto, ENT_XML1, 'UTF-8') . '</photo>' . "\n";
        }
        echo '      <name>' . htmlspecialchars($agentName, ENT_XML1, 'UTF-8') . '</name>' . "\n";
        echo '    </sales-agent>' . "\n";

        // ЦЕНА
        echo '    <price>' . "\n";
        echo '      <value>' . $price . '</value>' . "\n";
        echo '      <currency>RUB</currency>' . "\n";
        // ПЕРИОД ДЛЯ АРЕНДЫ
        if ($dealType == 'аренда') {
            echo '      <period>month</period>' . "\n";
        }

        echo '    </price>' . "\n";

        // ТОРГ
        $haggle = getHaggleValue($deal);
        if ($haggle !== null) {
            echo '    <haggle>' . $haggle . '</haggle>' . "\n";
        }

        // ОПИСАНИЕ
        $description = getDescription($deal);
        if (!empty($description)) {
            echo '    <description>' . htmlspecialchars($description, ENT_XML1, 'UTF-8') . '</description>' . "\n";
        } else {
            echo '    <description>Коммерческая недвижимость</description>' . "\n";
        }

        // ФОТО
        $photos = getPhotos($deal);
        if (!empty($photos)) {
            foreach ($photos as $photoUrl) {
                $correctedUrl = str_replace(['zs-cnn', 'zs-crm'], 'zg-crm', $photoUrl);
                echo '    <image>' . htmlspecialchars($correctedUrl, ENT_XML1, 'UTF-8') . '</image>' . "\n";
            }
        } else {
            echo '    <image>https://zelgorod.ru/images/commercial-default.jpg</image>' . "\n";
        }

// ВЫВОД ВИДЕО И ОНЛАЙН-ПОКАЗА
$videoReview = getVideoReview($deal);
$showByVideoCall = getShowByVideoCallBoolean($deal);

if (!empty($videoReview) || $showByVideoCall == 'да') {
    echo '    <video-review>' . "\n";
    
    if (!empty($videoReview)) {
        echo '      <youtube-video-review-url>' . htmlspecialchars($videoReview, ENT_XML1, 'UTF-8') . '</youtube-video-review-url>' . "\n";
    }
    
    echo '      <online-show>' . $showByVideoCall . '</online-show>' . "\n";
    
    echo '    </video-review>' . "\n";
}

        // ПЛОЩАДЬ
        $area = getTotalArea($deal);
        if ($area > 0) {
            echo '    <area>' . "\n";
            echo '      <value>' . $area . '</value>' . "\n";

            if ($commercialType == 'land') {
                if ($area >= 10000) {
                    echo '      <unit>hectare</unit>' . "\n";
                } else {
                    echo '      <unit>сотка</unit>' . "\n";
                }
            } else {
                echo '      <unit>кв. м</unit>' . "\n";
            }

            echo '    </area>' . "\n";
        }

        // КАДАСТРОВЫЙ НОМЕР
        $cadastralNumber = getCadastralNumber($deal);
        if (!empty($cadastralNumber)) {
            echo '    <cadastral-number>' . $cadastralNumber . '</cadastral-number>' . "\n";
        }

        echo '  </offer>' . "\n";
    }
}

echo '</realty-feed>';