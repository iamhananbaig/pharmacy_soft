import { useCallback, useEffect, useState } from 'react';
import { useNavigate, useParams } from 'react-router';
import api from '@/services/api';
import { showErrorToast } from '@/lib/toast';
import { formatDate, formatPKR } from '@/lib/format';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { TableSkeleton } from '@/components/TableSkeleton';
import { ExportMenu } from '@/components/ExportMenu';
import { BranchSelect } from '@/components/accounts/AccountsBits';
import { VoucherView } from '@/components/accounts/VoucherView';
import { TYPE_LABEL, todayISO, yearStart, type Account } from '@/types/accounts';
import { ArrowLeft } from '@phosphor-icons/react';
import { DateInput } from '@/components/DateInput';

interface Line {
  id: number; date: string; entry_id: number; number: string; type: string; memo: string; payee: string | null; reference: string | null;
  branch: { id: number; code: string; name: string }; debit: number; credit: number; balance: number;
}
interface Ledger { account: Account; opening: number; lines: Line[]; total_debit: number; total_credit: number; closing: number }

/** One account's statement for a period, with the running balance. */
export function AccountLedgerPage() {
  const { id } = useParams();
  const navigate = useNavigate();
  const [from, setFrom] = useState(yearStart());
  const [to, setTo] = useState(todayISO());
  const [branchId, setBranchId] = useState<number | null>(null);
  const [data, setData] = useState<Ledger | null>(null);
  const [viewing, setViewing] = useState<number | null>(null);

  const load = useCallback(async () => {
    try {
      setData((await api.get<Ledger>(`/accounts/${id}/ledger`, { params: { from, to, branch_id: branchId ?? undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load the account');
    }
  }, [id, from, to, branchId]);
  useEffect(() => { load(); }, [load]);

  const a = data?.account;
  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title={a ? `${a.code} ${a.name}` : 'Account'} description={a ? `${TYPE_LABEL[a.type]}${a.branch ? ` · ${a.branch.name}` : ''}${a.bank_name ? ` · ${a.bank_name}` : ''}${a.account_number ? ` ${a.account_number}` : ''}` : ''}
        action={<Button variant="outline" onClick={() => navigate('/accounts')}><ArrowLeft className="size-4 sm:mr-1" /><span className="hidden sm:inline">Chart of accounts</span></Button>} />

      <div className="flex flex-wrap items-center gap-2">
        <DateInput required value={from} onChange={(e) => setFrom(e.target.value)} className="w-40" aria-label="From" />
        <DateInput required value={to} onChange={(e) => setTo(e.target.value)} className="w-40" aria-label="To" />
        <BranchSelect value={branchId} onChange={setBranchId} className="w-44" />
        <div className="flex-1" />
        <ExportMenu disabled={!data} build={() => data && ({
          filename: `ledger-${data.account.code}`, heading: `${data.account.code} ${data.account.name}`, subheading: `${formatDate(from)} – ${formatDate(to)}`,
          tables: [{ title: 'Statement', columns: [
            { header: 'Date', value: (l: Line) => formatDate(l.date), width: 12 },
            { header: 'Voucher', value: (l: Line) => l.number, width: 14 },
            { header: 'Narration', value: (l: Line) => [l.memo, l.payee, l.reference].filter(Boolean).join(' · '), width: 40 },
            { header: 'Branch', value: (l: Line) => l.branch.code },
            { header: 'Debit', value: (l: Line) => l.debit / 100, type: 'money' },
            { header: 'Credit', value: (l: Line) => l.credit / 100, type: 'money' },
            { header: 'Balance', value: (l: Line) => l.balance / 100, type: 'money' },
          ], rows: data.lines, totals: ['', '', `Opening ${formatPKR(data.opening)} · closing ${formatPKR(data.closing)}`, '', data.total_debit / 100, data.total_credit / 100, data.closing / 100] }],
        })} />
      </div>

      {!data ? <TableSkeleton columns={6} /> : (
        <div className="overflow-x-auto rounded-xl border">
          <Table>
            <TableHeader><TableRow>
              <TableHead>Date</TableHead><TableHead>Voucher</TableHead><TableHead>Narration</TableHead><TableHead>Branch</TableHead>
              <TableHead className="text-right">Debit</TableHead><TableHead className="text-right">Credit</TableHead><TableHead className="text-right">Balance</TableHead>
            </TableRow></TableHeader>
            <TableBody>
              <TableRow className="bg-muted/40"><TableCell colSpan={6} className="text-sm">Opening balance on {formatDate(from)}</TableCell><TableCell className="text-right tabular-nums font-medium money">{formatPKR(data.opening)}</TableCell></TableRow>
              {data.lines.map((l) => (
                <TableRow key={l.id} className="cursor-pointer" onClick={() => setViewing(l.entry_id)}>
                  <TableCell className="whitespace-nowrap text-sm">{formatDate(l.date)}</TableCell>
                  <TableCell className="whitespace-nowrap font-mono text-xs">{l.number}</TableCell>
                  <TableCell className="text-sm">{l.memo}{(l.payee || l.reference) && <div className="text-xs text-muted-foreground">{[l.payee, l.reference].filter(Boolean).join(' · ')}</div>}</TableCell>
                  <TableCell className="text-xs">{l.branch.code}</TableCell>
                  <TableCell className="text-right tabular-nums text-sm money">{l.debit ? formatPKR(l.debit) : ''}</TableCell>
                  <TableCell className="text-right tabular-nums text-sm money">{l.credit ? formatPKR(l.credit) : ''}</TableCell>
                  <TableCell className="text-right tabular-nums text-sm money">{formatPKR(l.balance)}</TableCell>
                </TableRow>
              ))}
              <TableRow className="bg-muted/40 font-medium">
                <TableCell colSpan={4} className="text-sm">Closing balance on {formatDate(to)}</TableCell>
                <TableCell className="text-right tabular-nums money">{formatPKR(data.total_debit)}</TableCell>
                <TableCell className="text-right tabular-nums money">{formatPKR(data.total_credit)}</TableCell>
                <TableCell className="text-right tabular-nums money">{formatPKR(data.closing)}</TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>
      )}
      <VoucherView id={viewing} onClose={() => setViewing(null)} onChanged={load} onOpen={setViewing} />
    </div>
  );
}
