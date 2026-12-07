#!/usr/bin/env bash
# Đổi đồng bộ mọi mật khẩu/khoá đang dùng giá trị phát triển (C-5, S-08). Chạy trên máy đang chạy stack:
#   bash ops/rotate-secrets.sh
# Đổi:
#   1. mật khẩu role PostgreSQL "score" (owner, Keycloak cũng dùng)  -> .env POSTGRES_PASSWORD, backend/.env DB_OWNER_PASSWORD
#   2. mật khẩu role PostgreSQL "score_app" (API)                    -> backend/.env DB_PASSWORD
#   3. khoá S3 của SeaweedFS                                         -> docker/seaweedfs/s3.json, backend/.env AWS_*
#   4. khoá client Keycloak score-backend (trang quản lý tài khoản)  -> .env KEYCLOAK_API_CLIENT_SECRET
#   5. mật khẩu tài khoản quản trị Keycloak (realm master, "admin")  -> .env KEYCLOAK_ADMIN_PASSWORD
# rồi tạo lại app, queue, keycloak, seaweedfs và kiểm tra. Bản sao các tệp cấu hình cũ được lưu NGOÀI repo,
# ở $BACKUP_ROOT/rotated_<thời điểm>/ (mặc định ~/backups/score).
# Nên chạy ops/backup.sh ngay trước. Mất kết nối vài chục giây.
set -euo pipefail

cd "$(dirname "$0")/.."
P=${P:-score}
dc() { docker compose -p "$P" "$@"; }
gen() { openssl rand -hex "${1:-24}"; }

ENV=.env
BENV=backend/.env
S3=docker/seaweedfs/s3.json
for f in "$ENV" "$BENV" "$S3"; do [ -f "$f" ] || { echo "Thiếu $f"; exit 1; }; done

get() { grep -E "^$1=" "$2" | tail -1 | cut -d= -f2-; }
# Ghi KEY=VALUE (VALUE chỉ gồm chữ số hex nên an toàn với sed); chưa có thì thêm vào cuối tệp
put() {
    if grep -qE "^$1=" "$3"; then sed -i "s|^$1=.*|$1=$2|" "$3"; else printf '%s=%s\n' "$1" "$2" >> "$3"; fi
}

OLD_KC_ADMIN=$(get KEYCLOAK_ADMIN_PASSWORD "$ENV")
[ -n "$OLD_KC_ADMIN" ] || { echo "Không đọc được KEYCLOAK_ADMIN_PASSWORD trong $ENV"; exit 1; }

echo "Sẽ đổi: mật khẩu DB score và score_app, khoá S3, khoá client score-backend, mật khẩu admin Keycloak."
read -r -p "Đã chạy ops/backup.sh chưa và có muốn tiếp tục? Gõ DOIMATKHAU để tiếp tục: " answer
[ "$answer" = "DOIMATKHAU" ] || { echo "Đã huỷ."; exit 1; }

SAVE="${BACKUP_ROOT:-$HOME/backups/score}/rotated_$(date +%Y%m%d_%H%M%S)"
mkdir -p "$SAVE" && chmod 700 "$SAVE"
cp "$ENV" "$SAVE/root.env"; cp "$BENV" "$SAVE/backend.env"; cp "$S3" "$SAVE/s3.json"
chmod 600 "$SAVE"/*
echo "Đã lưu cấu hình cũ vào $SAVE (xoá thư mục này sau khi mọi thứ chạy ổn)"

OWNER_PW=$(gen); APP_PW=$(gen); S3_KEY=$(gen 12); S3_SECRET=$(gen 32); KC_ADMIN_PW=$(gen)

kc() {
    dc exec -T -e KCPW="$OLD_KC_ADMIN" keycloak bash -c \
        '/opt/keycloak/bin/kcadm.sh config credentials --server http://localhost:8080/auth --realm master --user admin --password "$KCPW" >/dev/null 2>&1 && /opt/keycloak/bin/kcadm.sh "$@"' kcadm "$@"
}

# --- Keycloak (làm trước khi đổi mật khẩu DB, lúc Keycloak còn chạy với cấu hình cũ) ---
CID=$(kc get clients -r score -q clientId=score-backend --fields id --format csv --noquotes | head -1)
[ -n "$CID" ] || { echo "Không tìm thấy client score-backend"; exit 1; }
KC_CLIENT_SECRET=$(gen)
kc update "clients/$CID" -r score -s "secret=$KC_CLIENT_SECRET"
put KEYCLOAK_API_CLIENT_SECRET "$KC_CLIENT_SECRET" "$ENV"
kc set-password -r master --username admin --new-password "$KC_ADMIN_PW"
put KEYCLOAK_ADMIN_PASSWORD "$KC_ADMIN_PW" "$ENV"
echo "1/4 Keycloak: đã đổi khoá client score-backend và mật khẩu admin"

# --- PostgreSQL ---
dc exec -T postgres psql -U score -d postgres -v ON_ERROR_STOP=1 -q \
    -c "ALTER ROLE score_app PASSWORD '$APP_PW'" -c "ALTER ROLE score PASSWORD '$OWNER_PW'"
put POSTGRES_PASSWORD "$OWNER_PW" "$ENV"
put DB_OWNER_PASSWORD "$OWNER_PW" "$BENV"
put DB_PASSWORD "$APP_PW" "$BENV"
echo "2/4 PostgreSQL: đã đổi mật khẩu role score và score_app"

# --- SeaweedFS ---
cat > "$S3" <<JSON
{
  "identities": [
    {
      "name": "score-app",
      "credentials": [{ "accessKey": "$S3_KEY", "secretKey": "$S3_SECRET" }],
      "actions": ["Admin", "Read", "Write", "List", "Tagging"]
    }
  ]
}
JSON
chmod 600 "$S3"
put AWS_ACCESS_KEY_ID "$S3_KEY" "$BENV"
put AWS_SECRET_ACCESS_KEY "$S3_SECRET" "$BENV"
echo "3/4 S3: đã đổi khoá"

# --- Nạp cấu hình mới ---
dc up -d --no-build --no-deps --force-recreate seaweedfs keycloak app queue
dc restart nginx

echo "4/4 Kiểm tra (dịch vụ vừa khởi động lại, mỗi mục thử lại tối đa 90 giây)..."
# check <tên> <lệnh...>: thử lại tới khi lệnh thành công hoặc hết 90 giây
ok=1
check() {
    local name=$1; shift
    for _ in $(seq 1 30); do
        if "$@" >/dev/null 2>&1; then echo "  $name: đạt"; return; fi
        sleep 3
    done
    echo "  $name: KHÔNG ĐẠT"; ok=0
}
api_ok() { curl -fsS -o /dev/null "http://127.0.0.1:${NGINX_PORT:-6868}/api/v1/health"; }
s3_ok() {
    dc exec -T app php artisan tinker --execute 'Storage::disk("s3")->put("rotate-check.txt", "ok"); echo Storage::disk("s3")->get("rotate-check.txt") === "ok" ? "S3_OK" : "S3_FAIL"; Storage::disk("s3")->delete("rotate-check.txt");' 2>/dev/null | grep -q S3_OK
}
kc_ok() {
    dc exec -T app php artisan tinker --execute 'Cache::forget("keycloak-admin-token:score-backend"); try { app(App\Auth\KeycloakAdmin::class)->roleMemberIds("admin"); echo "KC_OK"; } catch (Throwable $e) { echo "KC_FAIL"; }' 2>/dev/null | grep -q KC_OK
}
check "API + DB" api_ok
check "S3" s3_ok
check "Keycloak (trang Tài khoản)" kc_ok

if [ "$ok" = 1 ]; then
    echo "Xong. Mật khẩu admin Keycloak mới nằm trong .env (KEYCLOAK_ADMIN_PASSWORD)."
    echo "Chạy ngay ops/backup.sh để bản sao lưu có cấu hình mới; xoá $SAVE khi đã ổn."
else
    echo "Có mục không đạt. Cấu hình cũ nằm ở $SAVE; xem docker compose logs app keycloak seaweedfs."
    exit 1
fi
