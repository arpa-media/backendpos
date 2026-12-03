<?php

require __DIR__.'/../app/Services/GeneralAffair/V19GaTicketImpactPolicy.php';

use App\Services\GeneralAffair\V19GaTicketImpactPolicy as Policy;

$rules = require __DIR__.'/../config/general_affair_ticketing.php';
$rules = $rules['impact_classification'];
$assert = function (bool $ok, string $message): void {
    if (! $ok) throw new RuntimeException('FAIL: '.$message);
};
$tested = 0;
foreach ($rules['impact_to_q'] as $code => $expected) {
    $actual = Policy::classify([$code], $rules);
    $assert($actual['q_code'] === $expected, 'single checkbox '.$code);
    $assert($actual['priority'] === str_replace('Q', 'P', $expected), 'legacy priority '.$code);
    $assert($actual['max_hours'] === Policy::SLA[$expected]['max_hours'], 'SLA '.$code);
    $assert($actual['verified_against_ppt'] === false, 'no false PPT verification');
    $tested++;
}
$combined = Policy::classify(['AESTHETICS', 'OPERATIONS', 'SAFETY'], $rules);
$assert($combined['q_code'] === 'Q1', 'highest impact Q wins');
$assert($combined['selected'] === ['SAFETY','OPERATIONS','AESTHETICS'], 'canonical order');
$tested++;
foreach ([[], ['SAFETY','SAFETY'], ['NOT_A_CODE']] as $invalid) {
    try {
        Policy::classify($invalid, $rules);
        throw new RuntimeException('Accepted invalid checklist');
    } catch (InvalidArgumentException $expected) {
        $tested++;
    }
}
$alternate = $rules;
$alternate['impact_to_q']['SAFETY'] = 'Q2';
$assert(Policy::classify(['SAFETY'], $alternate)['q_code'] === 'Q2', 'config overrides are effective');
$tested++;
$meta = Policy::meta($rules);
$assert(count($meta['impact_options']) === 5 && !$meta['impact_rule_verified'], 'UI meta contract');
$tested++;

$controller = file_get_contents(__DIR__.'/../app/Http/Controllers/Api/V1/GeneralAffair/GeneralAffairTicketController.php');
$model = file_get_contents(__DIR__.'/../app/Models/GeneralAffair/Ticket.php');
$migration = file_get_contents(__DIR__.'/../database/migrations/2026_10_23_110000_v19_i08_ga_ticket_impact_checklist.php');
foreach (['required_without:impact_checklist', 'impact_checklist.*', "'impact_classification'", 'V19GaTicketImpactPolicy::classify', 'impact_rule_version'] as $token) {
    $assert(str_contains($controller, $token), 'controller contract '.$token);
    $tested++;
}
foreach (['impact_checklist', 'impact_q_code', 'impact_rule_version', 'impact_rule_verified'] as $field) {
    $assert(str_contains($migration, $field) && str_contains($model, $field), 'schema + model '.$field);
    $tested++;
}
echo 'V19-I08 backend impact regression PASS ('.$tested.' assertions)'.PHP_EOL;
