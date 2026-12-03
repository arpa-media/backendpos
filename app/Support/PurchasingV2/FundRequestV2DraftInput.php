<?php

declare(strict_types=1);

namespace App\Support\PurchasingV2;

use InvalidArgumentException;

/** Normalizes strictly whitelisted browser fields; identity and chamber never accepted. */
final class FundRequestV2DraftInput
{
    public static function normalize(array $payload): array
    {
        $category = strtoupper(trim((string) ($payload['category_code'] ?? '')));
        $contract = FundRequestV2Contract::category($category);
        $company = strtoupper(trim((string) ($payload['company_code'] ?? '')));
        $scope = strtoupper(trim((string) ($payload['scope_type'] ?? 'COMPANY')));
        $outlet = trim((string) ($payload['outlet_id'] ?? ''));
        $notes = trim((string) ($payload['request_note'] ?? ''));
        $reference = trim((string) ($payload['ga_ticket_reference'] ?? ''));
        // I03: optional while saving a draft; required when submitting for approval.
        $neededOn = trim((string) ($payload['needed_on'] ?? ''));
        if ($neededOn !== '') {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $neededOn);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $neededOn) || !$date
                || $date->format('Y-m-d') !== $neededOn
                || (int) $date->format('Y') < 2000 || (int) $date->format('Y') > 2100) {
                throw new InvalidArgumentException('Tanggal kebutuhan harus tanggal valid (YYYY-MM-DD).');
            }
        }
        if (!in_array($company, ['BKJB', 'MDMF', 'APB'], true)
            || !in_array($scope, ['COMPANY', 'OUTLET'], true)
            || ($scope === 'COMPANY' && $outlet !== '')
            || ($scope === 'OUTLET' && !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $outlet))) {
            throw new InvalidArgumentException('PT/Company atau scope Outlet tidak valid.');
        }
        if (strlen($notes) > 2000 || strlen($reference) > 80
            || ($reference !== '' && preg_match('/^[A-Za-z0-9 ._\/#-]+$/D', $reference) !== 1)
            || ($reference !== '' && !$contract['ga_review_required'])) {
            throw new InvalidArgumentException('Catatan atau nomor referensi Ticket GA tidak valid.');
        }
        $rawItems = $payload['items'] ?? null;
        if (!is_array($rawItems) || !array_is_list($rawItems) || count($rawItems) < 1 || count($rawItems) > 40) {
            throw new InvalidArgumentException('Pengajuan harus berisi 1–40 item.');
        }
        $items = [];
        foreach ($rawItems as $index => $raw) {
            if (!is_array($raw)) throw new InvalidArgumentException('Baris item tidak valid.');
            $name = trim((string) ($raw['item_name'] ?? ''));
            $uom = trim((string) ($raw['uom'] ?? ''));
            $lineNotes = trim((string) ($raw['notes'] ?? ''));
            if ($name === '' || strlen($name) > 255 || strlen($uom) < 1 || strlen($uom) > 64
                || strlen($lineNotes) > 1000) {
                throw new InvalidArgumentException('Nama item, UoM atau catatan pada baris ' . ($index + 1) . ' tidak valid.');
            }
            $qty = FundRequestV2Estimate::quantity((string) ($raw['qty'] ?? ''));
            $price = null;
            $total = null;
            $rawPrice = trim((string) ($raw['estimated_unit_price'] ?? ''));
            if ($contract['requester_estimate_required']) {
                if ($rawPrice === '') throw new InvalidArgumentException('Estimasi harga wajib pada baris ' . ($index + 1) . '.');
                $computed = FundRequestV2Estimate::item($qty, $rawPrice);
                $price = $computed['price'];
                $total = $computed['total'];
                if ($price === '0.00' || $total === '0.00') {
                    throw new InvalidArgumentException('Estimasi pada baris ' . ($index + 1) . ' harus lebih besar dari nol.');
                }
            } elseif ($rawPrice !== '') {
                throw new InvalidArgumentException('Requester Aset/Service tidak boleh menginput estimasi harga.');
            }
            $items[] = ['line_no' => $index + 1, 'item_name' => $name, 'qty' => $qty,
                'uom' => $uom, 'estimated_unit_price' => $price, 'estimated_total' => $total,
                'notes' => $lineNotes === '' ? null : $lineNotes];
        }
        // Bound the aggregate before any SQL insert, not only each individual line.
        FundRequestV2Estimate::sum(array_values(array_filter(array_column($items, 'estimated_total'), static fn ($v) => $v !== null)));
        return ['mode' => 'PENGAJUAN', 'category_code' => $category, 'scope_type' => $scope,
            'company_code' => $company, 'outlet_id' => $scope === 'OUTLET' ? $outlet : null,
            'request_note' => $notes, 'ga_ticket_reference' => $reference,
            'needed_on' => $neededOn !== '' ? $neededOn : null, 'items' => $items];
    }
}
