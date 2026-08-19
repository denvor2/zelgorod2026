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

function outputEngineeringCommunications($deal) {
    $waterField = getFieldValue($deal, 'UF_CRM_1755687381', '');
    if ($waterField && $waterField != '431' && $waterField != 'нет') {
        echo '    <HasWater>да</HasWater>' . "\n";
    }
    $heatingField = getFieldValue($deal, 'UF_CRM_1755687002', '');
    if ($heatingField && $heatingField != '327' && $heatingField != 'нет') {
        echo '    <HasHeating>да</HasHeating>' . "\n";
    }
    $fireSystem = getFieldValue($deal, 'UF_CRM_1756122373169', '');
    if ($fireSystem && $fireSystem != '959' && $fireSystem != 'нет') {
        echo '    <HasExtinguishingSystem>да</HasExtinguishingSystem>' . "\n";
    }
    $sewerageField = getFieldValue($deal, 'UF_CRM_1755687287', '');
    if ($sewerageField && $sewerageField != 'нет') {
        echo '    <HasSewerage>да</HasSewerage>' . "\n";
    }
    $electricityField = getFieldValue($deal, 'UF_CRM_1755688569', '');
    if ($electricityField && $electricityField != '431' && $electricityField != 'нет') {
        echo '    <HasElectricity>да</HasElectricity>' . "\n";
    }
    $hasConditioner = getHasConditioner($deal);
    if ($hasConditioner) {
        echo '    <HasConditioning>да</HasConditioning>' . "\n";
    }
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

function parseCoordinatesFromYandexAddress($address) {
    $lat = 55.7558; $lng = 37.6173;
    if (empty($address)) return ['lat' => $lat, 'lng' => $lng];
    if (preg_match('/"coord":\[([\d.]+),([\d.]+)\]/', $address, $matches)) {
        if (isset($matches[1]) && isset($matches[2])) {
            return ['lat' => floatval($matches[1]), 'lng' => floatval($matches[2])];
        }
    }
    return ['lat' => $lat, 'lng' => $lng];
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

function getCianCommercialCategory($deal) {
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');

    $categoryMapping = [
        '1029' => 'garageSale',
        '1031' => 'businessSale',  
        '1033' => 'buildingSale', 
        '1035' => 'commercialLandSale',          
        '1037' => 'officeSale',
        '1039' => 'freeAppointmentObjectSale', 
        '1041' => 'industrySale',
        '1043' => 'warehouseSale',
        '1045' => 'shoppingAreaSale',
        '439' => 'flatSale',  // Квартира
        '441' => 'roomSale',  // Комната
        '1019' => 'houseSale', // Дом
        '1021' => 'houseSale', // Дача
        '1023' => 'landSale', // Участок
        '1025' => 'cottageSale', // Коттедж
        '1027' => 'townhouseSale', // Таунхаус
        '1029' => 'garageSale', // Гараж     
    ];

    return isset($categoryMapping[$realtyType]) ? $categoryMapping[$realtyType] : 'buildingSale';
}

function getCianResidentialCategory($deal) {
    $realtyTypeValue = getFieldValue($deal, 'UF_CRM_1751525313', '');

    $categoryMapping = [
        '439' => 'flatSale',  // Квартира
        '441' => 'roomSale',  // Комната
        '1019' => 'houseSale', // Дом
        '1021' => 'houseSale', // Дача
        '1023' => 'landSale', // Участок
        '1025' => 'cottageSale', // Коттедж
        '1027' => 'townhouseSale', // Таунхаус
        '1029' => 'garageSale', // Гараж
    ];

    if (is_numeric($realtyTypeValue) && isset($categoryMapping[$realtyTypeValue])) {
        return $categoryMapping[$realtyTypeValue];
    }

    return 'flatSale';
}

function getUniversalCadastralNumber($deal) {
    $feedType = $deal['FEED_TYPE'] ?? '';
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    if ($realtyType == '1023') { 
        $cadastral = getFieldValue($deal, 'UF_CRM_1759148081', '');
    } 
    elseif ($feedType === 'commercial') {
        $cadastral = getFieldValue($deal, 'UF_CRM_1762344128', '');
    } else {
        $cadastral = getFieldValue($deal, 'UF_CRM_1751521608', '');
    }
    
    if (is_array($cadastral)) {
        $cadastral = !empty($cadastral[0]) ? $cadastral[0] : '';
    }
    
    if (!empty($cadastral)) {
        return preg_replace('/[^0-9:]/', '', $cadastral);
    }
    
    return null;
}

function getCianSuburbanCategory($deal) {
    $propertyType = getPropertyType($deal);
    
    if ($propertyType === 'land') {
        return 'landSale';
    } else {
        return 'houseSale';
    }
}

function getBuildingType($deal) {
    $buildingType = getFieldValue($deal, 'UF_CRM_1756122250407', '');

    $buildingMapping = [
        '843' => 'administrativeBuilding',
        '845' => 'businessCenter',
        '847' => 'businessCenter',
        '849' => 'businessHouse',
        '851' => 'businessPark',
        '853' => 'businessQuarter',
        '855' => 'businessQuarter2',
        '857' => 'free',
        '859' => 'industrialComplex',
        '861' => 'industrialPark',
        '863' => 'industrialSite',
        '865' => 'industrialWarehouseComplex',
        '867' => 'logisticsCenter',
        '869' => 'logisticsComplex',
        '871' => 'logisticsPark',
        '873' => 'mansion',
        '875' => 'manufactureBuilding',
        '877' => 'manufacturingFacility',
        '879' => 'modular',
        '881' => 'multifunctionalComplex',
        '883' => 'officeAndHotelComplex',
        '885' => 'officeAndResidentialComplex',
        '887' => 'officeAndWarehouse',
        '889' => 'officeAndWarehouseComplex',
        '891' => 'officeBuilding',
        '893' => 'officeCenter',
        '895' => 'officeComplex',
        '897' => 'officeIndustrialComplex',
        '899' => 'officeQuarter',
        '901' => 'old',
        '903' => 'other',
        '905' => 'outlet',
        '907' => 'propertyComplex',
        '909' => 'residentialComplex',
        '911' => 'residentialHouse',
        '913' => 'shoppingAndBusinessComplex',
        '915' => 'shoppingAndCommunityCenter',
        '917' => 'shoppingAndEntertainmentCenter',
        '919' => 'shoppingAndWarehouseComplex',
        '921' => 'shoppingCenter',
        '923' => 'shoppingComplex',
        '925' => 'specializedShoppingCenter',
        '927' => 'standaloneBuilding',
        '929' => 'technopark',
        '931' => 'tradeAndExhibitionComplex',
        '933' => 'tradingHouse',
        '935' => 'tradingOfficeComplex',
        '937' => 'warehouse',
        '939' => 'warehouseComplex'
    ];

    return isset($buildingMapping[$buildingType]) ? $buildingMapping[$buildingType] : 'standaloneBuilding';
}

function getConditionType($deal) {
    $repairValue = getFieldValue($deal, 'UF_CRM_1751521671', '');
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    
    $mappingByRealtyType = [
        '439' => [
            '177' => 'cosmetic',
            '179' => 'euro',
            '153' => 'design',
            '151' => 'no',
            '175' => 'no',
            '173' => 'no',
            '471' => 'no',
            '1405' => 'cosmetic'
        ],
        '441' => [
            '177' => 'cosmetic',
            '179' => 'euro',
            '153' => 'design',
            '151' => 'no',
            '175' => 'no',
            '173' => 'no',
            '471' => 'no',
            '1405' => 'cosmetic'
        ],
        '1019' => [
            '177' => 'cosmetic',
            '179' => 'euro',
            '153' => 'design',
            '151' => 'no',
            '175' => 'no',
            '173' => 'no',
            '471' => 'no',
            '1405' => 'cosmetic'
        ],
        '1021' => [
            '177' => 'cosmetic',
            '179' => 'euro',
            '153' => 'design',
            '151' => 'no',
            '175' => 'no',
            '173' => 'no',
            '471' => 'no',
            '1405' => 'cosmetic'
        ],
        '1025' => [
            '177' => 'cosmetic',
            '179' => 'euro',
            '153' => 'design',
            '151' => 'no',
            '175' => 'no',
            '173' => 'no',
            '471' => 'no',
            '1405' => 'cosmetic'
        ],
        '1023' => [
            '177' => 'cosmetic',
            '179' => 'euro',
            '153' => 'design',
            '151' => 'no',
            '175' => 'no',
            '173' => 'no',
            '471' => 'no',
            '1405' => 'cosmetic'
        ],
        '1037' => [
            '177' => 'office',
            '179' => 'office',
            '153' => 'office',
            '151' => 'cosmeticRepairsRequired',
            '175' => 'majorRepairsRequired',
            '173' => 'finishing',
            '471' => 'majorRepairsRequired',
            '1405' => 'office'
        ],
        '1029' => [
            '177' => 'office',
            '179' => 'office',
            '153' => 'office',
            '151' => 'cosmeticRepairsRequired',
            '175' => 'majorRepairsRequired',
            '173' => 'finishing',
            '471' => 'majorRepairsRequired',
            '1405' => 'office'
        ],
        '1033' => [
            '177' => 'office',
            '179' => 'office',
            '153' => 'office',
            '151' => 'cosmeticRepairsRequired',
            '175' => 'majorRepairsRequired',
            '173' => 'finishing',
            '471' => 'majorRepairsRequired',
            '1405' => 'office'
        ],
        '1031' => [
            '177' => 'office',
            '179' => 'office',
            '153' => 'office',
            '151' => 'cosmeticRepairsRequired',
            '175' => 'majorRepairsRequired',
            '173' => 'finishing',
            '471' => 'majorRepairsRequired',
            '1405' => 'office'
        ],
        '1035' => [
            '177' => 'office',
            '179' => 'office',
            '153' => 'office',
            '151' => 'cosmeticRepairsRequired',
            '175' => 'majorRepairsRequired',
            '173' => 'finishing',
            '471' => 'majorRepairsRequired',
            '1405' => 'office'
        ],
        '1039' => [
            '177' => 'office',
            '179' => 'office',
            '153' => 'office',
            '151' => 'cosmeticRepairsRequired',
            '175' => 'majorRepairsRequired',
            '173' => 'finishing',
            '471' => 'majorRepairsRequired',
            '1405' => 'office'
        ],
        '1041' => [
            '177' => 'office',
            '179' => 'office',
            '153' => 'office',
            '151' => 'cosmeticRepairsRequired',
            '175' => 'majorRepairsRequired',
            '173' => 'finishing',
            '471' => 'majorRepairsRequired',
            '1405' => 'office'
        ],
        '1043' => [
            '177' => 'office',
            '179' => 'office',
            '153' => 'office',
            '151' => 'cosmeticRepairsRequired',
            '175' => 'majorRepairsRequired',
            '173' => 'finishing',
            '471' => 'majorRepairsRequired',
            '1405' => 'office'
        ],
        '1045' => [
            '177' => 'office',
            '179' => 'office',
            '153' => 'design',
            '151' => 'cosmeticRepairsRequired',
            '175' => 'majorRepairsRequired',
            '173' => 'finishing',
            '471' => 'majorRepairsRequired',
            '1405' => 'office'
        ]
    ];

    if (isset($mappingByRealtyType[$realtyType])) {
        $mapping = $mappingByRealtyType[$realtyType];
    } else {
        $mapping = [
            '177' => 'office',
            '179' => 'office',
            '153' => 'design',
            '151' => 'cosmeticRepairsRequired',
            '175' => 'majorRepairsRequired',
            '173' => 'finishing',
            '471' => 'majorRepairsRequired',
            '1405' => 'office'
        ];
    }
    
    return isset($mapping[$repairValue]) ? $mapping[$repairValue] : 'office';
}

function getLayout($deal) {
    $layoutValue = getFieldValue($deal, 'UF_CRM_1756121480', '');
    $layoutMapping = [
        '803' => 'cabinet',
        '805' => 'corridorplan',
        '807' => 'mixed',
        '809' => 'openSpace'
    ];
    return isset($layoutMapping[$layoutValue]) ? $layoutMapping[$layoutValue] : null;
}

function getInputType($deal) {
    $entranceValue = getFieldValue($deal, 'UF_CRM_1756121348369', '');
    $entranceMapping = [
        '811' => 'commonFromStreet',
        '813' => 'commonFromYard',
        '815' => 'separateFromStreet',
        '817' => 'separateFromYard'
    ];
    return isset($entranceMapping[$entranceValue]) ? $entranceMapping[$entranceValue] : 'commonFromStreet';
}
function getGarageType($deal) {
    $garageType = getFieldValue($deal, 'UF_CRM_1761312547', '');
    $mapping = [
        '1341' => 'box',
        '1343' => 'garage',
        '1345' => 'parkingPlace'
    ];
    return isset($mapping[$garageType]) ? $mapping[$garageType] : 'garage';
}

function getGarageStatus($deal) {
    $garageStatus = getFieldValue($deal, 'UF_CRM_1761312682', '');
    
    $mapping = [
        '1359' => 'byProxy',       
        '1361' => 'cooperative', 
        '1363' => 'ownership'      
    ];
    
    return isset($mapping[$garageStatus]) ? $mapping[$garageStatus] : 'ownership';
}

function getGarageMaterial($deal) {
    $oldMaterial = getFieldValue($deal, 'UF_CRM_1762338770', '');
    
    if (empty($oldMaterial)) {
        return null; 
    }
    
    $oldMapping = [
        '1613' => 'brick',
        '1615' => 'brick',
        '1617' => 'metal'
    ];
    
    if (isset($oldMapping[$oldMaterial])) {
        return $oldMapping[$oldMaterial];
    }
    
    return null;
}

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
            } elseif (is_numeric($item)) {
                $result[] = (string)$item;
            }
        }
        return $result;
    }
    
    return [];
}

function checkInfrastructureField($deal, $id) {
    $infrastructureIds = getInfrastructureArray($deal);
    
    foreach ($infrastructureIds as $item) {
        if ($item == $id) {
            return 'да';
        }
    }
    
    return 'нет';
}
function getHasPharmacy($deal) {
    return checkInfrastructureField($deal, '1491');
}

function getHasCafe($deal) {
    return checkInfrastructureField($deal, '1503');
}

function getHasRestaurant($deal) {
    return checkInfrastructureField($deal, '1501');
}

function getHasMinimarket($deal) {
    return checkInfrastructureField($deal, '1499');
}

function getHasFitnessCentre($deal) {
    return checkInfrastructureField($deal, '1497');
}

function getHasMedicalCenter($deal) {
    return checkInfrastructureField($deal, '1493');
}

function getHasHotel($deal) {
    return checkInfrastructureField($deal, '1489');
}

function getHasCanteen($deal) {
    return checkInfrastructureField($deal, '1487');
}

function getHasBuffet($deal) {
    return checkInfrastructureField($deal, '1485');
}
function getHasBeautyShop($deal) {
    return checkInfrastructureField($deal, '1495'); // Автомойка
}
function getHasCarWash($deal) {
    return checkInfrastructureField($deal, '1387'); // Автомойка
}

function getHasAutoRepair($deal) {
    return checkInfrastructureField($deal, '1389'); // Автомастерская
}

function getHasTireService($deal) {
    return checkInfrastructureField($deal, '1391'); // Шиномонтаж
}

function getHasPassSystem($deal) {
    return checkInfrastructureField($deal, '1401'); // Въезд по пропускам
}

function getHasInspectionPit($deal) {
    return checkInfrastructureField($deal, '1393'); // Смотровая яма
}

function getHasCctv($deal) {
    return checkInfrastructureField($deal, '1395'); // Видеонаблюдение
}

function getHasSecurity($deal) {
    return checkInfrastructureField($deal, '1397'); // Охрана
}

function getHasAutomaticGates($deal) {
    return checkInfrastructureField($deal, '1399'); // Автоматические ворота
}

function getHasCellarGarage($deal) {
    return checkInfrastructureField($deal, '1403'); // Погреб
}

function getHasElectricityGarage($deal) {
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

function getHasWaterGarage($deal) {
    $water = getFieldValue($deal, 'UF_CRM_1755687381', '');
    
    if (empty($water)) {
        return 'нет';
    }
    
    $positiveIds = ['359', '361', '363']; // borehole, central, well
    if (in_array($water, $positiveIds)) {
        return 'да';
    }
    
    return 'нет';
}

function getHasSewerageGarage($deal) {
    $sewerage = getFieldValue($deal, 'UF_CRM_1755687287', '');
    
    if (empty($sewerage)) {
        return 'нет';
    }
    
    $positiveIds = ['353', '355', '357']; // central, cesspool, septicTank
    if (in_array($sewerage, $positiveIds)) {
        return 'да';
    }
    
    return 'нет';
}

function getHasAccessControl($deal) {
    $access = getFieldValue($deal, 'UF_CRM_1761832404', '');
    
    if (empty($access)) {
        return 'free';
    }
    $mapping = [
        '1409' => 'passSystem',  // Контроль доступа: да
        '1407' => 'free'         // Контроль доступа: нет
    ];
    
    return $mapping[$access] ?? 'free';
}

function getHasHeatingGarage($deal) {
    $heating = getFieldValue($deal, 'UF_CRM_1755687002', '');
    
    if (empty($heating)) {
        return 'нет';
    }
    
    if ($heating == '327') {
        return 'нет';
    }
    
    return 'да';
}
function getHasExtinguishingSystemGarage($deal) {
    $fireSystem = getFieldValue($deal, 'UF_CRM_1756122373169', '');
    
    if (empty($fireSystem)) {
        return 'нет';
    }
    
    if ($fireSystem == '959') {
        return 'нет';
    }
    
    return 'да'; 
}
function getHasLightGarage($deal) {
    $fieldValue = $deal['UF_CRM_1762516317'] ?? null;
    
    if (empty($fieldValue)) {
        return 'нет'; 
    }
    
    if ($fieldValue == '1627') {
        return 'да';
    } elseif ($fieldValue == '1629') {
        return 'нет';
    }
    
    return 'нет'; 
}

function getLandPlotType($deal) {
    $plotType = getFieldValue($deal, 'UF_CRM_1756122434291', '');
    $plotMapping = [
        '971' => 'owned',
        '973' => 'rent'
    ];
    return isset($plotMapping[$plotType]) ? $plotMapping[$plotType] : 'owned';
}

function getLandStatus($deal) {
    $status = getFieldValue($deal, 'UF_CRM_1761996535', '');
    $statusMapping = [
        '1505' => 'forAgriculturalPurposes',
        '1507' => 'industryTransportCommunications',
        '1509' => 'settlements'
    ];
    return isset($statusMapping[$status]) ? $statusMapping[$status] : 'settlements';
}

function getPermittedUseType($deal) {
    $use = getFieldValue($deal, 'UF_CRM_1761996872', '');
    $useMapping = [
        '1515' => 'agricultural',
        '1517' => 'businessManagement',
        '1519' => 'commonUseArea',
        '1521' => 'highriseBuildings',
        '1523' => 'hotelAmenities',
        '1525' => 'individualHousingConstruction',
        '1527' => 'industry',
        '1529' => 'leisure',
        '1531' => 'lowriseHousing',
        '1533' => 'publicUseOfCapitalConstruction',
        '1535' => 'serviceVehicles',
        '1537' => 'shoppingCenters',
        '1539' => 'warehouses'
    ];
    return isset($useMapping[$use]) ? $useMapping[$use] : 'publicUseOfCapitalConstruction';
}

function getLandAreaUnit($area) {
    return ($area >= 10000) ? 'hectare' : 'sotka';
}

function getFurniturePresence($deal) {
    $furniture = getFieldValue($deal, 'UF_CRM_1751523003', '');
    return (!empty($furniture)) ? 'yes' : 'no';
}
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
function getBathroomsCount($deal) {
    $separateCount = getSeparateWcsCount($deal);
    $combinedCount = getCombinedWcsCount($deal);

    $totalBathrooms = $separateCount + $combinedCount;
    return $totalBathrooms > 0 ? $totalBathrooms : 1;
}

function getRoomsCount($deal) {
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
        '233' => 1, // Студия 
        '231' => 1, // Свободная планировка
    ];

    return isset($roomsMapping[$roomsValue]) ? $roomsMapping[$roomsValue] : 1;
}
function getLoggiasCount($deal) {
    $balconyValue = getFieldValue($deal, 'UF_CRM_1754914000616', '');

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
        '177' => 'cosmetic',     
        '179' => 'euro',       
        '153' => 'design',  
        '151' => 'cosmetic',     
        '175' => 'no',            
        '173' => 'no',           
        '471' => 'no'            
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

function getPropertyType($deal) {
    $propertyTypeId = getFieldValue($deal, 'UF_CRM_1751525313', '');
    if (is_array($propertyTypeId)) $propertyTypeId = !empty($propertyTypeId[0]) ? $propertyTypeId[0] : '';

    if (!empty($propertyTypeId)) {
        $typeMapping = [
            '1023' => 'land',
            '1019' => 'house',
            '1021' => 'house',
            '1025' => 'house'
        ];
        return $typeMapping[$propertyTypeId] ?? 'land';
    }

    $hasHouseFields = !empty(getFieldValue($deal, 'UF_CRM_1755596129919')) ||
        !empty(getFieldValue($deal, 'UF_CRM_1751964284577')) ||
        !empty(getFieldValue($deal, 'UF_CRM_1751522330'));
    return $hasHouseFields ? 'house' : 'land';
}

function getLandArea($deal) {
    $area = getFieldValue($deal, 'UF_CRM_1751521698', '');
    if (is_array($area)) $area = !empty($area[0]) ? $area[0] : '';
    if (!empty($area) && is_numeric($area)) {
        return floatval($area);
    }
    return null;
}

function getHouseArea($deal) {
    $area = getFieldValue($deal, 'UF_CRM_1751964284577', '');
    if (is_array($area)) $area = !empty($area[0]) ? $area[0] : '';
    if (!empty($area) && is_numeric($area)) {
        return floatval($area);
    }
    return null;
}

function getBuildYear($deal) {
    $year = getFieldValue($deal, 'UF_CRM_1755686836', '');
    if (is_array($year)) $year = !empty($year[0]) ? $year[0] : '';
    if (!empty($year) && is_numeric($year)) {
        return intval($year);
    }
    return null;
}

function getHouseRoomsCount($deal) {
    $roomsId = getFieldValue($deal, 'UF_CRM_1755596129919', '');
    if (is_array($roomsId)) $roomsId = !empty($roomsId[0]) ? $roomsId[0] : '';

    $roomsMapping = [
        '219' => 1,
        '221' => 2,
        '223' => 3,
        '225' => 4,
        '227' => 5,
        '229' => 6,
        '231' => 7,
        '233' => 9
    ];

    return $roomsMapping[$roomsId] ?? null;
}

function getFloorsCount($deal) {
    $floors = getFieldValue($deal, 'UF_CRM_1751522330', '');
    if (is_array($floors)) $floors = !empty($floors[0]) ? $floors[0] : '';
    if (!empty($floors) && is_numeric($floors)) {
        return intval($floors);
    }
    return null;
}

function getGasValue($deal) {
    $gasId = getFieldValue($deal, 'UF_CRM_1755687126', '');
    if (is_array($gasId)) $gasId = !empty($gasId[0]) ? $gasId[0] : '';

    $gasMapping = [
        '345' => 'border',
        '347' => 'gasBottle',
        '349' => 'gasHolder',
        '351' => 'main'
    ];

    return $gasMapping[$gasId] ?? null;
}

function getDrainageValue($deal) {
    $sewerageId = getFieldValue($deal, 'UF_CRM_1755687287', '');
    if (is_array($sewerageId)) $sewerageId = !empty($sewerageId[0]) ? $sewerageId[0] : '';

    $sewerageMapping = [
        '353' => 'central',
        '355' => 'cesspool',
        '357' => 'septicTank'
    ];

    return $sewerageMapping[$sewerageId] ?? null;
}

function getWcLocationType($deal) {
    $bathroomId = getFieldValue($deal, 'UF_CRM_1755688652', '');
    if (is_array($bathroomId)) {
        $bathroomId = !empty($bathroomId[0]) ? $bathroomId[0] : '';
    }
    $bathroomMapping = [
        '435' => 'indoors',   
        '437' => 'outdoors'  
    ];
    
    return isset($bathroomMapping[$bathroomId]) ? $bathroomMapping[$bathroomId] : null;
}

function getWaterValue($deal) {
    $waterId = getFieldValue($deal, 'UF_CRM_1755687381', '');
    if (is_array($waterId)) $waterId = !empty($waterId[0]) ? $waterId[0] : '';

    $waterMapping = [
        '359' => 'borehole',
        '361' => 'central',
        '363' => 'well'
    ];

    return $waterMapping[$waterId] ?? null;
}

function getHouseCondition($deal) {
    $conditionId = getFieldValue($deal, 'UF_CRM_1755687659', '');
    if (is_array($conditionId)) $conditionId = !empty($conditionId[0]) ? $conditionId[0] : '';

    $conditionMapping = [
        '397' => 'interiorDecorationRequired',
        '399' => 'majorRepairsRequired',
        '401' => 'ready',
        '403' => 'unfinished'
    ];

    return $conditionMapping[$conditionId] ?? 'ready';
}

function getWallsType($deal) {
    $wallsId = getFieldValue($deal, 'UF_CRM_1751522132', '');
    if (is_array($wallsId)) $wallsId = !empty($wallsId[0]) ? $wallsId[0] : '';

    $wallsMapping = [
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

    return $wallsMapping[$wallsId] ?? null;
}

function getHouseRepairType($deal) {
    $renovationId = getFieldValue($deal, 'UF_CRM_1751521671', '');
    if (is_array($renovationId)) $renovationId = !empty($renovationId[0]) ? $renovationId[0] : '';

    $renovationMapping = [
        '177' => 'cosmetic',
        '179' => 'euro',
        '153' => 'design',
        '151' => 'cosmetic',
        '175' => 'no',
        '173' => 'no',
        '471' => 'no'
    ];

    return $renovationMapping[$renovationId] ?? null;
}

function getHasCellar($deal) {
    return checkInfrastructureField($deal, '1403'); 
}

function getLandCategory($deal) {
    $categoryId = getFieldValue($deal, 'UF_CRM_1751522199', '');
    if (is_array($categoryId)) $categoryId = !empty($categoryId[0]) ? $categoryId[0] : '';

    $categoryMapping = [
        '405' => 'forAgriculturalPurposes',
        '407' => 'settlements',
        '409' => 'other'
    ];

    return $categoryMapping[$categoryId] ?? 'settlements';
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

function getPermittedLandUse($deal) {
    $useId = getFieldValue($deal, 'UF_CRM_1755687998', '');
    if (is_array($useId)) $useId = !empty($useId[0]) ? $useId[0] : '';

    $useMapping = [
        '415' => 'gardening',
        '417' => 'suburbanNonProfitPartnership',
        '419' => 'privateFarm',
        '421' => 'individualHousingConstruction',
        '423' => 'horticulture',
        '425' => 'farm',
        '427' => 'other'
    ];

    return $useMapping[$useId] ?? 'individualHousingConstruction';
}

function getIsLandWithContract($deal) {
    $contractId = getFieldValue($deal, 'UF_CRM_1755687596993', '');
    if (is_array($contractId)) $contractId = !empty($contractId[0]) ? $contractId[0] : '';
    return ($contractId === '411');
}

function getElectricityValue($deal) {
    $electricityId = getFieldValue($deal, 'UF_CRM_1755688569', '');
    if (is_array($electricityId)) $electricityId = !empty($electricityId[0]) ? $electricityId[0] : '';

    $electricityMapping = [
        '429' => true,
        '431' => false,
        '433' => true
    ];

    return $electricityMapping[$electricityId] ?? null;
}

function getHeatingValue($deal) {
    $heatingId = getFieldValue($deal, 'UF_CRM_1755687002', '');
    if (is_array($heatingId)) $heatingId = !empty($heatingId[0]) ? $heatingId[0] : '';

    $heatingMapping = [
        '327' => 'no',
        '329' => 'autonomousGas',
        '331' => 'centralCoal',
        '333' => 'centralGas',
        '335' => 'diesel',
        '337' => 'electric',
        '339' => 'fireplace',
        '341' => 'solidFuelBoiler',
        '343' => 'stove'
    ];

    return $heatingMapping[$heatingId] ?? null;
}

function getTransportValues($deal) {
    $transportIds = getFieldArray($deal, 'UF_CRM_1756125827503');
    if (empty($transportIds)) return [];

    $transportMapping = [
        '1013' => 'Асфальтированная дорога',
        '1015' => 'Остановка общественного транспорта',
        '1017' => 'Железнодорожная станция'
    ];

    $transportValues = [];
    foreach ($transportIds as $transportId) {
        if (isset($transportMapping[$transportId])) {
            $transportValues[] = $transportMapping[$transportId];
        }
    }

    return $transportValues;
}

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

function getPlotArea($deal) {
    $area = getFieldValue($deal, 'UF_CRM_1751521698', '');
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
    if (!empty($height) && is_numeric($height) && $height > 0) {
        return floatval($height);
    }
    return null; 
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

function getLandDescription($deal) {
    $customDescription = getFieldValue($deal, 'UF_CRM_1751523616', '');
    if (!empty($customDescription)) {
        $customDescription = str_replace(['[', ']'], '', $customDescription);
        return "ID {$deal['ID']}. " . $customDescription;
    }

    $title = getFieldValue($deal, 'TITLE', '');
    if (is_array($title)) $title = !empty($title[0]) ? $title[0] : '';

    if (empty($title)) {
        $title = 'Земельный участок';
    }

    $description = $title;
    $settlementName = getFieldValue($deal, 'UF_CRM_1755690810');
    if (!empty($settlementName)) $description .= " в поселке " . $settlementName;

    $landArea = getLandArea($deal);
    if ($landArea > 0) $description .= ", площадь " . $landArea . " сот.";

    $price = getPrice($deal);
    if ($price > 0) $description .= ", цена " . number_format($price, 0, '', ' ') . " руб.";

return "№{$deal['ID']}. " . $description . ". Звоните для подробной информации!";
}

function getHouseDescription($deal) {
    $customDescription = getFieldValue($deal, 'UF_CRM_1751523616', '');
    if (!empty($customDescription)) {
        $customDescription = str_replace(['[', ']'], '', $customDescription);
        return "ID {$deal['ID']}. " . $customDescription;
    }

    $title = getFieldValue($deal, 'TITLE', '');
    if (is_array($title)) $title = !empty($title[0]) ? $title[0] : '';

    if (empty($title)) {
        $title = 'Дом';
    }

    $description = $title;
    $settlementName = getFieldValue($deal, 'UF_CRM_1755690810');
    if (!empty($settlementName)) $description .= " в поселке " . $settlementName;

    $houseArea = getHouseArea($deal);
    if ($houseArea > 0) $description .= ", площадь дома " . $houseArea . " м²";

    $landArea = getLandArea($deal);
    if ($landArea > 0) $description .= ", участок " . $landArea . " сот.";

    $price = getPrice($deal);
    if ($price > 0) $description .= ", цена " . number_format($price, 0, '', ' ') . " руб.";

return "№{$deal['ID']}. " . $description . ". Звоните для подробной информации!";
}

function getCadastralNumber($deal) {
    $cadastral = getFieldValue($deal, 'UF_CRM_1751521608', '');
    if (is_array($cadastral)) $cadastral = !empty($cadastral[0]) ? $cadastral[0] : '';
    if (!empty($cadastral)) {
        return preg_replace('/[^0-9:]/', '', $cadastral);
    }
    return null;
}

function getHouseCadastralNumber($deal) {
    $cadastral = getFieldValue($deal, 'UF_CRM_1751521608', '');
    if (is_array($cadastral)) $cadastral = !empty($cadastral[0]) ? $cadastral[0] : '';
    return !empty($cadastral) ? $cadastral : null;
}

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
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    if (in_array($realtyType, ['439', '441'])) {
        return getBooleanFieldValue($deal, 'UF_CRM_1762853215');
    }
    return false;
}

function getHasFurniture($deal) {
    $feedType = $deal['FEED_TYPE'] ?? '';
    $category = '';

    if ($feedType === 'commercial') {
        $category = getCianCommercialCategory($deal);
        
        $excludedCategories = [
            'garageSale',       
            'officeSale',       
            'businessSale',        
            'freeAppointmentObjectSale', 
            'commercialLandSale',  
            'warehouseSale',    
            'shoppingAreaSale'     
        ];
        
        if (in_array($category, $excludedCategories)) {
            return false;
        }
    if (in_array($category, ['officeSale', 'businessSale', 'freeAppointmentObjectSale'])) {
        $layout = getLayout($deal);
        if ($layout !== null) {
            echo '      <Layout>' . $layout . '</Layout>' . "\n";
        }
    }
        return getBooleanFieldValue($deal, 'UF_CRM_1751523003');
    } elseif ($realtyType == '439' || $realtyType == '441' || $realtyType == '1019' || $realtyType == '1021' || $realtyType == '1025') {
        return getBooleanFieldValue($deal, 'UF_CRM_1751523003');
    } elseif ($feedType === 'suburban') {
        return getBooleanFieldValue($deal, 'UF_CRM_1751523003');
    }
    
    return false;
}

function getHasDishwasher($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751523018');
}

function getPetsAllowed($deal) {
    $feedType = $deal['FEED_TYPE'] ?? '';
    
    if ($feedType === 'commercial') {
        return false;
    }
    
    if ($feedType === 'suburban') {
        $propertyType = getPropertyType($deal);
        return ($propertyType === 'house') ? getBooleanFieldValue($deal, 'UF_CRM_1751523072') : false;
    }
    return getBooleanFieldValue($deal, 'UF_CRM_1751523072');
}

function getChildrenAllowed($deal) {
    $feedType = $deal['FEED_TYPE'] ?? '';
    
    if ($feedType === 'commercial') {
        return false; 
    }
    
    if ($feedType === 'suburban') {
        $propertyType = getPropertyType($deal);
        return ($propertyType === 'house') ? getBooleanFieldValue($deal, 'UF_CRM_1751523051') : false;
    }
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

function getPriceType($deal) {
    $category = getCianCommercialCategory($deal);
    if ($category === 'garageSale') {
        return 'perMonth';
    }
    
    $priceType = getFieldValue($deal, 'UF_CRM_1763036042', '');
    $priceTypeMapping = [
        '1677' => 'all',
        '1679' => 'hectare',
        '1681' => 'sotka',
        '1683' => 'squareMeter'
    ];
    
    return isset($priceTypeMapping[$priceType]) ? $priceTypeMapping[$priceType] : null;
}

function getPaymentPeriod($deal) {
    $paymentPeriod = getFieldValue($deal, 'UF_CRM_1763038981', '');
    $paymentPeriodMapping = [
        '1685' => 'annual',
        '1687' => 'monthly'
    ];
    return isset($paymentPeriodMapping[$paymentPeriod]) ? $paymentPeriodMapping[$paymentPeriod] : null;
}

function getVatType($deal) {
    $vatType = getFieldValue($deal, 'UF_CRM_1761832720', '');
    $vatTypeMapping = [
        '1411' => 'included',
        '1413' => 'usn'
    ];
    return isset($vatTypeMapping[$vatType]) ? $vatTypeMapping[$vatType] : null;
}

function getLeaseType($deal) {
    $leaseType = getFieldValue($deal, 'UF_CRM_1763039114', '');
    $leaseTypeMapping = [
        '1689' => 'direct',
        '1691' => 'sublease'
    ];
    return isset($leaseTypeMapping[$leaseType]) ? $leaseTypeMapping[$leaseType] : null;
}
function getGarageConstructionType($deal) {
    $garageType = getFieldValue($deal, 'UF_CRM_1761312610', '');
    
    $mapping = [
        '1347' => 'builtIn',   
        '1349' => 'capital',   
        '1351' => 'samostroy',  
        '1353' => 'shell'      
    ];
    
    return isset($mapping[$garageType]) ? $mapping[$garageType] : 'capital';
}

function getIncludedOptions($deal) {
    $includedOptions = getFieldValue($deal, 'UF_CRM_1763039295', '');
    if (is_array($includedOptions)) {
        $result = [];
        foreach ($includedOptions as $option) {
            if ($option == '1699') {
                return ['utilityCharges'];
            }
            if ($option == '1697') {
                $result[] = 'operationalCosts';
            }
        }
        return !empty($result) ? $result : null;
    }
    elseif (is_string($includedOptions) && $includedOptions == '1699') {
        return ['utilityCharges'];
    }
    elseif ($includedOptions == 1699) {
        return ['utilityCharges'];
    }
    
    return null;
}
function getOperationalCostsIncluded($deal) {
    $includedOptions = getIncludedOptions($deal);
    
    if ($includedOptions !== null) {
        return in_array('operationalCosts', $includedOptions);
    }
    
    return false;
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

function getMinLeaseTerm($deal) {
    $minLeaseTerm = getFieldValue($deal, 'UF_CRM_1763039401', '');
    return (!empty($minLeaseTerm) && is_numeric($minLeaseTerm) && $minLeaseTerm > 0) ? intval($minLeaseTerm) : null;
}

function getHasGracePeriod($deal) {
    $hasGracePeriod = getFieldValue($deal, 'UF_CRM_1763039492', '');
    $value = mb_strtolower(trim($hasGracePeriod));
    if ($value === 'да' || $value === 'yes' || $value === 'true' || $value === '1') {
        return 'true';
    }
    
    return 'false';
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

function getPrepayMonths($deal) {
    $prepay = getFieldValue($deal, 'UF_CRM_1762850323', '');
    if (is_array($prepay)) $prepay = !empty($prepay[0]) ? $prepay[0] : '';
    return (!empty($prepay) && is_numeric($prepay) && $prepay > 0) ? intval($prepay) : null;
}

function getRoomArea($deal) {
    $roomArea = getFieldValue($deal, 'UF_CRM_1773317111', '');
    if (is_array($roomArea)) $roomArea = !empty($roomArea[0]) ? $roomArea[0] : '';
    return (!empty($roomArea) && is_numeric($roomArea) && $roomArea > 0) ? floatval($roomArea) : null;
}
function getAgentEmail($managerId) {
    if (!$managerId) return 'mail@zelgorod.ru';
    
    $userData = makeBitrixRequest('user.get', [
        'ID' => $managerId,
        'SELECT' => ['EMAIL']
    ]);
    
    if ($userData && isset($userData['result'][0]['EMAIL']) && !empty($userData['result'][0]['EMAIL'])) {
        return $userData['result'][0]['EMAIL'];
    }
    
    return 'mail@zelgorod.ru';
}
function getIsLegalAddressProvided($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1756121411882', '');
    if ($value == '823') return true;
    if ($value == '825') return false;
    return false;
}

function getWaterPipesCount($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1756121512930', '');
    $mapping = [
        '835' => 1,
        '837' => 2,
        '839' => 3,
        '841' => 4
    ];
    return isset($mapping[$value]) ? $mapping[$value] : null;
}
function getLandPlotTypeForBuilding($deal) {
    $plotTypeValue = getFieldValue($deal, 'UF_CRM_1756122434291', '');
    if (empty($plotTypeValue)) {
        $plotTypeValue = getFieldValue($deal, 'UF_CRM_1762855333', '');
    }
    
    if (empty($plotTypeValue)) {
        $plotTypeValue = getFieldValue($deal, 'UF_CRM_1755687998', '');
    }
    
    $plotTypeMapping = [
        '971' => 'owned',  // В собственности
        '973' => 'rent',   // В аренде
        
        '1669' => 'owned', // fewMonths 
        '1671' => 'owned', // longTerm
        
        '415' => 'owned',  // gardening
        '417' => 'owned',  // suburbanNonProfitPartnership
        '419' => 'owned',  // privateFarm
        '421' => 'owned',  // individualHousingConstruction
        '423' => 'owned',  // horticulture
        '425' => 'owned',  // farm
        '427' => 'owned'   // other
    ];
    
    return isset($plotTypeMapping[$plotTypeValue]) ? $plotTypeMapping[$plotTypeValue] : 'owned';
}
function getMaterialType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1751522132', '');
    $mapping = [
        '365' => 'aerocreteBlock',
        '367' => 'aerocreteBlock',
        '369' => 'boards',
        '371' => 'brick',
        '373' => 'aerocreteBlock',
        '375' => 'foamConcreteBlock',
        '377' => 'gasSilicateBlock',
        '379' => 'wood',
        '381' => 'wireframe',
        '383' => 'monolith',
        '385' => 'brick',
        '387' => 'wireframe',
        '389' => 'gasSilicateBlock',
        '391' => 'wood',
        '393' => 'wireframe',
        '395' => 'wood',
        '1707' => 'wireframe',
        '1709' => 'stalin',
        '1711' => 'monolith',
        '1721' => 'old',
        '1723' => 'wireframe',
    ];
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getHeatingType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1755687002', '');
    $mapping = [
        '327' => 'no',
        '329' => 'autonomous',
        '331' => 'central',
        '333' => 'central',
        '335' => 'autonomous',
        '337' => 'autonomous',
        '339' => 'autonomous',
        '341' => 'autonomous',
        '343' => 'autonomous'
    ];
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getParkingType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762517314', '');
    if (empty($value) || $value == '1663') return null;
    
    $mapping = [
        '1631' => 'ground',
        '1633' => 'multilevel',
        '1635' => 'open',
        '1637' => 'roof',
        '1639' => 'underground'
    ];
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getClassType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762522717', '');
    $mapping = [
        '1651' => 'a',
        '1653' => 'aPlus',
        '1655' => 'b',
        '1657' => 'bMinus',
        '1659' => 'bPlus',
        '1661' => 'c'
    ];
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getVentilationType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1756122307056', '');
    $mapping = [
        '941' => 'forced',
        '943' => 'natural',
        '945' => 'no'
    ];
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getConditioningType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1756122333276', '');
    $mapping = [
        '947' => 'central',
        '949' => 'local',
        '951' => 'no'
    ];
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getHasExtinguishingSystem($deal) {
    $fireSystem = getFieldValue($deal, 'UF_CRM_1756122373169', '');
    
    if (empty($fireSystem)) {
        return 'нет';
    }
    if ($fireSystem == '959') {
        return 'нет';
    }

    return 'да';
}

function getExtinguishingSystemType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1756122373169', '');
    if (empty($value)) return null;
    
    $mapping = [
        '953' => 'alarm',
        '955' => 'gas',
        '957' => 'hydrant',
        '959' => 'no',
        '961' => 'powder',
        '963' => 'sprinkler'
    ];
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getStatusType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1756122396875', '');
    $mapping = [
        '965' => 'operational',
        '967' => 'project',
        '969' => 'underConstruction'
    ];
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getHasShopWindows($deal) {
    $windowsValue = getFieldValue($deal, 'UF_CRM_1756121392241', '');
    return ($windowsValue == '819') ? true : false;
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

function getSpecialty($deal) {
    $value = $deal['UF_CRM_1761833496'] ?? null;
    
    if (empty($value)) {
        return [];
    }
    if (is_string($value)) {
        $ids = explode(',', $value);
        $ids = array_map('trim', $ids);
        $ids = array_filter($ids, function($id) {
            return !empty($id) && preg_match('/^\d+$/', $id);
        });
        return $ids;
    }
    if (is_array($value)) {
        $result = [];
        foreach ($value as $item) {
            if (is_numeric($item)) {
                $result[] = (string)$item;
            } elseif (is_string($item) && preg_match('/^\d+$/', trim($item))) {
                $result[] = trim($item);
            } elseif (is_array($item) && isset($item['id'])) {
                $result[] = (string)$item['id'];
            }
        }
        return $result;
    }
    
    return [];
}
function mapSpecialtyTypes($specialtyIds) {
    if (empty($specialtyIds)) {
        return ['types' => [], 'additional' => []];
    }
    
    $mainTypesMapping = [
        '1437' => 'office',                // Офис
        '1433' => 'tradingArea',           // Торговая площадь
        '1435' => 'production',            // Производство
        '1439' => 'hairdressingSalon',     // Парикмахерская
        '1441' => 'beautyShop',            // Салон красоты
        '1443' => 'cafe',                  // Кафе
        '1445' => 'restaurant',            // Ресторан
        '1447' => 'householdServices',     // Бытовые услуги
        '1449' => 'hotel',                 // Гостиница
        '1451' => 'medicalCenter',         // Медицинский центр
        '1453' => 'pharmacy',              // Аптека
        '1455' => 'foodStore',             // Продуктовый магазин
        '1457' => 'groceryStore',          // Бакалея
        '1459' => 'restaurant',            // Ресторан 
        '1461' => 'sauna',                 // Сауна
        '1463' => 'school',                // Школа
        '1465' => 'market',                // Рынок
        '1467' => 'dentistry',             // Стоматология
        '1469' => 'photoStudio',           // Фотостудия
        '1471' => 'spaSalon',              // Спа-салон
        '1473' => 'autoParts',             // Автозапчасти
        '1475' => 'foodStore',             // Продуктовый магазин 
        '1477' => 'antiCafe',              // Антикафе
        '1479' => 'householdAppliances',   // Бытовая техника
        '1481' => 'foodStore',             // Продуктовый магазин
        '1483' => 'onlineStore',           // Интернет-магазин
        '1623' => 'bank',                  // Банк
        '1625' => 'travelAgency',          // Турагентство
    ];
    $additionalTypesMapping = [
    ];
    
    $mainTypes = [];
    $additionalTypes = [];
    
    foreach ($specialtyIds as $id) {
        $idStr = (string)$id;
        
        if (isset($mainTypesMapping[$idStr])) {
            $mainTypes[] = $mainTypesMapping[$idStr];
        } elseif (isset($additionalTypesMapping[$idStr])) {
            $additionalTypes[] = $additionalTypesMapping[$idStr];
        }

    }

    $mainTypes = array_unique($mainTypes);
    $additionalTypes = array_unique($additionalTypes);
    
    return [
        'types' => $mainTypes,
        'additional' => $additionalTypes
    ];
}
function getShouldPublish($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1751525957', '');
    $positiveValues = ['да', 'yes', 'true', '1', '+', 'y', 'д'];
    $lowerValue = strtolower($value);
    
    return in_array($lowerValue, $positiveValues);
}
function getFeedType($categoryId) {
    $mapping = [
        69 => 'commercial', 
        1 => 'residential', 
        61 => 'suburban'   
    ];
    
    return $mapping[$categoryId] ?? 'commercial';
}

function getHouseLineType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762522549', '');
    if (empty($value)) {
        return null; 
    }
    
    $mapping = [
        '1645' => 'first',   
        '1649' => 'other',  
        '1647' => 'second'  
    ];
    
    return isset($mapping[$value]) ? $mapping[$value] : null;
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
function getAdjustedPriceAndPeriod($deal, $currentPrice) {
    $paymentPeriod = getFieldValue($deal, 'UF_CRM_1763038981', '');
    $totalArea = getTotalArea($deal);
    if (empty($totalArea) || $totalArea <= 0) {
        return ['price' => $currentPrice, 'period' => $paymentPeriod];
    }

    $periodMapping = [
        '1685' => '1685', 
        '1687' => '1685',
        '1703' => '1703', 
        '1705' => '1703', 
    ];
    
    if (isset($periodMapping[$paymentPeriod])) {
        $newPeriod = $periodMapping[$paymentPeriod];
        
        if ($paymentPeriod == '1687') { 
            $newPrice = $currentPrice * $totalArea;
            return ['price' => $newPrice, 'period' => $newPeriod];
        } elseif ($paymentPeriod == '1705') { 
            $newPrice = $currentPrice * $totalArea;
            return ['price' => $newPrice, 'period' => $newPeriod];
        }
    }
    
    return ['price' => $currentPrice, 'period' => $paymentPeriod];
}
function getLivingArea($deal) {
    $livingArea = getFieldValue($deal, 'UF_CRM_1751522391', '');
    if (is_array($livingArea)) $livingArea = !empty($livingArea[0]) ? $livingArea[0] : '';
    return (!empty($livingArea) && is_numeric($livingArea) && $livingArea > 0) ? floatval($livingArea) : null;
}
function getHeatingTypeForHouse($deal) {
    $heatingId = getFieldValue($deal, 'UF_CRM_1755687002', '');
    if (is_array($heatingId)) {
        $heatingId = !empty($heatingId[0]) ? $heatingId[0] : '';
    }

    $heatingMapping = [
        '327' => 'no',
        '329' => 'autonomousGas',
        '331' => 'centralCoal',
        '333' => 'centralGas',
        '335' => 'diesel',
        '337' => 'electric',
        '339' => 'fireplace',
        '341' => 'solidFuelBoiler',
        '343' => 'stove'
    ];

    return $heatingMapping[$heatingId] ?? 'no';
}
function getHasBathhouse($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1762868200');
}
function getHasGarage($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1762868252');
}
function getHasPool($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1762868303');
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
function getHasInternetBuilding($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751522910');
}
function getIsInHiddenBase($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1766594269', '');
    
    if (is_array($value)) {
        $value = !empty($value[0]) ? $value[0] : '';
    }
    
    $positiveValues = ['да', 'есть', 'yes', 'true', '1', '+', 'y', 'д'];
    
    if (in_array(strtolower($value), $positiveValues) || $value === '1615') {
        return 'true';
    }
    
    return 'false';
}
function getSecurityDeposit($deal) {
    $securityDeposit = getFieldValue($deal, 'UF_CRM_1763039576', '');
    if (is_array($securityDeposit)) {
        $securityDeposit = !empty($securityDeposit[0]) ? $securityDeposit[0] : '';
    }
    return (!empty($securityDeposit) && is_numeric($securityDeposit) && $securityDeposit > 0) ? floatval($securityDeposit) : null;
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
function getTenantsType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1768415229', '');
    $mapping = [
        '1713' => 'any',
        '1715' => 'family',
        '1717' => 'female',
        '1719' => 'male'
    ];
    return isset($mapping[$value]) ? $mapping[$value] : 'any';
}
function getHasDishwasherBool($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751523018');
}

function getHasWasherBool($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751522888');
}

function getMaterialTypeForFlat($deal) {
    $materialWalls = getFieldValue($deal, 'UF_CRM_1751522132', '');
    
    if (!empty($materialWalls)) {
        $mapping = [
            '365' => 'aerocreteBlock',
            '367' => 'aerocreteBlock',
            '369' => 'block',
            '371' => 'brick',
            '373' => 'aerocreteBlock',
            '375' => 'foamConcreteBlock',
            '377' => 'gasSilicateBlock',
            '379' => 'wood',
            '381' => 'wireframe',
            '383' => 'monolith',
            '385' => 'wireframe',
            '387' => 'panel',
            '389' => 'aerocreteBlock',
            '391' => 'wood',
            '393' => 'wireframe',
            '395' => 'wood',
            '1707' => 'panel',
            '1709' => 'stalin',
            '1711' => 'monolithBrick',
            '1721' => 'old',
            '1723' => 'block',
        ];
        
        return isset($mapping[$materialWalls]) ? $mapping[$materialWalls] : null;
    }
        $specialField = getFieldValue($deal, 'UF_CRM_1751521853', '');
        
        if (!empty($specialField)) {
            $specialMapping = [
            '253' => 'panel',
            '249' => 'monolithBrick',
            '237' => 'boards',
            '241' => 'brick',
            '257' => 'wireframe',
            '235' => 'aerocreteBlock',
            '239' => 'boards',
            '247' => 'monolith',
            '259' => 'wood',
            '243' => 'foamConcreteBlock',
            '245' => 'gasSilicateBlock',
            '251' => 'old',
            '255' => 'stalin',
            ];
            
            return isset($specialMapping[$specialField]) ? $specialMapping[$specialField] : null;
    }
    
    return null;
}
function getPromotionType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1756124608986', '');
    
    $mapping = [
        '1643' => 'noPromotion', 
        '1009' => 'premium',      
        '1011' => 'standard',   
        '1641' => 'top'          
    ];
    
    return isset($mapping[$value]) ? $mapping[$value] : 'noPromotion'; 
}
function getAdPlatforms($deal) {
    $fieldName = 'UF_CRM_1756122734986';
    
    if (!isset($deal[$fieldName])) {
        return [];
    }
    
    $value = $deal[$fieldName];
    
    if (is_array($value)) {
        $result = [];
        foreach ($value as $item) {
            if (is_numeric($item)) {
                $result[] = (string)$item;
            } elseif (is_string($item) && !empty(trim($item))) {
                $result[] = trim($item);
            }
        }
        return $result;
    }
    
    if (is_string($value)) {
        if (strpos($value, ',') !== false) {
            $items = explode(',', $value);
            $items = array_map('trim', $items);
            return array_filter($items, function($item) {
                return !empty($item);
            });
        }
        if (!empty(trim($value))) {
            return [trim($value)];
        }
    }
    
    if (is_numeric($value)) {
        return [(string)$value];
    }
    
    return [];
}
function mapSpecialtyIdToEnglish($id) {
    $mapping = [
        '1437' => 'office',
        '1433' => 'tradingArea',
        '1435' => 'production',
        '1439' => 'hairdressingSalon',
        '1441' => 'beautyShop',
        '1443' => 'cafe',
        '1445' => 'restaurant',
        '1447' => 'householdServices',
        '1449' => 'hotel',
        '1451' => 'medicalCenter',
        '1453' => 'pharmacy',
        '1455' => 'foodStore',
        '1457' => 'groceryStore',
        '1459' => 'restaurant',
        '1461' => 'sauna',
        '1463' => 'school',
        '1465' => 'market',
        '1467' => 'dentistry',
        '1469' => 'photoStudio',
        '1471' => 'spaSalon',
        '1473' => 'autoParts',
        '1475' => 'foodStore',
        '1477' => 'antiCafe',
        '1479' => 'householdAppliances',
        '1481' => 'foodStore',
        '1483' => 'onlineStore',
        '1623' => 'bank',
        '1625' => 'travelAgency',
    ];
    
    $idStr = (string)$id;
    return $mapping[$idStr] ?? null;
}
function getPossibleToChangeStatus($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1761997064', '');
    
    if (empty($value)) {
        return null;
    }
    
    $mapping = [
        '1541' => true,
        '1543' => false   
    ];
    
    if (isset($mapping[$value])) {
        return $mapping[$value];
    }
    $lowerValue = strtolower($value);
    $positiveValues = ['да', 'yes', 'true', '1', '+', 'y', 'д'];
    $negativeValues = ['нет', 'no', 'false', '0', '-', 'n', 'н'];
    
    if (in_array($lowerValue, $positiveValues)) {
        return true;
    }
    
    if (in_array($lowerValue, $negativeValues)) {
        return false;
    }
    
    return null;
}
function getPossibleToConnectElectricity($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762000547', '');
    return getBooleanFromCrmField($value);
}

function getPossibleToConnectGas($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762000892', '');
    return getBooleanFromCrmField($value);
}

function getPossibleToConnectDrainage($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762001073', '');
    return getBooleanFromCrmField($value);
}

function getPossibleToConnectWater($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762001222', '');
    return getBooleanFromCrmField($value);
}

function getBooleanFromCrmField($value) {
    if (empty($value)) {
        return null; 
    }
    
    if (is_array($value)) {
        $value = !empty($value[0]) ? $value[0] : '';
    }
    
    $lowerValue = strtolower(trim($value));
    $positiveValues = ['да', 'yes', 'true', '1', '+', 'y', 'д'];
    $negativeValues = ['нет', 'no', 'false', '0', '-', 'n', 'н'];
    
    if (in_array($lowerValue, $positiveValues)) {
        return true;
    }
    
    if (in_array($lowerValue, $negativeValues)) {
        return false;
    }
    
    return null;
}
function getPaymentPeriodFromValue($periodValue) {
    $paymentPeriodMapping = [
        '1685' => 'monthly',
        '1703' => 'annual'
    ];
    return isset($paymentPeriodMapping[$periodValue]) ? $paymentPeriodMapping[$periodValue] : null;
}
function getAgentFee($deal) {
    $agentFee = getFieldValue($deal, 'UF_CRM_1768586660', '');
    
    if (is_array($agentFee)) {
        $agentFee = !empty($agentFee[0]) ? $agentFee[0] : '';
    }
    
    if (!empty($agentFee) && is_numeric($agentFee) && $agentFee > 0) {
        return floatval($agentFee);
    }

    return null;
}
function getBuildingCadastralNumber($deal) {
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    
    if (in_array($realtyType, ['1019', '1021', '1025'])) {
        $cadastral = getFieldValue($deal, 'UF_CRM_1759148081', '');
        if (is_array($cadastral)) {
            $cadastral = !empty($cadastral[0]) ? $cadastral[0] : '';
        }
        if (!empty($cadastral)) {
            return preg_replace('/[^0-9:]/', '', $cadastral);
        }
    }
    return null;
}
function getHasEncumbrancesValue($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762000412', '');
    
    if (empty($value)) {
        return null; 
    }
    
    if (is_array($value)) {
        $value = !empty($value[0]) ? $value[0] : '';
    }

    $mapping = [
        '1545' => true,  
        '1547' => false, 
        'да' => true,
        'нет' => false,
        'yes' => true,
        'no' => false,
        'true' => true,
        'false' => false,
        '1' => true,
        '0' => false
    ];
    
    $lowerValue = strtolower(trim($value));
    if (isset($mapping[$value])) {
        return $mapping[$value];
    }

    if (isset($mapping[$lowerValue])) {
        return $mapping[$lowerValue];
    }

    return false;
}
function getDrivewayType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762001418', '');
    
    if (empty($value)) {
        return null;
    }
    
    $mapping = [
        '1603' => 'asphalt',   
        '1803' => 'no',  
        '1605' => 'ground'     
    ];
    
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getElectricityPower($deal) {
    $power = getFieldValue($deal, 'UF_CRM_1762000596', '');
    if (is_array($power)) $power = !empty($power[0]) ? $power[0] : '';
    return (!empty($power) && is_numeric($power) && $power > 0) ? intval($power) : null;
}


function getGasCapacity($deal) {
    $capacity = getFieldValue($deal, 'UF_CRM_1762000912', '');
    if (is_array($capacity)) $capacity = !empty($capacity[0]) ? $capacity[0] : '';
    return (!empty($capacity) && is_numeric($capacity) && $capacity > 0) ? intval($capacity) : null;
}


function getGasPressureType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762000966', '');
    $mapping = [
        '1563' => 'high',    // высокое
        '1565' => 'low',     // низкое
        '1567' => 'middle',  // среднее
    ];
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getDrainageCapacity($deal) {
    $capacity = getFieldValue($deal, 'UF_CRM_1762001089', '');
    if (is_array($capacity)) $capacity = !empty($capacity[0]) ? $capacity[0] : '';
    return (!empty($capacity) && is_numeric($capacity) && $capacity > 0) ? intval($capacity) : null;
}


function getDrainageType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762001122', '');
    $mapping = [
        '1579' => 'autonomous',  // автономная
        '1581' => 'central',     // центральная
    ];
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getWaterCapacity($deal) {
    $capacity = getFieldValue($deal, 'UF_CRM_1762001261', '');
    if (is_array($capacity)) $capacity = !empty($capacity[0]) ? $capacity[0] : '';
    return (!empty($capacity) && is_numeric($capacity) && $capacity > 0) ? intval($capacity) : null;
}

function getWaterType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762001367', '');
    $mapping = [
        '1593' => 'autonomous',        // автономное
        '1595' => 'central',           // центральное
        '1597' => 'pumpingStation',    // водонапорная станция
        '1599' => 'waterIntakeFacility', // водозаборный узел
        '1601' => 'waterTower',        // водонапорная башня
    ];
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getPossibleToConnect($value) {
    if (empty($value)) return null;
    
    if (is_array($value)) {
        $value = !empty($value[0]) ? $value[0] : '';
    }
    
    $positiveValues = ['1545', 'да', 'yes', 'true', '1', '+', 'д'];
    $negativeValues = ['1547', 'нет', 'no', 'false', '0', '-', 'н'];
    
    $lowerValue = strtolower($value);
    
    if (in_array($value, $positiveValues) || in_array($lowerValue, $positiveValues)) {
        return true;
    }
    
    if (in_array($value, $negativeValues) || in_array($lowerValue, $negativeValues)) {
        return false;
    }
    
    return null;
}
function getCianCategoryWithShare($deal) {
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    $share = getFieldValue($deal, 'UF_CRM_1755599251722', '');
    
    if (!empty($share) && $share != '' && $share != 'нет') {
        $categoryMapping = [
            '439' => 'flatShareSale',   // Квартира → доля квартиры
            '1019' => 'houseShareSale', // Дом → доля дома
            '1021' => 'houseShareSale', // Дача → доля дома
            '1025' => 'houseShareSale', // Коттедж → доля дома
        ];
        
        if (isset($categoryMapping[$realtyType])) {
            return $categoryMapping[$realtyType];
        }
    }

    return getCianResidentialCategory($deal);
}
function getElectricityLocationTypeFixed($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1755688569', '');
    
    if (empty($value)) return null;
    
    $mapping = [
        '433' => 'border',   // По границе
        '429' => 'location', // На участке
        '431' => 'no',       // Нет
    ];
    
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getElectricityPossibleToConnect($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762000547', '');
    
    if (empty($value)) return null;
    
    $mapping = [
        '1549' => true,  // да
        '1551' => false, // нет
    ];
    
    if (isset($mapping[$value])) {
        return $mapping[$value];
    }
    
    return getBooleanFromCrmField($value);
}

function getGasLocationTypeFixed($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762000850', '');
    
    if (empty($value)) return null;
    
    $mapping = [
        '1553' => 'border',   // По границе
        '1555' => 'location', // На участке
        '1557' => 'no',       // Нет
    ];
    
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getGasPossibleToConnect($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762000892', '');
    
    if (empty($value)) return null;
    
    $mapping = [
        '1559' => true,  // да
        '1561' => false, // нет
    ];
    
    if (isset($mapping[$value])) {
        return $mapping[$value];
    }
    
    return getBooleanFromCrmField($value);
}

function getDrainageLocationTypeFixed($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762001037', '');
    
    if (empty($value)) return null;
    
    $mapping = [
        '1569' => 'border',   // По границе
        '1571' => 'location', // На участке
        '1573' => 'no',       // Нет
    ];
    
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getDrainagePossibleToConnect($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762001073', '');
    
    if (empty($value)) return null;
    
    $mapping = [
        '1575' => true,  // да
        '1577' => false, // нет
    ];
    
    if (isset($mapping[$value])) {
        return $mapping[$value];
    }
    
    return getBooleanFromCrmField($value);
}

function getWaterLocationTypeFixed($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762001195', '');
    
    if (empty($value)) return null;
    
    $mapping = [
        '1583' => 'border',   // По границе
        '1585' => 'location', // На участке
        '1587' => 'no',       // Нет
    ];
    
    return isset($mapping[$value]) ? $mapping[$value] : null;
}

function getWaterPossibleToConnect($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762001222', '');
    
    if (empty($value)) return null;
    
    $mapping = [
        '1589' => true,  // да
        '1591' => false, // нет
    ];
    
    if (isset($mapping[$value])) {
        return $mapping[$value];
    }
    
    return getBooleanFromCrmField($value);
}

function getContractType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1756122509790', '');
    
    if (empty($value)) {
        return null;
    }
    
    $mapping = [
        '981' => 'leaseAssignment',  // Переуступка аренды
        '983' => 'sale',             // Продажа
    ];
    
    return isset($mapping[$value]) ? $mapping[$value] : null;
}
function getTotalWcsCount($deal) {
    $bathroomId = getFieldValue($deal, 'UF_CRM_1751523440', '');
    if (is_array($bathroomId)) {
        $bathroomId = !empty($bathroomId[0]) ? $bathroomId[0] : '';
    }
    
    $totalMapping = [
        '163' => 1,  
        '165' => 1,   
        '1331' => 2, 
        '1333' => 2,  
        '1335' => 2,  
        '1337' => 3,
        '1339' => 4 
    ];
    
    return isset($totalMapping[$bathroomId]) ? $totalMapping[$bathroomId] : 1;
}
function getIsLayoutApproved($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1770805840', '');
    
    if (empty($value)) {
        return false; 
    }
    
    $mapping = [
        '1805' => true, 
        '1807' => false, 
    ];
    
    if (isset($mapping[$value])) {
        return $mapping[$value];
    }
    
    $lowerValue = strtolower($value);
    $positiveValues = ['да', 'yes', 'true', '1', '+', 'y', 'д'];
    $negativeValues = ['нет', 'no', 'false', '0', '-', 'n', 'н'];
    
    if (in_array($lowerValue, $positiveValues)) {
        return true;
    }
    
    if (in_array($lowerValue, $negativeValues)) {
        return false;
    }
    
    return false; 
}
// ОСНОВНОЙ КОД
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<feed>' . "\n";
echo '  <feed_version>2</feed_version>' . "\n";

$categories = [1, 61, 69];
$allDeals = [];

foreach ($categories as $categoryId) {
    $dealsParams = [
        'filter' => [
            'CATEGORY_ID' => $categoryId,
              'STAGE_ID' => ['C1:PREPAYMENT_INVOICE', 'C61:PREPAYMENT_INVOIC', 'C69:PREPAYMENT_INVOIC']
        ],
        'select' => [
            'ID', 'TITLE', 'STAGE_ID', 'CATEGORY_ID', 'OPPORTUNITY', 'ASSIGNED_BY_ID',
            // Общие поля для всех типов
            'UF_CRM_1751525313', 'UF_CRM_1751523110', 'UF_CRM_1751521745',
            'UF_CRM_1751523616', 'UF_CRM_1751554338', 'UF_CRM_1759939129747',
            'UF_CRM_1751523209', 'UF_CRM_1751521608', 'UF_CRM_1751521698',
            'UF_CRM_1751522306', 'UF_CRM_1751522330', 'UF_CRM_1751522464',
            'UF_CRM_1751523003', 'UF_CRM_1755686644',
            // Поля для коммерческой аренды
            'UF_CRM_1751521671', 'UF_CRM_1756121480', 'UF_CRM_1756121348369',
            'UF_CRM_1756121392241', 'UF_CRM_1756121411882', 'UF_CRM_1756121512930',
            'UF_CRM_1756122250407', 'UF_CRM_1756122396875', 'UF_CRM_1761832404',
            'UF_CRM_1756122333276', 'UF_CRM_1756122307056', 'UF_CRM_1755687002',
            'UF_CRM_1755688569', 'UF_CRM_1756122434291', 'UF_CRM_1761996535', 
            'UF_CRM_1761996872', 'UF_CRM_1761312547', 'UF_CRM_1761312610',
            // Поля для жилой аренды
            'UF_CRM_1755596129919', 'UF_CRM_1751522418', 'UF_CRM_1754914000616',
            'UF_CRM_1751522391', 'UF_CRM_1755517959752', 'UF_CRM_PHONE',
            'UF_CRM_SECOND_PHONE', 'UF_CRM_SALE_TYPE', 'UF_CRM_1751523184',
            'UF_CRM_1755516678907', 'UF_CRM_1751523440', 'UF_CRM_1755599251722',
            'UF_CRM_1755518135713', // RoomType
            // Поля для загородной аренды
            'UF_CRM_1759148081', 'UF_CRM_1755690810', 'UF_CRM_1751523129',
            'UF_CRM_1751522199', 'UF_CRM_1755687998', 'UF_CRM_1755687596993',
            'UF_CRM_1755600351658', 'UF_CRM_1751964284577', 'UF_CRM_1755687126',
            'UF_CRM_1755687287', 'UF_CRM_1755688652', 'UF_CRM_1755687381',
            'UF_CRM_1755687659', 'UF_CRM_1751522132', 'UF_CRM_1755686836',
            'UF_CRM_1751521561', 'UF_CRM_1756125827503',
            // Новые общие поля
            'UF_CRM_1763036042', 'UF_CRM_1763038981', 'UF_CRM_1761832720',
            'UF_CRM_1763039114', 'UF_CRM_1763039295', 'UF_CRM_1762855333',
            'UF_CRM_1763039401', 'UF_CRM_1763039492',
            'UF_CRM_1751522910', 'UF_CRM_1751523089', 'UF_CRM_1751522831',
            'UF_CRM_1762853305', 'UF_CRM_1762853273', 'UF_CRM_1762853215',
            'UF_CRM_1751523018', 'UF_CRM_1751523072', 'UF_CRM_1751523051',
            'UF_CRM_1751522888', 'UF_CRM_1751522873',
            'UF_CRM_1762856055', 'UF_CRM_1762856577', 'UF_CRM_1773317111',
            'UF_CRM_1762850323', // PrepayMonths
            'UF_CRM_1763039576', // SecurityDeposit
            'UF_CRM_1751523153', // AgentBonus процент
            // Поля для инфраструктуры гаража
            'UF_CRM_1761313803', // Инфраструктура гаража
            'UF_CRM_1756122373169', // Пожарная сигнализация
            'UF_CRM_1762522717', // ClassType
            'UF_CRM_1762517314', // Parking
            'UF_CRM_1761833496',
            'UF_CRM_1761312682', // Specialty
            'UF_CRM_1762338770',
            'UF_CRM_1755686644', // Видео
            'UF_CRM_1762344128',
            'UF_CRM_1762516317',
            'UF_CRM_1762866871',
            'UF_CRM_1751525957',
            'UF_CRM_1762522549',
            'UF_CRM_1761312610',
            'UF_CRM_1762338485',
            'UF_CRM_1755596129919',
            'UF_CRM_1762856055',
            'UF_CRM_1755600351658',
            'UF_CRM_1762868200',
            'UF_CRM_1762868252',
            'UF_CRM_1762868303',
            'UF_CRM_1766594269',
            'UF_CRM_1751522857',
            'UF_CRM_1756124608986',
            'UF_CRM_1756121235',
            'UF_CRM_1768415229',
            'UF_CRM_1751525957',
            'UF_CRM_1756122734986',
            'UF_CRM_1768586660',
            'UF_CRM_1755599251722',
            'UF_CRM_1755599105625',
            'UF_CRM_1762000412',
            'UF_CRM_1762000412',
            'UF_CRM_1762001418',
            'UF_CRM_1762000596', 
            'UF_CRM_1756122509790',
            'UF_CRM_1751521853',
            'UF_CRM_1762000912', 
            'UF_CRM_1762000966',
            'UF_CRM_1762001089', 
            'UF_CRM_1762001122', 
            'UF_CRM_1762001261',
            'UF_CRM_1762001367', 
            'UF_CRM_1762001418',
            'UF_CRM_1762000850', 
            'UF_CRM_1762001037', 
            'UF_CRM_1762001195', 
            'UF_CRM_1755687126', 
            'UF_CRM_1755687287',
            'UF_CRM_1755687381',
            'UF_CRM_1770805840',
            'UF_CRM_1762000568', 
            'UF_CRM_1762000925', 
            'UF_CRM_1762001107', 
            'UF_CRM_1762001254',

            'UF_CRM_1761997064', // PossibleToChangeStatus
            'UF_CRM_1762000547', // возможно ли подключить электричество
            'UF_CRM_1762000892', // возможно ли подключить газ
            'UF_CRM_1762001073', // возможно ли подключить канализацию
            'UF_CRM_1762001222', // возможно ли подключить водоснабжение
        ],
        'order' => ['ID' => 'DESC']
    ];

    $dealsData = makeBitrixRequest('crm.deal.list', $dealsParams);
    
    if ($dealsData && isset($dealsData['result']) && !empty($dealsData['result'])) {
        foreach ($dealsData['result'] as $deal) {
            $deal['FEED_TYPE'] = getFeedType($categoryId);
            $allDeals[] = $deal;
        }
    }
}

if (!empty($allDeals)) {
    foreach ($allDeals as $deal) {
          $shouldPublishOnAds = getFieldValue($deal, 'UF_CRM_1751525957', '');
    $positiveValues = ['да', 'yes', 'true', '1', '+', 'y', 'д'];
    $lowerValue = strtolower($shouldPublishOnAds);
    
    if (!in_array($lowerValue, $positiveValues)) {
        continue;
    }
    
    $adPlatforms = getAdPlatforms($deal);
    $hasCian = in_array('985', $adPlatforms);
    
    if (!$hasCian) {
        continue;
    }
    
        $feedType = $deal['FEED_TYPE'];
        $address = getFieldValue($deal, 'UF_CRM_1759939129747', '');
        $cleanedAddress = cleanAddress($address);
        $coordinates = parseCoordinatesFromAddress($address);
        $price = getPrice($deal);
        $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');

        if ($price === null || $price <= 0) continue;

        echo '  <object>' . "\n";
      // Определяем категорию с учетом доли
$categoryOutput = '';
if ($feedType === 'commercial') {
    $categoryOutput = getCianCommercialCategory($deal);
} elseif ($feedType === 'residential') {
    $categoryOutput = getCianCategoryWithShare($deal);
} else {  // suburban
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    $share = getFieldValue($deal, 'UF_CRM_1755599251722', '');
    if (!empty($share) && $share != '' && $share != 'нет' && in_array($realtyType, ['1019', '1021', '1025'])) {
        $categoryOutput = 'houseShareSale';
    } else {
        $categoryOutput = getCianSuburbanCategory($deal);
    }
}
echo ' <Category>' . $categoryOutput . '</Category>' . "\n";
        echo '    <ExternalId>' . $deal['ID'] . '</ExternalId>' . "\n";
 if ($realtyType == '441') {
    echo '    <RoomsForSaleCount>1</RoomsForSaleCount>' . "\n";
}
    
    if ($realtyType == '439' || $realtyType == '441') { 
    $roomType = getRoomType($deal);
    if ($roomType !== null) {
        echo '    <RoomType>' . $roomType . '</RoomType>' . "\n";
    }}


        $description = '';
        if ($feedType === 'suburban') {
            $propertyType = getPropertyType($deal);
            if ($propertyType === 'land') {
                $description = getLandDescription($deal);
            } else {
                $description = getHouseDescription($deal);
            }
        } else {
            $description = getDescription($deal);
        }
        echo '    <Description>' . htmlspecialchars($description, ENT_XML1, 'UTF-8') . '</Description>' . "\n";

if ($realtyType == '439') { // Квартира
    $roomCount = getRoomsCount($deal);
    echo '    <FlatRoomsCount>' . $roomCount . '</FlatRoomsCount>' . "\n";
}
if ($realtyType == '441') { // Квартира
  $roomArea = getRoomArea($deal);
                if ($roomArea !== null) {
                    echo '    <RoomArea>' . $roomArea . '</RoomArea>' . "\n";
}}
        if (($realtyType == '1019' || $realtyType == '1021' || $realtyType == '1025')) {
            echo '    <BedsCount>' . getBedsCount($deal) . '</BedsCount>' . "\n";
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
        $buildingCadastralNumber = getBuildingCadastralNumber($deal);
if (!empty($buildingCadastralNumber)) {
    echo '    <BuildingCadastralNumber>' . $buildingCadastralNumber . '</BuildingCadastralNumber>' . "\n";
}
 // Телефоны
require_once('/var/www/sites/zelgorod.ru/frontend/web/zg-crm/phone_switch.php');
$managerId = getFieldValue($deal, 'ASSIGNED_BY_ID');
$correctPhone = getPhoneForFeed('cian', $managerId);
$cleanPhone = preg_replace('/[^0-9]/', '', $correctPhone);
$countryCode = '+7';
$number = substr($cleanPhone, 1);

echo '    <Phones>' . "\n";
echo '      <PhoneSchema>' . "\n";
echo '        <CountryCode>' . $countryCode . '</CountryCode>' . "\n";
echo '        <Number>' . $number . '</Number>' . "\n";
echo '      </PhoneSchema>' . "\n";
echo '    </Phones>' . "\n";
        if ($realtyType == '1019' || $realtyType == '1021' || $realtyType == '1025'|| $realtyType == '1023') {
    $settlementName = getFieldValue($deal, 'UF_CRM_1755690810');
    if (!empty($settlementName)) {
        echo '    <SettlementName>' . htmlspecialchars($settlementName, ENT_XML1, 'UTF-8') . '</SettlementName>' . "\n";
    }
}
if ($realtyType == '439') { // Квартира
    echo '    <IsApartments>' . getIsApartments($deal) . '</IsApartments>' . "\n";
}
if ($categoryOutput === 'flatShareSale') {
    echo '    <HasOwnershipRight>true</HasOwnershipRight>' . "\n";
     $isLayoutApproved = getIsLayoutApproved($deal);
    echo '    <IsLayoutApproved>' . ($isLayoutApproved ? 'true' : 'false') . '</IsLayoutApproved>' . "\n";
}
if ($realtyType == '441') { 
 echo '    <RoomsCount>' . getTotalRoomsForRoom($deal) . '</RoomsCount>' . "\n";
}

        $totalAreaValue = null;        
 if ($feedType === 'commercial') {
    $category = getCianCommercialCategory($deal);
    
    if ($category === 'garageSale') {
        echo '    <Garage>' . "\n";
        echo '      <Type>' . getGarageType($deal) . '</Type>' . "\n";
        echo '      <GarageType>' . getGarageConstructionType($deal) . '</GarageType>' . "\n";
 $garageMaterial = getGarageMaterial($deal);
    if ($garageMaterial !== null) {
        echo '      <Material>' . $garageMaterial . '</Material>' . "\n";
    }
        echo '      <Status>' . getGarageStatus($deal) . '</Status>' . "\n";
        echo '    </Garage>' . "\n";
    }
}

if ($feedType === 'suburban') {
    if (getPropertyType($deal) === 'house') {
        $totalAreaValue = getHouseArea($deal);
    } elseif (getPropertyType($deal) === 'land') {
        $totalAreaValue = null;
    }
} elseif ($feedType === 'residential') {
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    if (in_array($realtyType, ['439', '441'])) { // Квартира или комната
        $totalAreaValue = getTotalArea($deal);
    }
} elseif ($feedType === 'commercial') {
    // Для коммерческой недвижимости
    $category = getCianCommercialCategory($deal);
    if ($category !== 'buildingSale') {
        $totalAreaValue = getTotalArea($deal);
    }
}
if ($totalAreaValue !== null && $totalAreaValue > 0) {
    echo '    <TotalArea>' . $totalAreaValue . '</TotalArea>' . "\n";
}

$shouldOutputFloorNumber = true;

$category = '';
if ($feedType === 'commercial') {
    $category = getCianCommercialCategory($deal);
} elseif ($realtyType == '439' || $realtyType == '441' || $realtyType == '1019' || $realtyType == '1021' || $realtyType == '1025') {
    $category = getCianResidentialCategory($deal);
} elseif ($feedType === 'suburban') {
    $category = getCianSuburbanCategory($deal);
}

$noFloorNumberCategories = [
    'houseSale',       // Дома
    'houseSale',     // Дачи
    'landSale',        // Участки
    'townhouseSale',   // Таунхаусы
    'buildingSale',    // Здания (целые здания)
    'garageSale',      // Гаражи
    'commercialLandSale', // Коммерческие участки
];

$hasFloorNumberCategories = [
    // Жилая недвижимость
    'flatSale',        // Квартиры
    'roomSale',        // Комнаты
    'flatShareSale',
    'houseShareSale',
    // Коммерческая недвижимость
    'officeSale',      // Офисы
    'businessSale',    // Бизнес-центры
    'freeAppointmentObjectSale', // ПНС
    'warehouseSale',   // Склады
    'shoppingAreaSale', // Торговые площади
];

if (in_array($category, $noFloorNumberCategories)) {
    $shouldOutputFloorNumber = false;
}

if ($shouldOutputFloorNumber) {
    echo '    <FloorNumber>' . getFloor($deal) . '</FloorNumber>' . "\n";
}
$share = getFieldValue($deal, 'UF_CRM_1755599251722', '');
if (!empty($share)) {
    $shareMapping = [
        '265' => '1/2',
        '267' => '1/3', 
        '269' => '1/4',
        '271' => '1/5',
        '273' => '1/6',
        '275' => '1/7',
        '277' => '1/8', 
        '279' => '1/9',
        '281' => '1/10',
        '283' => '2/3',
        '285' => '3/4',
        '287' => '5/6', 
        '289' => '4/5',
    ];
    
    if (isset($shareMapping[$share])) {
        echo ' <ShareAmount>' . $shareMapping[$share] . '</ShareAmount>' . "\n";
    }
}
// Информация о субагенте
require_once('/var/www/sites/zelgorod.ru/frontend/web/zg-crm/phone_switch.php');
$managerId = getFieldValue($deal, 'ASSIGNED_BY_ID'); 
$correctPhone = getPhoneForFeed('cian', $managerId); 
$agentInfo = getAgentInfo($deal);
if ($agentInfo) {
    echo '    <SubAgent>' . "\n";
    $agentEmail = getAgentEmail($managerId);
    echo '      <Email>' . $agentEmail . '</Email>' . "\n";
    echo '      <phone>' . htmlspecialchars($correctPhone, ENT_XML1, 'UTF-8') . '</phone>' . "\n";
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
if ($feedType === 'suburban' && getPropertyType($deal) === 'house') {
    $bedroomsCount = getHouseRoomsCount($deal);
    if ($bedroomsCount !== null) {
        echo '    <BedroomsCount>' . $bedroomsCount . '</BedroomsCount>' . "\n";
    }
    $wcLocationType = getWcLocationType($deal);
    if ($wcLocationType !== null) {
        echo '    <WcLocationType>' . $wcLocationType . '</WcLocationType>' . "\n";
    }
}
if (in_array($realtyType, ['1019', '1021', '1025'])) {
    $totalWcs = getTotalWcsCount($deal);
    if ($totalWcs > 0) {
        echo '    <WcsCount>' . $totalWcs . '</WcsCount>' . "\n";
    }
}
        if ($feedType === 'residential') {
            $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
            if ($realtyType == '439') { // Квартира
                $livingArea = getFieldValue($deal, 'UF_CRM_1751522391', '');
                if (!empty($livingArea) && is_numeric($livingArea)) {
                    echo '    <LivingArea>' . floatval($livingArea) . '</LivingArea>' . "\n";
                }
                
                $kitchenArea = getFieldValue($deal, 'UF_CRM_1751522418', '');
                if (!empty($kitchenArea) && is_numeric($kitchenArea)) {
                    echo '    <KitchenArea>' . floatval($kitchenArea) . '</KitchenArea>' . "\n";
                }
            }
        }
if ($realtyType == '441') { 
 $kitchenArea = getKitchenAreaForRoom($deal);
        if ($kitchenArea !== null) {
            echo '    <KitchenArea>' . $kitchenArea . '</KitchenArea>' . "\n";
        }
}
if ($realtyType == '441') { 
$loggiasCount = getLoggiasCount($deal);
        if ($loggiasCount > 0) {
            echo '    <LoggiasCount>' . $loggiasCount . '</LoggiasCount>' . "\n";
        }
}
if ($realtyType == '439') { // Квартира
    $loggiasCount = getLoggiasCount($deal);
        if ($loggiasCount > 0) {
            echo '    <LoggiasCount>' . $loggiasCount . '</LoggiasCount>' . "\n";
        }
}

if ($feedType === 'commercial') {
    $category = getCianCommercialCategory($deal);
    if ($category === 'garageSale') {
        $hasLight = getHasLightGarage($deal);
        echo '    <HasLight>' . ($hasLight == 'да' ? 'true' : 'false') . '</HasLight>' . "\n";
        
        $hasElectricity = getHasElectricityGarage($deal);
        echo '    <HasElectricity>' . ($hasElectricity == 'да' ? 'true' : 'false') . '</HasElectricity>' . "\n";
        
        $hasHeating = getHasHeatingGarage($deal);
        echo '    <HasHeating>' . ($hasHeating == 'да' ? 'true' : 'false') . '</HasHeating>' . "\n";
        
        $hasWater = getHasWaterGarage($deal);
        echo '    <HasWater>' . ($hasWater == 'да' ? 'true' : 'false') . '</HasWater>' . "\n";
        
        $hasExtinguishingSystem = getHasExtinguishingSystemGarage($deal);
        echo '    <HasExtinguishingSystem>' . ($hasExtinguishingSystem == 'да' ? 'true' : 'false') . '</HasExtinguishingSystem>' . "\n";
    }
if (in_array($category, ['freeAppointmentObjectSale', 'shoppingAreaSale'])) {
    $specialtyIds = getSpecialty($deal);
    
    if (!empty($specialtyIds)) {
        echo '    <Specialty>' . "\n";
        
        echo '      <Types>' . "\n";
        $processedTypes = []; 
        
        foreach ($specialtyIds as $id) {
            $mappedValue = mapSpecialtyIdToEnglish($id);
            if ($mappedValue && !in_array($mappedValue, $processedTypes)) {
                echo '        <String>' . htmlspecialchars($mappedValue, ENT_XML1, 'UTF-8') . '</String>' . "\n";
                $processedTypes[] = $mappedValue;
            }
        }
        echo '      </Types>' . "\n";
        echo '    </Specialty>' . "\n";
    }
}
    if (in_array($category, ['officeSale', 'businessSale', 'freeAppointmentObjectSale', 'buildingSale'])) {
        $layout = getLayout($deal);
        if ($layout !== null) {
            echo '    <Layout>' . $layout . '</Layout>' . "\n";
        }
    }
    
    if (in_array($category, ['officeSale', 'businessSale', 'buildingSale'])) {
        $inputType = getInputType($deal);
        echo '    <InputType>' . $inputType . '</InputType>' . "\n";
    }
    
    if (in_array($category, ['officeSale', 'freeAppointmentObjectSale'])) {
        if ($category === 'officeSale') {
            echo '    <FurniturePresence>' . getFurniturePresence($deal) . '</FurniturePresence>' . "\n";
        }
    }
    
    if (in_array($category, ['freeAppointmentObjectSale'])) {
        echo '    <InputType>' . getInputType($deal) . '</InputType>' . "\n";
    }
    
    if (in_array($category, ['freeAppointmentObjectSale'])) {
        $hasShopWindows = getHasShopWindows($deal);
        echo '    <HasShopWindows>' . ($hasShopWindows ? 'true' : 'false') . '</HasShopWindows>' . "\n";
    }
    if (in_array($category, ['buildingSale', 'businessSale'])) {
        $hasFurnitureValue = getBooleanFieldValue($deal, 'UF_CRM_1751523003');
        echo '    <HasFurniture>' . ($hasFurnitureValue ? 'true' : 'false') . '</HasFurniture>' . "\n";
    }
    
    if (in_array($category, ['officeSale', 'freeAppointmentObjectSale'])) {
        $isLegalAddressProvided = getIsLegalAddressProvided($deal);
        echo '    <IsLegalAddressProvided>' . ($isLegalAddressProvided ? 'true' : 'false') . '</IsLegalAddressProvided>' . "\n";
        
        $waterPipesCount = getWaterPipesCount($deal);
        if ($waterPipesCount !== null) {
            echo '    <WaterPipesCount>' . $waterPipesCount . '</WaterPipesCount>' . "\n";
        }
    }
}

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

$videoUrl = getFieldValue($deal, 'UF_CRM_1755686644', '');
if (!empty($videoUrl)) {
    echo '    <Videos>' . "\n";
    echo '      <VideoSchema>' . "\n";
    echo '        <Url>' . htmlspecialchars($videoUrl, ENT_XML1, 'UTF-8') . '</Url>' . "\n";
    echo '      </VideoSchema>' . "\n";
    echo '    </Videos>' . "\n";
}
if ( $realtyType == '1023' || $realtyType == '1019' || $realtyType == '1021' || $realtyType == '1025') {
    // Наличие электричества
    $electricityValue = getElectricityValue($deal);
    if ($electricityValue !== null) {
        echo '    <HasElectricity>' . ($electricityValue ? 'true' : 'false') . '</HasElectricity>' . "\n";
    }
    
    // Наличие газа
    $gasValue = getGasValue($deal);
    if ($gasValue !== null) {
        echo '    <HasGas>' . (($gasValue == 'no' || $gasValue === false) ? 'false' : 'true') . '</HasGas>' . "\n";
    }
    
    // Наличие водоснабжения
  if ($realtyType == '1023') { // Только для участков
        $waterField = getFieldValue($deal, 'UF_CRM_1755687381', '');
        if (!empty($waterField)) {
            $hasWaterValue = ($waterField != '431' && $waterField != 'нет');
            echo '    <HasWater>' . ($hasWaterValue ? 'true' : 'false') . '</HasWater>' . "\n";
        }
    } else {
        $waterValue = getWaterValue($deal);
        if ($waterValue !== null) {
            echo '    <HasWater>' . (($waterValue == 'no' || $waterValue === false) ? 'false' : 'true') . '</HasWater>' . "\n";
        }
    }
    
    // Наличие канализации
    $drainageValue = getDrainageValue($deal);
    if ($drainageValue !== null) {
        echo '    <HasDrainage>' . (($drainageValue == 'no' || $drainageValue === false) ? 'false' : 'true') . '</HasDrainage>' . "\n";
    }
    
    
    // Наличие бани
    $hasBathhouse = getHasBathhouse($deal);
    echo '    <HasBathhouse>' . ($hasBathhouse ? 'true' : 'false') . '</HasBathhouse>' . "\n";
    
    // Наличие гаража
    $hasGarage = getHasGarage($deal);
    echo '    <HasGarage>' . ($hasGarage ? 'true' : 'false') . '</HasGarage>' . "\n";
    
    // Наличие бассейна
    $hasPool = getHasPool($deal);
    echo '    <HasPool>' . ($hasPool ? 'true' : 'false') . '</HasPool>' . "\n";
    
    // Тип отопления
    $heatingType = getHeatingTypeForHouse($deal);
    echo '    <HeatingType>' . $heatingType . '</HeatingType>' . "\n";
}
echo '    <IsInHiddenBase>' . getIsInHiddenBase($deal) . '</IsInHiddenBase>' . "\n";
if ($realtyType == '439' || $realtyType == '441') { // Квартира или комната
    $balconiesCount = getBalconiesCount($deal);
    if ($balconiesCount > 0) {
        echo '    <BalconiesCount>' . $balconiesCount . '</BalconiesCount>' . "\n";
    }
}
        if ($realtyType == '439' || $realtyType == '441' || $realtyType == '1019' || $realtyType == '1021' || $realtyType == '1025') {
            $windowsViewType = getWindowsViewType($deal);
            echo '    <WindowsViewType>' . $windowsViewType . '</WindowsViewType>' . "\n";
        }

        if ($realtyType == '439' || $realtyType == '441' ) {
            $separateWcsCount = getSeparateWcsCount($deal);
            $combinedWcsCount = getCombinedWcsCount($deal);
            
            if ($separateWcsCount > 0) {
                echo '    <SeparateWcsCount>' . $separateWcsCount . '</SeparateWcsCount>' . "\n";
            }
            if ($combinedWcsCount > 0) {
                echo '    <CombinedWcsCount>' . $combinedWcsCount . '</CombinedWcsCount>' . "\n";
            }
        }
$realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');

$residentialRepairTypes = ['439', '441']; // Квартиры, комнаты

// Типы для ConditionType (дом, таунхаус, коттедж, здания, офисы, ПСН)
$conditionTypes = ['1019', '1021', '1025', '1027', '1033', '1037', '1039'];

if (in_array($realtyType, $residentialRepairTypes)) {
    $repairType = getRepairType($deal);
    echo '    <RepairType>' . $repairType . '</RepairType>' . "\n";
} 
elseif (in_array($realtyType, $conditionTypes)) {
    $conditionType = getConditionType($deal);
    echo '    <ConditionType>' . $conditionType . '</ConditionType>' . "\n";
}
elseif ($feedType === 'suburban' && getPropertyType($deal) === 'house') {
    $repairType = getHouseRepairType($deal);
    if ($repairType !== null) {
        echo '    <RepairType>' . $repairType . '</RepairType>' . "\n";
    }
}
if ($realtyType == '439' || $realtyType == '441' || $realtyType == '1019' || $realtyType == '1021' || $realtyType == '1025') {
    $hasInternet = getHasInternet($deal);
    if ($hasInternet) {
        echo '    <HasInternet>true</HasInternet>' . "\n";
    }
    
    $hasFurniture = getBooleanFieldValue($deal, 'UF_CRM_1751523003');
    echo '    <HasFurniture>' . ($hasFurniture ? 'true' : 'false') . '</HasFurniture>' . "\n";
    
    $hasConditioner = getHasConditioner($deal);
    if ($hasConditioner) {
        echo '    <HasConditioner>true</HasConditioner>' . "\n";
    }
    
    $hasRamp = getHasRamp($deal);
    if ($hasRamp) {
        echo '    <HasRamp>true</HasRamp>' . "\n";
    }
    
} 
$shouldOutputBuilding = true;

if ($feedType === 'suburban' && getPropertyType($deal) === 'land') {
    $shouldOutputBuilding = false; 
}

if ($feedType === 'commercial') {
    $category = getCianCommercialCategory($deal);
    if ($category === 'commercialLandSale') {
        $shouldOutputBuilding = false; 
    }
}

if ($shouldOutputBuilding) {
    echo '    <Building>' . "\n";
    
    if ($category === 'garageSale') {
        $gskName = getFieldValue($deal, 'UF_CRM_1762338485', '');
        if (!empty($gskName)) {
            echo '      <Name>' . htmlspecialchars($gskName, ENT_XML1, 'UTF-8') . '</Name>' . "\n";
        }
    }
    
    if ($feedType !== 'suburban' || getPropertyType($deal) !== 'land') {
        echo '      <FloorsCount>' . getTotalFloors($deal) . '</FloorsCount>' . "\n";
    }
    
if ($feedType !== 'suburban' || getPropertyType($deal) !== 'land') {
    $ceilingHeight = getCeilingHeight($deal);
    if ($ceilingHeight !== null) {
        echo '      <CeilingHeight>' . $ceilingHeight . '</CeilingHeight>' . "\n";
    }
}
    
    // Лифты для комнат 
    if ($feedType === 'residential') {
        $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
         if (in_array($realtyType, ['439', '441'])) { // Комната
            $passengerLiftsCount = 1; 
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
        }
    }
    
    if ($feedType === 'commercial') {
        $category = getCianCommercialCategory($deal);
        if ($category === 'buildingSale') {
            $buildingTotalArea = getTotalArea($deal);
            if ($buildingTotalArea > 0) {
                echo '      <TotalArea>' . $buildingTotalArea . '</TotalArea>' . "\n";
            } else {
                echo '      <TotalArea>1</TotalArea>' . "\n"; 
            }
        }
    }
    if ($feedType === 'commercial') {
        $category = getCianCommercialCategory($deal);
        
        if ($category !== 'garageSale') {
            $heatingType = getHeatingType($deal);
            if ($heatingType !== null) {
                echo '      <HeatingType>' . $heatingType . '</HeatingType>' . "\n";
            }
        }
    }
    
$buildYear = getBuildYear($deal);
if ($buildYear !== null && $buildYear > 0) {
    $shouldOutputBuildYear = false;
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    if (in_array($realtyType, ['439', '441', '1019', '1021', '1025', '1027', '1037', '1033'])) {
        $shouldOutputBuildYear = true;
    } 
    if ($shouldOutputBuildYear) {
        echo '      <BuildYear>' . $buildYear . '</BuildYear>' . "\n";
    }
}

  $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    if ($realtyType == '439' || $realtyType == '441') { // Квартира
 // MaterialType
        $materialType = getMaterialTypeForFlat($deal);
        if ($materialType !== null) {
            echo '    <MaterialType>' . $materialType . '</MaterialType>' . "\n";}}
    
    // Парковка
    $parkingType = getParkingType($deal);
    if ($parkingType !== null) {
        echo '      <Parking>' . "\n";
        echo '        <Type>' . $parkingType . '</Type>' . "\n";
        echo '      </Parking>' . "\n";
    }
    
    // Тип здания
    if ($feedType === 'commercial') {
        $buildingType = getBuildingType($deal);
        if ($buildingType !== null) {
            echo '      <Type>' . $buildingType . '</Type>' . "\n";
        }
        
        $materialType = getMaterialType($deal);
        if ($materialType !== null) {
            echo '      <MaterialType>' . $materialType . '</MaterialType>' . "\n";
        }
        
        // Класс здания 
        $classType = getClassType($deal);
        if ($classType !== null) {
            echo '      <ClassType>' . $classType . '</ClassType>' . "\n";
        }

        $category = getCianCommercialCategory($deal);
        $houseLineTypeValue = getHouseLineType($deal); 
        if ($houseLineTypeValue !== null && $houseLineTypeValue !== '') {
            echo '      <HouseLineType>' . $houseLineTypeValue . '</HouseLineType>' . "\n";
        }
        if ($category === 'freeAppointmentObjectSale') { // Только для ПСН
    $ventilationType = getVentilationType($deal);
    if ($ventilationType !== null) {
        echo '      <VentilationType>' . $ventilationType . '</VentilationType>' . "\n";
    }
    
    $conditioningType = getConditioningType($deal);
    if ($conditioningType !== null) {
        echo '      <ConditioningType>' . $conditioningType . '</ConditioningType>' . "\n";
    }
    
    $statusType = getStatusType($deal);
    if ($statusType !== null) {
        echo '      <StatusType>' . $statusType . '</StatusType>' . "\n";
    }
}
        if (in_array($category, ['buildingSale', 'officeSale',])) {
            $ventilationType = getVentilationType($deal);
            if ($ventilationType !== null) {
                echo '      <VentilationType>' . $ventilationType . '</VentilationType>' . "\n";
            }
            
            $conditioningType = getConditioningType($deal);
            if ($conditioningType !== null) {
                echo '      <ConditioningType>' . $conditioningType . '</ConditioningType>' . "\n";
            }
            if ($feedType === 'residential') {
        $cargoLiftsCount = 0;
        $passengerLiftsCount = 1;
        $elevatorsValue = getFieldValue($deal, 'UF_CRM_1755517959752', '');
        if (is_numeric($elevatorsValue)) {
            $cargoLiftsMapping = ['203' => 1, '207' => 2, '209' => 1, '211' => 2];
            $passengerLiftsMapping = ['201' => 1, '205' => 2, '209' => 1, '211' => 2];
            $cargoLiftsCount = $cargoLiftsMapping[$elevatorsValue] ?? 0;
            $passengerLiftsCount = $passengerLiftsMapping[$elevatorsValue] ?? 1;
        }
        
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
    }
            $extinguishingSystemType = getExtinguishingSystemType($deal);
            if ($extinguishingSystemType !== null) {
                echo '      <ExtinguishingSystemType>' . $extinguishingSystemType . '</ExtinguishingSystemType>' . "\n";
            }
            
            $statusType = getStatusType($deal);
            if ($statusType !== null) {
                echo '      <StatusType>' . $statusType . '</StatusType>' . "\n";
            }
        }
    } 

    if ($feedType === 'commercial') {
        $category = getCianCommercialCategory($deal);
        
        if (in_array($category, ['officeSale', 'garageSale'])) {
            // Инфраструктура гаража
            echo '    <Infrastructure>' . "\n";
            $hasCarWash = getHasCarWash($deal);
            if ($hasCarWash == 'да') {
                echo '      <HasCarWash>true</HasCarWash>' . "\n";
            }
            
            $hasCarService = getHasAutoRepair($deal);
            if ($hasCarService == 'да') {
                echo '      <HasCarService>true</HasCarService>' . "\n";
            }
            
            $hasTire = getHasTireService($deal);
            if ($hasTire == 'да') {
                echo '      <HasTire>true</HasTire>' . "\n";
            }
            
            $hasInspectionPit = getHasInspectionPit($deal);
            if ($hasInspectionPit == 'да') {
                echo '      <HasInspectionPit>true</HasInspectionPit>' . "\n";
            }
            
            $hasVideoSurveillance = getHasCctv($deal);
            if ($hasVideoSurveillance == 'да') {
                echo '      <HasVideoSurveillance>true</HasVideoSurveillance>' . "\n";
            }
            
            $hasHourSecurity = getHasSecurity($deal);
            if ($hasHourSecurity == 'да') {
                echo '      <HasHourSecurity>true</HasHourSecurity>' . "\n";
            }
            
            $hasAutomaticGates = getHasAutomaticGates($deal);
            if ($hasAutomaticGates == 'да') {
                echo '      <HasAutomaticGates>true</HasAutomaticGates>' . "\n";
            }
            
            $hasEntryByPass = getHasPassSystem($deal);
            if ($hasEntryByPass == 'да') {
                echo '      <HasEntryByPass>true</HasEntryByPass>' . "\n";
            }
            
            $hasBasement = getHasCellarGarage($deal);
            if ($hasBasement == 'да') {
                echo '      <HasBasement>true</HasBasement>' . "\n";
            }
            
            $hasBeautyShop = getHasBeautyShop($deal);
            if ($hasBeautyShop == 'да') {
                echo '      <HasBeautyShop>true</HasBeautyShop>' . "\n";
            }
              $hasPharmacy = getHasPharmacy($deal);
    if ($hasPharmacy == 'да') {
        echo '      <HasPharmacy>true</HasPharmacy>' . "\n";
    }
    
    $hasCafe = getHasCafe($deal);
    if ($hasCafe == 'да') {
        echo '      <HasCafe>true</HasCafe>' . "\n";
    }
    
    $hasRestaurant = getHasRestaurant($deal);
    if ($hasRestaurant == 'да') {
        echo '      <HasRestaurant>true</HasRestaurant>' . "\n";
    }
    
    $hasMinimarket = getHasMinimarket($deal);
    if ($hasMinimarket == 'да') {
        echo '      <HasMinimarket>true</HasMinimarket>' . "\n";
    }
    
    $hasFitnessCentre = getHasFitnessCentre($deal);
    if ($hasFitnessCentre == 'да') {
        echo '      <HasFitnessCentre>true</HasFitnessCentre>' . "\n";
    }
    
    $hasMedicalCenter = getHasMedicalCenter($deal);
    if ($hasMedicalCenter == 'да') {
        echo '      <HasMedicalCenter>true</HasMedicalCenter>' . "\n";
    }
    
    $hasHotel = getHasHotel($deal);
    if ($hasHotel == 'да') {
        echo '      <HasHotel>true</HasHotel>' . "\n";
    }
    
    $hasCanteen = getHasCanteen($deal);
    if ($hasCanteen == 'да') {
        echo '      <HasCanteen>true</HasCanteen>' . "\n";
    }
    
    $hasBuffet = getHasBuffet($deal);
    if ($hasBuffet == 'да') {
        echo '      <HasBuffet>true</HasBuffet>' . "\n";
    }
    
            echo '    </Infrastructure>' . "\n";
        }
    }
    
    echo '    </Building>' . "\n";
}
if ($feedType === 'residential') {
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    if (in_array($realtyType, ['439', '441'])) { // Квартира или комната
        $apartment = getApartment($deal);
        if ($apartment !== null) {
            echo '    <Apartment>' . $apartment . '</Apartment>' . "\n";
        }
    }
}
if ($feedType === 'commercial') {
    $category = getCianCommercialCategory($deal);

    if (in_array($category, ['buildingSale', 'officeSale','freeAppointmentObjectSale'])) {
        $plotArea = getPlotArea($deal);
        if ($plotArea > 0) {
            echo '    <Land>' . "\n";
            echo '      <Area>' . $plotArea . '</Area>' . "\n";
            echo '      <AreaUnitType>' . ($plotArea >= 10000 ? 'hectare' : 'sotka') . '</AreaUnitType>' . "\n";
            $landPlotType = getLandPlotTypeForBuilding($deal);
            echo '      <Type>' . $landPlotType . '</Type>' . "\n";
            echo '    </Land>' . "\n";
        }
    }
    
    if (in_array($category, ['shoppingAreaSale', 'buildingSale'])) {
        $hasShopWindows = getHasShopWindows($deal);
        echo '    <HasShopWindows>' . ($hasShopWindows ? 'true' : 'false') . '</HasShopWindows>' . "\n";
    }

    if ($category === 'buildingSale') {
        $hasInternet = getHasInternetBuilding($deal);
        echo '    <HasInternet>' . ($hasInternet ? 'true' : 'false') . '</HasInternet>' . "\n";
    }
} 

if ($realtyType == '1023' || $realtyType == '1019' || $realtyType == '1021' || $realtyType == '1025') {
    $landArea = getLandArea($deal);
    if ($landArea !== null) {
 echo '    <Land>' . "\n";
        echo '      <Area>' . $landArea . '</Area>' . "\n";
        echo '      <AreaUnitType>' . getLandAreaUnit($landArea) . '</AreaUnitType>' . "\n";
        
        $permittedLandUse = getPermittedLandUse($deal);
        echo '      <PermittedLandUseType>' . $permittedLandUse . '</PermittedLandUseType>' . "\n";
        
        $isLandWithContract = getIsLandWithContract($deal);
        echo '      <IsLandWithContract>' . ($isLandWithContract ? 'true' : 'false') . '</IsLandWithContract>' . "\n";
        
        $landCategory = getLandCategory($deal);
        echo '      <LandCategory>' . $landCategory . '</LandCategory>' . "\n";
        
        echo '    </Land>' . "\n";
    }
}

// Для коммерческой земли
if ($realtyType == '1035' ) {
    $category = getCianCommercialCategory($deal);
    
    if ($category === 'commercialLandSale') {
        echo '    <Land>' . "\n";
        $plotArea = getPlotArea($deal);
        if ($plotArea > 0) {
            echo '      <Area>' . $plotArea . '</Area>' . "\n";
            echo '      <AreaUnitType>' . ($plotArea >= 10000 ? 'hectare' : 'sotka') . '</AreaUnitType>' . "\n";
        }
        echo '      <Status>' . getLandStatus($deal) . '</Status>' . "\n";
        echo '      <PermittedUseType>' . getPermittedUseType($deal) . '</PermittedUseType>' . "\n";
        echo '    </Land>' . "\n";
    }
}
if (in_array($realtyType, ['1019', '1021', '1025', '1023'])) {
    // Газоснабжение
    $gasType = getGasValue($deal);
    if ($gasType !== null) {
        echo '    <Gas>' . "\n";
        echo '      <Type>' . $gasType . '</Type>' . "\n";
        echo '    </Gas>' . "\n";
    }
    
    // Канализация
    $drainageType = getDrainageValue($deal);
    if ($drainageType !== null) {
        echo '    <Drainage>' . "\n";
        echo '      <Type>' . $drainageType . '</Type>' . "\n";
        echo '    </Drainage>' . "\n";
    }
    
        $waterType = getWaterValue($deal);
        if ($waterType !== null) {
            echo '    <Water>' . "\n";
            echo '      <SuburbanWaterType>' . $waterType . '</SuburbanWaterType>' . "\n";
            echo '    </Water>' . "\n";
        }

}
if ($feedType === 'commercial' && getCianCommercialCategory($deal) === 'commercialLandSale') {
    $possibleToChangeStatus = getPossibleToChangeStatus($deal);
    if ($possibleToChangeStatus !== null) {
        echo '    <PossibleToChangePermitedUseType>' . ($possibleToChangeStatus ? 'true' : 'false') . '</PossibleToChangePermitedUseType>' . "\n";
    }

    $possibleToChangeStatusField = getFieldValue($deal, 'UF_CRM_1761996569', '');
    if (!empty($possibleToChangeStatusField)) {
        $value = getPossibleToConnect($possibleToChangeStatusField);
        if ($value !== null) {
            echo '    <PossibleToChangeStatus>' . ($value ? 'true' : 'false') . '</PossibleToChangeStatus>' . "\n";
        }
    }
    
    $hasEncumbrances = getHasEncumbrancesValue($deal);
    if ($hasEncumbrances !== null) {
        echo '    <HasEncumbrances>' . ($hasEncumbrances ? 'true' : 'false') . '</HasEncumbrances>' . "\n";
    }
    
    
 $electricityLocationType = getElectricityLocationTypeFixed($deal);
$electricityPossibleToConnect = getElectricityPossibleToConnect($deal);
    $electricityPower = getElectricityPower($deal);
    
    if ($electricityLocationType != 'no' || $electricityPossibleToConnect !== null || $electricityPower !== null) {
        echo '    <Electricity>' . "\n";
        echo '      <LocationType>' . $electricityLocationType . '</LocationType>' . "\n";
        if ($electricityPossibleToConnect !== null) {
            echo '      <PossibleToConnect>' . ($electricityPossibleToConnect ? 'true' : 'false') . '</PossibleToConnect>' . "\n";
        }
        if ($electricityPower !== null) {
            echo '      <Power>' . $electricityPower . '</Power>' . "\n";
        }
        echo '    </Electricity>' . "\n";
    }
    
    // Газ
$gasLocationType = getGasLocationTypeFixed($deal);
$gasPossibleToConnect = getGasPossibleToConnect($deal);
    $gasCapacity = getGasCapacity($deal);
    $gasPressureType = getGasPressureType($deal);
    
    if ($gasLocationType != 'no' || $gasPossibleToConnect !== null || $gasCapacity !== null || $gasPressureType !== null) {
        echo '    <Gas>' . "\n";
        echo '      <LocationType>' . $gasLocationType . '</LocationType>' . "\n";
        if ($gasPossibleToConnect !== null) {
            echo '      <PossibleToConnect>' . ($gasPossibleToConnect ? 'true' : 'false') . '</PossibleToConnect>' . "\n";
        }
        if ($gasCapacity !== null) {
            echo '      <Capacity>' . $gasCapacity . '</Capacity>' . "\n";
        }
        if ($gasPressureType !== null) {
            echo '      <PressureType>' . $gasPressureType . '</PressureType>' . "\n";
        }
        echo '    </Gas>' . "\n";
    }
    
    // Канализация
$drainageLocationType = getDrainageLocationTypeFixed($deal);
$drainagePossibleToConnect = getDrainagePossibleToConnect($deal);
    $drainageCapacity = getDrainageCapacity($deal);
    $drainageType = getDrainageType($deal);
    
    if ($drainageLocationType != 'no' || $drainagePossibleToConnect !== null || $drainageCapacity !== null || $drainageType !== null) {
        echo '    <Drainage>' . "\n";
        echo '      <LocationType>' . $drainageLocationType . '</LocationType>' . "\n";
        if ($drainagePossibleToConnect !== null) {
            echo '      <PossibleToConnect>' . ($drainagePossibleToConnect ? 'true' : 'false') . '</PossibleToConnect>' . "\n";
        }
        if ($drainageCapacity !== null) {
            echo '      <Capacity>' . $drainageCapacity . '</Capacity>' . "\n";
        }
        if ($drainageType !== null) {
            echo '      <Type>' . $drainageType . '</Type>' . "\n";
        }
        echo '    </Drainage>' . "\n";
    }
    
    // Водоснабжение
$waterLocationType = getWaterLocationTypeFixed($deal);
$waterPossibleToConnect = getWaterPossibleToConnect($deal);
    $waterCapacity = getWaterCapacity($deal);
    $waterType = getWaterType($deal);
    
    if ($waterLocationType != 'no' || $waterPossibleToConnect !== null || $waterCapacity !== null || $waterType !== null) {
        echo '    <Water>' . "\n";
        echo '      <LocationType>' . $waterLocationType . '</LocationType>' . "\n";
        if ($waterPossibleToConnect !== null) {
            echo '      <PossibleToConnect>' . ($waterPossibleToConnect ? 'true' : 'false') . '</PossibleToConnect>' . "\n";
        }
        if ($waterCapacity !== null) {
            echo '      <Capacity>' . $waterCapacity . '</Capacity>' . "\n";
        }
        if ($waterType !== null) {
            echo '      <Type>' . $waterType . '</Type>' . "\n";
        }
        echo '    </Water>' . "\n";
    }
}
if ($feedType === 'suburban' && getPropertyType($deal) === 'house') {
    echo '    <House>' . "\n";
    
    // Материалы дома
    $wallsType = getWallsType($deal);
    if ($wallsType !== null) {
        echo '      <MaterialTypes>' . "\n";
        echo '        <MaterialType>' . $wallsType . '</MaterialType>' . "\n";
        echo '      </MaterialTypes>' . "\n";
    }
    
    // Есть погреб
    $hasCellar = getHasCellar($deal);
    echo '      <HasCellar>' . ($hasCellar ? 'true' : 'false') . '</HasCellar>' . "\n";
    
    // Состояние дома
    $houseCondition = getHouseCondition($deal);
    echo '      <Condition>' . $houseCondition . '</Condition>' . "\n";
    
    echo '    </House>' . "\n";
}

// Для коммерческих помещений
if ($feedType === 'commercial') {
    $category = getCianCommercialCategory($deal);
    
    if (in_array($category, ['officeSale'])) {
        echo '    <AccessType>' . getHasAccessControl($deal) . '</AccessType>' . "\n";
        echo '    <WindowsViewType>' . getWindowsViewType($deal) . '</WindowsViewType>' . "\n";
        
        $hasInternet = getHasInternet($deal);
        echo '    <HasInternet>' . ($hasInternet ? 'true' : 'false') . '</HasInternet>' . "\n";
        outputEngineeringCommunications($deal);
        $extinguishingSystemType = getExtinguishingSystemType($deal);
        if ($extinguishingSystemType !== null) {
            echo '    <ExtinguishingSystemType>' . $extinguishingSystemType . '</ExtinguishingSystemType>' . "\n";
        }
    }
} 
if ($feedType === 'commercial' && getCianCommercialCategory($deal) === 'commercialLandSale') {
    $drivewayType = getDrivewayType($deal);
    if ($drivewayType !== null) {
        echo '    <DrivewayType>' . $drivewayType . '</DrivewayType>' . "\n";
    }
}
echo '    <BargainTerms>' . "\n";
$adjusted = getAdjustedPriceAndPeriod($deal, $price);
$adjustedPrice = $adjusted['price'];
$adjustedPeriod = $adjusted['period'];

echo '      <Price>' . $adjustedPrice . '</Price>' . "\n";
if ($feedType === 'commercial') {
    $contractType = getContractType($deal);
    if ($contractType !== null) {
        echo '      <ContractType>' . $contractType . '</ContractType>' . "\n";
    }
}
// Добавьте эти строки:
echo '      <MortgageAllowed>' . (getBooleanFieldValue($deal, 'UF_CRM_1751523184') ? 'true' : 'false') . '</MortgageAllowed>' . "\n";

// Тип продажи
$saleType = getFieldValue($deal, 'UF_CRM_1755599105625', 'free');
$saleTypeMapping = [
    '263' => 'alternative',
    '261' => 'free'
];
echo '      <SaleType>' . (isset($saleTypeMapping[$saleType]) ? $saleTypeMapping[$saleType] : 'free') . '</SaleType>' . "\n";
if ($feedType === 'commercial') {
    $category = getCianCommercialCategory($deal);
    $vatType = getVatType($deal);
    if ($vatType !== null) {
        echo '    <VatType>' . $vatType . '</VatType>' . "\n";
    }
}
// Бонус агенту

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

echo '      <Currency>rur</Currency>' . "\n";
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