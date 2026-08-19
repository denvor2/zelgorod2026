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
    // Проверяем наличие воды
    $waterField = getFieldValue($deal, 'UF_CRM_1755687381', '');
    if ($waterField && $waterField != '431' && $waterField != 'нет') {
        echo '    <HasWater>да</HasWater>' . "\n";
    }
    
    // Проверяем наличие отопления
    $heatingField = getFieldValue($deal, 'UF_CRM_1755687002', '');
    if ($heatingField && $heatingField != '327' && $heatingField != 'нет') {
        echo '    <HasHeating>да</HasHeating>' . "\n";
    }
    
    // Проверяем наличие системы пожаротушения
    $fireSystem = getFieldValue($deal, 'UF_CRM_1756122373169', '');
    if ($fireSystem && $fireSystem != '959' && $fireSystem != 'нет') {
        echo '    <HasExtinguishingSystem>да</HasExtinguishingSystem>' . "\n";
    }
    
    // Проверяем наличие канализации
    $sewerageField = getFieldValue($deal, 'UF_CRM_1755687287', '');
    if ($sewerageField && $sewerageField != 'нет') {
        echo '    <HasSewerage>да</HasSewerage>' . "\n";
    }
    
    // Проверяем наличие электричества
    $electricityField = getFieldValue($deal, 'UF_CRM_1755688569', '');
    if ($electricityField && $electricityField != '431' && $electricityField != 'нет') {
        echo '    <HasElectricity>да</HasElectricity>' . "\n";
    }
    
    // Проверяем наличие кондиционера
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

function getCianCommercialCategory($deal) {
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');

    $categoryMapping = [
        '1029' => 'garageRent',
        '1031' => 'businessRent',  
        '1033' => 'buildingRent', 
        '1035' => 'buildingRent',          
        '1037' => 'officeRent',
        '1039' => 'freeAppointmentObjectRent', 
        '1041' => 'buildingRent',
        '1043' => 'warehouseRent',
        '1045' => 'shoppingAreaRent'     
    ];

    return isset($categoryMapping[$realtyType]) ? $categoryMapping[$realtyType] : 'buildingRent';
}

function getUniversalCadastralNumber($deal) {
    $feedType = $deal['FEED_TYPE'] ?? '';
    
    if ($feedType === 'commercial') {
        $cadastral = getFieldValue($deal, 'UF_CRM_1762344128', '');
    }
    
    if (is_array($cadastral)) {
        $cadastral = !empty($cadastral[0]) ? $cadastral[0] : '';
    }
    
    if (!empty($cadastral)) {
        return preg_replace('/[^0-9:]/', '', $cadastral);
    }
    
    return null;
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
        '855' => 'businessQuarter',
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
    $repairMapping = [
        '177' => 'typical',
        '179' => 'design',
        '153' => 'design',
        '151' => 'cosmeticRepairsRequired',
        '175' => 'majorRepairsRequired',
        '173' => 'finishing',
        '471' => 'cosmeticRepairsRequired',
        '1405' => 'office'
    ];
    return isset($repairMapping[$repairValue]) ? $repairMapping[$repairValue] : 'typical';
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

// ФУНКЦИИ ДЛЯ ГАРАЖЕЙ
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
        '1359' => 'byProxy',       // по доверенности
        '1361' => 'cooperative',    // кооператив
        '1363' => 'ownership'       // собственность
    ];
    
    return isset($mapping[$garageStatus]) ? $mapping[$garageStatus] : 'ownership';
}

function getGarageMaterial($deal) {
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

// ФУНКЦИИ ДЛЯ КОММЕРЧЕСКОЙ ЗЕМЛИ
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

// ФУНКЦИИ ДЛЯ ОФИСОВ
function getFurniturePresence($deal) {
    $furniture = getFieldValue($deal, 'UF_CRM_1751523003', '');
    return (!empty($furniture)) ? 'yes' : 'no';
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
    return is_numeric($height) && $height > 0 ? floatval($height) : 3.0;
}

function getDescription($deal) {
    $description = getFieldValue($deal, 'UF_CRM_1751523616', '');
    if (empty($description)) {
        $description = getFieldValue($deal, 'TITLE', 'Объект недвижимости');
    }
    $description = str_replace(['[', ']'], '', $description);
    $description = str_replace(['&', '№', '/', '\\', '–'], ['и', 'номер', '', '', '-'], $description);
  $description = "№" . $deal['ID'] . ". " . $description; // Изменено с "ID" на "№"

    if (strlen($description) > 3000) {
        $description = substr($description, 0, 2997) . '...';
    }

    return $description;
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
    return false; // Для коммерческой недвижимости не актуально
}

function getHasFurniture($deal) {
    $feedType = $deal['FEED_TYPE'] ?? '';
    $category = '';

    if ($feedType === 'commercial') {
        $category = getCianCommercialCategory($deal);
        
        $excludedCategories = [
            'garageRent',           // Гараж
            'officeRent',           // Офис
            'businessRent',         // Бизнес-центр
            'freeAppointmentObjectRent', // ПСН
            'commercialLandRent',   // Коммерческий участок
            'warehouseRent',        // Склад
            'shoppingAreaRent'      // Торговая площадь
        ];
        
        if (in_array($category, $excludedCategories)) {
            return false;
        }
    if (in_array($category, ['officeRent', 'businessRent', 'freeAppointmentObjectRent'])) {
        $layout = getLayout($deal);
        if ($layout !== null) {
            echo '      <Layout>' . $layout . '</Layout>' . "\n";
        }
    }
        return getBooleanFieldValue($deal, 'UF_CRM_1751523003');
    }
    
    return false;
}

function getHasDishwasher($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751523018');
}

function getPetsAllowed($deal) {
    return false; // Для коммерческой недвижимости не актуально
}

function getChildrenAllowed($deal) {
    return false; // Для коммерческой недвижимости не актуально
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
    if ($category === 'garageRent') {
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
        '1347' => 'builtIn',    // Встроенный
        '1349' => 'capital',    // Капитальный
        '1351' => 'samostroy',  // Самострой
        '1353' => 'shell'       // Ракушка
    ];
    
    return isset($mapping[$garageType]) ? $mapping[$garageType] : 'capital';
}

function getIncludedOptions($deal) {
    $includedOptions = getFieldValue($deal, 'UF_CRM_1763039295', []);
    
    // Проверяем разные форматы данных от Битрикс
    $result = [];
    
    // Если это массив значений
    if (is_array($includedOptions) && !empty($includedOptions)) {
        foreach ($includedOptions as $option) {
            if ($option == '1697') {
                $result[] = 'operationalCosts';
            } elseif ($option == '1699') {
                $result[] = 'utilityCharges';
            }
        }
    } 
    // Если это строка (одиночное значение)
    elseif (is_string($includedOptions) && !empty($includedOptions)) {
        if ($includedOptions == '1697') {
            $result[] = 'operationalCosts';
        } elseif ($includedOptions == '1699') {
            $result[] = 'utilityCharges';
        }
    }
    // Если это числовое значение
    elseif (is_numeric($includedOptions)) {
        if ($includedOptions == 1697) {
            $result[] = 'operationalCosts';
        } elseif ($includedOptions == 1699) {
            $result[] = 'utilityCharges';
        }
    }
    
    return !empty($result) ? $result : null;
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
    $roomArea = getFieldValue($deal, 'UF_CRM_1755781761', '');
    if (is_array($roomArea)) $roomArea = !empty($roomArea[0]) ? $roomArea[0] : '';
    return (!empty($roomArea) && is_numeric($roomArea) && $roomArea > 0) ? floatval($roomArea) : null;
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
// НОВЫЕ ФУНКЦИИ ДЛЯ ДОПОЛНИТЕЛЬНЫХ ПОЛЕЙ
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
// ФУНКЦИЯ ДЛЯ ОПРЕДЕЛЕНИЯ ТИПА УЧАСТКА (owned/rent)
function getLandPlotTypeForBuilding($deal) {
    $plotTypeValue = getFieldValue($deal, 'UF_CRM_1756122434291', '');
    if (empty($plotTypeValue)) {
        $plotTypeValue = getFieldValue($deal, 'UF_CRM_1762855333', '');
    }
    
    if (empty($plotTypeValue)) {
        $plotTypeValue = getFieldValue($deal, 'UF_CRM_1755687998', '');
    }
    
    $plotTypeMapping = [
        // Для UF_CRM_1756122434291 (коммерческая земля)
        '971' => 'owned',  // В собственности
        '973' => 'rent',   // В аренде
        
        // Для UF_CRM_1762855333 (другие типы)
        '1669' => 'owned', // fewMonths - считаем как owned
        '1671' => 'owned', // longTerm - считаем как owned
        
        // Для UF_CRM_1755687998 (загородная недвижимость)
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

// ФУНКЦИЯ ДЛЯ ПРОВЕРКИ ПОЖАРНОЙ СИГНАЛИЗАЦИИ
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

// ФУНКЦИЯ ДЛЯ ТИПА СИСТЕМЫ ПОЖАРОТУШЕНИЯ
function getExtinguishingSystemType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1756122373169', '');
    if (empty($value)) return null;
    
    $mapping = [
        '953' => 'alarm',
        '955' => 'gas',
        '957' => 'sprinkler',
        '959' => 'no',
        '961' => 'powder',
        '963' => 'hydrant'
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

function getSpecialty($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1761833496', '');
    $mapping = [
        '1437' => 'foodStore',
        '1441' => 'beautyShop',
        '1443' => 'cafe',
        '1451' => 'medicalCenter',
        '1455' => 'foodStore',
        '1475' => 'foodStore',
        '1481' => 'foodStore',
        '1623' => 'bank',
        '1625' => 'touragency'
    ];
    return isset($mapping[$value]) ? $mapping[$value] : null;
}
function getShouldPublish($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1751525957', '');
    $positiveValues = ['да', 'yes', 'true', '1', '+', 'y', 'д'];
    $lowerValue = strtolower($value);
    
    return in_array($lowerValue, $positiveValues);
}
function getFeedType($categoryId) {
    $mapping = [
        75 => 'commercial',  // Коммерческая аренда
        29 => 'residential', // Городская аренда (квартиры/комнаты)
        65 => 'suburban'     // Загородная аренда (дома/участки)
    ];
    
    return $mapping[$categoryId] ?? 'commercial';
}
// ФУНКЦИЯ ДЛЯ HouseLineType (Линия домов)
function getHouseLineType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1762522549', '');
    if (empty($value)) {
        return null; 
    }
    
    $mapping = [
        '1645' => 'first',   // first
        '1649' => 'other',   // other
        '1647' => 'second'   // second
    ];
    
    return isset($mapping[$value]) ? $mapping[$value] : null;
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

// Функция для HasDishwasherBool
function getHasDishwasherBool($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751523018');
}

// Функция для HasWasherBool
function getHasWasherBool($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751522888');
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
// ОСНОВНОЙ КОД
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<feed>' . "\n";
echo '  <feed_version>2</feed_version>' . "\n";

// ТОЛЬКО КОММЕРЧЕСКАЯ АРЕНДА (ID категории 75)
$categoryId = 75;
$allDeals = [];

$dealsParams = [
    'filter' => [
        'CATEGORY_ID' => $categoryId,
        '!STAGE_ID' => 'LOSE'
    ],
    'select' => [
        'ID', 'TITLE', 'STAGE_ID', 'CATEGORY_ID', 'OPPORTUNITY', 'ASSIGNED_BY_ID',
        // Общие поля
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
        // Новые общие поля
        'UF_CRM_1763036042', 'UF_CRM_1763038981', 'UF_CRM_1761832720',
        'UF_CRM_1763039114', 'UF_CRM_1763039295', 'UF_CRM_1762855333',
        'UF_CRM_1763039401', 'UF_CRM_1763039492',
        'UF_CRM_1751522910', 'UF_CRM_1751523089', 'UF_CRM_1751522831',
        'UF_CRM_1762853305', 'UF_CRM_1762853273', 'UF_CRM_1762853215',
        'UF_CRM_1751523018', 'UF_CRM_1751523072', 'UF_CRM_1751523051',
        'UF_CRM_1751522888', 'UF_CRM_1751522873',
        'UF_CRM_1762856055', 'UF_CRM_1762856577', 'UF_CRM_1755781761',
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
        'UF_CRM_1755516678907', // WindowsViewType для коммерческой
    ],
    'order' => ['ID' => 'DESC']
];

$dealsData = makeBitrixRequest('crm.deal.list', $dealsParams);

if ($dealsData && isset($dealsData['result']) && !empty($dealsData['result'])) {
    foreach ($dealsData['result'] as $deal) {
        $deal['FEED_TYPE'] = 'commercial';
        $allDeals[] = $deal;
    }
}

if (!empty($allDeals)) {
    foreach ($allDeals as $deal) {
        $feedType = $deal['FEED_TYPE'];
        $address = getFieldValue($deal, 'UF_CRM_1759939129747', '');
        $cleanedAddress = cleanAddress($address);
        $coordinates = parseCoordinatesFromAddress($address);
        $price = getPrice($deal);
        $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');

        if ($price === null || $price <= 0) continue;

        echo '  <object>' . "\n";
        echo '    <Category>' . getCianCommercialCategory($deal) . '</Category>' . "\n";
        echo '    <ExternalId>' . $deal['ID'] . '</ExternalId>' . "\n";

        $description = getDescription($deal);
        echo '    <Description>' . htmlspecialchars($description, ENT_XML1, 'UTF-8') . '</Description>' . "\n";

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

        $category = getCianCommercialCategory($deal);
        
        if ($category === 'garageRent') {
            echo '    <Garage>' . "\n";
            echo '      <Type>' . getGarageType($deal) . '</Type>' . "\n";
            echo '      <GarageType>' . getGarageConstructionType($deal) . '</GarageType>' . "\n";
            echo '      <Material>' . getGarageMaterial($deal) . '</Material>' . "\n";
            echo '      <Status>' . getGarageStatus($deal) . '</Status>' . "\n";
            echo '    </Garage>' . "\n";
        }

        $totalAreaValue = getTotalArea($deal);
        if ($totalAreaValue !== null && $totalAreaValue > 0) {
            echo '    <TotalArea>' . $totalAreaValue . '</TotalArea>' . "\n";
        }

        $noFloorNumberCategories = [
            'buildingRent',    // Здания (целые здания)
            'garageRent',      // Гаражи
            'commercialLandRent', // Коммерческие участки
        ];

        if (!in_array($category, $noFloorNumberCategories)) {
            echo '    <FloorNumber>' . getFloor($deal) . '</FloorNumber>' . "\n";
        }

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

        if ($category === 'garageRent') {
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

        if (in_array($category, ['officeRent', 'businessRent', 'freeAppointmentObjectRent', 'buildingRent'])) {
            $layout = getLayout($deal);
            if ($layout !== null) {
                echo '    <Layout>' . $layout . '</Layout>' . "\n";
            }
        }
        
        if (in_array($category, ['officeRent', 'businessRent', 'buildingRent'])) {
            $inputType = getInputType($deal);
            echo '    <InputType>' . $inputType . '</InputType>' . "\n";
        }
        
        if (in_array($category, ['officeRent', 'freeAppointmentObjectRent'])) {
            if ($category === 'officeRent') {
                echo '    <FurniturePresence>' . getFurniturePresence($deal) . '</FurniturePresence>' . "\n";
            }
        }
        
        if (in_array($category, ['freeAppointmentObjectRent'])) {
            echo '    <InputType>' . getInputType($deal) . '</InputType>' . "\n";
        }
        
        if (in_array($category, ['freeAppointmentObjectRent'])) {
            $hasShopWindows = getHasShopWindows($deal);
            echo '    <HasShopWindows>' . ($hasShopWindows ? 'true' : 'false') . '</HasShopWindows>' . "\n";
        }
        if (in_array($category, ['buildingRent', 'businessRent'])) {
            $hasFurnitureValue = getBooleanFieldValue($deal, 'UF_CRM_1751523003');
            echo '    <HasFurniture>' . ($hasFurnitureValue ? 'true' : 'false') . '</HasFurniture>' . "\n";
        }
        
        if (in_array($category, ['officeRent', 'freeAppointmentObjectRent'])) {
            $isLegalAddressProvided = getIsLegalAddressProvided($deal);
            echo '    <IsLegalAddressProvided>' . ($isLegalAddressProvided ? 'true' : 'false') . '</IsLegalAddressProvided>' . "\n";
            
            $waterPipesCount = getWaterPipesCount($deal);
            if ($waterPipesCount !== null) {
                echo '    <WaterPipesCount>' . $waterPipesCount . '</WaterPipesCount>' . "\n";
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
        
        echo '    <IsInHiddenBase>' . getIsInHiddenBase($deal) . '</IsInHiddenBase>' . "\n";
        
        $conditionType = getConditionType($deal);
        echo '    <ConditionType>' . $conditionType . '</ConditionType>' . "\n";

        if (in_array($category, ['officeRent', 'freeAppointmentObjectRent'])) {
            $hasInternet = getHasInternet($deal);
            echo '    <HasInternet>' . ($hasInternet ? 'true' : 'false') . '</HasInternet>' . "\n";
            
            $hasFurniture = getBooleanFieldValue($deal, 'UF_CRM_1751523003');
            echo '    <HasFurniture>' . ($hasFurniture ? 'true' : 'false') . '</HasFurniture>' . "\n";
            
            $hasTv = getHasTv($deal);
            if ($hasTv) {
                echo '    <HasTv>true</HasTv>' . "\n";
            }
            
            $hasConditioner = getHasConditioner($deal);
            if ($hasConditioner) {
                echo '    <HasConditioner>true</HasConditioner>' . "\n";
            }
            
            $hasBathtub = getHasBathtub($deal);
            if ($hasBathtub) {
                echo '    <HasBathtub>true</HasBathtub>' . "\n";
            }
            
            $hasShower = getHasShower($deal);
            if ($hasShower) {
                echo '    <HasShower>true</HasShower>' . "\n";
            }
            
            $hasFridge = getHasFridge($deal);
            echo '    <HasFridge>' . $hasFridge . '</HasFridge>' . "\n";
        }

        $shouldOutputBuilding = true;

        if ($category === 'commercialLandRent') {
            $shouldOutputBuilding = false; 
        }

        if ($shouldOutputBuilding) {
            echo '    <Building>' . "\n";
            
            if ($category === 'garageRent') {
                $gskName = getFieldValue($deal, 'UF_CRM_1762338485', '');
                if (!empty($gskName)) {
                    echo '      <Name>' . htmlspecialchars($gskName, ENT_XML1, 'UTF-8') . '</Name>' . "\n";
                }
            }
            
            echo '      <FloorsCount>' . getTotalFloors($deal) . '</FloorsCount>' . "\n";
            
            // Высота потолков
            echo '      <CeilingHeight>' . getCeilingHeight($deal) . '</CeilingHeight>' . "\n";
            
            if ($category !== 'garageRent') {
                $heatingType = getHeatingType($deal);
                if ($heatingType !== null) {
                    echo '      <HeatingType>' . $heatingType . '</HeatingType>' . "\n";
                }
            }
            
            // Парковка
            $parkingType = getParkingType($deal);
            if ($parkingType !== null) {
                echo '      <Parking>' . "\n";
                echo '        <Type>' . $parkingType . '</Type>' . "\n";
                echo '      </Parking>' . "\n";
            }
            
            // Тип здания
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

            $houseLineTypeValue = getHouseLineType($deal); 
            if ($houseLineTypeValue !== null && $houseLineTypeValue !== '') {
                echo '      <HouseLineType>' . $houseLineTypeValue . '</HouseLineType>' . "\n";
            }
            
            if ($category === 'buildingRent') {
                $ventilationType = getVentilationType($deal);
                if ($ventilationType !== null) {
                    echo '      <VentilationType>' . $ventilationType . '</VentilationType>' . "\n";
                }
                
                $conditioningType = getConditioningType($deal);
                if ($conditioningType !== null) {
                    echo '      <ConditioningType>' . $conditioningType . '</ConditioningType>' . "\n";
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
            
            echo '    </Building>' . "\n";
        }
        
        if ($category === 'garageRent') {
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
            
            echo '    </Infrastructure>' . "\n";
        }

        if (in_array($category, ['buildingRent', 'officeRent','freeAppointmentObjectRent'])) {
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
        
        if (in_array($category, ['shoppingAreaRent', 'buildingRent'])) {
            $hasShopWindows = getHasShopWindows($deal);
            echo '    <HasShopWindows>' . ($hasShopWindows ? 'true' : 'false') . '</HasShopWindows>' . "\n";
        }

        if ($category === 'buildingRent') {
            $hasInternet = getHasInternet($deal);
            echo '    <HasInternet>' . ($hasInternet ? 'true' : 'false') . '</HasInternet>' . "\n";
        }

        // Для коммерческой земли
        if ($category === 'commercialLandRent') {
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

        // Для коммерческих помещений
        if (in_array($category, ['officeRent', 'freeAppointmentObjectRent'])) {
            echo '    <AccessType>' . getHasAccessControl($deal) . '</AccessType>' . "\n";
            echo '    <WindowsViewType>' . getWindowsViewType($deal) . '</WindowsViewType>' . "\n";
            
            $hasInternet = getHasInternet($deal);
            echo '    <HasInternet>' . ($hasInternet ? 'true' : 'false') . '</HasInternet>' . "\n";
            echo '    <EngineeringCommunications>' . "\n";
            outputEngineeringCommunications($deal);
            echo '    </EngineeringCommunications>' . "\n";
            $extinguishingSystemType = getExtinguishingSystemType($deal);
            if ($extinguishingSystemType !== null) {
                echo '    <ExtinguishingSystemType>' . $extinguishingSystemType . '</ExtinguishingSystemType>' . "\n";
            }
        }

        echo '    <BargainTerms>' . "\n";
        echo '      <Price>' . $price . '</Price>' . "\n";
        echo '      <Currency>rur</Currency>' . "\n";

        $utilitiesIncluded = false;
        $includedOptions = getIncludedOptions($deal);
        if ($includedOptions !== null && is_array($includedOptions)) {
            $utilitiesIncluded = in_array('utilityCharges', $includedOptions);
        }

        echo '      <UtilitiesTerms>' . "\n";
        echo '        <IncludedInPrice>' . ($utilitiesIncluded ? 'true' : 'false') . '</IncludedInPrice>' . "\n";

        if ($utilitiesIncluded) {
            $utilitiesPrice = getFieldValue($deal, 'UF_CRM_1762856055', '');
            if (!empty($utilitiesPrice) && is_numeric($utilitiesPrice) && $utilitiesPrice > 0) {
                echo '        <Price>' . floatval($utilitiesPrice) . '</Price>' . "\n";
            }
        }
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

        $priceType = getPriceType($deal);
        if ($priceType !== null) {
            echo '      <PriceType>' . $priceType . '</PriceType>' . "\n";
        }
        
        $paymentPeriod = getPaymentPeriod($deal);
        if ($paymentPeriod !== null) {
            echo '      <PaymentPeriod>' . $paymentPeriod . '</PaymentPeriod>' . "\n";
        }
        
        $vatType = getVatType($deal);
        if ($vatType !== null) {
            echo '      <VatType>' . $vatType . '</VatType>' . "\n";
        }
        
        $leaseType = getLeaseType($deal);
        if ($leaseType !== null) {
            echo '      <LeaseType>' . $leaseType . '</LeaseType>' . "\n";
        }
        
        $includedOptions = getIncludedOptions($deal);
        if ($includedOptions !== null && !empty($includedOptions)) {
            foreach ($includedOptions as $option) {
                echo '      <IncludedOptions>' . $option . '</IncludedOptions>' . "\n";
            }
        }
        
        $minLeaseTerm = getMinLeaseTerm($deal);
        if ($minLeaseTerm !== null) {
            echo '      <MinLeaseTerm>' . $minLeaseTerm . '</MinLeaseTerm>' . "\n";
        }
        
        $securityDeposit = getDeposit($deal);
        if ($securityDeposit !== null) {
            echo '      <SecurityDeposit>' . $securityDeposit . '</SecurityDeposit>' . "\n";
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