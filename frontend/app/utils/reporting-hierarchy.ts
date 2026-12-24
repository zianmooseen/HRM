export interface ReportingCandidate { id: number, manager_employee_id?: number | null, display_name: string }

export function validReportingCandidates(candidates: ReportingCandidate[], employeeId?: number) {
  const managers = new Map(candidates.map(candidate => [candidate.id, candidate.manager_employee_id]))
  return candidates.filter((candidate) => {
    const visited = new Set<number>()
    let id: number | null | undefined = candidate.id
    while (id != null) {
      if (id === employeeId || visited.has(id)) return false
      visited.add(id)
      id = managers.get(id)
    }
    return true
  })
}
