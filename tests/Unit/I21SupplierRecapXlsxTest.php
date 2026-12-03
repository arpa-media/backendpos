<?php

namespace Tests\Unit;

use App\Services\OutletShopping\OutletShoppingSupplierRecapXlsxService;
use PHPUnit\Framework\TestCase;

class I21SupplierRecapXlsxTest extends TestCase
{
    public function test_xlsx_binary_has_valid_zip_signatures_and_escapes_supplier_names(): void
    {
        $service = new OutletShoppingSupplierRecapXlsxService();
        $blob = $service->renderBinary([
            (object) [
                'supplier_id' => 'SUP-01',
                'supplier_name' => '=SUM(1,2) & <Supplier>',
                'po_count' => '2',
                'outlet_count' => '1',
                'subtotal_idr' => '24500',
                'tax_idr' => '0',
                'shipping_idr' => '0',
                'discount_idr' => '0',
                'total_idr' => '24500',
                'unvalued_po_count' => '0',
                'last_order_date' => '2026-11-02',
            ],
        ], [
            'supplier_count' => 1,
            'po_count' => '2',
            'outlet_count' => '1',
            'subtotal_idr' => '24500',
            'tax_idr' => '0',
            'shipping_idr' => '0',
            'discount_idr' => '0',
            'total_idr' => '24500',
            'unvalued_po_count' => '0',
        ], ['date_from' => '2026-11-01', 'date_to' => '2026-11-02', 'q' => ''], null);

        self::assertSame("PK\x03\x04", substr($blob, 0, 4));
        self::assertStringContainsString('=SUM(1,2) &amp; &lt;Supplier&gt;', $blob);
        self::assertStringNotContainsString('<f>=SUM', $blob); // inlineStr, not a formula cell.
        self::assertStringContainsString('<v>24500</v>', $blob);
        self::assertStringContainsString('SEMUA OUTLET', $blob);
    }
}
