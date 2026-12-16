<?php
/**
 * Payplug - https://www.payplug.com/
 * Copyright © Payplug. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace Payplug\Payments\Helper\Transaction;

use Exception;
use Laminas\Uri\Http as UriHelper;
use Magento\Framework\App\Helper\AbstractHelper;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\Payment\Gateway\Data\AddressAdapterInterface;
use Magento\Payment\Gateway\Data\OrderAdapterInterface;
use Magento\Payment\Model\InfoInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\Address;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store as StoreModel;
use Payplug\Payments\Helper\Config;
use Payplug\Payments\Helper\Country;
use Payplug\Payments\Helper\Phone;
use Payplug\Payments\Logger\Logger;
use Payplug\Payments\Service\GetCartContextForTransaction;
use Payplug\Payments\Service\GetMaskedQuoteId;
use Payplug\Payments\Service\PlaceOrderExtraParamsRegistry;

abstract class AbstractBuilder extends AbstractHelper
{
    protected const NEED_PHONE_NUMBER_REGION_CHECK = false;
    protected const IS_MOBILE_PHONE_NUMBER_REQUIRED = false;
    protected const MOBILE_PHONE_NUMBER_WHITELIST = [];
    private const RETURN_URL_SCOPE_FIELD = 'return_url_scope';
    private const RETURN_URL_SCOPE_GLOBAL_VALUE = 'global_store';

    /**
     * @param Context $context
     * @param Config $payplugConfig
     * @param Country $countryHelper
     * @param Phone $phoneHelper
     * @param Logger $logger
     * @param FormKey $formKey
     * @param UriHelper $uriHelper
     * @param PlaceOrderExtraParamsRegistry $placeOrderExtraParamsRegistry
     * @param GetCartContextForTransaction $getCartContextForTransaction
     * @param GetMaskedQuoteId $getMaskedQuoteId
     */
    public function __construct(
        Context $context,
        protected Config $payplugConfig,
        protected Country $countryHelper,
        protected Phone $phoneHelper,
        protected Logger $logger,
        protected FormKey $formKey,
        protected UriHelper $uriHelper,
        protected readonly PlaceOrderExtraParamsRegistry $placeOrderExtraParamsRegistry,
        protected readonly GetCartContextForTransaction $getCartContextForTransaction,
        protected readonly GetMaskedQuoteId $getMaskedQuoteId
    ) {
        parent::__construct($context);
    }

    /**
     * Build PayPlug payment transaction
     *
     * @param OrderInterface|OrderAdapterInterface $order
     * @param InfoInterface $payment
     * @param CartInterface|Quote $quote
     *
     * @return array
     */
    public function buildTransaction($order, InfoInterface $payment, $quote): array
    {
        $transaction = array_merge(
            $this->buildAmountData($order),
            $this->buildCustomerData($order, $payment, $quote),
            $this->buildOrderData($order, $quote),
            $this->buildPaymentData($order, $payment, $quote)
        );

        $this->logger->info('New transaction', [
            'details' => $this->getAnonymizedTransactionDetails($order, $transaction),
        ]);

        return $transaction;
    }

    /**
     * Build amount data
     *
     * @param OrderInterface|OrderAdapterInterface $order
     *
     * @return int[]
     */
    public function buildAmountData($order): array
    {
        $unroundedAmount = $order?->getGrandTotalAmount() ?? $order?->getBaseGrandTotal() ?? 0;

        $paymentTab = [
            'amount' => (int) round($unroundedAmount * 100),
        ];

        return $paymentTab;
    }

    /**
     * Build customer data
     *
     * @param OrderInterface|OrderAdapterInterface $order
     * @param InfoInterface $payment
     * @param CartInterface|Quote $quote
     *
     * @return array
     */
    public function buildCustomerData($order, InfoInterface $payment, $quote): array
    {
        $language = $this->payplugConfig->getConfigValue(
            'code',
            ScopeInterface::SCOPE_STORE,
            (int)$order->getStoreId(),
            'general/locale/'
        );
        $language = substr($language, 0, 2);

        $allowedCountries = $this->countryHelper->getAllowedCountries();
        $defaultCountry = $payment->getMethodInstance()->getConfigData('default_country', $order->getStoreId());
        if (empty($defaultCountry)) {
            $defaultCountry = 'FR';
        }

        $email = $order->getBillingAddress()->getEmail();

        $billingData = $this->buildAddressData(
            $order->getBillingAddress(),
            $language,
            $allowedCountries,
            $defaultCountry
        );
        $billingData['email'] = $email;
        $shippingData = $billingData;
        $deliveryType = 'OTHER';
        if ($order->getShippingAddress() !== null) {
            $deliveryType = 'NEW';
            $shippingCustomerAddressId = $quote->getShippingAddress()->getCustomerAddressId();
            if (!empty($shippingCustomerAddressId)) {
                if ($shippingCustomerAddressId == $quote->getBillingAddress()->getCustomerAddressId()) {
                    $deliveryType = 'BILLING';
                }
            } elseif ($quote->getShippingAddress()->getSameAsBilling()) {
                $deliveryType = 'BILLING';
            }
            $shippingData = $this->buildAddressData(
                $order->getShippingAddress(),
                $language,
                $allowedCountries,
                $defaultCountry
            );
            $shippingData['email'] = $email;
        }
        $shippingData['delivery_type'] = $deliveryType;

        return [
            'billing' => $billingData,
            'shipping' => $shippingData,
        ];
    }

    /**
     * Build customer address data
     *
     * @param object $address
     * @param string $language
     * @param array $allowedCountries
     * @param string $defaultCountry
     * @return array
     * @throws LocalizedException
     */
    private function buildAddressData(
        object $address,
        string $language,
        array $allowedCountries,
        string $defaultCountry
    ): array {
        $street1 = null;
        $street2 = null;
        if ($address instanceof AddressAdapterInterface) {
            $street1 = $address->getStreetLine1();
            $street2 = $address->getStreetLine2() ?: null;
        } elseif ($address instanceof Address) {
            $street1 = $address->getStreetLine(1);
            $street2 = $address->getStreetLine(2) ?: null;
        } else {
            $this->logger->error('Unhandled address type when building payplug transaction', [
                'class' => get_class($address),
            ]);
        }

        $country = $address->getCountryId();
        if (!in_array($country, $allowedCountries)) {
            $country = $defaultCountry;
        }

        $needPhoneNumberRegionCheck = $this->isPhoneNumberRegionCheckRequired();
        $phoneResult = $this->phoneHelper->getPhoneInfo(
            $address->getTelephone(),
            $address->getCountryId(),
            $needPhoneNumberRegionCheck
        );

        if ($phoneResult === null && $needPhoneNumberRegionCheck === true) {
            $message = __('For this payment method, please choose a valid phone number for your country');
            throw new LocalizedException($message);
        }

        $mobile = null;
        $landline = null;

        if (is_array($phoneResult)) {
            if ($phoneResult['landline']) {
                $landline = $phoneResult['phone'];
            }
            if ($phoneResult['mobile'] || $this->isMobilePhoneNumberWhiteListed($phoneResult['phone'])) {
                $mobile = $phoneResult['phone'];
            }
        }

        if ($mobile === null && $this->isMobilePhoneNumberRequired() === true) {
            $message = __('For this payment method, please provide a mobile phone number');
            throw new LocalizedException($message);
        }

        $prefix = strtolower($address->getPrefix() ?? '');
        $allowedPrefixes = ['mr', 'mrs', 'miss'];
        if (!in_array($prefix, $allowedPrefixes)) {
            $prefix = null;
        }

        return [
            'title' => $prefix,
            'first_name' => $address->getFirstname(),
            'last_name' => $address->getLastname(),
            'mobile_phone_number' => $mobile,
            'landline_phone_number' => $landline,
            'address1' => $street1,
            'address2' => $street2,
            'postcode' => $address->getPostcode(),
            'city' => $address->getCity(),
            'state' => $address->getRegionCode() ?: null,
            'country' => $country,
            'language' => $language,
        ];
    }

    /**
     * Build order data
     *
     * @param OrderInterface|OrderAdapterInterface $order
     * @param CartInterface|Quote $quote
     *
     * @return array
     */
    public function buildOrderData($order, $quote): array
    {
        $currency = $order->getCurrencyCode();
        $quoteId = $quote->getId();

        if ($currency === null) {
            $currency = 'EUR';
        }

        $metadata = [
            'ID Quote' => $quoteId,
            'Order' => $order->getOrderIncrementId() ?? $quote->getReservedOrderId(),
            'Website' => $this->_urlBuilder->getUrl('', ['_nosid' => true]),
        ];

        $paymentTab = [
            'currency' => $currency,
            'metadata' => $metadata,
            'store_id' => $order->getStoreId(),
        ];

        return $paymentTab;
    }

    /**
     * Build payment data
     *
     * @param OrderInterface|OrderAdapterInterface $order
     * @param InfoInterface $payment
     * @param CartInterface $quote
     *
     * @return array
     * @throws Exception
     */
    public function buildPaymentData($order, InfoInterface $payment, CartInterface $quote): array
    {
        $maskedQuoteId = $this->getMaskedQuoteId($quote);
        $storeId = (int) $order->getStoreId();

        return [
            'force_3ds' => false,
            'notification_url' => $this->getNotificationUrl($storeId),
            'hosted_payment' => [
                'return_url' => $this->getReturnUrl($storeId, $maskedQuoteId),
                'cancel_url' => $this->getCancelUrl($storeId, $maskedQuoteId, true)
            ]
        ];
    }

    /**
     * Get notification url
     *
     * @param int $storeId
     * @return string
     */
    private function getNotificationUrl(int $storeId): string
    {
        $isSandbox = $this->payplugConfig->getIsSandbox($storeId);
        $scopeIdForUrlBuilder = $this->getUrlBuilderScopeId($storeId);
        $typeForUrlBuilder = $this->getUrlBuilderType($storeId);

        return $this->_urlBuilder->getUrl('payplug_payments/payment/ipn', [
            '_scope' => $scopeIdForUrlBuilder,
            '_type' => $typeForUrlBuilder,
            'ipn_store_id' => $storeId,
            'ipn_sandbox'  => (int) $isSandbox,
            '_nosid' => true,
        ]);
    }

    /**
     * Get return url
     *
     * @param int $storeId
     * @param string $maskedQuoteId
     * @return string
     * @throws LocalizedException
     */
    protected function getReturnUrl(int $storeId, string $maskedQuoteId): string
    {
        $scopeIdForUrlBuilder = $this->getUrlBuilderScopeId($storeId);
        $typeForUrlBuilder = $this->getUrlBuilderType($storeId);

        return $this->_urlBuilder->getUrl('payplug_payments/payment/paymentReturn', [
            '_scope' => $scopeIdForUrlBuilder,
            '_type' => $typeForUrlBuilder,
            '_secure'  => true,
            'masked_quote_id' => $maskedQuoteId,
            '_nosid' => true,
            'form_key' => $this->formKey->getFormKey() ?: '',
            'afterSuccessUrl' => $this->placeOrderExtraParamsRegistry->getEncodedCustomAfterSuccessUrl(),
            'afterFailureUrl' => $this->placeOrderExtraParamsRegistry->getEncodedCustomAfterFailureUrl(),
        ]);
    }

    /**
     * Get cancel url
     *
     * @param int $storeId
     * @param string $maskedQuoteId
     * @param bool $isCanceledByCustomer
     * @return string
     * @throws LocalizedException
     */
    protected function getCancelUrl(int $storeId, string $maskedQuoteId, bool $isCanceledByCustomer = false): string
    {
        $scopeIdForUrlBuilder = $this->getUrlBuilderScopeId($storeId);
        $typeForUrlBuilder = $this->getUrlBuilderType($storeId);

        return $this->_urlBuilder->getUrl('payplug_payments/payment/cancel', [
            '_scope' => $scopeIdForUrlBuilder,
            '_type' => $typeForUrlBuilder,
            '_secure'  => true,
            'masked_quote_id' => $maskedQuoteId,
            '_nosid' => true,
            'form_key' => $this->formKey->getFormKey() ?: '',
            'afterCancelUrl' => $this->placeOrderExtraParamsRegistry->getEncodedCustomAfterCancelUrl(),
            'is_canceled_by_customer' => $isCanceledByCustomer,
        ]);
    }

    /**
     * Get anonymized transaction details
     *
     * @param OrderAdapterInterface $order
     * @param array $transaction
     * @return array
     */
    protected function getAnonymizedTransactionDetails(OrderAdapterInterface $order, array $transaction): array
    {
        $maskedEmail = '***@***.***';

        [$local, $domain] = explode('@', $order->getBillingAddress()->getEmail() ?? '', 2);

        if (!empty($local) & !empty($domain) && str_contains($domain, '.')) {
            $tld = substr(strrchr($domain, '.'), 1);
            $maskedEmail = substr($local, 0, 1) . '***@' . explode('.', $domain)[0][0] . '***.' . $tld;
        }

        $transaction['email'] = $maskedEmail;

        if (!empty($transaction['params'])) {
            $transaction['params'] = array_filter(
                $transaction['params'],
                function ($key) {
                    return str_starts_with($key, 'CLIENT') === false
                        && str_starts_with($key, 'BILLING') === false
                        && $key !== 'MOBILEPHONE';
                },
                ARRAY_FILTER_USE_KEY
            );

            $hfToken = (string) ($transaction['params']['HFTOKEN'] ?? '');

            if ($hfToken !== '') {
                $transaction['params']['HFTOKEN'] = $this->maskToken($hfToken);
            }

            $hfAlias = (string) ($transaction['params']['ALIAS'] ?? '');

            if ($hfAlias !== '') {
                $transaction['params']['ALIAS'] = $this->maskToken($hfAlias);
            }
        }

        return array_diff_key($transaction, array_flip(['billing', 'shipping']));
    }

    /**
     * Mask hosted field token
     *
     * @param string $token
     * @return string
     */
    private function maskToken(string $token): string
    {
        $tokenLength = strlen($token);
        $visibleCharLength = 4;
        $maskChar = '*';

        if ($tokenLength <= $visibleCharLength * 2) {
            return str_repeat($maskChar, $tokenLength);
        }

        $start = substr($token, 0, $visibleCharLength);
        $end = substr($token, - $visibleCharLength);
        $masked = str_repeat($maskChar, $tokenLength - ($visibleCharLength * 2));

        return $start . $masked . $end;
    }

    /**
     * Get scope id for url builder
     *
     * @param int $storeId
     * @return int
     */
    private function getUrlBuilderScopeId(int $storeId): int
    {
        return $this->isReturnUrlGobalScope($storeId) ? StoreModel::DEFAULT_STORE_ID : $storeId;
    }

    /**
     * Get type for url builder
     *
     * @param int $storeId
     * @return string|null
     */
    private function getUrlBuilderType(int $storeId): ?string
    {
        return $this->isReturnUrlGobalScope($storeId) ? UrlInterface::URL_TYPE_WEB : null;
    }

    /**
     * Check if the return url scope is global
     *
     * @param int $storeId
     * @return bool
     */
    private function isReturnUrlGobalScope(int $storeId): bool
    {
        $returnUrlScope = $this->payplugConfig->getConfigValue(
            self::RETURN_URL_SCOPE_FIELD,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $returnUrlScope === self::RETURN_URL_SCOPE_GLOBAL_VALUE;
    }

    /**
     * Need phone number region check
     *
     * @return bool
     */
    private function isPhoneNumberRegionCheckRequired(): bool
    {
        return static::NEED_PHONE_NUMBER_REGION_CHECK;
    }

    /**
     * Need mobile phone number
     *
     * @return bool
     */
    private function isMobilePhoneNumberRequired(): bool
    {
        return static::IS_MOBILE_PHONE_NUMBER_REQUIRED;
    }

    /**
     * Is mobile phone number white listed
     *
     * @param string $phoneNumber
     * @return bool
     */
    public function isMobilePhoneNumberWhiteListed(string $phoneNumber): bool
    {
        return in_array($phoneNumber, static::MOBILE_PHONE_NUMBER_WHITELIST);
    }

    /**
     * Get masked quote id
     *
     * @param CartInterface $quote
     * @return string
     * @throws Exception
     */
    protected function getMaskedQuoteId(CartInterface $quote): string
    {
        $quoteId = $quote->getId();

        if ($quoteId) {
            $maskedQuoteId = $this->getMaskedQuoteId->execute((int) $quoteId);
        } else {
            $maskedQuoteId = $this->placeOrderExtraParamsRegistry->getMaskedQuoteId();
        }

        if ($maskedQuoteId === null) {
            return '';
        }

        return $maskedQuoteId;
    }
}
