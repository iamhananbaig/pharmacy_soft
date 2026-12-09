import { useCallback, useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { Button } from '@/components/ui/button';
import { PageSpinner } from '@/components/PageSpinner';
import { ProductDialog } from '@/components/ProductDialog';
import { Tip, Wizard } from '@/components/setup/Wizard';
import type { SetupStatus } from '@/pages/SetupPage';
import { Barcode, FileArrowUp, Plus, Tag } from '@phosphor-icons/react';

const STEPS = ['Add products', 'Pack sizes', 'Prices', 'Barcodes and labels'];

/** Guide 3: get the catalogue in — from a distributor's list or by hand — priced and labelled. */
export function SetupCataloguePage() {
  const navigate = useNavigate();
  const { hasPermission } = useAuth();
  const [step, setStep] = useState(0);
  const [status, setStatus] = useState<SetupStatus['catalogue'] | null>(null);
  const [adding, setAdding] = useState(false);

  const load = useCallback(() => {
    api.get<SetupStatus>('/setup/status').then((r) => setStatus(r.data.catalogue)).catch((err) => showErrorToast(err, 'Failed to load'));
  }, []);
  useEffect(load, [load]);

  if (!status) return <PageSpinner />;
  const unpriced = status.products - status.priced;

  return (
    <Wizard title="Products and prices" intro="Get your products in, with the right pack sizes, prices and barcodes." steps={STEPS} step={step} onStep={setStep}
      onNext={() => { if (step === STEPS.length - 1) { showToast('Catalogue step done', 'success'); navigate('/setup'); } return true; }}>
      {step === 0 && (
        <div className="space-y-4">
          <p className="text-sm">You have <b>{status.products}</b> product{status.products === 1 ? '' : 's'} so far. Choose one way to add more:</p>
          <div className="grid gap-3 sm:grid-cols-2">
            <div className="space-y-2 rounded-xl border p-4">
              <FileArrowUp className="size-7 text-accent" />
              <div className="font-medium">Import a distributor's price list</div>
              <p className="text-sm text-muted-foreground">Fastest for hundreds of items. Use the Excel list your distributor sends; the app reads pack sizes like “10x10” or “30 Tablets” and sets the prices.</p>
              <div className="flex flex-wrap gap-2">
                {hasPermission('catalog:import') && <Button size="sm" onClick={() => navigate('/import')}>Open the import</Button>}
                <a href="/samples/product-import-sample.csv" download className="self-center text-sm text-primary underline">Sample file</a>
              </div>
            </div>
            <div className="space-y-2 rounded-xl border p-4">
              <Plus className="size-7 text-accent" />
              <div className="font-medium">Add products one by one</div>
              <p className="text-sm text-muted-foreground">For a few items, or things not on any list (cosmetics, devices). Scan the pack's barcode into the form.</p>
              {hasPermission('products:edit') && <Button size="sm" variant="outline" onClick={() => setAdding(true)}>Add a product</Button>}
            </div>
          </div>
        </div>
      )}

      {step === 1 && (
        <div className="space-y-3 text-sm">
          <p>Every product is counted in its <b>smallest unit</b> (×1) — a tablet, a bottle — and can be bought and sold in bigger packs.</p>
          <table className="w-full text-left">
            <thead className="text-muted-foreground"><tr><th className="py-1">Product</th><th>Units</th><th>Why</th></tr></thead>
            <tbody className="divide-y">
              <tr><td className="py-2">Panadol 500mg (10 strips of 10)</td><td>Tablet ×1 · Strip ×10 · Box ×100</td><td>Sell a strip or loose tablets</td></tr>
              <tr><td className="py-2">Calpol syrup</td><td>Bottle ×1</td><td>Only ever one bottle</td></tr>
              <tr><td className="py-2">Hair serum, box of 20</td><td>Bottle ×1 · Box ×20</td><td>Buy by the box, sell by the bottle</td></tr>
              <tr><td className="py-2">Vitamins, jar of 30</td><td>Tablet ×1 · Jar ×30</td><td>Sell the jar (untick loose sale if never opened)</td></tr>
            </tbody>
          </table>
          <Tip>In the product form, the <b>Quick start</b> buttons fill these in — then type the real counts. The ● marks the pack you buy in from the supplier. Imports set this from the pack column.</Tip>
          {hasPermission('products:edit') && <Button size="sm" variant="outline" onClick={() => setAdding(true)}>Try it: add a product</Button>}
        </div>
      )}

      {step === 2 && (
        <div className="space-y-3 text-sm">
          {unpriced > 0
            ? <p><b>{unpriced}</b> of {status.products} products have <b>no selling price</b> yet — the till can't sell them until they do.</p>
            : <p>All {status.products} products have a selling price.</p>}
          <p>Prices are per pack on the <b>main price list</b>. Set the box price and the strip and tablet prices are worked out from it (or set them yourself).</p>
          <Tip>A branch or a corporate customer can have its own price list that overrides only some prices — set those up later in Price lists.</Tip>
          <Button size="sm" variant="outline" onClick={() => navigate('/price-lists')}><Tag className="size-4 mr-1" />Open price lists</Button>
        </div>
      )}

      {step === 3 && (
        <div className="space-y-3 text-sm">
          {status.no_barcode > 0
            ? <p><b>{status.no_barcode}</b> products have <b>no barcode</b> — loose items, or packs without one. Give them an in-store barcode and print labels, so they can be scanned too.</p>
            : <p>Every product has a barcode.</p>}
          <p>On the Labels page, add the products and press <b>Make labels</b>: products without a barcode get one automatically.</p>
          <Button size="sm" variant="outline" onClick={() => navigate('/labels')}><Barcode className="size-4 mr-1" />Open labels</Button>
          <Tip>Later, for batch control, print <Link to="/labels" className="underline">batch stickers</Link> from each goods-received note.</Tip>
        </div>
      )}

      <ProductDialog editing={adding ? 'new' : null} onClose={() => setAdding(false)} onSaved={() => { setAdding(false); showToast('Product added', 'success'); load(); }} />
    </Wizard>
  );
}
