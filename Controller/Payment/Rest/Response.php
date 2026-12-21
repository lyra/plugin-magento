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

class Response extends \Lyranetwork\Payzen\Controller\Payment\Response
{
    /**
     * @var \Lyranetwork\Payzen\Model\Api\Form\ResponseFactory
     */
    protected $payzenResponseFactory;

    /**
     * @var \Lyranetwork\Payzen\Helper\Rest
     */
    protected $restHelper;

    /**
     * @var \Lyranetwork\Payzen\Helper\Payment
     */
    protected $paymentHelper;

    /**
     * @param \Magento\Framework\App\Action\Context $context
     * @param \Magento\Quote\Api\CartRepositoryInterface $quoteRepository
     * @param \Lyranetwork\Payzen\Controller\Processor\ResponseProcessor $responseProcessor
     * @param \Magento\Framework\View\Result\PageFactory $resultPageFactory
     * @param \Lyranetwork\Payzen\Helper\Rest $restHelper
     * @param \Lyranetwork\Payzen\Helper\Payment $paymentHelper
     * @param \Lyranetwork\Payzen\Helper\OrderLock $orderLock
     */
    public function __construct(
        \Magento\Framework\App\Action\Context $context,
        \Magento\Quote\Api\CartRepositoryInterface $quoteRepository,
        \Lyranetwork\Payzen\Controller\Processor\ResponseProcessor $responseProcessor,
        \Magento\Framework\View\Result\PageFactory $resultPageFactory,
        \Lyranetwork\Payzen\Helper\Rest $restHelper,
        \Lyranetwork\Payzen\Helper\Payment $paymentHelper,
        \Lyranetwork\Payzen\Helper\OrderLock $orderLock
    ) {
        $this->restHelper = $restHelper;
        $this->payzenResponseFactory = $responseProcessor->getPayzenResponseFactory();

        parent::__construct($context, $quoteRepository, $responseProcessor, $resultPageFactory, $paymentHelper, $orderLock);
    }

    public function execute()
    {
        // Clear quote data.
        $this->dataHelper->getCheckout()->unsLastQuoteId()
            ->unsLastSuccessQuoteId()
            ->clearHelperData();

        return parent::execute();
    }

    protected function prepareResponse($params)
    {
        // Check the validity of the request.
        if (! $this->restHelper->checkResponseFormat($params)) {
            throw new ResponseException('Invalid response received. Content: ' . json_encode($params));
        }

        $answer = json_decode($params['kr-answer'], true);
        if (! is_array($answer)) {
            throw new ResponseException('Invalid response received. Content: ' . json_encode($params));
        }

        $authenticatedStores = $this->restHelper->authenticateResponse($params, $answer, false);

        // Wrap payment result to use traditional order creation tunnel.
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

        if ($response->getExtInfo('from_account')) {
            return [
                'response' => $response,
                'from_account' => true
            ];
        }

        $orderId = $response->get('order_id');
        if (! $orderId) {
            $this->dataHelper->log("Received empty Order ID.", \Psr\Log\LogLevel::ERROR);
            throw new ResponseException('Order ID is empty.');
        }

        $order = $this->dataHelper->getOrderByIncrementId($orderId);
        if (! $order || ! $order->getId()) {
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

        if (! in_array((string) $order->getStoreId(), $authenticatedStores, true)) {
            throw new ResponseException('REST signature does not match order store.');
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

        return parent::processResponse($order, $response);
    }
}
