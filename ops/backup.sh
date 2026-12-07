#!/usr/bin/env bash
# Sao lưu CSDL (score, keycloak), tệp minh chứng (volume s3data) và cấu hình.
# Cách dùng (chạy được từ bất kỳ đâu, kể cả cron):
#   BACKUP_ROOT=$HOME/backups/score bash ops/backup.sh
# Biến tuỳ chọn:
#   P=score            tên project Compose (xem: docker compose ls)
#   KEEP_DAYS=7        xoá bản sao lưu cũ hơn số ngày này (0 = không xoá)
#   OFFSITE=user@host:/duong/dan   chép thêm bản sao lưu sang máy khác bằng rsync
# Trong lúc chép, nginx, queue và seaweedfs tạm dừng (vài chục giây). Script lỗi giữa chừng vẫn tự bật lại.
set -euo pipefail

cd "$(dirname "$0")/.."
P=${P:-score}
: "${BACKUP_ROOT:?Đặt BACKUP_ROOT, vd BACKUP_ROOT=\$HOME/backups/score}"
KEEP_DAYS=${KEEP_DAYS:-7}
dc() { docker compose -p "$P" "$@"; }

BK="$BACKUP_ROOT/backup_$(date +%Y%m%d_%H%M%S)"
mkdir -p "$BK/config"
chmod 700 "$BACKUP_ROOT" "$BK"

restart_services() { dc start seaweedfs queue nginx >/dev/null 2>&1 || true; }
trap restart_services EXIT

dc stop nginx queue
dc exec -T postgres pg_dump -U score -Fc score > "$BK/score.dump"
dc exec -T postgres pg_dump -U score -Fc keycloak > "$BK/keycloak.dump"
dc exec -T postgres sh -c 'for t in $(psql -U score -d score -Atc "select tablename from pg_tables where schemaname = current_schema order by 1"); do echo "$t $(psql -U score -d score -Atc "select count(*) from $t")"; done' > "$BK/rowcounts.txt"

dc stop seaweedfs
docker run --rm -v "${P}_s3data:/data:ro" -v "$BK:/backup" postgres:17-alpine \
    sh -c "tar -C /data -cf /backup/s3data.tar . && chown $(id -u):$(id -g) /backup/s3data.tar"
restart_services
trap - EXIT

cp .env "$BK/config/root.env"
cp backend/.env "$BK/config/backend.env"
cp docker/seaweedfs/s3.json "$BK/config/"
{ git rev-parse HEAD 2>/dev/null || echo "khong phai git checkout"; dc images; } > "$BK/release_state.txt"
chmod -R go-rwx "$BK"
(cd "$BK" && find . -type f ! -name SHA256SUMS -exec sha256sum {} + > SHA256SUMS)

if [ -n "${OFFSITE:-}" ]; then
    rsync -a "$BK" "$OFFSITE/"
fi

# Xoá bản sao lưu cũ (chỉ thư mục backup_* nằm ngay trong BACKUP_ROOT)
if [ "$KEEP_DAYS" -gt 0 ]; then
    find "$BACKUP_ROOT" -mindepth 1 -maxdepth 1 -type d -name 'backup_*' -mtime +"$KEEP_DAYS" -exec rm -rf -- {} +
fi

echo "$BK"
