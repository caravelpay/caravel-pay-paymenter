<?php

namespace Paymenter\Extensions\Gateways\CaravelPay;

require_once __DIR__ . '/lib/caravel-php/autoload.php';
require_once __DIR__ . '/lib/caravel-kit/autoload.php';
require_once __DIR__ . '/src/PaymenterLedger.php';

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Gateway;
use App\Exceptions\DisplayException;
use App\Models\Invoice;
use CaravelPay\Currency;
use CaravelPay\FeeMode;
use CaravelPay\Kit\ConnectException;
use CaravelPay\Kit\Gateway as CaravelGateway;
use CaravelPay\Kit\PdoStorage;
use CaravelPay\Paymenter\PaymenterLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Caravel Pay for Paymenter: card, Apple Pay, Google Pay and USDC, paid out to your own Polygon
 * wallet, minus the 2% Caravel fee. pay() returns the hosted checkout URL; webhook() verifies, re-fetches the
 * checkout and records the payment with ExtensionHelper::addPayment().
 */
#[ExtensionMeta(name: 'Caravel Pay', description: 'Card, Apple Pay, Google Pay and USDC. Payouts go to your Polygon wallet, minus the 2% Caravel fee.', version: '1.2.3', author: 'Caravel Pay', url: 'https://caravelpay.app/docs/integrations.html#paymenter')]
class CaravelPay extends Gateway
{
    const VERSION = '1.2.3';

    public function boot()
    {
        require __DIR__ . '/routes.php';
    }

    public function getConfig($values = [])
    {
        return [
            [
                'name' => 'payout_address',
                'label' => 'Payout wallet (Polygon)',
                'type' => 'text',
                'description' => 'Your Polygon address (0x…). Every payout is sent here, minus the 2% Caravel fee. Saving connects to Caravel Pay; a new wallet gets new API keys.',
                'required' => true,
            ],
            [
                'name' => 'contact_email',
                'label' => 'Contact email',
                'type' => 'text',
                'description' => 'Optional. For operational notices from Caravel Pay. Never used to log in.',
                'required' => false,
            ],
            [
                'name' => 'fee_mode',
                'label' => 'Who pays the fees',
                'type' => 'select',
                'options' => FeeMode::labels(),
                'default' => FeeMode::SELLER,
                'description' => FeeMode::help(),
                'required' => false,
            ],
            [
                'name' => 'fx_buffer',
                'label' => Currency::bufferLabel(),
                'type' => 'text',
                'default' => '0',
                'description' => Currency::bufferHelp(),
                'required' => false,
            ],
            // 1.2.3: test checkouts in the sandbox (no real payment).
            [
                'name' => 'test_mode',
                'label' => 'Test mode',
                'type' => 'checkbox',
                'description' => 'Create test checkouts (no real payment). The payment page shows a test panel instead of payment options, and Paymenter gets the same signed webhooks, marked as test; a test checkout never marks an invoice paid. While it is on, only staff accounts (with an admin role) see Caravel Pay. Turn it off before taking real payments.',
                'required' => false,
            ],
        ];
    }

    /** Gateway created: connect now, matching EditGateway::updated(). */
    public function enabled($extension = null)
    {
        $this->connectOnSave();
    }

    /** Settings saved: connect now, so problems show up here rather than at the first payment. */
    public function updated($extension = null)
    {
        $this->connectOnSave();
    }

    private function connectOnSave(): void
    {
        try {
            $this->caravel()->ensureConnected();
        } catch (ConnectException $e) {
            (new PaymenterLedger())->log('error', 'Connecting to Caravel Pay failed: ' . $e->getMessage());
            if (class_exists(\Filament\Notifications\Notification::class)) {
                \Filament\Notifications\Notification::make()
                    ->title('Caravel Pay connection failed')
                    ->body($e->getMessage())
                    ->danger()
                    ->send();
            }
        }
    }

    /** Offered for invoices in US dollars and in the currencies Caravel Pay converts (EUR, GBP, SEK, JPY and more). */
    public function canUseGateway($total, $currency, $type, $items = [])
    {
        // Test mode (1.2.3): only staff see it, so a client never reaches a test checkout.
        if ($this->testMode() && !self::isStaff()) {
            return false;
        }
        return Currency::isSupported(Currency::code($currency));
    }

    /** Test mode: the setting as saved (a ticked checkbox). */
    public function testMode(): bool
    {
        return in_array((string) $this->config('test_mode'), ['1', 'on', 'true', 'yes'], true);
    }

    /** A logged-in staff account: Paymenter gives admin users a role (clients have none). */
    public static function isStaff(): bool
    {
        if (defined('CARAVEL_PAY_TESTING') && isset($GLOBALS['caravel_staff'])) {
            return (bool) $GLOBALS['caravel_staff'];
        }
        try {
            $user = function_exists('auth') ? auth()->user() : null;
        } catch (\Throwable $e) {
            return false;
        }
        return null !== $user && !empty($user->role_id);
    }

    /**
     * @return string The hosted checkout URL (Paymenter redirects the client to it).
     */
    public function pay(Invoice $invoice, $total)
    {
        if ($this->testMode() && !self::isStaff()) {
            throw new DisplayException('This payment method is not available yet.');
        }
        $ledger = new PaymenterLedger();
        $state = $ledger->invoice((string) $invoice->id);
        // US dollars are charged as they are; another supported currency is converted by Caravel Pay at checkout
        // (the hosted page shows both prices before the client pays).
        if (null === $state || null === $this->caravel($ledger)->chargeCurrency($state)) {
            throw new DisplayException('This invoice\'s currency can\'t be paid with Caravel Pay.');
        }
        $back = route('invoices.show', $invoice);
        $result = $this->caravel($ledger)->startPayment($state, $back, $back);
        if (!isset($result['redirect'])) {
            throw new DisplayException($result['message']);
        }
        return $result['redirect'];
    }

    public function webhook(Request $request)
    {
        $urls = [route('extensions.gateways.caravelpay.webhook')];
        $uri = (string) $request->getRequestUri();
        if ('' !== $uri && '/' === $uri[0]) {
            $urls[] = $uri;
        }
        $result = $this->caravel()->handleWebhook((string) $request->getContent(), $request->headers->all(), $urls);
        return response()->json($result['body'], $result['status'])->header('Cache-Control', 'no-store');
    }

    /** The kit gateway for the saved settings. */
    public function caravel(?PaymenterLedger $ledger = null): CaravelGateway
    {
        $site = rtrim((string) url('/'), '/') . '/';
        $config = [
            'platform' => 'paymenter',
            'platform_name' => 'Paymenter',
            'version' => self::VERSION,
            'payout_address' => trim((string) $this->config('payout_address')),
            'email' => trim((string) $this->config('contact_email')),
            // Who pays the fees: the saved select value; anything else (or nothing saved yet) is the default.
            'fee_mode' => (string) $this->config('fee_mode'),
            // The margin on the converted amount of an invoice in another currency (default 0).
            'fx_buffer' => (string) $this->config('fx_buffer'),
            'test_mode' => $this->testMode(),
            'site_url' => $site,
            'callback_url' => route('extensions.gateways.caravelpay.webhook'),
        ];
        $base = config('services.caravelpay.api_base');
        if (is_string($base) && '' !== $base) {
            $config['api_base'] = $base;
        }
        $test = config('services.caravelpay.testing');
        if (is_array($test)) {
            $config = $test + $config; // Tests only: transport and clock.
        }
        $storage = new PdoStorage(DB::connection()->getPdo(), 'caravelpay_', 'encrypt', 'decrypt');
        return new CaravelGateway($storage, null !== $ledger ? $ledger : new PaymenterLedger(), $config);
    }
}
