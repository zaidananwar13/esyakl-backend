#!/usr/bin/env bash
#
# E-Syakl — off-site copy to Google Drive via rclone crypt.
# Runs as `deploy` from /etc/cron.d/esyakl at 01:30, after db:backup (00:00).
#
#   - PostgreSQL dumps (AES-256-GCM encrypted .dump.enc) -> copied, kept 90 days.
#   - API & Admin uploaded files -> mirrored; deleted/replaced files moved to
#     deleted/<date>/ on Drive (kept 90 days).
#
set -Eeuo pipefail

API_BASE="/var/www/api.arabic-go.com"
ADMIN_BASE="/var/www/admin.arabic-go.com"
REMOTE="gdrive-crypt"
TODAY="$(date +%F)"

[[ -f "$API_BASE/deploy.env" ]] && source "$API_BASE/deploy.env"
HC="${HC_BACKUP_URL:-}"

ping_hc() { [[ -n "$HC" ]] && curl -fsS -m 10 --retry 3 "$HC$1" >/dev/null || true; }
trap 'ping_hc /fail; echo "$(date -Is) GAGAL"' ERR

ping_hc /start
echo "$(date -Is) mulai"

RCLONE=(rclone --config "$HOME/.config/rclone/rclone.conf" --transfers 4 --checkers 8 --retries 5 --low-level-retries 10 --stats-one-line --stats 0)

prune() {
    if "${RCLONE[@]}" lsf --dirs-only "$REMOTE:" | grep -qx "$1/"; then
        "${RCLONE[@]}" delete "$REMOTE:$1" --min-age 90d "${@:2}"
    fi
}

# 1. PostgreSQL encrypted dumps (newest 3 days).
if [[ -d "$API_BASE/shared/storage/app/backups" ]]; then
    "${RCLONE[@]}" copy "$API_BASE/shared/storage/app/backups" "$REMOTE:db" --max-age 72h
    prune db
fi

# 2. API storage & public uploads.
for sub in storage/app/private storage/app/public public/user-profile public/image public/userfiles public/media; do
    if [[ -d "$API_BASE/shared/$sub" ]]; then
        "${RCLONE[@]}" sync "$API_BASE/shared/$sub" "$REMOTE:files/api/$sub" --backup-dir "$REMOTE:deleted/$TODAY/api/$sub"
    fi
done

# 3. Admin shared uploads (includes project/ and media/).
if [[ -d "$ADMIN_BASE/shared/uploads" ]]; then
    "${RCLONE[@]}" sync "$ADMIN_BASE/shared/uploads" "$REMOTE:files/admin/uploads" --backup-dir "$REMOTE:deleted/$TODAY/admin/uploads"
fi

prune deleted --rmdirs

echo "$(date -Is) selesai"
ping_hc ""
