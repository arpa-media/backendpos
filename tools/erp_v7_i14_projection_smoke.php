<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/Services/PurchasingV2/FundRequestV2V7I14EvidenceProjection.php';

use App\Services\PurchasingV2\FundRequestV2V7I14EvidenceProjection as Projection;

class I14StubRecord
{
    public function __construct(private array $values) {}
    public function getAttributes(): array { return $this->values; }
}
function checkI14(bool $result, string $label): void
{
    global $assertions;
    $assertions++;
    if (!$result) throw new RuntimeException('FAIL: '.$label);
}
$assertions = 0;
$taskFields = ['id','request_id','step_code','round_no','status','decision','decided_at',
    'decided_by_user_id','assigned_role','assigned_access_level','assigned_user_id','metadata'];
$eventFields = ['id','request_id','sequence_no','action_code','from_status','to_status',
    'actor_user_id','metadata'];
foreach ([$taskFields, $eventFields] as $fields) {
    $complete = array_fill_keys($fields, null);
    checkI14(!Projection::incomplete([new I14StubRecord($complete)], $fields), 'all columns loaded');
    checkI14(!Projection::incomplete([new I14StubRecord($complete),new I14StubRecord($complete)], $fields), 'two complete rows');
    checkI14(!Projection::incomplete([], $fields), 'empty collection does not force reload');
    checkI14(Projection::incomplete([new stdClass()], $fields), 'unknown object fail closed');
    foreach ($fields as $field) {
        $missing = $complete; unset($missing[$field]);
        checkI14(Projection::incomplete([new I14StubRecord($missing)], $fields), 'missing '.$field);
        checkI14(Projection::incomplete([new I14StubRecord($complete),new I14StubRecord($missing)], $fields), 'second row missing '.$field);
        checkI14(Projection::incomplete([new I14StubRecord($missing),new I14StubRecord($complete)], $fields), 'first row missing '.$field);
    }
}
checkI14(!Projection::incomplete([new I14StubRecord([])], []), 'empty requirement');
echo "ERP V7 I14 projection smoke: {$assertions} PASS (no database).\n";
