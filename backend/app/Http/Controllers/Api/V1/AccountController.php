<?php

namespace App\Http\Controllers\Api\V1;

use App\Auth\KeycloakAdmin;
use App\Auth\TokenRevocation;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Quản lý tài khoản (chỉ quản trị). Tài khoản nằm trong Keycloak; API này gọi Admin API của Keycloak.
 * 3 cấp: admin (quản trị), leader (lãnh đạo: xem, sửa, kết luận minh chứng toàn bộ bài),
 * unit (đại diện đơn vị: chỉ nộp và xem bài của đơn vị được gán, tên đơn vị cố định theo tài khoản).
 */
class AccountController extends Controller
{
    public function __construct(private KeycloakAdmin $keycloak) {}

    public function index(Request $request, TenantContext $tenant): JsonResponse
    {
        $this->authorizeAdmin($request);

        $members = [];
        foreach (User::MANAGED_ROLES as $role) {
            $members[$role] = array_flip($this->keycloak->roleMemberIds($role));
        }
        $users = $this->keycloak->users($tenant->get()->code);
        $logins = User::whereIn('sso_subject', array_column($users, 'id'))->pluck('last_login_at', 'sso_subject');

        $accounts = array_map(function (array $u) use ($members, $logins, $request) {
            $roles = array_keys(array_filter($members, fn ($ids) => isset($ids[$u['id']])));

            return $this->present($u, $roles) + [
                'last_login_at' => $logins[$u['id']] ?? null,
                'is_self' => $u['id'] === $request->user()->sso_subject,
            ];
        }, $users);
        usort($accounts, fn ($a, $b) => [$a['unit_name'] ?? '', $a['username']] <=> [$b['unit_name'] ?? '', $b['username']]);

        return response()->json([
            'data' => $accounts,
            'organizations' => Organization::orderBy('name')->pluck('name'),
        ]);
    }

    public function store(Request $request, TenantContext $tenant): JsonResponse
    {
        $this->authorizeAdmin($request);
        $request->merge(['username' => mb_strtolower(trim((string) $request->input('username')))]);
        $data = $request->validate($this->rules() + [
            'username' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9._@-]{2,63}$/'],
            'password' => ['required', 'string', 'min:8', 'max:128'],
        ], $this->messages());

        $attributes = ['tenant' => [$tenant->get()->code]];
        if ($data['level'] === 'unit') {
            $attributes['unit_name'] = [trim($data['unit_name'])];
        }
        $id = $this->keycloak->create([
            'username' => $data['username'],
            'email' => ($data['email'] ?? null) ?: null,
            'emailVerified' => (bool) ($data['email'] ?? null),
            'enabled' => true,
            'firstName' => trim($data['full_name']),
            'lastName' => '',
            'attributes' => $attributes,
            'credentials' => [['type' => 'password', 'value' => $data['password'], 'temporary' => false]],
        ]);
        $this->keycloak->addRealmRoles($id, User::LEVEL_ROLES[$data['level']]);

        $this->audit('account.created', $id, $data['username'], ['level' => $data['level'], 'unit_name' => $attributes['unit_name'][0] ?? null], $request);

        return response()->json($this->present($this->keycloak->find($id), User::LEVEL_ROLES[$data['level']]), 201);
    }

    /** Đổi họ tên, email, cấp và đơn vị */
    public function update(Request $request, string $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate($this->rules(), $this->messages());
        $user = $this->findInTenant($id);
        $roles = $this->keycloak->realmRoles($id);
        $before = $this->present($user, $roles);

        if ($id === $request->user()->sso_subject && $data['level'] !== $before['level']) {
            abort(422, 'Không thể tự đổi cấp của chính tài khoản đang đăng nhập.');
        }

        $unitName = $data['level'] === 'unit' ? trim($data['unit_name']) : null;
        $attributes = $user['attributes'] ?? [];
        if ($unitName) {
            $attributes['unit_name'] = [$unitName];
        } else {
            unset($attributes['unit_name']);
        }
        $this->keycloak->update($id, array_merge($user, [
            'firstName' => trim($data['full_name']),
            'lastName' => '',
            'email' => ($data['email'] ?? null) ?: null,
            'emailVerified' => (bool) ($data['email'] ?? null),
            'attributes' => $attributes,
        ]));

        $target = User::LEVEL_ROLES[$data['level']];
        $this->keycloak->removeRealmRoles($id, array_diff(array_intersect($roles, User::MANAGED_ROLES), $target));
        $this->keycloak->addRealmRoles($id, array_diff($target, $roles));

        if ($before['level'] !== $data['level'] || $before['unit_name'] !== $unitName) {
            $this->signOut($id);
        }
        $this->audit('account.updated', $id, $user['username'], [
            'before' => ['level' => $before['level'], 'unit_name' => $before['unit_name']],
            'after' => ['level' => $data['level'], 'unit_name' => $unitName],
        ], $request);

        return response()->json($this->present($this->keycloak->find($id), $this->keycloak->realmRoles($id)));
    }

    public function password(Request $request, string $id): Response
    {
        $this->authorizeAdmin($request);
        $data = $request->validate(['password' => ['required', 'string', 'min:8', 'max:128']], $this->messages());
        $user = $this->findInTenant($id);

        $this->keycloak->resetPassword($id, $data['password']);
        if ($id !== $request->user()->sso_subject) {
            $this->signOut($id);
        }
        $this->audit('account.password_reset', $id, $user['username'], null, $request);

        return response()->noContent();
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->authorizeAdmin($request);
        abort_if($id === $request->user()->sso_subject, 422, 'Không thể xoá chính tài khoản đang đăng nhập.');
        $user = $this->findInTenant($id);

        $this->keycloak->delete($id);
        TokenRevocation::revoke($id);
        $this->audit('account.deleted', $id, $user['username'], ['unit_name' => $user['attributes']['unit_name'][0] ?? null], $request);

        return response()->noContent();
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()->canManageAccounts(), 403, 'Chỉ quản trị được quản lý tài khoản.');
    }

    /** Tài khoản phải thuộc đúng tenant của quản trị đang thao tác */
    private function findInTenant(string $id): array
    {
        $user = $this->keycloak->find($id);
        abort_unless($user && ($user['attributes']['tenant'][0] ?? null) === app(TenantContext::class)->get()->code, 404);

        return $user;
    }

    private function signOut(string $id): void
    {
        $this->keycloak->logout($id);
        TokenRevocation::revoke($id);
    }

    private function present(array $user, array $roles): array
    {
        return [
            'id' => $user['id'],
            'username' => $user['username'],
            'full_name' => trim(($user['firstName'] ?? '').' '.($user['lastName'] ?? '')),
            'email' => $user['email'] ?? null,
            'enabled' => $user['enabled'] ?? true,
            'level' => User::levelOf($roles),
            // Gán nhiều hơn 1 vai trò (vd admin + editor): bấm Sửa > Lưu để chỉ giữ vai trò của cấp
            'mixed_roles' => count(array_intersect($roles, User::MANAGED_ROLES)) > 1,
            'unit_name' => $user['attributes']['unit_name'][0] ?? null,
            'created_at' => isset($user['createdTimestamp']) ? date(DATE_ATOM, intdiv($user['createdTimestamp'], 1000)) : null,
        ];
    }

    private function rules(): array
    {
        return [
            'full_name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email:rfc', 'max:255'],
            'level' => ['required', Rule::in(array_keys(User::LEVEL_ROLES))],
            'unit_name' => ['nullable', 'required_if:level,unit', 'string', 'max:255'],
        ];
    }

    private function messages(): array
    {
        return [
            'username.required' => 'Vui lòng nhập tên đăng nhập.',
            'username.regex' => 'Tên đăng nhập dài 3–64 ký tự, chỉ gồm chữ thường không dấu, số và . _ @ -',
            'password.required' => 'Vui lòng nhập mật khẩu.',
            'password.min' => 'Mật khẩu phải có ít nhất 8 ký tự.',
            'full_name.required' => 'Vui lòng nhập họ tên người phụ trách.',
            'email.email' => 'Email không đúng định dạng.',
            'level.in' => 'Cấp tài khoản không hợp lệ.',
            'unit_name.required_if' => 'Tài khoản đại diện đơn vị phải gán tên đơn vị.',
        ];
    }

    private function audit(string $action, string $id, string $username, ?array $changes, Request $request): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'subject_type' => 'account',
            'changes' => ['account_id' => $id, 'username' => $username] + ($changes ?? []),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
