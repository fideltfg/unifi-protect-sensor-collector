#!/usr/bin/env php
<?php
/**
 * Test Script for UniFi Protect API Connection
 * 
 * This script tests your UniFi Protect credentials and API connection
 * without saving any data. Use this to verify your setup before enabling
 * the cron job.
 * 
 * Usage: php test_connection.php
 */

// Configuration - Update these values
define('UNIFI_HOST', 'https://192.168.1.1');
define('UNIFI_USERNAME', 'admin');
define('UNIFI_PASSWORD', 'your_password_here');

echo "==============================================\n";
echo "UniFi Protect API Connection Test\n";
echo "==============================================\n\n";

// Check if credentials are configured
if (UNIFI_PASSWORD === 'your_password_here') {
    echo "❌ ERROR: Please configure your credentials first!\n";
    echo "   Edit this file and set UNIFI_HOST, UNIFI_USERNAME, and UNIFI_PASSWORD\n\n";
    exit(1);
}

echo "Configuration:\n";
echo "  Host: " . UNIFI_HOST . "\n";
echo "  Username: " . UNIFI_USERNAME . "\n";
echo "  Password: " . str_repeat('*', strlen(UNIFI_PASSWORD)) . "\n\n";

// Test 1: Check if host is reachable
echo "[1/4] Testing host connectivity...\n";
$ch = curl_init(UNIFI_HOST);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
curl_setopt($ch, CURLOPT_TIMEOUT, 10);
curl_setopt($ch, CURLOPT_NOBODY, true);

$result = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

if (curl_errno($ch)) {
    echo "❌ FAILED: " . curl_error($ch) . "\n\n";
    echo "Troubleshooting:\n";
    echo "  - Check if the host URL is correct\n";
    echo "  - Verify the UniFi Protect console is running\n";
    echo "  - Ensure network connectivity\n\n";
    curl_close($ch);
    exit(1);
}

curl_close($ch);
echo "✓ Host is reachable (HTTP $httpCode)\n\n";

// Test 2: Authenticate
echo "[2/4] Testing authentication...\n";
$loginUrl = UNIFI_HOST . '/api/auth/login';
$loginData = json_encode([
    'username' => UNIFI_USERNAME,
    'password' => UNIFI_PASSWORD,
    'rememberMe' => true
]);

$ch = curl_init($loginUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $loginData);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
curl_setopt($ch, CURLOPT_HEADER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);

$cookieFile = tempnam(sys_get_temp_dir(), 'unifi_test_');
curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

if (curl_errno($ch)) {
    echo "❌ FAILED: " . curl_error($ch) . "\n\n";
    curl_close($ch);
    exit(1);
}

curl_close($ch);

if ($httpCode !== 200) {
    echo "❌ FAILED: Authentication returned HTTP $httpCode\n\n";
    echo "Troubleshooting:\n";
    echo "  - Verify username and password are correct\n";
    echo "  - Ensure you're using a LOCAL admin account (not UniFi cloud)\n";
    echo "  - Check if the account is not locked\n\n";
    
    if (file_exists($cookieFile)) {
        unlink($cookieFile);
    }
    exit(1);
}

echo "✓ Authentication successful\n\n";

// Test 3: Fetch bootstrap data
echo "[3/4] Testing API access...\n";
$bootstrapUrl = UNIFI_HOST . '/proxy/protect/api/bootstrap';

$ch = curl_init($bootstrapUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

if (curl_errno($ch)) {
    echo "❌ FAILED: " . curl_error($ch) . "\n\n";
    curl_close($ch);
    unlink($cookieFile);
    exit(1);
}

curl_close($ch);

if ($httpCode !== 200) {
    echo "❌ FAILED: API request returned HTTP $httpCode\n\n";
    unlink($cookieFile);
    exit(1);
}

$data = json_decode($response, true);

if (json_last_error() !== JSON_ERROR_NONE) {
    echo "❌ FAILED: Invalid JSON response\n\n";
    unlink($cookieFile);
    exit(1);
}

echo "✓ API access successful\n\n";

// Test 4: Check for sensors
echo "[4/4] Checking for environmental sensors...\n";

if (!isset($data['sensors'])) {
    echo "⚠ WARNING: No 'sensors' key found in API response\n";
    echo "  This might be normal if you have no sensors configured\n\n";
} else {
    $sensors = $data['sensors'];
    $sensorCount = count($sensors);
    
    if ($sensorCount === 0) {
        echo "⚠ WARNING: No sensors found\n\n";
        echo "Troubleshooting:\n";
        echo "  - Ensure USL-Environmental device is adopted\n";
        echo "  - Check device is connected in UniFi Protect\n";
        echo "  - Verify device appears in the Protect dashboard\n\n";
    } else {
        echo "✓ Found $sensorCount sensor(s)\n\n";
        
        echo "Sensor Details:\n";
        echo str_repeat("-", 60) . "\n";
        
        foreach ($sensors as $sensor) {
            $name = $sensor['name'] ?? 'Unknown';
            $model = $sensor['model'] ?? 'Unknown';
            $type = $sensor['type'] ?? 'Unknown';
            $connected = isset($sensor['isConnected']) && $sensor['isConnected'] ? 'Yes' : 'No';
            $adopted = isset($sensor['isAdopted']) && $sensor['isAdopted'] ? 'Yes' : 'No';
            
            echo "  Name: $name\n";
            echo "  Model: $model\n";
            echo "  Type: $type\n";
            echo "  Connected: $connected\n";
            echo "  Adopted: $adopted\n";
            
            // Check for environmental data
            if (isset($sensor['stats'])) {
                $stats = $sensor['stats'];
                echo "  Readings:\n";
                
                if (isset($stats['temperature']['value'])) {
                    $tempC = $stats['temperature']['value'];
                    $tempF = ($tempC * 9/5) + 32;
                    echo "    - Temperature: " . number_format($tempC, 1) . "°C / " . number_format($tempF, 1) . "°F\n";
                }
                
                if (isset($stats['humidity']['value'])) {
                    echo "    - Humidity: " . number_format($stats['humidity']['value'], 1) . "%\n";
                }
                
                if (isset($stats['light']['value'])) {
                    echo "    - Light: " . number_format($stats['light']['value'], 0) . " lux\n";
                }
            }
            
            echo str_repeat("-", 60) . "\n";
        }
    }
}

// Cleanup
if (file_exists($cookieFile)) {
    unlink($cookieFile);
}

echo "\n==============================================\n";
echo "✓ All tests completed successfully!\n";
echo "==============================================\n\n";

echo "Next steps:\n";
echo "  1. Review collect_sensor_data.php and update the configuration\n";
echo "  2. Run the collection script manually:\n";
echo "     php collect_sensor_data.php\n";
echo "  3. If successful, set up a cron job for automated collection\n\n";

exit(0);
