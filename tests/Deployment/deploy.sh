#!/usr/bin/env bash
# Control-flow tests with a fake Docker CLI; never touch real containers/data.
set -Eeuo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
repository=$PWD
test_root=$(mktemp -d)
trap 'rm -rf -- "$test_root"' EXIT
mkdir -p "$test_root/tools"
cat > "$test_root/tools/docker" <<'DOCKER'
#!/usr/bin/env bash
set -eu
printf '%s\n' "$*" >> "$FAKE_DOCKER_LOG"
if [[ "$1" == volume && "$2" == inspect ]]; then
    [[ "${FAKE_VOLUME_EXISTS:-0}" == 1 ]]
    exit
fi
if [[ " $* " == *" build "* && "${FAKE_FAIL:-}" == build ]]; then exit 21; fi
if [[ " $* " == *'exec pg_dump '* ]]; then
    [[ "${FAKE_FAIL:-}" != backup ]] || exit 22
    echo 'fake dump data'
fi
if [[ " $* " == *'pg_restore --list'* ]]; then cat > /dev/null; fi
if [[ " $* " == *' run --rm --no-deps migrate '* && "${FAKE_FAIL:-}" == migrate ]]; then exit 23; fi
DOCKER
chmod +x "$test_root/tools/docker"
export PATH="$test_root/tools:$PATH"
export PROD_PROJECT_NAME=deployment-script-test

new_case() {
    case_root="$test_root/$1"
    mkdir -p "$case_root/bin"
    cp "$repository"/bin/{deploy,backup,production-common.sh} "$case_root/bin/"
    cp "$repository"/{.env.prod.example,compose.yaml,compose.production.yaml} "$case_root/"
    export PROD_ENV_FILE="$case_root/.env.prod.local"
    export FAKE_DOCKER_LOG="$case_root/docker.log"
    export FAKE_VOLUME_EXISTS=0 FAKE_FAIL=
    output="$case_root/output.log"
}

deploy() { bash "$case_root/bin/deploy" "$@" > "$output" 2>&1; }
expect_failure() {
    if deploy "$@"; then echo 'Expected deployment failure.' >&2; exit 1; fi
}
assert_no_command() {
    if awk -v needle="$1" 'index($0, needle) { found=1 } END { exit !found }' "$FAKE_DOCKER_LOG"; then
        echo "Unexpected Docker command: $1" >&2
        exit 1
    fi
}
line_of() { awk -v needle="$1" 'index($0, needle) { print NR; exit }' "$FAKE_DOCKER_LOG"; }

new_case install
deploy --init
[[ $(stat -c '%a' "$PROD_ENV_FILE") == 600 ]]
app_secret=$(sed -n 's/^APP_SECRET=//p' "$PROD_ENV_FILE")
db_password=$(sed -n 's/^POSTGRES_PASSWORD=//p' "$PROD_ENV_FILE")
[[ "$app_secret" =~ ^[0-9a-f]{64}$ && "$db_password" =~ ^[0-9a-f]{64}$ ]]
[[ "$app_secret" != "$db_password" ]]
! sed -n '/__GENERATE_/p' "$PROD_ENV_FILE" | read -r
assert_no_command ' build '
echo 'PASS: --init creates private random secrets without launching services'

deploy
[[ $(line_of ' build ') -lt $(line_of ' stop ') ]]
[[ $(line_of ' stop ') -lt $(line_of 'exec pg_dump ') ]]
[[ $(line_of 'exec pg_dump ') -lt $(line_of 'pg_restore --list') ]]
[[ $(line_of 'pg_restore --list') -lt $(line_of ' run --rm --no-deps migrate') ]]
[[ $(line_of ' run --rm --no-deps migrate') -lt $(line_of ' --force-recreate ') ]]
[[ $(find "$case_root/.deploy" -name '*.dump' | wc -l) == 1 ]]
assert_no_command ' down'
assert_no_command ' prune'
echo 'PASS: build, stop writers, backup, validate archive, migrate, start in order'

before=$(sha256sum "$PROD_ENV_FILE")
deploy
[[ "$before" == "$(sha256sum "$PROD_ENV_FILE")" ]]
[[ $(find "$case_root/.deploy" -name '*.dump' | wc -l) == 2 ]]
echo 'PASS: repeated deployment preserves secrets and creates another backup'

new_case build-failure
deploy --init
export FAKE_FAIL=build
expect_failure
assert_no_command ' stop '
assert_no_command ' run --rm --no-deps migrate'
echo 'PASS: failed build leaves the running app untouched'

new_case backup-failure
deploy --init
export FAKE_FAIL=backup
expect_failure
assert_no_command ' run --rm --no-deps migrate'
assert_no_command ' --force-recreate '
[[ $(find "$case_root/.deploy" -name '*.dump' | wc -l) == 0 ]]
echo 'PASS: failed backup prevents migrations and removes its partial archive'

new_case migration-failure
deploy --init
export FAKE_FAIL=migrate
expect_failure
assert_no_command ' --force-recreate '
[[ $(find "$case_root/.deploy" -name '*.dump' | wc -l) == 1 ]]
echo 'PASS: failed migration preserves backup and prevents new app startup'

new_case lost-secrets
export FAKE_VOLUME_EXISTS=1
expect_failure --init
[[ ! -e "$PROD_ENV_FILE" ]]
assert_no_command ' build '
echo 'PASS: missing secrets for an existing DB cannot be regenerated'

new_case concurrent-deploy
deploy --init
exec 8> "$case_root/.deploy/$PROD_PROJECT_NAME/deploy.lock"
flock -n 8
expect_failure
assert_no_command ' build '
flock -u 8
exec 8>&-
echo 'PASS: concurrent deployment is rejected'
