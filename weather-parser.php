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
date_default_timezone_set($config['TIMEZONE'] ?? 'US/Eastern');

$lat = $config['LATITUDE'] ?? '40.7128';
$lon = $config['LONGITUDE'] ?? '-74.0060';
$airnowApiKey = trim((string)(getenv('AIRNOW_API_KEY') ?: ($config['AIRNOW_API_KEY'] ?? '')));
$outputDir = rtrim($config['OUTPUT_DIR'] ?? '/var/www/weather', '/');
$url = "https://forecast.weather.gov/MapClick.php?lat={$lat}&lon={$lon}&unit=0&lg=english&FcstType=dwml";

class dwml_parser {
    private $url;
    private $lat;
    private $lon;
    private $airnowApiKey;
    private $rawXML;
    private $nwsMeta = null;
    private $hourlyPeriods = [];
    private $airQuality = null;

    private function object2array($object) { return @json_decode(@json_encode($object),1); }
    
    public function __construct($url, $lat = '40.7128', $lon = '-74.0060', $cachedMeta = null, $airnowApiKey = ''){
        $this->url = $url;
        $this->lat = (string)$lat;
        $this->lon = (string)$lon;
        $this->nwsMeta = $cachedMeta;
        $this->airnowApiKey = trim((string)$airnowApiKey);
    }

    private function fetch_json($url){
        $context = stream_context_create([
            "http" => [
                "timeout" => 15,
                "header" => "User-Agent: weather-parser/1.0 (https://github.com/gpocali/weather-parser)\r\nAccept: application/geo+json, application/json"
            ]
        ]);
        $raw = @file_get_contents($url, false, $context);
        if (empty($raw)) {
            return null;
        }
        $decoded = @json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    public function fetch_nws_details(){
        if ($this->nwsMeta === null) {
            $pointsUrl = "https://api.weather.gov/points/{$this->lat},{$this->lon}";
            $points = $this->fetch_json($pointsUrl);
            if (isset($points['properties'])) {
                $props = $points['properties'];
                $this->nwsMeta = [
                    'radarStation' => $props['radarStation'] ?? '',
                    'cwa' => $props['cwa'] ?? '',
                    'forecastHourly' => $props['forecastHourly'] ?? '',
                ];
            }
        }

        if (!empty($this->nwsMeta['forecastHourly'])) {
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
        $context = stream_context_create([
            "http" => [
                "timeout" => 30,
                "header" => "User-Agent: Mozilla/5.0 (Windows NT 10.0; WOW64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/50.0.2661.102 Safari/537.36"
            ]
        ]);
        $this->rawXML = @file_get_contents($this->url, false, $context);
        if (empty($this->rawXML)) {
            fwrite(STDERR, "Warning: Failed to fetch weather data from {$this->url}\n");
            return false;
        }
        return true;
    }
    
    public function get_forecast(){
        if (strpos($this->rawXML, '<data type="forecast">') === false) return '';
        return explode('</data>', explode('<data type="forecast">', $this->rawXML)[1])[0];
    }
    
    public function get_location(){
        return explode('</location>', explode('<location>', $this->get_forecast())[1])[0];
    }
    
    public function array_location(){
        return $this->object2array(simplexml_load_string('<xml>'.$this->get_location().'</xml>'));
    }
    
    public function get_day_name_array($layoutKey){
        if (strpos($this->get_forecast(), '<layout-key>'.$layoutKey) === false) return [];
        $xml = explode('</time-layout>', explode('</layout-key>', explode('<layout-key>'.$layoutKey, $this->get_forecast())[1])[1])[0];
        $array = preg_split("/\r\n|\n|\r/", trim($xml));
        $output = [];
        foreach($array as $line){
            if (strpos($line, 'period-name="') !== false) {
                $output[] = $this->decode_xml(explode('"', explode('period-name="', $line)[1])[0]);
            }
        }
        return $output;
    }
    
    public function get_temperature_array($layoutKey){
        if (strpos($this->get_forecast(), 'time-layout="'.$layoutKey.'">') === false) return [];
        $xml = explode('</temperature>', explode('</name>', explode('time-layout="'.$layoutKey.'">', $this->get_forecast())[1])[1])[0];
        $array = preg_split("/\r\n|\n|\r/", trim($xml));
        $output = [];
        foreach($array as $line){
            if (strpos($line, '<value>') !== false) {
                $output[] = explode('</value>', explode('<value>', $line)[1])[0];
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
        $xml = explode('</weather>', explode('</name>', explode('<weather time-layout="k-p12h-', $this->get_forecast())[1])[1])[0];
        $array = preg_split("/\r\n|\n|\r/", trim($xml));
        $output = [];
        foreach($array as $line){
            if (strpos($line, '<weather-conditions weather-summary="') !== false) {
                $output[] = $this->decode_xml(explode('"/>', explode('<weather-conditions weather-summary="', $line)[1])[0]);
            }
        }
        return $output;
    }
    
    public function get_forecast_icons_array(){
        $xml = explode('</conditions-icon>', explode('</name>', explode('<conditions-icon type="forecast-NWS" time-layout="k-p12h-', $this->get_forecast())[1])[1])[0];
        $array = preg_split("/\r\n|\n|\r/", trim($xml));
        $output = [];
        foreach($array as $line){
            if (strpos($line, '<icon-link>') !== false) {
                $iconUrl = $this->decode_xml(explode('</icon-link>', explode('<icon-link>', $line)[1])[0]);
                $output[] = str_replace('http://', 'https://', $iconUrl);
            }
        }
        return $output;
    }
    
    public function get_text_forecast_array(){
        $xml = explode('</wordedForecast>', explode('</name>', explode('<wordedForecast time-layout="k-p12h-', $this->get_forecast())[1])[1])[0];
        $array = preg_split("/\r\n|\n|\r/", trim($xml));
        $output = [];
        foreach($array as $line){
            if (strpos($line, '<text>') !== false) {
                $output[] = $this->decode_xml(explode('</text>', explode('<text>', $line)[1])[0]);
            }
        }
        return $output;
    }
    
    public function get_period_times_array($layoutKey){
        $forecast = $this->get_forecast();
        if (strpos($forecast, '<layout-key>'.$layoutKey) === false) return [];
        $xml = explode('</time-layout>', explode('</layout-key>', explode('<layout-key>'.$layoutKey, $forecast)[1])[1])[0];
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
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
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
        $graphicalUrl = "https://forecast.weather.gov/MapClick.php?lat={$this->lat}&lon={$this->lon}&FcstType=graphical";
        $nwsPointUrl = "https://forecast.weather.gov/MapClick.php?lat={$this->lat}&lon={$this->lon}";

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

        $radarJson = json_encode($radar, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $satJson = json_encode($sat, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        
        $header = '<!doctype html>
<html lang="en" data-theme="dark">
    <head>
        <meta charset="utf-8">
        <title>Local Weather Forecast - '.$locationDesc.'</title>
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="color-scheme" content="dark light">
        <script>
            (function() {
                try {
                    if (localStorage.getItem("weather-theme") === "light") {
                        document.documentElement.setAttribute("data-theme", "light");
                    }
                } catch (e) {}
            })();
            const MEDIA_CONFIG = {
                radar: '.$radarJson.',
                satellite: '.$satJson.'
            };
            function toggleTheme() {
                const root = document.documentElement;
                const next = root.getAttribute("data-theme") === "light" ? "dark" : "light";
                root.setAttribute("data-theme", next);
                try { localStorage.setItem("weather-theme", next); } catch (e) {}
                updateThemeButton();
            }
            function updateThemeButton() {
                const btn = document.getElementById("theme-toggle");
                if (!btn) return;
                const isLight = document.documentElement.getAttribute("data-theme") === "light";
                btn.textContent = isLight ? "Dark Mode" : "Light Mode";
                btn.setAttribute("aria-pressed", String(!isLight));
            }
            function toggleDayDetail(index, evt) {
                if (evt && evt.target && evt.target.closest("a")) return;
                const detailRow = document.getElementById("detail-row-" + index);
                const summaryRow = document.getElementById("forecast-row-" + index);
                const btn = document.getElementById("detail-btn-" + index);
                if (!detailRow || !summaryRow || !btn) return;
                const willOpen = detailRow.hidden;
                detailRow.hidden = !willOpen;
                summaryRow.classList.toggle("is-expanded", willOpen);
                btn.setAttribute("aria-expanded", String(willOpen));
                btn.textContent = willOpen ? "Hide details \u25B4" : "Details \u25BE";
            }
            function openImageryModal(type) {
                const dialog = document.getElementById("imagery-dialog");
                if (!dialog) return;
                setImageryView(type);
                if (typeof dialog.showModal === "function") {
                    if (!dialog.open) dialog.showModal();
                } else {
                    dialog.setAttribute("open", "");
                }
            }
            function closeImageryModal() {
                const dialog = document.getElementById("imagery-dialog");
                if (!dialog) return;
                if (typeof dialog.close === "function") {
                    dialog.close();
                } else {
                    dialog.removeAttribute("open");
                }
            }
            function setImageryView(type) {
                const cfg = MEDIA_CONFIG[type];
                if (!cfg) return;
                const title = document.getElementById("imagery-title");
                const img = document.getElementById("imagery-img");
                const status = document.getElementById("imagery-status");
                const extLink = document.getElementById("imagery-external");
                const tabRadar = document.getElementById("tab-radar");
                const tabSat = document.getElementById("tab-satellite");

                if (tabRadar) tabRadar.classList.toggle("is-active", type === "radar");
                if (tabSat) tabSat.classList.toggle("is-active", type === "satellite");

                title.textContent = type === "radar" ? cfg.label : ("Satellite - " + cfg.label);
                extLink.href = cfg.viewerUrl;
                extLink.textContent = type === "radar" ? "Open Interactive NWS Radar \u2197" : "Open NOAA GOES Viewer \u2197";
                status.textContent = "Loading live imagery...";
                status.hidden = false;

                const cacheBust = (cfg.loopUrl.indexOf("?") === -1 ? "?" : "&") + "_t=" + Date.now();
                img.dataset.fallbackTried = "0";
                img.alt = title.textContent;
                img.onload = function() {
                    status.hidden = true;
                };
                img.onerror = function() {
                    if (cfg.fallbackImgUrl && img.dataset.fallbackTried === "0") {
                        img.dataset.fallbackTried = "1";
                        img.src = cfg.fallbackImgUrl + "?_t=" + Date.now();
                    } else {
                        status.textContent = "Unable to load live preview image. Use the link below to open the viewer directly.";
                        status.hidden = false;
                    }
                };
                img.src = cfg.loopUrl + cacheBust;
            }
            function checkLastUpdate() {
                const xhttp = new XMLHttpRequest();
                xhttp.onload = function() {
                    if (this.responseText.trim() !== "'.$date.'") {
                        location.reload();
                    }
                }
                xhttp.open("GET", "lastUpdate", true);
                xhttp.send();
            }
            setInterval(checkLastUpdate, 10000);
            document.addEventListener("DOMContentLoaded", function() {
                updateThemeButton();
                const dialog = document.getElementById("imagery-dialog");
                if (dialog) {
                    dialog.addEventListener("click", function(e) {
                        if (e.target === dialog) closeImageryModal();
                    });
                }
            });
        </script>
        <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.3.1/css/bootstrap.min.css">
        <style>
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
            body {
                background-color: var(--bg-page);
                color: var(--text-primary);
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
    <body><div class="container text-center mt-4 mb-4">
        <div class="page-header">
            <h2 class="mb-0">Local Weather Forecast - '.$locationDesc.'</h2>
            <button id="theme-toggle" type="button" class="theme-toggle" onclick="toggleTheme()" aria-label="Toggle color theme">Light Mode</button>
        </div>
        <div class="media-toolbar" role="toolbar" aria-label="Radar, satellite, and detailed forecast links">
            <button type="button" class="toolbar-btn" onclick="openImageryModal(\'radar\')">&#x1F4E1; '.$this->esc($radar['label']).'</button>
            <button type="button" class="toolbar-btn" onclick="openImageryModal(\'satellite\')">&#x1F6F0;&#xFE0F; Satellite ('.$this->esc($sat['label']).')</button>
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
                    <button id="tab-radar" type="button" class="toolbar-btn" onclick="setImageryView(\'radar\')">Radar</button>
                    <button id="tab-satellite" type="button" class="toolbar-btn" onclick="setImageryView(\'satellite\')">Satellite</button>
                    <button type="button" class="toolbar-btn" onclick="closeImageryModal()" aria-label="Close imagery dialog">&times; Close</button>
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

            $output .= '<tr id="forecast-row-'.$rowIdx.'" class="forecast-row'.$altClass.'" onclick="toggleDayDetail('.$rowIdx.', event)">'
                .'<td class="period-cell" align="center">'
                .'<h3 class="period-title">'.$this->esc($k).'</h3>'
                .$tempText
                .$periodAqiHtml
                .'<button id="detail-btn-'.$rowIdx.'" type="button" class="detail-toggle-btn" aria-expanded="false" aria-controls="detail-row-'.$rowIdx.'" onclick="event.stopPropagation(); toggleDayDetail('.$rowIdx.', event)">Details &#x25BE;</button>'
                .'</td>'
                .'<td><img src="'.$this->esc($item['icon']).'" alt="'.$this->esc($item['summary']).'" /></td>'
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
            mkdir($outputDir, 0755, true);
        }

        file_put_contents("$outputDir/nvr-display.txt", implode("", $output));
        file_put_contents("$outputDir/index.html", $dwml->display_all($date));
        file_put_contents("$outputDir/lastUpdate", $date);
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