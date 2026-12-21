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

use Lyranetwork\Payzen\Model\ResponseException;

class OrderLock
{
    protected $resourceConnection;

    protected $orderFactory;

    protected $dataHelper;

    public function __construct(
        \Magento\Framework\App\ResourceConnection $resourceConnection,
        \Magento\Sales\Model\OrderFactory $orderFactory,
        \Lyranetwork\Payzen\Helper\Data $dataHelper
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->orderFactory = $orderFactory;
        $this->dataHelper = $dataHelper;
    }

    public function execute($order, callable $process)
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();

        try {
            $quoteCustomer = null;

            // All callbacks lock in the same order and reload after a competing callback commits.
            foreach (['quote' => $order->getQuoteId(), 'sales_order' => $order->getId()] as $table => $id) {
                if ($table === 'quote' && ! $id) {
                    $this->dataHelper->log("No quote associated with order #{$order->getIncrementId()}.", \Psr\Log\LogLevel::WARNING);

                    continue;
                }

                $select = $connection->select()
                    ->from(
                        $this->resourceConnection->getTableName($table),
                        $table === 'quote' ? ['entity_id', 'customer_id', 'customer_email'] : ['entity_id']
                    )
                    ->where('entity_id = ?', $id)
                    ->forUpdate(true);
                $row = $connection->fetchRow($select);
                if (! $row) {
                    if ($table === 'quote') {
                        $this->dataHelper->log("Quote #{$id} no longer exists for order #{$order->getIncrementId()}.", \Psr\Log\LogLevel::WARNING);
                        continue;
                    }

                    throw new ResponseException("Cannot lock {$table} #{$id} for payment.");
                }

                if ($table === 'quote') {
                    $quoteCustomer = $row;
                }
            }

            $orderId = $order->getId();
            $order = $this->orderFactory->create();
            $order->getResource()->load($order, $orderId);
            if ($quoteCustomer !== null) {
                $this->validateCustomer($order, $quoteCustomer);
            }

            $result = $process($order);
            $connection->commit();

            return $result;
        } catch (\Throwable $e) {
            $connection->rollBack();
            $this->dataHelper->log('Payment processing failed: ' . $e->getMessage(), \Psr\Log\LogLevel::ERROR);

            throw $e;
        }
    }

    private function validateCustomer($order, array $quoteCustomer)
    {
        $orderCustomerId = $order->getCustomerId();
        $quoteCustomerId = $quoteCustomer['customer_id'];

        if ($orderCustomerId || $quoteCustomerId) {
            $matches = $orderCustomerId && $quoteCustomerId
                && (string) $orderCustomerId === (string) $quoteCustomerId;
        } else {
            $orderEmail = trim((string) $order->getCustomerEmail());
            $quoteEmail = trim((string) $quoteCustomer['customer_email']);
            $matches = $orderEmail !== '' && $quoteEmail !== ''
                && strcasecmp($orderEmail, $quoteEmail) === 0;
        }

        if (! $matches) {
            throw new ResponseException(
                "Customer does not match quote #{$order->getQuoteId()} for order #{$order->getIncrementId()}."
            );
        }
    }
}
