const unscopedPaths = ['/login', '/logout', '/me', '/organization-scope', '/companies', '/employee-invitations/accept']

export function scopedApiUrl(baseUrl: string, path: string, selection: { companyId: number | null, branchId: number | null } | null) {
  const [pathname, query = ''] = `${baseUrl}${path}`.split('?')
  const params = new URLSearchParams(query)
  if (!unscopedPaths.includes(path.split('?')[0] || '') && !path.startsWith('/platform/clients') && !path.startsWith('/platform/audit-logs') && selection?.companyId) {
    params.set('scope_company_id', String(selection.companyId))
    params.delete('scope_branch_id')
    if (selection.branchId && !path.startsWith('/platform/')) params.set('scope_branch_id', String(selection.branchId))
  }
  return `${pathname}${params.size ? `?${params.toString()}` : ''}`
}

export function requiresCompanyScope(path: string) {
  const pathname = path.split('?')[0] || ''
  return !pathname.startsWith('/platform/') && !unscopedPaths.includes(pathname)
}
