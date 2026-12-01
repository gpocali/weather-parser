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
$outputDir = rtrim($config['OUTPUT_DIR'] ?? '/var/www/weather', '/');
$url = "https://forecast.weather.gov/MapClick.php?lat={$lat}&lon={$lon}&unit=0&lg=english&FcstType=dwml";

class dwml_parser {
    private $url;
    private $rawXML;

    private function object2array($object) { return @json_decode(@json_encode($object),1); }
    
    public function __construct($url){
        $this->url = $url;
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
                $output[] = explode('"', explode('period-name="', $line)[1])[0];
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
                $output[] = explode('"/>', explode('<weather-conditions weather-summary="', $line)[1])[0];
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
                $iconUrl = explode('</icon-link>', explode('<icon-link>', $line)[1])[0];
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
                $output[] = explode('</text>', explode('<text>', $line)[1])[0];
            }
        }
        return $output;
    }
    
    public function array_forecast(){
        $arrayName = $this->get_day_name_array("k-p12h-");
        $arraySummary = $this->get_weather_array();
        $arrayIcon = $this->get_forecast_icons_array();
        $arrayText = $this->get_text_forecast_array();
        $output = [];
        foreach($arrayName as $key=>$value){
            if(isset($arraySummary[$key]) && isset($arrayIcon[$key]) && isset($arrayText[$key])) {
                $output[] = [$arrayName[$key] => ['summary'=>$arraySummary[$key], 'icon'=>$arrayIcon[$key], 'text'=>$arrayText[$key]]];
            }
        }
        return $output;
    }
    
    public function display_all($date){
        $copyright = (date("Y") != 2021) ? '2021-'.date("Y") : '2021';
        $locationDesc = $this->array_location()['description'] ?? 'Local';
        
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
            document.addEventListener("DOMContentLoaded", updateThemeButton);
        </script>
        <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.3.1/css/bootstrap.min.css">
        <style>
            :root,
            [data-theme="dark"] {
                color-scheme: dark;
                --bg-page: #0f1419;
                --bg-surface: #181e26;
                --bg-surface-alt: #1d2530;
                --text-primary: #e6edf3;
                --text-muted: #9aa6b2;
                --border-color: #2b3544;
                --link-color: #6cb6ff;
                --link-hover: #96cbff;
                --btn-bg: #1e2631;
                --btn-hover: #283342;
                --icon-filter: brightness(0.92);
            }
            [data-theme="light"] {
                color-scheme: light;
                --bg-page: #ffffff;
                --bg-surface: #ffffff;
                --bg-surface-alt: #f8f9fa;
                --text-primary: #212529;
                --text-muted: #5c6670;
                --border-color: #dee2e6;
                --link-color: #0056b3;
                --link-hover: #003d80;
                --btn-bg: #f1f3f5;
                --btn-hover: #e2e6ea;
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
            .theme-toggle {
                position: absolute;
                right: 0;
                background-color: var(--btn-bg);
                color: var(--text-primary);
                border: 1px solid var(--border-color);
                border-radius: 0.375rem;
                padding: 0.35rem 0.75rem;
                font-size: 0.875rem;
                cursor: pointer;
            }
            .theme-toggle:hover {
                background-color: var(--btn-hover);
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
            .table tbody tr:nth-child(even) {
                background-color: var(--bg-surface-alt);
            }
            .table td {
                vertical-align: middle;
            }
            .table img {
                border-radius: 6px;
                filter: var(--icon-filter);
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
        </style>
    </head>
    <body><div class="container text-center mt-4 mb-4">
        <div class="page-header">
            <h2 class="mb-0">Local Weather Forecast - '.$locationDesc.'</h2>
            <button id="theme-toggle" type="button" class="theme-toggle" onclick="toggleTheme()" aria-label="Toggle color theme">Light Mode</button>
        </div>
        <table class="table table-bordered mt-3">';
                
        $footer = '</table>
        <p class="mt-3 footer-meta">Generated from <a href="'.$this->url.'" target="_blank">'.explode("/", $this->url)[2].'</a>: '.date("M j, Y H:i:s T").'</p>
        <p class="footer-meta">&copy;'.$copyright.' Gregory Pocali</p>
    </div></body></html>';

        $output = $header;
        foreach($this->array_forecast() as $line){
            $k = key($line);
            $output .= '<tr><td align="center"><h3>'.$k.'</h3></td><td><img src="'.$line[$k]['icon'].'" /></td><td>'.$line[$k]['text'].'</td></tr>';
        }
        $output .= $footer;
        return $output;
    }
}

// Runtime Service Loop Execution
while (true) {
    $dwml = new dwml_parser($url);
    if ($dwml->get_url()) {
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