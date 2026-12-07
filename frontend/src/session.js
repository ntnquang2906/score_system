import { reactive } from 'vue'
import { api } from './api'
import { t } from './i18n'

// Thông tin người dùng hiện tại (từ /api/v1/me)
export const session = reactive({ user: null })

export async function loadSession() {
  session.user = await api.get('/me')
}

export const hasRole = (...roles) => roles.some((r) => session.user?.roles?.includes(r))
export const canSeeAllEvaluations = () => hasRole('admin', 'editor', 'viewer')
export const canSeeEvaluations = () => hasRole('admin', 'editor', 'viewer', 'unit')
// Chỉ tài khoản đại diện đơn vị đã được gán đơn vị mới nộp bài (tên đơn vị lấy theo tài khoản)
export const canSubmit = () => hasRole('unit') && !!session.user?.unit_name
export const canManageAccounts = () => hasRole('admin')
export const isUnitOnly = () => hasRole('unit') && !hasRole('admin', 'editor')

/** Nhãn cấp tài khoản (mỗi tài khoản đúng 1 cấp): Quản trị / Lãnh đạo / Đại diện đơn vị */
export const levelLabel = () => {
  const level = session.user?.level
  if (level) return t(`accounts.level_${level}`)
  return session.user?.roles?.includes('researcher') ? t('role.researcher') : ''
}
