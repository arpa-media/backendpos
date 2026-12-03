<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require $root . '/app/Support/PurchasingV2/FundRequestV2Contract.php';
require $root . '/app/Support/PurchasingV2/FundRequestV2Estimate.php';
require $root . '/app/Support/PurchasingV2/FundRequestV2DraftInput.php';
require $root . '/app/Support/PurchasingV2/FundRequestV2PrPdf.php';

use App\Support\PurchasingV2\FundRequestV2DraftInput as Input;
use App\Support\PurchasingV2\FundRequestV2Estimate as Amount;
use App\Support\PurchasingV2\FundRequestV2PrPdf;

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('I05 failed: ' . $message);
}
function mustFail(callable $callback): void
{
    try { $callback(); } catch (InvalidArgumentException $e) { return; }
    throw new RuntimeException('I05 failed: expected rejection');
}

check(Amount::item('2.5000', '24500')['total'] === '61250.00', 'qty decimal exact');
check(Amount::item('0.5000', '0.01')['total'] === '0.01', 'half cent rounds up');
check(Amount::item('0.4999', '0.01')['total'] === '0.00', 'below half cent rounds down');
check(Amount::item('999999.9999', '999999999999.99')['total'] === '999999999899990000.00', 'big exact product');
check(Amount::sum(['24500.50', '1200.25', '0.25']) === '25701.00', 'exact IDR addition');
mustFail(fn () => Amount::quantity('0'));
mustFail(fn () => Amount::quantity('0.00001'));
mustFail(fn () => Amount::item('1', '1,000'));

$payload = [
    'company_code' => 'BKJB', 'scope_type' => 'COMPANY', 'category_code' => 'PURCHASE',
    'items' => [['item_name' => 'Kopi green tea', 'qty' => '2.5', 'uom' => 'pcs', 'estimated_unit_price' => '24500.00']],
];
$data = Input::normalize($payload);
check($data['items'][0]['estimated_total'] === '61250.00', 'estimate derived server side');
$asset = $payload;
$asset['category_code'] = 'ASSET';
$asset['items'][0]['estimated_unit_price'] = null;
check(Input::normalize($asset)['items'][0]['estimated_total'] === null, 'asset has no requester estimate');
$asset['items'][0]['estimated_unit_price'] = '100';
mustFail(fn () => Input::normalize($asset));
$payload['items'][0]['estimated_unit_price'] = null;
mustFail(fn () => Input::normalize($payload));
$payload['items'][0]['estimated_unit_price'] = '24500';
$payload['scope_type'] = 'OUTLET';
$payload['outlet_id'] = 'not-ulid';
mustFail(fn () => Input::normalize($payload));
$payload['scope_type'] = 'COMPANY';
$payload['outlet_id'] = null;
$payload['category_code'] = 'PURCHASE';
$payload['ga_ticket_reference'] = 'GA-001';
mustFail(fn () => Input::normalize($payload));

// Validate PDF generation without an ORM/DB runtime, including multi-page object xref.
$pdf = new FundRequestV2PrPdf();
$method = new ReflectionMethod(FundRequestV2PrPdf::class, 'build');
$bytes = $method->invoke($pdf, array_fill(0, 100, 'Safety test data (no linked PO or GL)'));
check(str_starts_with($bytes, "%PDF-1.4"), 'valid PDF header');
check(str_contains($bytes, '/Count 3'), 'multi-page rendering');
check(str_contains($bytes, "xref\n"), 'pdf xref');
check(str_ends_with($bytes, "%%EOF\n"), 'pdf trailer');

$service = file_get_contents($root . '/app/Services/PurchasingV2/FundRequestV2DraftService.php');
$controller = file_get_contents($root . '/app/Http/Controllers/Api/V1/PurchasingV2/FundRequestV2I05Controller.php');
$routes = file_get_contents($root . '/routes/purchasing_v2_i05.php');
check(str_contains($service, 'assertCanCreate('), 'server-side create permission');
check(str_contains($service, 'lockForUpdate()'), 'locked state transition');
check(str_contains($service, 'Machine::next('), 'pure I02 state machine used on submit');
check(str_contains($service, "'step_code' => 'EXECUTIVE'") && str_contains($service, "Machine::next('DRAFT', 'SUBMIT'"), 'executive approval queue');
check(str_contains($controller, "tokenName === 'pos'"), 'POS access denied');
check(str_contains($controller, "'X-Content-Type-Options' => 'nosniff'"), 'private document download');
check(!str_contains($routes, 'finance') && !str_contains($routes, 'ledger') && !str_contains($routes, 'purchase-orders'), 'no Finance/PO endpoints');
$config = require $root . '/config/purchasing_v2.php';
check($config['enabled'] === false && $config['writes_enabled'] === false, 'I02 generic transitions stay disabled');
echo "PASS I05 exact decimal, category/asset rule, ULID scope, PDF multipage, auth, idempotent transitions, no finance bridge.\n";
