<?php
/**
 * Payplug - https://www.payplug.com/
 * Copyright © Payplug. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace Payplug\Payments\Helper;

use DateMalformedStringException;
use DateTime;
use Exception;
use Magento\Framework\Api\Filter;
use Magento\Framework\Api\FilterBuilderFactory;
use Magento\Framework\Api\Search\FilterGroup;
use Magento\Framework\Api\Search\FilterGroupBuilderFactory;
use Magento\Framework\Api\SearchCriteriaInterfaceFactory;
use Magento\Framework\Api\SortOrderBuilderFactory;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\PaymentException;
use Magento\Framework\MessageQueue\PublisherInterface as MessageQueuePublisherInterface;
use Magento\Framework\Model\AbstractModel;
use Magento\Sales\Api\Data\InvoiceInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderRepository;
use Magento\Sales\Model\ResourceModel\GridInterface;
use Payplug\Exception\ConfigurationException;
use Payplug\Exception\ConfigurationNotSetException;
use Payplug\Exception\HttpException;
use Payplug\Exception\UndefinedAttributeException;
use Payplug\Payments\Exception\OrderAlreadyProcessingException;
use Payplug\Payments\Gateway\Config\Amex;
use Payplug\Payments\Gateway\Config\ApplePay;
use Payplug\Payments\Gateway\Config\Bancontact;
use Payplug\Payments\Gateway\Config\Bizum;
use Payplug\Payments\Gateway\Config\Ideal;
use Payplug\Payments\Gateway\Config\InstallmentPlan;
use Payplug\Payments\Gateway\Config\Mybank;
use Payplug\Payments\Gateway\Config\Ondemand;
use Payplug\Payments\Gateway\Config\Oney;
use Payplug\Payments\Gateway\Config\OneyWithoutFees;
use Payplug\Payments\Gateway\Config\Satispay;
use Payplug\Payments\Gateway\Config\Scalapay;
use Payplug\Payments\Gateway\Config\Standard;
use Payplug\Payments\Gateway\Config\Wero;
use Payplug\Payments\Helper\Ondemand as OndemandHelper;
use Payplug\Payments\Logger\Logger as PayplugLogger;
use Payplug\Payments\Model\Order\InstallmentPlan as OrderInstallmentPlan;
use Payplug\Payments\Model\Order\Payment;
use Payplug\Payments\Model\Order\Processing;
use Payplug\Payments\Model\Order\ProcessingFactory as PayplugOrderProcessingFactory;
use Payplug\Payments\Model\OrderInstallmentPlanRepository;
use Payplug\Payments\Model\OrderPaymentRepository as PayplugOrderPaymentRepository;
use Payplug\Payments\Model\OrderProcessingRepository;
use Payplug\Payments\Service\CreateOrderInvoice;
use Payplug\Resource\InstallmentPlan as ResourceInstallmentPlan;
use Payplug\Resource\Payment as ResourcePayment;
use Payplug\Resource\PaymentAuthorization;
use Throwable;

class Data
{
    public const PPRO_PAYMENT_METHODS = [
        Bancontact::METHOD_CODE,
        Satispay::METHOD_CODE,
        Ideal::METHOD_CODE,
        Mybank::METHOD_CODE,
        Bizum::METHOD_CODE,
        Wero::METHOD_CODE,
        Scalapay::METHOD_CODE,
    ];

    /**
     * @param PayplugOrderPaymentRepository $payplugOrderPaymentRepository
     * @param OrderPaymentRepositoryInterface $orderPaymentRepository
     * @param OrderRepository $orderRepository
     * @param PayplugOrderProcessingFactory $orderProcessingFactory
     * @param OrderProcessingRepository $orderProcessingRepository
     * @param OrderInstallmentPlanRepository $orderInstallmentPlanRepository
     * @param GridInterface $salesGrid
     * @param SearchCriteriaInterfaceFactory $searchCriteriaInterfaceFactory
     * @param FilterBuilderFactory $filterBuilderFactory
     * @param FilterGroupBuilderFactory $filterGroupBuilderFactory
     * @param SortOrderBuilderFactory $sortOrderBuilderFactory
     * @param OndemandHelper $ondemandHelper
     * @param MessageQueuePublisherInterface $messageQueuePublisher
     * @param PayplugLogger $payplugLogger
     * @param OrderManagementInterface $orderManagement
     */
    public function __construct(
        private readonly PayplugOrderPaymentRepository $payplugOrderPaymentRepository,
        private readonly OrderPaymentRepositoryInterface $orderPaymentRepository,
        private readonly OrderRepository $orderRepository,
        private readonly PayplugOrderProcessingFactory $orderProcessingFactory,
        private readonly OrderProcessingRepository $orderProcessingRepository,
        private readonly OrderInstallmentPlanRepository $orderInstallmentPlanRepository,
        private readonly GridInterface $salesGrid,
        private readonly SearchCriteriaInterfaceFactory $searchCriteriaInterfaceFactory,
        private readonly FilterBuilderFactory $filterBuilderFactory,
        private readonly FilterGroupBuilderFactory $filterGroupBuilderFactory,
        private readonly SortOrderBuilderFactory $sortOrderBuilderFactory,
        private readonly OndemandHelper $ondemandHelper,
        private readonly MessageQueuePublisherInterface $messageQueuePublisher,
        private readonly PayplugLogger $payplugLogger,
        private readonly OrderManagementInterface $orderManagement
    ) {
    }

    /**
     * Get Order Payment
     *
     * @param int|string $orderId
     * @return Payment
     * @throws NoSuchEntityException
     */
    public function getOrderPayment(int|string $orderId): Payment
    {
        return $this->payplugOrderPaymentRepository->get($orderId, 'order_id');
    }

    /**
     * Get Order Payment by Payment ID
     *
     * @param int|string $paymentId
     * @return Payment
     * @throws NoSuchEntityException
     */
    public function getOrderPaymentByPaymentId(int|string $paymentId): Payment
    {
        return $this->payplugOrderPaymentRepository->get($paymentId, 'payment_id');
    }

    /**
     * Get Order Installment Plan
     *
     * @param int|string $orderId
     * @return OrderInstallmentPlan
     * @throws NoSuchEntityException
     */
    public function getOrderInstallmentPlan(int|string $orderId): OrderInstallmentPlan
    {
        return $this->orderInstallmentPlanRepository->get($orderId, 'order_id');
    }

    /**
     * Get order last payment
     *
     * @param int|string $orderId
     * @return Payment|null
     */
    public function getOrderLastPayment(int|string $orderId): ?Payment
    {
        $orderPayments = $this->getOrderPayments($orderId);

        return array_shift($orderPayments);
    }

    /**
     * Get order payments
     *
     * @param int|string $orderId
     * @return Payment[]
     */
    public function getOrderPayments(int|string $orderId): array
    {
        $criteria = $this->searchCriteriaInterfaceFactory->create();

        $filterGroups = [
            $this->getFieldFilter('order_id', $orderId),
        ];

        $criteria->setFilterGroups($filterGroups);

        $sortBuilder = $this->sortOrderBuilderFactory->create();
        $sortBuilder->setField('entity_id');
        $sortBuilder->setDescendingDirection();

        $sortOrder = $sortBuilder->create();

        $criteria->setSortOrders([$sortOrder]);

        $result = $this->payplugOrderPaymentRepository->getList($criteria);

        return $result->getItems();
    }

    /**
     * Get Field filter
     *
     * @param string $field
     * @param mixed $value
     * @param string $type
     * @return FilterGroup
     */
    private function getFieldFilter(string $field, mixed $value, string $type = 'eq'): FilterGroup
    {
        /** @var Filter $filter */
        $filterBuilder = $this->filterBuilderFactory->create();
        $filterBuilder->setField($field);
        $filterBuilder->setConditionType($type);
        $filterBuilder->setValue($value);
        $filter = $filterBuilder->create();

        /** @var FilterGroup $filterGroup */
        $filterGroupBuilder = $this->filterGroupBuilderFactory->create();
        $filterGroupBuilder->addFilter($filter);

        /** @var FilterGroup $filterGroup */
        $filterGroup = $filterGroupBuilder->create();

        return $filterGroup;
    }

    /**
     * Can update payment
     *
     * @param OrderInterface $order
     * @return bool
     */
    public function canUpdatePayment(OrderInterface $order): bool
    {
        if ($order->getPayment() === false) {
            return false;
        }

        if (!$this->isCodePayplugPayment($order->getPayment()->getMethod())) {
            return false;
        }

        $allowedStates = [
            Standard::METHOD_CODE => [
                Order::STATE_PENDING_PAYMENT,
                Order::STATE_PAYMENT_REVIEW
            ],
            InstallmentPlan::METHOD_CODE => [
                Order::STATE_PENDING_PAYMENT,
                Order::STATE_PAYMENT_REVIEW,
                Order::STATE_PROCESSING,
                Order::STATE_COMPLETE
            ],
            Ondemand::METHOD_CODE => [
                Order::STATE_PENDING_PAYMENT,
                Order::STATE_PAYMENT_REVIEW
            ],
            Oney::METHOD_CODE => [
                Order::STATE_PENDING_PAYMENT,
                Order::STATE_PAYMENT_REVIEW
            ],
            OneyWithoutFees::METHOD_CODE => [
                Order::STATE_PENDING_PAYMENT,
                Order::STATE_PAYMENT_REVIEW
            ],
            Bancontact::METHOD_CODE => [
                Order::STATE_PENDING_PAYMENT,
                Order::STATE_PAYMENT_REVIEW
            ],
            ApplePay::METHOD_CODE => [
                Order::STATE_PENDING_PAYMENT,
                Order::STATE_PAYMENT_REVIEW
            ],
            Amex::METHOD_CODE => [
                Order::STATE_PENDING_PAYMENT,
                Order::STATE_PAYMENT_REVIEW
            ],
            Satispay::METHOD_CODE => [
                Order::STATE_PENDING_PAYMENT,
                Order::STATE_PAYMENT_REVIEW
            ],
            Ideal::METHOD_CODE => [
                Order::STATE_PENDING_PAYMENT,
                Order::STATE_PAYMENT_REVIEW
            ],
            Mybank::METHOD_CODE => [
                Order::STATE_PENDING_PAYMENT,
                Order::STATE_PAYMENT_REVIEW
            ],
            Bizum::METHOD_CODE => [
                Order::STATE_PENDING_PAYMENT,
                Order::STATE_PAYMENT_REVIEW
            ],
            Wero::METHOD_CODE => [
                Order::STATE_PENDING_PAYMENT,
                Order::STATE_PAYMENT_REVIEW
            ],
            Scalapay::METHOD_CODE => [
                Order::STATE_PENDING_PAYMENT,
                Order::STATE_PAYMENT_REVIEW
            ],
        ];

        if (!in_array($order->getState(), $allowedStates[$order->getPayment()->getMethod()])) {
            return false;
        }

        return true;
    }

    /**
     * Can capture payment
     *
     * @param OrderInterface $order
     * @return bool
     */
    public function canCaptureOnline(OrderInterface $order): bool
    {
        $orderPayment = $order->getPayment();

        if ($orderPayment === null) {
            return false;
        }

        $isAuthorized = $orderPayment->getAdditionalInformation('is_authorized');

        if ($isAuthorized !== null) {
            return (bool) $isAuthorized;
        }

        /**
         * Double-check with API when the `is_authorized` flag is not set (possibly because of missing IPN)
         */
        $payplugPaymentId = $orderPayment->getAdditionalInformation('payplug_payment_id');

        if ($payplugPaymentId === null) {
            return false;
        }

        try {
            $payplugOrderPayment = $this->payplugOrderPaymentRepository->get($payplugPaymentId, 'payment_id');

            $payplugResourcePayment = $payplugOrderPayment->retrieve(
                $payplugOrderPayment->getScopeId($order),
                $payplugOrderPayment->getScope($order)
            );
        } catch (Throwable) {
            return false;
        }

        try {
            $isPaid = (bool) $payplugResourcePayment->__get('is_paid');

            /** @var PaymentAuthorization $autorization */
            $autorization = $payplugResourcePayment->__get('authorization');
        } catch (UndefinedAttributeException) {
            return false;
        }

        $autorizedAmount = (float) ($autorization->authorized_amount ?? null);

        if ($autorizedAmount > 0 && $isPaid === false) {
            return true;
        }

        return false;
    }

    /**
     * Can send new payment link
     *
     * @param OrderInterface $order
     * @return bool
     */
    public function canSendNewPaymentLink(OrderInterface $order): bool
    {
        if ($order->getPayment() === false) {
            return false;
        }

        if ($order->getPayment()->getMethod() != Ondemand::METHOD_CODE) {
            return false;
        }

        if (!$this->isOrderPending($order)) {
            return false;
        }

        return true;
    }

    /**
     * Update order status
     *
     * @param OrderInterface $order
     * @param bool $save
     * @return void
     * @throws AlreadyExistsException
     * @throws InputException
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function updateOrderStatus(OrderInterface $order, bool $save = true): void
    {
        $this->payplugLogger->info(
            sprintf(
                '%s: Updating Order: %s. Status: %s / State: %s.',
                __METHOD__,
                $order->getId(),
                $order->getStatus(),
                $order->getState()
            )
        );
        $field = null;

        if ($this->isOrderPending($order)) {
            try {
                $payplugOrderPayment = $this->getOrderPayment($order->getIncrementId());
                $payplugPayment = $payplugOrderPayment->retrieve(
                    $payplugOrderPayment->getScopeId($order),
                    $payplugOrderPayment->getScope($order)
                );
                if ($payplugPayment->is_paid && empty($payplugPayment->failure)) {
                    $this->payplugLogger->info(
                        sprintf(
                            '%s: Updating Order: %s state to Processing.',
                            __METHOD__,
                            $order->getId()
                        )
                    );
                    $order->setState(Order::STATE_PROCESSING);
                } elseif (!empty($payplugPayment->authorization->authorized_at) && empty($payplugPayment->failure)) {
                    $this->payplugLogger->info(
                        sprintf(
                            '%s: Updating Order: %s state to Payment Review.',
                            __METHOD__,
                            $order->getId()
                        )
                    );

                    $order->setStatus(Order::STATE_PAYMENT_REVIEW);
                    $order->setState(Order::STATE_PROCESSING);
                    $order->addCommentToStatusHistory(__('Transaction authorized but not yet captured.'))
                        ->setIsCustomerNotified(false);

                    $order->getPayment()->setRew(true);
                } elseif ($this->isOneyPending($payplugPayment)) {
                    $order->setStatus(Order::STATE_PAYMENT_REVIEW);
                    $order->setState(Order::STATE_PAYMENT_REVIEW);

                    $order->addCommentToStatusHistory(__('Transaction is waiting for a review from Oney'));
                }
            } catch (Exception $e) {
                $this->payplugLogger->info($e->getMessage());
            }
        }

        if ($order->getState() == Order::STATE_PROCESSING && $order->getStatus() !== Order::STATE_PAYMENT_REVIEW) {
            $field = 'processing_order_status';
        } elseif ($order->getState() == Order::STATE_CANCELED) {
            $field = 'canceled_order_status';
        }
        $this->payplugLogger->info(
            sprintf(
                '%s: Updating Order: %s status to %s.',
                __METHOD__,
                $order->getId(),
                $order->getState()
            )
        );
        if ($field !== null) {
            $orderStatus = $order->getPayment()->getMethodInstance()->getConfigData($field, $order->getStoreId());
            if (!empty($orderStatus) && $orderStatus !== $order->getStatus()) {
                $this->payplugLogger->info(
                    sprintf(
                        '%s: Adding Order: %s status %s to history.',
                        __METHOD__,
                        $order->getId(),
                        $orderStatus
                    )
                );
                $order->addStatusToHistory($orderStatus, (string)__('Custom Payplug Payments status'));
                if ($save) {
                    $this->orderRepository->save($order);
                    $this->payplugLogger->info(
                        sprintf('%s: Order %s saved with new status.', __METHOD__, $order->getId())
                    );
                }
            }
        }
    }

    /**
     * Update order
     *
     * @param OrderInterface $order
     * @param string|null $overrideStatus
     * @return OrderInterface
     * @throws AlreadyExistsException
     * @throws DateMalformedStringException
     * @throws InputException
     * @throws LocalizedException
     * @throws NoSuchEntityException
     * @throws OrderAlreadyProcessingException
     */
    public function updateOrder(OrderInterface $order, ?string $overrideStatus = null): OrderInterface
    {
        $this->payplugLogger->info(sprintf('%s: Updating Order %s.', __METHOD__, $order->getId()));
        try {
            $orderProcessing = $this->orderProcessingRepository->get($order->getId(), 'order_id');
            $createdAt = new DateTime($orderProcessing->getCreatedAt());
            if ($createdAt > new DateTime("now - 1 min")) {
                // Order is currently being processed
                throw new OrderAlreadyProcessingException((string)__('Order is currently being processed.'));
            }
            // Order has been set as processing for more than a minute
            // Delete and recreate a new flag
            $this->orderProcessingRepository->delete($orderProcessing);
        } catch (NoSuchEntityException) {
            $this->payplugLogger->info(
                'Order is not currently being processed. Create a new flag to block a concurrent process'
            );
        }

        try {
            $orderProcessing = $this->createOrderProcessing($order);
        } catch (Exception $e) {
            $this->payplugLogger->info($e->getMessage());
            return $order;
        }

        try {
            $order = $this->orderRepository->get($order->getId());
            if (!$this->canUpdatePayment($order)) {
                $this->orderProcessingRepository->delete($orderProcessing);
                return $order;
            }

            $this->updateOrderStatus($order);

            if ($overrideStatus !== null) {
                $order->setStatus($overrideStatus);
                $this->payplugLogger->info(
                    sprintf(
                        '%s: Forcing status %s on the order %s.',
                        __METHOD__,
                        $overrideStatus,
                        $order->getId()
                    )
                );
            }

            $this->orderRepository->save($order);

            // Update order payment after order save, to avoid wrong total due amount
            $this->updateOrderPayment($order);

            $this->refreshSalesGrid($order->getId());
        } finally {
            $this->orderProcessingRepository->delete($orderProcessing);
        }

        return $order;
    }

    /**
     * Get Payment
     *
     * @param OrderInterface $order
     * @return ResourcePayment
     * @throws NoSuchEntityException
     * @throws ConfigurationException
     * @throws ConfigurationNotSetException
     */
    public function getPaymentResource(OrderInterface $order): ResourcePayment
    {
        $orderPayment = $this->getPaymentForOrder($order);

        return $orderPayment->retrieve($orderPayment->getScopeId($order), $orderPayment->getScope($order));
    }

    /**
     * Check payment failure and abort payment if needed
     *
     * @param OrderInterface $order
     * @return void
     */
    public function checkPaymentFailureAndAbortPayment(OrderInterface $order): void
    {
        try {
            if ($order->getPayment() === false) {
                return;
            }

            $code = $order->getPayment()->getMethod();
            if ($code !== Standard::METHOD_CODE
                && $code !== InstallmentPlan::METHOD_CODE
            ) {
                return;
            }
            if ($this->isOrderPending($order)) {
                return;
            }

            $storeId = $order->getStoreId();
            $orderPayment = $this->getPaymentForOrder($order);
            if ($orderPayment === null) {
                return;
            }

            $payplugPayment = $orderPayment->retrieve(
                $orderPayment->getScopeId($order),
                $orderPayment->getScope($order)
            );

            if ($payplugPayment->failure
                && $payplugPayment->failure->code
                && strtolower($payplugPayment->failure->code ?? '') !== 'timeout'
            ) {
                $orderPayment->abort((int)$storeId);
            }
        } catch (HttpException $e) {
            $this->payplugLogger->error('Could not abort payment', [
                'order' => $order->getId(),
                'message' => $e->getErrorObject()['message'] ?? 'Payplug request error',
            ]);
        } catch (Exception $e) {
            $this->payplugLogger->error('Could not abort payment', [
                'message' => $e->getMessage(),
                'order' => $order->getId(),
            ]);
        }
    }

    /**
     * Get Payment for Order
     *
     * @param OrderInterface $order
     * @return Payment|null
     * @throws ConfigurationException
     * @throws ConfigurationNotSetException
     * @throws NoSuchEntityException
     */
    public function getPaymentForOrder(OrderInterface $order): ?Payment
    {
        if ($order->getPayment()->getMethod() === InstallmentPlan::METHOD_CODE) {
            $orderInstallmentPlan = $this->getOrderInstallmentPlan($order->getIncrementId());

            $installmentPlan = $orderInstallmentPlan->retrieve(
                $orderInstallmentPlan->getScopeId($order),
                $orderInstallmentPlan->getScope($order)
            );

            foreach ($installmentPlan->schedule as $schedule) {
                if (!empty($schedule->payment_ids) && is_array($schedule->payment_ids)) {
                    $paymentId = $schedule->payment_ids[0];
                    if (empty($paymentId)) {
                        continue;
                    }

                    try {
                        return $this->getOrderPaymentByPaymentId($paymentId);
                    } catch (NoSuchEntityException) {
                        $orderPayment = $this->payplugOrderPaymentRepository->create();
                        $orderPayment->setPaymentId($paymentId);
                        $orderPayment->setOrderId($order->getId());
                        $orderPayment->setIsSandbox($orderInstallmentPlan->isSandbox());

                        return $orderPayment;
                    }
                }
            }
        } else {
            return $this->getOrderPayment($order->getIncrementId());
        }

        return null;
    }

    /**
     * Can force order cancel
     *
     * @param OrderInterface $order
     * @return bool
     */
    public function canForceOrderCancel(OrderInterface $order): bool
    {
        $method = $order->getPayment()->getMethod();
        if (!$this->isCodePayplugPayment($method)
            || ($method !== Standard::METHOD_CODE
            && $method !== InstallmentPlan::METHOD_CODE
            && $method !== Ondemand::METHOD_CODE)
        ) {
            return false;
        }

        if (!$order->isPaymentReview()) {
            return false;
        }

        return true;
    }

    /**
     * Force order cancel
     *
     * @param OrderInterface $order
     * @return void
     * @throws AlreadyExistsException
     * @throws DateMalformedStringException
     * @throws InputException
     * @throws LocalizedException
     * @throws NoSuchEntityException
     * @throws OrderAlreadyProcessingException
     */
    public function forceOrderCancel(OrderInterface $order): void
    {
        if (!$order->canCancel()) {
            return;
        }
        if (!$this->canForceOrderCancel($order)) {
            return;
        }

        if ($this->canAbortInstallmentPlan($order)) {
            // If payment is an installment plan, preset transaction as pending
            // To avoid automatic creation of paid invoice when processing order's payment
            $order->getPayment()->setTransactionPending(true);
        }
        $order = $this->updateOrder($order);
        if (!$order->isPaymentReview()) {
            if ($order->getState() !== Order::STATE_CANCELED) {
                // Order is no longer in review and hasn't been canceled
                // It means that the payment was validated
                throw new LocalizedException(
                    __('The order has been updated without being canceled because its payment has been validated.')
                );
            }

            // Order isn't in review anymore, no need to process further
            return;
        }

        if ($this->cancelOrderPayment($order)) {
            // Now that the payment is canceled on payplug side
            // Trigger update order so that a regular process can cancel order
            $this->updateOrder($order);
        }
    }

    /**
     * Cancel order payment
     *
     * @param OrderInterface $order
     * @return bool
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function cancelOrderPayment(OrderInterface $order): bool
    {
        try {
            if ($this->canAbortInstallmentPlan($order)) {
                $this->cancelInstallmentPlan($order, true);

                return true;
            }

            $this->cancelStandardPayment($order);

            return true;
        } catch (HttpException $e) {
            $payplugError = $e->getErrorObject()['message'] ?? '';
            if ($payplugError === 'The payment was already aborted.') {
                // Payment is already aborted, keep processing to cancel order
                return true;
            }
            throw new LocalizedException(__('An error occurred. Please try again.'), $e);
        }
    }

    /**
     * Cancel installment plan
     *
     * @param OrderInterface $order
     * @param bool $cancelPayment
     * @return void
     * @throws NoSuchEntityException
     */
    public function cancelInstallmentPlan(OrderInterface $order, bool $cancelPayment = false): void
    {
        $storeId = $order->getStoreId();
        $orderInstallmentPlan = $this->getOrderInstallmentPlan($order->getIncrementId());
        if ($cancelPayment) {
            $installmentPlan = $orderInstallmentPlan->retrieve(
                $orderInstallmentPlan->getScopeId($order),
                $orderInstallmentPlan->getScope($order)
            );

            foreach ($installmentPlan->schedule as $schedule) {
                if (!empty($schedule->payment_ids) && is_array($schedule->payment_ids)) {
                    $paymentId = $schedule->payment_ids[0];
                    if (empty($paymentId)) {
                        continue;
                    }

                    try {
                        $orderPayment = $this->getOrderPaymentByPaymentId($paymentId);
                        $orderPayment->abort((int)$storeId);
                    } catch (NoSuchEntityException) {
                        $this->payplugLogger->info('Payment was not found - no need to abort it');
                    }
                }
            }
        }
        $orderInstallmentPlan->abort((int)$storeId);

        $installmentPlan = $orderInstallmentPlan->retrieve(
            $orderInstallmentPlan->getScopeId($order),
            $orderInstallmentPlan->getScope($order)
        );

        $this->updateInstallmentPlanStatus($orderInstallmentPlan, $installmentPlan);
    }

    /**
     * Cancel Standard Payment
     *
     * @param OrderInterface $order
     * @return void
     * @throws NoSuchEntityException
     */
    public function cancelStandardPayment(OrderInterface $order): void
    {
        $orderPayment = $this->getOrderPayment($order->getIncrementId());
        $orderPayment->abort((int)$order->getStoreId());
    }

    /**
     * Is order validated
     *
     * @param OrderInterface $order
     * @return bool
     * @throws NoSuchEntityException
     */
    public function isOrderValidated(OrderInterface $order): bool
    {
        if ($order->getState() == Order::STATE_PROCESSING || $order->getState() == Order::STATE_COMPLETE) {
            return true;
        }

        // If Oney payment is still being reviewed, order is validated but still in Payment Review state
        if (($order->getPayment()->getMethod() == Oney::METHOD_CODE
            || $order->getPayment()->getMethod() == OneyWithoutFees::METHOD_CODE)
            && $this->isOrderPending($order)
        ) {
            return true;
        }

        if ($order->getState() == Order::STATE_CANCELED) {
            return false;
        }

        if (!$this->isPaymentFailure($order)) {
            return true;
        }

        return false;
    }

    /**
     * Send new payment link
     *
     * @param OrderInterface $order
     * @param array $paymentLinkData
     * @return OrderInterface
     * @throws AlreadyExistsException
     * @throws DateMalformedStringException
     * @throws InputException
     * @throws LocalizedException
     * @throws NoSuchEntityException
     * @throws OrderAlreadyProcessingException
     * @throws PaymentException
     */
    public function sendNewPaymentLink(OrderInterface $order, array $paymentLinkData): OrderInterface
    {
        try {
            $orderProcessing = $this->orderProcessingRepository->get($order->getId(), 'order_id');
            $createdAt = new DateTime($orderProcessing->getCreatedAt());
            if ($createdAt > new DateTime("now - 1 min")) {
                // Order is currently being processed
                throw new OrderAlreadyProcessingException((string)__('Order is currently being processed.'));
            }
            // Order has been set as processing for more than a minute
            // Delete and recreate a new flag
            $this->orderProcessingRepository->delete($orderProcessing);
        } catch (NoSuchEntityException) {
            $this->payplugLogger->info(
                'Order is not currently being processed. Create a new flag to block concurrent process'
            );
        }

        try {
            $orderProcessing = $this->createOrderProcessing($order);
        } catch (Exception $e) {
            $this->payplugLogger->info($e->getMessage());
            return $order;
        }

        try {
            $order = $this->orderRepository->get($order->getId());
            if (!$this->canSendNewPaymentLink($order)) {
                $this->orderProcessingRepository->delete($orderProcessing);

                return $order;
            }

            $lastOrderPayment = $this->getOrderLastPayment($order->getIncrementId());
            $this->ondemandHelper->sendNewPaymentLink($order, $lastOrderPayment, $paymentLinkData);

            $this->orderRepository->save($order);
        } finally {
            $this->orderProcessingRepository->delete($orderProcessing);
        }

        return $order;
    }

    /**
     * Create Order Processing
     *
     * @param OrderInterface $order
     * @return Processing
     */
    private function createOrderProcessing(OrderInterface $order): Processing
    {
        $orderProcessing = $this->orderProcessingFactory->create();
        $orderProcessing->setOrderId($order->getId());
        $date = new DateTime();
        $orderProcessing->setCreatedAt($date->format('Y-m-d H:i:s'));
        $this->orderProcessingRepository->save($orderProcessing);

        return $orderProcessing;
    }

    /**
     * Can abort installment plan
     *
     * @param OrderInterface $order
     * @return bool
     */
    public function canAbortInstallmentPlan(OrderInterface $order): bool
    {
        if ($order->getPayment() === false) {
            return false;
        }

        if ($order->getPayment()->getMethod() != InstallmentPlan::METHOD_CODE) {
            return false;
        }

        return true;
    }

    /**
     * Get Installment Plan statuses label
     *
     * @return string[]
     */
    public function getInstallmentPlanStatusesLabel(): array
    {
        return [
            OrderInstallmentPlan::STATUS_NEW => 'New',
            OrderInstallmentPlan::STATUS_ONGOING => 'Ongoing',
            OrderInstallmentPlan::STATUS_ABORTED => 'Aborted',
            OrderInstallmentPlan::STATUS_COMPLETE => 'Complete',
        ];
    }

    /**
     * Is code a payplug payment
     *
     * @param string $code
     * @return bool
     */
    public function isCodePayplugPayment(string $code): bool
    {
        return in_array($code, [
            Standard::METHOD_CODE,
            InstallmentPlan::METHOD_CODE,
            Ondemand::METHOD_CODE,
            Oney::METHOD_CODE,
            OneyWithoutFees::METHOD_CODE,
            Bancontact::METHOD_CODE,
            ApplePay::METHOD_CODE,
            Amex::METHOD_CODE,
            Satispay::METHOD_CODE,
            Ideal::METHOD_CODE,
            Mybank::METHOD_CODE,
            Bizum::METHOD_CODE,
            Wero::METHOD_CODE,
            Scalapay::METHOD_CODE
        ]);
    }

    /**
     * Is code a payplug payment ppro
     *
     * @param string $code
     * @return bool
     */
    public function isCodePayplugPaymentPpro(string $code): bool
    {
        return in_array($code, self::PPRO_PAYMENT_METHODS);
    }

    /**
     * Update installment plan status
     *
     * @param OrderInstallmentPlan $orderInstallmentPlan
     * @param ResourceInstallmentPlan $installmentPlan
     * @return void
     */
    public function updateInstallmentPlanStatus(
        OrderInstallmentPlan $orderInstallmentPlan,
        ResourceInstallmentPlan $installmentPlan
    ): void {
        $status = OrderInstallmentPlan::STATUS_NEW;
        if ($installmentPlan->is_active && !$installmentPlan->is_fully_paid) {
            $status = OrderInstallmentPlan::STATUS_ONGOING;
        } elseif (!$installmentPlan->is_active) {
            $status = OrderInstallmentPlan::STATUS_COMPLETE;
            if (!$installmentPlan->is_fully_paid) {
                $status = OrderInstallmentPlan::STATUS_ABORTED;
            }
        }

        $orderInstallmentPlan->setStatus($status);
        $this->orderInstallmentPlanRepository->save($orderInstallmentPlan);
    }

    /**
     * Refresh sales grid
     *
     * @param int|string $orderId
     * @return void
     */
    public function refreshSalesGrid(int|string $orderId): void
    {
        $this->salesGrid->refresh($orderId);
    }

    /**
     * Update order payment
     *
     * @param OrderInterface $order
     * @return void
     * @throws AlreadyExistsException
     * @throws InputException
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    private function updateOrderPayment(OrderInterface $order): void
    {
        $payment = $order->getPayment();
        $transactionId = $payment->getLastTransId();
        $isInstallmentPlan = $order->getPayment()->getMethod() == InstallmentPlan::METHOD_CODE;

        if (count($order->getInvoiceCollection()) > 0 && !$isInstallmentPlan) {
            $order->getPayment()->update();
            $this->orderRepository->save($order);

            return;
        }

        $method = $payment->getMethodInstance();
        $method->setStore($order->getStoreId());
        $method->fetchTransactionInfo($payment, $transactionId);

        if ($payment->getIsTransactionApproved()
            || ($isInstallmentPlan && !$payment->getTransactionPending() && !$payment->getIsTransactionDenied())
        ) {
            $this->messageQueuePublisher->publish(CreateOrderInvoice::MESSAGE_QUEUE_TOPIC, (int)$order->getId());

            $this->payplugLogger->info(
                sprintf(
                    '%s: "%s" message published for order %s.',
                    __METHOD__,
                    CreateOrderInvoice::MESSAGE_QUEUE_TOPIC,
                    $order->getId()
                )
            );
        } elseif ($payment->getIsTransactionDenied()) {
            // fetchTransactionInfo has already checked payplug payment status, no need to do it again
            $this->cancelOrderAndInvoice($order, false);
        }
    }

    /**
     * Is payment failure
     *
     * @param OrderInterface $order
     * @return bool
     * @throws ConfigurationException
     * @throws ConfigurationNotSetException
     * @throws NoSuchEntityException
     */
    public function isPaymentFailure(OrderInterface $order): bool
    {
        if ($order->getPayment()->getMethod() == InstallmentPlan::METHOD_CODE) {
            $payment = $this->getOrderInstallmentPlan($order->getIncrementId());
        } else {
            $payment = $this->getOrderPayment($order->getIncrementId());
        }
        /** @var Payment|OrderInstallmentPlan $payplugPayment */
        $payplugPayment = $payment->retrieve($payment->getScopeId($order), $payment->getScope($order));

        if ($payplugPayment->failure) {
            return true;
        }

        return false;
    }

    /**
     * Cancel order and invoice
     *
     * @param OrderInterface $order
     * @param bool $checkPaymentStatus
     * @return bool True when the order is canceled, including when it was already canceled
     * @throws AlreadyExistsException
     * @throws InputException
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function cancelOrderAndInvoice(OrderInterface $order, bool $checkPaymentStatus = true): bool
    {
        if (!$this->isOrderPending($order)) {
            return $order->getState() === Order::STATE_CANCELED;
        }

        if ($checkPaymentStatus && !$this->isPaymentFailure($order)) {
            return false;
        }

        // Ondemand payments are aborted by OrderCancelObserver, which fails on an already aborted payment
        if ($order->getPayment()->getMethod() !== Ondemand::METHOD_CODE && !$this->abortPaymentBeforeCancel($order)) {
            return false;
        }

        $invoiceCollection = $order->getInvoiceCollection();

        if ($invoiceCollection->count() > 0) {
            /** @var InvoiceInterface $invoice */
            foreach ($invoiceCollection as $invoice) {
                $invoice->cancel();

                if ($invoice instanceof AbstractModel) {
                    $order->addRelatedObject($invoice);
                }
            }

            $this->orderRepository->save($order);
        }

        $this->orderManagement->cancel($order->getEntityId());

        /**
         * Reload the order canceled by OrderService::cancel(): the instance passed in may be stale
         */
        $order = $this->orderRepository->get($order->getEntityId());

        if ($order instanceof Order) {
            /**
             * The comment is added with $order->addCommentToStatusHistory()
             * instead of through OrderManagementInterface::addComment(),
             * which resets the order status to null on Magento 2.4.4 to 2.4.6.
             */
            $order->addCommentToStatusHistory(__('Payplug payment was not successful.'));
        }

        $this->orderRepository->save($order);

        return true;
    }

    /**
     * Abort the Payplug payment so that it can no longer be paid once the order is canceled
     *
     * @param OrderInterface $order
     * @return bool False when the payment could not be aborted and is not closed or could not be checked
     */
    private function abortPaymentBeforeCancel(OrderInterface $order): bool
    {
        try {
            $isInstallmentPlan = $order->getPayment()->getMethod() === InstallmentPlan::METHOD_CODE;
            $isHostedFieldsPayment = $isInstallmentPlan === false
                && $this->getOrderPayment($order->getIncrementId())->isHostedFieldsPayment();

            if ($isHostedFieldsPayment) {
                return true;
            }

            $this->cancelOrderPayment($order);

            return true;
        } catch (Throwable $e) {
            $this->payplugLogger->info('Payplug payment was not aborted before order cancel', [
                'order' => $order->getId(),
                'exception' => $e,
            ]);
        }

        try {
            $orderPayment = $this->getPaymentForOrder($order);

            if ($orderPayment === null) {
                return true;
            }

            $payplugPayment = $orderPayment->retrieve(
                $orderPayment->getScopeId($order),
                $orderPayment->getScope($order)
            );
        } catch (NoSuchEntityException $e) {
            $this->payplugLogger->info('Order canceled as no Payplug payment was found', [
                'order' => $order->getId(),
                'message' => $e->getMessage(),
            ]);

            return true;
        } catch (Throwable $e) {
            $this->payplugLogger->error('Order was not canceled as its Payplug payment could not be checked', [
                'order' => $order->getId(),
                'message' => $e->getMessage(),
            ]);

            return false;
        }

        if (!empty($payplugPayment->is_paid) || !empty($payplugPayment->authorization->authorized_at)) {
            $this->payplugLogger->info('Order was not canceled as its Payplug payment is paid or authorized', [
                'order' => $order->getId(),
            ]);

            return false;
        }

        return in_array(
            strtolower((string)($payplugPayment->failure->code ?? '')),
            ['aborted', 'timeout', 'refused_by_oney'],
            true
        );
    }

    /**
     * Is Order pending
     *
     * @param OrderInterface $order
     * @return bool
     */
    public function isOrderPending(OrderInterface $order): bool
    {
        return in_array($order->getState(), [Order::STATE_PENDING_PAYMENT, Order::STATE_PAYMENT_REVIEW]);
    }

    /**
     * Save Autorization Information on order payment
     *
     * @param OrderInterface $order
     * @param ResourceInstallmentPlan|ResourcePayment $payment
     * @return void
     */
    public function saveAutorizationInformation(
        OrderInterface $order,
        ResourceInstallmentPlan|ResourcePayment $payment
    ): void {
        $orderPayment = $order->getPayment();
        $authorizedAmount = $payment->authorization?->authorized_amount ?? null;
        $authorizedAt = $payment->authorization?->authorized_at ?? null;
        $expiresAt = $payment->authorization?->expires_at ?? null;

        if ($orderPayment === null || empty($authorizedAmount) || empty($authorizedAt)) {
            return;
        }

        $orderPayment->setAdditionalInformation('is_authorized', true);
        $orderPayment->setAdditionalInformation('authorized_amount', $authorizedAmount);
        $orderPayment->setAdditionalInformation('authorized_at', $authorizedAt);
        $orderPayment->setAdditionalInformation('expires_at', $expiresAt);
        $orderPayment->setAdditionalInformation('payplug_payment_id', $payment->id);

        try {
            $this->orderPaymentRepository->save($orderPayment);
            $this->payplugLogger->info('Autorization informations saved on order payment');
        } catch (Throwable $e) {
            $this->payplugLogger->error($e->getMessage());
        }
    }

    /**
     * Is Oney Pending
     *
     * @param ResourcePayment|null $paymentResource
     * @return bool
     */
    public function isOneyPending(?ResourcePayment $paymentResource): bool
    {
        if ($paymentResource && isset($paymentResource->payment_method)) {
            $paymentMethod = $paymentResource->payment_method;

            if ($paymentResource->is_paid === false
                && isset($paymentMethod['is_pending'])
                && isset($paymentMethod['type'])
            ) {
                return (str_contains($paymentMethod['type'], 'oney') && $paymentMethod['is_pending'] === true);
            }
        }

        return false;
    }
}
