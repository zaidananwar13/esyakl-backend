#!/usr/bin/env bash
#
# E-Syakl Backend (Laravel 13 + PHP 8.4 + PostgreSQL) — zero-downtime deploy & rollback.
#
#   bash /var/www/api.arabic-go.com/current/deploy/deploy-api.sh main
#   bash /var/www/api.arabic-go.com/current/deploy/deploy-api.sh --rollback
#
# Layout:
#   /var/www/api.arabic-go.com/releases/<YYYYmmdd-HHMMSS>/
#   /var/www/api.arabic-go.com/shared/{.env,config/session.php,storage,public/{user-profile,image,userfiles,...}}
#   /var/www/api.arabic-go.com/current -> releases/<aktif>
#   /var/www/api.arabic-go.com/deploy.env (REPO_URL=...)
#
# PENTING: Skrip ini TIDAK menjalankan `php artisan migrate` (skema migrasi repo
# belum direkonsiliasi dengan tabel DB produksi).
{
set -Eeuo pipefail

BASE="${API_BASE:-/var/www/api.arabic-go.com}"
KEEP="${API_KEEP_RELEASES:-5}"
PHP_BIN="${API_PHP_BIN:-php8.4}"
PHP_FPM="${API_PHP_FPM:-php8.4-fpm}"
HEALTH_HOST="${API_HEALTH_HOST:-api.arabic-go.com}"

log() { printf '\n\033[1;33m==> %s\033[0m\n' "$*"; }
warn() { printf '\033[1;31m!!  %s\033[0m\n' "$*" >&2; }
die() { warn "$*"; exit 1; }

[[ "$(id -un)" == "deploy" ]] || die "Jalankan sebagai user deploy:  sudo -iu deploy"
[[ -f "$BASE/deploy.env" ]] && source "$BASE/deploy.env"

exec 9>"$BASE/.deploy.lock"
flock -n 9 || die "Deploy lain sedang berjalan."

switch_to() {
    ln -sfn "$1" "$BASE/current.tmp"
    mv -Tf "$BASE/current.tmp" "$BASE/current"
}
reload_php() { sudo -n /usr/bin/systemctl reload "$PHP_FPM"; }
signal_workers() {
    if [[ -f "$BASE/current/artisan" ]]; then
        "$PHP_BIN" "$BASE/current/artisan" queue:restart >/dev/null 2>&1 || true
    fi
}
healthy() {
    local i
    for i in 1 2 3 4 5; do
        if curl -fsS --max-time 10 --resolve "${HEALTH_HOST}:443:127.0.0.1" "https://${HEALTH_HOST}/up" >/dev/null 2>&1 \
            || curl -fsS --max-time 10 -H "Host: $HEALTH_HOST" "http://127.0.0.1/up" >/dev/null 2>&1; then
            return 0
        fi
        sleep 2
    done
    return 1
}
ping_hc() { [[ -n "${HC_DEPLOY_URL:-}" ]] && curl -fsS -m 10 --retry 3 "$HC_DEPLOY_URL$1" >/dev/null || true; }

# --- Rollback ---------------------------------------------------------------
if [[ "${1:-}" == "--rollback" ]]; then
    current="$(readlink -f "$BASE/current")"
    previous="$(find "$BASE/releases" -mindepth 1 -maxdepth 1 -type d | sort | grep -B1 -xF "$current" | head -n1)"
    [[ -n "$previous" && "$previous" != "$current" ]] || die "Tidak ada rilis sebelum $(basename "$current")."

    log "Rollback API: $(basename "$current") -> $(basename "$previous")"
    switch_to "$previous"
    reload_php
    signal_workers
    healthy || warn "/up masih gagal setelah rollback — cek $BASE/shared/storage/logs/."
    exit 0
fi

# --- 1. Preflight -------------------------------------------------------------
BRANCH="${1:-}"
[[ -n "$BRANCH" ]] || die "Pemakaian: deploy-api.sh <branch> | --rollback"
: "${REPO_URL:?Isi REPO_URL di $BASE/deploy.env}"

ENV_FILE="$BASE/shared/.env"
SESSION_FILE="$BASE/shared/config/session.php"
[[ -f "$ENV_FILE" ]] || die "$ENV_FILE belum ada."
[[ -f "$SESSION_FILE" ]] || die "$SESSION_FILE belum ada (config/session.php ada di .gitignore)."
[[ -d "$BASE/shared/storage" ]] || die "$BASE/shared/storage belum ada."
grep -Eq '^APP_ENV=production\s*$' "$ENV_FILE" || die "APP_ENV di .env harus production."
grep -Eq '^APP_KEY=.+' "$ENV_FILE" || die "APP_KEY di .env masih kosong."
grep -Eiq '^APP_DEBUG=(true|1)\s*$' "$ENV_FILE" && die "APP_DEBUG=true di .env — matikan dulu."

PREVIOUS="$(readlink -f "$BASE/current" 2>/dev/null || true)"
RELEASE="$BASE/releases/$(date +%Y%m%d-%H%M%S)"
PHASE="build"

on_error() {
    local status=$?
    if [[ "$PHASE" == "build" ]]; then
        warn "Deploy API gagal sebelum switch — rilis lama tetap jalan, folder rilis baru dihapus."
        rm -rf "$RELEASE"
    else
        warn "Deploy API gagal sesudah switch — jalankan: deploy-api.sh --rollback"
    fi
    ping_hc /fail
    exit "$status"
}
trap on_error ERR

ping_hc /start

# --- 2. Code & shared symlinks ------------------------------------------------
log "Clone $BRANCH -> $(basename "$RELEASE")"
git clone --quiet --depth 1 --branch "$BRANCH" "$REPO_URL" "$RELEASE"
cd "$RELEASE"
log "Commit $(git log -1 --format='%h %s')"

rm -rf storage
ln -s "$BASE/shared/storage" storage
ln -sfn "$ENV_FILE" .env
ln -sfn "$SESSION_FILE" config/session.php

for dir in user-profile image userfiles media project_user; do
    if [[ -d "$BASE/shared/public/$dir" ]]; then
        rm -rf "public/$dir"
        ln -s "$BASE/shared/public/$dir" "public/$dir"
    fi
done

# --- 3. Dependencies ----------------------------------------------------------
log "composer install ($PHP_BIN)"
"$PHP_BIN" "$(command -v composer)" install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress

# --- 4. Caches ----------------------------------------------------------------
log "storage:link + optimize"
"$PHP_BIN" artisan storage:link --force >/dev/null 2>&1 || true
"$PHP_BIN" artisan optimize
"$PHP_BIN" artisan about --only=environment >/dev/null

# --- 5. Backup database sebelum switch ---------------------------------------
if grep -Eq '^BACKUP_ENCRYPTION_KEY=.+' "$ENV_FILE"; then
    log "Backup PostgreSQL (db:backup)"
    "$PHP_BIN" artisan db:backup
else
    warn "BACKUP_ENCRYPTION_KEY kosong — lewati db:backup otomatis."
fi

# --- 6. Switch atomik ---------------------------------------------------------
PHASE="switch"
log "Pindah ke rilis baru"
switch_to "$RELEASE"
reload_php
signal_workers

# --- 7. Health check ----------------------------------------------------------
if ! healthy; then
    warn "/up gagal di rilis baru."
    if [[ -n "$PREVIOUS" && -d "$PREVIOUS" ]]; then
        warn "Kembali otomatis ke $(basename "$PREVIOUS")."
        switch_to "$PREVIOUS"
        reload_php
        signal_workers
    fi
    trap - ERR
    ping_hc /fail
    die "Deploy dibatalkan. Rilis gagal disimpan di $RELEASE untuk diperiksa."
fi

# --- 8. Bersihkan rilis lama --------------------------------------------------
trap - ERR
current_name="$(basename "$(readlink -f "$BASE/current")")"
find "$BASE/releases" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort | head -n -"$KEEP" |
    { grep -vxF "$current_name" || true; } | while read -r old; do rm -rf "${BASE:?}/releases/$old"; done

ping_hc ""
log "Deploy API ($BRANCH) selesai: $(git -C "$BASE/current" log -1 --format='%h %s')"
exit 0
}
