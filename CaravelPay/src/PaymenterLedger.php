<?php

namespace CaravelPay\Paymenter;

use App\Helpers\ExtensionHelper;
use App\Models\Invoice as InvoiceModel;
use CaravelPay\Amount;
use CaravelPay\Checkout;
use CaravelPay\Kit\Invoice;
use CaravelPay\Kit\Ledger;
use Illuminate\Support\Facades\Log;

/**
 * Paymenter side of the payment flow: invoices through the Invoice model, payments through
 * ExtensionHelper::addPayment() (idempotent per transaction id), messages in the Laravel log.
 */
final class PaymenterLedger implements Ledger
{
    const GATEWAY = 'CaravelPay';

    public function invoice(string $ref): ?Invoice
    {
        $model = preg_match('/^[1-9][0-9]{0,18}$/D', $ref) ? InvoiceModel::find((int) $ref) : null;
        if (!$model) {
            return null;
        }
        $platform = (string) $model->status;
        $map = ['pending' => Invoice::UNPAID, 'paid' => Invoice::PAID, 'cancelled' => Invoice::CANCELLED];
        try {
            $remaining = Amount::normalize(is_string($model->remaining) ? $model->remaining : (float) $model->remaining);
        } catch (\Throwable $e) {
            $remaining = '0.00';
        }
        $currency = strtoupper((string) $model->currency_code);
        $email = isset($model->user) && isset($model->user->email) ? (string) $model->user->email : null;
        $status = isset($map[$platform]) ? $map[$platform] : Invoice::OTHER;
        if (Invoice::UNPAID === $status && '0.00' === $remaining) {
            $status = Invoice::PAID;
        }
        return new Invoice($ref, $status, $remaining, $currency, 'USD' === $currency ? $remaining : '', $email, $platform);
    }

    public function recordPayment(Invoice $invoice, array $checkout, string $txHash, string $nativeAmount, string $fee): bool
    {
        ExtensionHelper::addPayment((int) $invoice->ref, self::GATEWAY, $nativeAmount, $fee, $txHash);
        $payouts = [];
        foreach (Checkout::payouts($checkout) as $payout) {
            $payouts[] = $payout['amount'] . ' ' . $payout['asset'] . ', ' . Checkout::explorerUrl($payout['tx_hash']);
        }
        $this->log('info', 'Invoice ' . $invoice->ref . ' paid (checkout ' . $checkout['id'] . '). Payout: ' . implode('; ', $payouts) . '.');
        return true;
    }

    public function flag(Invoice $invoice, string $status, string $message): void
    {
        $this->log('expired' === $status ? 'info' : 'warning', 'Invoice ' . $invoice->ref . ': ' . $message);
    }

    public function log(string $level, string $message, array $context = []): void
    {
        $method = in_array($level, ['info', 'warning', 'error'], true) ? $level : 'info';
        Log::$method('Caravel Pay: ' . $message, $context);
    }
}
