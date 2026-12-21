#!/usr/bin/env bash
# Uso na raiz do IntegraExpert: bash testar.sh [nfse|fila|onboarding|FiltroPHPUnit]
set -Eeuo pipefail
cd -- "$(dirname -- "$0")"
case "${1:-}" in
  -h|--help) echo 'Uso: bash testar.sh [nfse|fila|onboarding|FiltroPHPUnit]'; exit 0 ;;
  nfse) filtro=Nfse ;;
  fila) filtro=NfseFilaProcessamento ;;
  onboarding) filtro=NfseOnboarding ;;
  *) filtro=${1:-} ;;
esac
[[ $# -le 1 && -f artisan && -f docker-compose.yml && -f phpunit.xml ]] || {
  echo 'Execute na raiz do IntegraExpert com no máximo um filtro.' >&2; exit 2;
}
for programa in docker git tar; do
  command -v "$programa" >/dev/null || { echo "Falta instalar $programa." >&2; exit 1; }
done
docker compose version >/dev/null
git rev-parse --is-inside-work-tree >/dev/null
app() { docker compose exec -T app "$@"; }
echo '[1/4] Preparando o Docker local'
if [[ -z $(docker compose ps -q --status running app) ]]; then
  docker compose up -d app
fi
container=$(docker compose ps -q --status running app)
[[ -n "$container" ]] || { echo 'O serviço app não iniciou.' >&2; exit 1; }
rede=$(docker inspect -f '{{range $name, $_ := .NetworkSettings.Networks}}{{println $name}}{{end}}' "$container" | head -n1)
[[ -n "$rede" && "$rede" != host && "$rede" != bridge && "$rede" != none ]] || {
  echo 'A rede privada do Docker Compose não foi encontrada.' >&2; exit 1;
}
echo '[2/4] Compilando o frontend em public/build'
app bash -ec '
  if [[ ! -x node_modules/.bin/vite || package-lock.json -nt node_modules/.package-lock.json ]]; then
    npm ci
  fi
  npm run build
'
echo '[3/4] Preparando cópia do código e banco MySQL 8 descartável'
pasta=$(app mktemp -d /tmp/integra-test.XXXXXXXXXX)
[[ "$pasta" =~ ^/tmp/integra-test\.[a-zA-Z0-9]+$ ]] || exit 1
banco=''
limpar() {
  status=$?
  trap - EXIT
  if [[ -n "$banco" ]]; then
    docker rm -fv "$banco" >/dev/null || echo "Confira o container $banco." >&2
  fi
  docker exec "$container" rm -rf -- "$pasta" || echo "Confira a pasta $pasta." >&2
  exit "$status"
}
trap limpar EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
# Inclui alterações locais e arquivos novos, omite segredos e caches.
git ls-files -co --exclude-standard -z | while IFS= read -r -d '' arquivo; do
  case "$arquivo" in
    .env.example) ;;
    .env*|bootstrap/cache/*|public/hot|public/build/*|vendor/*|node_modules/*|storage/*) continue ;;
  esac
  if [[ -f "$arquivo" && ! -L "$arquivo" ]]; then printf '%s\0' "$arquivo"; fi
done | tar --null -T - -cf - | app tar -xf - -C "$pasta"
nome="integra-test-${pasta##*.}"
nome=${nome,,}
senha=$(app php -r 'echo bin2hex(random_bytes(20));')
[[ "$senha" =~ ^[a-f0-9]{40}$ ]] || exit 1
banco=$(docker run -d --name "$nome" --network "$rede" -e MYSQL_RANDOM_ROOT_PASSWORD=yes \
  -e MYSQL_DATABASE=integrar_test -e MYSQL_USER=testador -e MYSQL_PASSWORD="$senha" mysql:8.0)
app env APP_ENV=testing DB_HOST="$nome" DB_PORT=3306 DB_USERNAME=testador DB_PASSWORD="$senha" \
  MYSQL_DATABASE=integrar_test CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync \
  MAIL_MAILER=array COMPOSER_ALLOW_SUPERUSER=1 bash -se -- "$pasta" "$filtro" <<'APP'
set -euo pipefail
cd "$1"
mkdir -p bootstrap/cache storage/{app/{private,public},framework/{cache/data,sessions,testing,views},logs}
cp .env.example .env
cp -r /var/www/html/public/build public/
export APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
export DB_CONNECTION=sqlite DB_DATABASE=:memory:
composer install --prefer-dist --no-progress --no-interaction
php -r '
    foreach (["pdo_mysql","pdo_sqlite"] as $ext) {
        if (!extension_loaded($ext)) { fwrite(STDERR,"Extensão ausente: $ext\n"); exit(1); }
    }
    for ($i=0; $i<90; $i++) {
        try {
            $db = new PDO("mysql:host=".getenv("DB_HOST").";dbname=integrar_test", "testador", getenv("DB_PASSWORD"));
            if ($db->query("SELECT DATABASE()")->fetchColumn() === "integrar_test") exit(0);
        } catch (PDOException $e) {}
        sleep(1);
    }
    fwrite(STDERR,"MySQL de testes indisponível após 90 segundos.\n"); exit(1);
'
(
  export DB_CONNECTION=mysql DB_DATABASE=integrar_test
  php artisan migrate --path=database/migrations/2025_07_06_220835_create_empresas_table.php --force
  php artisan migrate --force
)
echo '[4/4] Executando testes JavaScript e PHP'
resultado=0
node --test tests/browser/nfse-moeda.test.cjs || resultado=1
args=()
if [[ -n "$2" ]]; then args+=("--filter=$2"); fi
php artisan test "${args[@]}" --fail-on-empty-test-suite || resultado=1
exit "$resultado"
APP
echo 'Build e testes selecionados concluídos com sucesso.'
