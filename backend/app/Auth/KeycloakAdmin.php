<?php

namespace App\Auth;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * Gọi Admin API của Keycloak bằng service account của client backend (mặc định score-backend,
 * có quyền realm-management: manage-users, view-users, view-realm). Dùng cho trang quản lý tài khoản.
 */
class KeycloakAdmin
{
    private array $config;

    public function __construct()
    {
        $this->config = config('oidc.keycloak_admin');
    }

    /** Toàn bộ tài khoản thuộc tenant (thuộc tính "tenant" của user Keycloak) */
    public function users(string $tenant): array
    {
        $users = $this->api()->get('users', ['q' => "tenant:$tenant", 'max' => 5000, 'briefRepresentation' => 'false'])->throw()->json();

        return array_values(array_filter($users, fn ($u) => ($u['attributes']['tenant'][0] ?? null) === $tenant
            && ! isset($u['serviceAccountClientId']) && ! str_starts_with($u['username'], 'service-account-')));
    }

    /** id các tài khoản đang có realm role $role */
    public function roleMemberIds(string $role): array
    {
        $response = $this->api()->get("roles/$role/users", ['max' => 5000, 'briefRepresentation' => 'true']);
        if ($response->status() === 404) {
            return [];
        }

        return array_column($response->throw()->json(), 'id');
    }

    public function find(string $id): ?array
    {
        $response = $this->api()->get("users/$id");

        return $response->status() === 404 ? null : $response->throw()->json();
    }

    /** Tạo tài khoản, trả về id */
    public function create(array $user): string
    {
        $response = $this->api()->post('users', $user);
        if ($response->status() === 409) {
            throw ValidationException::withMessages(['username' => 'Tên đăng nhập hoặc email này đã có tài khoản.']);
        }
        $this->throwUnlessOk($response, 'password');

        return basename($response->header('Location'));
    }

    public function update(string $id, array $user): void
    {
        $response = $this->api()->put("users/$id", $user);
        if ($response->status() === 409) {
            throw ValidationException::withMessages(['email' => 'Email này đã dùng cho tài khoản khác.']);
        }
        $this->throwUnlessOk($response, 'email');
    }

    public function resetPassword(string $id, string $password): void
    {
        $this->throwUnlessOk($this->api()->put("users/$id/reset-password", [
            'type' => 'password', 'value' => $password, 'temporary' => false,
        ]), 'password');
    }

    /** Tên các realm role đang gán trực tiếp cho tài khoản */
    public function realmRoles(string $id): array
    {
        return array_column($this->api()->get("users/$id/role-mappings/realm")->throw()->json(), 'name');
    }

    public function addRealmRoles(string $id, array $names): void
    {
        if ($names) {
            $this->api()->post("users/$id/role-mappings/realm", $this->roleRepresentations($names))->throw();
        }
    }

    public function removeRealmRoles(string $id, array $names): void
    {
        if ($names) {
            $this->api()->delete("users/$id/role-mappings/realm", $this->roleRepresentations($names))->throw();
        }
    }

    /** Đăng xuất mọi phiên của tài khoản (lần làm mới token sau sẽ phải đăng nhập lại) */
    public function logout(string $id): void
    {
        $this->api()->post("users/$id/logout")->throw();
    }

    public function delete(string $id): void
    {
        $response = $this->api()->delete("users/$id");
        if ($response->status() !== 404) {
            $response->throw();
        }
    }

    private function roleRepresentations(array $names): array
    {
        return array_map(function (string $name) {
            $role = $this->api()->get("roles/$name")->throw()->json();

            return ['id' => $role['id'], 'name' => $role['name']];
        }, array_values($names));
    }

    /** Keycloak trả 400 khi dữ liệu không hợp lệ (vd mật khẩu không đạt chính sách): báo lại cho người dùng */
    private function throwUnlessOk(Response $response, string $field): void
    {
        if ($response->status() === 400) {
            $message = $response->json('errorMessage') ?? $response->json('error_description') ?? $response->json('error') ?? 'Keycloak từ chối dữ liệu.';
            throw ValidationException::withMessages([$field => $message]);
        }
        $response->throw();
    }

    private function api(): PendingRequest
    {
        $base = rtrim($this->config['keycloak_url'], '/');

        return Http::withToken($this->token($base))->acceptJson()->baseUrl("$base/admin/realms/{$this->config['realm']}");
    }

    private function token(string $base): string
    {
        $key = 'keycloak-admin-token:'.$this->config['client_id'];
        if ($token = Cache::get($key)) {
            return $token;
        }
        $response = Http::asForm()->post("$base/realms/{$this->config['realm']}/protocol/openid-connect/token", [
            'grant_type' => 'client_credentials',
            'client_id' => $this->config['client_id'],
            'client_secret' => $this->config['client_secret'],
        ])->throw();
        $token = $response->json('access_token');
        Cache::put($key, $token, max(10, (int) $response->json('expires_in', 60) - 30));

        return $token;
    }
}
