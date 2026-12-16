<?php
/**
 * Payplug - https://www.payplug.com/
 * Copyright © Payplug. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace Payplug\Payments\Controller\Payment;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\OrderFactory;
use Payplug\Payments\Gateway\Config\ApplePay as ApplePayConfig;
use Payplug\Payments\Gateway\Config\Bizum as BizumConfig;
use Payplug\Payments\Gateway\Config\Ideal as IdealConfig;
use Payplug\Payments\Gateway\Config\Mybank as MybankConfig;
use Payplug\Payments\Gateway\Config\Satispay as SatispayConfig;
use Payplug\Payments\Gateway\Config\Scalapay as ScalapayConfig;
use Payplug\Payments\Gateway\Config\Wero as WeroConfig;
use Payplug\Payments\Helper\Data;
use Payplug\Payments\Logger\Logger;

abstract class AbstractPayment extends Action
{
    public const PAYMENT_METHODS_WITH_NO_CANCEL_FAILURE_SUPPORT = [
        MybankConfig::METHOD_CODE,
        WeroConfig::METHOD_CODE,
        ScalapayConfig::METHOD_CODE,
        SatispayConfig::METHOD_CODE,
        ApplePayConfig::METHOD_CODE
    ];

    public const BANK_ACCOUNT_PAYMENT_METHODS = [
        WeroConfig::METHOD_CODE,
        IdealConfig::METHOD_CODE,
        MybankConfig::METHOD_CODE,
        BizumConfig::METHOD_CODE,
        SatispayConfig::METHOD_CODE
    ];

    /**
     * @param Context $context
     * @param Session $checkoutSession
     * @param OrderFactory $salesOrderFactory
     * @param Logger $logger
     * @param Data $payplugHelper
     */
    public function __construct(
        Context $context,
        protected Session $checkoutSession,
        protected OrderFactory $salesOrderFactory,
        protected Logger $logger,
        protected Data $payplugHelper
    ) {
        parent::__construct($context);
    }

    /**
     * Get quote
     *
     * @return CartInterface|Quote
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    protected function getQuote()
    {
        return $this->getCheckout()->getQuote();
    }

    /**
     * Get checkout session namespace
     */
    protected function getCheckout(): Session
    {
        return $this->checkoutSession;
    }

    /**
     * Check if the payment method is supporting cancel return
     *
     * @param string $paymentMethod
     * @return bool
     */
    protected function isMethodSupportingCancelFailureCode(string $paymentMethod): bool
    {
        return !in_array($paymentMethod, self::PAYMENT_METHODS_WITH_NO_CANCEL_FAILURE_SUPPORT);
    }

    /**
     * Get the default message displayed when the transaction is aborted
     *
     * @param string|null $paymentMethod
     * @param bool $isCanceledByCustomer
     * @return Phrase
     */
    protected function getAbortedTransactionMessage(?string $paymentMethod, bool $isCanceledByCustomer = false): Phrase
    {
        $isBankAccountPayment = in_array($paymentMethod, self::BANK_ACCOUNT_PAYMENT_METHODS, true);

        if ($isCanceledByCustomer === true) {
            return $isBankAccountPayment
                ? __('You canceled the transaction and your account has not been debited')
                : __('You canceled the transaction and your card has not been charged');
        }

        return $isBankAccountPayment
            ? __('The transaction was aborted and your account has not been debited')
            : __('The transaction was aborted and your card has not been charged');
    }
}
