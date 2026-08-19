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

// ФУНКЦИИ ДЛЯ АГЕНТА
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

// ФУНКЦИИ ДЛЯ КАТЕГОРИЙ ЦИАН
function getCianCommercialCategory($deal) {
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');

    $categoryMapping = [
        '1029' => 'garageRent',
        '1031' => 'businessRent',  
        '1033' => 'buildingRent', 
        '1035' => 'buildingRent',          
        '1037' => 'officeRent',
        '1039' => 'officeRent', 
        '1041' => 'buildingRent',
        '1043' => 'warehouseRent',
        '1045' => 'shoppingAreaRent'     
    ];

    return isset($categoryMapping[$realtyType]) ? $categoryMapping[$realtyType] : 'buildingRent';
}

function getCianResidentialCategory($deal) {
    $realtyTypeValue = getFieldValue($deal, 'UF_CRM_1751525313', '');

    $categoryMapping = [
        '439' => 'flatRent',
        '441' => 'roomRent',
        '1019' => 'houseRent',
        '1021' => 'countryRent',
        '1023' => 'landRent',
        '1025' => 'houseRent',
        '1027' => 'townhouseRent',
        '1029' => 'garageRent',
    ];

    if (is_numeric($realtyTypeValue) && isset($categoryMapping[$realtyTypeValue])) {
        return $categoryMapping[$realtyTypeValue];
    }

    return 'flatRent';
}

function getCianSuburbanCategory($deal) {
    $propertyType = getPropertyType($deal);
    
    if ($propertyType === 'land') {
        return 'landRent';
    } else {
        return 'houseRent';
    }
}

// ФУНКЦИИ ДЛЯ КОММЕРЧЕСКОЙ НЕДВИЖИМОСТИ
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

function getAccessType($deal) {
    $access = getFieldValue($deal, 'UF_CRM_1761832404', '');
    $mapping = [
        '1409' => 'passSystem',
        '1407' => 'free'
    ];
    return $mapping[$access] ?? 'free';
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
        '1359' => 'byProxy',
        '1361' => 'cooperative',
        '1363' => 'ownership'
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
            return 'true';
        }
    }
    return 'false';
}

function getHasCarWash($deal) {
    return checkInfrastructureField($deal, '1387');
}

function getHasAutoRepair($deal) {
    return checkInfrastructureField($deal, '1389');
}

function getHasTireService($deal) {
    return checkInfrastructureField($deal, '1391');
}

function getHasPassSystem($deal) {
    return checkInfrastructureField($deal, '1401');
}

function getHasInspectionPit($deal) {
    return checkInfrastructureField($deal, '1393');
}

function getHasCctv($deal) {
    return checkInfrastructureField($deal, '1395');
}

function getHasSecurity($deal) {
    return checkInfrastructureField($deal, '1397');
}

function getHasAutomaticGates($deal) {
    return checkInfrastructureField($deal, '1399');
}

function getHasCellarGarage($deal) {
    return checkInfrastructureField($deal, '1403');
}

function getHasLightGarage($deal) {
    $fieldValue = getFieldValue($deal, 'UF_CRM_1762516317', '');
    return ($fieldValue == '1627') ? 'true' : 'false';
}

function getHasElectricityGarage($deal) {
    $electricity = getFieldValue($deal, 'UF_CRM_1755688569', '');
    if ($electricity == '429' || $electricity == '433') {
        return 'true';
    }
    return 'false';
}

function getHasWaterGarage($deal) {
    $water = getFieldValue($deal, 'UF_CRM_1755687381', '');
    $positiveIds = ['359', '361', '363'];
    if (in_array($water, $positiveIds)) {
        return 'true';
    }
    return 'false';
}

function getHasSewerageGarage($deal) {
    $sewerage = getFieldValue($deal, 'UF_CRM_1755687287', '');
    $positiveIds = ['353', '355', '357'];
    if (in_array($sewerage, $positiveIds)) {
        return 'true';
    }
    return 'false';
}

function getHasHeatingGarage($deal) {
    $heating = getFieldValue($deal, 'UF_CRM_1755687002', '');
    return ($heating != '327') ? 'true' : 'false';
}

// ФУНКЦИИ ДЛЯ ЖИЛОЙ НЕДВИЖИМОСТИ
function getSeparateWcsCount($deal) {
    $bathroomId = getFieldValue($deal, 'UF_CRM_1751523440', '');
    if (is_array($bathroomId)) $bathroomId = !empty($bathroomId[0]) ? $bathroomId[0] : '';

    $separateMapping = [
        '163' => 1,
        '1331' => 2,
        '1335' => 1,
        '1337' => 2,
        '1339' => 2
    ];

    return $separateMapping[$bathroomId] ?? 0;
}

function getCombinedWcsCount($deal) {
    $bathroomId = getFieldValue($deal, 'UF_CRM_1751523440', '');
    if (is_array($bathroomId)) $bathroomId = !empty($bathroomId[0]) ? $bathroomId[0] : '';

    $combinedMapping = [
        '165' => 1,
        '1333' => 2,
        '1335' => 1,
        '1337' => 1,
        '1339' => 2
    ];

    return $combinedMapping[$bathroomId] ?? 0;
}

function getRoomsCount($deal) {
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    if ($realtyType == '441') {
        return 1;
    }

    $roomsValue = getFieldValue($deal, 'UF_CRM_1755596129919', '1');
    if (is_array($roomsValue)) {
        $roomsValue = !empty($roomsValue[0]) ? $roomsValue[0] : '1';
    }

    $rooms = 1;
    if (is_numeric($roomsValue)) {
        $rooms = intval($roomsValue);
    } elseif (is_string($roomsValue)) {
        if (preg_match('/(\d+)/', $roomsValue, $matches)) {
            $rooms = intval($matches[1]);
        }
    }

    if ($rooms <= 0) $rooms = 1;
    if ($rooms > 10) $rooms = 1;

    return $rooms;
}

function getLoggiasCount($deal) {
    $balconyValue = getFieldValue($deal, 'UF_CRM_1754914000616', '');
    $loggiasMapping = [
        '157' => 1,
        '189' => 2,
        '191' => 3,
        '193' => 4,
        '195' => 1,
        '197' => 1,
        '199' => 2
    ];
    if (is_numeric($balconyValue) && isset($loggiasMapping[$balconyValue])) {
        return $loggiasMapping[$balconyValue];
    }
    return 0;
}

function getBalconiesCount($deal) {
    $balconyValue = getFieldValue($deal, 'UF_CRM_1754914000616', '');
    $balconiesMapping = [
        '155' => 1,
        '183' => 2,
        '185' => 3,
        '187' => 4,
        '195' => 1,
        '197' => 2,
        '199' => 1
    ];
    if (is_numeric($balconyValue) && isset($balconiesMapping[$balconyValue])) {
        return $balconiesMapping[$balconyValue];
    }
    return 0;
}

function getWindowsViewType($deal) {
    $viewValue = getFieldValue($deal, 'UF_CRM_1755516678907', '');
    $mapping = [
        'улица' => 'street',
        'двор' => 'yard',
        'парк' => 'park',
        'река' => 'river',
        'город' => 'city',
        'во двор' => 'yard',
        'на улицу' => 'street',
        'на парк' => 'park',
        'на реку' => 'river',
        'двор и улица' => 'yardAndStreet',
        'улица и двор' => 'yardAndStreet'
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

// ФУНКЦИИ ДЛЯ ЗАГОРОДНОЙ НЕДВИЖИМОСТИ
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

function getWcLocationType($deal) {
    $bathroomId = getFieldValue($deal, 'UF_CRM_1755688652', '');
    if (is_array($bathroomId)) $bathroomId = !empty($bathroomId[0]) ? $bathroomId[0] : '';

    $bathroomMapping = [
        '435' => 'indoors',
        '437' => 'outdoors'
    ];

    return $bathroomMapping[$bathroomId] ?? null;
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

    $description = str_replace(['[', ']', '&', '№', '/', '\\', '–'], ['', '', 'и', 'номер', '', '', '-'], $description);
    $description = "ID {$deal['ID']}. " . $description;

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

    return "ID {$deal['ID']}. " . $description . ". Звоните для подробной информации!";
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

    return "ID {$deal['ID']}. " . $description . ". Звоните для подробной информации!";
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

function getPriceType($deal) {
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

function getIncludedOptions($deal) {
    $includedOptions = getFieldValue($deal, 'UF_CRM_1763039295', []);
    $includedOptionsMapping = [
        '1697' => 'operationalCosts',
        '1699' => 'utilityCharges'
    ];
    
    if (is_array($includedOptions) && !empty($includedOptions)) {
        $options = [];
        foreach ($includedOptions as $option) {
            if (isset($includedOptionsMapping[$option])) {
                $options[] = $includedOptionsMapping[$option];
            }
        }
        return !empty($options) ? $options : null;
    }
    
    return null;
}

function getUtilitiesIncludedInPrice($deal) {
    $includedOptions = getIncludedOptions($deal);
    if ($includedOptions !== null) {
        return in_array('utilityCharges', $includedOptions);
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
    return ($value === 'да');
}

function getDeposit($deal) {
    $deposit = getFieldValue($deal, 'UF_CRM_1763039576', '');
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

function getIsLegalAddressProvided($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1756121411882', '');
    return ($value == '823');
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

function getHasExtinguishingSystem($deal) {
    $fireSystem = getFieldValue($deal, 'UF_CRM_1756122373169', '');
    return ($fireSystem != '959') ? 'true' : 'false';
}

function getExtinguishingSystemType($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1756122373169', '');
    if (empty($value)) return null;
    
    $mapping = [
        '953' => 'alarm',
        '955' => 'gas',
        '957' => 'powder',
        '959' => 'no',
        '961' => 'sprinkler',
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
    return ($windowsValue == '819');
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

function getShouldPublish($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1751525957', '');
    $positiveValues = ['да', 'yes', 'true', '1', '+', 'y', 'д'];
    $lowerValue = strtolower($value);
    return in_array($lowerValue, $positiveValues);
}

function getFeedType($categoryId) {
    $mapping = [
        75 => 'commercial',
        29 => 'residential',
        65 => 'suburban'
    ];
    return $mapping[$categoryId] ?? 'commercial';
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
    
    if ($beds <= 0) $beds = 1;
    if ($beds > 10) $beds = 10;
    
    return $beds;
}

// ФУНКЦИИ ДЛЯ УЧАСТКОВ КОММЕРЧЕСКОЙ НЕДВИЖИМОСТИ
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

// ФУНКЦИИ ДЛЯ ЛИНИИ ДОМОВ И ПАРКОВКИ
function getHouseLineType($deal) {
    $lineType = getFieldValue($deal, 'UF_CRM_1761832923', '');
    $mapping = [
        '1415' => 'first',
        '1417' => 'second',
        '1419' => 'other'
    ];
    return isset($mapping[$lineType]) ? $mapping[$lineType] : null;
}

function getParkingPlacesCount($deal) {
    $places = getFieldValue($deal, 'UF_CRM_1761832994', '');
    return (!empty($places) && is_numeric($places)) ? intval($places) : null;
}

function getParkingPriceMonthly($deal) {
    $price = getFieldValue($deal, 'UF_CRM_1761833055', '');
    return (!empty($price) && is_numeric($price)) ? floatval($price) : null;
}

// ФУНКЦИИ ДЛЯ ИНФРАСТРУКТУРЫ ТОРГОВЫХ ЦЕНТРОВ
function getHasMinimarket($deal) {
    return checkInfrastructureField($deal, '1481');
}

function getHasMedicalCenter($deal) {
    return checkInfrastructureField($deal, '1451');
}

function getIsApartment($deal) {
    $status = getFieldValue($deal, 'UF_CRM_1751522740', '');
    return ($status == '245');
}

function getApartmentNumber($deal) {
    $apartment = getFieldValue($deal, 'UF_CRM_1751522496', '');
    if (is_array($apartment)) $apartment = !empty($apartment[0]) ? $apartment[0] : '';
    return !empty($apartment) ? $apartment : null;
}

// ОСНОВНОЙ КОД
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<feed>' . "\n";
echo '  <feed_version>2</feed_version>' . "\n";

$categories = [75, 29, 65];
$allDeals = [];

foreach ($categories as $categoryId) {
    $dealsParams = [
        'filter' => [
            'CATEGORY_ID' => $categoryId,
            '!STAGE_ID' => 'LOSE'
        ],
        'select' => [
            'ID', 'TITLE', 'STAGE_ID', 'CATEGORY_ID', 'OPPORTUNITY', 'ASSIGNED_BY_ID',
            'UF_CRM_1751525313', 'UF_CRM_1751523110', 'UF_CRM_1751521745',
            'UF_CRM_1751523616', 'UF_CRM_1751554338', 'UF_CRM_1759939129747',
            'UF_CRM_1751523209', 'UF_CRM_1751521608', 'UF_CRM_1751521698',
            'UF_CRM_1751522306', 'UF_CRM_1751522330', 'UF_CRM_1751522464',
            'UF_CRM_1751523003', 'UF_CRM_1755686644',
            'UF_CRM_1751521671', 'UF_CRM_1756121480', 'UF_CRM_1756121348369',
            'UF_CRM_1756121392241', 'UF_CRM_1756121411882', 'UF_CRM_1756121512930',
            'UF_CRM_1756122250407', 'UF_CRM_1756122396875', 'UF_CRM_1761832404',
            'UF_CRM_1756122333276', 'UF_CRM_1756122307056', 'UF_CRM_1755687002',
            'UF_CRM_1755688569', 'UF_CRM_1756122434291', 'UF_CRM_1761996535', 
            'UF_CRM_1761996872', 'UF_CRM_1761312547', 'UF_CRM_1761312610',
            'UF_CRM_1755596129919', 'UF_CRM_1751522418', 'UF_CRM_1754914000616',
            'UF_CRM_1751522391', 'UF_CRM_1755517959752',
            'UF_CRM_1755516678907', 'UF_CRM_1751523440', 'UF_CRM_1755599251722',
            'UF_CRM_1755518135713',
            'UF_CRM_1759148081', 'UF_CRM_1755690810', 'UF_CRM_1751523129',
            'UF_CRM_1751522199', 'UF_CRM_1755687998', 'UF_CRM_1755687596993',
            'UF_CRM_1755600351658', 'UF_CRM_1751964284577', 'UF_CRM_1755687126',
            'UF_CRM_1755687287', 'UF_CRM_1755688652', 'UF_CRM_1755687381',
            'UF_CRM_1755687659', 'UF_CRM_1751522132', 'UF_CRM_1755686836',
            'UF_CRM_1751521561', 'UF_CRM_1756125827503',
            'UF_CRM_1763036042', 'UF_CRM_1763038981', 'UF_CRM_1761832720',
            'UF_CRM_1763039114', 'UF_CRM_1763039295', 'UF_CRM_1762855333',
            'UF_CRM_1763039401', 'UF_CRM_1763039492',
            'UF_CRM_1751522910', 'UF_CRM_1751523089', 'UF_CRM_1751522831',
            'UF_CRM_1762853305', 'UF_CRM_1762853273', 'UF_CRM_1762853215',
            'UF_CRM_1751523018', 'UF_CRM_1751523072', 'UF_CRM_1751523051',
            'UF_CRM_1751522888', 'UF_CRM_1751522873',
            'UF_CRM_1762856055', 'UF_CRM_1762856577', 'UF_CRM_1755781761',
            'UF_CRM_1762850323',
            'UF_CRM_1763039576',
            'UF_CRM_1751523153',
            'UF_CRM_1761313803',
            'UF_CRM_1756122373169',
            'UF_CRM_1762522717',
            'UF_CRM_1762517314',
            'UF_CRM_1761833496',
            'UF_CRM_1761312682',
            'UF_CRM_1762338770',
            'UF_CRM_1762344128',
            'UF_CRM_1762516317',
            'UF_CRM_1762866871',
            'UF_CRM_1751525957',
            'UF_CRM_1761832923',
            'UF_CRM_1761832994',
            'UF_CRM_1761833055',
            'UF_CRM_1751522740',
            'UF_CRM_1751522496'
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
        $feedType = $deal['FEED_TYPE'];
        $address = getFieldValue($deal, 'UF_CRM_1759939129747', '');
        $cleanedAddress = cleanAddress($address);
        $coordinates = parseCoordinatesFromAddress($address);
        $price = getPrice($deal);

        if ($price === null || $price <= 0) continue;
        if (!getShouldPublish($deal)) continue;

        echo '  <object>' . "\n";

        // 1. КАТЕГОРИЯ (ПЕРВЫЙ ТЕГ ПО ДОКУМЕНТАЦИИ)
        $category = ($feedType === 'commercial') ? getCianCommercialCategory($deal) : 
                   (($feedType === 'residential') ? getCianResidentialCategory($deal) : getCianSuburbanCategory($deal));
        echo '    <Category>' . $category . '</Category>' . "\n";

        // 2. EXTERNAL_ID (ВТОРОЙ ТЕГ ПО ДОКУМЕНТАЦИИ)
        echo '    <ExternalId>' . $deal['ID'] . '</ExternalId>' . "\n";

        // 3. ОПИСАНИЕ
        $description = '';
        if ($feedType === 'suburban') {
            $propertyType = getPropertyType($deal);
            $description = ($propertyType === 'land') ? getLandDescription($deal) : getHouseDescription($deal);
        } else {
            $description = getDescription($deal);
        }
        echo '    <Description>' . htmlspecialchars($description, ENT_XML1, 'UTF-8') . '</Description>' . "\n";

        // 4. КОЛИЧЕСТВО КОМНАТ (ДЛЯ КВАРТИР)
        if ($feedType === 'residential') {
            $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
            if ($realtyType != '441') {
                echo '    <FlatRoomsCount>' . getRoomsCount($deal) . '</FlatRoomsCount>' . "\n";
            }
        }

        // 5. ДОПОЛНИТЕЛЬНЫЕ ПОЛЯ ДЛЯ КОМНАТ
        if ($feedType === 'residential') {
            $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
            if ($realtyType == '441') {
                $roomArea = getRoomArea($deal);
                if ($roomArea !== null) {
                    echo '    <RoomArea>' . $roomArea . '</RoomArea>' . "\n";
                }
                echo '    <RoomsForSaleCount>1</RoomsForSaleCount>' . "\n";
            }
        }

        // 6. КОЛИЧЕСТВО СПАЛЬНЫХ МЕСТ
        if (in_array($feedType, ['residential', 'suburban'])) {
            echo '    <BedsCount>' . getBedsCount($deal) . '</BedsCount>' . "\n";
        }

        // 7. АДРЕС
        if (!empty($cleanedAddress)) {
            echo '    <Address>' . htmlspecialchars($cleanedAddress, ENT_XML1, 'UTF-8') . '</Address>' . "\n";
        }

        // 8. КООРДИНАТЫ
        echo '    <Coordinates>' . "\n";
        echo '      <Lat>' . $coordinates['lat'] . '</Lat>' . "\n";
        echo '      <Lng>' . $coordinates['lng'] . '</Lng>' . "\n";
        echo '    </Coordinates>' . "\n";

        // 9. КАДАСТРОВЫЙ НОМЕР
        $cadastralNumber = getFieldValue($deal, 'UF_CRM_1751521608', '');
        if (is_array($cadastralNumber)) $cadastralNumber = !empty($cadastralNumber[0]) ? $cadastralNumber[0] : '';
        if (!empty($cadastralNumber)) {
            $cadastralNumber = preg_replace('/[^0-9:]/', '', $cadastralNumber);
            echo '    <CadastralNumber>' . $cadastralNumber . '</CadastralNumber>' . "\n";
        }

        // 10. ТИП КОМНАТ (ДЛЯ КВАРТИР И КОМНАТ)
        if ($feedType === 'residential') {
            $roomType = getRoomType($deal);
            if ($roomType !== null) {
                echo '    <RoomType>' . $roomType . '</RoomType>' . "\n";
            }
        }

        // 11. ОБЩАЯ ПЛОЩАДЬ
        if ($feedType !== 'suburban' || getPropertyType($deal) !== 'land') {
            $area = getTotalArea($deal);
            if ($area > 0) {
                echo '    <TotalArea>' . $area . '</TotalArea>' . "\n";
            }
        }

        // 12. ЖИЛАЯ ПЛОЩАДЬ И ПЛОЩАДЬ КУХНИ (КВАРТИРЫ)
        if ($feedType === 'residential' && getFieldValue($deal, 'UF_CRM_1751525313', '') == '439') {
            $livingArea = getFieldValue($deal, 'UF_CRM_1751522391', '');
            if (!empty($livingArea) && is_numeric($livingArea)) {
                echo '    <LivingArea>' . floatval($livingArea) . '</LivingArea>' . "\n";
            }
            
            $kitchenArea = getFieldValue($deal, 'UF_CRM_1751522418', '');
            if (!empty($kitchenArea) && is_numeric($kitchenArea)) {
                echo '    <KitchenArea>' . floatval($kitchenArea) . '</KitchenArea>' . "\n";
            }
        }

        // 13. ЭТАЖ
        if ($feedType !== 'suburban' || getPropertyType($deal) !== 'land') {
            echo '    <FloorNumber>' . getFloor($deal) . '</FloorNumber>' . "\n";
        }

        // 14. ТЕЛЕФОНЫ
        echo '    <Phones>' . "\n";
        echo '      <PhoneSchema>' . "\n";
        echo '        <CountryCode>+7</CountryCode>' . "\n";
        echo '        <Number>4991108319</Number>' . "\n";
        echo '      </PhoneSchema>' . "\n";
        echo '    </Phones>' . "\n";

        // 15. СУБАГЕНТ
        $agentInfo = getAgentInfo($deal);
        if ($agentInfo) {
            echo '    <SubAgent>' . "\n";
            echo '      <Email>mail@zelgorod.ru</Email>' . "\n";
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

        // 16. КОЛИЧЕСТВО КОМНАТ В КВАРТИРЕ (ДЛЯ КОМНАТ)
        if ($feedType === 'residential' && getFieldValue($deal, 'UF_CRM_1751525313', '') == '441') {
            echo '    <RoomsCount>' . getRoomsCount($deal) . '</RoomsCount>' . "\n";
        }

        // 17. ЛОДЖИИ И БАЛКОНЫ
        if ($feedType === 'residential') {
            $loggiasCount = getLoggiasCount($deal);
            if ($loggiasCount > 0) {
                echo '    <LoggiasCount>' . $loggiasCount . '</LoggiasCount>' . "\n";
            }
            
            $balconiesCount = getBalconiesCount($deal);
            if ($balconiesCount > 0) {
                echo '    <BalconiesCount>' . $balconiesCount . '</BalconiesCount>' . "\n";
            }
        }

        // 18. ВИД ИЗ ОКОН
        if ($feedType === 'residential') {
            echo '    <WindowsViewType>' . getWindowsViewType($deal) . '</WindowsViewType>' . "\n";
        }

        // 19. САНУЗЛЫ
        if ($feedType === 'residential') {
            $separateWcsCount = getSeparateWcsCount($deal);
            $combinedWcsCount = getCombinedWcsCount($deal);
            
            if ($separateWcsCount > 0) {
                echo '    <SeparateWcsCount>' . $separateWcsCount . '</SeparateWcsCount>' . "\n";
            }
            if ($combinedWcsCount > 0) {
                echo '    <CombinedWcsCount>' . $combinedWcsCount . '</CombinedWcsCount>' . "\n";
            }
        }

        // 20. ТИП РЕМОНТА
        if ($feedType === 'residential') {
            echo '    <RepairType>' . getRepairType($deal) . '</RepairType>' . "\n";
        } elseif ($feedType === 'commercial') {
            $conditionType = getConditionType($deal);
            echo '    <ConditionType>' . $conditionType . '</ConditionType>' . "\n";
        } elseif ($feedType === 'suburban' && getPropertyType($deal) === 'house') {
            $repairType = getRepairType($deal);
            if ($repairType !== null) {
                echo '    <RepairType>' . $repairType . '</RepairType>' . "\n";
            }
        }

        // 21. УДОБСТВА ДЛЯ ЖИЛОЙ НЕДВИЖИМОСТИ
        if ($feedType === 'residential') {
            if (getHasInternet($deal)) echo '    <HasInternet>true</HasInternet>' . "\n";
            echo '    <HasFurniture>' . (getHasFurniture($deal) ? 'true' : 'false') . '</HasFurniture>' . "\n";
            echo '    <HasPhone>false</HasPhone>' . "\n";
            if (getHasKitchenFurniture($deal)) echo '    <HasKitchenFurniture>true</HasKitchenFurniture>' . "\n";
            if (getHasTv($deal)) echo '    <HasTv>true</HasTv>' . "\n";
            if (getHasWasher($deal)) echo '    <HasWasher>true</HasWasher>' . "\n";
            if (getHasConditioner($deal)) echo '    <HasConditioner>true</HasConditioner>' . "\n";
            if (getHasRamp($deal)) echo '    <HasRamp>true</HasRamp>' . "\n";
            if (getHasBathtub($deal)) echo '    <HasBathtub>true</HasBathtub>' . "\n";
            if (getHasShower($deal)) echo '    <HasShower>true</HasShower>' . "\n";
            if (getHasDishwasher($deal)) echo '    <HasDishwasher>true</HasDishwasher>' . "\n";
            echo '    <PetsAllowed>' . (getPetsAllowed($deal) ? 'true' : 'false') . '</PetsAllowed>' . "\n";
            echo '    <HasFridge>true</HasFridge>' . "\n";
            echo '    <ChildrenAllowed>' . (getChildrenAllowed($deal) ? 'true' : 'false') . '</ChildrenAllowed>' . "\n";
        }

        // 22. ВИДЕО
        $videoUrl = getFieldValue($deal, 'UF_CRM_1755686644', '');
        if (!empty($videoUrl)) {
            echo '    <Videos>' . "\n";
            echo '      <VideoSchema>' . "\n";
            echo '        <Url>' . htmlspecialchars($videoUrl, ENT_XML1, 'UTF-8') . '</Url>' . "\n";
            echo '      </VideoSchema>' . "\n";
            echo '    </Videos>' . "\n";
        }

        // 23. ЗДАНИЕ (ПО ДОКУМЕНТАЦИИ ЭТОТ БЛОК ДОЛЖЕН БЫТЬ ЗДЕСЬ)
        echo '    <Building>' . "\n";
        
        if ($feedType !== 'suburban' || getPropertyType($deal) !== 'land') {
            echo '      <FloorsCount>' . getTotalFloors($deal) . '</FloorsCount>' . "\n";
        }
        
        $buildingTotalArea = getTotalArea($deal);
        if ($buildingTotalArea > 0) {
            echo '      <TotalArea>' . $buildingTotalArea . '</TotalArea>' . "\n";
        }
        
        if ($feedType === 'commercial') {
            $heatingType = getHeatingType($deal);
            if ($heatingType !== null) {
                echo '      <HeatingType>' . $heatingType . '</HeatingType>' . "\n";
            }
        }
        
        if ($feedType === 'suburban' && getPropertyType($deal) === 'house') {
            $buildYear = getBuildYear($deal);
            if ($buildYear !== null) {
                echo '      <BuildYear>' . $buildYear . '</BuildYear>' . "\n";
            }
        }
        
        if ($feedType !== 'suburban' || getPropertyType($deal) !== 'land') {
            echo '      <CeilingHeight>' . getCeilingHeight($deal) . '</CeilingHeight>' . "\n";
        }
        
        // ТИП ЗДАНИЯ ДЛЯ КОММЕРЧЕСКОЙ НЕДВИЖИМОСТИ
        if ($feedType === 'commercial' && $category === 'buildingRent') {
            $buildingType = getBuildingType($deal);
            if ($buildingType !== null) {
                echo '      <Type>' . $buildingType . '</Type>' . "\n";
            }
            
            // ЛИНИЯ ДОМОВ
            $houseLineType = getHouseLineType($deal);
            if ($houseLineType !== null) {
                echo '      <HouseLineType>' . $houseLineType . '</HouseLineType>' . "\n";
            }
        }
        
        echo '    </Building>' . "\n";

        // 24. ДОПОЛНИТЕЛЬНЫЕ ТЕГИ ДЛЯ КОММЕРЧЕСКОЙ НЕДВИЖИМОСТИ
        if ($feedType === 'commercial') {
            // ДЛЯ ОФИСОВ И ПСН
            if (in_array($category, ['officeRent', 'freeAppointmentObjectRent'])) {
                $layout = getLayout($deal);
                if ($layout !== null) {
                    echo '    <Layout>' . $layout . '</Layout>' . "\n";
                }
            }
            
            // ДЛЯ ОФИСОВ
            if ($category === 'officeRent') {
                echo '    <FurniturePresence>' . (getHasFurniture($deal) ? 'yes' : 'no') . '</FurniturePresence>' . "\n";
                echo '    <IsLegalAddressProvided>' . (getIsLegalAddressProvided($deal) ? 'true' : 'false') . '</IsLegalAddressProvided>' . "\n";
                
                $waterPipesCount = getWaterPipesCount($deal);
                if ($waterPipesCount !== null) {
                    echo '    <WaterPipesCount>' . $waterPipesCount . '</WaterPipesCount>' . "\n";
                }
                
                // ТИП ВХОДА
                $inputType = getInputType($deal);
                echo '    <InputType>' . $inputType . '</InputType>' . "\n";
                
                // ТИП ДОСТУПА
                $accessType = getAccessType($deal);
                echo '    <AccessType>' . $accessType . '</AccessType>' . "\n";
            }
            
            // ДЛЯ ПСН
            if ($category === 'freeAppointmentObjectRent') {
                $inputType = getInputType($deal);
                echo '    <InputType>' . $inputType . '</InputType>' . "\n";
                
                if (getHasShopWindows($deal)) {
                    echo '    <HasShopWindows>true</HasShopWindows>' . "\n";
                }
                
                echo '    <IsLegalAddressProvided>' . (getIsLegalAddressProvided($deal) ? 'true' : 'false') . '</IsLegalAddressProvided>' . "\n";
                
                $waterPipesCount = getWaterPipesCount($deal);
                if ($waterPipesCount !== null) {
                    echo '    <WaterPipesCount>' . $waterPipesCount . '</WaterPipesCount>' . "\n";
                }
            }
            
            // ДЛЯ ГАРАЖЕЙ
            if ($category === 'garageRent') {
                echo '    <Garage>' . "\n";
                echo '      <Type>' . getGarageType($deal) . '</Type>' . "\n";
                $material = getGarageMaterial($deal);
                if ($material !== null) {
                    echo '      <Material>' . $material . '</Material>' . "\n";
                }
                echo '      <Status>' . getGarageStatus($deal) . '</Status>' . "\n";
                echo '    </Garage>' . "\n";
                
                // КОММУНИКАЦИИ ГАРАЖА
                echo '    <HasLight>' . getHasLightGarage($deal) . '</HasLight>' . "\n";
                echo '    <HasElectricity>' . getHasElectricityGarage($deal) . '</HasElectricity>' . "\n";
                echo '    <HasHeating>' . getHasHeatingGarage($deal) . '</HasHeating>' . "\n";
                echo '    <HasWater>' . getHasWaterGarage($deal) . '</HasWater>' . "\n";
                echo '    <HasExtinguishingSystem>' . getHasExtinguishingSystem($deal) . '</HasExtinguishingSystem>' . "\n";
            }
        }

        // 25. ФОТОГРАФИИ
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

        // 26. УЧАСТОК ДЛЯ ЗАГОРОДНОЙ НЕДВИЖИМОСТИ
        if ($feedType === 'suburban') {
            $landArea = getLandArea($deal);
            if ($landArea !== null) {
                echo '    <Land>' . "\n";
                echo '      <Area>' . $landArea . '</Area>' . "\n";
                echo '      <AreaUnitType>' . ($landArea >= 10000 ? 'hectare' : 'sotka') . '</AreaUnitType>' . "\n";
                
                if (getPropertyType($deal) === 'land') {
                    echo '      <Status>' . getLandCategory($deal) . '</Status>' . "\n";
                } else {
                    echo '      <Status>' . getPermittedLandUse($deal) . '</Status>' . "\n";
                }
                echo '    </Land>' . "\n";
            }
            
            // ДЛЯ ДОМОВ
            if (getPropertyType($deal) === 'house') {
                $bedroomsCount = getHouseRoomsCount($deal);
                if ($bedroomsCount !== null) {
                    echo '    <BedroomsCount>' . $bedroomsCount . '</BedroomsCount>' . "\n";
                }
                
                $wcLocation = getWcLocationType($deal);
                if ($wcLocation !== null) {
                    echo '    <WcLocationType>' . $wcLocation . '</WcLocationType>' . "\n";
                }
            }
        }

        // 27. УСЛОВИЯ СДЕЛКИ
        echo '    <BargainTerms>' . "\n";
        echo '      <Price>' . $price . '</Price>' . "\n";
        
        // ТИП ЦЕНЫ ДЛЯ КОММЕРЧЕСКОЙ НЕДВИЖИМОСТИ
        if ($feedType === 'commercial') {
            $priceType = getPriceType($deal);
            if ($priceType !== null) {
                echo '      <PriceType>' . $priceType . '</PriceType>' . "\n";
            }
        }
        
        echo '      <Currency>rur</Currency>' . "\n";
        
        // КОММУНАЛЬНЫЕ УСЛУГИ
        $utilitiesIncluded = getUtilitiesIncludedInPrice($deal);
        echo '      <UtilitiesTerms>' . "\n";
        echo '        <IncludedInPrice>' . ($utilitiesIncluded ? 'true' : 'false') . '</IncludedInPrice>' . "\n";
        
        $utilitiesPrice = getFieldValue($deal, 'UF_CRM_1762856055', '');
        if ($utilitiesIncluded && !empty($utilitiesPrice) && is_numeric($utilitiesPrice) && $utilitiesPrice > 0) {
            echo '        <Price>' . floatval($utilitiesPrice) . '</Price>' . "\n";
        }
        echo '      </UtilitiesTerms>' . "\n";
        
        echo '      <BargainAllowed>' . (getBargainAllowed($deal) ? 'true' : 'false') . '</BargainAllowed>' . "\n";
        
        $leaseTermType = getLeaseTermType($deal);
        echo '      <LeaseTermType>' . ($leaseTermType !== null ? $leaseTermType : 'longTerm') . '</LeaseTermType>' . "\n";
        
        $prepayMonths = getPrepayMonths($deal);
        if ($prepayMonths !== null) {
            echo '      <PrepayMonths>' . $prepayMonths . '</PrepayMonths>' . "\n";
        }
        
        $deposit = getDeposit($deal);
        if ($deposit !== null) {
            echo '      <Deposit>' . $deposit . '</Deposit>' . "\n";
        }
        
        $clientFee = getClientFee($deal);
        echo '      <ClientFee>' . ($clientFee !== null ? $clientFee : '100') . '</ClientFee>' . "\n";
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
        
        // ДОПОЛНИТЕЛЬНЫЕ ПОЛЯ ДЛЯ КОММЕРЧЕСКОЙ НЕДВИЖИМОСТИ
        if ($feedType === 'commercial') {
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
            
            if (getHasGracePeriod($deal)) {
                echo '      <HasGracePeriod>true</HasGracePeriod>' . "\n";
            }
            
            $securityDeposit = getDeposit($deal);
            if ($securityDeposit !== null) {
                echo '      <SecurityDeposit>' . $securityDeposit . '</SecurityDeposit>' . "\n";
            }
        }
        
        // ДЛЯ КОМНАТ
        if ($feedType === 'residential' && getFieldValue($deal, 'UF_CRM_1751525313', '') == '441') {
            echo '      <TenantsType>any</TenantsType>' . "\n";
        }
        
        echo '    </BargainTerms>' . "\n";

        // 28. УСЛОВИЯ РАЗМЕЩЕНИЯ
        echo '    <PublishTerms>' . "\n";
        echo '      <Terms>' . "\n";
        echo '        <PublishTermSchema>' . "\n";
        echo '          <IgnoreServicePackages>true</IgnoreServicePackages>' . "\n";
        echo '        </PublishTermSchema>' . "\n";
        echo '      </Terms>' . "\n";
        echo '      <PromotionType>basic</PromotionType>' . "\n";
        echo '    </PublishTerms>' . "\n";

        echo '  </object>' . "\n";
    }
}

echo '</feed>';