#!/bin/bash

set -e

if [ "$(id -u)" -eq 0 ]; then
    RUN_AS_USER="setpriv --reuid $USER --regid $USER --init-groups"
    if [ $(( 0x$(awk '/^CapBnd/ {print $2}' /proc/self/status) >> 10 & 1 )) -eq 1 ]; then
        RUN_AS_USER="$RUN_AS_USER --inh-caps +net_bind_service --ambient-caps +net_bind_service"
    fi
else
    RUN_AS_USER=""
fi

MISSING_VARS=""
for VAR in APP_SECRET JWT_PASSPHRASE DB_DRIVER DB_NAME DB_HOST DB_PORT DB_USER DB_PASSWORD DB_VERSION; do
	if [ -z "$(printenv "$VAR")" ]; then
		MISSING_VARS="$MISSING_VARS $VAR"
	fi
done

if [ -n "$MISSING_VARS" ]; then
	echo "ERROR: the following mandatory environment variables are not set:$MISSING_VARS"
	exit 1
fi

echo "**** 1/9 - Make sure /uploads folders exist ****"
[ ! -f /uploads ] && \
	mkdir -p /uploads

echo "**** 2/9 - Create the symbolic link for the /uploads folder ****"
[ ! -L /app/public/public/uploads ] && \
	cp -r /app/public/public/uploads/. /uploads && \
	rm -r /app/public/public/uploads && \
	ln -s /uploads /app/public/public/uploads

echo "**** 3/9 - Setting env variables ****"
rm -rf /app/public/.env.local
touch /app/public/.env.local

dotenv_value() {
	printf '"%s"' "$(printf '%s' "$1" | sed 's/[\\"$]/\\&/g')"
}

echo "APP_ENV=$(dotenv_value "${APP_ENV:-prod}")" >> "/app/public/.env.local"
echo "APP_DEBUG=$(dotenv_value "${APP_DEBUG:-0}")" >> "/app/public/.env.local"
echo "APP_SECRET=$(dotenv_value "${APP_SECRET:-}")" >> "/app/public/.env.local"

echo "JWT_SECRET_KEY=$(dotenv_value "${JWT_SECRET_KEY:-%kernel.project_dir%/config/jwt/private.pem}")" >> "/app/public/.env.local"
echo "JWT_PUBLIC_KEY=$(dotenv_value "${JWT_PUBLIC_KEY:-%kernel.project_dir%/config/jwt/public.pem}")" >> "/app/public/.env.local"
echo "JWT_PASSPHRASE=$(dotenv_value "${JWT_PASSPHRASE:-}")" >> "/app/public/.env.local"

echo "DB_DRIVER=$(dotenv_value "${DB_DRIVER:-}")" >> "/app/public/.env.local"
echo "DB_NAME=$(dotenv_value "${DB_NAME:-}")" >> "/app/public/.env.local"
echo "DB_HOST=$(dotenv_value "${DB_HOST:-}")" >> "/app/public/.env.local"
echo "DB_PORT=$(dotenv_value "${DB_PORT:-}")" >> "/app/public/.env.local"
echo "DB_USER=$(dotenv_value "${DB_USER:-}")" >> "/app/public/.env.local"
echo "DB_PASSWORD=$(dotenv_value "${DB_PASSWORD:-}")" >> "/app/public/.env.local"
echo "DB_VERSION=$(dotenv_value "${DB_VERSION:-}")" >> "/app/public/.env.local"

echo "CORS_ALLOW_ORIGIN=$(dotenv_value "${CORS_ALLOW_ORIGIN:-^https?://(localhost|127\.0\.0\.1)(:[0-9]+)?\$}")" >> "/app/public/.env.local"

echo "OIDC_PROVIDER_URI=$(dotenv_value "${OIDC_PROVIDER_URI:-}")" >> "/app/public/.env.local"
echo "OIDC_CLIENT_ID=$(dotenv_value "${OIDC_CLIENT_ID:-}")" >> "/app/public/.env.local"
echo "OIDC_CLIENT_SECRET=$(dotenv_value "${OIDC_CLIENT_SECRET:-}")" >> "/app/public/.env.local"
echo "OIDC_PROVIDER_NAME=$(dotenv_value "${OIDC_PROVIDER_NAME:-OpenID Connect}")" >> "/app/public/.env.local"
echo "OIDC_AUTO_REGISTER=$(dotenv_value "${OIDC_AUTO_REGISTER:-0}")" >> "/app/public/.env.local"
echo "PASSWORD_LOGIN_ENABLED=$(dotenv_value "${PASSWORD_LOGIN_ENABLED:-1}")" >> "/app/public/.env.local"

if [ "$(id -u)" -eq 0 ]; then
	echo "**** 4/9 - Create user and use PUID/PGID ****"
	PUID=${PUID:-1000}
	PGID=${PGID:-1000}
	if [ ! "$(id -u "$USER")" -eq "$PUID" ]; then usermod -o -u "$PUID" "$USER" ; fi
	if [ ! "$(id -g "$USER")" -eq "$PGID" ]; then groupmod -o -g "$PGID" "$USER" ; fi
	echo -e " \tUser UID :\t$(id -u "$USER")"
	echo -e " \tUser GID :\t$(id -g "$USER")"

	echo "**** 5/9 - Set Permissions ****"
	find /uploads -type d \( ! -user "$USER" -o ! -group "$USER" \) -exec chown -R "$USER":"$USER" \{\} \;
	find /uploads \( ! -user "$USER" -o ! -group "$USER" \) -exec chown "$USER":"$USER" \{\} \;
	usermod -a -G "$USER" www-data
	find /uploads -type d \( ! -perm -ug+w -o ! -perm -ugo+rX \) -exec chmod -R ug+w,ugo+rX \{\} \;
	find /uploads \( ! -perm -ug+w -o ! -perm -ugo+rX \) -exec chmod ug+w,ugo+rX \{\} \;
	mkdir -p /app/public/var/log /app/public/config/jwt
	chown -R "$USER":"$USER" /app/public/var /app/public/config/jwt /app/public/.env.local /data /config
	chown "$USER" /dev/stdout /dev/stderr
else
	echo "**** 4/9 - Running as UID $(id -u), skipping user creation ****"
	echo "**** 5/9 - Running as UID $(id -u), skipping permissions ****"
fi

echo "**** 6/9 - Migrate the database ****"
cd /app/public && \
$RUN_AS_USER php bin/console doctrine:migration:migrate --no-interaction --allow-no-migration

echo "**** 7/9 - Refresh cached values ****"
cd /app/public && \
$RUN_AS_USER php bin/console app:refresh-cached-values

echo "**** 8/9 - Create API keys ****"
cd /app/public && \
$RUN_AS_USER php bin/console lexik:jwt:generate-keypair --skip-if-exists

echo "**** 9/9 - Setup complete, starting the server and the workers. ****"
exec $RUN_AS_USER supervisord -c /app/public/docker/supervisord.conf
