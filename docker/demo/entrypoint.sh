#!/bin/sh
# Starts a throwaway demo install. The database is rebuilt on every start,
# matching the in-memory mail server, which also starts empty.
set -eu
cd /app

if ! grep -q '^APP_KEY=base64:' .env; then
    php artisan key:generate --force --no-interaction >/dev/null
fi

echo "Waiting for the database..."
until php -r 'try { new PDO("mysql:host=".getenv("DB_HOST").";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD")); } catch (Throwable $e) { exit(1); }' 2>/dev/null; do
    sleep 2
done

php artisan migrate:fresh --force --no-interaction
php artisan tinker --execute '
    App\Models\User::create([
        "name" => getenv("NEXUS_DEMO_OWNER_NAME"),
        "email" => getenv("NEXUS_DEMO_OWNER_EMAIL"),
        "password" => getenv("NEXUS_DEMO_OWNER_PASSWORD"),
    ]);'

exec php artisan serve --host=0.0.0.0 --port=8000 --no-reload
