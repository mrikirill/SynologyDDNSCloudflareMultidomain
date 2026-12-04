#!/bin/sh
set -eu

# Define constants
PHP_FILE_URL="https://github.com/mrikirill/SynologyDDNSCloudflareMultidomain/releases/latest/download/cloudflare.php"
PHP_FILE_DEST="/usr/syno/bin/ddns/cloudflare.php"
TEMP_FILE="/tmp/cloudflare.php"
DDNS_PROVIDER_CONF="/etc.defaults/ddns_provider.conf"

# Use sudo only when not already running as root (e.g., DSM SSH vs SRM root / Task Scheduler)
SUDO=""
if [ "$(id -u)" -ne 0 ]; then
    SUDO="sudo"
fi

print_message() {
    printf '\n[INFO] %s\n\n' "$1"
}

cleanup() {
    rm -f "$TEMP_FILE"
}
trap cleanup EXIT

# Step 1: Download the PHP file to a temporary location
print_message "Downloading cloudflare.php..."
wget -O "$TEMP_FILE" "$PHP_FILE_URL"
if [ ! -s "$TEMP_FILE" ]; then
    printf '[ERROR] Failed to download cloudflare.php or downloaded file is empty.\n' >&2
    exit 1
fi

# Step 2: Copy the downloaded file to the destination
print_message "Copying cloudflare.php to $PHP_FILE_DEST..."
$SUDO cp "$TEMP_FILE" "$PHP_FILE_DEST"

# Step 3: Change permissions of the copied file
print_message "Changing permissions of cloudflare.php..."
$SUDO chmod 755 "$PHP_FILE_DEST"

# Step 4: Insert Cloudflare configuration into ddns_provider.conf
print_message "Updating Cloudflare configuration in $DDNS_PROVIDER_CONF..."
if grep -q '^\[Cloudflare\]' "$DDNS_PROVIDER_CONF"; then
    print_message "Removing old Cloudflare configuration..."
    $SUDO sed -i '/^\[Cloudflare\]/,/^\[/ { /^\[Cloudflare\]/d; /^\[/!d; }' "$DDNS_PROVIDER_CONF"
fi

print_message "Adding new Cloudflare configuration..."
if [ -n "$SUDO" ]; then
    printf '\n[Cloudflare]\n  modulepath=%s\n  queryurl=https://www.cloudflare.com/\n' "$PHP_FILE_DEST" | $SUDO tee -a "$DDNS_PROVIDER_CONF" >/dev/null
else
    printf '\n[Cloudflare]\n  modulepath=%s\n  queryurl=https://www.cloudflare.com/\n' "$PHP_FILE_DEST" >> "$DDNS_PROVIDER_CONF"
fi
print_message "Cloudflare configuration updated successfully."

# Step 5: Delete the script itself
print_message "Deleting the installation script..."
rm -f -- "$0"

print_message "Installation completed. If this helped you, consider starring or sponsoring: https://github.com/sponsors/mrikirill"
