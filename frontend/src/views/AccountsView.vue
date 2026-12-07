<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { api, ApiError } from '../api'
import { confirmDialog } from '../dialog'
import { t, formatTime } from '../i18n'

// Quản lý tài khoản (chỉ quản trị): 3 cấp quản trị / lãnh đạo / đại diện đơn vị.
// Tài khoản đại diện đơn vị gắn cố định 1 đơn vị: bài nộp lấy tên đơn vị theo tài khoản.
const LEVELS = ['admin', 'leader', 'unit']

const accounts = ref(null)
const organizations = ref([])
const loadError = ref('')
const filter = ref('all')
const search = ref('')
const notice = ref(null)        // { kind: 'success'|'error', text, credentials? }

const showCreate = ref(false)
const creating = ref(false)
const createErrors = ref({})
const blank = () => ({ level: 'unit', username: '', password: randomPassword(), full_name: '', email: '', unit_name: '' })
const newAccount = reactive(blank())

const editingId = ref(null)     // dòng đang sửa thông tin
const edit = reactive({ level: 'unit', full_name: '', email: '', unit_name: '' })
const editErrors = ref({})
const passwordId = ref(null)    // dòng đang đặt lại mật khẩu
const newPassword = ref('')
const passwordError = ref('')
const busy = ref(false)

/** Mật khẩu ngẫu nhiên 12 ký tự, bỏ ký tự dễ nhầm (0/O, 1/l/I) */
function randomPassword() {
  const sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnpqrstuvwxyz', '23456789', '@#$%&*']
  const all = sets.join('')
  const pick = (chars) => chars[crypto.getRandomValues(new Uint32Array(1))[0] % chars.length]
  const chars = [...sets.map(pick), ...Array.from({ length: 8 }, () => pick(all))]
  for (let i = chars.length - 1; i > 0; i--) {
    const j = crypto.getRandomValues(new Uint32Array(1))[0] % (i + 1);
    [chars[i], chars[j]] = [chars[j], chars[i]]
  }
  return chars.join('')
}

const counts = computed(() => {
  const c = { all: accounts.value?.length || 0, admin: 0, leader: 0, unit: 0, other: 0 }
  for (const a of accounts.value || []) c[a.level || 'other']++
  return c
})

const groups = computed(() => {
  const q = search.value.trim().toLowerCase()
  const match = (a) => !q || [a.username, a.full_name, a.email, a.unit_name].some((v) => v?.toLowerCase().includes(q))
  const levels = filter.value === 'all' ? [...LEVELS, 'other'] : [filter.value]
  return levels
    .map((level) => ({ level, items: (accounts.value || []).filter((a) => (a.level || 'other') === level && match(a)) }))
    .filter((g) => g.items.length)
})

async function load() {
  try {
    const res = await api.get('/accounts')
    accounts.value = res.data
    organizations.value = res.organizations
    loadError.value = ''
  } catch (e) {
    loadError.value = e.status === 403 ? t('common.no_access') : e.message
  }
}
onMounted(load)

const firstErrors = (e) => Object.fromEntries(Object.entries(e.errors || {}).map(([k, v]) => [k, v[0]]))

function showError(e) {
  notice.value = { kind: 'error', text: e instanceof ApiError ? e.message : String(e) }
}

async function createAccount() {
  creating.value = true
  createErrors.value = {}
  try {
    const body = { ...newAccount, unit_name: newAccount.level === 'unit' ? newAccount.unit_name : null }
    const created = await api.post('/accounts', body)
    notice.value = {
      kind: 'success',
      text: t('accounts.created', { username: created.username }),
      credentials: { username: created.username, password: newAccount.password, unit: created.unit_name },
    }
    Object.assign(newAccount, blank())
    showCreate.value = false
    await load()
  } catch (e) {
    if (e.status === 422 && Object.keys(e.errors).length) createErrors.value = firstErrors(e)
    else showError(e)
  } finally {
    creating.value = false
  }
}

function startEdit(a) {
  passwordId.value = null
  editingId.value = a.id
  editErrors.value = {}
  Object.assign(edit, { level: a.level || 'unit', full_name: a.full_name, email: a.email || '', unit_name: a.unit_name || '' })
}

async function saveEdit(a) {
  const levelChanged = edit.level !== a.level || (edit.level === 'unit' && edit.unit_name.trim() !== (a.unit_name || ''))
  if (levelChanged && !(await confirmDialog(t('accounts.confirm_level', { username: a.username })))) return
  busy.value = true
  editErrors.value = {}
  try {
    await api.put(`/accounts/${a.id}`, { ...edit, unit_name: edit.level === 'unit' ? edit.unit_name : null })
    editingId.value = null
    notice.value = { kind: 'success', text: t('accounts.updated', { username: a.username }) }
    await load()
  } catch (e) {
    if (e.status === 422 && Object.keys(e.errors).length) editErrors.value = firstErrors(e)
    else showError(e)
  } finally {
    busy.value = false
  }
}

function startPassword(a) {
  editingId.value = null
  passwordId.value = a.id
  passwordError.value = ''
  newPassword.value = randomPassword()
}

async function savePassword(a) {
  busy.value = true
  passwordError.value = ''
  try {
    await api.put(`/accounts/${a.id}/password`, { password: newPassword.value })
    notice.value = {
      kind: 'success',
      text: t('accounts.password_reset', { username: a.username }),
      credentials: { username: a.username, password: newPassword.value, unit: a.unit_name },
    }
    passwordId.value = null
  } catch (e) {
    if (e.status === 422) passwordError.value = Object.values(e.errors)[0]?.[0] || e.message
    else showError(e)
  } finally {
    busy.value = false
  }
}

async function remove(a) {
  if (!(await confirmDialog(t('accounts.confirm_delete', { username: a.username, unit: a.unit_name || a.full_name })))) return
  busy.value = true
  try {
    await api.delete(`/accounts/${a.id}`)
    notice.value = { kind: 'success', text: t('accounts.deleted', { username: a.username }) }
    await load()
  } catch (e) {
    showError(e)
  } finally {
    busy.value = false
  }
}

async function copyCredentials() {
  const c = notice.value.credentials
  const text = [
    `${t('accounts.address')}: ${location.origin}`,
    `${t('accounts.username')}: ${c.username}`,
    `${t('accounts.password')}: ${c.password}`,
    c.unit ? `${t('accounts.unit')}: ${c.unit}` : null,
  ].filter(Boolean).join('\n')
  try {
    await navigator.clipboard.writeText(text)
    notice.value.copied = true
  } catch { /* trình duyệt chặn clipboard (HTTP nội bộ): người dùng tự chép */ }
}
</script>

<template>
  <h1>{{ t('accounts.h1') }}</h1>

  <div v-if="loadError" class="report-banner report-banner-error">{{ t('common.error') }} {{ loadError }}</div>
  <p v-else-if="!accounts">{{ t('common.loading') }}</p>

  <template v-else>
    <div class="info-box">{{ t('accounts.info') }}</div>

    <div v-if="notice" class="report-banner" :class="notice.kind === 'error' ? 'report-banner-error' : 'report-banner-success'">
      <div style="flex:1">
        <strong>{{ notice.text }}</strong>
        <div v-if="notice.credentials" class="credentials">
          <div>{{ t('accounts.username') }}: <code>{{ notice.credentials.username }}</code></div>
          <div>{{ t('accounts.password') }}: <code>{{ notice.credentials.password }}</code></div>
          <div v-if="notice.credentials.unit">{{ t('accounts.unit') }}: {{ notice.credentials.unit }}</div>
          <div class="muted">{{ t('accounts.credentials_hint') }}</div>
          <button type="button" class="view-btn" @click="copyCredentials">{{ notice.copied ? t('accounts.copied') : t('accounts.copy') }}</button>
        </div>
      </div>
      <button type="button" class="link-btn close-notice" :aria-label="t('dialog.cancel')" @click="notice = null">×</button>
    </div>

    <!-- Thêm tài khoản -->
    <div class="section">
      <div class="section-head">
        <h3>{{ t('accounts.create_heading') }}</h3>
        <button v-if="!showCreate" type="button" @click="showCreate = true">+ {{ t('accounts.create_btn') }}</button>
      </div>
      <form v-if="showCreate" class="account-form" novalidate @submit.prevent="createAccount">
        <label>
          {{ t('accounts.level') }}
          <select v-model="newAccount.level">
            <option v-for="l in LEVELS" :key="l" :value="l">{{ t(`accounts.level_${l}`) }}</option>
          </select>
          <small class="muted">{{ t(`accounts.level_${newAccount.level}_desc`) }}</small>
        </label>
        <label v-if="newAccount.level === 'unit'" class="wide">
          {{ t('accounts.unit') }} <span style="color:red">*</span>
          <input v-model="newAccount.unit_name" list="org-list" :class="{ 'has-error': createErrors.unit_name }" :placeholder="t('accounts.unit_placeholder')">
          <small class="muted">{{ t('accounts.unit_help') }}</small>
          <div v-if="createErrors.unit_name" class="field-error">{{ createErrors.unit_name }}</div>
        </label>
        <label>
          {{ t('accounts.username') }} <span style="color:red">*</span>
          <input v-model="newAccount.username" autocomplete="off" :class="{ 'has-error': createErrors.username }" :placeholder="t('accounts.username_placeholder')">
          <div v-if="createErrors.username" class="field-error">{{ createErrors.username }}</div>
        </label>
        <label>
          {{ t('accounts.password') }} <span style="color:red">*</span>
          <span class="inline-input">
            <input v-model="newAccount.password" autocomplete="new-password" :class="{ 'has-error': createErrors.password }">
            <button type="button" class="btn-secondary" @click="newAccount.password = randomPassword()">{{ t('accounts.generate') }}</button>
          </span>
          <div v-if="createErrors.password" class="field-error">{{ createErrors.password }}</div>
        </label>
        <label>
          {{ t('accounts.full_name') }} <span style="color:red">*</span>
          <input v-model="newAccount.full_name" :class="{ 'has-error': createErrors.full_name }" :placeholder="t('accounts.full_name_placeholder')">
          <div v-if="createErrors.full_name" class="field-error">{{ createErrors.full_name }}</div>
        </label>
        <label>
          {{ t('accounts.email') }}
          <input v-model="newAccount.email" type="email" :class="{ 'has-error': createErrors.email }">
          <div v-if="createErrors.email" class="field-error">{{ createErrors.email }}</div>
        </label>
        <div class="wide form-actions">
          <button type="submit" :disabled="creating">{{ creating ? t('common.loading') : t('accounts.create_submit') }}</button>
          <button type="button" class="btn-secondary" :disabled="creating" @click="showCreate = false; createErrors = {}">{{ t('dialog.cancel') }}</button>
        </div>
      </form>
    </div>

    <datalist id="org-list">
      <option v-for="o in organizations" :key="o" :value="o" />
    </datalist>

    <!-- Danh sách theo cấp -->
    <div class="tabs" role="tablist">
      <button v-for="l in ['all', ...LEVELS]" :key="l" type="button" role="tab" :class="{ active: filter === l }" @click="filter = l">
        {{ t(`accounts.tab_${l}`) }} ({{ counts[l] }})
      </button>
    </div>
    <div class="section">
      <div class="filters">
        <input v-model="search" type="search" :placeholder="t('accounts.search')">
      </div>

      <div v-if="!groups.length" class="empty-message">{{ t('accounts.empty') }}</div>
      <template v-for="g in groups" :key="g.level">
        <h3 class="group-title">{{ t(`accounts.group_${g.level}`) }} <span class="muted">({{ g.items.length }})</span></h3>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{{ t('accounts.username') }}</th>
                <th>{{ t('accounts.full_name') }}</th>
                <th v-if="g.level === 'unit'">{{ t('accounts.unit') }}</th>
                <th>{{ t('accounts.last_login') }}</th>
                <th>{{ t('list.th_actions') }}</th>
              </tr>
            </thead>
            <tbody>
              <template v-for="a in g.items" :key="a.id">
                <tr>
                  <td>
                    <strong>{{ a.username }}</strong>
                    <span v-if="a.is_self" class="muted"> ({{ t('accounts.you') }})</span>
                    <div v-if="!a.enabled" class="muted">{{ t('accounts.disabled') }}</div>
                    <div v-if="a.mixed_roles" class="field-error">{{ t('accounts.mixed_roles') }}</div>
                  </td>
                  <td>{{ a.full_name || '–' }}<div v-if="a.email" class="muted">{{ a.email }}</div></td>
                  <td v-if="g.level === 'unit'">{{ a.unit_name || '–' }}</td>
                  <td>{{ a.last_login_at ? formatTime(a.last_login_at) : t('accounts.never') }}</td>
                  <td class="actions">
                    <button type="button" class="view-btn" :disabled="busy" @click="startEdit(a)">{{ t('accounts.edit') }}</button>
                    <button type="button" class="download-btn" :disabled="busy" @click="startPassword(a)">{{ t('accounts.reset_password') }}</button>
                    <button v-if="!a.is_self" type="button" class="link-btn" :disabled="busy" @click="remove(a)">{{ t('accounts.delete') }}</button>
                  </td>
                </tr>
                <tr v-if="editingId === a.id" class="edit-row">
                  <td :colspan="g.level === 'unit' ? 5 : 4">
                    <form class="account-form" novalidate @submit.prevent="saveEdit(a)">
                      <label>
                        {{ t('accounts.level') }}
                        <select v-model="edit.level" :disabled="a.is_self">
                          <option v-for="l in LEVELS" :key="l" :value="l">{{ t(`accounts.level_${l}`) }}</option>
                        </select>
                      </label>
                      <label v-if="edit.level === 'unit'">
                        {{ t('accounts.unit') }} <span style="color:red">*</span>
                        <input v-model="edit.unit_name" list="org-list" :class="{ 'has-error': editErrors.unit_name }">
                        <div v-if="editErrors.unit_name" class="field-error">{{ editErrors.unit_name }}</div>
                      </label>
                      <label>
                        {{ t('accounts.full_name') }} <span style="color:red">*</span>
                        <input v-model="edit.full_name" :class="{ 'has-error': editErrors.full_name }">
                        <div v-if="editErrors.full_name" class="field-error">{{ editErrors.full_name }}</div>
                      </label>
                      <label>
                        {{ t('accounts.email') }}
                        <input v-model="edit.email" type="email" :class="{ 'has-error': editErrors.email }">
                        <div v-if="editErrors.email" class="field-error">{{ editErrors.email }}</div>
                      </label>
                      <div class="wide">
                        <small class="muted">{{ t('accounts.edit_hint') }}</small>
                        <div class="form-actions">
                          <button type="submit" :disabled="busy">{{ t('accounts.save') }}</button>
                          <button type="button" class="btn-secondary" :disabled="busy" @click="editingId = null">{{ t('dialog.cancel') }}</button>
                        </div>
                      </div>
                    </form>
                  </td>
                </tr>
                <tr v-if="passwordId === a.id" class="edit-row">
                  <td :colspan="g.level === 'unit' ? 5 : 4">
                    <form class="account-form" novalidate @submit.prevent="savePassword(a)">
                      <label class="wide">
                        {{ t('accounts.new_password', { username: a.username }) }}
                        <span class="inline-input">
                          <input v-model="newPassword" autocomplete="new-password" :class="{ 'has-error': passwordError }">
                          <button type="button" class="btn-secondary" @click="newPassword = randomPassword()">{{ t('accounts.generate') }}</button>
                        </span>
                        <div v-if="passwordError" class="field-error">{{ passwordError }}</div>
                      </label>
                      <div class="wide form-actions">
                        <button type="submit" :disabled="busy">{{ t('accounts.save') }}</button>
                        <button type="button" class="btn-secondary" :disabled="busy" @click="passwordId = null">{{ t('dialog.cancel') }}</button>
                      </div>
                    </form>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
      </template>
    </div>
  </template>
</template>

<style scoped>
.section-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap }
.section-head h3 { margin: 0 }
.section-head button { margin: 0 }
.account-form { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px 16px; margin-top: 12px }
.account-form label { font-weight: bold; font-size: 14px }
.account-form small { display: block; font-weight: normal; margin-top: 4px }
.account-form .wide { grid-column: 1 / -1 }
.form-actions { display: flex; gap: 10px; flex-wrap: wrap }
.form-actions button { margin-top: 4px }
.inline-input { display: flex; gap: 8px; align-items: center }
.inline-input input { flex: 1; min-width: 0 }
.inline-input button { margin: 4px 0 0; padding: 9px 12px; white-space: nowrap }
.group-title { margin: 20px 0 8px }
.actions { white-space: nowrap }
.actions button { margin: 2px 6px 2px 0 }
.edit-row td { background: #f8fafc }
.credentials { margin-top: 8px; line-height: 1.7 }
.credentials code { background: rgba(0, 0, 0, .06); padding: 1px 6px; border-radius: 4px; font-size: 14px }
.credentials button { margin-top: 6px }
.report-banner { display: flex; align-items: flex-start; gap: 12px }
.close-notice { font-size: 20px; text-decoration: none; color: inherit }
@media (max-width: 640px) {
  .account-form { grid-template-columns: 1fr }
}
</style>
