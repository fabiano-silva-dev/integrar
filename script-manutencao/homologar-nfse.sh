#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
if [[ "${APP_ENV:-}" != testing || "${DB_DATABASE:-}" != *_test ]]; then
    echo 'A homologação exige APP_ENV=testing e banco exclusivo terminado em _test.' >&2
    exit 1
fi
if [[ -f bootstrap/cache/config.php ]]; then
    echo 'Use uma cópia de testes sem cache de configuração de outro ambiente.' >&2
    exit 1
fi
export APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
[[ -f .env ]] || cp .env.example .env
composer install --no-interaction --prefer-dist --no-progress
npm ci
npm run build
python3 -m pip install -r scripts/requirements.txt --break-system-packages
php artisan migrate --path=database/migrations/2025_07_06_220835_create_empresas_table.php --force
php artisan migrate --force
mkdir -p storage/framework/testing
CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php artisan test --log-junit=storage/framework/testing/nfse-php.xml
node --test tests/browser/nfse-moeda.test.cjs
npm --prefix scripts/automacao-fiscal/runner ci
npm --prefix scripts/automacao-fiscal/runner run typecheck
npm --prefix scripts/automacao-fiscal/runner run lint
npm --prefix scripts/automacao-fiscal/runner test
npm --prefix scripts/automacao-fiscal/runner run build
(cd scripts/automacao-fiscal/runner && npx playwright install --with-deps chromium && npm run test:nfse-web)
php artisan nfse:instalar-recursos
php artisan nfse:instalar-recursos --verificar
php tests/browser/preparar-nfse.php
APP_ENV=homologacao php artisan serve --no-reload --host=127.0.0.1 --port=8093 > storage/logs/nfse-browser-server.log 2>&1 &
nfse_server_pid=$!
trap 'kill "$nfse_server_pid" 2>/dev/null || true' EXIT
node tests/browser/nfse.mjs

node tests/browser/central-nfse.mjs
