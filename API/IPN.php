<?php

namespace XenditPaymentForPaymattic\API;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

use WPPayForm\Framework\Support\Arr;
use WPPayForm\App\Models\Submission;
use WPPayForm\App\Models\Subscription;
use WPPayForm\App\Models\SubscriptionTransaction;
use WPPayForm\App\Models\SubmissionActivity;
use XenditPaymentForPaymattic\Settings\XenditSettings;
use WPPayForm\App\Models\Transaction;

class IPN
{
    const FINAL_STATUSES = ['paid', 'refunded', 'partially-refunded'];

    const RENEWAL_NOTE = 'subscription payment synced from upstream';

    // The Xendit environments whose token the callback carried.
    private $callbackModes = [];

    // Set once a callback's payment is matched to its environment; null means the selected mode.
    private $apiMode = null;

    public function init()
    {
        $this->verifyIPN();
    }

    public function verifyIPN()
    {
        if (!isset($_REQUEST['wpf_xendit_listener'])) {
            return;
        }

        // Check the request method is POST
        if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] != 'POST') {
            return;
        }

        if (!$this->isValidCallbackToken()) {
            status_header(400);
            exit;
        }

        // Set initial post data to empty string
        $post_data = '';

        // Fallback just in case post_max_size is lower than needed
        if (ini_get('allow_url_fopen')) {
            $post_data = file_get_contents('php://input');
        } else {
            // If allow_url_fopen is not enabled, then make sure that post_max_size is large enough
            ini_set('post_max_size', '12M');
        }

        $data =  json_decode($post_data);

        if (!is_object($data)) {
            return;
        }

        if (!property_exists($data, 'event')) {
            $this->runLocked('invoice_' . $this->getLockId($data->id ?? ''), function () use ($data) {
                $this->handleInvoicePaid($data);
            });
        } else {
            $this->handleIpn($data);
        }

        exit(200);
    }

    private function isValidCallbackToken()
    {
        $receivedToken = isset($_SERVER['HTTP_X_CALLBACK_TOKEN'])
            ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_CALLBACK_TOKEN']))
            : '';

        $this->callbackModes = XenditSettings::getModesForWebhookToken($receivedToken);

        return !empty($this->callbackModes);
    }

    /**
     * The token shows which Xendit environment sent the callback, and the payment must belong to it.
     * The payment's mode then picks the API key, because the merchant may have switched modes since.
     */
    private function acceptsPaymentMode($paymentMode)
    {
        // Payments saved without a mode are treated as the selected mode.
        $mode = in_array($paymentMode, ['test', 'live'], true) ? $paymentMode : XenditSettings::getStoredMode();

        if (!in_array($mode, $this->callbackModes, true)) {
            // Not a 2xx, so Xendit keeps the event for retry and shows it as failed.
            status_header(409);
            return false;
        }

        $this->apiMode = $mode;

        return true;
    }

    /**
     * Core leaves the submission's payment_mode empty, so a subscription's mode comes from its initial Xendit transaction.
     * Renewal rows are skipped: versions up to 1.0.7 saved every renewal as 'test', whatever the mode.
     */
    private function acceptsSubscription($subscription)
    {
        $transaction = Transaction::where('submission_id', $subscription->submission_id)
            ->where('payment_method', 'xendit')
            ->where(function ($query) {
                $query->whereNull('payment_note')->orWhere('payment_note', '!=', self::RENEWAL_NOTE);
            })
            ->orderBy('id', 'ASC')
            ->first();

        return $this->acceptsPaymentMode($transaction ? $transaction->payment_mode : null);
    }

    protected function handleIpn($data)
    {
        $eventType = $data->event ? str_replace( '.', '_', $data->event) : 'unknown';
        try {
            switch ($eventType) {
                case 'recurring_plan_activated':
                    $this->handleRecurringPlanActivated($data->data);
                    break;
                case 'recurring_plan_inactivated':
                    $this->runLocked('plan_' . $this->getLockId($data->data->id ?? ''), function () use ($data) {
                        $this->handleRecurringPlanDeActivated($data->data);
                    });
                    break;
                case 'recurring_cycle_succeeded':
                    $this->runLocked('plan_' . $this->getLockId($data->data->plan_id ?? ''), function () use ($data) {
                        $this->handleRecurringSucceeded($data->data);
                        $this->removeSignupFee($data->data);
                    });
                    break;
                case 'recurring_cycle_failed':
                    $this->handleRecurringFailed($data->data);
                    break;
                case 'payment_method_activated':
                    // Customer linked payment method; payload is payment method (pm_xxx), not plan. Plan activation = recurring.plan.activated
                    break;
                default:
                    error_log('Unhandled webhook event: ' . $eventType);
            }
            
        } catch (\Exception $e) {
            // A non-2xx response makes Xendit retry instead of dropping the event.
            status_header(500);
        }
    }

    private function getLockId($vendorId)
    {
        return is_string($vendorId) ? $vendorId : '';
    }

    /**
     * Handles one delivery per payment at a time, so a retry can finish an interrupted
     * confirmation without running alongside the original one.
     */
    private function runLocked($key, callable $callback)
    {
        global $wpdb;
        $lockName = 'wpf_xendit_' . md5(DB_NAME . $wpdb->prefix . $key);
        $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $lockName));

        // NULL means the database has no GET_LOCK; still process the payment rather than drop it.
        if (null !== $acquired && !(int) $acquired) {
            status_header(503);
            return;
        }

        try {
            $callback();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
        }
    }

    const FINAL_SUBSCRIPTION_STATUSES = ['completed', 'cancelled'];

    private function handleRecurringPlanActivated($plan)
    {
        // plan id is the vendor subscription id
        $vendorSubscriptionId = $plan->id ?? null;

        if (!$vendorSubscriptionId) {
            return;
        }

        $subscriptionModel = Subscription::where('vendor_subscriptipn_id', $vendorSubscriptionId)->first();

        if (!$subscriptionModel || !$this->acceptsSubscription($subscriptionModel)) {
            return;
        }

        $submissionModel = Submission::where('id', $subscriptionModel->submission_id)->first();
        if (!$submissionModel) {
            error_log('Submission not found for subscription ID: ' . $subscriptionModel->id);
            return;
        }
        if ($subscriptionModel->trial_days) {
            $transaction = Transaction::where('subscription_id', $subscriptionModel->id)
                ->where('payment_method', 'xendit')
                ->first();
            
            do_action('wppayform/payment_sucess', $submissionModel, $transaction, $submissionModel->form_id);
            do_action('wppayform/payment_sucess_xendit', $submissionModel, $transaction, $submissionModel->form_id);
            do_action('wppayform/subscription_payment_received', $submissionModel, $transaction, $submissionModel->form_id, $subscriptionModel);
            do_action('wppayform/subscription_payment_received_xendit', $submissionModel, $transaction, $submissionModel->form_id, $subscriptionModel);
        }


        $status = strtolower($plan->status ?? 'active');

        $subscriptionModel->update([
            'vendor_subscriptipn_id' => $vendorSubscriptionId,
            'vendor_response' => maybe_serialize($plan)
        ]);

        $initialTransaction = Transaction::where('subscription_id', $subscriptionModel->id)
            ->where('payment_method', 'xendit')
            ->first();

        // The activation event can arrive after the last cycle and must not reopen the subscription.
        $this->activateSubscription($subscriptionModel->id, $this->isTimedOut($initialTransaction), $status);

        exit(200);

    }

    private function handleRecurringPlanDeActivated($plan)
    {
         // plan id is the vendor subscription id
        $vendorSubscriptionId = $plan->id ?? null;

        if (!$vendorSubscriptionId) {
            return;
        }

        $subscriptionModel = Subscription::where('vendor_subscriptipn_id', $vendorSubscriptionId)->first();

        if (!$subscriptionModel || !$this->acceptsSubscription($subscriptionModel) || in_array($subscriptionModel->status, self::FINAL_SUBSCRIPTION_STATUSES, true)) {
            return;
        }

        // Xendit also deactivates a plan after its last cycle; that is a completion, not a cancellation.
        // This event can arrive before the last cycle's own webhook, so record those cycles first.
        $this->recordSucceededCycles($subscriptionModel);

        $subscriptionModel = Subscription::where('id', $subscriptionModel->id)->first();

        if (!$subscriptionModel || in_array($subscriptionModel->status, self::FINAL_SUBSCRIPTION_STATUSES, true)) {
            return;
        }

        $status = strtolower($plan->status ?? 'cancelled');
        if ($status == 'inactive') {
            $status = 'cancelled';
        }

        // Conditional update, so a last cycle handled at the same moment stays completed.
        $isDeactivated = Subscription::where('id', $subscriptionModel->id)
            ->whereNotIn('status', self::FINAL_SUBSCRIPTION_STATUSES)
            ->update([
                'status' => $status,
                'updated_at' => current_time('mysql')
            ]);

        if (!$isDeactivated) {
            return;
        }

        $subscriptionModel->status = $status;

        $submissionModel = new Submission();
        $submission = $submissionModel->getSubmission($subscriptionModel->submission_id);

        SubmissionActivity::createActivity(array(
            'form_id' => $subscriptionModel->form_id,
            'submission_id' => $subscriptionModel->submission_id,
            'type' => 'info',
            'created_by' => 'PayForm Bot',
            'content' => sprintf(__('Subscription Cancelled with Subscription ID: %s', 'xendit-payment-for-paymattic'), json_encode($plan) .'', $subscriptionModel->submission_id)
        ));

        do_action('wppayform/subscription_payment_canceled', $submission, $subscriptionModel, $submission->form_id, $plan);
        do_action('wppayform/subscription_payment_canceled_xendit', $submission, $subscriptionModel, $submission->form_id, $plan);
    }

    /**
     * Only fixed-term plans with cycles still unrecorded need this. Throws when Xendit can't be
     * asked, so the inactivation is sent again instead of being recorded as a cancellation.
     */
    private function recordSucceededCycles($subscription)
    {
        $billTimes = absint($subscription->bill_times);

        if (!$billTimes || absint($subscription->bill_count) >= $billTimes) {
            return;
        }

        // The stored ID, not the payload's: the subscription lookup ignores case, the cycle filter does not.
        $planId = $subscription->vendor_subscriptipn_id;
        $planPath = 'recurring/plans/' . rawurlencode($planId) . '/cycles';
        $query = ['limit' => 100];
        $succeeded = [];
        // Bounded, in case Xendit returns the same page again.
        $maxPages = (int) ceil($billTimes / 100) + 1;

        for ($page = 0; ; $page++) {
            if ($page >= $maxPages) {
                throw new \Exception('Too many pages of Xendit plan cycles');
            }

            $cycles = $this->makeApiCall($planPath, $query, $subscription->form_id, 'GET', true);

            if (is_wp_error($cycles) || !is_array(Arr::get($cycles, 'data'))) {
                throw new \Exception('Could not read the Xendit plan cycles');
            }

            foreach ($cycles['data'] as $cycle) {
                if ('SUCCEEDED' === Arr::get($cycle, 'status') && Arr::get($cycle, 'plan_id') === $planId) {
                    $succeeded[] = $cycle;
                }
            }

            $lastCycle = end($cycles['data']);

            if (empty($cycles['has_more']) || !$lastCycle) {
                break;
            }

            $query['after_id'] = Arr::get($lastCycle, 'id');
        }

        // Xendit does not document the list order, and the last cycle completes the subscription.
        usort($succeeded, function ($a, $b) {
            return absint(Arr::get($a, 'cycle_number')) - absint(Arr::get($b, 'cycle_number'));
        });

        foreach ($succeeded as $cycle) {
            // The cycle comes from Xendit's API, so it is safe to record like a cycle webhook.
            $this->handleRecurringSucceeded((object) $cycle);
        }
    }



    protected function handleInvoicePaid($data)
    {
        $invoiceId = isset($data->id) && is_string($data->id) ? sanitize_text_field($data->id) : '';

        if (!$invoiceId) {
            return;
        }

        $transaction = Transaction::where('charge_id', $invoiceId)
            ->where('payment_method', 'xendit')
            ->first();

        if (!$transaction || !$this->acceptsPaymentMode($transaction->payment_mode)) {
            return;
        }

        $submission = (new Submission())->getSubmission($transaction->submission_id);

        if (!$submission) {
            return;
        }

        $isInterrupted = $this->isInterruptedConfirmation($transaction, $submission);

        // A late or repeated webhook must not re-fire payment events or undo a refund.
        if (!$isInterrupted && in_array($transaction->status, self::FINAL_STATUSES, true)) {
            return;
        }

        // The webhook body is only a lookup key. Status, amount and currency come from Xendit's API.
        $invoice = $this->makeApiCall('invoices/' . rawurlencode($invoiceId), [], $transaction->form_id, 'GET');

        if (!$invoice || is_wp_error($invoice)) {
            // A non-2xx response makes Xendit retry; a 200 here would lose the payment confirmation.
            status_header(503);
            return;
        }

        if (Arr::get($invoice, 'id') !== $invoiceId || Arr::get($invoice, 'external_id') !== $submission->submission_hash) {
            return;
        }

        $status = strtolower(sanitize_text_field(Arr::get($invoice, 'status', '')));

        // Xendit moves a paid invoice to SETTLED once the funds reach the merchant balance.
        if ('settled' === $status) {
            $status = 'paid';
        }

        if (!$status || (!$isInterrupted && $transaction->status === $status)) {
            return;
        }

        if ('paid' === $status && !$this->invoiceMatchesTransaction($invoice, $transaction, $submission)) {
            SubmissionActivity::createActivity(array(
                'form_id' => $transaction->form_id,
                'submission_id' => $transaction->submission_id,
                'type' => 'info',
                'created_by' => 'PayForm Bot',
                'content' => sprintf(
                    /* translators: %s: Xendit invoice ID */
                    __('Xendit invoice %s was not marked as paid because its amount or currency does not match this submission. Please review it in your Xendit dashboard.', 'xendit-payment-for-paymattic'),
                    esc_html($invoiceId)
                )
            ));
            return;
        }

        if ('paid' === $status && !$isInterrupted && !$this->claimPaidTransition($transaction)) {
            return;
        }

        do_action('wppayform/form_submission_activity_start', $transaction->form_id);

        $updateData = [
            'payment_note' => maybe_serialize($invoice),
            'charge_id'    => $invoiceId,
            'status'       => $status
        ];

        $xenditProcessor = new XenditProcessor();
        if ('paid' === $status) {
            $xenditProcessor->markAsPaid($status, $updateData, $transaction);
        } else {
            $xenditProcessor->handleOtherStatus($status, $updateData, $transaction);
        }
    }

    /**
     * Only one of several concurrent deliveries can change the row, so payment events fire once.
     */
    private function claimPaidTransition($transaction)
    {
        return (bool) Transaction::where('id', $transaction->id)
            ->where(function ($query) {
                $query->whereNotIn('status', self::FINAL_STATUSES)
                    ->orWhereNull('status');
            })
            ->update([
                'status'     => 'paid',
                'updated_at' => current_time('mysql')
            ]);
    }

    /**
     * The transaction is marked paid before the submission. If the request died in between,
     * the next delivery has to finish the job. Other submission statuses are left alone,
     * because an admin may have set them on purpose.
     */
    private function isInterruptedConfirmation($transaction, $submission)
    {
        return 'paid' === $transaction->status
            && in_array($submission->payment_status, ['pending', 'expired'], true);
    }

    private function invoiceMatchesTransaction($invoice, $transaction, $submission)
    {
        // Xendit reports major units; payment_total is stored multiplied by 100 for every currency.
        $invoiceTotal = (int) round(Arr::get($invoice, 'amount', 0) * 100);
        $expectedTotal = (int) $transaction->payment_total;
        $currency = strtoupper($submission->currency);

        // Xendit drops the decimals of these currencies when it creates the invoice.
        if (in_array($currency, ['IDR', 'VND'], true)) {
            $expectedTotal -= $expectedTotal % 100;
        }

        return $expectedTotal > 0
            && $invoiceTotal >= $expectedTotal
            && strtoupper(Arr::get($invoice, 'currency', '')) === $currency;
    }

    private function handleRecurringSucceeded($recurringCharge)
    {
        $vendorSubscriptionId = $recurringCharge->plan_id ?? null;
        $vendorChargeId = $recurringCharge->id ?? null;

        if (!$vendorSubscriptionId || !$vendorChargeId) {
            return;
        }

        $subscriptionModel = Subscription::where('vendor_subscriptipn_id', $vendorSubscriptionId)->first();

        if (!$subscriptionModel || !$this->acceptsSubscription($subscriptionModel)) {
            return;
        }

        $submissionModel = Submission::where('id', $subscriptionModel->submission_id)->first();

        if (!$submissionModel) {
            error_log('Submission not found for subscription ID: ' . $subscriptionModel->id);
            return;
        }

        // Xendit reports major units; Paymattic stores every currency multiplied by 100.
        $amount = (int) round(($recurringCharge->amount ?? 0) * 100);
        $cycleNumber = absint($recurringCharge->cycle_number ?? 0);

        if ($cycleNumber === 1) {
            $transactionModel = new Transaction();
            $transaction = $transactionModel->where('submission_id', $submissionModel->id)
                ->where('payment_method', 'xendit')
                ->where('subscription_id', $subscriptionModel->id)
                ->first();
            $isTimedOut = $this->isTimedOut($transaction);

            if ($transaction) {
                // A redelivered first cycle must not undo a refund or re-fire events.
                if (!$this->isInterruptedConfirmation($transaction, $submissionModel) && !$this->claimPaidTransition($transaction)) {
                    return;
                }

                // update the transaction status to paid
                $transaction->update([
                    'status' => 'paid',
                    'charge_id' => $vendorChargeId,
                    'payment_total' => $amount,
                    'updated_at' => current_time('mysql')
                ]);
                // Later cycles can be recorded before a delayed first one, so count the saved payments.
                $subscriptionTransaction = new SubscriptionTransaction();
                $subscriptionModel->updateSubscription($subscriptionModel->id, [
                    'bill_count' => $subscriptionTransaction->getPaymentCounts($subscriptionModel->id),
                    'payment_total' => $subscriptionTransaction->getPaymentTotal($subscriptionModel->id)
                ]);
                $this->activateSubscription($subscriptionModel->id, $isTimedOut);

                // update submission to paid if not already
                // payment_total stays untouched: it holds one-time items only, and Paymattic
                // adds the subscription total to it in entries and reports.
                $submissionModel->update([
                    'payment_status' => 'paid',
                    'updated_at' => current_time('mysql')
                ]);

                $this->maybeCompleteSubscription($subscriptionModel->id, $submissionModel, $cycleNumber, true);

                // New Payment Made so we have to fire some events here
                // also trigger submission paid event
                do_action('wppayform/payment_sucess', $submissionModel, $transaction, $submissionModel->form_id);
                do_action('wppayform/payment_sucess_xendit', $submissionModel, $transaction, $submissionModel->form_id);
                do_action('wppayform/subscription_payment_received', $submissionModel, $transaction, $submissionModel->form_id, $subscriptionModel);
                do_action('wppayform/subscription_payment_received_xendit', $submissionModel, $transaction, $submissionModel->form_id, $subscriptionModel);
            } else {
                return;
            }

        } else {
            $subscriptionTransaction = new SubscriptionTransaction();
            $isRecorded = (bool) Transaction::where('submission_id', $submissionModel->id)
                ->where('payment_method', 'xendit')
                ->where('charge_id', $vendorChargeId)
                ->first();

            // maybeInsertCharge() overwrites an existing row, so a redelivered cycle would undo a refund.
            if (!$isRecorded) {
                $transactionId = $subscriptionTransaction->maybeInsertCharge([
                    'form_id' => $submissionModel->form_id,
                    'user_id' => $submissionModel->user_id,
                    'submission_id' => $submissionModel->id,
                    'subscription_id' => $subscriptionModel->id,
                    'transaction_type' => 'subscription',
                    'payment_method' => 'xendit',
                    'charge_id' => $vendorChargeId,
                    'payment_total' => $amount,
                    'status' => 'paid',
                    'currency' => $submissionModel->currency,
                    'payment_mode' => $this->apiMode,
                    'payment_note' => self::RENEWAL_NOTE,
                    'created_at' => current_time('mysql'),
                    'updated_at' => current_time('mysql')
                ]);

                $this->activateSubscription($subscriptionModel->id);
                $this->noteRepeatedSignupFee($subscriptionModel, $vendorChargeId, $amount, $cycleNumber);
            }

            $this->maybeCompleteSubscription($subscriptionModel->id, $submissionModel, $cycleNumber, !$isRecorded);

            if (!$isRecorded) {
                $transaction = $subscriptionTransaction->getTransaction($transactionId);
                do_action('wppayform/subscription_payment_received', $submissionModel, $transaction, $submissionModel->form_id, $subscriptionModel);
                do_action('wppayform/subscription_payment_received_xendit', $submissionModel, $transaction, $submissionModel->form_id, $subscriptionModel);
            }
        }
    }

    /**
     * A Xendit plan has one price for all cycles, so the signup fee is part of that price
     * until the first cycle is charged. Throws on failure, so Xendit sends the event again.
     */
    private function removeSignupFee($recurringCharge)
    {
        $vendorSubscriptionId = $recurringCharge->plan_id ?? null;

        if (!$vendorSubscriptionId) {
            return;
        }

        $subscription = Subscription::where('vendor_subscriptipn_id', $vendorSubscriptionId)->first();

        if (!$subscription || 'completed' === $subscription->status || !$this->acceptsSubscription($subscription)) {
            return;
        }

        $chargedAmount = (int) round(($recurringCharge->amount ?? 0) * 100);
        list($recurringPrice, $priceWithFee) = XenditPlan::getPlanPrices($subscription);

        // Checked on every cycle, so a fee that is still in the price is removed after the next charge.
        if ($priceWithFee === $recurringPrice || $chargedAmount !== $priceWithFee) {
            return;
        }

        $planPath = 'recurring/plans/' . $vendorSubscriptionId;

        if (is_wp_error($this->makeApiCall($planPath, ['amount' => $recurringPrice / 100], $subscription->form_id, 'PATCH'))) {
            $plan = $this->makeApiCall($planPath, [], $subscription->form_id, 'GET');

            // Xendit rejects changes to an ended plan, which has no more cycles to charge.
            if (!is_wp_error($plan) && 'INACTIVE' === Arr::get($plan, 'status')) {
                return;
            }

            throw new \Exception('Could not update the Xendit plan price');
        }

        // Xendit sets a cycle's price when it creates the cycle, so the plan update misses the next one
        // if it already exists. Read the cycles after the update to catch one created just before it.
        $cycles = $this->makeApiCall($planPath . '/cycles', [], $subscription->form_id, 'GET', true);

        if (is_wp_error($cycles)) {
            throw new \Exception('Could not read the Xendit plan cycles');
        }

        foreach ($cycles['data'] as $cycle) {
            if ('SCHEDULED' !== Arr::get($cycle, 'status') || (int) round(Arr::get($cycle, 'amount', 0) * 100) !== $priceWithFee) {
                continue;
            }

            $updatedCycle = $this->makeApiCall($planPath . '/cycles/' . Arr::get($cycle, 'id'), ['amount' => $recurringPrice / 100], $subscription->form_id, 'PATCH');

            if (is_wp_error($updatedCycle)) {
                throw new \Exception('Could not update the Xendit cycle price');
            }
        }
    }

    /**
     * The next cycle can be charged before the fee is removed, for example during a Xendit outage.
     * The merchant has to refund that, so leave a note on the entry.
     * Only the first cycle should include the fee, so any later cycle charged with it is the extra one.
     */
    private function noteRepeatedSignupFee($subscription, $vendorChargeId, $amount, $cycleNumber)
    {
        list($recurringPrice, $priceWithFee) = XenditPlan::getPlanPrices($subscription);

        if ($priceWithFee === $recurringPrice || $amount !== $priceWithFee || 1 === $cycleNumber) {
            return;
        }

        // Without a cycle number, a charge is the extra one only if an earlier charge already took the fee.
        // A refund of that earlier charge does not make this one correct.
        if (!$cycleNumber) {
            $earlierCharge = Transaction::where('subscription_id', $subscription->id)
                ->where('payment_method', 'xendit')
                ->whereIn('status', self::FINAL_STATUSES)
                ->where('payment_total', $amount)
                ->where('charge_id', '!=', $vendorChargeId)
                ->first();

            if (!$earlierCharge) {
                return;
            }
        }

        SubmissionActivity::createActivity(array(
            'form_id' => $subscription->form_id,
            'submission_id' => $subscription->submission_id,
            'type' => 'activity',
            'created_by' => 'Paymattic BOT',
            'content' => sprintf(
                /* translators: %s: Xendit cycle ID */
                __('The signup fee was charged more than once. Please refund the extra signup fee and its tax, if any, for Xendit charge %s.', 'xendit-payment-for-paymattic'),
                sanitize_text_field($vendorChargeId)
            )
        ));
    }

    /**
     * Paymattic's pending-payment timeout fails the first transaction and cancels the
     * subscription locally, while the plan can still start at Xendit.
     */
    private function isTimedOut($initialTransaction)
    {
        return $initialTransaction && 'failed' === $initialTransaction->status;
    }

    /**
     * Late events must not reopen a finished subscription, except one that only timed out locally.
     */
    private function activateSubscription($subscriptionId, $isTimedOut = false, $status = 'active')
    {
        Subscription::where('id', $subscriptionId)
            ->whereNotIn('status', $isTimedOut ? ['completed'] : self::FINAL_SUBSCRIPTION_STATUSES)
            ->update([
                'status' => $status,
                'updated_at' => current_time('mysql')
            ]);
    }

    /**
     * A plan's inactivation can be recorded as a cancellation before its last cycle is listed as paid.
     * A newly recorded last cycle proves the term ran out, so it completes a cancelled subscription too.
     */
    private function maybeCompleteSubscription($subscriptionId, $submission, $cycleNumber, $isNewCharge = false)
    {
        $subscriptionModel = new Subscription();
        $subscription = $subscriptionModel->getSubscription($subscriptionId);
        $billTimes = absint($subscription->bill_times);

        // The cycle number still ends the subscription when an earlier cycle's webhook was missed.
        if (!$billTimes || max($cycleNumber, absint($subscription->bill_count)) < $billTimes) {
            return;
        }

        // Conditional update, so a repeated last cycle cannot fire the completion events twice.
        $isCompleted = Subscription::where('id', $subscriptionId)
            ->whereNotIn('status', $isNewCharge ? ['completed'] : self::FINAL_SUBSCRIPTION_STATUSES)
            ->update([
                'status' => 'completed',
                'updated_at' => current_time('mysql')
            ]);

        if (!$isCompleted) {
            return;
        }

        SubmissionActivity::createActivity(array(
            'form_id' => $submission->form_id,
            'submission_id' => $submission->id,
            'type' => 'activity',
            'created_by' => 'Paymattic BOT',
            'content' => __('The Subscription Term Period has been completed', 'xendit-payment-for-paymattic')
        ));

        $updatedSubscription = $subscriptionModel->getSubscription($subscriptionId);
        do_action('wppayform/subscription_payment_eot_completed', $submission, $updatedSubscription, $submission->form_id, []);
        do_action('wppayform/subscription_payment_eot_completed_xendit', $submission, $updatedSubscription, $submission->form_id, []);
    }

    private function handleRecurringFailed($data)
    {

        // Handle recurring failed event
        error_log('Recurring failed: ' . json_encode($data));
        error_log(print_r($data, true));
    }

    private function handlePaymentFailed($data)
    {
        // Handle payment failed event
        error_log('Payment failed: ' . json_encode($data));
    }

    public function makeApiCall($path, $args, $formId, $method = 'GET', $expectsList = false)
    {
        $apiKey = (new XenditSettings())->getApiKey($formId, $this->apiMode);
        // we are using basic authentication , we will use the api key as username and password empty so add : at the end
        $basicAuthCred = $apiKey . ':';
        $basicAuthCred = base64_encode($basicAuthCred);

        $headers = [
            'Content-Type' => 'application/json',
            'Authorization' => 'Basic ' . $basicAuthCred
        ];
    

        if ($method == 'POST') {
            $response = wp_remote_post('https://api.xendit.co/' . $path, [
                'headers' => $headers,
                'body' => json_encode($args)
            ]);

        } elseif ($method == 'PATCH') {
            $response = wp_remote_request('https://api.xendit.co/' . $path, [
                'method' => 'PATCH',
                'headers' => $headers,
                'body' => json_encode($args)
            ]);

        } else {
            // For GET requests, add query parameters to the URL
            $url = 'https://api.xendit.co/' . $path;
            if (!empty($args)) {
                $url .= '?' . http_build_query($args);
            }
            
            $response = wp_remote_get($url, [
                'headers' => $headers
            ]);
        }

        if (is_wp_error($response)) {
            return $response;
        }



        $body = wp_remote_retrieve_body($response);
        $responseData = json_decode($body, true);


        $isValid = $expectsList
            ? 200 === (int) wp_remote_retrieve_response_code($response) && is_array(Arr::get((array) $responseData, 'data'))
            : !empty($responseData['id']);

        if (!$isValid) {
            $message = Arr::get($responseData, 'detail');
            if (!$message) {
                $message = Arr::get($responseData, 'error.message');
            }
            if (!$message) {
                $message = 'Unknown Xendit API request error';
            }

            return new \WP_Error(423, $message, $responseData);
        }

        return $responseData;
    }

}
