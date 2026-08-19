<?php
// ОЧИСТКА ВСЕХ БУФЕРОВ
while (ob_get_level()) ob_end_clean();
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
header('Content-Type: text/xml; charset=utf-8');

$webhookUrl = "https://zelgorod.bitrix24.ru/rest/1/witt3uq8qpycotyq/";

$startTime = microtime(true);
$baseMemory = memory_get_usage();


function makeBitrixRequest($method, $params = []) {
     global $webhookUrl, $startTime, $baseMemory;

     $startTimeLocal = microtime(true);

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
    $data = json_decode($response, true);

    $time = round(microtime(true) - $startTime, 4);
    $timeLocal = round(microtime(true) - $startTimeLocal, 4);
    $memory = round((memory_get_usage() - $baseMemory) / 1024 / 1024, 3);

    echo "\n<!-- Request: {$url} | Duration: {$timeLocal} | Time: {$time} sec | Memory: {$memory} MB -->";

    return $data;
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

function getLocalityFromAddress($address) {
    $cleanedAddress = cleanAddress($address);
    
    if (empty($cleanedAddress)) {
        return 'Москва';
    }
    
    if (strpos($cleanedAddress, 'Москва') !== false && strpos($cleanedAddress, 'Московская область') === false) {
        return 'Москва';
    }
    
    $parts = array_map('trim', explode(',', $cleanedAddress));
    
    $streetTypes = [
        'улица', 'ул.', 'проспект', 'пр-т', 'проезд', 'пр-д', 'переулок', 'пер.',
        'шоссе', 'бульвар', 'б-р', 'набережная', 'наб.', 'площадь', 'пл.',
        'аллея', 'линия', 'тупик', 'туп.', 'Колхозная', 'Советская', 'Ленина',
        'Мира', 'Гагарина', 'Победы', 'Школьная', 'Лесная', 'Полевая', 'Садовая',
        'Центральная', 'Новая', 'Старая', 'Молодежная', 'Заречная'
    ];
    
    $localities = [
        'Москва', 'Клин', 'Солнечногорск', 'Зеленоград', 'Красногорск', 'Химки', 
        'Мытищи', 'Балашиха', 'Подольск', 'Королёв', 'Люберцы', 'Одинцово', 
        'Электросталь', 'Коломна', 'Серпухов', 'Орехово-Зуево', 'Ногинск', 
        'Сергиев Посад', 'Щёлково', 'Жуковский', 'Пушкино', 'Воскресенск', 
        'Домодедово', 'Раменское', 'Реутов', 'Долгопрудный', 'Чехов', 'Наро-Фоминск', 
        'Лобня', 'Егорьевск', 'Ступино', 'Дмитров', 'Павловский Посад', 'Истра', 'Видное',
        'Высоковск',
        
        'Шипулино', 'Соково', 'Брёхово', 'Брехово', 'Ложки', 'Миронцево',
        'Алабушево', 'Андреевка', 'Жаворонки', 'Заречье', 'Крекшино',
        'Развилка', 'Румянцево', 'Толстопальцево', 'Томилино', 'Сабурово',
        'Горки-10', 'Новоглаголево', 'Новодрожжино', 'Новоивановское',
        'Путилково', 'Нахабино', 'Опалиха', 'Павшинская Пойма'
    ];
    
    foreach ($parts as $part) {
        if (preg_match('/(посёлок\s+городского\s+типа\s+[А-ЯЁ][а-яё\-]+)/ui', $part, $matches)) {
            return trim($matches[1]);
        }
        
        if (preg_match('/(деревня|посёлок|поселок|пгт|село|д\.|п\.|с\.)\s+([А-ЯЁ][а-яё\-]+)/ui', $part, $matches)) {
            return trim($matches[0]);
        }
        
        if (preg_match('/(город|г\.)\s+([А-ЯЁ][а-яё\-]+)/ui', $part, $matches)) {
            return trim($matches[2]);
        }
    }

    foreach ($parts as $part) {
        foreach ($localities as $locality) {
            if (strpos($part, $locality) !== false) {
                $isStreet = false;
                foreach ($streetTypes as $streetType) {
                    if (strpos($part, $streetType) !== false && strpos($part, $locality) !== false) {
                        continue;
                    }
                }
                return $locality;
            }
        }
    }

    foreach ($parts as $part) {
        if (strpos($part, 'городской округ') !== false) {
            $cityPart = str_replace('городской округ', '', $part);
            $cityPart = trim($cityPart);
            $cityPart = preg_replace('/\s*[0-9].*$/', '', $cityPart);
            if (!empty($cityPart) && !strpos($cityPart, 'Московская')) {
                return $cityPart;
            }
        }
    }
    
    if (count($parts) >= 3) {
        $thirdPart = $parts[2];
        
        $isStreet = false;
        foreach ($streetTypes as $streetType) {
            if (stripos($thirdPart, $streetType) !== false) {
                $isStreet = true;
                break;
            }
        }
        
        if (!$isStreet) {
            $thirdPart = preg_replace('/\s*[0-9].*$/', '', $thirdPart);
            $thirdPart = trim($thirdPart);
            
            if (!empty($thirdPart) && strpos($thirdPart, 'область') === false) {
                return $thirdPart;
            }
        }
    }
    
    if (count($parts) >= 2) {
        $secondPart = $parts[1];
        
        $isStreet = false;
        foreach ($streetTypes as $streetType) {
            if (stripos($secondPart, $streetType) !== false) {
                $isStreet = true;
                break;
            }
        }
        
        if (!$isStreet) {
            $secondPart = preg_replace('/^г\.?\s*/u', '', $secondPart);
            $secondPart = preg_replace('/\s*[0-9].*$/', '', $secondPart);
            $secondPart = trim($secondPart);
            if (!empty($secondPart) && strpos($secondPart, 'область') === false) {
                return $secondPart;
            }
        }
    }
    
    return 'Московская область';
}

function getFeedType($categoryId) {
    $mapping = [
        69 => 'commercial',
        1 => 'residential',
        61 => 'suburban'
    ];
    return $mapping[$categoryId] ?? 'commercial';
}

// ========== ТИП СДЕЛКИ ==========
function getDealType($deal) {
    return 'продажа';
}

// ========== ТИП АРЕНДЫ ДЛЯ ЖИЛОЙ ==========
function getResidentialDealStatus($deal) {
    return 'прямая продажа';
}

// ========== ТИП АРЕНДЫ ДЛЯ КОММЕРЧЕСКОЙ ==========
function getCommercialDealStatus($deal) {
    $rentType = getFieldValue($deal, 'UF_CRM_1756122509790', '');
    $rentMapping = [
        '981' => 'reassignment',
        '983' => 'sale'
    ];
    return isset($rentMapping[$rentType]) ? $rentMapping[$rentType] : 'sale';
}

// ========== ФОРМА НАЛОГООБЛОЖЕНИЯ ==========
function getTaxationForm($deal) {
    $vatType = getFieldValue($deal, 'UF_CRM_1761832720', '');
    $vatMapping = [
        '1411' => 'НДС',
        '1413' => 'УСН'
    ];
    return isset($vatMapping[$vatType]) ? $vatMapping[$vatType] : null;
}

// ========== КОМИССИЯ ==========
function getCommission($deal) {
    $agentFee = getFieldValue($deal, 'UF_CRM_1762856577', '');
    if (is_array($agentFee)) {
        $agentFee = !empty($agentFee[0]) ? $agentFee[0] : '';
    }
    if (!empty($agentFee) && is_numeric($agentFee) && $agentFee > 0) {
        return intval($agentFee);
    }
    return null;
}

// ========== ОБЕСПЕЧИТЕЛЬНЫЙ ПЛАТЕЖ ==========
function getSecurityPayment($deal) {
    $securityDeposit = getFieldValue($deal, 'UF_CRM_1763039576', '');
    if (is_array($securityDeposit)) {
        $securityDeposit = !empty($securityDeposit[0]) ? $securityDeposit[0] : '';
    }
    
    if (!empty($securityDeposit) && is_numeric($securityDeposit) && $securityDeposit > 0) {
        $price = getPrice($deal);
        if ($price > 0) {
            $securityPercent = ($securityDeposit / $price) * 100;
            $result = intval(round($securityPercent));
            return min($result, 600);
        }
    }
    return null;
}
function getRentDeposit($deal) {
    $deposit = getFieldValue($deal, 'UF_CRM_1762856055', '');
    
    if (!empty($deposit) && is_numeric($deposit) && $deposit > 0) {
        return intval($deposit); 
    }
    
    return null; 
}
// ========== ЗАЛОГ ==========
function getRentPledge($deal) {
    $deposit = getFieldValue($deal, 'UF_CRM_1762856055', '');

    if (!empty($deposit) && is_numeric($deposit) && $deposit > 0) {
        return 'да'; 
    }
    
    return 'нет'; 
}

// ========== ПРЕДОПЛАТА ==========
function getPrepayment($deal) {
    $prepay = getFieldValue($deal, 'UF_CRM_1762850323', '');
    if (is_array($prepay)) $prepay = !empty($prepay[0]) ? $prepay[0] : '';

    if (!empty($prepay) && is_numeric($prepay) && $prepay > 0) {

        $prepayPercent = $prepay * 100; 
        return min($prepayPercent, 100); 
    }
    return null;
}

// ========== КОММУНАЛЬНЫЕ УСЛУГИ ==========
function getUtilitiesIncluded($deal) {
    $field = $deal['UF_CRM_1763039295'] ?? ''; 
    
    if (empty($field)) return 'нет';

    if (is_array($field)) {
        return in_array('1699', $field) ? 'да' : 'нет';
    }

    if (is_string($field) && strpos($field, ',') !== false) {
        $values = explode(',', $field);
        $values = array_map('trim', $values);
        return in_array('1699', $values) ? 'да' : 'нет';
    }

    return ($field == '1699') ? 'да' : 'нет';
}

function getElectricityIncluded($deal) {
    $field = $deal['UF_CRM_1763039295'] ?? '';
    
    if (empty($field)) return 'нет';
    
    if (is_array($field)) {
        return in_array('1697', $field) ? 'да' : 'нет';
    }
    
    if (is_string($field) && strpos($field, ',') !== false) {
        $values = explode(',', $field);
        $values = array_map('trim', $values);
        return in_array('1697', $values) ? 'да' : 'нет';
    }
    
    return ($field == '1697') ? 'да' : 'нет';
}


// ========== ПРЕДПРИЯТИЯ ОБЩЕПИТА ==========
function getEatingFacilities($deal) {
    $infrastructureIds = getInfrastructureArray($deal);
    foreach ($infrastructureIds as $item) {
        if (in_array($item, ['1503','1485','1487','1501'])) {
            return 'да';
        }
    }
    return 'нет';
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
    
    if (empty($buildingType)) {
        return 'detached building';
    }
    
    if (is_array($buildingType)) {
        $buildingType = !empty($buildingType[0]) ? $buildingType[0] : '';
    }
    
    if ($buildingType == '843') {
        return 'detached building';
    }
    
    $buildingMapping = [
        // БИЗНЕС-ЦЕНТРЫ (business center)
        '845' => 'business center',  // businessCenter
        '847' => 'business center',  // businessCenter
        '849' => 'business center',  // businessHouse
        '851' => 'business center',  // businessPark
        '853' => 'business center',  // businessQuarter
        '855' => 'business center',  // businessQuarter2
        '891' => 'business center',  // officeBuilding
        '893' => 'business center',  // officeCenter
        '895' => 'business center',  // officeComplex
        '897' => 'business center',  // officeIndustrialComplex
        '899' => 'business center',  // officeQuarter
        '883' => 'business center',  // officeAndHotelComplex
        '885' => 'business center',  // officeAndResidentialComplex
        '887' => 'business center',  // officeAndWarehouse
        '889' => 'business center',  // officeAndWarehouseComplex
        '935' => 'business center',  // tradingOfficeComplex
        
        // ТОРГОВЫЕ ЦЕНТРЫ (shopping center)
        '913' => 'shopping center',  // shoppingAndBusinessComplex
        '915' => 'shopping center',  // shoppingAndCommunityCenter
        '917' => 'shopping center',  // shoppingAndEntertainmentCenter
        '919' => 'shopping center',  // shoppingAndWarehouseComplex
        '921' => 'shopping center',  // shoppingCenter
        '923' => 'shopping center',  // shoppingComplex
        '925' => 'shopping center',  // specializedShoppingCenter
        '905' => 'shopping center',  // outlet
        '931' => 'shopping center',  // tradeAndExhibitionComplex
        '933' => 'shopping center',  // tradingHouse
        
        // СКЛАДСКИЕ КОМПЛЕКСЫ (warehouse)
        '937' => 'warehouse',        // warehouse
        '939' => 'warehouse',        // warehouseComplex
        '859' => 'warehouse',        // industrialComplex
        '865' => 'warehouse',        // industrialWarehouseComplex
        '867' => 'warehouse',        // logisticsCenter
        '869' => 'warehouse',        // logisticsComplex
        '871' => 'warehouse',        // logisticsPark
        '875' => 'warehouse',        // manufactureBuilding
        '877' => 'warehouse',        // manufacturingFacility
        '863' => 'warehouse',        // industrialSite
        
        // ОТДЕЛЬНО СТОЯЩИЕ ЗДАНИЯ (detached building)
        '857' => 'detached building', // free
        '861' => 'detached building', // industrialPark
        '873' => 'detached building', // mansion
        '879' => 'detached building', // modular
        '881' => 'detached building', // multifunctionalComplex
        '901' => 'detached building', // old
        '903' => 'detached building', // other
        '907' => 'detached building', // propertyComplex
        '909' => 'detached building', // residentialComplex
        '911' => 'detached building', // residentialHouse
        '927' => 'detached building', // standaloneBuilding
        '929' => 'detached building', // technopark
    ];
    
    if (isset($buildingMapping[$buildingType])) {
        return $buildingMapping[$buildingType];
    }
    
    return 'detached building';
}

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

function getPurposeIds($deal) {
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
        return array_values($ids);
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

function mapPurposeValues($purposeIds) {
    if (empty($purposeIds)) {
        return [];
    }
    $purposeMapping = [
        '1455' => 'food store',       // Продуктовый магазин
        '1481' => 'food store',       // Продуктовый магазин
        '1439' => 'beauty shop',      // Парикмахерская
        '1441' => 'beauty shop',      // Салон красоты
        '1451' => 'medical center',   // Медицинский центр
        '1623' => 'bank',             // Банк
        '1625' => 'touragency',       // Турагентство
        '1823' => 'show room',       // Турагентство

    ];
    
    $purposes = [];
    
    foreach ($purposeIds as $id) {
        $idStr = (string)$id;
        
        if (isset($purposeMapping[$idStr])) {
            $purposes[] = $purposeMapping[$idStr];
        } 
    }
    $purposes = array_unique($purposes);
    $purposes = array_values($purposes);
    
    return $purposes;
}

// ========== ЖИЛАЯ НЕДВИЖИМОСТЬ ==========
function getResidentialCategory($deal) {
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    $categoryMapping = [
        '439' => 'квартира',
        '441' => 'комната',
        '1019' => 'дом',
        '1021' => 'дача',
        '1023' => 'участок',
        '1025' => 'коттедж',
        '1027' => 'таунхаус',
    ];
    return isset($categoryMapping[$realtyType]) ? $categoryMapping[$realtyType] : 'квартира';
}

function getRoomsCount($deal) {
    $roomsValue = getFieldValue($deal, 'UF_CRM_1755596129919', '219');
    if (is_array($roomsValue)) {
        $roomsValue = !empty($roomsValue[0]) ? $roomsValue[0] : '219';
    }
    $isFreePlan = ($roomsValue == '231'); 
    if ($isFreePlan) {
        $sleeps = getFieldValue($deal, 'UF_CRM_1762866871', '');
        if (is_numeric($sleeps) && $sleeps > 0) {
            return intval($sleeps);
        }
        return 1;
    }
    $roomsMapping = [
        '219' => 1, // 1-комнатная
        '221' => 2, // 2-комнатная
        '223' => 3, // 3-комнатная
        '225' => 4, // 4-комнатная
        '227' => 5, // 5-комнатная
        '229' => 6, // 6 и более
        '231' => 1, // свободная планировка
        '233' => 1, // студия
    ];
    
    return isset($roomsMapping[$roomsValue]) ? $roomsMapping[$roomsValue] : 1;
}
function getBedroomsCount($deal) {
    $sleeps = getFieldValue($deal, 'UF_CRM_1762866871', '');
    
    if (is_numeric($sleeps) && $sleeps > 0) {
        return intval($sleeps);
    }
    
    return null; 
}


function getStudio($deal) {
    $roomsValue = getFieldValue($deal, 'UF_CRM_1755596129919', '');
    return ($roomsValue == '233') ? 'да' : null;
}

function getOpenPlan($deal) {
    $layoutValue = getFieldValue($deal, 'UF_CRM_1756121480', '');
    return ($layoutValue == '809') ? 'да' : null;
}

function getLivingArea($deal) {
    $livingArea = getFieldValue($deal, 'UF_CRM_1751522391', '');
    if (is_array($livingArea)) $livingArea = !empty($livingArea[0]) ? $livingArea[0] : '';
    return (!empty($livingArea) && is_numeric($livingArea) && $livingArea > 0) ? floatval($livingArea) : null;
}

function getKitchenSpace($deal) {
    $kitchenArea = getFieldValue($deal, 'UF_CRM_1751522418', '');
    if (is_array($kitchenArea)) $kitchenArea = !empty($kitchenArea[0]) ? $kitchenArea[0] : '';
    return (!empty($kitchenArea) && is_numeric($kitchenArea) && $kitchenArea > 0) ? floatval($kitchenArea) : null;
}

function getRoomSpace($deal) {
    $roomArea = getFieldValue($deal, 'UF_CRM_1773317111', '');
    if (is_array($roomArea)) $roomArea = !empty($roomArea[0]) ? $roomArea[0] : '';
    return (!empty($roomArea) && is_numeric($roomArea) && $roomArea > 0) ? floatval($roomArea) : null;
}

function getBalcony($deal) {
    $balconyValue = getFieldValue($deal, 'UF_CRM_1754914000616', '');
    
    if (empty($balconyValue)) return null;
    
    $mapping = [
        // Балконы
        '155' => 'балкон',    // 1 балкон
        '183' => '2',         // 2 балкона
        '185' => '3',         // 3 балкона
        '187' => '4',         // 4 балкона
        
        // Лоджии
        '157' => 'лоджия',    // 1 лоджия
        '189' => '2',         // 2 лоджии
        '191' => '3',         // 3 лоджии
        '193' => '4',         // 4 лоджии
        
        // Комбинации
        '195' => '2',         // 1 балкон + 1 лоджия
        '197' => '3',         // 2 балкона + 1 лоджия
        '199' => '3',         // 1 балкон + 2 лоджии
    ];
    
    if (isset($mapping[$balconyValue])) {
        return $mapping[$balconyValue];
    }
    
    if (is_numeric($balconyValue) && $balconyValue > 0) {
        return (string)$balconyValue;
    }
    
    return null;
}

function getWindowView($deal) {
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

function getBathroomCount($deal) {
    $bathroomId = getFieldValue($deal, 'UF_CRM_1751523440', '');
    if (is_array($bathroomId)) $bathroomId = !empty($bathroomId[0]) ? $bathroomId[0] : '';
    
    if (empty($bathroomId)) return null;
    
    $bathroomMapping = [
        '163' => 'раздельный',      // 1 раздельный
        '165' => 'совмещенный',     // 1 совмещенный
        '1331' => '2',              // 2 раздельных
        '1333' => '2',              // 2 совмещенных
        '1335' => '2',              // 1 раздельный + 1 совмещенный
        '1337' => '3',              // 2 раздельных + 1 совмещенный
        '1339' => '4',              // 2 раздельных + 2 совмещенных
    ];
    
    if (isset($bathroomMapping[$bathroomId])) {
        return $bathroomMapping[$bathroomId];
    }
    
    if (is_numeric($bathroomId) && $bathroomId <= 10) {
        return (string)$bathroomId;
    }
    
    return null;
}

function getRoomsType($deal) {
    $roomTypeValue = getFieldValue($deal, 'UF_CRM_1755518135713', '');
    $roomMapping = [
        '213' => 'смежные',
        '215' => 'раздельные',
        '217' => 'раздельные'
    ];
    return isset($roomMapping[$roomTypeValue]) ? $roomMapping[$roomTypeValue] : 'раздельные';
}

// ========== ЗАГОРОДНАЯ НЕДВИЖИМОСТЬ ==========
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
        return $typeMapping[$propertyTypeId] ?? 'house';
    }
    return getHouseArea($deal) > 0 ? 'house' : 'land';
}

function getSuburbanCategory($deal) {
    $propertyType = getPropertyType($deal);
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    $landArea = getLandArea($deal);
    
    if ($propertyType == 'land') {
        return 'участок';
    } else {
        $baseCategory = '';
        if ($realtyType == '1025') {
            $baseCategory = 'коттедж';
        } elseif ($realtyType == '1027') {
            $baseCategory = 'таунхаус';
        } else {
            $baseCategory = 'дом';
        }

        if ($landArea > 0) {
            if ($baseCategory == 'дом') {
                return 'дом с участком';
            }
        }
        
        return $baseCategory;
    }
}

function getHouseArea($deal) {
    $area = getFieldValue($deal, 'UF_CRM_1751964284577', '');
    if (is_array($area)) $area = !empty($area[0]) ? $area[0] : '';
    return (!empty($area) && is_numeric($area) && $area > 0) ? floatval($area) : 0;
}

function getLandArea($deal) {
    $area = getFieldValue($deal, 'UF_CRM_1751521698', '');
    if (is_array($area)) $area = !empty($area[0]) ? $area[0] : '';
    return (!empty($area) && is_numeric($area) && $area > 0) ? floatval($area) : 0;
}

function getConstructionYear($deal) {
    $year = getFieldValue($deal, 'UF_CRM_1755686836', '');
    if (is_array($year)) $year = !empty($year[0]) ? $year[0] : '';
    if (is_numeric($year) && $year >= 1900 && $year <= date('Y')) {
        return intval($year);
    }
    return null;
}

function getWallsType($deal) {
    if (isset($deal['UF_CRM_1751521853'])) {
        $newWallsId = $deal['UF_CRM_1751521853'];
        if (is_array($newWallsId)) {
            $newWallsId = !empty($newWallsId[0]) ? $newWallsId[0] : '';
        }
        
        if (!empty($newWallsId)) {
            $wallsMapping = [
                '253' => 'панельный',
                '249' => 'кирпично-монолитный',
                '237' => 'блочный',
                '241' => 'кирпичный',
                '257' => 'деревянный',
                '235' => 'блочный',
                '239' => 'деревянный',
                '247' => 'монолит',
                '259' => 'деревянный',
                '243' => 'блочный',
                '245' => 'блочный',
                '251' => 'кирпичный',
                '255' => 'кирпичный',
            ];
            
            return isset($wallsMapping[$newWallsId]) ? $wallsMapping[$newWallsId] : 'кирпичный';
        }
    }

    $wallsId = getFieldValue($deal, 'UF_CRM_1751522132', '');
    if (is_array($wallsId)) {
        $wallsId = !empty($wallsId[0]) ? $wallsId[0] : '';
    }

    $wallsMapping = [
        '365' => 'блочный',
        '367' => 'блочный',
        '369' => 'деревянный',
        '371' => 'кирпичный',
        '373' => 'блочный',
        '375' => 'блочный',
        '377' => 'блочный',
        '379' => 'деревянный',
        '381' => 'панельный',
        '383' => 'монолит',
        '385' => 'панельный',
        '387' => 'панельный',
        '389' => 'блочный',
        '391' => 'деревянный',
        '393' => 'деревянный',
        '395' => 'деревянный',
        '1707' => 'панельный',
        '1709' => 'кирпичный',
        '1711' => 'кирпично-монолитный',
        '1721' => 'кирпичный',
        '1723' => 'блочный',
    ];
    
    return isset($wallsMapping[$wallsId]) ? $wallsMapping[$wallsId] : 'кирпичный';
}

function getHeatingType($deal) {
    $heatingId = getFieldValue($deal, 'UF_CRM_1755687002', '');
    if (is_array($heatingId)) $heatingId = !empty($heatingId[0]) ? $heatingId[0] : '';
    $heatingMapping = [
        '327' => 'нет',
        '329' => 'автономное',
        '331' => 'центральное',
        '333' => 'центральное',
        '335' => 'автономное',
        '337' => 'электрическое',
        '339' => 'печное',
        '341' => 'твердотопливное',
        '343' => 'печное'
    ];
    return isset($heatingMapping[$heatingId]) ? $heatingMapping[$heatingId] : 'автономное';
}

function getWaterSupply($deal) {
    $waterId = getFieldValue($deal, 'UF_CRM_1755687381', '');
    if (is_array($waterId)) $waterId = !empty($waterId[0]) ? $waterId[0] : '';
    return !empty($waterId) ? 'да' : 'нет';
}

function getSewerageSupply($deal) {
    $sewerageId = getFieldValue($deal, 'UF_CRM_1755687287', '');
    if (is_array($sewerageId)) $sewerageId = !empty($sewerageId[0]) ? $sewerageId[0] : '';
    return !empty($sewerageId) ? 'да' : 'нет';
}

function getGasSupply($deal) {
    $gasId = getFieldValue($deal, 'UF_CRM_1755687126', '');
    if (is_array($gasId)) $gasId = !empty($gasId[0]) ? $gasId[0] : '';
    return !empty($gasId) ? 'да' : 'нет';
}

function getElectricitySupply($deal) {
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

// ========== ГАРАЖИ ==========
function getGarageType($deal) {
    $garageType = getFieldValue($deal, 'UF_CRM_1761312547', '');
    $mapping = [
        '1341' => 'бокс',
        '1343' => 'гараж',
        '1345' => 'машиноместо'
    ];
    return isset($mapping[$garageType]) ? $mapping[$garageType] : 'гараж';
}

function getGarageCategory($deal) {
    return 'гараж';
}

function getOwnershipType($deal) {
    $garageStatus = getFieldValue($deal, 'UF_CRM_1761312682', '');
    $mapping = [
        '1359' => 'по доверенности',
        '1361' => 'кооператив',
        '1363' => 'собственность'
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
        if (!empty($location) && $location != '1663') {
            $mapping = [
                '1639' => 'подземная',
                '1631' => 'наземная',
                '1633' => 'многоуровневая',
                '1635' => 'наземная',
                '1637' => 'многоуровневая',

            ];
            return isset($mapping[$location]) ? $mapping[$location] : 'наземная';
        }
    }
    return null;
}

function getBuildingType($deal) {
    $garageType = getGarageType($deal);
    if ($garageType == 'гараж') {
        $oldMaterial = getFieldValue($deal, 'UF_CRM_1762338770', '');
        $oldMapping = [
            '1613' => 'кирпичный',
            '1615' => 'железобетонный',
            '1617' => 'металлический'
        ];
        if (isset($oldMapping[$oldMaterial])) {
            return $oldMapping[$oldMaterial];
        }
        return 'металлический';
    }
    return null;
}

// ========== ИНФРАСТРУКТУРА ==========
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

function checkInfrastructureField($deal, $id) {
    $infrastructureIds = getInfrastructureArray($deal);
    foreach ($infrastructureIds as $item) {
        if ($item == $id) {
            return 'да';
        }
    }
    return 'нет';
}

function getParkingBoolean($deal) {
    $hasParkingInInfrastructure = checkInfrastructureField($deal, '1701');
    $parkingType = getFieldValue($deal, 'UF_CRM_1762517314', '');
    $hasParkingType = !empty($parkingType) && $parkingType != '1663'; 
    
    if ($hasParkingInInfrastructure == 'да' || $hasParkingType) {
        return 'да';
    }
    
    return 'нет';
}

function getAccessControlSystemBoolean($deal) {
    $access = getFieldValue($deal, 'UF_CRM_1761832404', '');
    $infrastructureAccess = checkInfrastructureField($deal, '1401');
    
    if ($access == '1409' || $infrastructureAccess == 'да') {
        return 'да';
    }
    return 'нет';
}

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

// ========== СКЛАДСКИЕ ХАРАКТЕРИСТИКИ ==========
function getResponsibleStorage($deal) {
    return 'нет';
}

function getFreightElevator($deal) {
    $elevatorsValue = getFieldValue($deal, 'UF_CRM_1755517959752', '');
    $cargoLiftsIds = ['203', '207', '209', '211'];
    if (in_array($elevatorsValue, $cargoLiftsIds)) {
        return 'да';
    }
    return 'нет';
}

function getTruckEntrance($deal) {
    $commercialType = getCommercialType($deal);
    if (in_array($commercialType, ['warehouse', 'manufacturing'])) {
        return 'да';
    }
    return 'нет';
}

function getRamp($deal) {
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    if (in_array($realtyType, ['439', '441', '1043', '1041'])) {
        $ramp = getFieldValue($deal, 'UF_CRM_1762853215', '');
        $positiveValues = ['да', 'yes', 'true', '1', '+', 'y', 'д'];
        if (in_array(strtolower($ramp), $positiveValues)) {
            return 'да';
        }
    }
    return 'нет';
}

function getRailway($deal) {
    return 'нет';
}

function getOfficeWarehouse($deal) {
    $commercialType = getCommercialType($deal);
    return ($commercialType == 'warehouse') ? 'да' : 'нет';
}

// ========== ОБЩИЕ ФУНКЦИИ ДЛЯ КОММУНИКАЦИЙ ==========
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

function getWaterSupplyBoolean($deal) {
    $water = getFieldValue($deal, 'UF_CRM_1755687381', '');
    if (empty($water)) {
        return 'нет';
    }
    return 'да';
}

function getSewerageSupplyBoolean($deal) {
    $sewerage = getFieldValue($deal, 'UF_CRM_1755687287', '');
    if (empty($sewerage)) {
        return 'нет';
    }
    return 'да';
}

function getElectricitySupplyBoolean($deal) {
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

function getAirConditionerBoolean($deal) {
    if (isset($deal['UF_CRM_1751522831'])) {
        $flagValue = $deal['UF_CRM_1751522831'];
        if (!empty($flagValue)) {
            $lowerFlagValue = mb_strtolower(trim($flagValue));
            if ($lowerFlagValue === 'да' || $lowerFlagValue === 'yes' || $lowerFlagValue === '1' || $lowerFlagValue === 'true') {
                return 'да';
            } else {
                return null;
            }
        }
    }

    if (!isset($deal['UF_CRM_1756122333276'])) {
        return null;
    }
    
    $value = $deal['UF_CRM_1756122333276'];

    if (empty($value) && $value !== '0') {
        return null;
    }

    if (is_numeric($value)) {
        if ($value == '947' || $value == '949') {
            return 'да';
        }
        if (intval($value) > 0 && $value != '951') {
            return 'да';
        }
        return null;
    }
    
    $positiveValues = ['да', 'есть', 'yes', 'true', '1', '+', 'y', 'д'];
    $lowerValue = mb_strtolower(trim($value));
    
    return in_array($lowerValue, $positiveValues) ? 'да' : null;
}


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

function getBooleanFieldValueYandex($deal, $fieldName) {
    $value = getFieldValue($deal, $fieldName, '');

    if (empty($value) && $value !== '0') {
        return 'нет';
    }

    if (is_array($value)) {
        return !empty($value) ? 'да' : 'нет';
    }

    if (is_numeric($value)) {
        return intval($value) > 0 ? 'да' : 'нет';
    }

    $positiveValues = ['да', 'есть', 'yes', 'true', '1', '+', 'y', 'д'];
    $lowerValue = mb_strtolower(trim($value));
    
    return in_array($lowerValue, $positiveValues) ? 'да' : 'нет';
}

function getRoomFurnitureBoolean($deal) {
    return getBooleanFieldValueYandex($deal, 'UF_CRM_1751523003');
}

function getKitchenFurnitureBoolean($deal) {
    return getBooleanFieldValueYandex($deal, 'UF_CRM_1751523089');
}

function getTelevisionBoolean($deal) {
    return getBooleanFieldValueYandex($deal, 'UF_CRM_1751522873');
}

function getWashingMachineBoolean($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1751522888', '');

    if (empty($value) && $value !== '0') {
        return null;
    }

    if (is_array($value)) {
        return !empty($value) ? 'да' : null;
    }

    if (is_numeric($value)) {
        return intval($value) > 0 ? 'да' : null;
    }

    $positiveValues = ['да', 'есть', 'yes', 'true', '1', '+', 'y', 'д'];
    $lowerValue = mb_strtolower(trim($value));
    
    return in_array($lowerValue, $positiveValues) ? 'да' : null;
}

function getDishwasherBoolean($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1751523018', '');

    if (empty($value) && $value !== '0') {
        return null;
    }
    
    if (is_array($value)) {
        return !empty($value) ? 'да' : null;
    }
    
    if (is_numeric($value)) {
        return intval($value) > 0 ? 'да' : null;
    }
    
    $positiveValues = ['да', 'есть', 'yes', 'true', '1', '+', 'y', 'д'];
    $lowerValue = mb_strtolower(trim($value));
    
    return in_array($lowerValue, $positiveValues) ? 'да' : null;
}

function getRefrigeratorBoolean($deal) {
    return getBooleanFieldValueYandex($deal, 'UF_CRM_1751522857');
}

function getWithChildren($deal) {
    return getBooleanFieldValueYandex($deal, 'UF_CRM_1751523051');
}

function getWithPets($deal) {
    return getBooleanFieldValueYandex($deal, 'UF_CRM_1751523072');
}

function getInternetBoolean($deal) {
    return getBooleanFieldValueYandex($deal, 'UF_CRM_1751522910');
}

function getLiftBoolean($deal) {
    $elevatorsValue = getFieldValue($deal, 'UF_CRM_1755517959752', '');
    
    if (empty($elevatorsValue)) {
        return 'нет';
    }
    
    $liftIds = ['201', '203', '205', '207', '209', '211'];
    if (in_array($elevatorsValue, $liftIds)) {
        return 'да';
    }
    
    return is_numeric($elevatorsValue) && intval($elevatorsValue) > 0 ? 'да' : 'нет';
}

function getSecurityBoolean($deal) {
    return checkInfrastructureField($deal, '1397');
}
function getGuardedBuildingBoolean($deal) {
    return checkInfrastructureField($deal, '1809');
}

function getElectricCapacity($deal) {
    $capacity = getFieldValue($deal, 'UF_CRM_1762000596', '');
    if (!empty($capacity) && is_numeric($capacity) && $capacity > 0) {
        return intval($capacity);
    }
    return null;
}

// ========== РЕМОНТ ==========
function getRenovation($deal, $feedType = null, $commercialType = null, $category = null) {
    $repairValue = getFieldValue($deal, 'UF_CRM_1751521671', '');

    if (empty($repairValue)) {
        return null;
    }

    if ($feedType === null) {
        $feedType = $deal['FEED_TYPE'] ?? getFeedType($deal['CATEGORY_ID'] ?? 0);
    }
    
    // ========== КОММЕРЧЕСКАЯ НЕДВИЖИМОСТЬ ==========
    if ($feedType === 'commercial') {
        if ($commercialType === null) {
            $commercialType = getCommercialType($deal);
        }

        if ($commercialType == 'garage') {
            $garageMapping = [
                '177' => 'хороший',
                '179' => 'евро', 
                '153' => 'дизайнерский',
                '151' => 'требует ремонта',
                '175' => 'требует ремонта',
                '173' => 'черновая отделка',
                '471' => 'требует ремонта',
                '1405' => 'с отделкой'
            ];
            return isset($garageMapping[$repairValue]) ? $garageMapping[$repairValue] : 'хороший';
        }

        $commercialMapping = [
            '177' => 'хороший',
            '179' => 'евро', 
            '153' => 'дизайнерский',
            '151' => 'требует ремонта',
            '175' => 'требует ремонта',
            '173' => 'черновая отделка',
            '471' => 'требует ремонта',
            '1405' => 'с отделкой'
        ];
        
        return isset($commercialMapping[$repairValue]) ? $commercialMapping[$repairValue] : 'хороший';
    }
    
    // ========== ЖИЛАЯ НЕДВИЖИМОСТЬ ==========
    if ($feedType === 'residential') {
        if ($category === null) {
            $category = getResidentialCategory($deal);
        }
        
        // Для квартир и комнат
        $residentialMapping = [
            '177' => 'косметический',
            '179' => 'евро',
            '153' => 'дизайнерский',
            '151' => 'требует ремонта',
            '175' => 'требует ремонта',
            '173' => 'требует ремонта',
            '471' => 'требует ремонта',
            '1405' => 'косметический'
        ];
        
        if ($category == 'квартира' && getStudio($deal) == 'да') {
            $studioMapping = [
                '177' => 'косметический',
                '179' => 'евро',
                '153' => 'дизайнерский',
                '151' => 'требует ремонта',
                '175' => 'требует ремонта',
                '173' => 'требует ремонта',
                '471' => 'требует ремонта',
                '1405' => 'с отделкой'
            ];
            return isset($studioMapping[$repairValue]) ? $studioMapping[$repairValue] : 'косметический';
        }
        
        return isset($residentialMapping[$repairValue]) ? $residentialMapping[$repairValue] : 'косметический';
    }
    
    // ========== ЗАГОРОДНАЯ НЕДВИЖИМОСТЬ ==========
    if ($feedType === 'suburban') {
        $suburbanMapping = [
            '177' => 'косметический',
            '179' => 'евро',
            '153' => 'дизайнерский',
            '151' => 'требует ремонта',
            '175' => 'требует ремонта',
            '173' => 'требует ремонта',
            '471' => 'требует ремонта',
            '1405' => 'косметический'
        ];
        
        return isset($suburbanMapping[$repairValue]) ? $suburbanMapping[$repairValue] : 'хороший';
    }
    
    return null;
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

// ========== ЗЕМЛЯ ==========
function getLandPlotType($deal) {
    $plotType = getFieldValue($deal, 'UF_CRM_1756122434291', '');
    $plotMapping = [
        '971' => 'ИЖС',
        '973' => 'в аренде'
    ];
    return isset($plotMapping[$plotType]) ? $plotMapping[$plotType] : 'ИЖС';
}

function getLotType($deal) {
    $plotType = getFieldValue($deal, 'UF_CRM_1751522199', '');
    if ($plotType == '407') {
        return 'ИЖС';
    } else {
        return 'садоводство';
    }
}

// ========== ДАННЫЕ МЕНЕДЖЕРА ==========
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

// function getManagerPhone($assignedById) {
//     if (empty($assignedById)) return '+74991108319';
//     $userData = makeBitrixRequest('user.get', [
//         'ID' => $assignedById,
//         'SELECT' => ['PERSONAL_MOBILE', 'WORK_PHONE', 'PERSONAL_PHONE', 'UF_PHONE_INNER']
//     ]);
//     if ($userData && isset($userData['result'][0])) {
//         $user = $userData['result'][0];
//         $phoneFields = ['PERSONAL_MOBILE', 'WORK_PHONE', 'PERSONAL_PHONE', 'UF_PHONE_INNER'];
//         foreach ($phoneFields as $field) {
//             if (!empty($user[$field])) {
//                 $phone = trim($user[$field]);
//                 $cleanedPhone = preg_replace('/[^0-9]/', '', $phone);
//                 if (!empty($cleanedPhone)) {
//                     if (strlen($cleanedPhone) == 10) {
//                         return '+7' . $cleanedPhone;
//                     } elseif (strlen($cleanedPhone) == 11 && ($cleanedPhone[0] == '7' || $cleanedPhone[0] == '8')) {
//                         return '+7' . substr($cleanedPhone, 1);
//                     } else {
//                         return $phone;
//                     }
//                 }
//             }
//         }
//     }
//     return '+74991108319';
// }

function getSalesAgentCategory($deal) {
    return 'agency';
}

// ========== ФОТО ==========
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

// ========== ЦЕНА ==========
function getPrice($deal) {
    $priceField = getFieldValue($deal, 'UF_CRM_1751523110', 0);
    if (is_array($priceField)) $priceField = !empty($priceField[0]) ? $priceField[0] : 0;
    if (!empty($priceField) && is_numeric($priceField) && $priceField > 0) {
        return floatval($priceField);
    }
    $opportunity = getFieldValue($deal, 'OPPORTUNITY', 0);
    if (!empty($opportunity) && is_numeric($opportunity) && $opportunity > 0) {
        return floatval($opportunity);
    }
    return 0;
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

function getPaymentPeriod($deal) {
    $paymentPeriod = getFieldValue($deal, 'UF_CRM_1763038981', '');
    $paymentPeriodMapping = [
        '1685' => 'месяц',
        '1687' => 'месяц',
        '1703' => 'месяц',
        '1705' => 'месяц',
    ];
    return isset($paymentPeriodMapping[$paymentPeriod]) ? $paymentPeriodMapping[$paymentPeriod] : 'месяц';
}

function getHaggleValue($deal) {
    $haggle = getFieldValue($deal, 'UF_CRM_1751523209', '');
    if (empty($haggle)) return null;
    $valueStr = strval($haggle);
    $positiveValues = ['да', 'yes', 'true', '1', '+', 'y', 'д'];
    $negativeValues = ['нет', 'no', 'false', '0', '-', 'n'];
    if (in_array(mb_strtolower($valueStr), array_map('mb_strtolower', $positiveValues))) {
        return 'да';
    }
    if (in_array(mb_strtolower($valueStr), array_map('mb_strtolower', $negativeValues))) {
        return 'нет';
    }
    return null;
}

// ========== ПЛОЩАДЬ ==========
function getTotalArea($deal) {
    $area = getFieldValue($deal, 'UF_CRM_1751521745', '');
    if (is_array($area)) $area = !empty($area[0]) ? $area[0] : '';
    return (!empty($area) && is_numeric($area) && $area > 0) ? floatval($area) : 0;
}

function getFloor($deal) {
    $floor = getFieldValue($deal, 'UF_CRM_1751522306', '1');
    if (is_numeric($floor) && $floor < 0) {
        return 1;
    }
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

// ========== ОПИСАНИЕ ==========
function getDescription($deal) {
    $description = getFieldValue($deal, 'UF_CRM_1751523616', '');
    if (empty($description)) {
        $description = getFieldValue($deal, 'TITLE', 'Объект недвижимости');
    }
    $description = str_replace(['[', ']'], '', $description);
    $description = "№" . $deal['ID'] . " " . $description;
    if (strlen($description) > 10000) {
        $description = substr($description, 0, 9997) . '...';
    }
    return $description;
}

function getHouseDescription($deal) {
    $customDescription = getFieldValue($deal, 'UF_CRM_1751523616', '');
    if (!empty($customDescription)) {
        $customDescription = str_replace(['[', ']'], '', $customDescription);
        return "ID {$deal['ID']}. " . $customDescription;
    }
    $title = getFieldValue($deal, 'TITLE', '');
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
    return "№{$deal['ID']}. " . $description . ". Звоните для подробной информации!";
}

function getLandDescription($deal) {
    $customDescription = getFieldValue($deal, 'UF_CRM_1751523616', '');
    if (!empty($customDescription)) {
        $customDescription = str_replace(['[', ']'], '', $customDescription);
        return "ID {$deal['ID']}. " . $customDescription;
    }
    $title = getFieldValue($deal, 'TITLE', '');
    if (empty($title)) {
        $title = 'Земельный участок';
    }
    $description = $title;
    $settlementName = getFieldValue($deal, 'UF_CRM_1755690810');
    if (!empty($settlementName)) $description .= " в поселке " . $settlementName;
    $landArea = getLandArea($deal);
    if ($landArea > 0) $description .= ", площадь " . $landArea . " сот.";
    return "№{$deal['ID']}. " . $description . ". Звоните для подробной информации!";
}

// ========== ВИДЕО ==========
function getVideoReview($deal) {
    $videoUrl = getFieldValue($deal, 'UF_CRM_1766066762', '');
    
    if (!empty($videoUrl) && filter_var($videoUrl, FILTER_VALIDATE_URL)) {
        return $videoUrl;
    }
    
    return '';
}

function getOnlineShow($deal) {
    $show_by_video_call = getFieldValue($deal, 'UF_CRM_1762343493', '');
    if ($show_by_video_call == '1619') {
        return '1';
    }
    return '0';
}

// ========== КАДАСТР ==========
function getCadastralNumber($deal) {
    $feedType = $deal['FEED_TYPE'] ?? '';
    if ($feedType === 'commercial') {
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

// ========== ПРОВЕРКА ПУБЛИКАЦИИ ==========
function getShouldPublish($deal) {
    $value = getFieldValue($deal, 'UF_CRM_1751525957', '');
    $positiveValues = ['да', 'yes', 'true', '1', '+', 'y', 'д'];
    $lowerValue = strtolower($value);
    return in_array($lowerValue, $positiveValues);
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
// ========== ОПРЕДЕЛЕНИЕ ДОЛИ (ЧАСТИ ОБЪЕКТА) ==========
function getResidentialCategoryWithShare($deal) {
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    $share = getFieldValue($deal, 'UF_CRM_1755599251722', '');
    if (!empty($share) && $share != '' && mb_strtolower($share) != 'нет' && $share != '0') {
        
        $categoryMapping = [
            '439' => 'часть квартиры',  
            '1019' => 'часть дома',   
            '1021' => 'часть дома',    
            '1025' => 'часть дома',   
            '1027' => 'часть дома',    
        ];
        
        if (isset($categoryMapping[$realtyType])) {
            return $categoryMapping[$realtyType];
        }
    }

    return getResidentialCategory($deal);
}
function getApartments($deal) {
    $apartmentValue = getFieldValue($deal, 'UF_CRM_1755600351658', '');
    if ($apartmentValue == '293') {
        return 'да';
    } elseif ($apartmentValue == '291') { 
        return 'нет';
    }
    return null;
}

function getSuburbanCategoryWithShare($deal) {
    $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    $share = getFieldValue($deal, 'UF_CRM_1755599251722', '');
    $landArea = getLandArea($deal);
    
    $hasShare = !empty($share) && $share != '' && mb_strtolower($share) != 'нет' && $share != '0';
    
    $isHouse = in_array($realtyType, ['1019', '1021', '1025', '1027']);
    
    $hasLand = ($landArea > 0);
    
    if ($isHouse) {
        if ($hasLand && $hasShare) {
            return 'часть дома';
        }
        
        if ($hasLand && !$hasShare) {
            return 'дом с участком';
        }
        
        if ($hasShare) {
            return 'часть дома';
        }
        
        if ($realtyType == '1025') {
            return 'коттедж';
        } elseif ($realtyType == '1027') {
            return 'таунхаус';
        } else {
            return 'дом';
        }
    }
    
    if ($realtyType == '1023') {
        return 'участок';
    }
    
    return 'дом';
}
// ========== ДАТА СОЗДАНИЯ СДЕЛКИ ==========
function getDealCreateDate($deal) {
    $dateCreate = getFieldValue($deal, 'DATE_CREATE', '');
    
    if (!empty($dateCreate)) {
        return $dateCreate;
    }

    return date('c');
}
function getCompanyName() {

    $companyId = 1; 
    $companyData = makeBitrixRequest('crm.company.get', [
        'id' => $companyId
    ]);

    if ($companyData && isset($companyData['result']) && isset($companyData['result']['TITLE'])) {
        return $companyData['result']['TITLE'];
    }
    return 'Зелёный Город';
}
function getCompanyLogo() {
    $companyId = 1; 

    $companyData = makeBitrixRequest('crm.company.get', [
        'id' => $companyId
    ]);

    if (!$companyData || !isset($companyData['result']['LOGO']) || empty($companyData['result']['LOGO'])) {
        return ''; 
    }

    $fileId = $companyData['result']['LOGO'];

    $fileData = makeBitrixRequest('disk.file.get', [
        'id' => $fileId
    ]);
    if ($fileData && isset($fileData['result']) && isset($fileData['result']['DOWNLOAD_URL'])) {
        return $fileData['result']['DOWNLOAD_URL'];
    }

    $bitrixDomain = 'zelgorod.bitrix24.ru'; 
    $manualUrl = "https://{$bitrixDomain}/rest/crm.company.file/download/?id={$companyId}&field=LOGO&fileId={$fileId}&auth=";

    return ''; 
}
function getPool($deal) {
    $pool = getFieldValue($deal, 'UF_CRM_1762868303', '');
    
    if (empty($pool) || $pool == '0' || mb_strtolower($pool) == 'нет') {
        return 'нет';
    }
    
    $positiveValues = ['да', 'yes', 'true', '1', '+', 'y', 'д'];
    if (in_array(mb_strtolower(trim($pool)), $positiveValues)) {
        return 'да';
    }
    
    if (is_numeric($pool) && intval($pool) > 0) {
        return 'да';
    }
    
    return 'нет';
}
function getMortgageValue($deal) {
    $mortgage = getFieldValue($deal, 'UF_CRM_1751523184', '');
    if (empty($mortgage) && $mortgage !== '0') {
        return null;
    }
    
    $valueStr = strval($mortgage);
    $positiveValues = ['да', 'yes', 'true', '1', '+', 'y', 'д', 'Y', 'YES', 'ДА', 'Да'];
    $negativeValues = ['нет', 'no', 'false', '0', '-', 'n', 'N', 'NO', 'НЕТ', 'Нет'];
    
    $lowerValue = mb_strtolower(trim($valueStr));
    
    if (in_array($lowerValue, array_map('mb_strtolower', $positiveValues))) {
        return 'да';
    }
    
    if (in_array($lowerValue, array_map('mb_strtolower', $negativeValues))) {
        return 'нет';
    }
    if (is_numeric($valueStr)) {
        return intval($valueStr) > 0 ? 'да' : 'нет';
    }
    
    return null; 
}

function getDistrictFromAddress($address) {
    $cleanedAddress = cleanAddress($address);
    
    if (empty($cleanedAddress)) {
        return null;
    }
    
    if (stripos($cleanedAddress, 'Зеленоград') !== false) {
        return 'Зеленоград';
    }
    
    $patterns = [
        '/городской округ\s+([^,]+)/u',
        '/муниципальный округ\с+([^,]+)/u',
        '/административный округ\s+([^,]+)/u',
        '/([^,]+)\s+округ/u',
        '/(ЦАО|САО|СВАО|ВАО|ЮВАО|ЮАО|ЮЗАО|ЗАО|СЗАО|ЗелАО|ТАО|НАО)/u'
    ];
    
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $cleanedAddress, $matches)) {
            if (in_array($matches[1], ['ЦАО', 'САО', 'СВАО', 'ВАО', 'ЮВАО', 'ЮАО', 'ЮЗАО', 'ЗАО', 'СЗАО', 'ЗелАО', 'ТАО', 'НАО'])) {
                return $matches[1];
            }

            $districtName = trim($matches[1]);
            
            if (strpos($pattern, 'городской округ') !== false) {
                return 'городской округ ' . $districtName;
            } elseif (strpos($pattern, 'муниципальный округ') !== false) {
                return 'муниципальный округ ' . $districtName;
            } elseif (strpos($pattern, 'административный округ') !== false) {
                return 'административный округ ' . $districtName;
            } else {
                return $districtName . ' округ';
            }
        }
    }
    
    $parts = explode(',', $cleanedAddress);
    if (count($parts) >= 2) {
        $secondPart = trim($parts[1]);
        
        if (strpos($secondPart, 'округ') !== false) {
            return $secondPart;
        }
        
        $firstPart = trim($parts[0]);
        if (strpos($firstPart, 'округ') !== false) {
            return $firstPart;
        }
    }
    
    return null;
}
function getSauna($deal) {
    $sauna = getFieldValue($deal, 'UF_CRM_1762868200', '');
    
    if (empty($sauna) || $sauna == '0' || mb_strtolower($sauna) == 'нет') {
        return 'нет';
    }
    
    $positiveValues = ['да', 'yes', 'true', '1', '+', 'y', 'д'];
    if (in_array(mb_strtolower(trim($sauna)), $positiveValues)) {
        return 'да';
    }
    
    if (is_numeric($sauna) && intval($sauna) > 0) {
        return 'да';
    }
    
    return 'нет';
}
function getRoomsOffered($deal) {
    $share = getFieldValue($deal, 'UF_CRM_1755599251722', '');
    $totalRooms = getRoomsCount($deal);
    
    if (empty($share) || $share == '' || $share == '0' || mb_strtolower($share) == 'нет') {
        return null; 
    }

    $shareMapping = [
        '265' => ['numerator' => 1, 'denominator' => 2],   // 1/2
        '267' => ['numerator' => 1, 'denominator' => 3],   // 1/3
        '269' => ['numerator' => 1, 'denominator' => 4],   // 1/4
        '271' => ['numerator' => 1, 'denominator' => 5],   // 1/5
        '273' => ['numerator' => 1, 'denominator' => 6],   // 1/6
        '275' => ['numerator' => 1, 'denominator' => 7],   // 1/7
        '277' => ['numerator' => 1, 'denominator' => 8],   // 1/8
        '279' => ['numerator' => 1, 'denominator' => 9],   // 1/9
        '281' => ['numerator' => 1, 'denominator' => 10],  // 1/10
        '283' => ['numerator' => 2, 'denominator' => 3],   // 2/3
        '285' => ['numerator' => 3, 'denominator' => 4],   // 3/4
        '287' => ['numerator' => 5, 'denominator' => 6],   // 5/6
        '289' => ['numerator' => 4, 'denominator' => 5],   // 4/5
    ];

    if (!isset($shareMapping[$share])) {
        return 1;
    }
    
    $numerator = $shareMapping[$share]['numerator'];
    $denominator = $shareMapping[$share]['denominator'];

    if ($denominator > $totalRooms) {

        return 1;
    }
    
    $roomsOffered = round(($numerator * $totalRooms) / $denominator);

    if ($roomsOffered > $totalRooms) {
        $roomsOffered = $totalRooms;
    }
 
    if ($roomsOffered < 1) {
        $roomsOffered = 1;
    }
    
    return $roomsOffered;
}
function hasShare($deal) {
    $share = getFieldValue($deal, 'UF_CRM_1755599251722', '');
    
    if (empty($share) || $share == '' || $share == '0' || mb_strtolower($share) == 'нет') {
        return false;
    }
    
    return true;
}
function getToiletForHouse($deal) {
    $bathroomId = getFieldValue($deal, 'UF_CRM_1751523440', '');
    
    if (empty($bathroomId)) {
        return 'нет';
    }
    
    if (is_array($bathroomId)) {
        $bathroomId = !empty($bathroomId[0]) ? $bathroomId[0] : '';
    }
    
    if (!empty($bathroomId)) {
        return 'да';
    }
    
    return 'нет';
}
// ========== ОСНОВНОЙ КОД ==========
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<realty-feed xmlns="http://webmaster.yandex.ru/schemas/feed/realty/2010-06">' . "\n";
echo '  <generation-date>' . date('c') . '</generation-date>' . "\n";

$categories = [1, 61, 69];
$allDeals = [];

foreach ($categories as $categoryId) {
    $dealsParams = [
        'filter' => [
            'CATEGORY_ID' => $categoryId,
            'STAGE_ID' => ['C1:PREPAYMENT_INVOICE', 'C61:PREPAYMENT_INVOIC', 'C69:PREPAYMENT_INVOIC']
        ],
        'select' => [
            'ID', 'TITLE', 'STAGE_ID', 'CATEGORY_ID', 'OPPORTUNITY', 'ASSIGNED_BY_ID','DATE_CREATE',
            
            // Общие поля
            'UF_CRM_1751525313', 'UF_CRM_1751523110', 'UF_CRM_1751521745','UF_CRM_1751523184',
            'UF_CRM_1751523616', 'UF_CRM_1751554338', 'UF_CRM_1759939129747',
            'UF_CRM_1751523209', 'UF_CRM_1751521698', 'UF_CRM_1751522306',
            'UF_CRM_1751522330', 'UF_CRM_1751522464', 'UF_CRM_1751523003',
            'UF_CRM_1755686644', 'UF_CRM_1755686836', 'UF_CRM_1751522910',
            'UF_CRM_1751521608', 'UF_CRM_1762344128','UF_CRM_1762855333','UF_CRM_1766066762','UF_CRM_1755599251722',
            
            // Поля для коммерческой недвижимости
            'UF_CRM_1751521671', 'UF_CRM_1756121480', 'UF_CRM_1756121348369',
            'UF_CRM_1756121392241', 'UF_CRM_1755516678907', 'UF_CRM_1756122250407',
            'UF_CRM_1761832404', 'UF_CRM_1756122333276', 'UF_CRM_1756122307056',
            'UF_CRM_1755687002', 'UF_CRM_1755688569', 'UF_CRM_1755687381',
            'UF_CRM_1755687287', 'UF_CRM_1756122373169', 'UF_CRM_1756122434291',
            'UF_CRM_1761996535', 'UF_CRM_1761996872', 'UF_CRM_1762001195',
            'UF_CRM_1762001037', 'UF_CRM_1762000850', 'UF_CRM_1762522717','UF_CRM_1755599105625',
            'UF_CRM_1761833496', 'UF_CRM_1762000596','UF_CRM_1762866871','UF_CRM_1756122509790',
            
            // Поля для жилой недвижимости
            'UF_CRM_1755596129919', 'UF_CRM_1751522418', 'UF_CRM_1754914000616',
            'UF_CRM_1751522391', 'UF_CRM_1755517959752', 'UF_CRM_1751523440',
            'UF_CRM_1773317111', 'UF_CRM_1751522132', 'UF_CRM_1755518135713',
            
            // Поля для загородной недвижимости
            'UF_CRM_1755690810', 'UF_CRM_1751964284577', 'UF_CRM_1755687126',
            'UF_CRM_1755688652', 'UF_CRM_1755687659', 'UF_CRM_1751522199',
            'UF_CRM_1755687998', 'UF_CRM_1755687596993',
            
            // Поля для гаражей
            'UF_CRM_1761312547', 'UF_CRM_1761312682', 'UF_CRM_1762338485',
            'UF_CRM_1762517314', 'UF_CRM_1762338770', 'UF_CRM_1761313803',
            'UF_CRM_1762343493', 'UF_CRM_1761312610','UF_CRM_1751522199',
            
            // Поля для аренды
            'UF_CRM_1763038981', 'UF_CRM_1763039114', 'UF_CRM_1763039295',
            'UF_CRM_1763039401', 'UF_CRM_1763039492', 'UF_CRM_1762856055',
            'UF_CRM_1762856577', 'UF_CRM_1762850323', 'UF_CRM_1762855333',
            'UF_CRM_1768586660', 'UF_CRM_1761832720', 'UF_CRM_1763039576','UF_CRM_1763036042',
            'UF_CRM_1762853215','UF_CRM_1755600351658','UF_CRM_1762868200',
            'UF_CRM_1751523003', // Мебель в комнатах
'UF_CRM_1751523089', // Мебель на кухне
'UF_CRM_1751522873', // Телевизор
'UF_CRM_1751522888', // Стиральная машина
'UF_CRM_1751523018', // Посудомоечная машина
'UF_CRM_1751522857', // Холодильник
'UF_CRM_1751523051', // С детьми
'UF_CRM_1751523072', // С животными
            // Поля для публикации
            'UF_CRM_1751525957', 'UF_CRM_1756122734986', 'UF_CRM_1751522831', 'UF_CRM_1762868303','UF_CRM_1756121235',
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
        
        if (!getShouldPublish($deal)) {
            continue;
        }

        $adPlatforms = getAdPlatforms($deal);
        $hasYandex = in_array('989', $adPlatforms);
        if (!$hasYandex) {
            continue;
        }
        
        $feedType = $deal['FEED_TYPE'];
        $address = getFieldValue($deal, 'UF_CRM_1759939129747', '');
        $cleanedAddress = cleanAddress($address);
        $coordinates = parseCoordinatesFromAddress($address);
        $localityName = getLocalityFromAddress($address);
        $price = getPrice($deal);
        $commercialType = getCommercialType($deal);

        if ($price <= 0) {
            continue;
        }
        
        $isValid = true;
        
        if ($feedType == 'commercial') {

            if (empty($cleanedAddress)) {
                $isValid = false;
            }

            if (!in_array($commercialType, ['land', 'garage']) && getTotalArea($deal) <= 0) {
                $isValid = false;
            }
        } elseif ($feedType == 'residential') {

            $category = getResidentialCategory($deal);
            if ($category == 'квартира' && getTotalArea($deal) <= 0) {
                $isValid = false;
            }
            if ($category == 'комната' && getRoomSpace($deal) === null && getTotalArea($deal) <= 0) {
                $isValid = false;
            }
        } elseif ($feedType == 'suburban') {

            $propertyType = getPropertyType($deal);
            if ($propertyType == 'house' && getHouseArea($deal) <= 0) {
                $isValid = false;
            }
            if ($propertyType == 'land' && getLandArea($deal) <= 0) {
                $isValid = false;
            }
        }
        
        if (!$isValid) {
            continue;
        }
                  
        // ========== НАЧАЛО ОФФЕРА ==========
        echo '  <offer internal-id="' . $deal['ID'] . '">' . "\n";
        echo '    <type>' . getDealType($deal) . '</type>' . "\n";
         if ($feedType == 'commercial' && $commercialType == 'garage') {
        echo '    <category>гараж</category>' . "\n";
        echo '    <garage-type>' . getGarageType($deal) . '</garage-type>' . "\n";}
        // ========== КОММЕРЧЕСКАЯ НЕДВИЖИМОСТЬ ==========
        if ($feedType === 'commercial') {
            
            if ($commercialType != 'garage') {
                echo '    <category>commercial</category>' . "\n";
            }
            
            if ($commercialType == 'garage') {
                // ========== ГАРАЖИ ==========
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
                
                echo '    <heating-supply>' . getHeatingSupplyBoolean($deal) . '</heating-supply>' . "\n";
                echo '    <electricity-supply>' . getElectricitySupplyBoolean($deal) . '</electricity-supply>' . "\n";
                echo '    <water-supply>' . getWaterSupplyBoolean($deal) . '</water-supply>' . "\n";
                
                $fireAlarm = getFireAlarmBoolean($deal);
                if ($fireAlarm !== null) {
                    echo '    <fire-alarm>' . $fireAlarm . '</fire-alarm>' . "\n";
                }
                
                $infrastructureFeatures = getInfrastructureFeatures($deal);
                echo '    <car-wash>' . $infrastructureFeatures['car-wash'] . '</car-wash>' . "\n";
                echo '    <auto-repair>' . $infrastructureFeatures['auto-repair'] . '</auto-repair>' . "\n";
                echo '    <inspection-pit>' . $infrastructureFeatures['inspection-pit'] . '</inspection-pit>' . "\n";
                echo '    <cctv>' . $infrastructureFeatures['cctv'] . '</cctv>' . "\n";
                echo '    <automatic-gates>' . $infrastructureFeatures['automatic-gates'] . '</automatic-gates>' . "\n";
                echo '    <cellar>' . $infrastructureFeatures['cellar'] . '</cellar>' . "\n";
                
            } else {
                // ========== КОММЕРЧЕСКАЯ НЕДВИЖИМОСТЬ (КРОМЕ ГАРАЖЕЙ) ==========
                
                echo '    <commercial-type>' . $commercialType . '</commercial-type>' . "\n";
                
$purposeIds = getPurposeIds($deal);
if (!empty($purposeIds)) {
    $purposeValues = mapPurposeValues($purposeIds);  
    foreach ($purposeValues as $purpose) {
        echo '    <purpose>' . $purpose . '</purpose>' . "\n";
    }
}
                
                if ($commercialType != 'land') {
                    $objectType = getFieldValue($deal, 'UF_CRM_1751525313', '');

                    if ($objectType == '1033') {
                        echo '    <commercial-building-type>detached building</commercial-building-type>' . "\n";
                    } else {
                        echo '    <commercial-building-type>' . getCommercialBuildingType($deal) . '</commercial-building-type>' . "\n";
                    }
                    
                    $constructionYear = getConstructionYear($deal);
                    if ($constructionYear !== null) {
                        echo '    <built-year>' . $constructionYear . '</built-year>' . "\n";
                    }
                    
                    if (in_array($commercialType, ['office', 'free purpose'])) {
                        $officeClass = getOfficeClass($deal);
                        if (!empty($officeClass)) {
                            echo '    <office-class>' . $officeClass . '</office-class>' . "\n";
                        }
                    }
                    
                    if ($commercialType == 'warehouse') {
                        echo '    <responsible-storage>' . getResponsibleStorage($deal) . '</responsible-storage>' . "\n";
                        echo '    <freight-elevator>' . getFreightElevator($deal) . '</freight-elevator>' . "\n";
                        echo '    <truck-entrance>' . getTruckEntrance($deal) . '</truck-entrance>' . "\n";
                        echo '    <ramp>' . getRamp($deal) . '</ramp>' . "\n";
                        echo '    <railway>' . getRailway($deal) . '</railway>' . "\n";
                        echo '    <office-warehouse>' . getOfficeWarehouse($deal) . '</office-warehouse>' . "\n";
                    }
                    
                    if ($commercialType == 'manufacturing') {
                        echo '    <truck-entrance>' . getTruckEntrance($deal) . '</truck-entrance>' . "\n";
                        echo '    <ramp>' . getRamp($deal) . '</ramp>' . "\n";
                    }
                }
                
                // ========== ОСНОВНЫЕ ХАРАКТЕРИСТИКИ ==========
                if ($commercialType != 'land') {
                    echo '    <renovation>' . getRenovation($deal) . '</renovation>' . "\n";
                    echo '    <quality>' . getQuality($deal) . '</quality>' . "\n";
                    
                    if (in_array($commercialType, ['office', 'free purpose', 'retail', 'manufacturing', 'warehouse'])) {
                        echo '    <floor>' . getFloor($deal) . '</floor>' . "\n";
                        echo '    <floors-total>' . getTotalFloors($deal) . '</floors-total>' . "\n";
                    }
                    
                    $openPlan = getOpenPlan($deal);
                    if ($openPlan !== null) {
                        echo '    <open-plan>' . $openPlan . '</open-plan>' . "\n";
                    }
                    
                    echo '    <entrance-type>' . getEntranceType($deal) . '</entrance-type>' . "\n";
                    echo '    <window-type>' . getWindowType($deal) . '</window-type>' . "\n";
                    echo '    <window-view>' . getWindowView($deal) . '</window-view>' . "\n";
                    
                    // Коммуникации
                    echo '    <water-supply>' . getWaterSupplyBoolean($deal) . '</water-supply>' . "\n";
                    echo '    <sewerage-supply>' . getSewerageSupplyBoolean($deal) . '</sewerage-supply>' . "\n";
                    echo '    <electricity-supply>' . getElectricitySupplyBoolean($deal) . '</electricity-supply>' . "\n";
                    echo '    <heating-supply>' . getHeatingSupplyBoolean($deal) . '</heating-supply>' . "\n";
$airConditioner = getAirConditionerBoolean($deal);
if ($airConditioner !== null) {
    echo '    <air-conditioner>' . $airConditioner . '</air-conditioner>' . "\n";
}
                    echo '    <ventilation>' . getVentilationBoolean($deal) . '</ventilation>' . "\n";
                    
                    $fireAlarm = getFireAlarmBoolean($deal);
                    if ($fireAlarm !== null) {
                        echo '    <fire-alarm>' . $fireAlarm . '</fire-alarm>' . "\n";
                    }
                    
                    echo '    <internet>' . getInternetBoolean($deal) . '</internet>' . "\n";
                    echo '    <room-furniture>' . getRoomFurnitureBoolean($deal) . '</room-furniture>' . "\n";
                    echo '    <eating-facilities>' . getEatingFacilities($deal) . '</eating-facilities>' . "\n";
                    echo '    <parking>' . getParkingBoolean($deal) . '</parking>' . "\n";
                    echo '    <lift>' . getLiftBoolean($deal) . '</lift>' . "\n";
                    
                    $gasSupply = getGasSupply($deal);
                    if ($gasSupply !== null && $gasSupply == 'да') {
                        echo '    <gas-supply>да</gas-supply>' . "\n";
                    }
                }
                
                // ========== ЗЕМЛЯ ==========
                if ($commercialType == 'land') {
                    $landArea = getLandArea($deal);
                    if ($landArea > 0) {
                        echo '    <lot-area>' . "\n";
                        echo '      <value>' . $landArea . '</value>' . "\n";
                        if ($landArea >= 10000) {
                            echo '      <unit>гектар</unit>' . "\n";
                        } else {
                            echo '      <unit>сотка</unit>' . "\n";
                        }
                        echo '    </lot-area>' . "\n";
                    }
                    
                    echo '    <lot-type>' . getLotType($deal) . '</lot-type>' . "\n";
                    
                    $houseArea = getHouseArea($deal);
                    if ($houseArea > 0) {
                        echo '    <area>' . "\n";
                        echo '      <value>' . $houseArea . '</value>' . "\n";
                        echo '      <unit>кв. м</unit>' . "\n";
                        echo '    </area>' . "\n";
                        
                        $constructionYear = getConstructionYear($deal);
                        if ($constructionYear !== null) {
                            echo '    <built-year>' . $constructionYear . '</built-year>' . "\n";
                        }
                    }
                    
                    echo '    <water-supply>' . getWaterSupplyBoolean($deal) . '</water-supply>' . "\n";
                    echo '    <sewerage-supply>' . getSewerageSupplyBoolean($deal) . '</sewerage-supply>' . "\n";
                    echo '    <electricity-supply>' . getElectricitySupplyBoolean($deal) . '</electricity-supply>' . "\n";
                    
                    $gasSupply = getGasSupply($deal);
                    if ($gasSupply !== null && $gasSupply == 'да') {
                        echo '    <gas-supply>да</gas-supply>' . "\n";
                    }
                }
            }
            
            // ========== ОБЩАЯ МОЩНОСТЬ ==========
            $electricCapacity = getElectricCapacity($deal);
            if ($electricCapacity !== null) {
                echo '    <electric-capacity>' . $electricCapacity . '</electric-capacity>' . "\n";
            }
        }
        
        // ========== ЖИЛАЯ НЕДВИЖИМОСТЬ ==========
if ($feedType === 'residential') {
            echo '    <property-type>жилая</property-type>' . "\n";
            
            $baseCategory = getResidentialCategory($deal);
            $isShare = hasShare($deal);
            
            $outputCategory = $baseCategory; 
            

            if ($isShare && $baseCategory == 'квартира') {
                $outputCategory = 'комната';
            }
            

            echo '    <category>' . $outputCategory . '</category>' . "\n";
            
            // ===== ОБРАБОТКА КВАРТИР  =====
            if ($baseCategory == 'квартира') {
                
                $roomsValue = getFieldValue($deal, 'UF_CRM_1755596129919', '219');
                $openPlan = getOpenPlan($deal); 
                $isStudio = ($roomsValue == '233');
                $isFreePlan = ($roomsValue == '231');
                
                if ($isStudio) {
                    echo '    <studio>да</studio>' . "\n";
                } else {
                    if ($openPlan !== null) {
                        echo '    <open-plan>да</open-plan>' . "\n";
                    }
                    $totalRooms = getRoomsCount($deal);
                    echo '    <rooms>' . $totalRooms . '</rooms>' . "\n";
                    
                    // ===== ЛОГИКА ДЛЯ ДОЛЕЙ =====
                    if ($isShare) {
                        $roomsOffered = getRoomsOffered($deal);
                        if ($roomsOffered !== null) {
                            echo '    <rooms-offered>' . $roomsOffered . '</rooms-offered>' . "\n";
                        } else {
                            echo '    <rooms-offered>1</rooms-offered>' . "\n";
                        }
                    }
                }
                
                $livingArea = getLivingArea($deal);
                if ($livingArea !== null) {
                    echo '    <living-space>' . "\n";
                    echo '      <value>' . $livingArea . '</value>' . "\n";
                    echo '      <unit>кв. м</unit>' . "\n";
                    echo '    </living-space>' . "\n";
                }
                 $totalArea = getTotalArea($deal);
                if ($totalArea > 0) {
                    echo '    <area>' . "\n";
                    echo '      <value>' . $totalArea . '</value>' . "\n";
                    echo '      <unit>кв. м</unit>' . "\n";
                    echo '    </area>' . "\n";
                }
                $kitchenSpace = getKitchenSpace($deal);
                if ($kitchenSpace !== null) {
                    echo '    <kitchen-space>' . "\n";
                    echo '      <value>' . $kitchenSpace . '</value>' . "\n";
                    echo '      <unit>кв. м</unit>' . "\n";
                    echo '    </kitchen-space>' . "\n";
                }
                $apartments = getApartments($deal);
                if ($apartments !== null) {
                    echo '    <apartments>' . $apartments . '</apartments>' . "\n";
                }
                echo '    <floor>' . getFloor($deal) . '</floor>' . "\n";
                echo '    <building-type>' . getWallsType($deal) . '</building-type>' . "\n";
                echo '    <built-year>' . getConstructionYear($deal) . '</built-year>' . "\n";
                echo '    <floors-total>' . getTotalFloors($deal) . '</floors-total>' . "\n";
                
            } elseif ($category == 'комната') {
                $roomSpace = getRoomSpace($deal);
                if ($roomSpace !== null) {
                    echo '    <room-space>' . "\n";
                    echo '      <value>' . $roomSpace . '</value>' . "\n";
                    echo '      <unit>кв. м</unit>' . "\n";
                    echo '    </room-space>' . "\n";
                }
                $totalArea = getTotalArea($deal);
                if ($totalArea > 0) {
                    echo '    <area>' . "\n";
                    echo '      <value>' . $totalArea . '</value>' . "\n";
                    echo '      <unit>кв. м</unit>' . "\n";
                    echo '    </area>' . "\n";
                }
                $livingArea = getLivingArea($deal);
                if ($livingArea !== null) {
                    echo '    <living-space>' . "\n";
                    echo '      <value>' . $livingArea . '</value>' . "\n";
                    echo '      <unit>кв. м</unit>' . "\n";
                    echo '    </living-space>' . "\n";
                }
                $kitchenSpace = getKitchenSpace($deal);
                if ($kitchenSpace !== null) {
                    echo '    <kitchen-space>' . "\n";
                    echo '      <value>' . $kitchenSpace . '</value>' . "\n";
                    echo '      <unit>кв. м</unit>' . "\n";
                    echo '    </kitchen-space>' . "\n";
                }
                   echo '    <rooms>' . getRoomsCount($deal) . '</rooms>' . "\n";
                    echo '    <rooms-offered>1</rooms-offered>' . "\n";
                echo '    <floor>' . getFloor($deal) . '</floor>' . "\n";
                $apartments = getApartments($deal);
                if ($apartments !== null) {
                    echo '    <apartments>' . $apartments . '</apartments>' . "\n";
                }
                echo '    <building-type>' . getWallsType($deal) . '</building-type>' . "\n";
                echo '    <built-year>' . getConstructionYear($deal) . '</built-year>' . "\n";
                echo '    <floors-total>' . getTotalFloors($deal) . '</floors-total>' . "\n";
            }
            
            $balcony = getBalcony($deal);
            if ($balcony !== null) {
                echo '    <balcony>' . $balcony . '</balcony>' . "\n";
            }
            
            echo '    <window-view>' . getWindowView($deal) . '</window-view>' . "\n";
            echo '    <bathroom-unit>' . getBathroomCount($deal) . '</bathroom-unit>' . "\n";
            echo '    <rooms-type>' . getRoomsType($deal) . '</rooms-type>' . "\n";
            echo '    <renovation>' . getRenovation($deal) . '</renovation>' . "\n";
            
            echo '    <internet>' . getInternetBoolean($deal) . '</internet>' . "\n";
            echo '    <room-furniture>' . getRoomFurnitureBoolean($deal) . '</room-furniture>' . "\n";
            echo '    <kitchen-furniture>' . getKitchenFurnitureBoolean($deal) . '</kitchen-furniture>' . "\n";
$airConditioner = getAirConditionerBoolean($deal);
if ($airConditioner !== null) {
    echo '    <air-conditioner>' . $airConditioner . '</air-conditioner>' . "\n";
}
            echo '    <lift>' . getLiftBoolean($deal) . '</lift>' . "\n";
        }
        
        // ========== ЗАГОРОДНАЯ НЕДВИЖИМОСТЬ ==========
        if ($feedType === 'suburban') {
            echo '    <property-type>жилая</property-type>' . "\n";
            
           $category = getSuburbanCategoryWithShare($deal);
            $realtyType = getFieldValue($deal, 'UF_CRM_1751525313', '');
    $share = getFieldValue($deal, 'UF_CRM_1755599251722', '');
    $landArea = getLandArea($deal);
    
    echo '    <category>' . $category . '</category>' . "\n";
             echo '    <renovation>' . getRenovation($deal) . '</renovation>' . "\n";
            $propertyType = getPropertyType($deal);
            
            if ($propertyType == 'land') {
                $landArea = getLandArea($deal);
                if ($landArea > 0) {
                    echo '    <lot-area>' . "\n";
                    echo '      <value>' . $landArea . '</value>' . "\n";
                    if ($landArea >= 10000) {
                        echo '      <unit>гектар</unit>' . "\n";
                    } else {
                        echo '      <unit>сотка</unit>' . "\n";
                    }
                    echo '    </lot-area>' . "\n";
                }
                
                echo '    <lot-type>' . getLotType($deal) . '</lot-type>' . "\n";
                
            } else {
                $houseArea = getHouseArea($deal);
                if ($houseArea > 0) {
                    echo '    <area>' . "\n";
                    echo '      <value>' . $houseArea . '</value>' . "\n";
                    echo '      <unit>кв. м</unit>' . "\n";
                    echo '    </area>' . "\n";
                }
                $landArea = getLandArea($deal);
                if ($landArea > 0) {
                    echo '    <lot-area>' . "\n";
                    echo '      <value>' . $landArea . '</value>' . "\n";
                    if ($landArea >= 10000) {
                        echo '      <unit>гектар</unit>' . "\n";
                    } else {
                        echo '      <unit>сотка</unit>' . "\n";
                    }
                    echo '    </lot-area>' . "\n";
                    echo '    <lot-type>' . getLotType($deal) . '</lot-type>' . "\n";
                }
                
                                $totalRooms = getRoomsCount($deal);
                echo '    <rooms>' . $totalRooms . '</rooms>' . "\n";
                if (hasShare($deal)) {
                    $roomsOffered = getRoomsOffered($deal);
                    if ($roomsOffered !== null) {
                        echo '    <rooms-offered>' . $roomsOffered . '</rooms-offered>' . "\n";
                    }
                }
                echo '    <floors-total>' . getTotalFloors($deal) . '</floors-total>' . "\n";
                
                $constructionYear = getConstructionYear($deal);
                if ($constructionYear !== null) {
                    echo '    <built-year>' . $constructionYear . '</built-year>' . "\n";
                }
                $toilet = getToiletForHouse($deal);
                if ($toilet !== null) {
                    echo '    <toilet>' . $toilet . '</toilet>' . "\n";
                }
                echo '    <building-type>' . getWallsType($deal) . '</building-type>' . "\n";
                echo '    <heating-supply>' . getHeatingSupplyBoolean($deal) . '</heating-supply>' . "\n";
                echo '    <water-supply>' . getWaterSupplyBoolean($deal) . '</water-supply>' . "\n";
                echo '    <sewerage-supply>' . getSewerageSupplyBoolean($deal) . '</sewerage-supply>' . "\n";
                
                $gasSupply = getGasSupply($deal);
                if ($gasSupply !== null && $gasSupply == 'да') {
                    echo '    <gas-supply>да</gas-supply>' . "\n";
                }
                
                echo '    <electricity-supply>' . getElectricitySupply($deal) . '</electricity-supply>' . "\n";
                echo '    <internet>' . getInternetBoolean($deal) . '</internet>' . "\n";
                echo '    <room-furniture>' . getRoomFurnitureBoolean($deal) . '</room-furniture>' . "\n";
                echo '    <kitchen-furniture>' . getKitchenFurnitureBoolean($deal) . '</kitchen-furniture>' . "\n";
                echo '    <pool>' . getPool($deal) . '</pool>' . "\n";
                echo '    <sauna>' . getSauna($deal) . '</sauna>' . "\n";
$airConditioner = getAirConditionerBoolean($deal);
if ($airConditioner !== null) {
    echo '    <air-conditioner>' . $airConditioner . '</air-conditioner>' . "\n";
}
            }
        }
        
        // ========== ОБЩИЕ ПОЛЯ ДЛЯ ВСЕХ ТИПОВ ==========
        echo '    <access-control-system>' . getAccessControlSystemBoolean($deal) . '</access-control-system>' . "\n";
echo '    <guarded-building>' . getGuardedBuildingBoolean($deal) . '</guarded-building>' . "\n";
echo '    <security>' . getSecurityBoolean($deal) . '</security>' . "\n";
if (getCeilingHeight($deal) !== null){
        echo '    <ceiling-height>' . getCeilingHeight($deal) . '</ceiling-height>' . "\n";}
        // ПЛОЩАДЬ
        $totalArea = getTotalArea($deal);
        if ($totalArea > 0) {
            $outputArea = false;
            
            if ($feedType == 'commercial' && $commercialType != 'land' && $commercialType != 'garage') {
                $outputArea = true;
            }
            if ($feedType == 'residential' && getResidentialCategory($deal) == 'квартира') {
                $outputArea = true;
            }
            if ($feedType == 'residential' && getResidentialCategory($deal) == 'комната' && getRoomSpace($deal) === null) {
                $outputArea = true;
            }
            
            if ($outputArea) {
                echo '    <area>' . "\n";
                echo '      <value>' . $totalArea . '</value>' . "\n";
                echo '      <unit>кв. м</unit>' . "\n";
                echo '    </area>' . "\n";
            }
        }
        
        // ОПИСАНИЕ
        $description = '';
        if ($feedType === 'suburban') {
            if ($propertyType == 'land') {
                $description = getLandDescription($deal);
            } else {
                $description = getHouseDescription($deal);
            }
        } else {
            $description = getDescription($deal);
        }
        echo '    <description>' . htmlspecialchars($description, ENT_XML1, 'UTF-8') . '</description>' . "\n";
        
        // ЛОКАЦИЯ
echo '    <location>' . "\n";
        echo '      <country>Россия</country>' . "\n";

        if ($localityName == 'Москва') {
            echo '      <locality-name>Москва</locality-name>' . "\n";
            $district = getDistrictFromAddress($address);
            if ($district !== null) {
                echo '      <district>' . htmlspecialchars($district, ENT_XML1, 'UTF-8') . '</district>' . "\n";
            }
        } else {
            echo '      <region>Московская область</region>' . "\n";
            
            $district = getDistrictFromAddress($address);
            if ($district !== null) {
                echo '      <district>' . htmlspecialchars($district, ENT_XML1, 'UTF-8') . '</district>' . "\n";
            }
            
            $foundLocality = '';
            
            $parts = array_map('trim', explode(',', $cleanedAddress));
            
            $cities = [
                'Клин', 'Солнечногорск', 'Красногорск', 'Химки', 'Мытищи', 'Балашиха', 
                'Подольск', 'Королёв', 'Люберцы', 'Одинцово', 'Электросталь', 'Коломна', 
                'Серпухов', 'Орехово-Зуево', 'Ногинск', 'Сергиев Посад', 'Щёлково', 
                'Жуковский', 'Пушкино', 'Воскресенск', 'Домодедово', 'Раменское', 'Реутов', 
                'Долгопрудный', 'Чехов', 'Наро-Фоминск', 'Лобня', 'Егорьевск', 'Ступино',
                'Дмитров', 'Павловский Посад', 'Истра', 'Видное', 'Зеленоград', 'Высоковск'
            ];
            
            foreach ($parts as $part) {
                if (preg_match('/(посёлок\s+городского\s+типа\s+[А-ЯЁ][а-яё\-]+)/ui', $part, $matches)) {
                    $foundLocality = trim($matches[1]);
                    break;
                }
                
                if (preg_match('/(деревня|посёлок|поселок|пгт|село|д\.|п\.|с\.)\s+([А-ЯЁ][а-яё\-]+)/ui', $part, $matches)) {
                    $foundLocality = trim($matches[0]);
                    break;
                }
            }
            
            if (empty($foundLocality)) {
                $villages = [
                    'Шипулино', 'Соково', 'Брёхово', 'Брехово', 'Ложки', 'Миронцево',
                    'Алабушево', 'Андреевка', 'Жаворонки', 'Заречье', 'Крекшино',
                    'Развилка', 'Румянцево', 'Толстопальцево', 'Томилино', 'Сабурово',
                    'Горки-10', 'Новоглаголево', 'Новодрожжино', 'Новоивановское',
                    'Путилково', 'Нахабино', 'Опалиха', 'Павшинская Пойма'
                ];
                
                foreach ($parts as $part) {
                    foreach ($villages as $village) {
                        if (stripos($part, $village) !== false) {
                            if (preg_match('/(деревня|посёлок|поселок|пгт|село|д\.|п\.|с\.)\s*' . preg_quote($village, '/') . '/ui', $part, $matches)) {
                                $foundLocality = trim($matches[0]);
                            } else {
                                $foundLocality = $village;
                            }
                            break 2;
                        }
                    }
                }
            }

            if (empty($foundLocality) && count($parts) >= 3) {
                $thirdPart = $parts[2];

                $thirdPart = preg_replace('/\s*[0-9].*$/', '', $thirdPart);
                $thirdPart = preg_replace('/\s*улица.*$/ui', '', $thirdPart);
                $thirdPart = trim($thirdPart);
                

                $isCity = false;
                foreach ($cities as $city) {
                    if (stripos($thirdPart, $city) !== false && strlen($city) > 3) {
                        $isCity = true;
                        break;
                    }
                }
                
                if (!$isCity && !empty($thirdPart) && $thirdPart != 'Московская') {
                    $foundLocality = $thirdPart;
                }
            }
            
            if (empty($foundLocality)) {
                foreach ($parts as $part) {
                    foreach ($cities as $city) {
                        if (stripos($part, $city) !== false) {
                            $foundLocality = $city;
                            break 2;
                        }
                    }
                }
            }
            

            if (!empty($foundLocality)) {
                echo '      <locality-name>' . htmlspecialchars($foundLocality, ENT_XML1, 'UTF-8') . '</locality-name>' . "\n";
            } 

            else {
                echo '      <locality-name>' . htmlspecialchars($localityName, ENT_XML1, 'UTF-8') . '</locality-name>' . "\n";
            }
        }

        if (!empty($cleanedAddress)) {
            echo '      <address>' . htmlspecialchars($cleanedAddress, ENT_XML1, 'UTF-8') . '</address>' . "\n";
        }

        // Номер квартиры
        $apartmentNumber = getFieldValue($deal, 'UF_CRM_1756121235', '');
        if (!empty($apartmentNumber)) {
            echo '      <apartment>' . htmlspecialchars($apartmentNumber, ENT_XML1, 'UTF-8') . '</apartment>' . "\n";
        }

        // Название поселка 
        $villageName = getFieldValue($deal, 'UF_CRM_1755690810', '');
        if (!empty($villageName)) {
            echo '      <village-name>' . htmlspecialchars($villageName, ENT_XML1, 'UTF-8') . '</village-name>' . "\n";
        }

        echo '      <latitude>' . $coordinates['lat'] . '</latitude>' . "\n";
        echo '      <longitude>' . $coordinates['lng'] . '</longitude>' . "\n";
        echo '    </location>' . "\n";
        // ПРОДАВЕЦ
        require_once('/var/www/sites/zelgorod.ru/frontend/web/zg-crm/phone_switch.php');
        $assignedById = getFieldValue($deal, 'ASSIGNED_BY_ID', '');
        $correctPhone = getPhoneForFeed('yandex', $assignedById);
        $agentPhoto = getAgentPhoto($assignedById);
        $agentName = getAgentName($assignedById);
        $agentCategory = getSalesAgentCategory($deal);
        
        echo '    <sales-agent>' . "\n";
        echo '      <phone>' . htmlspecialchars($correctPhone, ENT_XML1, 'UTF-8') . '</phone>' . "\n";
        echo '      <whatsapp-phone>+79688448023</whatsapp-phone>' . "\n";
        echo '      <category>' . $agentCategory . '</category>' . "\n";
        echo '      <organization>АН "Зеленый город"</organization>' . "\n";
        echo '      <url>https://zelgorod.ru</url>' . "\n";
        echo '      <email>mail@zelgorod.ru</email>' . "\n";
        echo '      <photo>https://zelgorod.ru/uploads/all/c9/71/84/c97184fe792ceb09ebeaba02001f466e.png</photo>' . "\n";
        echo '      <name>' . htmlspecialchars($agentName, ENT_XML1, 'UTF-8') . '</name>' . "\n";
        echo '    </sales-agent>' . "\n";
        
$adjusted = getAdjustedPriceAndPeriod($deal, $price);
$adjustedPrice = $adjusted['price'];
$taxationForm = getTaxationForm($deal);

echo '    <price>' . "\n";

echo '      <value>' . $adjustedPrice . '</value>' . "\n";

echo '      <currency>RUB</currency>' . "\n";

 $priceType = getFieldValue($deal, 'UF_CRM_1763036042', '');
    
    if (!empty($priceType)) {
        if ($priceType == '1679') { 
            echo '      <unit>гектар</unit>' . "\n";
        } elseif ($priceType == '1681') { 
            echo '      <unit>сотка</unit>' . "\n";
        } elseif ($priceType == '1683') { 
            echo '      <unit>кв. м</unit>' . "\n";
        }
    }
echo '    </price>' . "\n";
        
        // КОМИССИЯ
        $commission = getCommission($deal);
        if ($commission !== null) {
            echo '    <agent-fee>' . $commission . '</agent-fee>' . "\n";
            
        }
        
        // ОБЕСПЕЧИТЕЛЬНЫЙ ПЛАТЕЖ
    
            $statusFieldValue = getFieldValue($deal, 'UF_CRM_1755599105625', '');

            $dealStatus = 'sale';

            if ($statusFieldValue == '263' || $statusFieldValue == 263) { 
                $dealStatus = 'countersale'; 
            }

            echo '    <deal-status>' . $dealStatus . '</deal-status>' . "\n";
        
        // ТОРГ
        $haggle = getHaggleValue($deal);
        if ($haggle !== null) {
            echo '    <haggle>' . $haggle . '</haggle>' . "\n";
        }
        $mortgage = getMortgageValue($deal);
        if ($mortgage !== null) {
            echo '    <mortgage>' . $mortgage . '</mortgage>' . "\n";
        }
        // ФОТО
        $photos = getPhotos($deal);
        if (!empty($photos)) {
            foreach ($photos as $photoUrl) {
                $correctedUrl = str_replace(['zs-cnn', 'zs-crm'], 'zg-crm', $photoUrl);
                echo '    <image>' . htmlspecialchars($correctedUrl, ENT_XML1, 'UTF-8') . '</image>' . "\n";
            }
        } else {
            echo '    <image>https://zelgorod.ru/images/default-property.jpg</image>' . "\n";
        }
        
        // ВИДЕО
        $videoUrl = getVideoReview($deal);
        $onlineShow = getOnlineShow($deal);
        
        if (!empty($videoUrl) || $onlineShow == '1') {
            echo '    <video-review>' . "\n";
            if (!empty($videoUrl)) {
                echo '      <youtube-video-review-url>' . htmlspecialchars($videoUrl, ENT_XML1, 'UTF-8') . '</youtube-video-review-url>' . "\n";
            }
            echo '      <online-show>' . $onlineShow . '</online-show>' . "\n";
            echo '    </video-review>' . "\n";
        }
        
        // КАДАСТРОВЫЙ НОМЕР
        $cadastralNumber = getCadastralNumber($deal);
        if (!empty($cadastralNumber)) {
            echo '    <cadastral-number>' . $cadastralNumber . '</cadastral-number>' . "\n";
        }
        
        // ДАТА СОЗДАНИЯ
       echo '    <creation-date>' . getDealCreateDate($deal) . '</creation-date>' . "\n";
        
        echo '  </offer>' . "\n";
    }
}

echo '</realty-feed>';

$time = round(microtime(true) - $startTime, 4);
$memory = round((memory_get_usage() - $baseMemory) / 1024 / 1024, 3);
$peak = round(memory_get_peak_usage() / 1024 / 1024, 3);

echo "\n<!-- Time: {$time} sec | Memory: {$memory} MB | Peak: {$peak} MB -->";
?>