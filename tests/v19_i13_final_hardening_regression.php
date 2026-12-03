<?php
// V19-I13 pure-PHP behavioral and contract gate; no vendor/database required.
declare(strict_types=1);

require_once dirname(__DIR__).'/app/Services/GeneralAffair/V19GaTicketImpactPolicy.php';

use App\Services\GeneralAffair\V19GaTicketImpactPolicy as Policy;

function assertI13(bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException('FAIL: '.$message);
    echo 'PASS '.$message."\n";
}
$root = dirname(__DIR__);
$policy = [
    'version' => 'test-old', 'verified_against_ppt' => false,
    'impact_to_q' => [
        'SAFETY' => 'Q1', 'CUSTOMER_EXPERIENCE' => 'Q2',
        'OPERATIONS' => 'Q3', 'AESTHETICS' => 'Q4', 'DIRECT_LOSS' => 'Q1',
    ],
];
$ticketSnapshot = Policy::classify(['SAFETY', 'OPERATIONS'], $policy);
assertI13($ticketSnapshot['q_code'] === 'Q1' && $ticketSnapshot['rule_version'] === 'test-old', 'Klasifikasi dan versi snapshot');
assertI13(Policy::sameSelection(['SAFETY', 'OPERATIONS'], ['OPERATIONS', 'SAFETY']), 'Checklist sama, urutan berbeda');
assertI13(! Policy::sameSelection(['SAFETY', 'OPERATIONS'], ['AESTHETICS']), 'Checklist berbeda harus re-klasifikasi');
assertI13(! Policy::sameSelection(null, ['SAFETY']), 'Legacy tanpa checklist harus re-klasifikasi');
assertI13(! Policy::sameSelection(['SAFETY'], ['SAFETY', 'SAFETY']), 'Checklist duplikat bukan identik');
assertI13(! Policy::sameSelection(['UNKNOWN'], ['UNKNOWN']), 'Kode checklist tidak dikenal ditolak');

$ticket = file_get_contents($root.'/app/Http/Controllers/Api/V1/GeneralAffair/GeneralAffairTicketController.php');
assertI13(str_contains($ticket, 'V19GaTicketImpactPolicy::sameSelection(')
    && str_contains($ticket, 'if (! $unchanged || blank($ticket->impact_q_code))'), 'Jangan ubah snapshot Q saat checklist tidak berubah');
assertI13(str_contains($ticket, "if ((string) \$ticket->impact_priority !== (string) \$data['impact_priority'])"), 'Jangan reset SLA saat P dari frontend lama tetap sama');
assertI13(str_contains($ticket, '$ticket->impact_checklist = null;') && str_contains($ticket, '$ticket->impact_q_code = null;'), 'Perubahan P legacy menghapus Q yang sudah tidak relevan');

$link = file_get_contents($root.'/app/Http/Controllers/Api/V1/GeneralAffair/V19GaTicketItemLinkController.php');
assertI13(str_contains($link, "'can_edit' => \$this->canEdit(\$ticket, \$requester) && \$this->mayUpdateLink(\$request, \$requester)")
    && str_contains($link, 'PermissionOrSnapshot::class'), 'UI link kartu mematuhi permission update');
assertI13(str_contains($link, 'report.ga.ticketing.update') && str_contains($link, 'ga.ticketing.update'), 'Akses manager/requester dipisahkan');
assertI13(str_contains($link, "'from_status' => null, 'to_status' => null"), 'Tautan kartu tidak mengubah status Ticketing');

$maintenance = file_get_contents($root.'/app/Http/Controllers/Api/V1/GeneralAffair/V19GaItemMaintenanceController.php');
assertI13(str_contains($maintenance, '$history = $showHistory ? GaMaintenanceRecord::query()')
    && str_contains($maintenance, "'history_limited' => \$showHistory && \$history->count() > 30"), 'Histori tanpa izin tidak dibaca; flag batas hasil tepat');
$routes = file_get_contents($root.'/routes/general_affair_modules/23_v19_i07_ticket_item_links.php');
assertI13(str_contains($routes, "->middleware('permission_or_snapshot:ga.ticketing.update')")
    && str_contains($routes, "->middleware('permission_or_snapshot:report.ga.ticketing.update')"), 'Write endpoint GA/requester tetap terlindungi');

$map = file_get_contents($root.'/database/migrations/2026_10_23_090000_v19_i06_ga_item_cards_maintenance.php');
assertI13(str_contains($map, "'ga.maintenance.view'") && str_contains($map, "'ga.maintenance.create'")
    && str_contains($map, "'ga.maintenance.update'") && str_contains($map, "'ga-maintenance-history-v19'"), 'Access Matrix maintenance terdaftar');

$config = require $root.'/config/general_affair_ticketing.php';
assertI13(($config['impact_classification']['verified_against_ppt'] ?? null) === false, 'Aturan Q I08 tetap bertanda DRAFT (PPT belum tervalidasi)');

echo "V19-I13 hardening regression PASS\n";
