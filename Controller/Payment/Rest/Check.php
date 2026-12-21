<?php
/**
 * Copyright © Lyra Network.
 * This file is part of PayZen plugin for Magento 2. See COPYING.md for license details.
 *
 * @author    Lyra Network (https://www.lyra.com/)
 * @copyright Lyra Network
 * @license   https://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 */
namespace Lyranetwork\Payzen\Controller\Payment\Rest;

use Lyranetwork\Payzen\Model\ResponseException;

class Check extends \Lyranetwork\Payzen\Controller\Payment\Check
{
    /**
     * @var \Lyranetwork\Payzen\Helper\Data
     */
    protected $dataHelper;

    /**
     * @var \Magento\Store\Model\StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var \Magento\Quote\Api\CartRepositoryInterface
     */
    protected $quoteRepository;

    /**
     * @var \Lyranetwork\Payzen\Model\Api\Form\ResponseFactory
     */
    protected $payzenResponseFactory;

    /**
     * @var \Lyranetwork\Payzen\Helper\Rest
     */
    protected $restHelper;

    /**
     * @param \Magento\Framework\App\Action\Context $context
     * @param \Lyranetwork\Payzen\Controller\Processor\CheckProcessor $checkProcessor
     * @param \Magento\Framework\Controller\Result\RawFactory $rawResultFactory
     * @param \Lyranetwork\Payzen\Helper\Rest $restHelper
     * @param \Magento\Quote\Api\CartRepositoryInterface $quoteRepository
     * @param \Lyranetwork\Payzen\Helper\OrderLock $orderLock
     */
    public function __construct(
        \Magento\Framework\App\Action\Context $context,
        \Lyranetwork\Payzen\Controller\Processor\CheckProcessor $checkProcessor,
        \Magento\Framework\Controller\Result\RawFactory $rawResultFactory,
        \Lyranetwork\Payzen\Helper\Rest $restHelper,
        \Magento\Quote\Api\CartRepositoryInterface $quoteRepository,
        \Lyranetwork\Payzen\Helper\OrderLock $orderLock
    ) {
        $this->restHelper = $restHelper;
        $this->quoteRepository = $quoteRepository;
        $this->dataHelper = $checkProcessor->getDataHelper();
        $this->storeManager = $checkProcessor->getStoreManager();
        $this->payzenResponseFactory = $checkProcessor->getPayzenResponseFactory();

        parent::__construct($context, $checkProcessor, $rawResultFactory, $orderLock);
    }

    protected function prepareResponse($params)
    {
        // Check the validity of the request.
        if (! $this->restHelper->checkResponseFormat($params)) {
            $this->dataHelper->log('Invalid response received. Content: ' . json_encode($params), \Psr\Log\LogLevel::ERROR);
            throw new ResponseException('<span style="display:none">KO-Invalid IPN request received.' . "\n" . '</span>');
        }

        $answer = json_decode($params['kr-answer'], true);
        if (! is_array($answer)) {
            $this->dataHelper->log('Invalid response received. Content: ' . json_encode($params), \Psr\Log\LogLevel::ERROR);
            throw new ResponseException('<span style="display:none">KO-Invalid IPN request received.' . "\n" . '</span>');
        }

        $authenticatedStores = $this->restHelper->authenticateResponse($params, $answer, true);

        // Wrap payment result to use traditional order creation tunnel.
        $answer['kr-src'] = isset($params['kr-src']) ? $params['kr-src'] : '';
        $data = $this->restHelper->convertRestResult($answer);

        // Convert REST result to standard form response.
        $response = $this->payzenResponseFactory->create(
            [
                'params' => $data,
                'ctx_mode' => null,
                'key_test' => '',
                'key_prod' => '',
                'algo' => null
            ]
        );

        $orderId = $response->get('order_id');
        if (! $orderId) {
            $this->dataHelper->log("Received empty Order ID.", \Psr\Log\LogLevel::ERROR);

            $abandonedPayment = isset($answer['orderCycle']) && ($answer['orderCycle'] === 'CLOSED') && isset($answer['orderStatus']) && ($answer['orderStatus'] === 'ABANDONED') && empty($response->getTransStatus());
            if ($abandonedPayment) {
                $this->dataHelper->log('Abandoned payment IPN ignored.');
                $this->dataHelper->log('IPN URL PROCESS END.');
                throw new ResponseException('Abandoned payment IPN ignored.');
            } else {
                throw new ResponseException('Order ID is empty.');
            }
        }

        $order = $this->dataHelper->getOrderByIncrementId($orderId);
        if (! $order) {
            $quoteId = null;
            $this->dataHelper->log("Order not found with ID #{$orderId}.", \Psr\Log\LogLevel::ERROR);
            if ($quoteId = $response->getExtInfo("quote_id")) {
                $this->dataHelper->log("Searching order by quote ID #{$quoteId}.");

                $order = $this->dataHelper->getOrderByQuoteId($quoteId);
            }

            if (! $quoteId || ! $order) {
                throw new ResponseException("Order not found with ID #{$orderId} and quote ID #{$quoteId}.");
            }
        }

        $storeId = $order->getStoreId();
        if (! in_array((string) $storeId, $authenticatedStores, true)) {
            $this->dataHelper->log("REST signature does not match store for order #{$orderId}.", \Psr\Log\LogLevel::ERROR);
            throw new ResponseException('REST signature does not match order store.');
        }

        $this->storeManager->setCurrentStore($storeId);

        // Case of failure or expiration when retries are enabled and Update Order option is not enabled, do nothing before last attempt.
        if (! $response->isAcceptedPayment() && ($response->get('order_cycle') !== 'CLOSED')
            && ! $response->getExtInfo('update_order') && ($response->get('url_check_src') !== 'MERCH_BO')) {
            $this->dataHelper->log("Payment is not accepted but buyer can try to re-order. Do not process order at this time.
                Order ID: #{$orderId}.");
            throw new ResponseException($response->getOutputForGateway('payment_ko_bis'));
        }

        if (in_array($response->getTransStatus(), \Lyranetwork\Payzen\Helper\Data::$abandonedStatuses) || $response->get('order_status') === 'ABANDONED') {
            $this->dataHelper->log("Abandoned or Expired payment IPN ignored for order #{$order->getIncrementId()}.");

            throw new ResponseException('KO-Payment abandoned or expired.');
        }

        return [
            'response' => $response,
            'order' => $order
        ];
    }

    protected function processResponse($order, $response)
    {
        $this->restHelper->validateOrderPayment($order, $response);
        $this->restHelper->deactivateOrderQuote($order, $this->quoteRepository);

        if ((string) $response->get('order_id') !== (string) $order->getIncrementId()) {
            $this->restHelper->updateTransactionOrderId($response->get('trans_uuid'), $order->getIncrementId());
        }

        return parent::processResponse($order, $response);
    }
}
