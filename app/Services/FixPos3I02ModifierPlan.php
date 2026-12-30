<?php

namespace App\Services;

/**
 * Pure planning rules; no DB or framework dependency.
 * Invalid/unmatched assignment rules never leak from the reference outlet.
 */
final class FixPos3I02ModifierPlan
{
    public static function rules(array $assignments, array $sourceEligible, array $targetEligible): array
    {
        $eligible = static function (array $rows): array {
            $keys = [];
            foreach ($rows as $row) {
                $keys['product:'.(string) $row['id']] = true;
                if (!empty($row['category_id'])) $keys['category:'.(string) $row['category_id']] = true;
            }
            return $keys;
        };
        $source = $eligible($sourceEligible);
        $target = $eligible($targetEligible);
        $accepted = $excluded = [];
        foreach ($assignments as $rule) {
            $type = (string) $rule['assignable_type'];
            $id = (string) $rule['assignable_id'];
            $key = $type.':'.$id;
            $entry = ['assignable_type' => $type, 'assignable_id' => $id];
            if (!isset($source[$key]) || !isset($target[$key])) {
                $excluded[$key] = $entry + ['reason' => !isset($source[$key]) ? 'SOURCE_NOT_ELIGIBLE' : 'TARGET_NOT_ELIGIBLE'];
                continue;
            }
            $accepted[$key] = $entry;
        }
        ksort($accepted, SORT_STRING);
        ksort($excluded, SORT_STRING);
        return ['accepted' => array_values($accepted), 'excluded' => array_values($excluded)];
    }

    public static function notes(array $notes): ?array
    {
        $result = [];
        foreach ($notes as $note) {
            $value = trim((string) $note['note']);
            // Do not silently repair a source with blanks or duplicate labels.
            if ($value === '' || in_array($value, array_column($result, 'note'), true)) return null;
            $result[] = ['source_note_id' => (string) $note['id'], 'note' => $value, 'sort_order' => (int) $note['sort_order']];
        }
        return $result === [] ? null : $result;
    }

    public static function fingerprint(array $plan): string
    {
        return hash('sha256', json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
