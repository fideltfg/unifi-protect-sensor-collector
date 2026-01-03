#!/bin/bash
###############################################################################
# SSH Upload Quick Test Script
#
# Use this script to test SSH upload functionality before enabling it
# in the main collection script.
#
# Usage: bash test_ssh_upload.sh
###############################################################################

echo "=============================================="
echo "SSH Upload Test"
echo "=============================================="
echo ""

# Configuration - UPDATE THESE
SSH_HOST=""
SSH_PORT="22"
SSH_USER=""
SSH_KEY_FILE=""
SSH_REMOTE_DIR=""

# Test file
TEST_FILE="/home/concordia/unifi-protect/data/sensor_data_latest.json"

echo "Configuration:"
echo "  Host: $SSH_HOST"
echo "  Port: $SSH_PORT"
echo "  User: $SSH_USER"
echo "  Key:  $SSH_KEY_FILE"
echo "  Remote Dir: $SSH_REMOTE_DIR"
echo ""

# Check if test file exists
if [ ! -f "$TEST_FILE" ]; then
    echo "❌ Error: Test file not found: $TEST_FILE"
    echo "Run the collection script first: php collect_sensor_data.php"
    exit 1
fi

echo "✓ Test file exists: $TEST_FILE"
echo ""

# Check if SSH key exists
if [ ! -f "$SSH_KEY_FILE" ]; then
    echo "❌ Error: SSH key not found: $SSH_KEY_FILE"
    echo "Generate one with: ssh-keygen -t rsa -b 4096"
    exit 1
fi

echo "✓ SSH key file exists"
echo ""

# Test 1: SSH Connection
echo "[1/4] Testing SSH connection..."
if ssh -i "$SSH_KEY_FILE" -p "$SSH_PORT" -o StrictHostKeyChecking=no -o ConnectTimeout=5 "$SSH_USER@$SSH_HOST" "echo 'Connection successful'" 2>/dev/null; then
    echo "✓ SSH connection successful"
else
    echo "❌ SSH connection failed"
    echo ""
    echo "Troubleshooting:"
    echo "  1. Verify host is reachable: ping $SSH_HOST"
    echo "  2. Check SSH key is added to server: ssh-copy-id -i $SSH_KEY_FILE $SSH_USER@$SSH_HOST"
    echo "  3. Test manually: ssh -i $SSH_KEY_FILE -p $SSH_PORT $SSH_USER@$SSH_HOST"
    exit 1
fi

echo ""

# Test 2: Remote Directory Exists
echo "[2/4] Testing remote directory..."
if ssh -i "$SSH_KEY_FILE" -p "$SSH_PORT" -o StrictHostKeyChecking=no "$SSH_USER@$SSH_HOST" "test -d $SSH_REMOTE_DIR" 2>/dev/null; then
    echo "✓ Remote directory exists"
else
    echo "⚠ Remote directory does not exist"
    read -p "Create it now? (y/N) " -n 1 -r
    echo ""
    if [[ $REPLY =~ ^[Yy]$ ]]; then
        if ssh -i "$SSH_KEY_FILE" -p "$SSH_PORT" -o StrictHostKeyChecking=no "$SSH_USER@$SSH_HOST" "mkdir -p $SSH_REMOTE_DIR" 2>/dev/null; then
            echo "✓ Remote directory created"
        else
            echo "❌ Failed to create remote directory"
            exit 1
        fi
    else
        echo "Skipping directory creation"
        exit 1
    fi
fi

echo ""

# Test 3: Remote Directory Writable
echo "[3/4] Testing write permissions..."
if ssh -i "$SSH_KEY_FILE" -p "$SSH_PORT" -o StrictHostKeyChecking=no "$SSH_USER@$SSH_HOST" "test -w $SSH_REMOTE_DIR" 2>/dev/null; then
    echo "✓ Remote directory is writable"
else
    echo "❌ Remote directory is not writable"
    echo "Fix permissions on remote server:"
    echo "  sudo chown $SSH_USER:$SSH_USER $SSH_REMOTE_DIR"
    echo "  sudo chmod 755 $SSH_REMOTE_DIR"
    exit 1
fi

echo ""

# Test 4: Upload Test File
echo "[4/4] Testing file upload (SCP)..."
if scp -i "$SSH_KEY_FILE" -P "$SSH_PORT" -o StrictHostKeyChecking=no -q "$TEST_FILE" "$SSH_USER@$SSH_HOST:$SSH_REMOTE_DIR/" 2>/dev/null; then
    echo "✓ File uploaded successfully"
else
    echo "❌ File upload failed"
    exit 1
fi

echo ""

# Verify uploaded file
echo "Verifying uploaded file on remote server..."
if ssh -i "$SSH_KEY_FILE" -p "$SSH_PORT" -o StrictHostKeyChecking=no "$SSH_USER@$SSH_HOST" "test -f $SSH_REMOTE_DIR/$(basename $TEST_FILE)" 2>/dev/null; then
    FILE_SIZE=$(ssh -i "$SSH_KEY_FILE" -p "$SSH_PORT" -o StrictHostKeyChecking=no "$SSH_USER@$SSH_HOST" "ls -lh $SSH_REMOTE_DIR/$(basename $TEST_FILE) | awk '{print \$5}'")
    echo "✓ File verified on remote server (Size: $FILE_SIZE)"
else
    echo "❌ File not found on remote server"
    exit 1
fi

echo ""
echo "=============================================="
echo "✓ All tests passed!"
echo "=============================================="
echo ""
echo "You can now enable SSH upload in collect_sensor_data.php:"
echo "  define('SSH_UPLOAD_ENABLED', true);"
echo "  define('SSH_HOST', '$SSH_HOST');"
echo "  define('SSH_USER', '$SSH_USER');"
echo "  define('SSH_KEY_FILE', '$SSH_KEY_FILE');"
echo "  define('SSH_REMOTE_DIR', '$SSH_REMOTE_DIR');"
echo ""
