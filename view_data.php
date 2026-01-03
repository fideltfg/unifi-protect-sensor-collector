#!/usr/bin/env php
<?php
/**
 * View Collected Sensor Data
 * 
 * This script displays collected sensor data in various formats.
 * 
 * Usage:
 *   php view_data.php                    # Show latest reading
 *   php view_data.php --history          # Show last 10 readings
 *   php view_data.php --stats            # Show statistics
 *   php view_data.php --export csv       # Export to CSV format
 */

$scriptDir = __DIR__;
$dataDir = $scriptDir . '/data';
$latestFile = $dataDir . '/sensor_data_latest.json';

// Parse command line arguments
$options = getopt('', ['history', 'stats', 'export:', 'help']);

if (isset($options['help'])) {
    showHelp();
    exit(0);
}

// Check if data directory exists
if (!is_dir($dataDir)) {
    echo "❌ Error: Data directory not found: $dataDir\n";
    echo "Run the collection script first: php collect_sensor_data.php\n";
    exit(1);
}

// Check if latest data exists
if (!file_exists($latestFile)) {
    echo "⚠ No data collected yet\n";
    echo "Run the collection script first: php collect_sensor_data.php\n";
    exit(1);
}

// Handle different commands
if (isset($options['history'])) {
    showHistory();
} elseif (isset($options['stats'])) {
    showStatistics();
} elseif (isset($options['export'])) {
    exportData($options['export']);
} else {
    showLatest();
}

/**
 * Show help message
 */
function showHelp() {
    echo "UniFi Protect Sensor Data Viewer\n\n";
    echo "Usage:\n";
    echo "  php view_data.php                    # Show latest reading\n";
    echo "  php view_data.php --history          # Show last 10 readings\n";
    echo "  php view_data.php --stats            # Show statistics\n";
    echo "  php view_data.php --export csv       # Export to CSV\n";
    echo "  php view_data.php --help             # Show this help\n";
    echo "\n";
}

/**
 * Show latest sensor reading
 */
function showLatest() {
    global $latestFile;
    
    $data = json_decode(file_get_contents($latestFile), true);
    
    if (json_last_error() !== JSON_ERROR_NONE) {
        echo "❌ Error reading data file\n";
        exit(1);
    }
    
    echo "==============================================\n";
    echo "Latest Sensor Readings\n";
    echo "==============================================\n\n";
    
    if (empty($data)) {
        echo "No sensor data available\n";
        return;
    }
    
    foreach ($data as $sensor) {
        echo "📡 " . ($sensor['name'] ?? 'Unknown Sensor') . "\n";
        echo str_repeat("-", 42) . "\n";
        echo "  Model:       " . ($sensor['model'] ?? 'Unknown') . "\n";
        echo "  Status:      " . (($sensor['connected'] ?? false) ? '🟢 Connected' : '🔴 Disconnected') . "\n";
        echo "  Timestamp:   " . ($sensor['timestamp'] ?? 'Unknown') . "\n";
        
        if (isset($sensor['temperature_celsius'])) {
            echo "\n  🌡️  Temperature\n";
            echo "      " . number_format($sensor['temperature_celsius'], 1) . "°C";
            echo " / " . number_format($sensor['temperature_fahrenheit'], 1) . "°F\n";
        }
        
        if (isset($sensor['humidity_percent'])) {
            echo "\n  💧 Humidity\n";
            echo "      " . number_format($sensor['humidity_percent'], 1) . "%\n";
        }
        
        if (isset($sensor['light_lux'])) {
            echo "\n  💡 Light Level\n";
            echo "      " . number_format($sensor['light_lux'], 0) . " lux\n";
        }
        
        echo "\n";
    }
}

/**
 * Show reading history
 */
function showHistory() {
    global $dataDir;
    
    // Get last 10 data files
    $files = glob($dataDir . '/sensor_data_*.json');
    
    if (empty($files)) {
        echo "No historical data available\n";
        return;
    }
    
    // Sort by modification time (newest first)
    usort($files, function($a, $b) {
        return filemtime($b) - filemtime($a);
    });
    
    // Take last 10
    $files = array_slice($files, 0, 10);
    
    echo "==============================================\n";
    echo "Reading History (Last 10)\n";
    echo "==============================================\n\n";
    
    foreach ($files as $file) {
        // Skip 'latest' file
        if (basename($file) === 'sensor_data_latest.json') {
            continue;
        }
        
        $data = json_decode(file_get_contents($file), true);
        
        if (empty($data)) {
            continue;
        }
        
        $sensor = $data[0]; // Show first sensor
        $timestamp = $sensor['timestamp'] ?? basename($file);
        
        echo "[$timestamp]\n";
        
        if (isset($sensor['name'])) {
            echo "  {$sensor['name']}: ";
        }
        
        $parts = [];
        if (isset($sensor['temperature_celsius'])) {
            $parts[] = number_format($sensor['temperature_celsius'], 1) . "°C";
        }
        if (isset($sensor['humidity_percent'])) {
            $parts[] = number_format($sensor['humidity_percent'], 1) . "% RH";
        }
        if (isset($sensor['light_lux'])) {
            $parts[] = number_format($sensor['light_lux'], 0) . " lux";
        }
        
        echo implode(", ", $parts) . "\n\n";
    }
}

/**
 * Show statistics
 */
function showStatistics() {
    global $dataDir;
    
    $csvFile = $dataDir . '/sensor_data.csv';
    
    if (!file_exists($csvFile)) {
        echo "⚠ No CSV data available for statistics\n";
        echo "Collect more data first\n";
        return;
    }
    
    // Read CSV data
    $handle = fopen($csvFile, 'r');
    $header = fgetcsv($handle);
    
    $stats = [];
    $count = 0;
    
    while (($row = fgetcsv($handle)) !== false) {
        $count++;
        
        $sensorName = $row[2] ?? 'Unknown';
        
        if (!isset($stats[$sensorName])) {
            $stats[$sensorName] = [
                'temps' => [],
                'humidity' => [],
                'light' => [],
            ];
        }
        
        // New CSV format: timestamp,sensor_id,sensor_name,temperature_celsius,temperature_fahrenheit,humidity_percent,light_lux
        if (!empty($row[3])) {
            $stats[$sensorName]['temps'][] = floatval($row[3]);
        }
        if (!empty($row[5])) {
            $stats[$sensorName]['humidity'][] = floatval($row[5]);
        }
        if (!empty($row[6])) {
            $stats[$sensorName]['light'][] = floatval($row[6]);
        }
    }
    
    fclose($handle);
    
    echo "==============================================\n";
    echo "Sensor Statistics\n";
    echo "==============================================\n\n";
    echo "Total readings: $count\n\n";
    
    foreach ($stats as $sensorName => $data) {
        echo "📡 $sensorName\n";
        echo str_repeat("-", 42) . "\n";
        
        if (!empty($data['temps'])) {
            $min = min($data['temps']);
            $max = max($data['temps']);
            $avg = array_sum($data['temps']) / count($data['temps']);
            
            echo "  🌡️  Temperature:\n";
            echo "      Min: " . number_format($min, 1) . "°C\n";
            echo "      Max: " . number_format($max, 1) . "°C\n";
            echo "      Avg: " . number_format($avg, 1) . "°C\n";
        }
        
        if (!empty($data['humidity'])) {
            $min = min($data['humidity']);
            $max = max($data['humidity']);
            $avg = array_sum($data['humidity']) / count($data['humidity']);
            
            echo "\n  💧 Humidity:\n";
            echo "      Min: " . number_format($min, 1) . "%\n";
            echo "      Max: " . number_format($max, 1) . "%\n";
            echo "      Avg: " . number_format($avg, 1) . "%\n";
        }
        
        if (!empty($data['light'])) {
            $min = min($data['light']);
            $max = max($data['light']);
            $avg = array_sum($data['light']) / count($data['light']);
            
            echo "\n  💡 Light Level:\n";
            echo "      Min: " . number_format($min, 0) . " lux\n";
            echo "      Max: " . number_format($max, 0) . " lux\n";
            echo "      Avg: " . number_format($avg, 0) . " lux\n";
        }
        
        echo "\n";
    }
}

/**
 * Export data
 */
function exportData($format) {
    global $dataDir;
    
    if ($format === 'csv') {
        $csvFile = $dataDir . '/sensor_data.csv';
        
        if (!file_exists($csvFile)) {
            echo "❌ No CSV data available\n";
            exit(1);
        }
        
        echo file_get_contents($csvFile);
    } else {
        echo "❌ Unsupported export format: $format\n";
        echo "Supported formats: csv\n";
        exit(1);
    }
}
