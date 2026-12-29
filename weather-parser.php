#!/usr/bin/env php
<?php

$configCandidates = array_filter([
    getenv('WEATHER_CONFIG') ?: null,
    '/opt/weather-parser.conf',
    '/etc/weather-parser.conf',
]);

$configFile = null;
foreach ($configCandidates as $candidate) {
    if (file_exists($candidate)) {
        $configFile = $candidate;
        break;
    }
}

if ($configFile === null) {
    fwrite(STDERR, "Configuration file not found in any expected location\n");
    exit(1);
}

$config = parse_ini_file($configFile);
if (!is_array($config)) {
    fwrite(STDERR, "Failed to parse configuration file: {$configFile}\n");
    exit(1);
}

$tz = trim((string)($config['TIMEZONE'] ?? 'US/Eastern'));
$validTimezones = timezone_identifiers_list(DateTimeZone::ALL_WITH_BC);
if ($tz === '' || !in_array($tz, $validTimezones, true)) {
    fwrite(STDERR, "Warning: Invalid TIMEZONE '{$tz}'; defaulting to UTC.\n");
    $tz = 'UTC';
}
date_default_timezone_set($tz);

$latRaw = trim((string)($config['LATITUDE'] ?? '40.7128'));
$lonRaw = trim((string)($config['LONGITUDE'] ?? '-74.0060'));
if (!is_numeric($latRaw) || (float)$latRaw < -90.0 || (float)$latRaw > 90.0) {
    fwrite(STDERR, "Invalid LATITUDE '{$latRaw}'; expected numeric value between -90 and 90.\n");
    exit(1);
}
if (!is_numeric($lonRaw) || (float)$lonRaw < -180.0 || (float)$lonRaw > 180.0) {
    fwrite(STDERR, "Invalid LONGITUDE '{$lonRaw}'; expected numeric value between -180 and 180.\n");
    exit(1);
}
$lat = (string)(float)$latRaw;
$lon = (string)(float)$lonRaw;

$airnowApiKey = trim((string)(getenv('AIRNOW_API_KEY') ?: ($config['AIRNOW_API_KEY'] ?? '')));
$outputDir = rtrim((string)($config['OUTPUT_DIR'] ?? '/var/www/weather'), '/');
if ($outputDir === '' || $outputDir[0] !== '/') {
    fwrite(STDERR, "Invalid OUTPUT_DIR '{$outputDir}'; expected an absolute path.\n");
    exit(1);
}
$url = "https://forecast.weather.gov/MapClick.php?lat=" . rawurlencode($lat) . "&lon=" . rawurlencode($lon) . "&unit=0&lg=english&FcstType=dwml";

class dwml_parser {
    private $url;
    private $lat;
    private $lon;
    private $airnowApiKey;
    private $rawXML;
    private $nwsMeta = null;
    private $hourlyPeriods = [];
    private $airQuality = null;

    private function object2array($object) {
        if ($object === false || $object === null) {
            return [];
        }
        $encoded = json_encode($object);
        if ($encoded === false) {
            return [];
        }
        $decoded = json_decode($encoded, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function create_https_context($timeout, $headers){
        return stream_context_create([
            "http" => [
                "timeout" => $timeout,
                "follow_location" => 1,
                "max_redirects" => 3,
                "header" => $headers,
            ],
            "ssl" => [
                "verify_peer" => true,
                "verify_peer_name" => true,
                "allow_self_signed" => false,
                "crypto_method" => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ],
        ]);
    }

    private function is_allowed_https_url($url, array $allowedDomains){
        if (!is_string($url) || $url === '') {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        if ($scheme !== 'https' || $host === '') {
            return false;
        }
        foreach ($allowedDomains as $domain) {
            $domain = strtolower($domain);
            if ($host === $domain || (strlen($host) > strlen($domain) && substr($host, -(strlen($domain) + 1)) === '.' . $domain)) {
                return true;
            }
        }
        return false;
    }

    private function extract_between($haystack, $start, $end = null){
        if (!is_string($haystack) || $haystack === '') {
            return '';
        }
        $pos = strpos($haystack, $start);
        if ($pos === false) {
            return '';
        }
        $sub = substr($haystack, $pos + strlen($start));
        if ($end === null) {
            return $sub;
        }
        $endPos = strpos($sub, $end);
        if ($endPos === false) {
            return $sub;
        }
        return substr($sub, 0, $endPos);
    }

    public function __construct($url, $lat = '40.7128', $lon = '-74.0060', $cachedMeta = null, $airnowApiKey = ''){
        $this->url = $url;
        $this->lat = (string)$lat;
        $this->lon = (string)$lon;
        $this->nwsMeta = $cachedMeta;
        $this->airnowApiKey = trim((string)$airnowApiKey);
    }

    private function fetch_json($url){
        $context = $this->create_https_context(
            15,
            "User-Agent: weather-parser/1.0 (https://github.com/gpocali/weather-parser)\r\nAccept: application/geo+json, application/json"
        );
        $raw = @file_get_contents($url, false, $context);
        if (empty($raw)) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    public function fetch_nws_details(){
        if ($this->nwsMeta === null) {
            $pointsUrl = "https://api.weather.gov/points/" . rawurlencode($this->lat) . "," . rawurlencode($this->lon);
            $points = $this->fetch_json($pointsUrl);
            if (isset($points['properties'])) {
                $props = $points['properties'];
                $forecastHourly = (string)($props['forecastHourly'] ?? '');
                if (!$this->is_allowed_https_url($forecastHourly, ['weather.gov'])) {
                    $forecastHourly = '';
                }
                $this->nwsMeta = [
                    'radarStation' => $props['radarStation'] ?? '',
                    'cwa' => $props['cwa'] ?? '',
                    'forecastHourly' => $forecastHourly,
                ];
            }
        }

        if (!empty($this->nwsMeta['forecastHourly']) && $this->is_allowed_https_url($this->nwsMeta['forecastHourly'], ['weather.gov'])) {
            $hourly = $this->fetch_json($this->nwsMeta['forecastHourly']);
            if (isset($hourly['properties']['periods']) && is_array($hourly['properties']['periods'])) {
                $this->hourlyPeriods = $hourly['properties']['periods'];
            }
        }
    }

    public function get_nws_meta(){
        return $this->nwsMeta;
    }

    private function classify_aqi($aqi){
        $val = max(0, (int)round((float)$aqi));
        if ($val <= 50) {
            $meta = [
                'slug' => 'good',
                'category' => 'Good',
                'color' => '#00e400',
                'textColor' => '#0b2e0b',
                'advice' => 'Air quality is satisfactory, and air pollution poses little or no risk.',
                'scalePercent' => ($val / 50) * (100 / 6),
            ];
        } elseif ($val <= 100) {
            $meta = [
                'slug' => 'moderate',
                'category' => 'Moderate',
                'color' => '#ffff00',
                'textColor' => '#332b00',
                'advice' => 'Air quality is acceptable; some pollutants may be a concern for unusually sensitive people.',
                'scalePercent' => (1 + (($val - 50) / 50)) * (100 / 6),
            ];
        } elseif ($val <= 150) {
            $meta = [
                'slug' => 'usg',
                'category' => 'Unhealthy for Sensitive Groups',
                'color' => '#ff7e00',
                'textColor' => '#2e1500',
                'advice' => 'Members of sensitive groups may experience health effects; the general public is less likely to be affected.',
                'scalePercent' => (2 + (($val - 100) / 50)) * (100 / 6),
            ];
        } elseif ($val <= 200) {
            $meta = [
                'slug' => 'unhealthy',
                'category' => 'Unhealthy',
                'color' => '#ff0000',
                'textColor' => '#ffffff',
                'advice' => 'Some members of the general public may experience health effects; sensitive groups may experience more serious effects.',
                'scalePercent' => (3 + (($val - 150) / 50)) * (100 / 6),
            ];
        } elseif ($val <= 300) {
            $meta = [
                'slug' => 'very-unhealthy',
                'category' => 'Very Unhealthy',
                'color' => '#8f3f97',
                'textColor' => '#ffffff',
                'advice' => 'Health alert: the risk of health effects is increased for everyone.',
                'scalePercent' => (4 + (($val - 200) / 100)) * (100 / 6),
            ];
        } else {
            $meta = [
                'slug' => 'hazardous',
                'category' => 'Hazardous',
                'color' => '#7e0023',
                'textColor' => '#ffffff',
                'advice' => 'Health warning of emergency conditions: everyone is more likely to be affected.',
                'scalePercent' => (5 + (min(200, $val - 300) / 200)) * (100 / 6),
            ];
        }
        $meta['aqi'] = $val;
        $meta['scalePercent'] = round(max(2, min(98, $meta['scalePercent'])), 1);
        return $meta;
    }

    public function fetch_air_quality(){
        $this->airQuality = null;

        // 1. Primary source: Official EPA AirNow API when AIRNOW_API_KEY is configured
        if ($this->airnowApiKey !== '') {
            $airnowUrl = "https://www.airnowapi.org/aq/observation/latLong/current/"
                . "?format=application/json"
                . "&latitude=" . rawurlencode($this->lat)
                . "&longitude=" . rawurlencode($this->lon)
                . "&distance=25"
                . "&API_KEY=" . rawurlencode($this->airnowApiKey);
            $obsList = $this->fetch_json($airnowUrl);
            if (is_array($obsList) && !empty($obsList)) {
                $best = null;
                foreach ($obsList as $obs) {
                    if (!is_array($obs) || !isset($obs['AQI']) || !is_numeric($obs['AQI'])) {
                        continue;
                    }
                    $aqiVal = (int)$obs['AQI'];
                    if ($aqiVal < 0) {
                        continue;
                    }
                    if ($best === null || $aqiVal > (int)$best['AQI']) {
                        $best = $obs;
                    }
                }
                if ($best !== null) {
                    $meta = $this->classify_aqi($best['AQI']);
                    $dateObs = trim((string)($best['DateObserved'] ?? ''));
                    $hourObs = isset($best['HourObserved']) && is_numeric($best['HourObserved']) ? (int)$best['HourObserved'] : null;
                    $tzObs = trim((string)($best['LocalTimeZone'] ?? ''));
                    $observedAt = '';
                    if ($dateObs !== '' && $hourObs !== null) {
                        $ts = strtotime($dateObs . ' ' . sprintf('%02d:00:00', $hourObs));
                        $observedAt = ($ts !== false)
                            ? date('M j, g A', $ts) . ($tzObs !== '' ? ' ' . $tzObs : '')
                            : trim($dateObs . ' ' . $hourObs . ':00 ' . $tzObs);
                    } elseif ($dateObs !== '') {
                        $observedAt = $dateObs;
                    }
                    $area = trim((string)($best['ReportingArea'] ?? ''));
                    $state = trim((string)($best['StateCode'] ?? ''));
                    $reportingArea = $area !== '' ? ($state !== '' ? "{$area}, {$state}" : $area) : '';

                    $this->airQuality = array_merge($meta, [
                        'pollutant' => trim((string)($best['ParameterName'] ?? '')),
                        'reportingArea' => $reportingArea,
                        'observedAt' => $observedAt,
                        'source' => 'AirNow',
                        'sourceUrl' => 'https://www.airnow.gov/',
                    ]);
                    return;
                }
            }
        }

        // 2. Keyless fallback: Open-Meteo Air Quality API (US EPA AQI scale)
        $openMeteoUrl = "https://air-quality-api.open-meteo.com/v1/air-quality"
            . "?latitude=" . rawurlencode($this->lat)
            . "&longitude=" . rawurlencode($this->lon)
            . "&current=us_aqi,us_aqi_pm2_5,us_aqi_pm10,us_aqi_ozone,us_aqi_nitrogen_dioxide,us_aqi_sulphur_dioxide,us_aqi_carbon_monoxide"
            . "&timezone=auto";
        $aq = $this->fetch_json($openMeteoUrl);
        if (isset($aq['current']['us_aqi']) && is_numeric($aq['current']['us_aqi'])) {
            $cur = $aq['current'];
            $meta = $this->classify_aqi($cur['us_aqi']);

            $pollutantMap = [
                'us_aqi_pm2_5' => 'PM2.5',
                'us_aqi_pm10' => 'PM10',
                'us_aqi_ozone' => 'O3',
                'us_aqi_nitrogen_dioxide' => 'NO2',
                'us_aqi_sulphur_dioxide' => 'SO2',
                'us_aqi_carbon_monoxide' => 'CO',
            ];
            $topPollutant = '';
            $topVal = -1;
            foreach ($pollutantMap as $field => $label) {
                if (isset($cur[$field]) && is_numeric($cur[$field]) && (float)$cur[$field] > $topVal) {
                    $topVal = (float)$cur[$field];
                    $topPollutant = $label;
                }
            }

            $observedAt = '';
            if (!empty($cur['time'])) {
                $ts = strtotime((string)$cur['time']);
                $observedAt = ($ts !== false) ? date('M j, g:i A', $ts) : (string)$cur['time'];
            }

            $this->airQuality = array_merge($meta, [
                'pollutant' => $topPollutant,
                'reportingArea' => '',
                'observedAt' => $observedAt,
                'source' => 'Open-Meteo (US EPA AQI)',
                'sourceUrl' => 'https://www.airnow.gov/',
            ]);
        }
    }

    public function get_air_quality(){
        return $this->airQuality;
    }

    public function get_satellite_info(){
        $lat = (float)$this->lat;
        $lon = (float)$this->lon;

        if ($lat > 51.0 && $lon < -130.0) {
            $sat = 'G18'; $satFull = 'GOES18'; $sector = 'ak'; $label = 'Alaska';
        } elseif ($lat < 25.0 && $lon < -150.0) {
            $sat = 'G18'; $satFull = 'GOES18'; $sector = 'hi'; $label = 'Hawaii';
        } elseif ($lat < 22.0 && $lon > -70.0) {
            $sat = 'G19'; $satFull = 'GOES19'; $sector = 'pr'; $label = 'Puerto Rico';
        } elseif ($lon < -104.0) {
            $sat = 'G18'; $satFull = 'GOES18';
            if ($lat >= 41.0 && $lon < -114.0) {
                $sector = 'pnw'; $label = 'Pacific Northwest';
            } elseif ($lat < 41.0 && $lon < -114.0) {
                $sector = 'psw'; $label = 'Pacific Southwest';
            } elseif ($lat >= 40.0) {
                $sector = 'nr'; $label = 'Northern Rockies';
            } else {
                $sector = 'sr'; $label = 'Southern Rockies';
            }
        } elseif ($lon < -88.0) {
            $sat = 'G19'; $satFull = 'GOES19';
            if ($lat >= 38.0) {
                $sector = 'umv'; $label = 'Upper Mississippi Valley';
            } else {
                $sector = 'sp'; $label = 'Southern Plains';
            }
        } else {
            $sat = 'G19'; $satFull = 'GOES19';
            if ($lat >= 37.0) {
                $sector = 'ne'; $label = 'Northeast';
            } else {
                $sector = 'se'; $label = 'Southeast';
            }
        }

        $sectorUpper = strtoupper($sector);
        return [
            'label' => $label,
            'viewerUrl' => "https://www.star.nesdis.noaa.gov/GOES/sector.php?sat={$sat}&sector={$sector}",
            'loopUrl' => "https://cdn.star.nesdis.noaa.gov/{$satFull}/ABI/SECTOR/{$sector}/GEOCOLOR/{$satFull}-{$sectorUpper}-GEOCOLOR-600x600.gif",
            'fallbackImgUrl' => "https://cdn.star.nesdis.noaa.gov/{$satFull}/ABI/SECTOR/{$sector}/GEOCOLOR/latest.jpg",
        ];
    }

    public function get_radar_info(){
        $station = strtoupper(trim($this->nwsMeta['radarStation'] ?? ''));
        if ($station !== '' && preg_match('/^[A-Z0-9]{3,5}$/', $station)) {
            return [
                'station' => $station,
                'label' => "Local Radar ({$station})",
                'viewerUrl' => "https://radar.weather.gov/station/{$station}/standard",
                'loopUrl' => "https://radar.weather.gov/ridge/standard/{$station}_loop.gif",
            ];
        }
        return [
            'station' => 'CONUS',
            'label' => 'National Radar',
            'viewerUrl' => 'https://radar.weather.gov/',
            'loopUrl' => 'https://radar.weather.gov/ridge/standard/CONUS_loop.gif',
        ];
    }

    public function get_url(){
        $context = $this->create_https_context(
            30,
            "User-Agent: weather-parser/1.0 (https://github.com/gpocali/weather-parser)\r\nAccept: application/xml, text/xml"
        );
        $this->rawXML = @file_get_contents($this->url, false, $context);
        if (empty($this->rawXML)) {
            fwrite(STDERR, "Warning: Failed to fetch weather data from {$this->url}\n");
            return false;
        }
        return true;
    }
    
    public function get_forecast(){
        return $this->extract_between($this->rawXML, '<data type="forecast">', '</data>');
    }
    
    public function get_location(){
        return $this->extract_between($this->get_forecast(), '<location>', '</location>');
    }
    
    public function array_location(){
        $locXml = $this->get_location();
        if ($locXml === '') {
            return [];
        }
        $parsed = simplexml_load_string('<xml>' . $locXml . '</xml>', 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        return $this->object2array($parsed);
    }
    
    public function get_day_name_array($layoutKey){
        $afterKey = $this->extract_between($this->get_forecast(), '<layout-key>' . $layoutKey);
        if ($afterKey === '') {
            return [];
        }
        $xml = $this->extract_between($afterKey, '</layout-key>', '</time-layout>');
        if ($xml === '') {
            return [];
        }
        $array = preg_split("/\r\n|\n|\r/", trim($xml));
        $output = [];
        foreach($array as $line){
            if (strpos($line, 'period-name="') !== false) {
                $output[] = $this->decode_xml($this->extract_between($line, 'period-name="', '"'));
            }
        }
        return $output;
    }
    
    public function get_temperature_array($layoutKey){
        $afterKey = $this->extract_between($this->get_forecast(), 'time-layout="' . $layoutKey . '">');
        if ($afterKey === '') {
            return [];
        }
        $xml = $this->extract_between($afterKey, '</name>', '</temperature>');
        if ($xml === '') {
            return [];
        }
        $array = preg_split("/\r\n|\n|\r/", trim($xml));
        $output = [];
        foreach($array as $line){
            if (strpos($line, '<value>') !== false) {
                $output[] = $this->extract_between($line, '<value>', '</value>');
            }
        }
        return $output;
    }
    
    public function array_temperature(){
        $array1name = $this->get_day_name_array('k-p24h-n7-1');
        $array1temp = $this->get_temperature_array('k-p24h-n7-1');
        $array2name = $this->get_day_name_array('k-p24h-n7-2');
        $array2temp = $this->get_temperature_array('k-p24h-n7-2');
        $output = [];
        foreach($array1name as $key=>$value){
            if(isset($array1temp[$key])) $output[] = [$array1name[$key] => $array1temp[$key]];
            if(isset($array2name[$key])) $output[] = [$array2name[$key] => $array2temp[$key]];
        }
        return $output;
    }
    
    public function get_weather_array(){
        $block = $this->extract_between($this->get_forecast(), '<weather time-layout="k-p12h-');
        $xml = $this->extract_between($block, '</name>', '</weather>');
        if ($xml === '') {
            return [];
        }
        $array = preg_split("/\r\n|\n|\r/", trim($xml));
        $output = [];
        foreach($array as $line){
            if (strpos($line, '<weather-conditions weather-summary="') !== false) {
                $output[] = $this->decode_xml($this->extract_between($line, '<weather-conditions weather-summary="', '"/>'));
            }
        }
        return $output;
    }
    
    public function get_forecast_icons_array(){
        $block = $this->extract_between($this->get_forecast(), '<conditions-icon type="forecast-NWS" time-layout="k-p12h-');
        $xml = $this->extract_between($block, '</name>', '</conditions-icon>');
        if ($xml === '') {
            return [];
        }
        $array = preg_split("/\r\n|\n|\r/", trim($xml));
        $output = [];
        foreach($array as $line){
            if (strpos($line, '<icon-link>') !== false) {
                $iconUrl = $this->decode_xml($this->extract_between($line, '<icon-link>', '</icon-link>'));
                $iconUrl = preg_replace('/^http:\/\//i', 'https://', $iconUrl);
                $output[] = $this->is_allowed_https_url($iconUrl, ['weather.gov', 'noaa.gov']) ? $iconUrl : '';
            }
        }
        return $output;
    }
    
    public function get_text_forecast_array(){
        $block = $this->extract_between($this->get_forecast(), '<wordedForecast time-layout="k-p12h-');
        $xml = $this->extract_between($block, '</name>', '</wordedForecast>');
        if ($xml === '') {
            return [];
        }
        $array = preg_split("/\r\n|\n|\r/", trim($xml));
        $output = [];
        foreach($array as $line){
            if (strpos($line, '<text>') !== false) {
                $output[] = $this->decode_xml($this->extract_between($line, '<text>', '</text>'));
            }
        }
        return $output;
    }
    
    public function get_period_times_array($layoutKey){
        $afterKey = $this->extract_between($this->get_forecast(), '<layout-key>' . $layoutKey);
        if ($afterKey === '') {
            return [];
        }
        $xml = $this->extract_between($afterKey, '</layout-key>', '</time-layout>');
        if ($xml === '') {
            return [];
        }
        $starts = [];
        if (preg_match_all('/<start-valid-time[^>]*>([^<]+)<\/start-valid-time>/', $xml, $matches)) {
            foreach ($matches[1] as $iso) {
                $ts = strtotime(trim($iso));
                $starts[] = ($ts !== false) ? $ts : null;
            }
        }
        $output = [];
        $count = count($starts);
        for ($i = 0; $i < $count; $i++) {
            $startTs = $starts[$i];
            $endTs = ($i + 1 < $count && $starts[$i + 1] !== null)
                ? $starts[$i + 1]
                : ($startTs !== null ? $startTs + 43200 : null);
            $output[] = ['start' => $startTs, 'end' => $endTs];
        }
        return $output;
    }

    public function get_precip_array(){
        $forecast = $this->get_forecast();
        if (!preg_match('/<probability-of-precipitation[^>]*time-layout="k-p12h-[^"]*"[^>]*>(.*?)<\/probability-of-precipitation>/s', $forecast, $match)) {
            return [];
        }
        $output = [];
        if (preg_match_all('/<value([^>]*)>([^<]*)<\/value>|<value[^>]*\/>/', $match[1], $vals, PREG_SET_ORDER)) {
            foreach ($vals as $v) {
                $val = isset($v[2]) ? trim($v[2]) : '';
                $output[] = ($val !== '') ? $val : null;
            }
        }
        return $output;
    }

    public function get_period_temps_map(){
        $forecast = $this->get_forecast();
        $map = [];
        if (preg_match_all('/<temperature[^>]*type="(maximum|minimum)"[^>]*time-layout="([^"]+)"[^>]*>(.*?)<\/temperature>/s', $forecast, $blocks, PREG_SET_ORDER)) {
            foreach ($blocks as $block) {
                $type = ($block[1] === 'maximum') ? 'High' : 'Low';
                $layoutKey = $block[2];
                $names = $this->get_day_name_array($layoutKey);
                $values = [];
                if (preg_match_all('/<value>([^<]+)<\/value>/', $block[3], $valMatches)) {
                    $values = $valMatches[1];
                }
                foreach ($names as $idx => $name) {
                    if (isset($values[$idx]) && trim($values[$idx]) !== '') {
                        $map[$name] = ['label' => $type, 'value' => trim($values[$idx])];
                    }
                }
            }
        }
        return $map;
    }

    private function get_hourly_for_period($startTs, $endTs){
        if ($startTs === null || $endTs === null || empty($this->hourlyPeriods)) {
            return [];
        }
        $matched = [];
        foreach ($this->hourlyPeriods as $period) {
            if (empty($period['startTime'])) continue;
            $ts = strtotime($period['startTime']);
            if ($ts === false) continue;
            if ($ts >= $startTs && $ts < $endTs) {
                $matched[] = $period;
            }
        }
        return $matched;
    }

    private function decode_xml($value){
        return html_entity_decode(trim((string)$value), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function esc($value){
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function get_client_script(){
        return <<<'JS'
(function() {
    "use strict";

    try {
        if (localStorage.getItem("weather-theme") === "light") {
            document.documentElement.setAttribute("data-theme", "light");
        }
    } catch (e) {}

    var mediaConfig = {};
    var lastUpdate = "";

    function isSafeHttpsUrl(url) {
        if (typeof url !== "string" || url === "") return false;
        try {
            var parsed = new URL(url, window.location.href);
            return parsed.protocol === "https:";
        } catch (e) {
            return false;
        }
    }

    function updateThemeButton() {
        var btn = document.getElementById("theme-toggle");
        if (!btn) return;
        var isLight = document.documentElement.getAttribute("data-theme") === "light";
        btn.textContent = isLight ? "Dark Mode" : "Light Mode";
        btn.setAttribute("aria-pressed", String(!isLight));
    }

    function toggleTheme() {
        var root = document.documentElement;
        var next = root.getAttribute("data-theme") === "light" ? "dark" : "light";
        root.setAttribute("data-theme", next);
        try {
            localStorage.setItem("weather-theme", next);
        } catch (e) {}
        updateThemeButton();
    }

    function toggleDayDetail(index, evt) {
        if (evt && evt.target && evt.target.closest("a")) return;
        var detailRow = document.getElementById("detail-row-" + index);
        var summaryRow = document.getElementById("forecast-row-" + index);
        var btn = document.getElementById("detail-btn-" + index);
        if (!detailRow || !summaryRow || !btn) return;
        var willOpen = detailRow.hidden;
        detailRow.hidden = !willOpen;
        summaryRow.classList.toggle("is-expanded", willOpen);
        btn.setAttribute("aria-expanded", String(willOpen));
        btn.textContent = willOpen ? "Hide details \u25B4" : "Details \u25BE";
    }

    function setImageryView(type) {
        var cfg = mediaConfig[type];
        if (!cfg) return;
        var title = document.getElementById("imagery-title");
        var img = document.getElementById("imagery-img");
        var status = document.getElementById("imagery-status");
        var extLink = document.getElementById("imagery-external");
        var tabRadar = document.getElementById("tab-radar");
        var tabSat = document.getElementById("tab-satellite");

        if (tabRadar) tabRadar.classList.toggle("is-active", type === "radar");
        if (tabSat) tabSat.classList.toggle("is-active", type === "satellite");

        title.textContent = type === "radar" ? cfg.label : ("Satellite - " + cfg.label);
        if (isSafeHttpsUrl(cfg.viewerUrl)) {
            extLink.href = cfg.viewerUrl;
        } else {
            extLink.removeAttribute("href");
        }
        extLink.textContent = type === "radar" ? "Open Interactive NWS Radar \u2197" : "Open NOAA GOES Viewer \u2197";
        status.textContent = "Loading live imagery...";
        status.hidden = false;

        if (!isSafeHttpsUrl(cfg.loopUrl)) {
            status.textContent = "Unable to load live preview image. Use the link below to open the viewer directly.";
            img.removeAttribute("src");
            return;
        }

        var cacheBust = (cfg.loopUrl.indexOf("?") === -1 ? "?" : "&") + "_t=" + Date.now();
        img.dataset.fallbackTried = "0";
        img.alt = title.textContent;
        img.onload = function() {
            status.hidden = true;
        };
        img.onerror = function() {
            if (isSafeHttpsUrl(cfg.fallbackImgUrl) && img.dataset.fallbackTried === "0") {
                img.dataset.fallbackTried = "1";
                img.src = cfg.fallbackImgUrl + (cfg.fallbackImgUrl.indexOf("?") === -1 ? "?" : "&") + "_t=" + Date.now();
            } else {
                status.textContent = "Unable to load live preview image. Use the link below to open the viewer directly.";
                status.hidden = false;
            }
        };
        img.src = cfg.loopUrl + cacheBust;
    }

    function openImageryModal(type) {
        var dialog = document.getElementById("imagery-dialog");
        if (!dialog) return;
        setImageryView(type);
        if (typeof dialog.showModal === "function") {
            if (!dialog.open) dialog.showModal();
        } else {
            dialog.setAttribute("open", "");
        }
    }

    function closeImageryModal() {
        var dialog = document.getElementById("imagery-dialog");
        if (!dialog) return;
        if (typeof dialog.close === "function") {
            dialog.close();
        } else {
            dialog.removeAttribute("open");
        }
    }

    function checkLastUpdate() {
        if (!lastUpdate || typeof window.fetch !== "function") return;
        fetch("lastUpdate", { cache: "no-store" })
            .then(function(res) {
                if (!res.ok) return null;
                return res.text();
            })
            .then(function(text) {
                if (typeof text !== "string") return;
                var trimmed = text.trim();
                if (trimmed !== "" && trimmed !== lastUpdate) {
                    window.location.reload();
                }
            })
            .catch(function() {});
    }

    document.addEventListener("DOMContentLoaded", function() {
        var body = document.body;
        if (body) {
            lastUpdate = body.dataset.lastUpdate || "";
            if (body.dataset.mediaConfig) {
                try {
                    mediaConfig = JSON.parse(body.dataset.mediaConfig) || {};
                } catch (e) {
                    mediaConfig = {};
                }
            }
        }

        updateThemeButton();

        var themeBtn = document.getElementById("theme-toggle");
        if (themeBtn) {
            themeBtn.addEventListener("click", toggleTheme);
        }

        document.querySelectorAll("[data-open-imagery]").forEach(function(el) {
            el.addEventListener("click", function() {
                openImageryModal(el.dataset.openImagery);
            });
        });

        document.querySelectorAll("[data-set-imagery]").forEach(function(el) {
            el.addEventListener("click", function() {
                setImageryView(el.dataset.setImagery);
            });
        });

        var closeBtn = document.getElementById("imagery-close");
        if (closeBtn) {
            closeBtn.addEventListener("click", closeImageryModal);
        }

        var dialog = document.getElementById("imagery-dialog");
        if (dialog) {
            dialog.addEventListener("click", function(e) {
                if (e.target === dialog) closeImageryModal();
            });
        }

        document.querySelectorAll("tr[data-detail-index]").forEach(function(row) {
            row.addEventListener("click", function(evt) {
                toggleDayDetail(row.dataset.detailIndex, evt);
            });
        });

        document.querySelectorAll("button[data-detail-toggle]").forEach(function(btn) {
            btn.addEventListener("click", function(evt) {
                evt.stopPropagation();
                toggleDayDetail(btn.dataset.detailToggle, evt);
            });
        });

        if (lastUpdate) {
            window.setInterval(checkLastUpdate, 10000);
        }
    });
})();
JS;
    }

    public function array_forecast(){
        $arrayName = $this->get_day_name_array("k-p12h-");
        $arraySummary = $this->get_weather_array();
        $arrayIcon = $this->get_forecast_icons_array();
        $arrayText = $this->get_text_forecast_array();
        $arrayTimes = $this->get_period_times_array("k-p12h-");
        $arrayPrecip = $this->get_precip_array();
        $tempsMap = $this->get_period_temps_map();
        $output = [];
        foreach($arrayName as $key=>$value){
            if(isset($arraySummary[$key]) && isset($arrayIcon[$key]) && isset($arrayText[$key])) {
                $periodName = $arrayName[$key];
                $output[] = [$periodName => [
                    'summary' => $arraySummary[$key],
                    'icon' => $arrayIcon[$key],
                    'text' => $arrayText[$key],
                    'start' => $arrayTimes[$key]['start'] ?? null,
                    'end' => $arrayTimes[$key]['end'] ?? null,
                    'precip' => $arrayPrecip[$key] ?? null,
                    'temp' => $tempsMap[$periodName] ?? null,
                ]];
            }
        }
        return $output;
    }
    
    public function display_all($date){
        $copyright = (date("Y") != 2021) ? '2021-'.date("Y") : '2021';
        $locationDesc = $this->esc($this->array_location()['description'] ?? 'Local');
        $radar = $this->get_radar_info();
        $sat = $this->get_satellite_info();
        $aqi = $this->get_air_quality();
        $graphicalUrl = "https://forecast.weather.gov/MapClick.php?lat=" . rawurlencode($this->lat) . "&lon=" . rawurlencode($this->lon) . "&FcstType=graphical";
        $nwsPointUrl = "https://forecast.weather.gov/MapClick.php?lat=" . rawurlencode($this->lat) . "&lon=" . rawurlencode($this->lon);

        $aqiBannerHtml = '';
        if (is_array($aqi)) {
            $aqiStyle = '--aqi-color: '.$this->esc($aqi['color']).'; --aqi-text: '.$this->esc($aqi['textColor']).';';
            $metaParts = [];
            if (!empty($aqi['pollutant'])) {
                $metaParts[] = '<span>Primary: <strong>'.$this->esc($aqi['pollutant']).'</strong></span>';
            }
            if (!empty($aqi['reportingArea'])) {
                $metaParts[] = '<span>'.$this->esc($aqi['reportingArea']).'</span>';
            }
            if (!empty($aqi['observedAt'])) {
                $metaParts[] = '<span>Observed '.$this->esc($aqi['observedAt']).'</span>';
            }
            $metaRowHtml = !empty($metaParts) ? '<div class="aqi-meta-row">'.implode(' &middot; ', $metaParts).'</div>' : '';

            $aqiBannerHtml = '<section class="aqi-banner" style="'.$aqiStyle.'" aria-label="Current Day Air Quality Index">'
                .'<div class="aqi-main">'
                .'<div class="aqi-score-badge" title="US EPA Air Quality Index">'
                .'<span class="aqi-score-value">'.$this->esc($aqi['aqi']).'</span>'
                .'<span class="aqi-score-label">AQI</span>'
                .'</div>'
                .'<div class="aqi-info">'
                .'<div class="aqi-heading">'
                .'<span>Today&rsquo;s Air Quality</span>'
                .'<span class="aqi-category-pill">'.$this->esc($aqi['category']).'</span>'
                .'</div>'
                .'<div class="aqi-advice">'.$this->esc($aqi['advice']).'</div>'
                .'<div class="aqi-scale" role="img" aria-label="AQI '.$this->esc($aqi['aqi']).' - '.$this->esc($aqi['category']).' on EPA 0 to 500 scale">'
                .'<span class="aqi-scale-seg" style="background:#00e400;" title="0-50 Good"></span>'
                .'<span class="aqi-scale-seg" style="background:#ffff00;" title="51-100 Moderate"></span>'
                .'<span class="aqi-scale-seg" style="background:#ff7e00;" title="101-150 Unhealthy for Sensitive Groups"></span>'
                .'<span class="aqi-scale-seg" style="background:#ff0000;" title="151-200 Unhealthy"></span>'
                .'<span class="aqi-scale-seg" style="background:#8f3f97;" title="201-300 Very Unhealthy"></span>'
                .'<span class="aqi-scale-seg" style="background:#7e0023;" title="301+ Hazardous"></span>'
                .'<span class="aqi-scale-marker" style="left:'.$this->esc($aqi['scalePercent']).'%;"></span>'
                .'</div>'
                .'</div>'
                .'</div>'
                .'<div class="aqi-meta">'
                .$metaRowHtml
                .'<div class="aqi-meta-row">'
                .'<span>Source: '.$this->esc($aqi['source']).'</span>'
                .'&middot;'
                .'<a href="'.$this->esc($aqi['sourceUrl']).'" target="_blank" rel="noopener noreferrer">AirNow.gov &#x2197;</a>'
                .'</div>'
                .'</div>'
                .'</section>';
        }

        $mediaConfigJson = json_encode(
            ['radar' => $radar, 'satellite' => $sat],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        $mediaConfigAttr = $this->esc($mediaConfigJson !== false ? $mediaConfigJson : '{}');
        $lastUpdateAttr = $this->esc($date);
        
        $header = '<!doctype html>
<html lang="en" data-theme="dark">
    <head>
        <meta charset="utf-8">
        <title>Local Weather Forecast - '.$locationDesc.'</title>
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="color-scheme" content="dark light">
        <script src="app.js"></script>
        <style>
            *, *::before, *::after {
                box-sizing: border-box;
            }
            html {
                font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
                line-height: 1.5;
            }
            body {
                margin: 0;
                font-size: 1rem;
                font-weight: 400;
                background-color: var(--bg-page);
                color: var(--text-primary);
            }
            h2, h3, h5 {
                margin-top: 0;
                margin-bottom: 0.5rem;
                font-weight: 500;
                line-height: 1.2;
            }
            h2 { font-size: 2rem; }
            h3 { font-size: 1.75rem; }
            h5 { font-size: 1.25rem; }
            p { margin-top: 0; margin-bottom: 1rem; }
            .container {
                width: 100%;
                max-width: 1140px;
                padding-right: 15px;
                padding-left: 15px;
                margin-right: auto;
                margin-left: auto;
            }
            .text-center { text-align: center; }
            .mt-3 { margin-top: 1rem; }
            .mt-4 { margin-top: 1.5rem; }
            .mb-0 { margin-bottom: 0; }
            .mb-2 { margin-bottom: 0.5rem; }
            .mb-4 { margin-bottom: 1.5rem; }
            .table-responsive {
                display: block;
                width: 100%;
                overflow-x: auto;
                -webkit-overflow-scrolling: touch;
            }
            .table {
                width: 100%;
                margin-bottom: 1rem;
                border-collapse: collapse;
                background-color: var(--bg-surface);
                color: var(--text-primary);
            }
            .table th,
            .table td {
                padding: 0.75rem;
                vertical-align: middle;
                border-top: 1px solid var(--border-color);
            }
            .table-bordered {
                border: 1px solid var(--border-color);
            }
            .table-bordered td,
            .table-bordered th {
                border: 1px solid var(--border-color);
            }
            .table-sm th,
            .table-sm td {
                padding: 0.3rem;
            }
            :root,
            [data-theme="dark"] {
                color-scheme: dark;
                --bg-page: #0f1419;
                --bg-surface: #181e26;
                --bg-surface-alt: #1d2530;
                --bg-row-hover: #243040;
                --bg-detail: #131922;
                --text-primary: #e6edf3;
                --text-muted: #9aa6b2;
                --border-color: #2b3544;
                --link-color: #6cb6ff;
                --link-hover: #96cbff;
                --btn-bg: #1e2631;
                --btn-hover: #283342;
                --badge-bg: #243040;
                --accent-color: #4c9aff;
                --icon-filter: brightness(0.92);
            }
            [data-theme="light"] {
                color-scheme: light;
                --bg-page: #ffffff;
                --bg-surface: #ffffff;
                --bg-surface-alt: #f8f9fa;
                --bg-row-hover: #eef3f8;
                --bg-detail: #f4f7fa;
                --text-primary: #212529;
                --text-muted: #5c6670;
                --border-color: #dee2e6;
                --link-color: #0056b3;
                --link-hover: #003d80;
                --btn-bg: #f1f3f5;
                --btn-hover: #e2e6ea;
                --badge-bg: #e9ecef;
                --accent-color: #0056b3;
                --icon-filter: none;
            }
            .page-header {
                display: flex;
                align-items: center;
                justify-content: center;
                position: relative;
                flex-wrap: wrap;
                gap: 0.75rem;
            }
            .theme-toggle,
            .toolbar-btn {
                background-color: var(--btn-bg);
                color: var(--text-primary);
                border: 1px solid var(--border-color);
                border-radius: 0.375rem;
                padding: 0.35rem 0.75rem;
                font-size: 0.875rem;
                cursor: pointer;
                text-decoration: none;
                display: inline-flex;
                align-items: center;
                gap: 0.35rem;
                line-height: 1.4;
            }
            .theme-toggle {
                position: absolute;
                right: 0;
            }
            .theme-toggle:hover,
            .toolbar-btn:hover {
                background-color: var(--btn-hover);
                color: var(--text-primary);
                text-decoration: none;
            }
            .media-toolbar {
                display: flex;
                justify-content: center;
                flex-wrap: wrap;
                gap: 0.5rem;
                margin-top: 0.85rem;
            }
            .hint-meta {
                font-size: 0.85rem;
                color: var(--text-muted);
                margin-top: 0.5rem;
                margin-bottom: 0;
            }
            @media (max-width: 768px) {
                .theme-toggle {
                    position: static;
                }
            }
            .table {
                background-color: var(--bg-surface);
                color: var(--text-primary);
            }
            .table-bordered,
            .table-bordered td,
            .table-bordered th {
                border-color: var(--border-color);
            }
            .forecast-row {
                cursor: pointer;
                transition: background-color 0.15s ease;
            }
            .forecast-row.alt-row {
                background-color: var(--bg-surface-alt);
            }
            .forecast-row:hover,
            .forecast-row.is-expanded {
                background-color: var(--bg-row-hover);
            }
            .table td {
                vertical-align: middle;
            }
            .table img {
                border-radius: 6px;
                filter: var(--icon-filter);
            }
            .period-cell {
                min-width: 145px;
            }
            .period-title {
                margin-bottom: 0.25rem;
                font-size: 1.35rem;
            }
            .period-temp {
                font-size: 0.9rem;
                color: var(--text-muted);
                margin-bottom: 0.35rem;
            }
            .detail-toggle-btn {
                background-color: var(--btn-bg);
                color: var(--link-color);
                border: 1px solid var(--border-color);
                border-radius: 0.25rem;
                padding: 0.15rem 0.5rem;
                font-size: 0.78rem;
                cursor: pointer;
            }
            .detail-toggle-btn:hover {
                background-color: var(--btn-hover);
            }
            .detail-row {
                background-color: var(--bg-detail);
            }
            .detail-panel {
                text-align: left;
                padding: 0.5rem 0.25rem;
            }
            .detail-header {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                justify-content: space-between;
                gap: 0.5rem;
                margin-bottom: 0.75rem;
            }
            .detail-badges {
                display: flex;
                flex-wrap: wrap;
                gap: 0.4rem;
            }
            .detail-badge {
                background-color: var(--badge-bg);
                border: 1px solid var(--border-color);
                border-radius: 999px;
                padding: 0.2rem 0.65rem;
                font-size: 0.82rem;
                color: var(--text-primary);
            }
            .detail-links {
                display: flex;
                flex-wrap: wrap;
                gap: 0.75rem;
                font-size: 0.85rem;
            }
            .hourly-table {
                width: 100%;
                margin-bottom: 0;
                font-size: 0.86rem;
                background-color: var(--bg-surface);
            }
            .hourly-table th {
                background-color: var(--bg-surface-alt);
                color: var(--text-muted);
                font-weight: 600;
                white-space: nowrap;
            }
            .hourly-table td,
            .hourly-table th {
                padding: 0.4rem 0.6rem;
                border-color: var(--border-color);
            }
            .hourly-empty {
                font-size: 0.88rem;
                color: var(--text-muted);
                margin-bottom: 0;
            }
            dialog.imagery-dialog {
                background-color: var(--bg-surface);
                color: var(--text-primary);
                border: 1px solid var(--border-color);
                border-radius: 0.5rem;
                padding: 0;
                width: min(92vw, 720px);
                max-height: 92vh;
                box-shadow: 0 18px 48px rgba(0, 0, 0, 0.45);
            }
            dialog.imagery-dialog::backdrop {
                background: rgba(0, 0, 0, 0.65);
            }
            .dialog-inner {
                padding: 1rem;
                display: flex;
                flex-direction: column;
                gap: 0.75rem;
            }
            .dialog-head {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 0.5rem;
                flex-wrap: wrap;
                border-bottom: 1px solid var(--border-color);
                padding-bottom: 0.65rem;
            }
            .dialog-tabs {
                display: flex;
                gap: 0.4rem;
            }
            .dialog-tabs .toolbar-btn.is-active {
                border-color: var(--accent-color);
                color: var(--link-color);
                font-weight: 600;
            }
            .dialog-body {
                text-align: center;
            }
            .dialog-body img {
                max-width: 100%;
                max-height: 62vh;
                border-radius: 0.375rem;
                border: 1px solid var(--border-color);
                background-color: #000;
            }
            .dialog-foot {
                display: flex;
                justify-content: space-between;
                align-items: center;
                flex-wrap: wrap;
                gap: 0.5rem;
                border-top: 1px solid var(--border-color);
                padding-top: 0.65rem;
            }
            a {
                color: var(--link-color);
            }
            a:hover {
                color: var(--link-hover);
            }
            .footer-meta {
                color: var(--text-muted);
            }
            .aqi-banner {
                display: flex;
                align-items: center;
                justify-content: space-between;
                flex-wrap: wrap;
                gap: 0.9rem 1.25rem;
                margin-top: 0.9rem;
                padding: 0.85rem 1rem;
                background-color: var(--bg-surface);
                border: 1px solid var(--border-color);
                border-left: 6px solid var(--aqi-color, var(--accent-color));
                border-radius: 0.5rem;
                text-align: left;
            }
            .aqi-main {
                display: flex;
                align-items: center;
                gap: 0.9rem;
                flex: 1 1 320px;
                min-width: 0;
            }
            .aqi-score-badge {
                display: flex;
                flex-direction: column;
                align-items: center;
                justify-content: center;
                min-width: 72px;
                padding: 0.45rem 0.65rem;
                border-radius: 0.5rem;
                background-color: var(--aqi-color, var(--badge-bg));
                color: var(--aqi-text, var(--text-primary));
                font-weight: 700;
                line-height: 1.1;
                box-shadow: 0 2px 6px rgba(0, 0, 0, 0.2);
                flex-shrink: 0;
            }
            .aqi-score-value {
                font-size: 1.55rem;
                letter-spacing: -0.02em;
            }
            .aqi-score-label {
                font-size: 0.68rem;
                text-transform: uppercase;
                letter-spacing: 0.08em;
                opacity: 0.9;
                margin-top: 0.15rem;
            }
            .aqi-info {
                flex: 1 1 auto;
                min-width: 0;
            }
            .aqi-heading {
                display: flex;
                align-items: center;
                flex-wrap: wrap;
                gap: 0.45rem;
                font-size: 0.98rem;
                font-weight: 600;
                margin-bottom: 0.2rem;
            }
            .aqi-category-pill {
                display: inline-flex;
                align-items: center;
                padding: 0.12rem 0.55rem;
                border-radius: 999px;
                background-color: var(--aqi-color, var(--badge-bg));
                color: var(--aqi-text, var(--text-primary));
                font-size: 0.78rem;
                font-weight: 700;
            }
            .aqi-advice {
                font-size: 0.84rem;
                color: var(--text-muted);
                margin-bottom: 0.45rem;
            }
            .aqi-scale {
                position: relative;
                display: grid;
                grid-template-columns: repeat(6, 1fr);
                height: 7px;
                border-radius: 999px;
                overflow: visible;
                max-width: 340px;
                background: var(--border-color);
            }
            .aqi-scale-seg {
                height: 100%;
            }
            .aqi-scale-seg:first-child {
                border-radius: 999px 0 0 999px;
            }
            .aqi-scale-seg:nth-child(6) {
                border-radius: 0 999px 999px 0;
            }
            .aqi-scale-marker {
                position: absolute;
                top: 50%;
                width: 13px;
                height: 13px;
                border-radius: 50%;
                background-color: var(--bg-page);
                border: 3px solid var(--text-primary);
                transform: translate(-50%, -50%);
                box-shadow: 0 1px 4px rgba(0, 0, 0, 0.45);
            }
            .aqi-meta {
                display: flex;
                flex-direction: column;
                align-items: flex-end;
                gap: 0.25rem;
                font-size: 0.8rem;
                color: var(--text-muted);
                flex-shrink: 0;
            }
            .aqi-meta-row {
                display: flex;
                flex-wrap: wrap;
                justify-content: flex-end;
                gap: 0.4rem;
            }
            .period-aqi {
                display: inline-flex;
                align-items: center;
                gap: 0.3rem;
                padding: 0.12rem 0.5rem;
                border-radius: 999px;
                background-color: var(--aqi-color, var(--badge-bg));
                color: var(--aqi-text, var(--text-primary));
                font-size: 0.76rem;
                font-weight: 700;
                margin-bottom: 0.35rem;
                line-height: 1.3;
            }
            .detail-badge-aqi {
                background-color: var(--aqi-color, var(--badge-bg));
                color: var(--aqi-text, var(--text-primary));
                border-color: transparent;
                font-weight: 700;
            }
            @media (max-width: 768px) {
                .aqi-meta {
                    align-items: flex-start;
                }
                .aqi-meta-row {
                    justify-content: flex-start;
                }
            }
        </style>
    </head>
    <body data-last-update="'.$lastUpdateAttr.'" data-media-config="'.$mediaConfigAttr.'"><div class="container text-center mt-4 mb-4">
        <div class="page-header">
            <h2 class="mb-0">Local Weather Forecast - '.$locationDesc.'</h2>
            <button id="theme-toggle" type="button" class="theme-toggle" aria-label="Toggle color theme">Light Mode</button>
        </div>
        <div class="media-toolbar" role="toolbar" aria-label="Radar, satellite, and detailed forecast links">
            <button type="button" class="toolbar-btn" data-open-imagery="radar">&#x1F4E1; '.$this->esc($radar['label']).'</button>
            <button type="button" class="toolbar-btn" data-open-imagery="satellite">&#x1F6F0;&#xFE0F; Satellite ('.$this->esc($sat['label']).')</button>
            <a class="toolbar-btn" href="'.$this->esc($graphicalUrl).'" target="_blank" rel="noopener noreferrer">&#x1F4C8; Hourly Graph &#x2197;</a>
            <a class="toolbar-btn" href="'.$this->esc($nwsPointUrl).'" target="_blank" rel="noopener noreferrer">&#x1F310; NWS Forecast &#x2197;</a>
        </div>'.$aqiBannerHtml.'
        <p class="hint-meta">Click any forecast period below for hourly breakdown and detailed metrics.</p>
        <table class="table table-bordered mt-3">';
                
        $footer = '</table>
        <p class="mt-3 footer-meta">Generated from <a href="'.$this->esc($this->url).'" target="_blank" rel="noopener noreferrer">'.$this->esc(explode("/", $this->url)[2]).'</a>: '.date("M j, Y H:i:s T").'</p>
        <p class="footer-meta">&copy;'.$copyright.' Gregory Pocali</p>
    </div>
    <dialog id="imagery-dialog" class="imagery-dialog" aria-labelledby="imagery-title">
        <div class="dialog-inner">
            <div class="dialog-head">
                <h5 id="imagery-title" class="mb-0">Weather Imagery</h5>
                <div class="dialog-tabs">
                    <button id="tab-radar" type="button" class="toolbar-btn" data-set-imagery="radar">Radar</button>
                    <button id="tab-satellite" type="button" class="toolbar-btn" data-set-imagery="satellite">Satellite</button>
                    <button id="imagery-close" type="button" class="toolbar-btn" aria-label="Close imagery dialog">&times; Close</button>
                </div>
            </div>
            <div class="dialog-body">
                <p id="imagery-status" class="footer-meta mb-2">Loading live imagery...</p>
                <img id="imagery-img" src="" alt="Live weather imagery" />
            </div>
            <div class="dialog-foot">
                <span class="footer-meta" style="font-size: 0.82rem;">Source: NOAA / National Weather Service</span>
                <a id="imagery-external" href="#" target="_blank" rel="noopener noreferrer">Open Viewer &#x2197;</a>
            </div>
        </div>
    </dialog>
    </body></html>';

        $output = $header;
        $rowIdx = 0;
        foreach($this->array_forecast() as $line){
            $k = key($line);
            $item = $line[$k];
            $altClass = ($rowIdx % 2 === 1) ? ' alt-row' : '';
            $tempText = '';
            if (!empty($item['temp'])) {
                $tempText = '<div class="period-temp">'.$this->esc($item['temp']['label']).': '.$this->esc($item['temp']['value']).'&deg;F</div>';
            }
            $periodAqiHtml = '';
            if ($rowIdx === 0 && is_array($aqi)) {
                $rowAqiStyle = '--aqi-color: '.$this->esc($aqi['color']).'; --aqi-text: '.$this->esc($aqi['textColor']).';';
                $periodAqiHtml = '<div><span class="period-aqi" style="'.$rowAqiStyle.'" title="'.$this->esc('AQI '.$aqi['aqi'].' - '.$aqi['category']).'">AQI '.$this->esc($aqi['aqi']).' &middot; '.$this->esc($aqi['category']).'</span></div>';
            }

            $iconCellHtml = ($item['icon'] !== '')
                ? '<img src="'.$this->esc($item['icon']).'" alt="'.$this->esc($item['summary']).'" />'
                : $this->esc($item['summary']);

            $output .= '<tr id="forecast-row-'.$rowIdx.'" class="forecast-row'.$altClass.'" data-detail-index="'.$rowIdx.'">'
                .'<td class="period-cell" align="center">'
                .'<h3 class="period-title">'.$this->esc($k).'</h3>'
                .$tempText
                .$periodAqiHtml
                .'<button id="detail-btn-'.$rowIdx.'" type="button" class="detail-toggle-btn" data-detail-toggle="'.$rowIdx.'" aria-expanded="false" aria-controls="detail-row-'.$rowIdx.'">Details &#x25BE;</button>'
                .'</td>'
                .'<td>'.$iconCellHtml.'</td>'
                .'<td>'.$this->esc($item['text']).'</td>'
                .'</tr>';

            // Build expandable detail panel
            $badges = [];
            if (!empty($item['temp'])) {
                $badges[] = '<span class="detail-badge">'.$this->esc($item['temp']['label']).' '.$this->esc($item['temp']['value']).'&deg;F</span>';
            }
            if ($item['precip'] !== null && $item['precip'] !== '') {
                $badges[] = '<span class="detail-badge">Precip: '.$this->esc($item['precip']).'%</span>';
            }
            if ($rowIdx === 0 && is_array($aqi)) {
                $detailAqiStyle = '--aqi-color: '.$this->esc($aqi['color']).'; --aqi-text: '.$this->esc($aqi['textColor']).';';
                $pollutantSuffix = !empty($aqi['pollutant']) ? ' ('.$this->esc($aqi['pollutant']).')' : '';
                $badges[] = '<span class="detail-badge detail-badge-aqi" style="'.$detailAqiStyle.'">AQI: '.$this->esc($aqi['aqi']).' &ndash; '.$this->esc($aqi['category']).$pollutantSuffix.'</span>';
            }
            if (!empty($item['summary'])) {
                $badges[] = '<span class="detail-badge">'.$this->esc($item['summary']).'</span>';
            }

            $hourly = $this->get_hourly_for_period($item['start'], $item['end']);
            $hourlyHtml = '';
            if (!empty($hourly)) {
                $hourlyHtml .= '<div class="table-responsive"><table class="table table-bordered table-sm hourly-table">'
                    .'<thead><tr><th>Time</th><th>Temp</th><th>Precip</th><th>Wind</th><th>Humidity</th><th>Conditions</th></tr></thead><tbody>';
                foreach ($hourly as $hr) {
                    $hrTime = !empty($hr['startTime']) ? date('g A', strtotime($hr['startTime'])) : '-';
                    $hrTemp = isset($hr['temperature']) ? $this->esc($hr['temperature']).'&deg;'.$this->esc($hr['temperatureUnit'] ?? 'F') : '-';
                    $hrPop = isset($hr['probabilityOfPrecipitation']['value']) && $hr['probabilityOfPrecipitation']['value'] !== null
                        ? $this->esc($hr['probabilityOfPrecipitation']['value']).'%' : '-';
                    $hrWind = trim(($hr['windSpeed'] ?? '').' '.($hr['windDirection'] ?? ''));
                    $hrWind = ($hrWind !== '') ? $this->esc($hrWind) : '-';
                    $hrHum = isset($hr['relativeHumidity']['value']) && $hr['relativeHumidity']['value'] !== null
                        ? $this->esc($hr['relativeHumidity']['value']).'%' : '-';
                    $hrShort = $this->esc($hr['shortForecast'] ?? '-');
                    $hourlyHtml .= '<tr>'
                        .'<td>'.$this->esc($hrTime).'</td>'
                        .'<td>'.$hrTemp.'</td>'
                        .'<td>'.$hrPop.'</td>'
                        .'<td>'.$hrWind.'</td>'
                        .'<td>'.$hrHum.'</td>'
                        .'<td>'.$hrShort.'</td>'
                        .'</tr>';
                }
                $hourlyHtml .= '</tbody></table></div>';
            } else {
                $hourlyHtml = '<p class="hourly-empty">Hour-by-hour breakdown is not available for this period. Use the NWS Hourly Graph link above for extended graphical details.</p>';
            }

            $output .= '<tr id="detail-row-'.$rowIdx.'" class="detail-row" hidden>'
                .'<td colspan="3"><div class="detail-panel">'
                .'<div class="detail-header">'
                .'<div class="detail-badges">'.implode('', $badges).'</div>'
                .'<div class="detail-links">'
                .'<a href="'.$this->esc($graphicalUrl).'" target="_blank" rel="noopener noreferrer">NWS Hourly Graph &#x2197;</a>'
                .'<a href="'.$this->esc($nwsPointUrl).'" target="_blank" rel="noopener noreferrer">Full NWS Forecast &#x2197;</a>'
                .'</div>'
                .'</div>'
                .$hourlyHtml
                .'</div></td>'
                .'</tr>';

            $rowIdx++;
        }
        $output .= $footer;
        return $output;
    }
}

function write_file_atomic($path, $contents){
    $dir = dirname($path);
    $tmp = @tempnam($dir, '.tmp-weather-');
    if ($tmp === false) {
        fwrite(STDERR, "Error: Failed to create temporary file in {$dir}\n");
        return false;
    }
    $bytes = @file_put_contents($tmp, $contents, LOCK_EX);
    if ($bytes === false || $bytes !== strlen($contents)) {
        @unlink($tmp);
        fwrite(STDERR, "Error: Failed to write temporary file {$tmp}\n");
        return false;
    }
    @chmod($tmp, 0644);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        fwrite(STDERR, "Error: Failed to move {$tmp} to {$path}\n");
        return false;
    }
    return true;
}

// Runtime Service Loop Execution
$cachedNwsMeta = null;
while (true) {
    $dwml = new dwml_parser($url, $lat, $lon, $cachedNwsMeta, $airnowApiKey);
    if ($dwml->get_url()) {
        $dwml->fetch_nws_details();
        $dwml->fetch_air_quality();
        $cachedNwsMeta = $dwml->get_nws_meta();

        $lines = $dwml->array_forecast();
        $output = [];
        $index = 0;
        
        foreach($lines as $line){
            if($index > 1){ break; }
            $k = key($line);
            $output[$index] = $k.' Forecast.....';
            $prefixLength = strlen($output[$index]);
            foreach(explode(" ", $line[$k]['text']) as $word){
                if(strlen($output[$index])+strlen($word) >= 155){
                    $output[$index] .= "\n";
                    $index++;
                    $output[$index] = str_pad("", $prefixLength, " ");
                }
                $output[$index] .= " ".str_replace('%', '\%', $word);
            }
            $output[$index] .= "\n";
            $index++;
        }

        $date = date("Y-m-d H:i:s T");

        if (!is_dir($outputDir)) {
            @mkdir($outputDir, 0755, true);
        }

        // Write assets atomically; update lastUpdate last so clients never see partial files
        write_file_atomic("$outputDir/nvr-display.txt", implode("", $output));
        $jsOk = write_file_atomic("$outputDir/app.js", $dwml->get_client_script());
        $htmlOk = write_file_atomic("$outputDir/index.html", $dwml->display_all($date));
        if ($jsOk && $htmlOk) {
            write_file_atomic("$outputDir/lastUpdate", $date);
        }
        sleep(600);
    } else {
        if (!file_exists("$outputDir/index.html")) {
            fwrite(STDERR, "Initial weather fetch failed; retrying in 15 seconds...\n");
            sleep(15);
        } else {
            sleep(600);
        }
    }
}
?>