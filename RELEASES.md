# Biên bản release

Mỗi lần release ghi 1 mục (mới nhất ở trên): phiên bản, migration, biến môi trường mới, việc vận hành, điểm rollback.

## Cách release

```bash
BACKUP_ROOT=~/backups/score bash ops/backup.sh                       # sao lưu ngay trước release
docker tag score-php:dev score-php:rollback-$(date +%Y%m%d)           # điểm rollback
docker tag score-evidence-ai:dev score-evidence-ai:rollback-$(date +%Y%m%d)
git pull                                                              # hoặc git checkout <SHA>
IMAGE_TAG=$(git rev-parse --short HEAD) docker compose build          # image gắn tag phiên bản
docker tag score-php:$(git rev-parse --short HEAD) score-php:dev      # stack đang chạy dùng tag dev
docker tag score-evidence-ai:$(git rev-parse --short HEAD) score-evidence-ai:dev
docker compose exec app composer install --no-dev
docker compose exec app php artisan migrate --database=pgsql_owner --force
(cd frontend && npm ci && npm run build)
docker compose up -d --no-build && docker compose restart nginx
curl -fsS https://scoring.datasphere.id.vn/api/v1/health
```

Rollback mã: xem báo cáo release §7.3 (gắn lại tag `rollback-<ngày>` thành `:dev`, `git checkout <SHA cũ>`).

## 2026-12-08: 03ed2cd + giới hạn tài nguyên

- Giới hạn RAM cho mọi container (S-32); image nhận `IMAGE_TAG` (R-14); bỏ redirect URI localhost (S-19).
- Áp lên hệ đang chạy: `docker compose up -d --no-build` (tạo lại container) rồi `docker compose restart nginx`;
  `bash ops/keycloak-harden.sh` (bước redirect URI).

## 2026-12-07: 8af3930, 03ed2cd

- **Tài khoản:** bỏ tài khoản tạm; trang Tài khoản cho admin (3 cấp quản trị, lãnh đạo, đại diện đơn vị);
  tên đơn vị cố định theo tài khoản, chỉ tài khoản đơn vị nộp bài.
- **Bảo mật:** tắt debug; Nginx lấy IP thật, chặn `/auth/admin` từ ngoài, ép HTTPS, header bảo mật;
  `audit_logs` chỉ ghi thêm; chính sách mật khẩu, xoá client và tài khoản thử; đổi toàn bộ mật khẩu/khoá.
- **Vận hành:** xoay vòng log, healthcheck, sửa `s3-init`; script sao lưu, khôi phục, báo động trong `ops/`.
- **Thư viện:** Laravel 12.69.3 -> 12.75.0 (0 cảnh báo `composer audit`); mobile hết lỗi critical.
- **Migration:** `2026_12_07_000100_make_audit_logs_append_only`.
- **Biến môi trường:** mới `KEYCLOAK_API_CLIENT_ID`, `KEYCLOAK_API_CLIENT_SECRET`, `TRUSTED_PROXIES` (tuỳ chọn);
  bỏ `TEMP_ACCOUNTS_*`. `docker/seaweedfs/s3.json` không còn trong git (bản mẫu `s3.json.example`).
- **Điểm rollback:** image `score-php:rollback-20261207`, `score-evidence-ai:rollback-20261207`;
  bản sao lưu `backup_20261207_090525` (trước migration).
- **Chưa xong:** mô hình AI (`vlm`) tắt do driver NVIDIA trên máy chủ chưa nạp lại.
