<?php

namespace Tests\Feature;

use App\Auth\OidcTokenVerifier;
use App\Auth\TokenRevocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Trang quản lý tài khoản: quản trị thêm, sửa cấp/đơn vị, đặt lại mật khẩu, xoá tài khoản trong Keycloak */
class AccountManagementTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 'keycloak:8080/auth/admin/realms/score';

    private const UNIT_ID = '11111111-1111-4111-8111-111111111111';

    private const LEADER_ID = '22222222-2222-4222-8222-222222222222';

    private const OTHER_TENANT_ID = '33333333-3333-4333-8333-333333333333';

    protected function setUp(): void
    {
        parent::setUp();
        config(['oidc.keycloak_admin.client_secret' => 'secret']);
        $this->fakeKeycloak();
    }

    private function kcUser(string $id, string $username, array $attributes = ['tenant' => ['vnu']]): array
    {
        return ['id' => $id, 'username' => $username, 'firstName' => "Họ tên $username", 'lastName' => '', 'enabled' => true,
            'createdTimestamp' => 1764547200000, 'attributes' => $attributes];
    }

    private function fakeKeycloak(): void
    {
        $users = [
            self::UNIT_ID => $this->kcUser(self::UNIT_ID, 'uet', ['tenant' => ['vnu'], 'unit_name' => ['Trường ĐH Công nghệ']]),
            self::LEADER_ID => $this->kcUser(self::LEADER_ID, 'lanhdao'),
            self::OTHER_TENANT_ID => $this->kcUser(self::OTHER_TENANT_ID, 'khac', ['tenant' => ['hcm']]),
        ];
        $roles = [self::UNIT_ID => ['unit', 'default-roles-score'], self::LEADER_ID => ['editor']];

        Http::fake(function (Request $r) use ($users, $roles) {
            $path = str_replace('http://'.self::ADMIN.'/', '', strtok($r->url(), '?'));

            return match (true) {
                str_ends_with($r->url(), '/protocol/openid-connect/token') => Http::response(['access_token' => 'admin-token', 'expires_in' => 300]),
                $path === 'users' && $r->method() === 'GET' => Http::response([...array_values($users),
                    ['id' => 'svc', 'username' => 'service-account-score-backend', 'attributes' => ['tenant' => ['vnu']]]]),
                $path === 'users' && $r->method() === 'POST' => $r['username'] === 'uet'
                    ? Http::response(['errorMessage' => 'User exists with same username'], 409)
                    : Http::response(null, 201, ['Location' => 'http://'.self::ADMIN.'/users/'.self::LEADER_ID]),
                (bool) preg_match('#^roles/(\w+)/users$#', $path, $m) => Http::response(array_map(fn ($id) => ['id' => $id],
                    array_keys(array_filter($roles, fn ($rs) => in_array($m[1], $rs, true))))),
                (bool) preg_match('#^roles/(\w+)$#', $path, $m) => Http::response(['id' => "role-{$m[1]}", 'name' => $m[1]]),
                (bool) preg_match('#^users/([\w-]+)/role-mappings/realm$#', $path, $m) => $r->method() === 'GET'
                    ? Http::response(array_map(fn ($n) => ['name' => $n], $roles[$m[1]] ?? []))
                    : Http::response(null, 204),
                (bool) preg_match('#^users/([\w-]+)$#', $path, $m) => match ($r->method()) {
                    'GET' => isset($users[$m[1]]) ? Http::response($users[$m[1]]) : Http::response(null, 404),
                    default => Http::response(null, 204),
                },
                default => Http::response(null, 204),
            };
        });
    }

    private function actingAsAdmin(): User
    {
        return $this->actingAsRole(['admin'], ['sso_subject' => '99999999-9999-4999-8999-999999999999']);
    }

    public function test_only_admin_can_manage_accounts(): void
    {
        foreach ([['editor'], ['viewer'], ['unit']] as $roles) {
            $this->actingAsRole($roles, ['unit_name' => 'X']);
            $this->getJson('/api/v1/accounts')->assertForbidden();
            $this->postJson('/api/v1/accounts', [])->assertForbidden();
            $this->deleteJson('/api/v1/accounts/'.self::UNIT_ID)->assertForbidden();
        }
        Http::assertNothingSent();
    }

    public function test_lists_accounts_of_own_tenant_with_level_and_unit(): void
    {
        $this->actingAsAdmin();

        $res = $this->getJson('/api/v1/accounts')->assertOk()->assertJsonCount(2, 'data');
        $unit = collect($res->json('data'))->firstWhere('username', 'uet');
        $this->assertSame(['unit', 'Trường ĐH Công nghệ'], [$unit['level'], $unit['unit_name']]);
        $this->assertSame('leader', collect($res->json('data'))->firstWhere('username', 'lanhdao')['level']);
        $this->assertFalse($unit['mixed_roles']);
    }

    public function test_creates_unit_account_with_fixed_unit_name(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/v1/accounts', ['username' => 'uet', 'password' => 'short', 'full_name' => 'A', 'level' => 'unit'])
            ->assertUnprocessable()->assertJsonValidationErrors(['password', 'unit_name']);
        $this->postJson('/api/v1/accounts', ['username' => 'uet', 'password' => 'MatKhau@123', 'full_name' => 'A', 'level' => 'unit', 'unit_name' => 'X'])
            ->assertUnprocessable()->assertJsonValidationErrors('username');   // đã có trong Keycloak

        $this->postJson('/api/v1/accounts', [
            'username' => ' HUS.KHCN ', 'password' => 'MatKhau@123', 'full_name' => 'Nguyễn Văn A',
            'email' => 'a@hus.edu.vn', 'level' => 'unit', 'unit_name' => ' Trường ĐH Khoa học Tự nhiên ',
        ])->assertCreated();

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'http://'.self::ADMIN.'/users'
            && $r['username'] === 'hus.khcn'
            && $r['attributes'] === ['tenant' => ['vnu'], 'unit_name' => ['Trường ĐH Khoa học Tự nhiên']]
            && $r['credentials'][0]['value'] === 'MatKhau@123');
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/role-mappings/realm') && $r[0]['name'] === 'unit');
        $this->assertDatabaseHas('audit_logs', ['action' => 'account.created', 'subject_type' => 'account']);
    }

    public function test_changing_level_swaps_roles_removes_unit_and_signs_user_out(): void
    {
        $admin = $this->actingAsAdmin();

        $this->putJson('/api/v1/accounts/'.self::UNIT_ID, ['full_name' => 'Lãnh đạo mới', 'level' => 'leader'])->assertOk();

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/users/'.self::UNIT_ID)
            && ! isset($r['attributes']['unit_name']) && $r['attributes']['tenant'] === ['vnu'] && $r['firstName'] === 'Lãnh đạo mới');
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/role-mappings/realm') && array_column($r->data(), 'name') === ['unit']);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/role-mappings/realm') && array_column($r->data(), 'name') === ['editor']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/users/'.self::UNIT_ID.'/logout'));
        $this->assertTrue(TokenRevocation::isRevoked(self::UNIT_ID, now()->timestamp));
        $this->assertFalse(TokenRevocation::isRevoked($admin->sso_subject, now()->timestamp));
    }

    public function test_each_account_keeps_exactly_one_level_role(): void
    {
        $this->actingAsAdmin();

        // Lãnh đạo (editor) lên quản trị: bỏ editor, chỉ còn admin
        $this->putJson('/api/v1/accounts/'.self::LEADER_ID, ['full_name' => 'A', 'level' => 'admin'])->assertOk();

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/users/'.self::LEADER_ID.'/role-mappings/realm') && array_column($r->data(), 'name') === ['editor']);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/users/'.self::LEADER_ID.'/role-mappings/realm') && array_column($r->data(), 'name') === ['admin']);
    }

    public function test_admin_cannot_delete_or_demote_self_and_cannot_touch_other_tenant(): void
    {
        $admin = $this->actingAsAdmin();

        $this->deleteJson("/api/v1/accounts/{$admin->sso_subject}")->assertUnprocessable();
        $this->deleteJson('/api/v1/accounts/'.self::OTHER_TENANT_ID)->assertNotFound();
        $this->putJson('/api/v1/accounts/'.self::OTHER_TENANT_ID.'/password', ['password' => 'MatKhau@123'])->assertNotFound();

        Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' || str_ends_with($r->url(), '/reset-password'));
    }

    public function test_reset_password_and_delete(): void
    {
        $this->actingAsAdmin();

        $this->putJson('/api/v1/accounts/'.self::LEADER_ID.'/password', ['password' => 'MatKhauMoi@1'])->assertNoContent();
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/users/'.self::LEADER_ID.'/reset-password') && $r['value'] === 'MatKhauMoi@1');

        $this->deleteJson('/api/v1/accounts/'.self::UNIT_ID)->assertNoContent();
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/users/'.self::UNIT_ID));
        $this->assertDatabaseHas('audit_logs', ['action' => 'account.deleted']);
    }

    public function test_revoked_token_is_rejected_by_api(): void
    {
        $this->tenant();
        $claims = ['sub' => self::UNIT_ID, 'iat' => now()->subMinute()->timestamp, 'tenant' => 'vnu', 'roles' => ['unit'], 'unit_name' => 'Trường ĐH Công nghệ'];
        $this->mock(OidcTokenVerifier::class)->shouldReceive('verify')->andReturn($claims);

        $this->getJson('/api/v1/me', ['Authorization' => 'Bearer x'])->assertOk()->assertJsonPath('unit_name', 'Trường ĐH Công nghệ')->assertJsonPath('level', 'unit');

        TokenRevocation::revoke(self::UNIT_ID);
        $this->app['auth']->forgetGuards();   // mỗi request thật là 1 lần xác thực mới
        $this->getJson('/api/v1/me', ['Authorization' => 'Bearer x'])->assertUnauthorized();
    }
}
