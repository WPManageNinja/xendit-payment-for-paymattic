<?php

namespace  XenditPaymentForPaymattic\Settings;

use \WPPayForm\Framework\Support\Arr;
use \WPPayForm\App\Services\AccessControl;
use \WPPayFormPro\GateWays\BasePaymentMethod;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

class XenditSettings extends BasePaymentMethod
{
    /**
     * Automatically create global payment settings page
     * @param  String: key, title, routes_query, 'logo')
     */
    public function __construct()
    {
        parent::__construct(
            'xendit',
            'Xendit',
            [],
            XENDIT_PAYMENT_FOR_PAYMATTIC_URL . 'assets/xendit.svg' // follow naming convention of logo with lowercase exactly as payment key to avoid logo rendering hassle
        );
    }

    /**
     * @function mapperSettings, To map key => value before store
     * @function validateSettings, To validate before save settings
     */

    public function init()
    {
        add_filter('wppayform_payment_method_settings_mapper_' . $this->key, array($this, 'mapperSettings'));
        add_filter('wppayform_payment_method_settings_validation_' . $this->key, array($this, 'validateSettings'), 10, 2);
        add_action('admin_notices', array($this, 'renderWebhookTokenNotice'));
    }

    public function renderWebhookTokenNotice()
    {
        if (!$this->getApiKey() || static::getWebhookToken() || !AccessControl::hasGrandAccess()) {
            return;
        }

        echo '<div class="notice notice-error"><p>';
        echo esc_html__('Xendit payments are not being confirmed: add your Webhook Verification Token in Paymattic > Payment Gateways > Xendit. Webhooks are rejected until the token is saved.', 'xendit-payment-for-paymattic');
        echo '</p></div>';
    }

    public function mapperSettings($settings)
    {
        return $this->mapper(
            static::settingsKeys(),
            $settings,
            false
        );
    }

    /**
     * @return Array of default fields
     */
    public static function settingsKeys() : array
    {
        $slug = 'xendit-payment-for-paymattic';

        $updateAvailable = static::checkForUpdate($slug);
        return array(
            'payment_mode' => 'test',
            'test_api_key' => '',
            'live_api_key' => '',
            'test_webhook_token' => '',
            'live_webhook_token' => '',
            'invoice_duration' => 'none',
            'customer_notification_preference' => ['email'],
            'update_available' => $updateAvailable
        );
    }

    public static function checkForUpdate($slug)
    {
        $githubApi = "https://api.github.com/repos/WPManageNinja/{$slug}/releases";
        $result = array(
            'available' => 'no',
            'url' => '',
            'slug' => 'xendit-payment-for-paymattic'
        );


        $response = wp_remote_get($githubApi);
        if ( is_wp_error( $response ) ) {
            return $response;
        }
        $releases = json_decode($response['body']);
        if (isset($releases->documentation_url)) {
            return $result;
        }

        $latestRelease = $releases[0];
        $latestVersion = $latestRelease->tag_name;
        $zipUrl = $latestRelease->zipball_url;

        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
    
        $plugins = get_plugins();
        $currentVersion = '';

        // Check if the plugin is present
        foreach ($plugins as $plugin_file => $plugin_data) {
            // Check if the plugin slug or name matches
            if ($slug === $plugin_data['TextDomain'] || $slug === $plugin_data['Name']) {
                $currentVersion = $plugin_data['Version'];
            }
        }

        if (version_compare( $latestVersion, $currentVersion, '>')) {
            $result['available'] = 'yes';
            $result['url'] = $zipUrl;
        }

        return $result;
    }

    public static function getSettings()
    {
        $setting = get_option('wppayform_payment_settings_xendit', []);

        // Check especially only for addons
        $tempSettings = static::settingsKeys();
        if (isset($tempSettings['update_available'])) {
            $setting['update_available'] = $tempSettings['update_available'];
        }
        return wp_parse_args($setting, static::settingsKeys());
    }

    public function getPaymentSettings()
    {
        $settings = $this->mapper(
            $this->globalFields(),
            static::getSettings()
        );
        return array(
            'settings' => $settings
        );
    }

    /**
     * @return Array of global fields
     */
    public function globalFields() : array
    {
        // Paymattic renders the masked webhook key fields since 4.6.28; older versions need a plain text field.
        $hasWebhookKeyFields = version_compare(WPPAYFORM_VERSION, '4.6.28', '>=');

        return array(
            'payment_mode' => array(
                'value' => 'test',
                'label' => __('Payment Mode', 'xendit-payment-for-paymattic'),
                'options' => array(
                    'test' => __('Test Mode', 'xendit-payment-for-paymattic'),
                    'live' => __('Live Mode', 'xendit-payment-for-paymattic')
                ),
                'type' => 'payment_mode'
            ),
            'test_api_key' => array(
                'value' => '',
                'label' => __('Test Secret Key', 'xendit-payment-for-paymattic'),
                'type' => 'test_secret_key',
                'placeholder' => __('Test Secret Key', 'xendit-payment-for-paymattic')
            ),
            'live_api_key' => array(
                'value' => '',
                'label' => __('Live Secret Key', 'xendit-payment-for-paymattic'),
                'type' => 'live_secret_key',
                'placeholder' => __('Live Secret Key', 'xendit-payment-for-paymattic')
            ),
            'test_webhook_token' => array(
                'value' => '',
                'label' => __('Test Webhook Verification Token', 'xendit-payment-for-paymattic'),
                'type' => $hasWebhookKeyFields ? 'test_webhook_key' : 'text',
                'placeholder' => __('Test Webhook Verification Token', 'xendit-payment-for-paymattic'),
                'tooltip' => __('Copy this from the Webhooks section of your Xendit dashboard while in Test Mode. Webhooks without a matching token are rejected.', 'xendit-payment-for-paymattic')
            ),
            'live_webhook_token' => array(
                'value' => '',
                'label' => __('Live Webhook Verification Token', 'xendit-payment-for-paymattic'),
                'type' => $hasWebhookKeyFields ? 'live_webhook_key' : 'text',
                'placeholder' => __('Live Webhook Verification Token', 'xendit-payment-for-paymattic'),
                'tooltip' => __('Copy this from the Webhooks section of your Xendit dashboard while in Live Mode. Webhooks without a matching token are rejected.', 'xendit-payment-for-paymattic')
            ),
            'invoice_duration' => array(
                'value' => '' ,
                'label' => __('Invoice Duration in', 'xendit-payment-for-paymattic'),
                'type' => 'dropdown',
                'options' => array(
                    'none' => __('None', 'xendit-payment-for-paymattic'),
                    '2' => __('2 Hours', 'xendit-payment-for-paymattic'),
                    '4' => __('4 Hours', 'xendit-payment-for-paymattic'),
                    '6' => __('6 Hours', 'xendit-payment-for-paymattic'),
                    '8' => __('8 Hours', 'xendit-payment-for-paymattic'),
                    '12' => __('12 Hours', 'xendit-payment-for-paymattic'),
                    '24' => __('24 Hours (Default)', 'xendit-payment-for-paymattic'),
                ),
                'tooltip' => "<span>Select the duration of the invoice (Optional), </br> Select 'None' If you want/have configuration in Xendit dashboard for invoice duration</span>",
            ),
            'customer_notification_preference' => array(
                'value' => ['email'],
                'label' => __('Customer Notification Preference', 'xendit-payment-for-paymattic'),
                'options' => array(
                    'whatsapp' => __('Whatsapp', 'xendit-payment-for-paymattic'),
                    'email' => __('Email', 'xendit-payment-for-paymattic'),
                    'viber' => __('Viber', 'xendit-payment-for-paymattic')
                ),
                'tooltip' => "<span>Select the notification preference of your choice for the customer </span>",
                'type' => 'multiple_checkbox',
            ),
            'desc' => array(
                'value' => '<p>See our <a href="https://paymattic.com/docs/how-to-integrate-xendit-in-wordpress" target="_blank" rel="noopener">documentation</a> to get more information about xendit setup.</p>',
                'type' => 'html_attr',
                'placeholder' => __('Description', 'xendit-payment-for-paymattic')
            ),
            'webhook_desc' => array(
                'value' => "<h3><span style='color: #ef680e; margin-right: 2px'>*</span>Requred Xendit Webhook Setup </h3> <p>In order for Xendit to function completely for payments, you must configure your Xendit webhooks. Visit your <a href='https://dashboard.xendit.co/settings/developers#callbacks' target='_blank' rel='noopener'>account dashboard</a> to configure them. Please add a webhook endpoint for the URL below. </p> <p><b>Webhook URL: </b><code> " . site_url('?wpf_xendit_listener=1') . "</code></p> <p>Then copy the <b>Webhook Verification Token</b> from the same page into the field above. Payments are not confirmed without it.</p> <p>See <a href='https://paymattic.com/docs/how-to-integrate-xendit-in-wordpress#webhook' target='_blank' rel='noopener'>our documentation</a> for more information.</p> <div> <p><b>Please subscribe to these following Webhook events for this URL:</b></p> <ul> <li><code>Invoices paid</code></li><li><code>Recurring</code></li></ul> </div>",
                'label' => __('Webhook URL', 'xendit-payment-for-paymattic'),
                'type' => 'html_attr',
            ),
            'is_pro_item' => array(
                'value' => 'yes',
                'label' => __('Xendit', 'xendit-payment-for-paymattic'),
            ),
            'update_available' => array(
                'value' => array(
                    'available' => 'no',
                    'url' => '',
                    'slug' => 'xendit-payment-for-paymattic'
                ),
                'type' => 'update_check',
                'label' => __('Update to new version avaiable', 'xendit-payment-for-paymattic'),
            )
        );
    }

    public function validateSettings($errors, $settings)
    {
        AccessControl::checkAndPresponseError('set_payment_settings', 'global');
        $mode = Arr::get($settings, 'payment_mode');

        if ($mode == 'test') {
            if (empty(Arr::get($settings, 'test_api_key'))) {
                $errors['test_api_key'] = __('Please provide Test Secret Key', 'xendit-payment-for-paymattic');
            }
            if (empty(Arr::get($settings, 'test_webhook_token'))) {
                $errors['test_webhook_token'] = __('Please provide Test Webhook Verification Token', 'xendit-payment-for-paymattic');
            }
        }

        if ($mode == 'live') {
            if (empty(Arr::get($settings, 'live_api_key'))) {
                $errors['live_api_key'] = __('Please provide Live Secret Key', 'xendit-payment-for-paymattic');
            }
            if (empty(Arr::get($settings, 'live_webhook_token'))) {
                $errors['live_webhook_token'] = __('Please provide Live Webhook Verification Token', 'xendit-payment-for-paymattic');
            }
        }
        return $errors;
    }

    public function isLive($formId = false)
    {
        return static::getStoredMode() === 'live';
    }

    /**
     * @param string|null $mode A payment's own mode, which may differ from the selected one after a mode switch.
     */
    public function getApiKey($formId = false, $mode = null)
    {
        if (!in_array($mode, ['test', 'live'], true)) {
            $mode = static::getStoredMode();
        }

        return Arr::get(static::getStoredSettings(), $mode . '_api_key', '');
    }

    public static function getWebhookToken($mode = null)
    {
        if (!in_array($mode, ['test', 'live'], true)) {
            $mode = static::getStoredMode();
        }

        $token = Arr::get(static::getStoredSettings(), $mode . '_webhook_token', '');

        return sanitize_text_field((string) $token);
    }

    /**
     * Payments made before a mode switch keep sending callbacks from their own Xendit environment,
     * so a token from either environment is accepted. The caller must check that the payment
     * belongs to a returned mode.
     *
     * @return string[] The modes whose saved token matches.
     */
    public static function getModesForWebhookToken($receivedToken)
    {
        $modes = [];

        // hash_equals('', '') is true, so a missing token on either side must be rejected first.
        if (!$receivedToken) {
            return $modes;
        }

        foreach (['test', 'live'] as $mode) {
            $expectedToken = static::getWebhookToken($mode);

            if ($expectedToken && hash_equals($expectedToken, $receivedToken)) {
                $modes[] = $mode;
            }
        }

        return $modes;
    }

    /**
     * Unlike getSettings(), this does not call the GitHub API, so it is safe
     * to use while handling webhooks and payments.
     */
    private static function getStoredSettings()
    {
        return (array) get_option('wppayform_payment_settings_xendit', []);
    }

    public static function getStoredMode()
    {
        return Arr::get(static::getStoredSettings(), 'payment_mode') === 'live' ? 'live' : 'test';
    }
}
