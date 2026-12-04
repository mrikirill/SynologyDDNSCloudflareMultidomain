#!/bin/sh
set -eu

# Define constants (overrideable via environment variables for testing)
PHP_FILE_URL="${CF_DDNS_PHP_URL:-https://github.com/mrikirill/SynologyDDNSCloudflareMultidomain/releases/latest/download/cloudflare.php}"
PHP_FILE_DEST="${CF_DDNS_PHP_DEST:-/usr/syno/bin/ddns/cloudflare.php}"
TEMP_FILE="${CF_DDNS_TEMP_FILE:-/tmp/cloudflare.php}"
DDNS_PROVIDER_CONF="${CF_DDNS_PROVIDER_CONF:-/etc.defaults/ddns_provider.conf}"

ACTION="install"
KEEP_SCRIPT=0

usage() {
    printf 'Usage: %s [--status|--check|--uninstall] [--keep] [--help]\n' "$0"
    printf '\n'
    printf 'Options:\n'
    printf '  (default)    Install or update Cloudflare DDNS provider\n'
    printf '  --status     Check whether Cloudflare DDNS is installed and configured\n'
    printf '  --check      Alias for --status\n'
    printf '  --uninstall  Remove cloudflare.php and the [Cloudflare] provider entry\n'
    printf '  --keep       Do not delete /tmp/install.sh after running\n'
    printf '  -h, --help   Show this help message\n'
}

while [ "$#" -gt 0 ]; do
    case "$1" in
        --status|--check)
            ACTION="status"
            ;;
        --uninstall)
            ACTION="uninstall"
            ;;
        --keep)
            KEEP_SCRIPT=1
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            printf '[ERROR] Unknown option: %s\n' "$1" >&2
            usage >&2
            exit 1
            ;;
    esac
    shift
done

# Use sudo only when not already running as root (e.g., DSM SSH vs SRM root / Task Scheduler)
SUDO=""
if [ "$(id -u)" -ne 0 ] && [ "${CF_DDNS_NO_SUDO:-0}" != "1" ]; then
    SUDO="sudo"
fi

print_message() {
    printf '\n[INFO] %s\n\n' "$1"
}

cleanup() {
    rm -f "$TEMP_FILE"
}
trap cleanup EXIT

remove_provider_block() {
    if [ -f "$DDNS_PROVIDER_CONF" ] && grep -q '^\[Cloudflare\]' "$DDNS_PROVIDER_CONF"; then
        print_message "Removing existing Cloudflare configuration..."
        $SUDO sed -i '/^\[Cloudflare\]/,/^\[/ { /^\[Cloudflare\]/d; /^\[/!d; }' "$DDNS_PROVIDER_CONF"
    fi
}

cleanup_self_if_temp() {
    # Only self-delete when run from the documented /tmp/install.sh download path
    if [ "$KEEP_SCRIPT" -eq 0 ] && [ "$0" = "/tmp/install.sh" ]; then
        print_message "Deleting temporary installation script (/tmp/install.sh)..."
        rm -f -- "$0"
    fi
}

if [ "$ACTION" = "status" ]; then
    STATUS_OK=0
    if [ -f "$PHP_FILE_DEST" ] && [ -x "$PHP_FILE_DEST" ]; then
        printf '[OK] Script installed and executable: %s\n' "$PHP_FILE_DEST"
    else
        printf '[MISSING] Script missing or not executable: %s\n' "$PHP_FILE_DEST"
        STATUS_OK=1
    fi

    if [ -f "$DDNS_PROVIDER_CONF" ] && grep -q '^\[Cloudflare\]' "$DDNS_PROVIDER_CONF"; then
        printf '[OK] [Cloudflare] provider entry found in %s\n' "$DDNS_PROVIDER_CONF"
    else
        printf '[MISSING] [Cloudflare] provider entry not found in %s\n' "$DDNS_PROVIDER_CONF"
        STATUS_OK=1
    fi

    exit "$STATUS_OK"
fi

if [ "$ACTION" = "uninstall" ]; then
    print_message "Uninstalling Cloudflare DDNS..."
    if [ -f "$PHP_FILE_DEST" ]; then
        $SUDO rm -f "$PHP_FILE_DEST"
        print_message "Removed $PHP_FILE_DEST."
    else
        print_message "$PHP_FILE_DEST was not present."
    fi

    remove_provider_block
    cleanup_self_if_temp
    print_message "Uninstallation completed."
    exit 0
fi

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
remove_provider_block

print_message "Adding new Cloudflare configuration..."
if [ -n "$SUDO" ]; then
    printf '\n[Cloudflare]\n  modulepath=%s\n  queryurl=https://www.cloudflare.com/\n' "$PHP_FILE_DEST" | $SUDO tee -a "$DDNS_PROVIDER_CONF" >/dev/null
else
    printf '\n[Cloudflare]\n  modulepath=%s\n  queryurl=https://www.cloudflare.com/\n' "$PHP_FILE_DEST" >> "$DDNS_PROVIDER_CONF"
fi
print_message "Cloudflare configuration updated successfully."

# Step 5: Delete temporary /tmp/install.sh if applicable
cleanup_self_if_temp

print_message "Installation completed. If this helped you, consider starring or sponsoring: https://github.com/sponsors/mrikirill"
