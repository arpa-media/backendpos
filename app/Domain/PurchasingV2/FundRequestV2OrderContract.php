<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use App\Support\PurchasingV2\FundRequestV2Estimate;
use DomainException;

/** Pure calculation and snapshot validation, intentionally independent of Finance GL. */
final class FundRequestV2OrderContract
{
    /** @param iterable<object> $items @return array{lines:array,total:string} */
    public static function snapshot(iterable $items): array
    {
        $lines = []; $totals = []; $seen = [];
        foreach ($items as $item) {
            $lineNo = (int) $item->line_no;
            if ($lineNo < 1 || isset($seen[$lineNo])) {
                throw new DomainException('Nomor baris PR tidak valid atau duplikat.');
            }
            $seen[$lineNo] = true;
            if ($item->estimated_unit_price === null || $item->estimated_total === null) {
                throw new DomainException('Estimasi item belum lengkap; Aset/Service harus diproses GA sebelum PO.');
            }
            try {
                $amount = FundRequestV2Estimate::item((string) $item->qty, (string) $item->estimated_unit_price);
            } catch (\InvalidArgumentException $e) {
                throw new DomainException('Nominal PR tidak valid.', previous: $e);
            }
            if (self::money((string) $item->estimated_total) !== $amount['total']) {
                throw new DomainException('Nilai item PR tidak konsisten dengan Qty × Estimasi Harga.');
            }
            $name = trim((string) $item->item_name);
            $uom = trim((string) $item->uom);
            if ($name === '' || $uom === '') throw new DomainException('Item atau UoM kosong.');
            $lines[] = [
                'line_no' => $lineNo, 'name' => $name, 'qty' => $amount['qty'], 'uom' => $uom,
                'unit_price' => $amount['price'], 'line_total' => $amount['total'],
                'notes' => (string) ($item->notes ?? ''),
            ];
            $totals[] = $amount['total'];
        }
        if (!$lines) throw new DomainException('PR tidak memiliki item.');
        if (count($lines) > 200) throw new DomainException('PR melebihi 200 item.');
        usort($lines, fn ($a, $b) => $a['line_no'] <=> $b['line_no']);
        $total = FundRequestV2Estimate::sum($totals);
        if ($total === '0.00') throw new DomainException('PO tidak boleh diterbitkan dengan total nol.');
        return ['lines' => $lines, 'total' => $total];
    }

    public static function money(string $amount): string
    {
        if (!preg_match('/^\d{1,18}(?:\.\d{1,2})?$/D', $amount)) {
            throw new DomainException('Format nominal PR tidak valid.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        return (ltrim($whole, '0') ?: '0') . '.' . str_pad($fraction, 2, '0');
    }

    public static function assertReviewerSnapshot(object $review, object $task, string $requestId, string $company): array
    {
        $metadata = (array) ($task->metadata ?? []);
        if (($metadata['review_id'] ?? '') !== (string) $review->id
            || (string) $review->request_id !== $requestId
            || (string) $review->decision !== 'APPROVE'
            || (string) $review->approval_task_id === ''
            || (string) ($metadata['company_code'] ?? '') !== $company
            || empty($review->funding_treasury_account_id)
            || empty($review->needed_on) || empty($review->estimated_payment_on)) {
            throw new DomainException('Snapshot reviewer tidak cocok dengan tugas Finance Approval.');
        }
        $account = is_array($review->funding_account_snapshot)
            ? $review->funding_account_snapshot
            : json_decode((string) ($review->funding_account_snapshot ?? '{}'), true);
        if (!is_array($account) || ($account['company_code'] ?? '') !== $company
            || ($account['id'] ?? '') !== (string) $review->funding_treasury_account_id
            || empty($account['finance_coa_id'])) {
            throw new DomainException('Snapshot rekening reviewer tidak sesuai PT atau rekening sumber dana.');
        }
        return $account;
    }
}
