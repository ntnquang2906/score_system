#!/usr/bin/env bash
# Diễn tập khôi phục 1 bản sao lưu sang PostgreSQL và SeaweedFS tạm. KHÔNG đụng tới stack đang chạy.
# Cách dùng: BK=<thư mục bản sao lưu> bash ops/restore-verify.sh
# In "KET QUA: DAT" khi mọi bước đạt; có bước không đạt thì dừng với mã khác 0. Tự dọn container tạm khi kết thúc.
set -euo pipefail

cd "$(dirname "$0")/.."
: "${BK:?Đặt BK=<thư mục bản sao lưu>}"
N=score-restorecheck
PHPIMG=${PHPIMG:-score-php:dev}

cleanup() {
    docker container rm -f -v "$N-pg" "$N-s3" >/dev/null 2>&1 || true
    docker volume rm "$N-s3data" >/dev/null 2>&1 || true
    docker network rm "$N" >/dev/null 2>&1 || true
}
trap cleanup EXIT
trap 'echo "KET QUA: KHONG DAT (loi o dong $LINENO: $BASH_COMMAND)" >&2' ERR

COUNT='for t in $(psql -U score -d score -Atc "select tablename from pg_tables where schemaname = current_schema order by 1"); do echo "$t $(psql -U score -d score -Atc "select count(*) from $t")"; done'

(cd "$BK" && sha256sum -c --quiet SHA256SUMS)
echo "1. checksum khop"

docker network create "$N" >/dev/null
docker run -d --name "$N-pg" --network "$N" -e POSTGRES_DB=score -e POSTGRES_USER=score -e POSTGRES_PASSWORD=score \
    -v "$PWD/docker/postgres/01-init.sql:/docker-entrypoint-initdb.d/01-init.sql:ro" postgres:17-alpine >/dev/null
timeout 90 docker exec "$N-pg" sh -c 'until pg_isready -q -h 127.0.0.1 -U score; do sleep 1; done'
sleep 2   # entrypoint khởi động lại postgres sau khi chạy 01-init.sql
timeout 90 docker exec "$N-pg" sh -c 'until pg_isready -q -h 127.0.0.1 -U score; do sleep 1; done'
for DB in score keycloak; do
    docker exec -i "$N-pg" pg_restore -U score -d "$DB" --exit-on-error < "$BK/$DB.dump"
done
echo "2. pg_restore score, keycloak xong"

docker exec "$N-pg" sh -c "$COUNT" | diff - "$BK/rowcounts.txt"
echo "3. so dong khop o moi bang"

SEEN=$(docker exec "$N-pg" psql -U score_app -d score -Atc 'select count(*) from evaluations')
[ "$SEEN" = 0 ]
echo "4. RLS con hieu luc: score_app chua dat tenant thay 0 dong"

docker volume create "$N-s3data" >/dev/null
docker run --rm -v "$N-s3data:/data" -v "$BK:/backup:ro" postgres:17-alpine tar -C /data -xf /backup/s3data.tar
docker run -d --name "$N-s3" --network "$N" -v "$N-s3data:/data" \
    -v "$PWD/docker/seaweedfs/s3.json:/etc/seaweedfs/s3.json:ro" \
    chrislusf/seaweedfs:3.97 server -dir=/data -s3 -s3.config=/etc/seaweedfs/s3.json -volume.max=0 >/dev/null

run() {
    # PostgreSQL tạm dùng mật khẩu "score" cho role owner, khác mật khẩu thật trong backend/.env
    docker run --rm --network "$N" -v "$PWD/backend:/var/www/backend:ro" -e DB_HOST="$N-pg" -e DB_OWNER_PASSWORD=score \
        -e AWS_ENDPOINT="http://$N-s3:8333" -e LOG_CHANNEL=stderr -e CACHE_STORE=array "$PHPIMG" "$@"
}
run curl -s -o /dev/null --retry 30 --retry-delay 2 --retry-all-errors "http://$N-s3:8333/"

# Bản sao lưu tạo trước 1 lần release thì thiếu các migration mới của mã hiện tại: không phải lỗi của bản
# sao lưu, chỉ cảnh báo (khôi phục bản này xong phải chạy migrate).
PENDING=$(run php artisan migrate:status --database=pgsql_owner --pending)
if echo "$PENDING" | grep -q "No pending migrations"; then
    echo "5. schema khop voi ma hien tai"
else
    echo "5. CANH BAO: ban sao luu chua co cac migration sau cua ma hien tai (khoi phuc xong phai chay migrate):"
    echo "$PENDING" | grep -i pending | sed 's/^ */   - /'
fi

FILES=$(run php artisan tinker --execute '$n=0; $bad=0; foreach (DB::connection("pgsql_owner")->table("attachments")->get() as $a) { $n++; try { if (strlen(Storage::disk("s3")->get($a->object_key)) !== (int) $a->size) $bad++; } catch (Throwable $e) { $bad++; } } echo "tep=$n loi=$bad", PHP_EOL;')
echo "6. doc lai tep minh chung: $FILES"
echo "$FILES" | grep -q "loi=0"

echo "KET QUA: DAT"
