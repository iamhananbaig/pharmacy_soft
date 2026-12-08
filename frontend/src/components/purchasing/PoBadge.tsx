import { StatusBadge } from '@/components/StatusBadge';
import { PO_STATUS, type PoStatus } from '@/types/purchasing';

export function PoBadge({ status }: { status: PoStatus }) {
  return <StatusBadge status={PO_STATUS[status].label} variant={PO_STATUS[status].variant} />;
}
