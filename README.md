# UniFi Protect Sensor Data Collector

PHP-based cron job for collecting environmental sensor data from UniFi Protect Sensor devices via your local (proxy) api.

## Features

- Collects temperature, humidity, and light level data from UniFi Protect sensors
- **Monitors alarm status** with real-time threshold detection (high/low/normal)
- **Battery status monitoring** with low battery alerts
- **Motion detection** tracking with timestamps
- **Door/Window open status** monitoring
- **Leak detection** (internal and external)
- **Tamper detection** with timestamp logging
- **Comprehensive alarm logging** with detailed event information
- **Automated data collection** via cron job
- **Optional SSH upload** to remote servers
- **Logs data** locally in JSON and CSV format
- Connection testing utilities

## Requirements

- PHP 7.4 or higher
- PHP cURL extension
- UniFi Protect console with environmental sensors
- (Optional) SSH access for remote data storage

## Installation

1. Clone or download this repository

2. Copy the example environment file:
   ```bash
   cp .env.example .env
   ```

3. Edit `.env` with your UniFi Protect credentials:
   ```
   UNIFI_HOST=https://your-protect-console-ip
   UNIFI_USERNAME=your_username
   UNIFI_PASSWORD=your_password
   ```

4. Run the setup script:
   This will ensure all olders and permissions are set.

   ```bash
   ./setup.sh
   ```

5. The setup script will guide you through:
   - Verifying PHP installation
   - Testing your UniFi Protect connection
   - Configuring the cron job for automated collection

## Usage

### Manual Collection
```bash
./collect_sensor_data.php
```

### Test Connection
```bash
./test_connection.php
```

### View Collected Data
```bash
./view_data.php
```

## Data Storage

Collected sensor data is stored in the `data/` directory as JSON and CSV files.

### Data Fields

Each sensor reading includes:

**Basic Information:**
- Sensor ID, name, model, MAC address
- Connection state (CONNECTED, DISCONNECTED, etc.)
- Mount type and model key
- Last seen timestamp

**Environmental Data:**
- Temperature (°C/°F) with status (high/low/normal)
- Humidity (%) with status (high/low/normal)
- Light level (lux) with status (high/low/normal)

**Battery Status:**
- Battery percentage
- Low battery indicator

**Alarm Status:**
- Overall alarm enabled/disabled
- Alarm triggered timestamp
- Temperature/humidity/light thresholds (low/high)
- Threshold margins for each sensor type

**Event Detection:**
- Motion detection with timestamp
- Door/window open status with timestamp
- Tamper detection with timestamp
- Internal leak detection with timestamp
- External leak detection with timestamp

### Example Output

```json
[
    {
        "id": "69567f4502dcf303e439d304",
        "name": "Basement Sensor",
        "model": "Unknown Model",
        "modelKey": "sensor",
        "type": "USL-Environmental-US",
        "state": "CONNECTED",
        "connected": true,
        "adopted": true,
        "timestamp": "2026-01-03 16:05:02",
        "last_seen": "2026-01-03 16:04:09",
        "mac": "8CEDE1B2F900",
        "mount_type": "none",
        "battery_percentage": 100,
        "battery_low": false,
        "temperature_celsius": -0.4,
        "temperature_fahrenheit": 31.28,
        "temperature_status": "safe",
        "humidity_percent": 71,
        "humidity_status": "neutral",
        "light_lux": 881,
        "light_status": "neutral",
        "alarm_temperature_enabled": true,
        "alarm_temperature_low": -20,
        "alarm_temperature_high": 40,
        "alarm_temperature_margin": 0.1,
        "alarm_humidity_enabled": true,
        "alarm_humidity_low": null,
        "alarm_humidity_high": null,
        "alarm_humidity_margin": 1,
        "alarm_light_enabled": true,
        "alarm_light_low": null,
        "alarm_light_high": null,
        "alarm_light_margin": 10,
        "alarm_motion_enabled": false,
        "alarm_motion_sensitivity": 100,
        "motion_detected": false,
        "is_opened": null,
        "alarm_leak_internal_enabled": true,
        "alarm_leak_external_enabled": true,
        "leak_detected": false,
        "external_leak_detected": false,
        "tampering_detected": false,
        "alarm_enabled": false,
        "alarm_active": false,
        "has_active_alarm": false
    }
]
```

## SSH Upload (Optional)

To enable automatic upload to a remote server, configure these options in `.env`:

```
SSH_UPLOAD_ENABLED=true
SSH_HOST=your-remote-server.com
SSH_USER=username
SSH_KEY_FILE=/path/to/ssh/key
SSH_REMOTE_DIR=/remote/path
```

## Cron Job

The setup script can configure a cron job to collect data automatically. By default, it runs every 5 minutes.

To manually edit the cron job:
```bash
crontab -e
```

Add:
```cron
*/5 * * * * /usr/bin/php /home/USERNAME/unifi-protect/collect_sensor_data.php >> /var/log/unifi-sensors.log 2>&1
```

## Files

- `collect_sensor_data.php` - Main data collection script
- `test_connection.php` - Connection testing utility
- `view_data.php` - View collected sensor data
- `setup.sh` - Interactive setup script
- `.env` - Configuration file (create from `.env.example`)

## License

MIT
