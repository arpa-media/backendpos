<?php

namespace App\Services\Reporting;

/**
 * Pure aggregator for the report-portal CSV: SQL rows are already grouped by
 * business date, channel and payment snapshot. Never turn missing index rows
 * into artificial zero-valued daily summaries.
 */
final class ReportPortalSummaryAccumulatorV5I15
{
    private array $daily = [];
    private array $channels = [];
    private array $payments = [];

    private const SALES_FIELDS = [
        'transaction', 'gross_sales', 'discount', 'net_sales', 'tax',
        'rounding', 'total_collected',
        'tunai', 'qris_bca', 'edc_bca', 'tf_bca',
        'qris_bri', 'edc_bri', 'tf_bri', 'gofood', 'grabfood', 'debit_card',
    ];

    public function addSaleAggregate(object|array $record, bool $includeLegacyPayment = true): void
    {
        $row = (array) $record;
        $date = (string) ($row['business_date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
            throw new \UnexpectedValueException('Business date tidak valid pada Omzet Summary.');
        }
        $daily = &$this->dailyRow($date);
        foreach (['transaction', 'gross_sales', 'discount', 'net_sales', 'tax', 'rounding', 'total_collected'] as $field) {
            $daily[$field] += (int) round((float) ($row[$field] ?? 0));
        }

        if ($includeLegacyPayment) {
        $bucket = (string) ($row['payment_bucket'] ?? '');
        if (in_array($bucket, self::SALES_FIELDS, true) && !in_array($bucket, ['transaction', 'gross_sales', 'discount', 'net_sales', 'tax', 'rounding', 'total_collected'], true)) {
            $daily[$bucket] += (int) round((float) ($row['gross_sales'] ?? 0));
        }
        }

        $channel = (string) ($row['channel_name'] ?? '-');
        $this->channels[$channel] ??= ['channel' => $channel, 'trx_count' => 0, 'gross_sales' => 0];
        $this->channels[$channel]['trx_count'] += (int) ($row['transaction'] ?? 0);
        $this->channels[$channel]['gross_sales'] += (int) round((float) ($row['gross_sales'] ?? 0));

        if (!$includeLegacyPayment) return;
        $this->accumulatePayment($row, (int) round((float) ($row['gross_sales'] ?? 0)));
    }

    public function addPaymentAggregate(object|array $record): void
    {
        $row = (array) $record;
        $date = (string) ($row['business_date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) throw new \UnexpectedValueException('Invalid payment business date.');
        $daily = &$this->dailyRow($date);
        $amount = (int) round((float) ($row['payment_amount'] ?? 0));
        $daily['total_collected'] += $amount;
        $bucket = (string) ($row['payment_bucket'] ?? '');
        if (in_array($bucket, ['tunai','qris_bca','edc_bca','tf_bca','qris_bri','edc_bri','tf_bri','gofood','grabfood','debit_card'], true)) $daily[$bucket] += $amount;
        $this->accumulatePayment($row, $amount);
    }

    private function accumulatePayment(array $row, int $amount): void
    {
        $paymentName = (string) ($row['payment_name'] ?? '-');
        $paymentType = (string) ($row['payment_type'] ?? '');
        $key = $paymentName . "\0" . $paymentType;
        $this->payments[$key] ??= [
            'payment_method_name' => $paymentName, 'payment_method_type' => $paymentType,
            'trx_count' => 0, 'gross_sales' => 0,
        ];
        $this->payments[$key]['trx_count'] += (int) ($row['transaction'] ?? 0);
        $this->payments[$key]['gross_sales'] += $amount;
    }

    public function addItemAggregate(object|array $record): void
    {
        $row = (array) $record;
        $date = (string) ($row['business_date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
            throw new \UnexpectedValueException('Business date item tidak valid pada Omzet Summary.');
        }
        $daily = &$this->dailyRow($date);
        $daily['item_sold'] += (int) round((float) ($row['item_sold'] ?? 0));
    }

    public function result(string $dateFrom, string $dateTo): array
    {
        $dailyRows = [];
        $totals = ['gross_sales' => 0, 'transaction_count' => 0, 'items_sold' => 0, 'avg_ticket' => 0];

        $from = new \DateTimeImmutable($dateFrom);
        $to = new \DateTimeImmutable($dateTo);
        for ($date = $from; $date <= $to; $date = $date->modify('+1 day')) {
            $dateKey = $date->format('Y-m-d');
            $row = $this->daily[$dateKey] ?? $this->emptyDaily($dateKey);
            $row['avg_ticket'] = $row['transaction'] > 0 ? intdiv($row['gross_sales'], $row['transaction']) : 0;
            $dailyRows[] = $row;
            $totals['gross_sales'] += $row['gross_sales'];
            $totals['transaction_count'] += $row['transaction'];
            $totals['items_sold'] += $row['item_sold'];
        }
        $totals['avg_ticket'] = $totals['transaction_count'] > 0
            ? intdiv($totals['gross_sales'], $totals['transaction_count']) : 0;

        $channels = array_values($this->channels);
        $payments = array_values($this->payments);
        usort($channels, static fn ($a, $b) => ($b['gross_sales'] <=> $a['gross_sales']) ?: strcmp($a['channel'], $b['channel']));
        usort($payments, static fn ($a, $b) => ($b['gross_sales'] <=> $a['gross_sales']) ?: strcmp($a['payment_method_name'], $b['payment_method_name']));

        return [
            'metrics' => $totals,
            'by_channel' => $channels,
            'by_payment' => $payments,
            'daily_rows' => $dailyRows,
        ];
    }

    private function &dailyRow(string $date): array
    {
        if (!isset($this->daily[$date])) {
            $this->daily[$date] = $this->emptyDaily($date);
        }
        return $this->daily[$date];
    }

    private function emptyDaily(string $date): array
    {
        $row = ['date' => $date, 'item_sold' => 0, 'avg_ticket' => 0];
        foreach (self::SALES_FIELDS as $field) {
            $row[$field] = 0;
        }
        return $row;
    }
}
