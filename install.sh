#!/bin/bash
# SessionRack installer for Debian and Ubuntu with Apache.
# Copyright (C) 2026 kaios. SPDX-License-Identifier: GPL-3.0-or-later
set -euo pipefail

die() { echo "$*" >&2; exit 1; }
cd "$(dirname "$(readlink -f "$0")")"
here=$PWD

[ "$(id -u)" = 0 ] || die "Run this as root: sudo ./install.sh"
[ -f /etc/debian_version ] || die "This installer is for Debian and Ubuntu. The README covers other systems."
[[ $here =~ ^[A-Za-z0-9/._-]+$ ]] || die "Move SessionRack to a folder without spaces or symbols, like /var/www/sessionrack."
[[ $here != /var/www/html* ]] || die "Move SessionRack out of /var/www/html, so its database can't be downloaded. /var/www/sessionrack is a good place."

if ! command -v apache2ctl >/dev/null || ! command -v php >/dev/null || ! php -m | grep -qx pdo_sqlite || ! ls /etc/apache2/mods-enabled/php*.load >/dev/null 2>&1; then
    read -rp "Install Apache, PHP and SQLite support with apt? [Y/n] " answer
    [[ ${answer:-y} =~ ^[Yy] ]] || die "Nothing changed."
    apt-get update
    apt-get install -y apache2 libapache2-mod-php php-cli php-sqlite3
fi
php -r 'exit(PHP_VERSION_ID >= 80100 ? 0 : 1);' || die "SessionRack needs PHP 8.1 or newer."

echo
echo "Hostname people will type, like sessions.example.com."
read -rp "Leave blank to use any address this server has: " hostname
[[ $hostname =~ ^([A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?)?$ ]] || die "That isn't a valid hostname."
read -rp "Port [80]: " port
port=${port:-80}
[[ $port =~ ^[1-9][0-9]{0,4}$ ]] && [ "$port" -le 65535 ] || die "That isn't a valid port."
[ "$port" != 443 ] || die "Install on port 80 first, then add HTTPS with: certbot --apache"

# Something other than Apache on this port would stop Apache from starting.
if ss -Hltnp "sport = :$port" | grep -v '"apache2"' | grep -q .; then
    die "Another program is already using port $port."
fi

runuser -u www-data -- test -r "$here/public/index.php" \
    || die "Apache can't read $here. Move SessionRack to /var/www/sessionrack and try again."
chown -R www-data:www-data data
chmod 700 data

if [ ! -e config.php ]; then
    sed "s/'hostname' => ''/'hostname' => '$hostname'/" config.sample.php > config.php
else
    echo "Keeping your config.php. Check that 'hostname' in it is '$hostname'."
fi

directory="<Directory $here/public>
	Require all granted
	Options -Indexes
	AllowOverride None
	DirectoryIndex index.php
</Directory>"

a2dissite -q sessionrack >/dev/null 2>&1 || true
a2disconf -q sessionrack >/dev/null 2>&1 || true
if [ -z "$hostname" ] && [ "$port" = 80 ]; then
    # Sits beside whatever this server already hosts.
    printf 'Alias /sessionrack %s/public\n\n%s\n' "$here" "$directory" > /etc/apache2/conf-available/sessionrack.conf
    a2enconf -q sessionrack
    address="http://$(hostname -f 2>/dev/null || hostname)/sessionrack"
else
    {
        # Skip Listen if Apache already has this port from another file.
        grep -rhsqiE "^[[:space:]]*Listen[[:space:]]+([^[:space:]]*:)?$port([[:space:]]|\$)" /etc/apache2/ports.conf /etc/apache2/sites-enabled /etc/apache2/conf-enabled \
            || printf 'Listen %s\n\n' "$port"
        printf '<VirtualHost *:%s>\n' "$port"
        [ -z "$hostname" ] || printf '\tServerName %s\n' "$hostname"
        printf '\tDocumentRoot %s/public\n</VirtualHost>\n\n%s\n' "$here" "$directory"
    } > /etc/apache2/sites-available/sessionrack.conf
    a2ensite -q sessionrack
    address="http://${hostname:-$(hostname -f 2>/dev/null || hostname)}"
    [ "$port" = 80 ] || address+=":$port"
fi
apache2ctl configtest
systemctl restart apache2

if [ -z "$(runuser -u www-data -- php bin/sessionrack list)" ]; then
    echo
    echo "Now make your account. Leave the password blank if you don't want one."
    while read -rp "Username: " username || die "No account made."; do
        runuser -u www-data -- php bin/sessionrack add "$username" && break
    done
fi

echo
echo "Done. Open $address"
echo "If people will use it over the internet, add HTTPS first: https://certbot.eff.org"
