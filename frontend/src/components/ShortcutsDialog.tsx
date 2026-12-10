import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Kbd, KbdGroup } from '@/components/ui/kbd';

/** The till's keyboard map (same idea as mess_soft's ShortcutsDialog). */
const POS_SHORTCUTS = [
  { keys: ['F2'], label: 'Search / scan box' },
  { keys: ['↑', '↓'], label: 'Move through search results or bill lines' },
  { keys: ['←', '→'], label: 'In search results: choose the pack (Box, Strip, loose)' },
  { keys: ['F3'], label: 'Change the pack of the selected line (Strip → Box…)' },
  { keys: ['+', '−'], label: 'Quantity of the selected line' },
  { keys: ['Ctrl', 'D'], label: 'Delete the selected line' },
  { keys: ['Ctrl', 'H'], label: 'Item history of the selected line' },
  { keys: ['F12'], label: 'Customer (credit / corporate)' },
  { keys: ['F8'], label: 'Cash received box' },
  { keys: ['Ctrl', 'S'], label: 'Save the bill (pay)' },
  { keys: ['Ctrl', 'P'], label: 'Print the last bill again' },
  { keys: ['F4'], label: 'New bill (clear)' },
  { keys: ['F6'], label: 'Hold this bill (serve the next customer)' },
  { keys: ['F7'], label: 'Bills on hold' },
  { keys: ['?'], label: 'This list' },
];

export function ShortcutsDialog({ open, onOpenChange }: { open: boolean; onOpenChange: (open: boolean) => void }) {
  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader><DialogTitle>Keyboard shortcuts</DialogTitle></DialogHeader>
        <div className="space-y-1.5">
          {POS_SHORTCUTS.map((s) => (
            <div key={s.label} className="flex items-center justify-between gap-3 text-sm">
              <span>{s.label}</span>
              <KbdGroup>{s.keys.map((k) => <Kbd key={k}>{k}</Kbd>)}</KbdGroup>
            </div>
          ))}
        </div>
      </DialogContent>
    </Dialog>
  );
}
