#!/usr/bin/env bash
# KHÔI PHỤC ĐÈ lên stack đang chạy từ 1 bản sao lưu. Mất mọi dữ liệu phát sinh sau bản sao lưu.
# Chỉ chạy khi người phụ trách đã quyết định và đã báo dừng dịch vụ. Chạy restore-verify.sh với bản này trước.
# Cách dùng: BK=<thư mục bản sao lưu> bash ops/restore.sh
# CSDL cũ được đổi tên thành <db>_before_<thời điểm>, tệp cũ được đóng gói thành s3data.before_<thời điểm>.tar
# trong thư mục bản sao lưu, để còn đường quay lại. Chỉ xoá chúng sau khi đã nghiệm thu.
set -euo pipefail

cd "$(dirname "$0")/.."
: "${BK:?Đặt BK=<thư mục bản sao lưu>}"
P=${P:-score}
dc() { docker compose -p "$P" "$@"; }

read -r -p "Khôi phục đè project '$P' từ $BK? Gõ KHOIPHUC để tiếp tục: " answer
[ "$answer" = "KHOIPHUC" ] || { echo "Đã huỷ."; exit 1; }

TS=$(date +%Y%m%d_%H%M%S)
dc stop nginx app queue keycloak
for DB in score keycloak; do
    dc exec -T postgres psql -U score -d postgres -v ON_ERROR_STOP=1 -c "ALTER DATABASE $DB RENAME TO ${DB}_before_$TS"
    dc exec -T postgres createdb -U score "$DB"
    dc exec -T postgres pg_restore -U score -d "$DB" --exit-on-error < "$BK/$DB.dump"
done

dc stop seaweedfs
docker run --rm -v "${P}_s3data:/data" -v "$BK:/backup" postgres:17-alpine sh -c \
    "tar -C /data -cf /backup/s3data.before_$TS.tar . && find /data -mindepth 1 -delete && tar -C /data -xf /backup/s3data.tar && chown $(id -u):$(id -g) /backup/s3data.before_$TS.tar"

dc up -d --no-build
dc restart nginx

echo "Chờ SeaweedFS sẵn sàng..."
for _ in $(seq 1 30); do
    echo s3.bucket.list | dc exec -T seaweedfs weed shell -master=127.0.0.1:9333 -filer=127.0.0.1:8888 2>&1 \
        | grep -v -i error | grep -q score-files && break
    sleep 2
done
echo "Xong. Nghiệm thu N-02, N-07, N-10 và so số dòng với $BK/rowcounts.txt trước khi xoá ${P}: score_before_$TS, keycloak_before_$TS, s3data.before_$TS.tar"
