<?php

namespace Tests\Unit;

use App\Services\OutletShopping\OutletShoppingOrderRecapXlsxService;
use PHPUnit\Framework\TestCase;

final class I22OrderRecapXlsxTest extends TestCase
{
    public function test_daily_export_keeps_exact_amount_and_user_text_not_formula(): void
    {
        $report = new OutletShoppingOrderRecapXlsxService();
        $binary = $report->renderBinary([
            (object) [
                'order_date' => '2026-11-02',
                'outlet_name' => 'Outlet A',
                'supplier_name' => '=HYPERLINK("bad.example", "X")',
                'sku_code' => '2010001',
                'item_name' => 'Green Tea Latte',
                'qty_order' => '1.0000',
                'order_uom' => 'PAX',
                'qty_base' => '2.500000',
                'base_uom' => 'KG',
                'price_per_base' => '9800.0000',
                'actual_total_idr' => '24500.00',
                'po_count' => '1',
                'invalid_line_count' => 0,
            ],
        ], [
            'po_count' => '1',
            'subtotal_idr' => '24500.00',
            'tax_idr' => '0.00',
            'shipping_idr' => '0.00',
            'discount_idr' => '0.00',
            'grand_total_idr' => '24500.00',
        ], [
            'date_from' => '2026-11-01', 'date_to' => '2026-11-02',
            'mode' => 'daily', 'status' => 'completed', 'q' => '',
        ], 'outlet-a');

        self::assertStringStartsWith('PK', $binary);
        self::assertStringContainsString('name="Rekap Order"', $binary);
        self::assertStringContainsString('name="Ringkasan"', $binary);
        self::assertStringContainsString('<v>24500.00</v>', $binary);
        self::assertStringContainsString('=HYPERLINK(', $binary);
        self::assertStringNotContainsString('<f>', $binary);
        self::assertStringContainsString('Jumlah PO', $binary);
    }

    public function test_detail_export_does_not_invent_summary_when_query_active(): void
    {
        $binary = (new OutletShoppingOrderRecapXlsxService())->renderBinary([
            (object) [
                'order_date' => '2026-11-02',
                'outlet_name' => 'Outlet A',
                'supplier_name' => 'Supplier 1',
                'po_number' => 'PO-0002',
                'sku_code' => '2020001',
                'item_name' => 'Kopi',
                'qty_order' => '2',
                'order_uom' => 'PAX',
                'qty_base' => '2',
                'base_uom' => 'PAX',
                'price_per_base' => null,
                'actual_total_idr' => null,
                'po_status' => 'realizing',
                'invalid_line_count' => 1,
            ],
        ], null, [
            'date_from' => '2026-11-01', 'date_to' => '2026-11-02',
            'mode' => 'line', 'status' => 'realizing', 'q' => 'Kopi',
        ], 'outlet-a');

        self::assertStringContainsString('Nomor PO', $binary);
        self::assertStringContainsString('PO-0002', $binary);
        self::assertStringContainsString('PERLU AUDIT', $binary);
        self::assertStringContainsString('Tidak ditampilkan karena pencarian baris aktif', $binary);
        self::assertStringNotContainsString('<f>', $binary);
    }
}
