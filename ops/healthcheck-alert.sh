#!/usr/bin/env bash
# Phát hiện sự cố và báo động (S-31). Chạy bằng cron mỗi 5 phút:
#   */5 * * * * bash /duong/dan/score_system/ops/healthcheck-alert.sh >> $HOME/backups/score/alert.log 2>&1
# Kiểm tra: container dừng hoặc unhealthy, API health qua domain và qua cổng nội bộ, đĩa gần đầy.
# Kênh báo (đặt trong ops/alert.env, tệp này không nằm trong git):
#   ALERT_TELEGRAM_TOKEN=<bot token>  ALERT_TELEGRAM_CHAT=<chat id>   -> gửi Telegram
#   ALERT_WEBHOOK=<url>                                                -> POST {"text": "..."} (Slack, Google Chat, Mattermost)
# Không đặt kênh nào thì chỉ ghi ra log. Mỗi sự cố chỉ báo 1 lần, khi hết sự cố báo thêm 1 lần.
set -uo pipefail

cd "$(dirname "$0")/.." || exit 1
P=${P:-score}
[ -f ops/alert.env ] && . ops/alert.env
PUBLIC_URL=${PUBLIC_URL:-https://scoring.datasphere.id.vn}
LOCAL_URL=${LOCAL_URL:-http://127.0.0.1:6868}
DISK_LIMIT=${DISK_LIMIT:-90}
SERVICES=${SERVICES:-"nginx app queue evidence-ai postgres redis seaweedfs keycloak"}
STATE=${STATE_FILE:-$HOME/.cache/score-alert.state}
mkdir -p "$(dirname "$STATE")"

# Đang sao lưu/khôi phục (dịch vụ tạm dừng có chủ ý): bỏ qua lượt kiểm tra này
if pgrep -f 'ops/(backup|restore|rotate-secrets)\.sh' >/dev/null; then
    exit 0
fi

problems=()
for s in $SERVICES; do
    st=$(docker inspect -f '{{.State.Status}} {{if .State.Health}}{{.State.Health.Status}}{{end}}' "${P}-${s}-1" 2>/dev/null) || st="không tồn tại"
    case "$st" in
        "running "|"running healthy"|"running starting") ;;
        *) problems+=("container $s: $st") ;;
    esac
done
curl -fsS -m 10 -o /dev/null "$PUBLIC_URL/api/v1/health" || problems+=("health qua domain $PUBLIC_URL lỗi")
curl -fsS -m 10 -o /dev/null "$LOCAL_URL/api/v1/health" || problems+=("health qua cổng nội bộ $LOCAL_URL lỗi")
used=$(df --output=pcent / | tail -1 | tr -dc '0-9')
[ "${used:-0}" -ge "$DISK_LIMIT" ] && problems+=("đĩa / đã dùng ${used}%")

send() {
    local text
    text="[score $(hostname)] $1"
    echo "$(date -u +%FT%TZ) $text"
    if [ -n "${ALERT_TELEGRAM_TOKEN:-}" ] && [ -n "${ALERT_TELEGRAM_CHAT:-}" ]; then
        curl -fsS -m 10 -o /dev/null "https://api.telegram.org/bot${ALERT_TELEGRAM_TOKEN}/sendMessage" \
            --data-urlencode "chat_id=${ALERT_TELEGRAM_CHAT}" --data-urlencode "text=$text" || echo "gửi Telegram lỗi"
    fi
    if [ -n "${ALERT_WEBHOOK:-}" ]; then
        python3 -c 'import json,sys; print(json.dumps({"text": sys.argv[1]}))' "$text" \
            | curl -fsS -m 10 -o /dev/null -H 'Content-Type: application/json' -d @- "$ALERT_WEBHOOK" || echo "gửi webhook lỗi"
    fi
}

now=$(printf '%s\n' "${problems[@]+"${problems[@]}"}" | sort)
before=$(cat "$STATE" 2>/dev/null || true)
if [ "$now" != "$before" ]; then
    if [ -n "$now" ]; then
        send "SỰ CỐ: $(echo "$now" | paste -sd ';' - | sed 's/;/; /g')"
    else
        send "Đã hết sự cố, hệ thống hoạt động bình thường."
    fi
    printf '%s' "$now" > "$STATE"
fi
