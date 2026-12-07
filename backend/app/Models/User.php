<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\UnitName;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use BelongsToTenant;

    public const ROLES = ['admin', 'editor', 'viewer', 'unit', 'researcher'];

    /** Cấp tài khoản trên trang quản lý tài khoản => realm role Keycloak tương ứng */
    public const LEVEL_ROLES = [
        'admin' => ['admin'],     // quản trị: mọi quyền + quản lý tài khoản
        'leader' => ['editor'],   // lãnh đạo: xem, sửa, kết luận minh chứng mọi bài
        'unit' => ['unit'],       // đại diện đơn vị: nộp và xem bài của đơn vị được gán
    ];

    /** Các realm role do trang quản lý tài khoản điều khiển (researcher để riêng cho app mobile) */
    public const MANAGED_ROLES = ['admin', 'editor', 'viewer', 'unit'];

    protected $fillable = [
        'tenant_id', 'sso_subject', 'username', 'email', 'full_name',
        'staff_code', 'unit_name', 'organization_id', 'roles', 'last_login_at',
    ];

    protected function casts(): array
    {
        return [
            'roles' => 'array',
            'last_login_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function hasAnyRole(string ...$roles): bool
    {
        return count(array_intersect($roles, $this->roles ?? [])) > 0;
    }

    /** Được xem toàn bộ bài đánh giá của tenant (lãnh đạo/quản trị). */
    public function canSeeAllEvaluations(): bool
    {
        return $this->hasAnyRole('admin', 'editor', 'viewer');
    }

    public function canManageAccounts(): bool
    {
        return $this->hasAnyRole('admin');
    }

    /** Cấp tài khoản (admin | leader | unit) suy từ realm role; null nếu không thuộc 3 cấp */
    public static function levelOf(array $roles): ?string
    {
        return match (true) {
            in_array('admin', $roles, true) => 'admin',
            (bool) array_intersect(['editor', 'viewer'], $roles) => 'leader',
            in_array('unit', $roles, true) => 'unit',
            default => null,
        };
    }

    /** Khoá đơn vị của tài khoản đơn vị (null nếu không phải tài khoản đơn vị). */
    public function unitKey(): ?string
    {
        return $this->hasAnyRole('unit') && $this->unit_name ? UnitName::key($this->unit_name) : null;
    }
}
