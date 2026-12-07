<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Nhật ký nghiệp vụ chỉ được ghi thêm: role chạy API (score_app) không sửa, không xoá được dòng đã ghi.
// Quyền mặc định trong 01-init.sql cấp SELECT, INSERT, UPDATE, DELETE cho mọi bảng, nên phải thu hồi riêng.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            DO $$ BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'score_app') THEN
                    REVOKE UPDATE, DELETE, TRUNCATE ON audit_logs FROM score_app;
                END IF;
            END $$
        SQL);
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            DO $$ BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'score_app') THEN
                    GRANT UPDATE, DELETE ON audit_logs TO score_app;
                END IF;
            END $$
        SQL);
    }
};
