import { useEffect, useMemo, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';

export interface ReportBranch { id: number; code: string; name: string }

export interface BranchChoice {
  /** `branches` query param: undefined = the active branch, 'all', or '1,3'. */
  param: string | undefined;
  /** For headings and exports: "Gulberg (BR1)", "BR1 + BR2", "All branches". */
  label: string;
  /** More than one branch: figures are combined (offer "by branch" splits). */
  several: boolean;
}

/**
 * Which branches a report covers. Starts on the active branch; ticking more combines them.
 * Hidden when the user can only report on one branch.
 */
export function useBranchChoice(enabled = true) {
  const { branch } = useAuth();
  const [options, setOptions] = useState<ReportBranch[]>([]);
  const [picked, setPicked] = useState<number[]>([]);

  useEffect(() => {
    if (!enabled) return;
    api.get<{ active_id: number; branches: ReportBranch[] }>('/reports/branches')
      .then((r) => { setOptions(r.data.branches); setPicked([r.data.active_id]); })
      .catch(() => setOptions([]));
  }, [branch?.id, enabled]);

  const choice = useMemo<BranchChoice>(() => {
    const chosen = options.filter((o) => picked.includes(o.id));
    const onlyActive = chosen.length === 0 || (chosen.length === 1 && chosen[0].id === branch?.id);
    if (onlyActive) return { param: undefined, label: branch ? `${branch.name} (${branch.code})` : '', several: false };
    if (chosen.length === 1) return { param: String(chosen[0].id), label: `${chosen[0].name} (${chosen[0].code})`, several: false };
    if (chosen.length === options.length) return { param: 'all', label: 'All branches', several: true };
    return { param: chosen.map((o) => o.id).join(','), label: chosen.map((o) => o.code).join(' + '), several: true };
  }, [options, picked, branch]);

  return { options, picked, setPicked, choice };
}
