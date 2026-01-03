#!/bin/bash
###############################################################################
# UniFi Protect Sensor Data Collection - Setup Script
#
# This script helps you set up the PHP cron job for collecting environmental
# sensor data from your UniFi Protect console.
#
# Usage: bash setup.sh
###############################################################################

set -e

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
COLLECT_SCRIPT="$SCRIPT_DIR/collect_sensor_data.php"
TEST_SCRIPT="$SCRIPT_DIR/test_connection.php"

echo "=============================================="
echo "UniFi Protect Sensor Collection Setup"
echo "=============================================="
echo ""

# Check if PHP is installed
if ! command -v php &> /dev/null; then
    echo "❌ ERROR: PHP is not installed"
    echo ""
    echo "Please install PHP first:"
    echo "  Ubuntu/Debian: sudo apt-get install php-cli php-curl"
    echo "  CentOS/RHEL:   sudo yum install php-cli php-curl"
    echo "  macOS:         brew install php"
    echo ""
    exit 1
fi

PHP_VERSION=$(php -r 'echo PHP_VERSION;')
echo "✓ Found PHP $PHP_VERSION"

# Check for cURL extension
if ! php -m | grep -q curl; then
    echo "⚠ WARNING: PHP cURL extension not found"
    echo ""
    echo "Please install it:"
    echo "  Ubuntu/Debian: sudo apt-get install php-curl"
    echo "  CentOS/RHEL:   sudo yum install php-curl"
    echo ""
    read -p "Continue anyway? (y/N) " -n 1 -r
    echo ""
    if [[ ! $REPLY =~ ^[Yy]$ ]]; then
        exit 1
    fi
else
    echo "✓ PHP cURL extension is installed"
fi

echo ""
echo "=============================================="
echo "Configuration"
echo "=============================================="
echo ""

# Get UniFi Protect host
read -p "UniFi Protect Console URL [https://192.168.1.1]: " UNIFI_HOST
UNIFI_HOST=${UNIFI_HOST:-https://192.168.1.1}

# Get username
read -p "UniFi Protect Username [admin]: " UNIFI_USERNAME
UNIFI_USERNAME=${UNIFI_USERNAME:-admin}

# Get password
read -sp "UniFi Protect Password: " UNIFI_PASSWORD
echo ""

if [ -z "$UNIFI_PASSWORD" ]; then
    echo "❌ ERROR: Password cannot be empty"
    exit 1
fi

echo ""
echo "Configuration:"
echo "  Host: $UNIFI_HOST"
echo "  Username: $UNIFI_USERNAME"
echo "  Password: $(echo "$UNIFI_PASSWORD" | sed 's/./*/g')"
echo ""

# Create data directory
echo "Creating data directory..."
mkdir -p "$SCRIPT_DIR/data"
chmod 755 "$SCRIPT_DIR/data"
echo "✓ Created $SCRIPT_DIR/data"

echo ""
echo "=============================================="
echo "Testing Connection"
echo "=============================================="
echo ""

# Update test script with credentials
cp "$TEST_SCRIPT" "$TEST_SCRIPT.tmp"
sed -i "s|define('UNIFI_HOST', '.*');|define('UNIFI_HOST', '$UNIFI_HOST');|" "$TEST_SCRIPT.tmp"
sed -i "s|define('UNIFI_USERNAME', '.*');|define('UNIFI_USERNAME', '$UNIFI_USERNAME');|" "$TEST_SCRIPT.tmp"
sed -i "s|define('UNIFI_PASSWORD', '.*');|define('UNIFI_PASSWORD', '$UNIFI_PASSWORD');|" "$TEST_SCRIPT.tmp"

# Run test
if php "$TEST_SCRIPT.tmp"; then
    echo ""
    echo "✓ Connection test successful!"
    rm "$TEST_SCRIPT.tmp"
else
    echo ""
    echo "❌ Connection test failed"
    rm "$TEST_SCRIPT.tmp"
    exit 1
fi

echo ""
echo "=============================================="
echo "Updating Collection Script"
echo "=============================================="
echo ""

# Update collection script with credentials
sed -i "s|define('UNIFI_HOST', '.*');|define('UNIFI_HOST', '$UNIFI_HOST');|" "$COLLECT_SCRIPT"
sed -i "s|define('UNIFI_USERNAME', '.*');|define('UNIFI_USERNAME', '$UNIFI_USERNAME');|" "$COLLECT_SCRIPT"
sed -i "s|define('UNIFI_PASSWORD', '.*');|define('UNIFI_PASSWORD', '$UNIFI_PASSWORD');|" "$COLLECT_SCRIPT"

# Set secure permissions
chmod 600 "$COLLECT_SCRIPT"
echo "✓ Updated $COLLECT_SCRIPT"
echo "✓ Set secure permissions (600)"

echo ""
echo "=============================================="
echo "Testing Collection"
echo "=============================================="
echo ""

read -p "Run a test collection now? (y/N) " -n 1 -r
echo ""
if [[ $REPLY =~ ^[Yy]$ ]]; then
    php "$COLLECT_SCRIPT"
    
    if [ -f "$SCRIPT_DIR/data/sensor_data_latest.json" ]; then
        echo ""
        echo "✓ Data collection successful!"
        echo ""
        echo "Latest data saved to:"
        echo "  $SCRIPT_DIR/data/sensor_data_latest.json"
        
        if command -v jq &> /dev/null; then
            echo ""
            echo "Preview:"
            jq '.' "$SCRIPT_DIR/data/sensor_data_latest.json" | head -20
        fi
    fi
fi

echo ""
echo "=============================================="
echo "Cron Job Setup"
echo "=============================================="
echo ""

echo "Would you like to set up a cron job for automated collection?"
echo ""
echo "Options:"
echo "  1) Every 5 minutes"
echo "  2) Every 15 minutes"
echo "  3) Every 30 minutes"
echo "  4) Every hour"
echo "  5) Skip cron setup (configure manually later)"
echo ""

read -p "Select option [1-5]: " CRON_OPTION

CRON_LINE=""
case $CRON_OPTION in
    1)
        CRON_LINE="*/5 * * * * /usr/bin/php $COLLECT_SCRIPT >> $SCRIPT_DIR/sensor_data.log 2>&1"
        echo "Selected: Every 5 minutes"
        ;;
    2)
        CRON_LINE="*/15 * * * * /usr/bin/php $COLLECT_SCRIPT >> $SCRIPT_DIR/sensor_data.log 2>&1"
        echo "Selected: Every 15 minutes"
        ;;
    3)
        CRON_LINE="*/30 * * * * /usr/bin/php $COLLECT_SCRIPT >> $SCRIPT_DIR/sensor_data.log 2>&1"
        echo "Selected: Every 30 minutes"
        ;;
    4)
        CRON_LINE="0 * * * * /usr/bin/php $COLLECT_SCRIPT >> $SCRIPT_DIR/sensor_data.log 2>&1"
        echo "Selected: Every hour"
        ;;
    5)
        echo "Skipping cron setup"
        ;;
    *)
        echo "Invalid option, skipping cron setup"
        ;;
esac

if [ -n "$CRON_LINE" ]; then
    echo ""
    echo "The following line will be added to your crontab:"
    echo "  $CRON_LINE"
    echo ""
    read -p "Proceed? (y/N) " -n 1 -r
    echo ""
    
    if [[ $REPLY =~ ^[Yy]$ ]]; then
        # Check if crontab exists
        if crontab -l &>/dev/null; then
            # Add to existing crontab if not already present
            if crontab -l | grep -q "$COLLECT_SCRIPT"; then
                echo "⚠ A cron job for this script already exists"
                echo "Please remove it manually and try again"
            else
                (crontab -l; echo "$CRON_LINE") | crontab -
                echo "✓ Cron job added successfully"
            fi
        else
            # Create new crontab
            echo "$CRON_LINE" | crontab -
            echo "✓ Cron job created successfully"
        fi
        
        echo ""
        echo "To view your cron jobs:"
        echo "  crontab -l"
        echo ""
        echo "To edit your cron jobs:"
        echo "  crontab -e"
        echo ""
        echo "To view cron logs:"
        echo "  tail -f $SCRIPT_DIR/sensor_data.log"
    fi
fi

echo ""
echo "=============================================="
echo "Setup Complete!"
echo "=============================================="
echo ""
echo "Files created:"
echo "  ✓ $COLLECT_SCRIPT (configured)"
echo "  ✓ $SCRIPT_DIR/data/ (data directory)"
echo ""
echo "Useful commands:"
echo "  # Run collection manually:"
echo "  php $COLLECT_SCRIPT"
echo ""
echo "  # View latest data:"
echo "  cat $SCRIPT_DIR/data/sensor_data_latest.json"
echo ""
echo "  # View log:"
echo "  tail -f $SCRIPT_DIR/sensor_data.log"
echo ""
echo "  # View collected data files:"
echo "  ls -lh $SCRIPT_DIR/data/"
echo ""
echo "For more information, see CRON_SCRIPT_README.md"
echo ""
