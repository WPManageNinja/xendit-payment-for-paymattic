<?php

namespace XenditPaymentForPaymattic\API;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

use WPPayForm\Framework\Support\Arr;
use WPPayForm\App\Models\Transaction;
use WPPayForm\App\Models\Form;
use WPPayForm\App\Models\Submission;
use WPPayForm\App\Models\Subscription;
use WPPayForm\App\Services\PlaceholderParser;
use WPPayForm\App\Services\ConfirmationHelper;
use WPPayForm\App\Models\SubmissionActivity;
use XenditPaymentForPaymattic\API\XenditSubscription;

// can't use namespace as these files are not accessible yet
require_once XENDIT_PAYMENT_FOR_PAYMATTIC_DIR . '/Settings/XenditElement.php';
require_once XENDIT_PAYMENT_FOR_PAYMATTIC_DIR . '/Settings/XenditSettings.php';
require_once XENDIT_PAYMENT_FOR_PAYMATTIC_DIR . '/API/IPN.php';
require_once XENDIT_PAYMENT_FOR_PAYMATTIC_DIR . '/API/XenditPlan.php';
require_once XENDIT_PAYMENT_FOR_PAYMATTIC_DIR . '/API/XenditSubscription.php';


class XenditProcessor
{
    public $method = 'xendit';

    protected $form;

    // Paymattic never saves this tax for subscriptions, so it is kept from validation until checkout.
    private $signupFeeTax = 0;

    public function init()
    {
        new  \XenditPaymentForPaymattic\Settings\XenditElement();
        (new  \XenditPaymentForPaymattic\Settings\XenditSettings())->init();
        (new \XenditPaymentForPaymattic\API\IPN())->init();

        add_filter('wppayform/choose_payment_method_for_submission', array($this, 'choosePaymentMethod'), 10, 4);
        add_action('wppayform/form_submission_make_payment_xendit', array($this, 'makeFormPayment'), 10, 6);
        // add_action('wppayform_payment_frameless_' . $this->method, array($this, 'handleSessionRedirectBack'));
        add_filter('wppayform/entry_transactions_' . $this->method, array($this, 'addTransactionUrl'), 10, 2);
        // add_action('wppayform_ipn_xendit_action_refunded', array($this, 'handleRefund'), 10, 3);
        add_filter('wppayform/submitted_payment_items_' . $this->method, array($this, 'validateSubscription'), 10, 4);
        add_action('wppayform/subscription_settings_sync_xendit', array($this, 'syncSubscription'), 10, 2);
        add_action('wppayform/subscription_settings_cancel_xendit', array($this, 'cancelSubscription'), 10, 3);
    }



    protected function getPaymentMode($formId = false)
    {
        $isLive = (new \XenditPaymentForPaymattic\Settings\XenditSettings())->isLive($formId);

        if ($isLive) {
            return 'live';
        }
        return 'test';
    }

    public function addTransactionUrl($transactions, $submissionId)
    {
        foreach ($transactions as $transaction) {
            if ($transaction->payment_method == 'xendit' && $transaction->charge_id) {
                $transactionUrl = Arr::get(maybe_unserialize($transaction->payment_note), '_links.dashboard.href');
                $transaction->transaction_url =  $transactionUrl;
            }
        }
        return $transactions;
    }

    public function choosePaymentMethod($paymentMethod, $elements, $formId, $form_data)
    {
        if ($paymentMethod) {
            // Already someone choose that it's their payment method
            return $paymentMethod;
        }
        // Now We have to analyze the elements and return our payment method
        foreach ($elements as $element) {
            if ((isset($element['type']) && $element['type'] == 'xendit_gateway_element')) {
                return 'xendit';
            }
        }
        return $paymentMethod;
    }

    public function makeFormPayment($transactionId, $submissionId, $form_data, $form, $hasSubscriptions)
    {
        $paymentMode = $this->getPaymentMode();

        $transactionModel = new Transaction();
        if ($transactionId) {
            $transactionModel->updateTransaction($transactionId, array(
                'payment_mode' => $paymentMode
            ));
        }
        $transaction = $transactionModel->getTransaction($transactionId);

        $submission = (new Submission())->getSubmission($submissionId);

        // check if the currency is valid
        $currency = strtoupper($submission->currency);
        $supportedCurrencies = array('IDR', 'PHP', 'MYR', 'VND', 'THB', 'SGD');
        if (!in_array($currency, $supportedCurrencies)) {
            wp_send_json([
                'errors'      => $currency . ' is not supported by Xendit payment method'
            ], 423);
        }

        // apply filter to allow developers to allow others currencies
        $currency = apply_filters('wppayform/xendit_supported_currency', $currency, $submission);

        if ($hasSubscriptions) {
            if (!$transaction) {
                $transaction = $this->createPendingTransaction($submission, $paymentMode);
            }

           (new XenditSubscription())->handleSubscription($transaction, $submission, $form, [], $this->signupFeeTax);
        } else {
            $this->handleRedirect($transaction, $submission, $form, $paymentMode);
        }
    }

    /**
     * Core only creates a transaction when the order has one-time items. Without one, the webhook
     * for the first charge has no payment to mark as paid.
     */
    private function createPendingTransaction($submission, $paymentMode)
    {
        $transactionData = array(
            'form_id' => $submission->form_id,
            'user_id' => $submission->user_id,
            'submission_id' => $submission->id,
            'charge_id' => '',
            'payment_method' => $this->method,
            'payment_mode' => $paymentMode,
            'payment_total' => 0,
            'currency' => $submission->currency,
            'status' => 'pending',
            'created_at' => current_time('mysql'),
            'updated_at' => current_time('mysql'),
        );

        $transaction = (new Transaction())->createTransaction($transactionData);

        // Core uses this to expire payments that are never completed.
        do_action('wppayform/after_transaction_data_insert', $transaction->id, $transactionData);

        return $transaction;
    }

    private function getSuccessURL($form, $submission)
    {
        // Check If the form settings have success URL
        $confirmation = Form::getConfirmationSettings($form->ID);
        $confirmation = ConfirmationHelper::parseConfirmation($confirmation, $submission);
        if (
            ($confirmation['redirectTo'] == 'customUrl' && $confirmation['customUrl']) ||
            ($confirmation['redirectTo'] == 'customPage' && $confirmation['customPage'])
        ) {
            if ($confirmation['redirectTo'] == 'customUrl') {
                $url = $confirmation['customUrl'];
            } else {
                $url = get_permalink(intval($confirmation['customPage']));
            }
            $url = add_query_arg(array(
                'payment_method' => 'xendit'
            ), $url);
            return PlaceholderParser::parse($url, $submission);
        }
        // now we have to check for global Success Page
        $globalSettings = get_option('wppayform_confirmation_pages');
        if (isset($globalSettings['confirmation']) && $globalSettings['confirmation']) {
            return add_query_arg(array(
                'wpf_submission' => $submission->submission_hash,
                'payment_method' => 'xendit'
            ), get_permalink(intval($globalSettings['confirmation'])));
        }
        // In case we don't have global settings
        return add_query_arg(array(
            'wpf_submission' => $submission->submission_hash,
            'payment_method' => 'xendit'
        ), home_url());
    }

    public function handleRedirect($transaction, $submission, $form, $methodSettings)
    {
        $settings = (new \XenditPaymentForPaymattic\Settings\XenditSettings())->getSettings();

        $invoice_duration = Arr::get($settings, 'invoice_duration', '');
        $customer_notification_preference = Arr::get($settings, 'customer_notification_preference', []);

        $successUrl = $this->getSuccessURL($form, $submission);
        // we need to change according to the payment gateway documentation
        $formDataFormatted = $submission->form_data_formatted;
        $formDataRaw = $submission->form_data_raw;
        $phone = Arr::get($formDataFormatted, 'phone', '');
        $address = Arr::get($formDataRaw, 'address_input', []);

        if (!empty($address) && is_array($address)) {
           $address = array(
                'city' => Arr::get($address, 'city', ''),
                'country' => Arr::get($address, 'country', ''),
                'postal_code' => Arr::get($address, 'zip_code', ''),
                'state' => Arr::get($address, 'state', ''),
                'street_line1' => Arr::get($address, 'address_line_1', ''),
                'street_line2' => Arr::get($address, 'address_line_2', ''),
           );
        }
  

        // we need to change according to the payment gateway documentation
        $paymentArgs = array(
            'external_id' => $submission->submission_hash,
            'amount' => number_format((float) $transaction->payment_total / 100, 2, '.', ''),
            'description' => $form->post_title,
            'payer_email' => $submission->customer_email,
            'should_send_email' => true,
            'customer' => array(
                'given_names' => $submission->customer_name ? $submission->customer_name : 'Guest',
                'email' => $submission->customer_email,
                'mobile_number' => $phone ? $phone : '0000000000',
                'addresses' => $address ? [$address] : [],
            ),
            'success_redirect_url' => $successUrl,
            'currency' => $submission->currency,
            'locale' => 'en',
        );
        

        if ($invoice_duration && $invoice_duration != 'none') {
            $invoice_duration = intval($invoice_duration) * 3600;
            $paymentArgs['invoice_duration'] = $invoice_duration;
        }

        if ($customer_notification_preference && count($customer_notification_preference) > 0) {
            $paymentArgs['customer_notification_preference'] = array(
                'invoice_created' => $customer_notification_preference,
                'invoice_reminder' => $customer_notification_preference,
                'invoice_paid' => $customer_notification_preference,
            );
        }


        $paymentArgs = apply_filters('wppayform_xendit_payment_args', $paymentArgs, $submission, $transaction, $form);
        $invoice = (new IPN())->makeApiCall('invoices', $paymentArgs, $form->ID, 'POST');

     

        if (is_wp_error($invoice)) {
            $message = $invoice->error_data[423]['message'];
            wp_send_json_error(array('message' => $message), 423);
        }

        $invoiceId = Arr::get($invoice, 'id');
        $status = Arr::get($invoice, 'status');

        $transactionModel = new Transaction();
        $transactionModel->updateTransaction($transaction->id, array(
            'status' => strtolower($status),
            'charge_id' => $invoiceId,
            'payment_mode' => $this->getPaymentMode($submission->form_id)
        ));

        if (is_wp_error($invoice)) {
            do_action('wppayform_log_data', [
                'form_id' => $submission->form_id,
                'submission_id'        => $submission->id,
                'type' => 'activity',
                'created_by' => 'Paymattic BOT',
                'title' => 'xendit Payment Redirect Error',
                'content' => $invoice->get_error_message()
            ]);

            wp_send_json_success([
                'message'      => $invoice->get_error_message()
            ], 423);
        }


        do_action('wppayform_log_data', [
            'form_id' => $form->ID,
            'submission_id' => $submission->id,
            'type' => 'activity',
            'created_by' => 'Paymattic BOT',
            'title' => 'xendit Payment Redirect',
            'content' => 'User redirect to xendit for completing the payment'
        ]);

        wp_send_json_success([
            // 'nextAction' => 'payment',
            'call_next_method' => 'normalRedirect',
            'redirect_url' => $invoice['invoice_url'],
            'message'      => __('You are redirecting to xendit.com to complete the purchase. Please wait while you are redirecting....', 'xendit-payment-for-paymattic'),
        ], 200);
    }

    public function handleRefund($refundAmount, $submission, $vendorTransaction)
    {
        $transaction = $this->getLastTransaction($submission->id);
        $this->updateRefund($vendorTransaction['status'], $refundAmount, $transaction, $submission);
    }

    public function updateRefund($newStatus, $refundAmount, $transaction, $submission)
    {
        $submissionModel = new Submission();
        $submission = $submissionModel->getSubmission($submission->id);
        if ($submission->payment_status == $newStatus) {
            return;
        }

        $submissionModel->updateSubmission($submission->id, array(
            'payment_status' => $newStatus
        ));

        Transaction::where('submission_id', $submission->id)->update(array(
            'status' => $newStatus,
            'updated_at' => current_time('mysql')
        ));

        do_action('wppayform/after_payment_status_change', $submission->id, $newStatus);

        $activityContent = 'Payment status changed from <b>' . $submission->payment_status . '</b> to <b>' . $newStatus . '</b>';
        $note = wp_kses_post('Status updated by xendit.');
        $activityContent .= '<br />Note: ' . $note;
        SubmissionActivity::createActivity(array(
            'form_id' => $submission->form_id,
            'submission_id' => $submission->id,
            'type' => 'info',
            'created_by' => 'xendit',
            'content' => $activityContent
        ));
    }

    public function getLastTransaction($submissionId)
    {
        $transactionModel = new Transaction();
        $transaction = $transactionModel->where('submission_id', $submissionId)
            ->first();
        return $transaction;
    }

    public function handleOtherStatus($status, $updateData, $transaction)
    {
        $submissionModel = new Submission();
        $submission = $submissionModel->getSubmission($transaction->submission_id);

        $formDataRaw = $submission->form_data_raw;
        $formDataRaw['xendit_ipn_data'] = $updateData;
        $submissionData = array(
            'payment_status' => $status,
            'form_data_raw' => maybe_serialize($formDataRaw),
            'updated_at' => current_time('Y-m-d H:i:s')
        );

        $submissionModel->where('id', $transaction->submission_id)->update($submissionData);

        $transactionModel = new Transaction();
        $data = array(
            'charge_id' => $updateData['charge_id'],
            'payment_note' => $updateData['payment_note'],
            'status' => $status,
            'updated_at' => current_time('Y-m-d H:i:s')
        );
        $transactionModel->where('id', $transaction->id)->update($data);

        $transaction = $transactionModel->getTransaction($transaction->id);
        SubmissionActivity::createActivity(array(
            'form_id' => $transaction->form_id,
            'submission_id' => $transaction->submission_id,
            'type' => 'info',
            'created_by' => 'PayForm Bot',
            'content' => sprintf(__('Transaction Marked as %s and xendit Transaction ID: %s', 'xendit-payment-for-paymattic'), $status,  $data['charge_id'])
        ));
    }

    public function markAsPaid($status, $updateData, $transaction)
    {
        $submissionModel = new Submission();
        $submission = $submissionModel->getSubmission($transaction->submission_id);

        $formDataRaw = $submission->form_data_raw;
        $formDataRaw['xendit_ipn_data'] = $updateData;
        $submissionData = array(
            'payment_status' => $status,
            'form_data_raw' => maybe_serialize($formDataRaw),
            'updated_at' => current_time('Y-m-d H:i:s')
        );

        $submissionModel->where('id', $transaction->submission_id)->update($submissionData);

        $transactionModel = new Transaction();
        $data = array(
            'charge_id' => $updateData['charge_id'],
            'payment_note' => $updateData['payment_note'],
            'status' => $status,
            'updated_at' => current_time('Y-m-d H:i:s')
        );
        $transactionModel->where('id', $transaction->id)->update($data);

        $transaction = $transactionModel->getTransaction($transaction->id);
        SubmissionActivity::createActivity(array(
            'form_id' => $transaction->form_id,
            'submission_id' => $transaction->submission_id,
            'type' => 'info',
            'created_by' => 'PayForm Bot',
            'content' => sprintf(__('Transaction Marked as paid and xendit Transaction ID: %s', 'xendit-payment-for-paymattic'), $data['charge_id'])
        ));

        do_action('wppayform/form_payment_success_xendit', $submission, $transaction, $transaction->form_id, $updateData);
        do_action('wppayform/form_payment_success', $submission, $transaction, $transaction->form_id, $updateData);

    }

    
    public function validateSubscription($paymentItems, $formattedElements, $form_data, $subscriptionItems)
    {
        $singleItemTotal = 0;
        foreach ($paymentItems as $paymentItem) {
            if (isset($paymentItem['recurring_tax']) && $paymentItem['recurring_tax'] == 'yes') {
                continue;
            }
            if ($paymentItem['line_total']) {
                $singleItemTotal += $paymentItem['line_total'];
            }
            if ($paymentItem['line_total']) {
                $singleItemTotal += $paymentItem['line_total'];
            }
        }

        $validSubscriptions = [];
        foreach ($subscriptionItems as $subscriptionItem) {
            if ($subscriptionItem['recurring_amount']) {
                $validSubscriptions[] = $subscriptionItem;
            }
        }

        if ($singleItemTotal && count($validSubscriptions)) {
            wp_send_json_error(array(
                'message' => __('Xendit does not support subscriptions payment and Single Amount Payment at one request', 'xendit-payment-for-paymattic'),
                'payment_error' => true
            ), 423);
        }

        if (count($validSubscriptions) > 1) {
            wp_send_json_error(array(
                'message' => __('Xendit does not support multiple subscriptions at one request', 'xendit-payment-for-paymattic'),
                'payment_error' => true
            ), 423);
        }

        $this->signupFeeTax = $validSubscriptions ? $this->getSignupFeeTax($paymentItems, $validSubscriptions[0]) : 0;

        return $paymentItems;
    }

    /**
     * An order can have several tax fields, and each one taxes the signup fee.
     */
    private function getSignupFeeTax($paymentItems, $subscriptionItem)
    {
        $signupFeeTax = 0;

        foreach ($paymentItems as $paymentItem) {
            if ('tax_line' === Arr::get($paymentItem, 'type') && Arr::get($paymentItem, 'parent_holder') === Arr::get($subscriptionItem, 'element_id')) {
                $signupFeeTax += max(0, (int) Arr::get($paymentItem, 'signup_fee', 0));
            }
        }

        return $signupFeeTax;
    }

    /**
     * Cancel subscription (user dashboard or admin).
     * Paymattic calls: do_action('wppayform/subscription_settings_cancel_xendit', $formId, $submission, $subscription)
     */
    public function cancelSubscription($formId, $submission, $subscription)
    {
        // The entry page sends this subscription from the browser, so only its ID is used, and only within this entry.
        $subscription = Subscription::where('id', absint(Arr::get($subscription, 'id')))
            ->where('submission_id', $submission->id)
            ->first();

        if (!$subscription) {
            wp_send_json_error(array('message' => __('Subscription not found.', 'xendit-payment-for-paymattic')), 404);
        }

        if ('completed' === $subscription->status) {
            wp_send_json_error(array('message' => __('This subscription has already ended.', 'xendit-payment-for-paymattic')), 423);
        }

        $planId = $subscription->vendor_subscriptipn_id;

        if (!$planId) {
            wp_send_json_error(array('message' => __('No Xendit plan ID found. Cannot cancel subscription.', 'xendit-payment-for-paymattic')), 423);
        }

        $plan = $this->deactivatePlan($planId, $submission->form_id);

        if (!$plan) {
            wp_send_json_error(array('message' => __("Can't cancel the subscription at this moment. Please try again", 'xendit-payment-for-paymattic')), 423);
        }

        // It can be cancelled here but still running at Xendit, for example after a payment timeout.
        $isNewlyCancelled = 'cancelled' !== $subscription->status;

        // Xendit also sends a webhook for this, so whichever comes first records the cancellation.
        $isRecorded = Subscription::where('id', $subscription->id)
            ->whereNotIn('status', IPN::FINAL_SUBSCRIPTION_STATUSES)
            ->update(array(
                'status' => 'cancelled',
                'updated_at' => current_time('mysql')
            ));

        $subscription->status = 'cancelled';

        if ($isRecorded) {
            SubmissionActivity::createActivity(array(
                'form_id' => $submission->form_id,
                'submission_id' => $submission->id,
                'type' => 'info',
                'created_by' => 'PayForm Bot',
                'content' => sprintf(__('Subscription Cancelled with Subscription ID: %s', 'xendit-payment-for-paymattic'), $planId)
            ));

            do_action('wppayform/subscription_payment_canceled', $submission, $subscription, $submission->form_id, $plan);
            do_action('wppayform/subscription_payment_canceled_xendit', $submission, $subscription, $submission->form_id, $plan);
        }

        if ($isNewlyCancelled) {
            $subscriptionData = $subscription->toArray();

            do_action('wppayform_subscription_cancelled', $subscriptionData);
            do_action('wppayform_subscription_cancelled_xendit', $subscriptionData);

            // The email hooks have no listeners until form_submission_activity_start loads the form's notifications.
            do_action('wppayform/send_email_after_subscription_cancel_', $submission->form_id, $subscriptionData, $submission);
            do_action('wppayform/form_submission_activity_start', $submission->form_id);
            do_action('wppayform/send_email_after_subscription_cancel_for_user', $submission);
            do_action('wppayform/send_email_after_subscription_cancel_for_admin', $submission);
        }

        wp_send_json_success(array('message' => __('Subscription cancelled!', 'xendit-payment-for-paymattic')), 200);
    }

    /**
     * @return array|false The plan, or false unless Xendit confirms that it will not charge again.
     */
    private function deactivatePlan($planId, $formId)
    {
        $planPath = 'recurring/plans/' . $planId;
        $plan = (new IPN())->makeApiCall($planPath . '/deactivate', array(), $formId, 'POST');

        if (is_wp_error($plan)) {
            // Xendit refuses to stop a plan twice, and a timed out request may still have stopped it.
            $plan = (new IPN())->makeApiCall($planPath, array(), $formId, 'GET');
        }

        if (is_wp_error($plan) || 'INACTIVE' !== Arr::get($plan, 'status')) {
            return false;
        }

        return $plan;
    }

    /**
     * Sync subscription with Xendit (user dashboard Sync button).
     * Paymattic calls: do_action('wppayform/subscription_settings_sync_xendit', $formId, $submissionId)
     */
    public function syncSubscription($formId, $submissionId)
    {
        $formId = absint($formId);
        $submissionId = absint($submissionId);
        $subscriptionModel = new Subscription();
        $subscriptions = $subscriptionModel->getSubscriptions($submissionId);

        if (empty($subscriptions)) {
            return;
        }

        foreach ($subscriptions as $subscription) {
            // Xendit reports a plan that ran all its cycles as INACTIVE, the same as a cancelled one.
            if ('completed' === $subscription->status) {
                continue;
            }

            $planId =!empty($subscription->vendor_subscriptipn_id) ? $subscription->vendor_subscriptipn_id : (isset($subscription->vendor_plan_id) ? $subscription->vendor_plan_id : null);
            if (!$planId) {
                continue;
            }

            $response = (new IPN())->makeApiCall("recurring/plans/{$planId}", array(), $formId, 'GET');
            if (is_wp_error($response)) {
                continue;
            }

            $status = isset($response['status']) ? strtolower($response['status']) : null;
            $localStatus = $subscription->status;
            $map = array('active' => 'active', 'inactive' => 'cancelled', 'cancelled' => 'cancelled');
            if ($status && isset($map[$status]) && $map[$status] !== $localStatus) {
                // The last cycle's webhook can complete the subscription while Xendit is being asked.
                Subscription::where('id', $subscription->id)
                    ->where('status', '!=', 'completed')
                    ->update(array('status' => $map[$status]));
            }
        }
    }
}
