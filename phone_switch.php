<?php

//НАСТРОЙКИ
define('BITRIX_LIST_ID', 31);  
define('BITRIX_ELEMENT_ID', 19);  
define('CACHE_TTL', 60);

// Значения по умолчанию для каждого фида
$DEFAULT_ADVERT_PHONES = [
    'avito'  => '+7 (499) 110-90-12',
    'yandex' => '+7 (499) 322-13-81',
    'cian'   => '+7 (499) 110-83-19',
];

function getAdvertPhoneFromList($feedName, $elementId) {
    global $DEFAULT_ADVERT_PHONES;
    
    $cacheFile = sys_get_temp_dir() . '/bitrix_advert_phone_' . $feedName . '.cache';
    
    if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < CACHE_TTL) {
        return file_get_contents($cacheFile);
    }
    
    try {
        $response = makeBitrixRequest('lists.element.get', [
            'IBLOCK_TYPE_ID' => 'lists',
            'IBLOCK_ID' => BITRIX_LIST_ID,
            'ELEMENT_ID' => $elementId
        ]);
        
        $phone = $DEFAULT_ADVERT_PHONES[$feedName];
        
        if ($response && isset($response['result'][0])) {
            $element = $response['result'][0];
            if (isset($element['PROPERTY_111'])) {
                $prop = $element['PROPERTY_111'];
                if (is_array($prop)) {
                    $value = reset($prop);
                } else {
                    $value = $prop;
                }
                if (!empty($value)) {
                    $phone = $value;
                }
            }
        }
        
        file_put_contents($cacheFile, $phone);
        return $phone;
        
    } catch (Exception $e) {
        return $DEFAULT_ADVERT_PHONES[$feedName];
    }
}

function getWorkTimeFromList($type, $elementId) {
    $cacheFile = sys_get_temp_dir() . '/bitrix_worktime_' . $type . '.cache';
    
    if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < CACHE_TTL) {
        return (float)file_get_contents($cacheFile);
    }
    
    $defaults = [
        'mon_fri_start' => 9.0,
        'mon_fri_end' => 21.0,
        'sat_sun_start' => 10.0,
        'sat_sun_end' => 18.0,
    ];
    
    try {
        $response = makeBitrixRequest('lists.element.get', [
            'IBLOCK_TYPE_ID' => 'lists',
            'IBLOCK_ID' => BITRIX_LIST_ID,
            'ELEMENT_ID' => $elementId
        ]);
        
        $time = $defaults[$type];
        
        if ($response && isset($response['result'][0])) {
            $element = $response['result'][0];
            if (isset($element['PROPERTY_113'])) {
                $prop = $element['PROPERTY_113'];
                if (is_array($prop)) {
                    $datetime = reset($prop);
                } else {
                    $datetime = $prop;
                }
                if (!empty($datetime)) {
                    if (preg_match('/(\d{2})\.(\d{2})\.(\d{4}) (\d{2}):(\d{2}):(\d{2})/', $datetime, $matches)) {
                        $hour = (int)$matches[4] - 2; 
                        $minute = (int)$matches[5];
                        if ($hour < 0) {
                            $hour = $hour + 24;
                        }
                        $time = $hour + $minute / 60;
                    }
                }
            }
        }
        
        file_put_contents($cacheFile, (string)$time);
        return $time;
        
    } catch (Exception $e) {
        return $defaults[$type];
    }
}

function getWorkTimesFromList() {
    return [
        'mon_fri_start' => getWorkTimeFromList('mon_fri_start', 27),
        'mon_fri_end' => getWorkTimeFromList('mon_fri_end', 29),
        'sat_sun_start' => getWorkTimeFromList('sat_sun_start', 31),
        'sat_sun_end' => getWorkTimeFromList('sat_sun_end', 33),
    ];
}

function getCurrentPhoneMode() {
    $cacheFile = sys_get_temp_dir() . '/bitrix_phone_mode.cache';
    
    if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < CACHE_TTL) {
        $mode = file_get_contents($cacheFile);
        return $mode;
    }
    
    try {
        $response = makeBitrixRequest('lists.element.get', [
            'IBLOCK_TYPE_ID' => 'lists',
            'IBLOCK_ID' => BITRIX_LIST_ID,
            'ELEMENT_ID' => BITRIX_ELEMENT_ID
        ]);
        
        $mode = 'auto'; 
        
        if ($response && isset($response['result'][0])) {
            $element = $response['result'][0];
            
            $valueId = null;
            if (isset($element['PROPERTY_107'])) {
                $prop = $element['PROPERTY_107'];
                if (is_array($prop)) {
                    $valueId = reset($prop);
                } else {
                    $valueId = $prop;
                }
            }
            
            if ($valueId == 93) $mode = 'auto';
            elseif ($valueId == 95) $mode = 'advert';
            elseif ($valueId == 97) $mode = 'mobile';
        }
        
        file_put_contents($cacheFile, $mode);
        
    } catch (Exception $e) {
        $mode = 'auto';
    }
    
    return $mode;
}

function isWorkTime() {
    $times = getWorkTimesFromList();
    
    // Текущее время сервера
    $now = new DateTime('now');
    $weekday = (int)$now->format('N');
    $hour = (int)$now->format('G');
    $minute = (int)$now->format('i');
    $currentTime = $hour + $minute/60;
    
    if ($weekday >= 1 && $weekday <= 5) { 
        return ($currentTime >= $times['mon_fri_start'] && $currentTime < $times['mon_fri_end']);
    } else {
        return ($currentTime >= $times['sat_sun_start'] && $currentTime < $times['sat_sun_end']);
    }
}

if (!function_exists('getManagerPhone')) {
    function getManagerPhone($assignedById) {
        if (empty($assignedById)) {
            return null;
        }
        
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
        
        return null; 
    }
}

function getPhoneForFeed($feedName, $managerId) {
    global $DEFAULT_ADVERT_PHONES;
    
    // ID элементов для рекламных номеров
    $advertElementIds = [
        'avito' => 21,
        'yandex' => 23,
        'cian' => 25,
    ];
    
    $elementId = $advertElementIds[$feedName];
    $advertPhone = getAdvertPhoneFromList($feedName, $elementId);
    
    $mode = getCurrentPhoneMode();

    if ($mode == 'advert') {
        return $advertPhone;
    }

    if ($mode == 'mobile') {
        $mobilePhone = getManagerPhone($managerId);
        return !empty($mobilePhone) ? $mobilePhone : $advertPhone;
    }
    
    if (isWorkTime()) {
        return $advertPhone;
    } else {
        $mobilePhone = getManagerPhone($managerId);
        return !empty($mobilePhone) ? $mobilePhone : $advertPhone;
    }
}
