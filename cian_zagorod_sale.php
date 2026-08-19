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

function getCianSuburbanCategory($deal) {
    $propertyType = getPropertyType($deal);
    
    if ($propertyType === 'land') {
        return 'landRent';
    } else {
        return 'houseRent';
    }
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

// ФУНКЦИИ ДЛЯ ЗАГОРОДНОЙ АРЕНДЫ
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
        '435' => 'indoors',   // В помещении
        '437' => 'outdoors'   // На улице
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
    return checkInfrastructureField($deal, '1403'); // Погреб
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

function getHasDishwasher($deal) {
    return getBooleanFieldValue($deal, 'UF_CRM_1751523018');
}

function getPetsAllowed($deal) {
    $propertyType = getPropertyType($deal);
    return ($propertyType === 'house') ? getBooleanFieldValue($deal, 'UF_CRM_1751523072') : false;
}

function getChildrenAllowed($deal) {
    $propertyType = getPropertyType($deal);
    return ($propertyType === 'house') ? getBooleanFieldValue($deal, 'UF_CRM_1751523051') : false;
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

function getShouldPublish($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1751525957', '');
    $positiveValues = ['да', 'yes', 'true', '1', '+', 'y', 'д'];
    $lowerValue = strtolower($value);
    
    return in_array($lowerValue, $positiveValues);
}

function getIsInHiddenBase($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1766594269', '');
    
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

// Только загородная недвижимость (воронка 65)
$categoryId = 65;
$allDeals = [];

$dealsParams = [
    'filter' => [
        'CATEGORY_ID' => $categoryId,
        '!STAGE_ID' => 'LOSE'
    ],
    'select' => [
        'ID', 'TITLE', 'STAGE_ID', 'CATEGORY_ID', 'OPPORTUNITY', 'ASSIGNED_BY_ID',
        // Основные поля
        'UF_CRM_1751525313', 'UF_CRM_1751523110', 'UF_CRM_1751521745',
        'UF_CRM_1751523616', 'UF_CRM_1751554338', 'UF_CRM_1759939129747',
        'UF_CRM_1751523209', 'UF_CRM_1751521608', 'UF_CRM_1751521698',
        'UF_CRM_1751522306', 'UF_CRM_1751522330', 'UF_CRM_1751522464',
        'UF_CRM_1751523003', 'UF_CRM_1755686644',
        // Поля для загородной аренды
        'UF_CRM_1759148081', 'UF_CRM_1755690810', 'UF_CRM_1751523129',
        'UF_CRM_1751522199', 'UF_CRM_1755687998', 'UF_CRM_1755687596993',
        'UF_CRM_1755600351658', 'UF_CRM_1751964284577', 'UF_CRM_1755687126',
        'UF_CRM_1755687287', 'UF_CRM_1755688652', 'UF_CRM_1755687381',
        'UF_CRM_1755687659', 'UF_CRM_1751522132', 'UF_CRM_1755686836',
        'UF_CRM_1751521561', 'UF_CRM_1756125827503',
        // Поля для удобств
        'UF_CRM_1751522910', 'UF_CRM_1751523089', 'UF_CRM_1751522831',
        'UF_CRM_1762853305', 'UF_CRM_1762853273', 'UF_CRM_1751523018',
        'UF_CRM_1751523072', 'UF_CRM_1751523051', 'UF_CRM_1751522888',
        'UF_CRM_1751522873', 'UF_CRM_1751522857',
        // Поля для условий аренды
        'UF_CRM_1762856055', 'UF_CRM_1762856577', 'UF_CRM_1751523153',
        'UF_CRM_1762850323', 'UF_CRM_1762855333',
        // Дополнительные поля
        'UF_CRM_1755596129919', 'UF_CRM_1751525957',
        'UF_CRM_1762868200', 'UF_CRM_1762868252', 'UF_CRM_1762868303',
        'UF_CRM_1766594269', 'UF_CRM_1756124608986', 'UF_CRM_1762866871',
        'UF_CRM_1763039492'
    ],
    'order' => ['ID' => 'DESC']
];

$dealsData = makeBitrixRequest('crm.deal.list', $dealsParams);

if ($dealsData && isset($dealsData['result']) && !empty($dealsData['result'])) {
    foreach ($dealsData['result'] as $deal) {
        $deal['FEED_TYPE'] = 'suburban'; // Явно указываем тип фида
        $allDeals[] = $deal;
    }
}

if (!empty($allDeals)) {
    foreach ($allDeals as $deal) {
        $feedType = 'suburban'; // Всегда suburban для этого фида
        $address = getFieldValue($deal, 'UF_CRM_1759939129747', '');
        $cleanedAddress = cleanAddress($address);
        $coordinates = parseCoordinatesFromAddress($address);
        $price = getPrice($deal);
        $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');

        if ($price === null || $price <= 0) continue;

        echo '  <object>' . "\n";
        echo '    <Category>' . getCianSuburbanCategory($deal) . '</Category>' . "\n";
        echo '    <ExternalId>' . $deal['ID'] . '</ExternalId>' . "\n";

        $description = '';
        $propertyType = getPropertyType($deal);
        if ($propertyType === 'land') {
            $description = getLandDescription($deal);
        } else {
            $description = getHouseDescription($deal);
        }
        echo '    <Description>' . htmlspecialchars($description, ENT_XML1, 'UTF-8') . '</Description>' . "\n";

        echo '    <BedsCount>' . getBedsCount($deal) . '</BedsCount>' . "\n";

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
        
        if ($propertyType === 'house') {
            $settlementName = getFieldValue($deal, 'UF_CRM_1755690810');
            if (!empty($settlementName)) {
                echo '    <SettlementName>' . htmlspecialchars($settlementName, ENT_XML1, 'UTF-8') . '</SettlementName>' . "\n";
            }
        }

        // Общая площадь
        $totalAreaValue = null;
        if ($propertyType === 'house') {
            $totalAreaValue = getHouseArea($deal);
        }
        
        if ($totalAreaValue !== null && $totalAreaValue > 0) {
            echo '    <TotalArea>' . $totalAreaValue . '</TotalArea>' . "\n";
        }

        // Информация о субагенте
        $agentInfo = getAgentInfo($deal);
        if ($agentInfo) {
            echo '    <SubAgent>' . "\n";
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
        
        if ($propertyType === 'house') {
            $bedroomsCount = getHouseRoomsCount($deal);
            if ($bedroomsCount !== null) {
                echo '    <BedroomsCount>' . $bedroomsCount . '</BedroomsCount>' . "\n";
            }
            
            $wcLocationType = getWcLocationType($deal);
            if ($wcLocationType !== null) {
                echo '    <WcLocationType>' . $wcLocationType . '</WcLocationType>' . "\n";
            }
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
        
        echo '    <IsInHiddenBase>' . getIsInHiddenBase($deal) . '</IsInHiddenBase>' . "\n";

        // Ремонт для домов
        if ($propertyType === 'house') {
            $repairType = getHouseRepairType($deal);
            if ($repairType !== null) {
                echo '    <RepairType>' . $repairType . '</RepairType>' . "\n";
            }
            
            $heatingType = getHeatingTypeForHouse($deal);
            echo '    <HeatingType>' . $heatingType . '</HeatingType>' . "\n";

            // Удобства для домов
            $hasInternet = getHasInternet($deal);
            echo '    <HasInternet>' . ($hasInternet ? 'true' : 'false') . '</HasInternet>' . "\n";

            $hasFurniture = getBooleanFieldValue($deal, 'UF_CRM_1751523003');
            echo '    <HasFurniture>' . ($hasFurniture ? 'true' : 'false') . '</HasFurniture>' . "\n";

            $hasKitchenFurniture = getHasKitchenFurniture($deal);
            echo '    <HasKitchenFurniture>' . ($hasKitchenFurniture ? 'true' : 'false') . '</HasKitchenFurniture>' . "\n";

            $hasTv = getHasTv($deal);
            echo '    <HasTv>' . ($hasTv ? 'true' : 'false') . '</HasTv>' . "\n";

            $hasWasher = getHasWasher($deal);
            echo '    <HasWasher>' . ($hasWasher ? 'true' : 'false') . '</HasWasher>' . "\n";

            $hasConditioner = getHasConditioner($deal);
            echo '    <HasConditioner>' . ($hasConditioner ? 'true' : 'false') . '</HasConditioner>' . "\n";

            $hasBathtub = getHasBathtub($deal);
            echo '    <HasBathtub>' . ($hasBathtub ? 'true' : 'false') . '</HasBathtub>' . "\n";

            $hasShower = getHasShower($deal);
            echo '    <HasShower>' . ($hasShower ? 'true' : 'false') . '</HasShower>' . "\n";

            $hasBathhouse = getHasBathhouse($deal);
            echo '    <HasBathhouse>' . ($hasBathhouse ? 'true' : 'false') . '</HasBathhouse>' . "\n";

            $hasGarage = getHasGarage($deal);
            echo '    <HasGarage>' . ($hasGarage ? 'true' : 'false') . '</HasGarage>' . "\n";

            $hasPool = getHasPool($deal);
            echo '    <HasPool>' . ($hasPool ? 'true' : 'false') . '</HasPool>' . "\n";

            $hasDishwasher = getHasDishwasher($deal);
            echo '    <HasDishwasher>' . ($hasDishwasher ? 'true' : 'false') . '</HasDishwasher>' . "\n";

            $hasFridge = getHasFridge($deal);
            echo '    <HasFridge>' . $hasFridge . '</HasFridge>' . "\n";

            $petsAllowed = getPetsAllowed($deal);
            echo '    <PetsAllowed>' . ($petsAllowed ? 'true' : 'false') . '</PetsAllowed>' . "\n";

            $childrenAllowed = getChildrenAllowed($deal);
            echo '    <ChildrenAllowed>' . ($childrenAllowed ? 'true' : 'false') . '</ChildrenAllowed>' . "\n";
        }

        // Секция Building для домов
        if ($propertyType === 'house') {
            echo '    <Building>' . "\n";
            
            $totalFloors = getTotalFloors($deal);
            if ($totalFloors !== null && $totalFloors > 0) {
                echo '      <FloorsCount>' . $totalFloors . '</FloorsCount>' . "\n";
            }
            
            $ceilingHeight = getCeilingHeight($deal);
            if ($ceilingHeight > 0) {
                echo '      <CeilingHeight>' . $ceilingHeight . '</CeilingHeight>' . "\n";
            }
            
            $buildYear = getBuildYear($deal);
            if ($buildYear !== null) {
                echo '      <BuildYear>' . $buildYear . '</BuildYear>' . "\n";
            }
            
            $materialType = getWallsType($deal); 
            if ($materialType !== null) {
                echo '      <MaterialType>' . $materialType . '</MaterialType>' . "\n";
            }
            
            echo '    </Building>' . "\n";
        }

        // Участок
        $landArea = getLandArea($deal);
        if ($landArea !== null) {
            echo '    <Land>' . "\n";
            echo '      <Area>' . $landArea . '</Area>' . "\n";
            echo '      <AreaUnitType>' . ($landArea >= 10000 ? 'hectare' : 'sotka') . '</AreaUnitType>' . "\n";
            
            if ($propertyType === 'land') {
                echo '      <Status>' . getLandCategory($deal) . '</Status>' . "\n";
            } else {
                echo '      <Status>' . getPermittedLandUse($deal) . '</Status>' . "\n";
            }
            
            echo '    </Land>' . "\n";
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

        $hasGracePeriod = getHasGracePeriod($deal);
        echo '      <HasGracePeriod>' . $hasGracePeriod . '</HasGracePeriod>' . "\n";

        echo '    </BargainTerms>' . "\n";

        // Условия публикации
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