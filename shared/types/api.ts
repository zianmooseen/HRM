import type { Permission } from '../constants/permissions'
import type { RoleSlug } from '../constants/roles'

export interface ApiSuccess<T> {
  success: true
  message: string
  data: T
}

export interface ApiFailure {
  code?: string
  success: false
  message: string
  errors?: Record<string, string[]>
}

export type ApiResponse<T> = ApiSuccess<T> | ApiFailure

export interface CompensationScope {
  company_id: number | null
  branch_id: number | null
  department_id: number | null
  scope: string
}

export interface AuthUser {
  companies?: Array<{ id: number, name: string, timezone?: string | null, scope: string }>
  compensation_scopes?: CompensationScope[]
  id: number
  client_id?: number | null
  name: string
  username: string | null
  email: string
  roles: RoleSlug[]
  permissions: Permission[]
}

export interface AuthPayload {
  user: AuthUser
}

export interface OrganizationOption {
  id: string
  name: string
}

export interface OrganizationSelectionPayload {
  organization_options: OrganizationOption[]
}
