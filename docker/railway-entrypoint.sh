#!/bin/sh
set -eu

port="${PORT:-8000}"

echo "Normalizing Apache MPM modules before startup (mpm_prefork only)."

for module_file in /etc/apache2/mods-enabled/mpm_*.load; do
    [ -e "$module_file" ] || continue

    module="${module_file##*/}"
    module="${module%.load}"

    if [ "$module" != "mpm_prefork" ]; then
        a2dismod "$module"
    fi
done

a2enmod mpm_prefork
apache2ctl -M | awk '$1 ~ /^mpm_.*_module$/ { count++; if ($1 != "mpm_prefork_module") exit 1 } END { if (count != 1) exit 1 }'

sed -i "s/^Listen [0-9][0-9]*$/Listen ${port}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:[0-9][0-9]*>/<VirtualHost *:${port}>/" /etc/apache2/sites-available/000-default.conf

exec "$@"
