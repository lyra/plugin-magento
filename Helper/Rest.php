<?php
/**
 * Copyright © Lyra Network.
 * This file is part of PayZen plugin for Magento 2. See COPYING.md for license details.
 *
 * @author    Lyra Network (https://www.lyra.com/)
 * @copyright Lyra Network
 * @license   https://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 */
namespace Lyranetwork\Payzen\Helper;

use Lyranetwork\Payzen\Model\Api\Form\Api as PayzenApi;
use Lyranetwork\Payzen\Model\ResponseException;

class Rest
{
    /**
     * @var \Lyranetwork\Payzen\Helper\Data
     */
    protected $dataHelper;

    protected $storeManager;

    /**
     * @param \Lyranetwork\Payzen\Helper\Data $dataHelper
     * @param \Magento\Store\Model\StoreManagerInterface $storeManager
     */
    public function __construct(
        \Lyranetwork\Payzen\Helper\Data $dataHelper,
        \Magento\Store\Model\StoreManagerInterface $storeManager
    ) {
        $this->dataHelper = $dataHelper;
        $this->storeManager = $storeManager;
    }

    public function authenticateResponse($params, array $answer, $isIpn)
    {
        $storeId = isset($answer['transactions'][0]['metadata']['store_id'])
            ? $answer['transactions'][0]['metadata']['store_id'] : null;
        if ($storeId !== null && ((! is_int($storeId) && ! is_string($storeId))
            || ! ctype_digit((string) $storeId))) {
            $this->dataHelper->log('Invalid store ID in REST response metadata.', \Psr\Log\LogLevel::ERROR);
            throw new ResponseException('Invalid store ID in REST response metadata.');
        }

        $stores = $this->storeManager->getStores(true);
        $authenticatedStores = [];

        // Older tokens do not contain a store ID: authenticate before looking up any order.
        foreach ($stores as $store) {
            if ($storeId !== null && (string) $store->getId() !== (string) $storeId) {
                continue;
            }

            $key = $isIpn ? $this->getPrivateKey($store->getId()) : $this->getReturnKey($store->getId());
            if ($this->checkResponseHash($params, $key)) {
                $authenticatedStores[] = (string) $store->getId();
            }
        }

        if (! $authenticatedStores) {
            $this->dataHelper->log('REST response authentication failed.', \Psr\Log\LogLevel::ERROR);
            throw new ResponseException('<span style="display:none">KO-Invalid REST signature.' . "\n" . '</span>');
        }

        return $authenticatedStores;
    }

    public function validateOrderPayment($order, $response)
    {
        $quoteId = $response->getExtInfo('quote_id');
        if ($quoteId && (string) $quoteId !== (string) $order->getQuoteId()) {
            $this->rejectOrderPayment($order, 'Payment quote does not match order quote.');
        }

        $accepted = $response->isAcceptedPayment();
        $quoteBasedFailure = ! $accepted && $quoteId;
        if (! $accepted && ! $quoteBasedFailure) {
            return;
        }

        if ($accepted && $response->get('operation_type') === 'CREDIT') {
            $paidStatus = $this->dataHelper->getCommonConfigData('registered_order_status', $order->getStoreId());
            if (in_array($order->getStatus(), [$paidStatus, 'complete'], true)) {
                return;
            }

            $this->rejectOrderPayment($order, 'A credit cannot confirm an unpaid order.');
        }

        $currency = PayzenApi::findCurrencyByAlphaCode($order->getOrderCurrencyCode());
        $amount = $order->getGrandTotal();
        if ($this->dataHelper->getCommonConfigData('online_transactions_currency', $order->getStoreId()) == '2'
            || ! $currency) {
            $currency = PayzenApi::findCurrencyByAlphaCode($order->getBaseCurrencyCode());
            $amount = $order->getBaseGrandTotal();
        }

        if (! $currency || (string) $response->get('currency') !== (string) PayzenApi::getCurrencyNumCode($currency->getAlpha3())) {
            $this->rejectOrderPayment($order, 'Payment currency does not match order currency.');
        }

        $paidAmount = $response->get('amount');
        $expectedAmount = $currency->convertAmountToInteger($amount);
        if ((! is_int($paidAmount) && ! is_string($paidAmount)) || ! ctype_digit((string) $paidAmount)
            || (string) $paidAmount !== (string) $expectedAmount) {
            if ((is_int($paidAmount) || is_string($paidAmount)) && ctype_digit((string) $paidAmount)) {
                $loggedPaidAmount = round($currency->convertAmountToFloat($paidAmount), $currency->getDecimals())
                    . ' ' . $currency->getAlpha3();
            } else {
                $loggedPaidAmount = is_scalar($paidAmount) ? substr((string) $paidAmount, 0, 64) : gettype($paidAmount);
            }

            $this->rejectOrderPayment($order, "Payment amount {$loggedPaidAmount} does not match order total "
                . "{$amount} {$currency->getAlpha3()}."
            );
        }

        if (! $accepted) {
            return;
        }

        if ($response->get('card_brand') === 'MULTI') {
            $sequence = json_decode($response->get('payment_seq'), true);
            if (! isset($sequence['transactions']) || ! is_array($sequence['transactions'])) {
                $this->rejectOrderPayment($order, 'Invalid payment sequence.');
            }

            $total = 0;
            $statuses = array_merge(PayzenApi::getSuccessStatuses(), PayzenApi::getPendingStatuses());
            foreach ($sequence['transactions'] as $transaction) {
                if (! isset($transaction['operation_type'], $transaction['trans_status'])
                    || $transaction['operation_type'] !== 'DEBIT'
                    || ! in_array($transaction['trans_status'], $statuses, true)) {
                    continue;
                }

                if (! isset($transaction['amount'], $transaction['currency'])
                    || (! is_int($transaction['amount']) && ! is_string($transaction['amount']))
                    || ! ctype_digit((string) $transaction['amount'])
                    || (string) $transaction['currency'] !== (string) $response->get('currency')) {
                    $this->rejectOrderPayment($order, 'Invalid amount or currency in payment sequence.');
                }

                $total += (int) $transaction['amount'];
            }

            if ((string) $total !== (string) $paidAmount) {
                $this->rejectOrderPayment($order, 'Payment sequence total does not match order total.');
            }
        }

        if ($response->get('operation_type') !== 'DEBIT') {
            $this->rejectOrderPayment($order, 'Invalid payment operation type.');
        }
    }

    private function rejectOrderPayment($order, $reason)
    {
        $message = "Invalid REST payment for order #{$order->getIncrementId()}: {$reason}";
        $this->dataHelper->log($message, \Psr\Log\LogLevel::ERROR);

        throw new ResponseException($message);
    }

    public function deactivateOrderQuote($order, \Magento\Quote\Api\CartRepositoryInterface $quoteRepository)
    {
        if (! $order->getQuoteId()) {
            $this->dataHelper->log("No quote associated with order #{$order->getIncrementId()}.", \Psr\Log\LogLevel::WARNING);

            return;
        }

        try {
            $quote = $quoteRepository->get($order->getQuoteId());
        } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
            $this->dataHelper->log("Quote #{$order->getQuoteId()} no longer exists for order #{$order->getIncrementId()}.", \Psr\Log\LogLevel::WARNING);

            return;
        }

        if ($quote->getIsActive()) {
            $quote->setIsActive(false);
            $quoteRepository->save($quote);
            $this->dataHelper->log("Cleared quote, order ID: #{$order->getIncrementId()}.");
        }
    }

    public function convertRestResult($answer, $isTransaction = false)
    {
        if (! is_array($answer) || empty($answer)) {
            return [];
        }

        $transactions = $this->getProperty($answer, 'transactions');
        $multiPaymentMean = false;

        if ($isTransaction) {
            $transaction = $answer;
        } else {
            if (! is_array($transactions) || empty($transactions)) {
                $transaction = $answer;
            } else {
                $transaction = $transactions[0];

                $transactionsFiltered = array_filter($transactions, function($trs) {
                    $successStatuses = array_merge(PayzenApi::getSuccessStatuses(), PayzenApi::getPendingStatuses());

                    return $trs['operationType'] === 'DEBIT' && in_array($trs['detailedStatus'], $successStatuses);
                });

                if (count($transactionsFiltered) > 1) {
                    $multiPaymentMean = isset($transactionsFiltered[0]['transactionDetails']['cardDetails']['sequenceType'])
                        && $transactionsFiltered[0]['transactionDetails']['cardDetails']['sequenceType'] == 'MULTI_PAYMENT_MEAN';
                }
            }
        }

        $response = [];

        $response['vads_url_check_src'] = $this->getProperty($answer, 'kr-src');
        $response['vads_order_cycle'] = $this->getProperty($answer, 'orderCycle');
        $response['vads_order_status'] = $this->getProperty($answer, 'orderStatus');

        if (($customer = $this->getProperty($answer, 'customer'))) {
            $response['vads_cust_email'] = $this->getProperty($customer, 'email');

            if ($billingDetails = $this->getProperty($customer, 'billingDetails')) {
                $response['vads_language'] = $this->getProperty($billingDetails, 'language');
            }
        }

        if ($orderDetails = $this->getProperty($answer, 'orderDetails')) {
            $response['vads_order_id'] = $this->getProperty($orderDetails, 'orderId');
        }

        $response = $this->convertRestTransaction($response, $transaction);

        if ($multiPaymentMean) {
            $payment_seq = array(
                'trans_id' => $response['vads_trans_id'],
                'transactions' => array()
            );

            foreach ($transactions as $trs) {
                $payment_seq['transactions'][] = self::convertRestTransaction(array(), $trs, '');
            }

            $response['vads_card_brand'] = 'MULTI';
            $response['vads_payment_seq'] = json_encode($payment_seq);
            $response['vads_amount'] = self::getProperty($orderDetails, 'orderTotalAmount');
            $response['vads_authorized_amount'] = self::getProperty($orderDetails, 'orderTotalAmount');
        }

        return $response;
    }

    private function convertRestTransaction($response, $transaction, $prefix = 'vads_') {
        $response[$prefix . 'result'] = $this->getProperty($transaction, 'errorCode') ? $this->getProperty($transaction, 'errorCode') : '00';
        $response[$prefix . 'extra_result'] = $this->getProperty($transaction, 'detailedErrorCode');

        if ($errorMessage = $this->getErrorMessage($transaction)) {
            $response[$prefix . 'error_message'] = $errorMessage;
        }

        $response[$prefix . 'trans_status'] = $this->getProperty($transaction, 'detailedStatus');
        $response[$prefix . 'trans_uuid'] = $this->getProperty($transaction, 'uuid');
        $response[$prefix . 'operation_type'] = $this->getProperty($transaction, 'operationType');
        $response[$prefix . 'effective_creation_date'] = $this->getProperty($transaction, 'creationDate');
        $response[$prefix . 'payment_config'] = 'SINGLE'; // Only single payments are possible via REST API at this time.

        $response[$prefix . 'amount'] = $this->getProperty($transaction, 'amount');
        $response[$prefix . 'currency'] = PayzenApi::getCurrencyNumCode($this->getProperty($transaction, 'currency'));

        if ($paymentToken = $this->getProperty($transaction, 'paymentMethodToken')) {
            $response[$prefix . 'identifier'] = $paymentToken;
            $response[$prefix . 'identifier_status'] = 'CREATED';
        }

        if (($metadata = $this->getProperty($transaction, 'metadata')) && is_array($metadata)) {
            foreach ($metadata as $key => $value) {
                $response[$prefix . 'ext_info_' . $key] = $value;
            }
        }

        if ($transactionDetails = $this->getProperty($transaction, 'transactionDetails')) {
            $response[$prefix . 'sequence_number'] = $this->getProperty($transactionDetails, 'sequenceNumber');

            // Workarround to adapt to REST API behavior.
            $effectiveAmount = $this->getProperty($transactionDetails, 'effectiveAmount');
            $effectiveCurrency = PayzenApi::getCurrencyNumCode($this->getProperty($transactionDetails, 'effectiveCurrency'));

            if ($effectiveAmount && $effectiveCurrency) {
                // Invert only if there is currency conversion.
                if ($effectiveCurrency !== $response[$prefix . 'currency']) {
                    $response[$prefix . 'effective_amount'] = $response[$prefix . 'amount'];
                    $response[$prefix . 'effective_currency'] = $response[$prefix . 'currency'];
                    $response[$prefix . 'amount'] = $effectiveAmount;
                    $response[$prefix . 'currency'] = $effectiveCurrency;
                } else {
                    $response[$prefix . 'effective_amount'] = $effectiveAmount;
                    $response[$prefix . 'effective_currency'] = $effectiveCurrency;
                }
            }

            $response[$prefix . 'warranty_result'] = $this->getProperty($transactionDetails, 'liabilityShift');
            $response[$prefix . 'wallet'] = $this->getProperty($transactionDetails, 'wallet');

            if ($cardDetails = $this->getProperty($transactionDetails, 'cardDetails')) {
                $response[$prefix . 'trans_id'] = $this->getProperty($cardDetails, 'legacyTransId'); // Deprecated.
                $response[$prefix . 'presentation_date'] = $this->getProperty($cardDetails, 'expectedCaptureDate');

                $response[$prefix . 'card_brand'] = $this->getProperty($cardDetails, 'effectiveBrand');
                $response[$prefix . 'card_number'] = $this->getProperty($cardDetails, 'pan');
                $response[$prefix . 'expiry_month'] = $this->getProperty($cardDetails, 'expiryMonth');
                $response[$prefix . 'expiry_year'] = $this->getProperty($cardDetails, 'expiryYear');

                $response[$prefix . 'payment_option_code'] = $this->getProperty($cardDetails, 'installmentNumber');


                if ($authorizationResponse = $this->getProperty($cardDetails, 'authorizationResponse')) {
                    $response[$prefix . 'auth_result'] = $this->getProperty($authorizationResponse, 'authorizationResult');
                    $response[$prefix . 'authorized_amount'] = $this->getProperty($authorizationResponse, 'amount');
                }

                if (($authenticationResponse = self::getProperty($cardDetails, 'authenticationResponse'))
                    && ($value = self::getProperty($authenticationResponse, 'value'))) {
                    $response[$prefix . 'threeds_status'] = self::getProperty($value, 'status');
                    $response[$prefix . 'threeds_auth_type'] = self::getProperty($value, 'authenticationType');
                    if ($authenticationValue = self::getProperty($value, 'authenticationValue')) {
                        $response[$prefix . 'threeds_cavv'] = self::getProperty($authenticationValue, 'value');
                    }
                } elseif (($threeDSResponse = self::getProperty($cardDetails, 'threeDSResponse'))
                    && ($authenticationResultData = self::getProperty($threeDSResponse, 'authenticationResultData'))) {
                    $response[$prefix . 'threeds_cavv'] = self::getProperty($authenticationResultData, 'cavv');
                    $response[$prefix . 'threeds_status'] = self::getProperty($authenticationResultData, 'status');
                    $response[$prefix . 'threeds_auth_type'] = self::getProperty($authenticationResultData, 'threeds_auth_type');
                }
            }

            if ($fraudManagement = $this->getProperty($transactionDetails, 'fraudManagement')) {
                if ($riskControl = $this->getProperty($fraudManagement, 'riskControl')) {
                    $response[$prefix . 'risk_control'] = '';

                    foreach ($riskControl as $value) {
                        if (! isset($value['name']) || ! isset($value['result'])) {
                            continue;
                        }

                        $response[$prefix . 'risk_control'] .= "{$value['name']}={$value['result']};";
                    }
                }

                if ($riskAssessments = $this->getProperty($fraudManagement, 'riskAssessments')) {
                    $response[$prefix . 'risk_assessment_result'] = $this->getProperty($riskAssessments, 'results');
                }
            }
        }

        return $response;
    }

    private function getErrorMessage($transaction)
    {
        $code = $this->getProperty($transaction, 'errorCode');
        if ($code) {
            return ucfirst($this->getProperty($transaction, 'errorMessage')) . ' (' . $code . ').';
        }

        return null;
    }

    public function checkResult($response, $expectedStatuses = [])
    {
        $answer = $response['answer'];

        if ($response['status'] !== 'SUCCESS') {
            $msg = $answer['errorMessage'] . ' (' . $answer['errorCode'] . ').';
            if (isset($answer['detailedErrorMessage']) && ! empty($answer['detailedErrorMessage'])) {
                $msg .= ' Detailed message: ' . $answer['detailedErrorMessage'] . ($answer['detailedErrorCode'] ?
                    ' (' . $answer['detailedErrorCode'] . ').' : '');
            }
            $this->dataHelper->log('Hash algorithm is not supported: ' . print_r($answer, true), \Psr\Log\LogLevel::ERROR);
            throw new \Lyranetwork\Payzen\Model\RestException($msg, $answer['errorCode']);
        } elseif (! empty($expectedStatuses) && ! in_array($answer['detailedStatus'], $expectedStatuses)) {
            throw new \UnexpectedValueException(
                "Unexpected transaction status returned ({$answer['detailedStatus']})."
            );
        }
    }

    private function getProperty($restResult, $key)
    {
        if (isset($restResult[$key])) {
            return $restResult[$key];
        }

        return null;
    }

    public function checkResponseFormat($data)
    {
        return isset($data['kr-hash'], $data['kr-hash-algorithm'], $data['kr-answer'])
            && is_string($data['kr-hash']) && is_string($data['kr-hash-algorithm'])
            && is_string($data['kr-answer']);
    }

    public function checkResponseHash($data, $key)
    {
        if (! $this->checkResponseFormat($data) || ! is_string($key) || $key === '') {
            return false;
        }

        $supportedSignAlgos = array('sha256_hmac');

        // Check if the hash algorithm is supported.
        if (! in_array($data['kr-hash-algorithm'], $supportedSignAlgos)) {
            $this->dataHelper->log('Hash algorithm is not supported: ' . $data['kr-hash-algorithm'], \Psr\Log\LogLevel::ERROR);
            return false;
        }

        // On some servers, / can be escaped.
        $krAnswer = str_replace('\/', '/', $data['kr-answer'] ? $data['kr-answer'] : '');

        $hash = hash_hmac('sha256', $krAnswer, $key);

        // Return true if calculated hash and sent hash are the same.
        return hash_equals($hash, $data['kr-hash']);
    }

    /**
     * Get REST API SHA 256 return key.
     *
     * @return string
     */
    public function getReturnKey($storeId = null)
    {
        $ctxMode = $this->dataHelper->getCommonConfigData('ctx_mode', $storeId);
        $field = ($ctxMode === 'TEST') ? 'rest_return_key_test' : 'rest_return_key_prod';

        return $this->dataHelper->getCommonConfigData($field, $storeId);
    }

    /**
     * Get REST API private key.
     *
     * @return string
     */
    public function getPrivateKey($storeId = null)
    {
        $ctxMode = $this->dataHelper->getCommonConfigData('ctx_mode', $storeId);
        $field = ($ctxMode === 'TEST') ? 'rest_private_key_test' : 'rest_private_key_prod';

        return $this->dataHelper->getCommonConfigData($field, $storeId);
    }

    public function checkIdentifier($identifier, $customerEmail)
    {
        try {
            $requestData = [
                'paymentMethodToken' => $identifier
            ];

            // Perform REST request to check identifier.
            $client = new \Lyranetwork\Payzen\Model\Api\Rest\Api(
                $this->dataHelper->getCommonConfigData('rest_url'),
                $this->dataHelper->getCommonConfigData('site_id'),
                $this->getPrivateKey()
            );

            $checkIdentifierResponse = $client->post('V4/Token/Get', json_encode($requestData));
            $this->checkResult($checkIdentifierResponse);

            $cancellationDate = $this->getProperty($checkIdentifierResponse['answer'], 'cancellationDate');
            if ($cancellationDate && (strtotime($cancellationDate) <= time())) {
                $this->dataHelper->log(
                    "Saved identifier for customer {$customerEmail} is expired on payment gateway in date of: {$cancellationDate}.",
                    \Psr\Log\LogLevel::WARNING
                );
                return false;
            }

            return true;
        } catch (\Exception $e) {
            $invalidIdentCodes = ['PSP_030', 'PSP_031', 'PSP_561', 'PSP_607'];

            if (in_array($e->getCode(), $invalidIdentCodes)) {
                // The identifier is invalid or doesn't exist.
                $this->dataHelper->log(
                    "Identifier for customer {$customerEmail} is invalid or doesn't exist: {$e->getMessage()}.",
                     \Psr\Log\LogLevel::WARNING
                );
                return false;
            } else {
                throw $e;
            }
        }
    }

    public function updateTransactionOrderId($transUuid, $orderId)
    {
        $params = [
            'uuid' => $transUuid,
            'orderId' => $orderId
        ];

        // Perform our request.
        $client = new \Lyranetwork\Payzen\Model\Api\Rest\Api(
            $this->dataHelper->getCommonConfigData('rest_url'),
            $this->dataHelper->getCommonConfigData('site_id'),
            $this->getPrivateKey()
        );

        $this->dataHelper->log("Calling /Transaction/UpdateDetails WebService to update order ID to {$orderId} for transaction with uuid {$transUuid}.");

        $response = $client->post('V4/Transaction/UpdateDetails', json_encode($params));

        if ($response['status'] !== 'SUCCESS') {
            $msg = "Error while updating order id for transaction with uuid {$transUuid}: " . $response['answer']['errorMessage'] . ' (' . $response['answer']['errorCode'] . ').';

            if (! empty($response['answer']['detailedErrorMessage'])) {
                $msg .= ' Detailed message: ' . $response['answer']['detailedErrorMessage'] .' (' . $response['answer']['detailedErrorCode'] . ').';
            }

            $this->dataHelper->log($msg, \Psr\Log\LogLevel::WARNING);
        } else {
            $this->dataHelper->log("Transaction order ID #{$orderId} successfully updated.");
        }
    }
}
