# UniFi Protect Sensor Data Collector

PHP-based cron job for collecting environmental sensor data from UniFi Protect USL-Environmental devices via your local (proxy) api.

## Features

- Collects temperature, humidity, and light level data from UniFi Protect sensors
- **Monitors alarm status and thresholds** (temperature, humidity, light)
- **Detects triggered alarms** including tamper detection
- **Logs alarm events** with detailed status information
- Automated data collection via cron job
- Optional SSH upload to remote servers
- Logs data locally in JSON and CSV format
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
- Basic info: sensor ID, name, model, type
- Environmental data: temperature (°C/°F), humidity (%), light (lux)
- Connection status: connected, adopted, last seen
- **Alarm status:**
  - Overall alarm status (active/inactive)
  - Temperature alarm: enabled, thresholds (min/max), triggered status
  - Humidity alarm: enabled, thresholds (min/max), triggered status
  - Light alarm: enabled, thresholds (min/max), triggered status
  - Tamper detection: whether device has been tampered with

### Example Output

```json
{
  "name": "Base Area Sensor",
  "temperature_celsius": 22.5,
  "humidity_percent": 45,
  "light_lux": 150,
  "alarm_active": true,
  "alarm_temperature_triggered": true,
  "alarm_temperature_status": "above_maximum"
}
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
