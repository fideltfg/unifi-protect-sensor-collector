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
 *   
 * @author  GitHub Copilot
 * @date    2026-01-03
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
            'type' => $sensor['type'] ?? 'Unknown Type',
            'connected' => $sensor['isConnected'] ?? false,
            'adopted' => $sensor['isAdopted'] ?? false,
            'timestamp' => date('Y-m-d H:i:s'),
            'last_seen' => isset($sensor['lastSeen']) ? date('Y-m-d H:i:s', $sensor['lastSeen'] / 1000) : null,
        ];
        
        // Extract environmental data
        $stats = $sensor['stats'] ?? [];
        
        // Temperature (typically in Celsius)
        if (isset($stats['temperature']['value'])) {
            $sensorData['temperature_celsius'] = $stats['temperature']['value'];
            $sensorData['temperature_fahrenheit'] = ($stats['temperature']['value'] * 9/5) + 32;
        }
        
        // Humidity (percentage)
        if (isset($stats['humidity']['value'])) {
            $sensorData['humidity_percent'] = $stats['humidity']['value'];
        }
        
        // Light level (lux)
        if (isset($stats['light']['value'])) {
            $sensorData['light_lux'] = $stats['light']['value'];
        }
        
        // Extract alarm status and settings
        $alarmSettings = $sensor['alarmSettings'] ?? [];
        $sensorData['alarm_enabled'] = $alarmSettings['isEnabled'] ?? false;
        
        // Temperature alarm thresholds and status
        if (isset($alarmSettings['temperature'])) {
            $tempAlarm = $alarmSettings['temperature'];
            $sensorData['alarm_temperature_enabled'] = $tempAlarm['isEnabled'] ?? false;
            $sensorData['alarm_temperature_min'] = $tempAlarm['minThreshold'] ?? null;
            $sensorData['alarm_temperature_max'] = $tempAlarm['maxThreshold'] ?? null;
            
            // Check if current temperature is outside threshold
            if (isset($sensorData['temperature_celsius']) && $sensorData['alarm_temperature_enabled']) {
                $temp = $sensorData['temperature_celsius'];
                $minThreshold = $sensorData['alarm_temperature_min'];
                $maxThreshold = $sensorData['alarm_temperature_max'];
                
                $sensorData['alarm_temperature_triggered'] = false;
                if ($minThreshold !== null && $temp < $minThreshold) {
                    $sensorData['alarm_temperature_triggered'] = true;
                    $sensorData['alarm_temperature_status'] = 'below_minimum';
                } elseif ($maxThreshold !== null && $temp > $maxThreshold) {
                    $sensorData['alarm_temperature_triggered'] = true;
                    $sensorData['alarm_temperature_status'] = 'above_maximum';
                } else {
                    $sensorData['alarm_temperature_status'] = 'normal';
                }
            }
        }
        
        // Humidity alarm thresholds and status
        if (isset($alarmSettings['humidity'])) {
            $humidityAlarm = $alarmSettings['humidity'];
            $sensorData['alarm_humidity_enabled'] = $humidityAlarm['isEnabled'] ?? false;
            $sensorData['alarm_humidity_min'] = $humidityAlarm['minThreshold'] ?? null;
            $sensorData['alarm_humidity_max'] = $humidityAlarm['maxThreshold'] ?? null;
            
            // Check if current humidity is outside threshold
            if (isset($sensorData['humidity_percent']) && $sensorData['alarm_humidity_enabled']) {
                $humidity = $sensorData['humidity_percent'];
                $minThreshold = $sensorData['alarm_humidity_min'];
                $maxThreshold = $sensorData['alarm_humidity_max'];
                
                $sensorData['alarm_humidity_triggered'] = false;
                if ($minThreshold !== null && $humidity < $minThreshold) {
                    $sensorData['alarm_humidity_triggered'] = true;
                    $sensorData['alarm_humidity_status'] = 'below_minimum';
                } elseif ($maxThreshold !== null && $humidity > $maxThreshold) {
                    $sensorData['alarm_humidity_triggered'] = true;
                    $sensorData['alarm_humidity_status'] = 'above_maximum';
                } else {
                    $sensorData['alarm_humidity_status'] = 'normal';
                }
            }
        }
        
        // Light alarm thresholds and status
        if (isset($alarmSettings['light'])) {
            $lightAlarm = $alarmSettings['light'];
            $sensorData['alarm_light_enabled'] = $lightAlarm['isEnabled'] ?? false;
            $sensorData['alarm_light_min'] = $lightAlarm['minThreshold'] ?? null;
            $sensorData['alarm_light_max'] = $lightAlarm['maxThreshold'] ?? null;
            
            // Check if current light is outside threshold
            if (isset($sensorData['light_lux']) && $sensorData['alarm_light_enabled']) {
                $light = $sensorData['light_lux'];
                $minThreshold = $sensorData['alarm_light_min'];
                $maxThreshold = $sensorData['alarm_light_max'];
                
                $sensorData['alarm_light_triggered'] = false;
                if ($minThreshold !== null && $light < $minThreshold) {
                    $sensorData['alarm_light_triggered'] = true;
                    $sensorData['alarm_light_status'] = 'below_minimum';
                } elseif ($maxThreshold !== null && $light > $maxThreshold) {
                    $sensorData['alarm_light_triggered'] = true;
                    $sensorData['alarm_light_status'] = 'above_maximum';
                } else {
                    $sensorData['alarm_light_status'] = 'normal';
                }
            }
        }
        
        // Motion detection alarm
        if (isset($alarmSettings['motion'])) {
            $motionAlarm = $alarmSettings['motion'];
            $sensorData['alarm_motion_enabled'] = $motionAlarm['isEnabled'] ?? false;
        }
        
        // Tamper detection alarm
        if (isset($sensor['isTampered'])) {
            $sensorData['alarm_tampered'] = $sensor['isTampered'];
        }
        
        // Overall alarm status - true if any alarm is triggered
        $sensorData['alarm_active'] = (
            ($sensorData['alarm_temperature_triggered'] ?? false) ||
            ($sensorData['alarm_humidity_triggered'] ?? false) ||
            ($sensorData['alarm_light_triggered'] ?? false) ||
            ($sensorData['alarm_tampered'] ?? false)
        );
        
        $processedSensors[] = $sensorData;
        
        // Enhanced logging with alarm status
        $alarmStatus = $sensorData['alarm_active'] ? '⚠️ ALARM' : '✓';
        logMessage(sprintf(
            "Sensor: %s | Temp: %.1f°C | Humidity: %.1f%% | Light: %d lux | Connected: %s | Status: %s",
            $sensorData['name'],
            $sensorData['temperature_celsius'] ?? 0,
            $sensorData['humidity_percent'] ?? 0,
            $sensorData['light_lux'] ?? 0,
            $sensorData['connected'] ? 'Yes' : 'No',
            $alarmStatus
        ));
        
        // Log specific alarm details if any are triggered
        if ($sensorData['alarm_active']) {
            if ($sensorData['alarm_temperature_triggered'] ?? false) {
                logMessage("  └─ Temperature alarm: {$sensorData['alarm_temperature_status']}", 'WARNING');
            }
            if ($sensorData['alarm_humidity_triggered'] ?? false) {
                logMessage("  └─ Humidity alarm: {$sensorData['alarm_humidity_status']}", 'WARNING');
            }
            if ($sensorData['alarm_light_triggered'] ?? false) {
                logMessage("  └─ Light alarm: {$sensorData['alarm_light_status']}", 'WARNING');
            }
            if ($sensorData['alarm_tampered'] ?? false) {
                logMessage("  └─ Tamper alarm: Device has been tampered with!", 'WARNING');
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
            'temperature_celsius',
            'temperature_fahrenheit',
            'humidity_percent',
            'light_lux',
            'alarm_active',
            'alarm_enabled',
            'alarm_temperature_enabled',
            'alarm_temperature_status',
            'alarm_humidity_enabled',
            'alarm_humidity_status',
            'alarm_light_enabled',
            'alarm_light_status',
            'alarm_tampered'
        ]);
    }
    
    // Write sensor data
    foreach ($sensors as $sensor) {
        fputcsv($fp, [
            $sensor['timestamp'],
            $sensor['id'],
            $sensor['name'],
            $sensor['temperature_celsius'] ?? '',
            $sensor['temperature_fahrenheit'] ?? '',
            $sensor['humidity_percent'] ?? '',
            $sensor['light_lux'] ?? '',
            $sensor['alarm_active'] ?? false,
            $sensor['alarm_enabled'] ?? false,
            $sensor['alarm_temperature_enabled'] ?? false,
            $sensor['alarm_temperature_status'] ?? '',
            $sensor['alarm_humidity_enabled'] ?? false,
            $sensor['alarm_humidity_status'] ?? '',
            $sensor['alarm_light_enabled'] ?? false,
            $sensor['alarm_light_status'] ?? '',
            $sensor['alarm_tampered'] ?? false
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
