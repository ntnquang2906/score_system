#!/usr/bin/env bash
# Áp các thiết lập bảo mật của realm-score.json lên Keycloak ĐANG CHẠY (realm JSON chỉ được import ở lần chạy đầu):
#   - chính sách mật khẩu: tối thiểu 8 ký tự, không trùng tên đăng nhập/email
#   - xoá client score-dev-cli (cho phép đăng nhập bằng mật khẩu qua API)
#   - xoá các tài khoản thử dùng chung mật khẩu Dev@12345: editor, viewer, unit.uet, gv.test
# Cách dùng: bash ops/keycloak-harden.sh   (hỏi xác nhận trước khi xoá)
set -euo pipefail

cd "$(dirname "$0")/.."
P=${P:-score}
REALM=score
TEST_USERS="editor viewer unit.uet gv.test"
KCPW=$(grep -E '^KEYCLOAK_ADMIN_PASSWORD=' .env | cut -d= -f2-)

kc() {
    docker compose -p "$P" exec -T -e KCPW="$KCPW" keycloak bash -c \
        '/opt/keycloak/bin/kcadm.sh config credentials --server http://localhost:8080/auth --realm master --user admin --password "$KCPW" >/dev/null && /opt/keycloak/bin/kcadm.sh "$@"' kcadm "$@"
}

echo "Tài khoản thử đang có:"
for u in $TEST_USERS; do
    kc get users -r "$REALM" -q "username=$u" -q exact=true --fields username
done
echo "Client score-dev-cli:"
kc get clients -r "$REALM" -q clientId=score-dev-cli --fields id,clientId

read -r -p "Đặt chính sách mật khẩu, xoá client và các tài khoản thử ở trên? Gõ DONGY để tiếp tục: " answer
[ "$answer" = "DONGY" ] || { echo "Đã huỷ."; exit 1; }

kc update "realms/$REALM" -s 'passwordPolicy=length(8) and notUsername(undefined) and notEmail(undefined)'
echo "Đã đặt chính sách mật khẩu"

for id in $(kc get clients -r "$REALM" -q clientId=score-dev-cli --fields id --format csv --noquotes); do
    kc delete "clients/$id" -r "$REALM" && echo "Đã xoá client score-dev-cli"
done

for u in $TEST_USERS; do
    for id in $(kc get users -r "$REALM" -q "username=$u" -q exact=true --fields id --format csv --noquotes); do
        kc delete "users/$id" -r "$REALM" && echo "Đã xoá tài khoản $u"
    done
done
