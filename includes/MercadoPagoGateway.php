<?php

namespace MercadoPagoFluentCart;


use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\Status;
use FluentCart\Framework\Support\Arr;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Helpers\CartCheckoutHelper;
use FluentCart\Api\CurrencySettings;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Services\Payments\PaymentInstance;
use FluentCart\App\Modules\PaymentMethods\Core\AbstractPaymentGateway;
use FluentCart\App\Services\PluginInstaller\PaymentAddonManager;
use MercadoPagoFluentCart\Settings\MercadoPagoSettingsBase;
use MercadoPagoFluentCart\Refund\MercadoPagoRefund;
use MercadoPagoFluentCart\API\MercadoPagoAPI;

if (!defined('ABSPATH')) {
    exit;
}

class MercadoPagoGateway extends AbstractPaymentGateway
{
    private $methodSlug = 'mercado_pago';
    private $addonSlug = 'mercado-pago-for-fluent-cart';
    private $addonFile = 'mercado-pago-for-fluent-cart/mercado-pago-for-fluent-cart.php';

    public array $supportedFeatures = [
        'payment',
        'refund',
        'webhook',
        'manual_subscription',
    ];

    public function __construct()
    {
        parent::__construct(
            new MercadoPagoSettingsBase(),
        );
    }

    public function meta(): array
    {
        $logo = MERCADOPAGO_FCT_PLUGIN_URL . 'assets/images/mercado-pago-logo.svg';
        $logoLight = MERCADOPAGO_FCT_PLUGIN_URL . 'assets/images/mercado-pago-logo-light.svg';
        $addonStatus = PaymentAddonManager::getAddonStatus($this->addonSlug, $this->addonFile);

        return [
            'title' => __('Mercado Pago', 'mercado-pago-for-fluent-cart'),
            'route' => $this->methodSlug,
            'slug' => $this->methodSlug,
            'label' => 'Mercado Pago',
            'admin_title' => 'Mercado Pago',
            'description' => __('Pay securely with Mercado Pago - Card, Pix, Boleto, and more', 'mercado-pago-for-fluent-cart'),
            'logo' => $logo,
            'logo_light' => $logoLight,
            'tag' => 'beta',
            'icon' => $logo,
            'brand_color' => '#009EE3',
            'status' => $this->settings->get('is_active') === 'yes',
            'upcoming' => false,
            'is_addon' => true,
            'addon_source' => [
                'type' => 'github',
                'link' => 'https://github.com/WPManageNinja/mercado-pago-for-fluent-cart/releases/latest',
                'slug' => $this->addonSlug,
                'file' => $this->addonFile,
                'is_installed' => true,
            ],
            'addon_status' => $addonStatus,
            'supported_features' => $this->supportedFeatures,
        ];
    }

    public function boot()
    {
        (new Webhook\MercadoPagoWebhook())->init();

        add_filter('fluent_cart/payment_methods/mercado_pago_settings', [$this, 'getSettings'], 10, 2);

        (new Confirmations\MercadoPagoConfirmations())->init();
        add_filter('fluent_cart/payment_methods_with_custom_checkout_buttons', function ($methods) {
            $methods[] = 'mercado_pago';
            return $methods;
        });

        add_filter('fluent_cart/order/can_auto_cancel', [$this, 'confirmAutoCancel'], 10, 2);
        add_filter('fluent_cart/order/can_auto_cancel', [$this, 'keepSwitchedOrder'], 999, 2);

        // Transactions older than this may have used a mode that was never saved.
        if (!get_option(MercadoPagoHelper::MODES_SINCE_OPTION)) {
            add_option(MercadoPagoHelper::MODES_SINCE_OPTION, time());
        }
    }

    /**
     * Allow auto-cancel only when Mercado Pago shows that no payment of the order was, or may still be, paid.
     *
     * @param bool $canCancel
     * @param array $args ['order' => Order, 'transactions' => OrderTransaction[]]
     * @return bool
     */
    public function confirmAutoCancel($canCancel, $args)
    {
        $order = Arr::get($args, 'order');

        if (!$order || $order->payment_method !== $this->methodSlug) {
            return $canCancel;
        }

        $hasRemoteSubscription = Subscription::query()
            ->where('parent_order_id', $order->id)
            ->whereNotNull('vendor_subscription_id')
            ->where('vendor_subscription_id', '!=', '')
            ->exists();

        if ($hasRemoteSubscription) {
            return false;
        }

        foreach (Arr::get($args, 'transactions', []) as $transaction) {
            if (!$this->isPaymentClosed($transaction)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A switch to another gateway keeps the transaction row, so a boleto or PIX code from before it can
     * still be paid, and the new gateway knows nothing about it.
     *
     * @param bool $canCancel
     * @param array $args ['order' => Order, 'transactions' => OrderTransaction[]]
     * @return bool
     */
    public function keepSwitchedOrder($canCancel, $args)
    {
        $order = Arr::get($args, 'order');

        if (!$order || $order->payment_method === $this->methodSlug) {
            return $canCancel;
        }

        foreach (Arr::get($args, 'transactions', []) as $transaction) {
            if (Arr::get((array) $transaction->meta, MercadoPagoHelper::MODES_META_KEY)) {
                return false;
            }
        }

        return $canCancel;
    }

    private function isPaymentClosed(OrderTransaction $transaction): bool
    {
        if ($transaction->payment_method !== $this->methodSlug || !$transaction->uuid) {
            return false;
        }

        // getAccessToken() treats any unknown mode as live.
        if (!in_array($transaction->payment_mode, ['test', 'live'], true)) {
            return false;
        }

        $createdAt = strtotime($transaction->created_at . ' UTC');
        if (!$createdAt) {
            return false;
        }

        // The search defaults to the last 3 months and refuses a range of 365 days or more.
        $days = (int) floor((time() - $createdAt) / DAY_IN_SECONDS) + 1;
        if ($days < 1 || $days >= 365) {
            return false;
        }

        // Payments are created in the store's mode at that time, which a retry or a payment link can leave
        // different from the mode saved on the transaction.
        $modesSince = (int) get_option(MercadoPagoHelper::MODES_SINCE_OPTION);
        $usedModes = (array) Arr::get((array) $transaction->meta, MercadoPagoHelper::MODES_META_KEY, []);
        $paymentIds = [];
        foreach (['test', 'live'] as $mode) {
            if ($mode !== $transaction->payment_mode && !$this->settings->get($mode . '_access_token')) {
                // Without its keys a mode can't be searched, so skip it only when no payment was sent in it.
                if (!$modesSince || $createdAt <= $modesSince || in_array($mode, $usedModes, true)) {
                    return false;
                }
                continue;
            }

            $closedIds = $this->getClosedPaymentIds($transaction->uuid, $days, $mode);
            if ($closedIds === null) {
                return false;
            }

            $paymentIds = array_merge($paymentIds, $closedIds);
        }

        return !$transaction->vendor_charge_id || in_array((string) $transaction->vendor_charge_id, $paymentIds, true);
    }

    /**
     * @return string[]|null Ids of the payments found, null when one is not closed or the search is not conclusive.
     */
    private function getClosedPaymentIds(string $uuid, int $days, string $mode): ?array
    {
        $response = MercadoPagoAPI::getMercadoPagoObject('v1/payments/search', [
            'external_reference' => $uuid,
            'range'              => 'date_created',
            'begin_date'         => 'NOW-' . $days . 'DAYS',
            'end_date'           => 'NOW',
            'sort'               => 'date_created',
            'criteria'           => 'desc',
        ], (string) $this->settings->getAccessToken($mode));

        if (is_wp_error($response) || !is_array($response)) {
            return null;
        }

        $payments = Arr::get($response, 'results');
        $total = Arr::get($response, 'paging.total');

        // A total above the results read means another page may hold a paid payment.
        if (!is_array($payments) || !is_numeric($total) || (int) $total !== count($payments)) {
            return null;
        }

        $paymentIds = [];
        foreach ($payments as $payment) {
            if (Arr::get($payment, 'external_reference') !== $uuid) {
                return null;
            }

            if (!in_array(Arr::get($payment, 'status'), ['rejected', 'cancelled', 'expired'], true)) {
                return null;
            }

            $paymentIds[] = (string) Arr::get($payment, 'id');
        }

        return $paymentIds;
    }

    public function makePaymentFromPaymentInstance(PaymentInstance $paymentInstance)
    {
        $paymentArgs = [
            'success_url' => $this->getSuccessUrl($paymentInstance->transaction),
            'cancel_url' => $this->getCancelUrl(),
        ];

        $this->maybeConvertToManualSubscription($paymentInstance);

        return (new Onetime\MercadoPagoProcessor())->handleSinglePayment($paymentInstance, $paymentArgs);
    }

    public function isCurrencySupported(): bool
    {
        return in_array(strtoupper((string) CurrencySettings::get('currency')), MercadoPagoHelper::getSupportedCurrencies(), true);
    }

    public function getOrderInfo($data)
    {
        MercadoPagoHelper::checkCurrencySupport(CurrencySettings::get('currency'));

        $publicKey = (new Settings\MercadoPagoSettingsBase())->getPublicKey();

        if (empty($publicKey)) {
            wp_send_json([
                'status' => 'failed',
                'message' => __('No valid Public Key found!', 'mercado-pago-for-fluent-cart')
            ], 422);
        }

        $cart = CartHelper::getCart();
        if (!$cart) {
            wp_send_json([
                'status' => 'failed',
                'message' => __('Your cart could not be found. Please reload the page.', 'mercado-pago-for-fluent-cart')
            ], 422);
        }

        $checkOutHelper = CartCheckoutHelper::make();

        $items = $checkOutHelper->getItems();
        $hasSubscription = $this->validateSubscriptions($items);

        $paymentArgs['public_key'] = $publicKey;
        $paymentArgs['locale'] = MercadoPagoHelper::determineLocale(CurrencySettings::get('currency'));
        // $paymentArgs['boleto_payment_enabled'] = $this->settings->get('boleto_payment_enabled') == 'yes';

        $paymentDetails = $this->getPaymentIntent($cart);


        // wallet support is disabled for now
        // $preference = $this->createPreference($items, $shippingCharge, Arr::get($tax, 'tax_total', 0));


        // if (!is_wp_error($preference)) {
        //     $paymentArgs['preference_id'] = Arr::get($preference, 'id', '');
        // }

        wp_send_json([
            'status' => 'success',
            'message' => __('Order info retrieved!', 'mercado-pago-for-fluent-cart'),
            'payment_args' => $paymentArgs,
            'intent' => $paymentDetails,
        ], 200);

    }

    /**
     * The payment form must show what the processor charges: the cart total with fees, shipping and tax.
     */
    public function getPaymentIntent($cart)
    {
        return [
            'mode' => 'payment',
            'amount' => MercadoPagoHelper::formatAmount($cart->getEstimatedTotal(), CurrencySettings::get('currency')),
            'currency' => strtoupper(CurrencySettings::get('currency')),
            'payer_email' => $cart->customer->email ?? ''
        ];
    }

    public function createPreference($cartItems, $shippingCharge = 0, $tax = 0)
    {
        $cart = CartHelper::getCart();
        $items = [];
        foreach ($cartItems as $item) {
            $items[] = [
                'title' => Arr::get($item, 'post_title', ''),
                'quantity' => Arr::get($item, 'quantity', 1),
                'unit_price' => MercadoPagoHelper::formatAmount(Arr::get($item, 'line_total', 0) / Arr::get($item, 'quantity', 1), CurrencySettings::get('currency')),
            ];
        }

        if ($shippingCharge > 0) {
            $items[] = [
                'title' => __('Shipping Charge', 'mercado-pago-for-fluent-cart'),
                'quantity' => 1,
                'unit_price' => MercadoPagoHelper::formatAmount($shippingCharge, CurrencySettings::get('currency')),
            ];
        }

        if ($tax > 0) {
            $items[] = [
                'title' => __('Tax', 'mercado-pago-for-fluent-cart'),
                'quantity' => 1,
                'unit_price' => MercadoPagoHelper::formatAmount($tax, CurrencySettings::get('currency')),
            ];
        }



        return MercadoPagoAPI::createMercadoPagoObject('/checkout/preferences', [
            'items' => $items,
            // 'auto_return' => 'approved',
            // 'back_urls' => [
            //     'success' => $this->getSuccessUrl($paymentInstance->transaction),
            //     'failure' => $this->getCancelUrl(),
            //     'pending' => $this->getSuccessUrl($paymentInstance->transaction),
            // ],
            'notification_url' => self::webhookUrl(),
            'external_reference' => $cart->cart_hash,
        ]);
    }




    public function handleIPN(): void
    {
        (new Webhook\MercadoPagoWebhook())->verifyAndProcess();
    }

    public function getEnqueueScriptSrc($hasSubscription = 'no'): array
    {
        return [
            [
                'handle' => 'mercadopago-sdk-js',
                'src' => 'https://sdk.mercadopago.com/js/v2',
                'version' => MERCADOPAGO_FCT_VERSION
            ],
            [
                'handle' => 'mercadopago-fluent-cart-checkout-handler',
                'src' => MERCADOPAGO_FCT_PLUGIN_URL . 'assets/mercado-pago-checkout.js',
                'version' => MERCADOPAGO_FCT_VERSION,
                'deps' => ['mercadopago-sdk-js']
            ]
        ];
    }

    public function getEnqueueStyleSrc(): array
    {
        return [
            [
                'handle' => 'mercadopago-fluent-cart-checkout-styles',
                'src' => MERCADOPAGO_FCT_PLUGIN_URL . 'assets/mercado-pago-checkout.css',
                'version' => MERCADOPAGO_FCT_VERSION,
            ]
        ];
    }

    public function getLocalizeData(): array
    {
        return [
            'fct_mercadopago_data' => [
                'public_key' => $this->settings->getPublicKey(),
                'translations' => [
                    'Processing payment...' => __('Processing payment...', 'mercado-pago-for-fluent-cart'),
                    'Pay Now' => __('Pay Now', 'mercado-pago-for-fluent-cart'),
                    'Place Order' => __('Place Order', 'mercado-pago-for-fluent-cart'),
                    'Loading Payment Processor...' => __('Loading Payment Processor...', 'mercado-pago-for-fluent-cart'),
                    'Available payment methods on Checkout' => __('Available payment methods on Checkout', 'mercado-pago-for-fluent-cart'),
                    'Cards' => __('Cards', 'mercado-pago-for-fluent-cart'),
                    'Pix' => __('Pix', 'mercado-pago-for-fluent-cart'),
                    'Boleto' => __('Boleto', 'mercado-pago-for-fluent-cart'),
                    'Something went wrong' => __('Something went wrong', 'mercado-pago-for-fluent-cart'),
                    'Confirm After Payment' => __('Confirm After Payment', 'mercado-pago-for-fluent-cart'),
                    'An error occurred while loading Mercado Pago.' => __('An error occurred while loading Mercado Pago.', 'mercado-pago-for-fluent-cart'),
                ],
                'nonce' => wp_create_nonce('mercadopago_fct_nonce')
            ]
        ];
    }

    public function webHookPaymentMethodName()
    {
        return $this->getMeta('route');
    }

    public function getTransactionUrl($url, $data): string
    {
        

        $transaction = Arr::get($data, 'transaction', null);

        $suffixMap = [
            'BRL' => 'br',
            'MXN' => 'mx',
            'COP' => 'co',
            'CLP' => 'cl',
            'ARS' => 'ar',
            'PEN' => 'pe',
            'UYU' => 'uy',
            'USD' => 'ec',
        ];
        $suffix = Arr::get($suffixMap, $transaction->currency, '');

        if ($suffix) {
            $domain = 'https://www.mercadopago.com.' . $suffix;
        } else {
            $domain = 'https://www.mercadopago.com';
        }

        if (!$transaction) {
            return $domain . '/activities';
        }

        $suffix = strtolower($transaction->currency);
        if ($transaction->status === status::TRANSACTION_REFUNDED) {
            return $domain . '/activities';
        }

        return $domain . '/activities';
    }

    public function getSubscriptionUrl($url, $data): string
    {
        $subscription = Arr::get($data, 'subscription', null);
        $suffixMap = [
            'BRL' => 'br',
            'MXN' => 'mx',
            'COP' => 'co',
            'CLP' => 'cl',
            'ARS' => 'ar',
            'PEN' => 'pe',
            'VE' => 've',
        ];
        $suffix = Arr::get($suffixMap, $subscription->currency, '');

        if ($suffix) {
            $domain = 'https://www.mercadopago.com.' . $suffix;
        } else {
            $domain = 'https://www.mercadopago.com';
        }

        if (!$subscription || !$subscription->vendor_customer_id) {
            return $domain . '/subscription-plans/list';
        }

        return $domain . '/subscription-plans/subscription-details?id=' . $subscription->vendor_subscription_id;
    }

    public function processRefund($transaction, $amount, $args)
    {
        if (!$amount) {
            return new \WP_Error(
                'mercadopago_refund_error',
                __('Refund amount is required.', 'mercado-pago-for-fluent-cart')
            );
        }

        return MercadoPagoRefund::processRemoteRefund($transaction, $amount, $args);

    }

    public static function webhookUrl(): string
    {
        return site_url('?fluent-cart=fct_payment_listener_ipn&method=mercado_pago');
    }

    public function getWebhookInstructions(): array
    {
        $webhook_url = site_url('?fluent-cart=fct_payment_listener_ipn&method=mercado_pago');
        $configureLink = 'https://www.mercadopago.com/developers/panel/app';

        $svg    = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor"><path d="M10 6V8H5V19H16V14H18V20C18 20.5523 17.5523 21 17 21H4C3.44772 21 3 20.5523 3 20V7C3 6.44772 3.44772 6 4 6H10ZM21 3V11H19L18.9999 6.413L11.2071 14.2071L9.79289 12.7929L17.5849 5H13V3H21Z"></path></svg>';

        /* translators: %1$s: "Mercado Pago Developer Dashboard" link with icon */
        $step = fn($url) => \sprintf(
            '<p>%s</p>',
            \sprintf(
                __('Click %1$s', 'mercado-pago-for-fluent-cart'),
                \sprintf('<a href="%s" target="_blank">%s %s</a>', $url, __('Mercado Pago Developer Dashboard', 'mercado-pago-for-fluent-cart'), $svg)
            )
        );

        return [
            'title'       => __('Webhook URL', 'mercado-pago-for-fluent-cart'),
            'webhook_url' => $webhook_url,
            'description' => __('You should configure your Mercado Pago Developer Dashboard', 'mercado-pago-for-fluent-cart'),
            'steps'       => [
                'title' => __('How to configure?', 'mercado-pago-for-fluent-cart'),
                'list'  => [
                    __('Go to Your integrations &rarr; Select your application &rarr; Webhooks', 'mercado-pago-for-fluent-cart'),
                    $step($configureLink),
                    __('Enter the webhook URL above in "Production mode URL" or "Test mode URL"', 'mercado-pago-for-fluent-cart'),
                    __('Click Save - A secret signature will be generated', 'mercado-pago-for-fluent-cart'),
                ],
            ],
            'events' => [
                'title' => __('Select these events', 'mercado-pago-for-fluent-cart'),
                'list'  => [
                    'Payments',
                    'Orders',
                    'Plans and Subscriptions',
                ],
            ],
            'webhook_notice' => [
                'title' => __('Important', 'mercado-pago-for-fluent-cart'),
                'description'  => __(' Copy the generated secret signature and paste it in the "Webhook Secret" field above (for the corresponding mode). This is required to verify webhook authenticity and security.', 'mercado-pago-for-fluent-cart')
            ]
        ];

    }

    public function fields(): array
    {
        return [
            'notice' => [
                'value' => $this->renderStoreModeNotice(),
                'label' => __('Store Mode notice', 'mercado-pago-for-fluent-cart'),
                'type' => 'notice'
            ],
            'payment_mode' => [
                'type' => 'tabs',
                'schema' => [
                    [
                        'type' => 'tab',
                        'label' => __('Live credentials', 'mercado-pago-for-fluent-cart'),
                        'value' => 'live',
                        'schema' => [
                            'live_public_key' => [
                                'value' => '',
                                'label' => __('Live Public Key', 'mercado-pago-for-fluent-cart'),
                                'type' => 'text',
                                'placeholder' => __('APP_USR-xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx', 'mercado-pago-for-fluent-cart'),
                            ],
                            'live_access_token' => [
                                'value' => '',
                                'label' => __('Live Access Token', 'mercado-pago-for-fluent-cart'),
                                'type' => 'password',
                                'placeholder' => __('APP_USR-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx', 'mercado-pago-for-fluent-cart'),
                            ],
                            'live_webhook_secret' => [
                                'value' => '',
                                'label' => __('Live Webhook Secret', 'mercado-pago-for-fluent-cart'),
                                'type' => 'password',
                                'placeholder' => __('Your webhook secret signature', 'mercado-pago-for-fluent-cart'),
                                'help' => __('Found in Your integrations > Webhooks section. Used to verify webhook authenticity.', 'mercado-pago-for-fluent-cart'),
                            ],
                        ]
                    ],
                    [
                        'type' => 'tab',
                        'label' => __('Test credentials', 'mercado-pago-for-fluent-cart'),
                        'value' => 'test',
                        'schema' => [
                            'test_public_key' => [
                                'value' => '',
                                'label' => __('Test Public Key', 'mercado-pago-for-fluent-cart'),
                                'type' => 'text',
                                'placeholder' => __('TEST-xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx', 'mercado-pago-for-fluent-cart'),
                            ],
                            'test_access_token' => [
                                'value' => '',
                                'label' => __('Test Access Token', 'mercado-pago-for-fluent-cart'),
                                'type' => 'password',
                                'placeholder' => __('TEST-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx', 'mercado-pago-for-fluent-cart'),
                            ],
                            'test_webhook_secret' => [
                                'value' => '',
                                'label' => __('Test Webhook Secret', 'mercado-pago-for-fluent-cart'),
                                'type' => 'password',
                                'placeholder' => __('Your webhook secret signature', 'mercado-pago-for-fluent-cart'),
                                'help' => __('Found in Your integrations > Webhooks section. Used to verify webhook authenticity.', 'mercado-pago-for-fluent-cart'),
                            ],
                        ],
                    ],
                ]
            ],
            // 'boleto_payment_enabled' => [
            //     'value' => true,
            //     'label' => __('Enable Boleto Payment', 'mercado-pago-for-fluent-cart'),
            //     'type' => 'checkbox',
            //     'description' => __('Enable Boleto payment for your store.', 'mercado-pago-for-fluent-cart'),
            // ],
            'enable_wallet_support' => [
                'value' => false,
                'label' => __('Enable Wallet Payment Support', 'mercado-pago-for-fluent-cart'),
                'type' => 'checkbox',
                'disabled' => true,
                'description' => __('Mercado Pago Wallet payment support is disabled for now. Coming soon.', 'mercado-pago-for-fluent-cart'),
            ],
            'webhook_info' => [
                'value' => $this->getWebhookInstructions(),
                'label' => __('Webhook Configuration', 'mercado-pago-for-fluent-cart'),
                'type' => 'html_attr'
            ],
        ];
    }

    public function testConnection(string $mode)
    {
        if (!Arr::get($this->settings->get(), $mode . '_access_token')) {
            return new \WP_Error('missing_credentials', $mode === 'live'
                ? __('No live access token is saved.', 'mercado-pago-for-fluent-cart')
                : __('No test access token is saved.', 'mercado-pago-for-fluent-cart'));
        }

        $accessToken = $this->settings->getAccessToken($mode);

        if (!$accessToken) {
            return new \WP_Error('unreadable_credentials', $mode === 'live'
                ? __('The saved live access token cannot be read. Paste it again and save.', 'mercado-pago-for-fluent-cart')
                : __('The saved test access token cannot be read. Paste it again and save.', 'mercado-pago-for-fluent-cart'));
        }

        // Test tokens now start with APP_USR- as well, so only a legacy TEST- token in the live field is detectable.
        if ($mode === 'live' && strpos($accessToken, 'TEST-') === 0) {
            return new \WP_Error('mode_mismatch', __('The live access token field holds a test token. Paste a token that starts with APP_USR-.', 'mercado-pago-for-fluent-cart'));
        }

        // https://www.mercadopago.com/developers/en/reference/payment_methods/_payment_methods/get
        $paymentMethods = MercadoPagoAPI::getMercadoPagoObject('v1/payment_methods', [], $accessToken);

        if (is_wp_error($paymentMethods)) {
            return $paymentMethods;
        }

        return [
            'message' => $mode === 'live'
                ? __('Mercado Pago accepted the live access token.', 'mercado-pago-for-fluent-cart')
                : __('Mercado Pago accepted the test access token.', 'mercado-pago-for-fluent-cart')
        ];
    }

    public static function validateSettings($data): array
    {
        return $data;
    }

    public static function beforeSettingsUpdate($data, $oldSettings): array
    {
        $mode = Arr::get($data, 'payment_mode', 'live');

        if ($mode == 'test') {
            $data['test_access_token'] = Helper::encryptKey($data['test_access_token']);
        } else {
            $data['live_access_token'] = Helper::encryptKey($data['live_access_token']);
        }

        return $data;
    }

    public static function register(): void
    {
        fluent_cart_api()->registerCustomPaymentMethod('mercado_pago', new self());
    }
}