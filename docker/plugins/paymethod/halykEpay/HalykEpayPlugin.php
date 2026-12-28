<?php

/**
 * Card payments through Halyk Bank's ePay service.
 *
 * The author opens the payment link from the "Payment Request" email and presses "Pay by card". The
 * journal asks the bank for a token for this one payment and sends the author to the bank's payment
 * page; card details never reach the journal. Afterwards the bank sends the author back, and also
 * notifies the journal directly. Either way the journal asks the bank for the payment's status and
 * records the fee as paid only if the bank says the money was taken, for this order, for the right
 * amount and currency, on the journal's own terminal.
 *
 * Settings: Settings > Distribution > Payments in OJS, or "payments" in journal/settings.json.
 */

namespace APP\plugins\paymethod\halykEpay;

use APP\core\Application;
use APP\core\Request;
use APP\facades\Repo;
use APP\payment\ojs\OJSPaymentManager;
use APP\template\TemplateManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PKP\components\forms\context\PKPPaymentSettingsForm;
use PKP\components\forms\FieldOptions;
use PKP\components\forms\FieldText;
use PKP\config\Config;
use PKP\context\Context;
use PKP\core\Core;
use PKP\db\DAORegistry;
use PKP\form\Form;
use PKP\notification\Notification;
use PKP\payment\QueuedPayment;
use PKP\plugins\Hook;
use PKP\plugins\PaymethodPlugin;
use PKP\security\Validation;
use RuntimeException;

class HalykEpayPlugin extends PaymethodPlugin
{
    public const NAME = 'HalykEpayPayment';

    /** What checking a payment with the bank found. */
    public const PAID = 'paid';
    public const ALREADY_PAID = 'alreadyPaid';
    public const DECLINED = 'declined';
    public const PENDING = 'pending';
    public const INVALID = 'invalid';

    /** Our entry type in a submission's activity log, which OJS needs as a number; outside OJS's own range. */
    public const LOG_FEE_PAID = 0x10000E01;

    /** Settings an administrator can change. */
    public const SETTINGS = ['testMode', 'clientId', 'terminalId', 'clientSecret'];

    /** Tests put a stand-in for the bank here. */
    public ?HalykEpayBank $bank = null;

    public function getName()
    {
        return self::NAME;
    }

    public function getDisplayName()
    {
        return __('plugins.paymethod.halykEpay.name');
    }

    public function getDescription()
    {
        return __('plugins.paymethod.halykEpay.description');
    }

    public function register($category, $path, $mainContextId = null)
    {
        if (!parent::register($category, $path, $mainContextId)) {
            return false;
        }
        $this->addLocaleData();
        Hook::add('Form::config::before', $this->addSettings(...));
        return true;
    }

    /** Adds the bank's settings to Settings > Distribution > Payments. */
    public function addSettings(string $hookName, $form): bool
    {
        $context = Application::get()->getRequest()->getContext();
        if ($form->id !== PKPPaymentSettingsForm::FORM_PAYMENT_SETTINGS || !$context) {
            return Hook::CONTINUE;
        }
        $id = $context->getId();
        $group = 'halykEpay';
        $form->addGroup(['id' => $group, 'label' => $this->getDisplayName(), 'showWhen' => 'paymentsEnabled'])
            ->addField(new FieldOptions('testMode', [
                'label' => __('plugins.paymethod.halykEpay.settings.testMode'),
                'description' => __('plugins.paymethod.halykEpay.settings.testMode.description'),
                'options' => [['value' => true, 'label' => __('common.enable')]],
                'value' => (bool) $this->getSetting($id, 'testMode'),
                'groupId' => $group,
            ]))
            ->addField(new FieldText('clientId', [
                'label' => __('plugins.paymethod.halykEpay.settings.clientId'),
                'value' => (string) $this->getSetting($id, 'clientId'),
                'groupId' => $group,
            ]))
            ->addField(new FieldText('terminalId', [
                'label' => __('plugins.paymethod.halykEpay.settings.terminalId'),
                'value' => (string) $this->getSetting($id, 'terminalId'),
                'groupId' => $group,
            ]))
            ->addField(new FieldText('clientSecret', [
                'label' => __('plugins.paymethod.halykEpay.settings.clientSecret'),
                'value' => (string) $this->getSetting($id, 'clientSecret'),
                'inputType' => 'password',
                'groupId' => $group,
            ]));
        return Hook::CONTINUE;
    }

    /** Saves the settings form; OJS calls it for every payment plugin. */
    public function saveSettings(string $hookName, array $args)
    {
        [$illuminateRequest, $request, , $updatedSettings] = $args; /** @var Collection $updatedSettings */
        $contextId = $request->getContext()->getId();
        foreach ($illuminateRequest->input() as $name => $value) {
            if (!in_array($name, self::SETTINGS, true)) {
                continue;
            }
            $value = $name === 'testMode' ? in_array($value, [true, 'true', '1', 1], true) : trim((string) $value);
            $this->updateSetting($contextId, $name, $value, $name === 'testMode' ? 'bool' : 'string');
            $updatedSettings->put($name, $value);
        }
        return Hook::CONTINUE;
    }

    public function isConfigured($context)
    {
        return $context !== null && $this->bank($context) !== null;
    }

    /** The bank, with the journal's merchant details; in test mode the bank's public test merchant fills gaps. */
    public function bank(Context $context): ?HalykEpayBank
    {
        if ($this->bank) {
            return $this->bank;
        }
        $id = $context->getId();
        $testMode = (bool) $this->getSetting($id, 'testMode');
        $merchant = [];
        foreach (['clientId', 'clientSecret', 'terminalId'] as $name) {
            $merchant[$name] = trim((string) $this->getSetting($id, $name)) ?: ($testMode ? HalykEpayBank::TEST_MERCHANT[$name] : '');
            if ($merchant[$name] === '') {
                return null;
            }
        }
        return new HalykEpayBank($testMode, $merchant['clientId'], $merchant['clientSecret'], $merchant['terminalId'], Application::get()->getHttpClient());
    }

    /** The page behind the payment link in the "Payment Request" email. */
    public function getPaymentForm($context, $queuedPayment)
    {
        $paymentManager = Application::get()->getPaymentManager($context);
        $form = new Form($this->getTemplateResource('paymentForm.tpl'));
        $isFee = $queuedPayment->getType() === OJSPaymentManager::PAYMENT_TYPE_PUBLICATION;
        $form->setData([
            // The fee under the journal's own name for it, such as "Article Processing Charge".
            'itemName' => ($isFee ? $context->getLocalizedData('publicationFeeName') : null) ?: $paymentManager->getPaymentName($queuedPayment),
            'title' => $this->itemTitle($queuedPayment),
            'amount' => self::amount($queuedPayment->getAmount()),
            'currency' => $queuedPayment->getCurrencyCode(),
            'queuedPaymentId' => $queuedPayment->getId(),
            'pluginName' => self::NAME,
            'sandbox' => (bool) Config::getVar('general', 'sandbox', false),
        ]);
        return $form;
    }

    /** Pages under payment/plugin/HalykEpayPayment/: start, return and notify. */
    public function handle($args, $request)
    {
        $context = $request->getContext();
        switch (array_shift($args)) {
            case 'start':
                $this->start($request, $context);
                return;
            case 'return':
                $this->showResult($request, $context);
                return;
            case 'notify':
                $this->notify($request, $context);
                return;
        }
        $request->redirect(null, 'index');
    }

    /** Asks the bank for a token for this payment and sends the author to the bank's payment page. */
    private function start(Request $request, Context $context): void
    {
        if (!Validation::isLoggedIn()) {
            Validation::redirectLogin();
        }
        $queuedPaymentId = (int) $request->getUserVar('queuedPaymentId');
        if (!$request->isPost() || !$request->checkCSRF()) {
            $request->redirect(null, 'payment', 'pay', [$queuedPaymentId]);
        }
        if (Config::getVar('general', 'sandbox', false)) {
            $this->message($request, 'common.sandbox');
            return;
        }
        $queuedPayment = $this->queuedPayment($context, $queuedPaymentId);
        if (!$queuedPayment) {
            $this->message($request, 'plugins.paymethod.halykEpay.notDue', [], [$request->url(null, 'dashboard', 'mySubmissions'), 'plugins.paymethod.halykEpay.toSubmissions']);
            return;
        }

        $bank = $this->bank($context);
        $invoiceId = (string) random_int(100000000000, 999999999999);
        $amount = self::amount($queuedPayment->getAmount());
        $currency = $queuedPayment->getCurrencyCode();
        $query = ['queuedPaymentId' => $queuedPaymentId, 'invoiceId' => $invoiceId];
        $returnUrl = $request->url(null, 'payment', 'plugin', [self::NAME, 'return'], $query);
        $notifyUrl = $request->url(null, 'payment', 'plugin', [self::NAME, 'notify'], $query);
        try {
            $token = $bank->paymentToken($invoiceId, $amount, $currency, $this->secretHash($context, $queuedPaymentId, $invoiceId), $notifyUrl);
        } catch (RuntimeException $e) {
            error_log("[halykEpay] Payment {$queuedPaymentId} could not start: {$e->getMessage()}");
            $this->message($request, 'plugins.paymethod.halykEpay.startFailed', [], [$request->url(null, 'payment', 'pay', [$queuedPaymentId]), 'plugins.paymethod.halykEpay.tryAgain']);
            return;
        }

        // The fields of the bank's halyk.pay() call ("Payment page" in its documentation).
        $user = $request->getUser();
        $payment = [
            'invoiceId' => $invoiceId,
            'backLink' => $returnUrl,
            'failureBackLink' => $returnUrl,
            'postLink' => $notifyUrl,
            'failurePostLink' => $notifyUrl,
            'language' => 'EN',
            'description' => mb_strcut($this->bankDescription($context, $queuedPayment), 0, 125, 'UTF-8'),
            'terminal' => $bank->terminalId,
            'amount' => (float) $amount,
            'currency' => $currency,
            'email' => $user ? $user->getEmail() : '',
            // Returned by the bank with the payment's status, which ties the payment to this order.
            'data' => json_encode(['queuedPaymentId' => $queuedPaymentId, 'contextId' => $context->getId()]),
            'auth' => $token,
        ];
        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->assign([
            'bankScript' => $bank->scriptUrl(),
            'payment' => json_encode($payment, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES),
            'payUrl' => $request->url(null, 'payment', 'pay', [$queuedPaymentId]),
        ]);
        $templateMgr->display($this->getTemplateResource('redirect.tpl'));
    }

    /** Where the bank's page sends the author back, after paying or giving up. */
    private function showResult(Request $request, Context $context): void
    {
        $queuedPaymentId = (int) $request->getUserVar('queuedPaymentId');
        $outcome = $this->settle($request, $context, $queuedPaymentId, (string) $request->getUserVar('invoiceId'));
        $payUrl = $request->url(null, 'payment', 'pay', [$queuedPaymentId]);
        $submissions = [$request->url(null, 'dashboard', 'mySubmissions'), 'plugins.paymethod.halykEpay.toSubmissions'];
        match ($outcome['result']) {
            self::PAID => $this->message($request, 'plugins.paymethod.halykEpay.paid', [], [$outcome['requestUrl'] ?: $submissions[0], 'plugins.paymethod.halykEpay.toSubmission']),
            self::ALREADY_PAID => $this->message($request, 'plugins.paymethod.halykEpay.paid', [], $submissions),
            self::DECLINED => $this->message($request, 'plugins.paymethod.halykEpay.declined', ['code' => htmlspecialchars($outcome['code'] ?? '')], [$payUrl, 'plugins.paymethod.halykEpay.tryAgain']),
            self::PENDING => $this->message($request, 'plugins.paymethod.halykEpay.pending', ['checkUrl' => htmlspecialchars($request->getCompleteUrl())], [$payUrl, 'plugins.paymethod.halykEpay.tryAgain']),
            default => $this->message($request, 'plugins.paymethod.halykEpay.invalid', [], $submissions),
        };
    }

    /** The bank's own notice about a payment. Only a hint to check: the status comes from the bank's API. */
    private function notify(Request $request, Context $context): void
    {
        $queuedPaymentId = (int) $request->getUserVar('queuedPaymentId');
        $invoiceId = (string) $request->getUserVar('invoiceId');
        $notice = json_decode((string) file_get_contents('php://input'), true);
        $notice = is_array($notice) ? $notice : $_POST;
        $hashMatches = !isset($notice['secret_hash']) || hash_equals($this->secretHash($context, $queuedPaymentId, $invoiceId), (string) $notice['secret_hash']);
        $invoiceMatches = !isset($notice['invoiceId']) || (string) $notice['invoiceId'] === $invoiceId;
        if (!$hashMatches || !$invoiceMatches) {
            error_log("[halykEpay] Ignored a notice for payment {$queuedPaymentId}, order {$invoiceId}: it does not match the order.");
            http_response_code(400);
            echo 'Unknown order';
            return;
        }
        if (!Config::getVar('general', 'sandbox', false)) {
            $this->settle($request, $context, $queuedPaymentId, $invoiceId);
        }
        header('Content-Type: text/plain');
        echo 'OK';
    }

    /**
     * Asks the bank about a payment and, if it was paid as ordered, records the fee as paid. Safe to call
     * any number of times, also at once: the fee is recorded once.
     *
     * @return array{result: string, requestUrl?: ?string, code?: string}
     */
    public function settle(Request $request, Context $context, int $queuedPaymentId, string $invoiceId): array
    {
        $bank = $this->bank($context);
        if (!$bank || $queuedPaymentId <= 0 || !preg_match('/^\d{12}$/', $invoiceId)) {
            return ['result' => self::INVALID];
        }
        $queuedPayment = $this->queuedPayment($context, $queuedPaymentId);
        try {
            $status = $bank->transactionStatus($invoiceId);
        } catch (RuntimeException $e) {
            error_log("[halykEpay] Payment {$queuedPaymentId}, order {$invoiceId}: {$e->getMessage()}");
            return ['result' => self::PENDING];
        }

        $transaction = is_array($status['transaction'] ?? null) ? $status['transaction'] : [];
        $state = strtoupper((string) ($transaction['statusName'] ?? ''));
        if ($status['resultCode'] === '101' || in_array($state, ['REJECT', 'CANCEL', 'REFUND', 'FAILED'], true)) {
            return ['result' => self::DECLINED, 'code' => (string) ($transaction['reasonCode'] ?? '')];
        }
        if ($status['resultCode'] !== '100' || $state !== 'CHARGE') {
            if ($state === 'AUTH') {
                error_log("[halykEpay] Order {$invoiceId} is only authorised, not charged: the terminal must use one-step payments.");
            }
            return ['result' => self::PENDING];
        }

        $data = json_decode((string) ($transaction['data'] ?? ''), true);
        $forThisOrder = (string) ($transaction['invoiceID'] ?? '') === $invoiceId
            && strcasecmp((string) ($transaction['terminalID'] ?? ''), $bank->terminalId) === 0
            && is_array($data) && ($data['queuedPaymentId'] ?? null) === $queuedPaymentId && ($data['contextId'] ?? null) === $context->getId();
        if (!$forThisOrder) {
            error_log("[halykEpay] Order {$invoiceId} was charged, but not for payment {$queuedPaymentId} of this journal; ignored.");
            return ['result' => self::INVALID];
        }
        if (!$queuedPayment) {
            return ['result' => self::ALREADY_PAID];
        }
        $amountMatches = abs((float) ($transaction['amount'] ?? 0) - $queuedPayment->getAmount()) < 0.005;
        if (!$amountMatches || strcasecmp((string) ($transaction['currency'] ?? ''), $queuedPayment->getCurrencyCode()) !== 0) {
            error_log("[halykEpay] Order {$invoiceId} was charged {$transaction['amount']} {$transaction['currency']}, but payment {$queuedPaymentId} is for {$queuedPayment->getAmount()} {$queuedPayment->getCurrencyCode()}; not recorded.");
            return ['result' => self::INVALID];
        }

        // The bank's notice and the author's return can arrive together; the row lock lets one record it.
        $recorded = DB::transaction(function () use ($request, $context, $queuedPayment, $queuedPaymentId) {
            if (DB::table('queued_payments')->where('queued_payment_id', $queuedPaymentId)->lockForUpdate()->first() === null) {
                return false;
            }
            Application::get()->getPaymentManager($context)->fulfillQueuedPayment($request, $queuedPayment, self::NAME);
            return true;
        });
        if (!$recorded) {
            return ['result' => self::ALREADY_PAID];
        }

        Notification::withAssoc(Application::ASSOC_TYPE_QUEUED_PAYMENT, $queuedPaymentId)
            ->withType(Notification::NOTIFICATION_TYPE_PAYMENT_REQUIRED)
            ->delete();
        $this->logPayment($request, $queuedPayment, $transaction);
        return ['result' => self::PAID, 'requestUrl' => $queuedPayment->getRequestUrl()];
    }

    /** Puts the bank's reference on the submission's activity log, for refunds and accounting. */
    private function logPayment(Request $request, QueuedPayment $queuedPayment, array $transaction): void
    {
        $message = __('plugins.paymethod.halykEpay.log', [
            'amount' => self::amount($queuedPayment->getAmount()),
            'currency' => $queuedPayment->getCurrencyCode(),
            'invoiceId' => $transaction['invoiceID'] ?? '',
            'reference' => $transaction['reference'] ?? '',
            'transactionId' => $transaction['id'] ?? '',
        ]);
        error_log("[halykEpay] {$message}");
        if ($queuedPayment->getType() !== OJSPaymentManager::PAYMENT_TYPE_PUBLICATION) {
            return;
        }
        Repo::eventLog()->add(Repo::eventLog()->newDataObject([
            'assocType' => Application::ASSOC_TYPE_SUBMISSION,
            'assocId' => $queuedPayment->getAssocId(),
            'eventType' => self::LOG_FEE_PAID,
            // The author when they come back from the bank; nobody when the bank's notice records it.
            'userId' => $request->getUser()?->getId(),
            'message' => $message,
            'isTranslated' => true,
            'dateLogged' => Core::getCurrentDate(),
        ]));
    }

    private function queuedPayment(Context $context, int $queuedPaymentId): ?QueuedPayment
    {
        $queuedPaymentDao = DAORegistry::getDAO('QueuedPaymentDAO'); /** @var \PKP\payment\QueuedPaymentDAO $queuedPaymentDao */
        $queuedPayment = $queuedPaymentId > 0 ? $queuedPaymentDao->getById($queuedPaymentId) : null;
        return $queuedPayment && $queuedPayment->getContextId() === $context->getId() ? $queuedPayment : null;
    }

    /** Returned in the bank's notice; shows that the notice is about an order this journal made. */
    private function secretHash(Context $context, int $queuedPaymentId, string $invoiceId): string
    {
        $key = (string) $this->getSetting($context->getId(), 'clientSecret') ?: Config::getVar('security', 'salt', '');
        return substr(hash_hmac('sha256', "{$context->getId()}:{$queuedPaymentId}:{$invoiceId}", $key), 0, 32);
    }

    private function itemTitle(QueuedPayment $queuedPayment): string
    {
        if ($queuedPayment->getType() !== OJSPaymentManager::PAYMENT_TYPE_PUBLICATION) {
            return '';
        }
        $submission = Repo::submission()->get($queuedPayment->getAssocId());
        return $submission ? (string) $submission->getCurrentPublication()->getLocalizedFullTitle() : '';
    }

    /** What the author's bank statement and the journal's bank cabinet show. */
    private function bankDescription(Context $context, QueuedPayment $queuedPayment): string
    {
        $journal = $context->getLocalizedData('acronym') ?: $context->getLocalizedName();
        if ($queuedPayment->getType() === OJSPaymentManager::PAYMENT_TYPE_PUBLICATION) {
            return __('plugins.paymethod.halykEpay.bankDescription', ['journal' => $journal, 'submissionId' => $queuedPayment->getAssocId()]);
        }
        return $journal . ': ' . Application::get()->getPaymentManager($context)->getPaymentName($queuedPayment);
    }

    /** "150", "150.5": the amount as the bank receives it. */
    public static function amount(float $amount): string
    {
        return rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');
    }

    private function message(Request $request, string $key, array $params = [], ?array $back = null): void
    {
        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->assign([
            'pageTitle' => 'plugins.paymethod.halykEpay.pageTitle',
            'messageTranslated' => __($key, $params),
            'backLink' => $back[0] ?? null,
            'backLinkLabel' => $back[1] ?? null,
        ]);
        $templateMgr->display('frontend/pages/message.tpl');
    }
}
