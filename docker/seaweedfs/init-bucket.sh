#!/bin/sh
# Tạo bucket score-files cho SeaweedFS (service s3-init trong docker-compose.yml).
# Lệnh weed shell có thể chạy được nhưng báo lỗi khi filer chưa sẵn sàng, nên phải chờ tới khi
# kết quả không còn dòng lỗi nào, rồi kiểm tra lại bucket đã có thật sự.
BUCKET=score-files

ws() { echo "$1" | weed shell -master=seaweedfs:9333 -filer=seaweedfs:8888 2>&1; }

i=0
until out=$(ws s3.bucket.list) && ! echo "$out" | grep -qi error; do
    i=$((i + 1))
    if [ "$i" -ge 60 ]; then
        echo "SeaweedFS chua san sang sau 120 giay:"
        echo "$out"
        exit 1
    fi
    sleep 2
done

echo "$out" | grep -q "$BUCKET" || ws "s3.bucket.create -name $BUCKET"

if ws s3.bucket.list | grep -q "$BUCKET"; then
    echo "Bucket $BUCKET san sang"
else
    echo "Khong tao duoc bucket $BUCKET"
    exit 1
fi
