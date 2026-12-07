<?php

namespace App\Auth;

use Illuminate\Support\Facades\Cache;

/**
 * Token Keycloak còn hạn tới 15 phút sau khi quản trị xoá tài khoản, đổi quyền hoặc đặt lại mật khẩu.
 * Ghi lại thời điểm thay đổi để API từ chối mọi token phát hành trước đó (người dùng phải đăng nhập lại).
 */
final class TokenRevocation
{
    private const TTL_HOURS = 25;   // lâu hơn phiên tối đa của realm (24 giờ)

    public static function revoke(string $subject): void
    {
        Cache::put(self::key($subject), now()->timestamp, now()->addHours(self::TTL_HOURS));
    }

    public static function isRevoked(string $subject, ?int $issuedAt): bool
    {
        $revokedAt = Cache::get(self::key($subject));

        return $revokedAt !== null && ($issuedAt ?? 0) <= $revokedAt;
    }

    private static function key(string $subject): string
    {
        return "oidc-revoked:$subject";
    }
}
