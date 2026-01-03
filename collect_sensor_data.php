#!/usr/bin/env php
<?php
/**
 * UniFi Protect Environmental Sensor Data Collection Script
 * 
 * This script connects to the UniFi Protect API and collects environmental
 * sensor data (temperature, humidity, light levels) and alarm status from 
 * USL-Environmental devices.
 * 
 * Features:
 * - Collects temperature, humidity, and light level readings
 * - Monitors alarm status and thresholds for all sensors
 * - Detects triggered alarms (temperature, humidity, light, tamper)
 * - Logs alarm events and status changes
 * 
 * Usage:
 *   php collect_sensor_data.php
 */

/**
 * Load environment variables from .env file
 */
function loadEnv($path) {
    if (!file_exists($path)) {
        throw new Exception(".env file not found at: $path");
    }
    
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        // Skip comments
        if (strpos(trim($line), '#') === 0) {
            continue;
        }
        
        // Parse KEY=VALUE
        if (strpos($line, '=') !== false) {
            list($key, $value) = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            
            // Remove quotes if present
            $value = trim($value, '"\'');
            
            // Set as environment variable
            if (!array_key_exists($key, $_ENV)) {
                $_ENV[$key] = $value;
                putenv("$key=$value");
            }
        }
    }
}

/**
 * Get environment variable with fallback
 */
function env($key, $default = '') {
    $value = getenv($key);
    if ($value === false) {
        $value = $_ENV[$key] ?? $default;
    }
    return $value;
}

// Load environment variables
loadEnv(__DIR__ . '/.env');

// Configuration - loaded from .env file
define('UNIFI_HOST', env('UNIFI_HOST', 'https://192.168.1.1'));
define('UNIFI_USERNAME', env('UNIFI_USERNAME', 'admin'));
define('UNIFI_PASSWORD', env('UNIFI_PASSWORD', 'your_password_here'));
define('DATA_DIR', __DIR__ . '/data');
define('LOG_TO_FILE', true);
define('LOG_FILE', __DIR__ . '/sensor_data.log');
define('VERIFY_SSL', false);

// SSH Upload Configuration - loaded from .env file
define('SSH_UPLOAD_ENABLED', filter_var(env('SSH_UPLOAD_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN));
define('SSH_HOST', env('SSH_HOST', 'remote-server.com'));
define('SSH_PORT', (int)env('SSH_PORT', '22'));
define('SSH_USER', env('SSH_USER', 'username'));
define('SSH_KEY_FILE', env('SSH_KEY_FILE', ''));
define('SSH_PASSWORD', env('SSH_PASSWORD', ''));
define('SSH_REMOTE_DIR', env('SSH_REMOTE_DIR', '/path/to/remote/directory'));
define('SSH_UPLOAD_METHOD', env('SSH_UPLOAD_METHOD', 'scp'));
define('SSH_UPLOAD_FILES', env('SSH_UPLOAD_FILES', 'all'));

// Ensure data directory exists
if (!is_dir(DATA_DIR)) {
    mkdir(DATA_DIR, 0755, true);
}

/**
 * Log a message to console and/or file
 */
function logMessage($message, $level = 'INFO') {
    $timestamp = date('Y-m-d H:i:s');
    $logLine = "[$timestamp] [$level] $message" . PHP_EOL;
    
    echo $logLine;
    
    if (LOG_TO_FILE) {
        file_put_contents(LOG_FILE, $logLine, FILE_APPEND);
    }
}

/**
 * Make HTTP request to UniFi Protect API
 */
function makeRequest($url, $method = 'GET', $data = null, $headers = [], $cookies = []) {
    $ch = curl_init();
    
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    
    if (!VERIFY_SSL) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    }
    
    // Set method
    if ($method !== 'GET') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    }
    
    // Set data for POST/PUT
    if ($data !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        $headers[] = 'Content-Type: application/json';
    }
    
    // Set headers
    if (!empty($headers)) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }
    
    // Set cookies
    if (!empty($cookies)) {
        curl_setopt($ch, CURLOPT_COOKIE, implode('; ', $cookies));
    }
    
    // Get cookie jar for session
    $cookieFile = tempnam(sys_get_temp_dir(), 'unifi_cookies_');
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    
    if (curl_errno($ch)) {
        $error = curl_error($ch);
        curl_close($ch);
        throw new Exception("cURL Error: $error");
    }
    
    curl_close($ch);
    
    // Parse response
    $headerString = substr($response, 0, $headerSize);
    $body = substr($response, $headerSize);
    
    // Extract cookies from response
    $responseCookies = [];
    preg_match_all('/Set-Cookie:\s*([^;\r\n]*)/i', $headerString, $matches);
    if (!empty($matches[1])) {
        $responseCookies = $matches[1];
    }
    
    return [
        'status' => $httpCode,
        'headers' => $headerString,
        'body' => $body,
        'cookies' => $responseCookies,
        'cookieFile' => $cookieFile
    ];
}

/**
 * Authenticate with UniFi Protect
 */
function authenticate($host, $username, $password) {
    logMessage("Authenticating with UniFi Protect at $host...");
    
    $loginUrl = $host . '/api/auth/login';
    $loginData = [
        'username' => $username,
        'password' => $password,
        'rememberMe' => true
    ];
    
    try {
        $response = makeRequest($loginUrl, 'POST', $loginData);
        
        if ($response['status'] !== 200) {
            throw new Exception("Authentication failed with status: {$response['status']}");
        }
        
        logMessage("Successfully authenticated");
        
        return [
            'cookies' => $response['cookies'],
            'cookieFile' => $response['cookieFile']
        ];
        
    } catch (Exception $e) {
        logMessage("Authentication error: " . $e->getMessage(), 'ERROR');
        throw $e;
    }
}

/**
 * Fetch bootstrap data from UniFi Protect
 */
function fetchBootstrapData($host, $cookies, $cookieFile) {
    logMessage("Fetching bootstrap data...");
    
    $bootstrapUrl = $host . '/proxy/protect/api/bootstrap';
    
    try {
        $ch = curl_init();
        
        curl_setopt($ch, CURLOPT_URL, $bootstrapUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
        
        if (!VERIFY_SSL) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        }
        
        $headers = [
            'Content-Type: application/json',
        ];
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        
        if (curl_errno($ch)) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new Exception("cURL Error: $error");
        }
        
        curl_close($ch);
        
        if ($httpCode !== 200) {
            throw new Exception("Failed to fetch bootstrap data. HTTP Status: $httpCode");
        }
        
        $data = json_decode($response, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception("Failed to parse JSON response: " . json_last_error_msg());
        }
        
        logMessage("Successfully fetched bootstrap data");
        
        return $data;
        
    } catch (Exception $e) {
        logMessage("Bootstrap fetch error: " . $e->getMessage(), 'ERROR');
        throw $e;
    }
}

/**
 * Extract and process sensor data
 */
function processSensorData($bootstrapData) {
    logMessage("Processing sensor data...");
    
    $sensors = $bootstrapData['sensors'] ?? [];
    
    if (empty($sensors)) {
        logMessage("No sensors found in bootstrap data", 'WARNING');
        return [];
    }
    
    $processedSensors = [];
    
    foreach ($sensors as $sensor) {
        // Extract relevant data
        $sensorData = [
            'id' => $sensor['id'] ?? 'unknown',
            'name' => $sensor['name'] ?? 'Unknown Sensor',
            'model' => $sensor['model'] ?? 'Unknown Model',
            'modelKey' => $sensor['modelKey'] ?? 'unknown',
            'type' => $sensor['type'] ?? 'Unknown Type',
            'state' => $sensor['state'] ?? 'UNKNOWN',
            'connected' => ($sensor['state'] ?? '') === 'CONNECTED',
            'adopted' => $sensor['isAdopted'] ?? false,
            'timestamp' => date('Y-m-d H:i:s'),
            'last_seen' => isset($sensor['lastSeen']) ? date('Y-m-d H:i:s', $sensor['lastSeen'] / 1000) : null,
            'mac' => $sensor['mac'] ?? null,
            'mount_type' => $sensor['mountType'] ?? null,
        ];
        
        // Battery status
        if (isset($sensor['batteryStatus'])) {
            $sensorData['battery_percentage'] = $sensor['batteryStatus']['percentage'] ?? null;
            $sensorData['battery_low'] = $sensor['batteryStatus']['isLow'] ?? false;
        }
        
        // Extract environmental data
        $stats = $sensor['stats'] ?? [];
        
        // Temperature
        if (isset($stats['temperature'])) {
            $sensorData['temperature_celsius'] = $stats['temperature']['value'] ?? null;
            if ($sensorData['temperature_celsius'] !== null) {
                $sensorData['temperature_fahrenheit'] = ($sensorData['temperature_celsius'] * 9/5) + 32;
            }
            $sensorData['temperature_status'] = $stats['temperature']['status'] ?? 'unknown';
        }
        
        // Humidity
        if (isset($stats['humidity'])) {
            $sensorData['humidity_percent'] = $stats['humidity']['value'] ?? null;
            $sensorData['humidity_status'] = $stats['humidity']['status'] ?? 'unknown';
        }
        
        // Light level
        if (isset($stats['light'])) {
            $sensorData['light_lux'] = $stats['light']['value'] ?? null;
            $sensorData['light_status'] = $stats['light']['status'] ?? 'unknown';
        }
        
        // Temperature settings and alarm
        if (isset($sensor['temperatureSettings'])) {
            $tempSettings = $sensor['temperatureSettings'];
            $sensorData['alarm_temperature_enabled'] = $tempSettings['isEnabled'] ?? false;
            $sensorData['alarm_temperature_low'] = $tempSettings['lowThreshold'] ?? null;
            $sensorData['alarm_temperature_high'] = $tempSettings['highThreshold'] ?? null;
            $sensorData['alarm_temperature_margin'] = $tempSettings['margin'] ?? null;
        }
        
        // Humidity settings and alarm
        if (isset($sensor['humiditySettings'])) {
            $humidSettings = $sensor['humiditySettings'];
            $sensorData['alarm_humidity_enabled'] = $humidSettings['isEnabled'] ?? false;
            $sensorData['alarm_humidity_low'] = $humidSettings['lowThreshold'] ?? null;
            $sensorData['alarm_humidity_high'] = $humidSettings['highThreshold'] ?? null;
            $sensorData['alarm_humidity_margin'] = $humidSettings['margin'] ?? null;
        }
        
        // Light settings and alarm
        if (isset($sensor['lightSettings'])) {
            $lightSettings = $sensor['lightSettings'];
            $sensorData['alarm_light_enabled'] = $lightSettings['isEnabled'] ?? false;
            $sensorData['alarm_light_low'] = $lightSettings['lowThreshold'] ?? null;
            $sensorData['alarm_light_high'] = $lightSettings['highThreshold'] ?? null;
            $sensorData['alarm_light_margin'] = $lightSettings['margin'] ?? null;
        }
        
        // Motion detection
        if (isset($sensor['motionSettings'])) {
            $sensorData['alarm_motion_enabled'] = $sensor['motionSettings']['isEnabled'] ?? false;
            $sensorData['alarm_motion_sensitivity'] = $sensor['motionSettings']['sensitivity'] ?? null;
        }
        $sensorData['motion_detected'] = $sensor['isMotionDetected'] ?? false;
        if (isset($sensor['motionDetectedAt']) && $sensor['motionDetectedAt'] > 0) {
            $sensorData['motion_detected_at'] = date('Y-m-d H:i:s', $sensor['motionDetectedAt'] / 1000);
        }
        
        // Door/Window status
        $sensorData['is_opened'] = $sensor['isOpened'] ?? null;
        if (isset($sensor['openStatusChangedAt']) && $sensor['openStatusChangedAt'] > 0) {
            $sensorData['open_status_changed_at'] = date('Y-m-d H:i:s', $sensor['openStatusChangedAt'] / 1000);
        }
        
        // Leak detection
        if (isset($sensor['leakSettings'])) {
            $sensorData['alarm_leak_internal_enabled'] = $sensor['leakSettings']['isInternalEnabled'] ?? false;
            $sensorData['alarm_leak_external_enabled'] = $sensor['leakSettings']['isExternalEnabled'] ?? false;
        }
        if (isset($sensor['leakDetectedAt']) && $sensor['leakDetectedAt'] > 0) {
            $sensorData['leak_detected_at'] = date('Y-m-d H:i:s', $sensor['leakDetectedAt'] / 1000);
            $sensorData['leak_detected'] = true;
        } else {
            $sensorData['leak_detected'] = false;
        }
        if (isset($sensor['externalLeakDetectedAt']) && $sensor['externalLeakDetectedAt'] > 0) {
            $sensorData['external_leak_detected_at'] = date('Y-m-d H:i:s', $sensor['externalLeakDetectedAt'] / 1000);
            $sensorData['external_leak_detected'] = true;
        } else {
            $sensorData['external_leak_detected'] = false;
        }
        
        // Tamper detection
        if (isset($sensor['tamperingDetectedAt']) && $sensor['tamperingDetectedAt'] > 0) {
            $sensorData['tampering_detected_at'] = date('Y-m-d H:i:s', $sensor['tamperingDetectedAt'] / 1000);
            $sensorData['tampering_detected'] = true;
        } else {
            $sensorData['tampering_detected'] = false;
        }
        
        // Overall alarm settings and status
        if (isset($sensor['alarmSettings'])) {
            $sensorData['alarm_enabled'] = $sensor['alarmSettings']['isEnabled'] ?? false;
        }
        if (isset($sensor['alarmTriggeredAt']) && $sensor['alarmTriggeredAt'] > 0) {
            $sensorData['alarm_triggered_at'] = date('Y-m-d H:i:s', $sensor['alarmTriggeredAt'] / 1000);
            $sensorData['alarm_active'] = true;
        } else {
            $sensorData['alarm_active'] = false;
        }
        
        // Determine if any alarm condition is currently active
        $hasActiveAlarm = (
            ($sensorData['temperature_status'] ?? '') === 'high' ||
            ($sensorData['temperature_status'] ?? '') === 'low' ||
            ($sensorData['humidity_status'] ?? '') === 'high' ||
            ($sensorData['humidity_status'] ?? '') === 'low' ||
            ($sensorData['light_status'] ?? '') === 'high' ||
            ($sensorData['light_status'] ?? '') === 'low' ||
            ($sensorData['motion_detected'] ?? false) ||
            ($sensorData['tampering_detected'] ?? false) ||
            ($sensorData['leak_detected'] ?? false) ||
            ($sensorData['external_leak_detected'] ?? false) ||
            ($sensorData['alarm_active'] ?? false)
        );
        
        $sensorData['has_active_alarm'] = $hasActiveAlarm;
        
        $processedSensors[] = $sensorData;
        
        // Enhanced logging with alarm status
        $alarmStatus = $hasActiveAlarm ? '⚠️  ALARM' : '✓';
        $batteryInfo = '';
        if (isset($sensorData['battery_percentage'])) {
            $batteryIcon = $sensorData['battery_low'] ? '🔋' : '🔋';
            $batteryInfo = " | Battery: {$batteryIcon} {$sensorData['battery_percentage']}%";
        }
        
        logMessage(sprintf(
            "Sensor: %s | Temp: %.1f°C (%s) | Humidity: %.1f%% (%s) | Light: %d lux (%s)%s | Status: %s",
            $sensorData['name'],
            $sensorData['temperature_celsius'] ?? 0,
            $sensorData['temperature_status'] ?? 'unknown',
            $sensorData['humidity_percent'] ?? 0,
            $sensorData['humidity_status'] ?? 'unknown',
            $sensorData['light_lux'] ?? 0,
            $sensorData['light_status'] ?? 'unknown',
            $batteryInfo,
            $alarmStatus
        ));
        
        // Log specific alarm details if any are triggered
        if ($hasActiveAlarm) {
            if (($sensorData['temperature_status'] ?? '') === 'high' || ($sensorData['temperature_status'] ?? '') === 'low') {
                logMessage("  └─ Temperature alarm: {$sensorData['temperature_status']}", 'WARNING');
            }
            if (($sensorData['humidity_status'] ?? '') === 'high' || ($sensorData['humidity_status'] ?? '') === 'low') {
                logMessage("  └─ Humidity alarm: {$sensorData['humidity_status']}", 'WARNING');
            }
            if (($sensorData['light_status'] ?? '') === 'high' || ($sensorData['light_status'] ?? '') === 'low') {
                logMessage("  └─ Light alarm: {$sensorData['light_status']}", 'WARNING');
            }
            if ($sensorData['motion_detected'] ?? false) {
                logMessage("  └─ Motion detected at: {$sensorData['motion_detected_at']}", 'WARNING');
            }
            if ($sensorData['tampering_detected'] ?? false) {
                logMessage("  └─ Tampering detected at: {$sensorData['tampering_detected_at']}", 'WARNING');
            }
            if ($sensorData['leak_detected'] ?? false) {
                logMessage("  └─ Internal leak detected at: {$sensorData['leak_detected_at']}", 'WARNING');
            }
            if ($sensorData['external_leak_detected'] ?? false) {
                logMessage("  └─ External leak detected at: {$sensorData['external_leak_detected_at']}", 'WARNING');
            }
            if ($sensorData['alarm_active'] ?? false) {
                logMessage("  └─ Alarm triggered at: {$sensorData['alarm_triggered_at']}", 'WARNING');
            }
            if ($sensorData['is_opened'] ?? false) {
                logMessage("  └─ Door/Window is OPEN", 'WARNING');
            }
        }
    }
    
    return $processedSensors;
}

/**
 * Save sensor data to file
 */
function saveSensorData($sensors) {
    if (empty($sensors)) {
        logMessage("No sensor data to save", 'WARNING');
        return;
    }
    
    // Save as JSON with timestamp
   // $timestamp = date('Y-m-d_H-i-s');
  //  $filename = DATA_DIR . "/sensor_data_$timestamp.json";
    
    $jsonData = json_encode($sensors, JSON_PRETTY_PRINT);
    
    // if (file_put_contents($filename, $jsonData) === false) {
    //     logMessage("Failed to save data to $filename", 'ERROR');
    //     return;
    // }
    
  //  logMessage("Saved sensor data to: $filename");
    
    // Also save as "latest" for easy access
    $latestFile = DATA_DIR . "/sensor_data_latest.json";
    file_put_contents($latestFile, $jsonData);
    
    // Optionally, save to CSV for easy analysis
    saveSensorDataToCsv($sensors);
    
    // Clean up old files (keep last 1000 records)
    cleanupOldDataFiles();
}

/**
 * Save sensor data to CSV
 */
function saveSensorDataToCsv($sensors) {
    $csvFile = DATA_DIR . "/sensor_data.csv";
    $fileExists = file_exists($csvFile);
    
    $fp = fopen($csvFile, 'a');
    
    if ($fp === false) {
        logMessage("Failed to open CSV file", 'ERROR');
        return;
    }
    
    // Write header if file is new
    if (!$fileExists) {
        fputcsv($fp, [
            'timestamp',
            'sensor_id',
            'sensor_name',
            'model',
            'modelKey',
            'type',
            'state',
            'connected',
            'adopted',
            'last_seen',
            'mac',
            'mount_type',
            'battery_percentage',
            'battery_low',
            'temperature_celsius',
            'temperature_fahrenheit',
            'temperature_status',
            'humidity_percent',
            'humidity_status',
            'light_lux',
            'light_status',
            'alarm_enabled',
            'alarm_active',
            'alarm_triggered_at',
            'has_active_alarm',
            'alarm_temperature_enabled',
            'alarm_temperature_low',
            'alarm_temperature_high',
            'alarm_temperature_margin',
            'alarm_humidity_enabled',
            'alarm_humidity_low',
            'alarm_humidity_high',
            'alarm_humidity_margin',
            'alarm_light_enabled',
            'alarm_light_low',
            'alarm_light_high',
            'alarm_light_margin',
            'alarm_motion_enabled',
            'alarm_motion_sensitivity',
            'motion_detected',
            'motion_detected_at',
            'is_opened',
            'open_status_changed_at',
            'alarm_leak_internal_enabled',
            'alarm_leak_external_enabled',
            'leak_detected',
            'leak_detected_at',
            'external_leak_detected',
            'external_leak_detected_at',
            'tampering_detected',
            'tampering_detected_at'
        ]);
    }
    
    // Write sensor data
    foreach ($sensors as $sensor) {
        fputcsv($fp, [
            $sensor['timestamp'],
            $sensor['id'],
            $sensor['name'],
            $sensor['model'] ?? '',
            $sensor['modelKey'] ?? '',
            $sensor['type'] ?? '',
            $sensor['state'] ?? '',
            $sensor['connected'] ?? false,
            $sensor['adopted'] ?? false,
            $sensor['last_seen'] ?? '',
            $sensor['mac'] ?? '',
            $sensor['mount_type'] ?? '',
            $sensor['battery_percentage'] ?? '',
            $sensor['battery_low'] ?? false,
            $sensor['temperature_celsius'] ?? '',
            $sensor['temperature_fahrenheit'] ?? '',
            $sensor['temperature_status'] ?? '',
            $sensor['humidity_percent'] ?? '',
            $sensor['humidity_status'] ?? '',
            $sensor['light_lux'] ?? '',
            $sensor['light_status'] ?? '',
            $sensor['alarm_enabled'] ?? false,
            $sensor['alarm_active'] ?? false,
            $sensor['alarm_triggered_at'] ?? '',
            $sensor['has_active_alarm'] ?? false,
            $sensor['alarm_temperature_enabled'] ?? false,
            $sensor['alarm_temperature_low'] ?? '',
            $sensor['alarm_temperature_high'] ?? '',
            $sensor['alarm_temperature_margin'] ?? '',
            $sensor['alarm_humidity_enabled'] ?? false,
            $sensor['alarm_humidity_low'] ?? '',
            $sensor['alarm_humidity_high'] ?? '',
            $sensor['alarm_humidity_margin'] ?? '',
            $sensor['alarm_light_enabled'] ?? false,
            $sensor['alarm_light_low'] ?? '',
            $sensor['alarm_light_high'] ?? '',
            $sensor['alarm_light_margin'] ?? '',
            $sensor['alarm_motion_enabled'] ?? false,
            $sensor['alarm_motion_sensitivity'] ?? '',
            $sensor['motion_detected'] ?? false,
            $sensor['motion_detected_at'] ?? '',
            $sensor['is_opened'] ?? '',
            $sensor['open_status_changed_at'] ?? '',
            $sensor['alarm_leak_internal_enabled'] ?? false,
            $sensor['alarm_leak_external_enabled'] ?? false,
            $sensor['leak_detected'] ?? false,
            $sensor['leak_detected_at'] ?? '',
            $sensor['external_leak_detected'] ?? false,
            $sensor['external_leak_detected_at'] ?? '',
            $sensor['tampering_detected'] ?? false,
            $sensor['tampering_detected_at'] ?? ''
        ]);
    }
    
    fclose($fp);
    logMessage("Appended data to CSV file");
}

/**
 * Clean up old data files (keep last 1000)
 */
function cleanupOldDataFiles() {
    $files = glob(DATA_DIR . "/sensor_data_*.json");
    
    if (count($files) <= 1000) {
        return;
    }
    
    // Sort by modification time
    usort($files, function($a, $b) {
        return filemtime($a) - filemtime($b);
    });
    
    // Remove oldest files
    $filesToDelete = array_slice($files, 0, count($files) - 1000);
    
    foreach ($filesToDelete as $file) {
        if (basename($file) !== 'sensor_data_latest.json') {
            unlink($file);
        }
    }
    
    if (!empty($filesToDelete)) {
        logMessage("Cleaned up " . count($filesToDelete) . " old data files");
    }
}

/**
 * Upload data files to remote server via SSH
 */
function uploadToRemoteServer() {
    if (!SSH_UPLOAD_ENABLED) {
        return;
    }
    
    logMessage("Starting SSH upload to remote server...");
    
    // Validate SSH configuration
    if (SSH_HOST === 'example.com') {
        logMessage("SSH upload is enabled but not configured. Update SSH_HOST and other settings.", 'WARNING');
        return;
    }
    
    // Determine which files to upload
    $filesToUpload = [];
    
    switch (SSH_UPLOAD_FILES) {
        case 'latest':
            $latestFile = DATA_DIR . '/sensor_data_latest.json';
            if (file_exists($latestFile)) {
                $filesToUpload[] = $latestFile;
            }
            break;
            
        case 'csv':
            $csvFile = DATA_DIR . '/sensor_data.csv';
            if (file_exists($csvFile)) {
                $filesToUpload[] = $csvFile;
            }
            break;
            
        case 'all':
            $latestFile = DATA_DIR . '/sensor_data_latest.json';
            $csvFile = DATA_DIR . '/sensor_data.csv';
            if (file_exists($latestFile)) {
                $filesToUpload[] = $latestFile;
            }
            if (file_exists($csvFile)) {
                $filesToUpload[] = $csvFile;
            }
            break;
            
        default:
            logMessage("Invalid SSH_UPLOAD_FILES setting: " . SSH_UPLOAD_FILES, 'ERROR');
            return;
    }
    
    if (empty($filesToUpload)) {
        logMessage("No files to upload", 'WARNING');
        return;
    }
    
    // Upload files based on method
    $success = true;
    
    foreach ($filesToUpload as $file) {
        try {
            if (SSH_UPLOAD_METHOD === 'rsync') {
                $result = uploadViaRsync($file);
            } else {
                $result = uploadViaScp($file);
            }
            
            if ($result) {
                logMessage("Successfully uploaded: " . basename($file));
            } else {
                logMessage("Failed to upload: " . basename($file), 'ERROR');
                $success = false;
            }
        } catch (Exception $e) {
            logMessage("Upload error for " . basename($file) . ": " . $e->getMessage(), 'ERROR');
            $success = false;
        }
    }
    
    if ($success) {
        logMessage("All files uploaded successfully");
    } else {
        logMessage("Some files failed to upload", 'WARNING');
    }
}

/**
 * Upload file via SCP
 */
function uploadViaScp($localFile) {
    $remoteFile = SSH_REMOTE_DIR . '/' . basename($localFile);
    
    // Build SCP command
    $scpCmd = 'scp';
    
    // Add port if not default
    if (SSH_PORT != 22) {
        $scpCmd .= ' -P ' . escapeshellarg(SSH_PORT);
    }
    
    // Add SSH key if specified
    if (!empty(SSH_KEY_FILE) && file_exists(SSH_KEY_FILE)) {
        $scpCmd .= ' -i ' . escapeshellarg(SSH_KEY_FILE);
    }
    
    // Add options
    $scpCmd .= ' -o StrictHostKeyChecking=no';
    $scpCmd .= ' -o UserKnownHostsFile=/dev/null';
    $scpCmd .= ' -q'; // Quiet mode
    
    // Add source and destination
    $scpCmd .= ' ' . escapeshellarg($localFile);
    $scpCmd .= ' ' . escapeshellarg(SSH_USER . '@' . SSH_HOST . ':' . $remoteFile);
    
    // Execute command
    exec($scpCmd . ' 2>&1', $output, $returnCode);
    
    if ($returnCode !== 0) {
        logMessage("SCP command failed: " . implode("\n", $output), 'ERROR');
        return false;
    }
    
    return true;
}

/**
 * Upload file via rsync
 */
function uploadViaRsync($localFile) {
    $remoteFile = SSH_REMOTE_DIR . '/' . basename($localFile);
    
    // Build rsync command
    $rsyncCmd = 'rsync -az';
    
    // Add SSH options
    $sshOpts = '-o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null';
    
    // Add port if not default
    if (SSH_PORT != 22) {
        $sshOpts .= ' -p ' . SSH_PORT;
    }
    
    // Add SSH key if specified
    if (!empty(SSH_KEY_FILE) && file_exists(SSH_KEY_FILE)) {
        $sshOpts .= ' -i ' . escapeshellarg(SSH_KEY_FILE);
    }
    
    $rsyncCmd .= ' -e ' . escapeshellarg('ssh ' . $sshOpts);
    
    // Add source and destination
    $rsyncCmd .= ' ' . escapeshellarg($localFile);
    $rsyncCmd .= ' ' . escapeshellarg(SSH_USER . '@' . SSH_HOST . ':' . $remoteFile);
    
    // Execute command
    exec($rsyncCmd . ' 2>&1', $output, $returnCode);
    
    if ($returnCode !== 0) {
        logMessage("rsync command failed: " . implode("\n", $output), 'ERROR');
        return false;
    }
    
    return true;
}

/**
 * Main execution
 */
function main() {
    try {
        logMessage("=== UniFi Protect Sensor Data Collection Started ===");
        
        // Validate configuration
        if (UNIFI_PASSWORD === 'your_password_here') {
            throw new Exception("Please configure your UniFi Protect credentials in the script");
        }
        
        // Authenticate
        $auth = authenticate(UNIFI_HOST, UNIFI_USERNAME, UNIFI_PASSWORD);
        
        // Fetch bootstrap data
        $bootstrapData = fetchBootstrapData(UNIFI_HOST, $auth['cookies'], $auth['cookieFile']);
        
        // Process sensor data
        $sensors = processSensorData($bootstrapData);
        
        // Save sensor data
        saveSensorData($sensors);
        
        // Upload to remote server via SSH (if enabled)
        uploadToRemoteServer();
        
        // Cleanup temp cookie file
        if (isset($auth['cookieFile']) && file_exists($auth['cookieFile'])) {
            unlink($auth['cookieFile']);
        }
        
        logMessage("=== Collection completed successfully ===");
        logMessage("Total sensors: " . count($sensors));
        
        exit(0);
        
    } catch (Exception $e) {
        logMessage("FATAL ERROR: " . $e->getMessage(), 'ERROR');
        exit(1);
    }
}

// Run the script
main();
