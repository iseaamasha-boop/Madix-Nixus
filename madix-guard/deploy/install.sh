#!/usr/bin/env bash
#
# MADIX Guard — single-file server installer (Debian/Ubuntu).
#   sudo bash madix-guard-vps.sh                 install or update at the default domain
#   sudo bash madix-guard-vps.sh --domain so.madix.org --email you@example.com
#   sudo bash madix-guard-vps.sh --no-ssl        skip Let's Encrypt (e.g. behind another proxy)
#   sudo madix-guard <status|update|backup|admin-password|uninstall>
#
# The server code is embedded below the __MADIX_PAYLOAD_BELOW__ marker. Re-running updates the code
# and database in place and keeps the configuration, database and admin account.
set -Euo pipefail

MG_VERSION="__MADIX_VERSION__"
PAYLOAD_SHA="__MADIX_SHA256__"
APP_DIR=/var/www/madix-guard
STATE_DIR=/etc/madix-guard
STATE_FILE=$STATE_DIR/guard.env
BACKUP_DIR=/var/backups/madix-guard
WEB_USER=www-data
DOMAIN="${MADIX_DOMAIN:-so.madix.org}"
EMAIL="${MADIX_EMAIL:-}"
DO_SSL=1

if [ -t 1 ]; then G=$'\e[32m'; Y=$'\e[33m'; R=$'\e[31m'; B=$'\e[1m'; N=$'\e[0m'; else G=""; Y=""; R=""; B=""; N=""; fi
say() { echo "${G}✓${N} $*"; }
has_systemd() { [ -d /run/systemd/system ]; }
svc() { # svc <enable|restart|reload|start> <service>
    if has_systemd; then systemctl "$1" "$2" >/dev/null 2>&1; return $?; fi
    case "$1" in enable) return 0 ;; *) service "$2" "$1" >/dev/null 2>&1 || /etc/init.d/"$2" "$1" >/dev/null 2>&1 ;; esac
}
warn() { echo "${Y}!${N} $*"; }
die() { echo "${R}✗ $*${N}" >&2; exit 1; }
step() { echo "${B}→ $*${N}"; }

[ "$(id -u)" -eq 0 ] || die "Run as root: sudo bash $0"

# Sub-commands handled by the installed management tool.
case "${1:-}" in
    status|update|backup|admin-password|uninstall|check|webhook)
        [ -x /usr/local/bin/madix-guard ] || die "MADIX Guard is not installed yet."
        exec /usr/local/bin/madix-guard "$@" ;;
esac

while [ $# -gt 0 ]; do
    case "$1" in
        --domain) DOMAIN="$2"; shift 2 ;;
        --email) EMAIL="$2"; shift 2 ;;
        --no-ssl) DO_SSL=0; shift ;;
        -h|--help) sed -n '2,12p' "$0"; exit 0 ;;
        *) die "Unknown option: $1" ;;
    esac
done

[ -r /etc/os-release ] || die "Unsupported system (no /etc/os-release)."
. /etc/os-release
case "$ID" in debian|ubuntu|linuxmint|pop) ;; *) warn "Tested on Debian/Ubuntu; continuing on $ID." ;; esac

ACTION=install
[ -f "$STATE_FILE" ] && ACTION=update
step "MADIX Guard $MG_VERSION — $ACTION on $DOMAIN"

# --- packages --------------------------------------------------------------
export DEBIAN_FRONTEND=noninteractive
step "Installing packages"
apt-get update -qq
PKGS=(apache2 mariadb-server php php-cli php-mysql php-mbstring php-xml php-curl php-zip php-gd php-bcmath unzip curl ca-certificates)
[ "$DO_SSL" = 1 ] && PKGS+=(certbot python3-certbot-apache)
apt-get install -y -qq "${PKGS[@]}" >/dev/null || die "Package installation failed."
PHPV=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
svc enable mariadb || true; svc start mariadb || svc start mysql || true
say "Apache, PHP $PHPV, MariaDB installed"

# --- extract payload -------------------------------------------------------
step "Extracting server files"
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
MARKER=$(grep -an '^__MADIX_PAYLOAD_BELOW__$' "$0" | head -1 | cut -d: -f1)
[ -n "$MARKER" ] || die "Installer payload marker not found."
tail -n +$((MARKER + 1)) "$0" | base64 -d > "$TMP/payload.tgz"
if command -v sha256sum >/dev/null; then
    actual=$(sha256sum "$TMP/payload.tgz" | awk '{print $1}')
    [ "$actual" = "$PAYLOAD_SHA" ] || die "Payload checksum mismatch (download corrupt)."
fi
mkdir -p "$APP_DIR"
# Keep config and storage across updates.
tar -xzf "$TMP/payload.tgz" -C "$TMP"
rm -rf "$APP_DIR/src" "$APP_DIR/public" "$APP_DIR/views" "$APP_DIR/database" "$APP_DIR/cli"
cp -a "$TMP/server/." "$APP_DIR/"
mkdir -p "$APP_DIR/storage/logs" "$APP_DIR/storage/sessions" "$APP_DIR/storage/app" "$APP_DIR/config"
say "Server files at $APP_DIR"

# --- database --------------------------------------------------------------
mysql_run() { mysql --protocol=socket -uroot "$@"; }
if [ "$ACTION" = install ]; then
    step "Creating the database"
    DB_NAME=madix_guard
    DB_USER=madix_guard
    DB_PASS=$(tr -dc 'A-Za-z0-9' </dev/urandom | head -c 28)
    mysql_run <<SQL || die "Database setup failed."
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
SQL
    APP_KEY=$(php "$APP_DIR/cli/guard.php" key)
    mkdir -p "$STATE_DIR"; chmod 750 "$STATE_DIR"
    cat > "$STATE_FILE" <<EOF
DOMAIN=$DOMAIN
DB_NAME=$DB_NAME
DB_USER=$DB_USER
DB_PASS=$DB_PASS
APP_KEY=$APP_KEY
EOF
    chmod 600 "$STATE_FILE"
    say "Database $DB_NAME created"
else
    . "$STATE_FILE"
    DOMAIN="${DOMAIN:-$DOMAIN}"
fi
. "$STATE_FILE"

# --- config ----------------------------------------------------------------
SCHEME=https; [ "$DO_SSL" = 1 ] || SCHEME=http
cat > "$APP_DIR/config/config.php" <<EOF
<?php
return [
    'db' => ['host' => '127.0.0.1', 'port' => 3306, 'name' => '$DB_NAME', 'user' => '$DB_USER', 'pass' => '$DB_PASS'],
    'app_key' => '$APP_KEY',
    'base_url' => '$SCHEME://$DOMAIN',
    'timezone' => 'Asia/Gaza',
    'trust_proxy' => false,
];
EOF
chown -R "$WEB_USER:$WEB_USER" "$APP_DIR"
chmod -R 750 "$APP_DIR/storage" "$APP_DIR/config"

step "Preparing the database schema"
runuser -u "$WEB_USER" -- php "$APP_DIR/cli/guard.php" migrate >/dev/null || die "Migration failed."
say "Schema ready"

# --- apache ----------------------------------------------------------------
step "Configuring Apache for $DOMAIN"
a2enmod rewrite headers ssl >/dev/null 2>&1 || true
cat > /etc/apache2/sites-available/madix-guard.conf <<EOF
<VirtualHost *:80>
    ServerName $DOMAIN
    DocumentRoot $APP_DIR/public
    <Directory $APP_DIR/public>
        AllowOverride All
        Require all granted
    </Directory>
    ErrorLog \${APACHE_LOG_DIR}/madix-guard-error.log
    CustomLog \${APACHE_LOG_DIR}/madix-guard-access.log combined
</VirtualHost>
EOF
a2dissite 000-default >/dev/null 2>&1 || true
a2ensite madix-guard >/dev/null 2>&1 || true
apache2ctl configtest >/dev/null 2>&1 || die "Apache configuration error."
svc enable apache2 || true
svc restart apache2 || svc start apache2 || die "Apache failed to start."
say "Apache serving $APP_DIR/public"

# --- ssl -------------------------------------------------------------------
if [ "$DO_SSL" = 1 ]; then
    step "Obtaining the SSL certificate"
    args=(--apache -n --agree-tos --redirect -d "$DOMAIN")
    if [ -n "$EMAIL" ]; then args+=(-m "$EMAIL"); else args+=(--register-unsafely-without-email); fi
    if certbot "${args[@]}" >/dev/null 2>&1; then
        say "HTTPS enabled for $DOMAIN"
    else
        warn "Could not obtain a certificate automatically. Check that $DOMAIN points to this server, then run: certbot --apache -d $DOMAIN"
    fi
fi

# --- cron ------------------------------------------------------------------
cat > /etc/cron.d/madix-guard <<EOF
* * * * * $WEB_USER php $APP_DIR/cli/guard.php cron >/dev/null 2>&1
EOF
chmod 644 /etc/cron.d/madix-guard
say "Cron installed (every minute)"

# --- management tool -------------------------------------------------------
cat > /usr/local/bin/madix-guard <<'TOOL'
#!/usr/bin/env bash
set -Euo pipefail
APP_DIR=/var/www/madix-guard
STATE_FILE=/etc/madix-guard/guard.env
BACKUP_DIR=/var/backups/madix-guard
WEB_USER=www-data
[ "$(id -u)" -eq 0 ] || { echo "Run as root: sudo madix-guard $*"; exit 1; }
[ -r "$STATE_FILE" ] || { echo "Not installed."; exit 1; }
. "$STATE_FILE"
guard() { runuser -u "$WEB_USER" -- php "$APP_DIR/cli/guard.php" "$@"; }
case "${1:-status}" in
    status|check) guard check ;;
    webhook) guard telegram:webhook ;;
    admin-password) guard user:password "${2:-admin}" ;;
    backup)
        mkdir -p "$BACKUP_DIR"; f="$BACKUP_DIR/guard-$(date +%Y%m%d-%H%M%S).sql.gz"
        mysqldump --protocol=socket -uroot "$DB_NAME" | gzip > "$f"
        find "$BACKUP_DIR" -name 'guard-*.sql.gz' -mtime +14 -delete
        echo "Backup written to $f" ;;
    update)
        echo "Re-run the installer file to update: sudo bash madix-guard-vps.sh" ;;
    uninstall)
        read -r -p "Remove MADIX Guard, its database and files? type YES: " c
        [ "$c" = YES ] || { echo "Cancelled."; exit 0; }
        a2dissite madix-guard >/dev/null 2>&1 || true; { systemctl reload apache2 || service apache2 reload; } 2>/dev/null || true
        rm -f /etc/apache2/sites-available/madix-guard.conf /etc/cron.d/madix-guard
        mysql --protocol=socket -uroot -e "DROP DATABASE IF EXISTS \`$DB_NAME\`; DROP USER IF EXISTS '$DB_USER'@'localhost';"
        rm -rf "$APP_DIR" /etc/madix-guard /usr/local/bin/madix-guard
        echo "Removed. Backups kept in $BACKUP_DIR." ;;
    *) echo "Usage: madix-guard <status|update|backup|admin-password [name]|webhook|uninstall>"; exit 1 ;;
esac
TOOL
chmod 755 /usr/local/bin/madix-guard

# --- admin account ---------------------------------------------------------
echo
if [ "$ACTION" = install ]; then
    ADMIN_PASS=$(runuser -u "$WEB_USER" -- php "$APP_DIR/cli/guard.php" user:create admin | sed -n 's/^Password: //p')
    say "Admin account created"
    echo
    echo "  ${B}Panel:${N}    $SCHEME://$DOMAIN"
    echo "  ${B}Username:${N} admin"
    echo "  ${B}Password:${N} $ADMIN_PASS"
    echo
    echo "  Keep this password. Change it from the panel (Settings → Account) or with:"
    echo "    sudo madix-guard admin-password admin"
else
    say "Update complete."
    echo "  Panel: $SCHEME://$DOMAIN"
fi
echo
echo "Next: log in, set the owner PIN and SMS code, connect the Telegram bot, add a device,"
echo "then install the APK on the second phone and pair it (QR or code)."
exit 0

__MADIX_PAYLOAD_BELOW__
