<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PriceList;
use App\Services\CatalogImportService;
use Illuminate\Http\Request;

/**
 * Distributor product / price list import. The browser parses the spreadsheet and maps
 * columns; both endpoints take the same body:
 * `{ price_list_id?, rows: [{ row, name, strength?, pack?, dosage_form?, manufacturer?, generic?, category?, barcode?, price? }] }`
 * (price in paisa per pack; default list = main). Rows are checked one by one in the
 * service, so a bad row is reported instead of failing the request.
 */
class CatalogImportController extends Controller
{
    public function __construct(private readonly CatalogImportService $import) {}

    /** → `{ summary: { total, new, update, unchanged, duplicate, error }, rows: [{ row, status, errors, product_id, product, unit, units, price_from, price_to }] }` */
    public function preview(Request $request): array
    {
        [$rows, $list] = $this->input($request);

        return $this->import->preview($rows, $list);
    }

    /** Applies the import. → the summary counts. */
    public function commit(Request $request): array
    {
        [$rows, $list] = $this->input($request);

        return ['summary' => $this->import->commit($rows, $list)];
    }

    /** @return array{0: array, 1: PriceList} */
    private function input(Request $request): array
    {
        $data = $request->validate([
            'price_list_id' => ['nullable', 'integer', 'exists:price_lists,id'],
            'rows' => ['required', 'array', 'min:1', 'max:'.CatalogImportService::MAX_ROWS],
        ]);

        return [$data['rows'], isset($data['price_list_id']) ? PriceList::findOrFail($data['price_list_id']) : PriceList::main()];
    }
}
