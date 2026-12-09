<?php
/**
 * Payplug - https://www.payplug.com/
 * Copyright © Payplug. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace Payplug\Payments\Helper;

use Locale;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Locale\FormatInterface;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Payplug\Payments\Gateway\Config\Scalapay as ScalapayConfig;
use Payplug\Payments\Model\Payment\AmountBounds;
use Payplug\Payments\Service\SynchronizeAccountData;

class Scalapay
{
    public const PAGE_PRODUCT = 'product';
    public const PAGE_CART = 'cart';
    public const PAGE_CHECKOUT = 'checkout';

    private const WIDGET_SCRIPT_URL = 'https://cdn.scalapay.com/widget/v5/js/scalapay-widget.js';

    private const ENVIRONMENT_INTEGRATION = 'integration';
    private const ENVIRONMENT_PRODUCTION = 'production';

    private const PAGES = [
        self::PAGE_PRODUCT,
        self::PAGE_CART,
        self::PAGE_CHECKOUT,
    ];

    private const WIDGET_LOCALES = ['en', 'it', 'fr', 'es', 'de', 'pt'];
    private const DEFAULT_WIDGET_LOCALE = 'en';
    private const AMOUNT_SEPARATORS = [',', '.'];

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     * @param Config $payplugConfig
     * @param AmountBounds $amountBounds
     * @param ResolverInterface $localeResolver
     * @param FormatInterface $localeFormat
     * @param Json $json
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly Config $payplugConfig,
        private readonly AmountBounds $amountBounds,
        private readonly ResolverInterface $localeResolver,
        private readonly FormatInterface $localeFormat,
        private readonly Json $json
    ) {
    }

    /**
     * Can the Scalapay widget be displayed on a page (product, cart or checkout) of the current store
     *
     * @param string $page
     * @return bool
     * @throws NoSuchEntityException
     */
    public function canDisplay(string $page): bool
    {
        if (!in_array($page, self::PAGES, true)) {
            return false;
        }

        $storeId = $this->getStoreId();

        return $this->isSetFlag('payment/' . ScalapayConfig::METHOD_CODE . '/active', $storeId)
            && $this->isSetFlag(Config::CONFIG_PATH . 'can_use_scalapay', $storeId)
            && $this->isSetFlag($this->getWidgetConfigPath($page, 'enabled'), $storeId)
            && $this->getMerchantToken() !== ''
            && $this->getAmountSelector($page) !== ''
            && $this->getBounds() !== null;
    }

    /**
     * Get the Scalapay widget attributes for a page (product, cart or checkout), empty when it cannot be displayed
     *
     * @param string $page
     * @param float|null $amount Amount used by the widget when the amount selector matches no element
     * @return array
     * @throws NoSuchEntityException
     */
    public function getWidgetAttributes(string $page, ?float $amount = null): array
    {
        if (!$this->canDisplay($page)) {
            return [];
        }

        $bounds = $this->getBounds();
        $amountSeparator = $this->getAmountSeparator();
        $attributes = [
            'merchant-token' => $this->getMerchantToken(),
            'type' => $page,
            'amount-selectors' => $this->json->serialize([$this->getAmountSelector($page)]),
            'amount-separator' => $amountSeparator,
            'locale' => $this->getLocale(),
            'min-amount' => $this->formatAmount($bounds[AmountBounds::MIN] / 100, $amountSeparator),
            'max-amount' => $this->formatAmount($bounds[AmountBounds::MAX] / 100, $amountSeparator),
            'environment' => $this->getEnvironment(),
        ];

        if ($amount !== null && $amount > 0) {
            $attributes['amount'] = $this->formatAmount($amount, $amountSeparator);
        }

        return $attributes;
    }

    /**
     * Get the Scalapay widget script url
     *
     * @return string
     */
    public function getScriptUrl(): string
    {
        return self::WIDGET_SCRIPT_URL;
    }

    /**
     * Get the Scalapay widget environment according to the Payplug environment mode
     *
     * @return string
     * @throws NoSuchEntityException
     */
    private function getEnvironment(): string
    {
        return $this->payplugConfig->getIsSandbox($this->getStoreId())
            ? self::ENVIRONMENT_INTEGRATION
            : self::ENVIRONMENT_PRODUCTION;
    }

    /**
     * Get the Scalapay merchant token provided by the Payplug account
     *
     * @return string
     * @throws NoSuchEntityException
     */
    private function getMerchantToken(): string
    {
        return (string) $this->payplugConfig->getConfigValue(
            SynchronizeAccountData::SCALAPAY_MERCHANT_TOKEN_FIELD,
            ScopeInterface::SCOPE_STORE,
            $this->getStoreId()
        );
    }

    /**
     * Get the CSS selector of the element displaying the amount on a page
     *
     * @param string $page
     * @return string
     * @throws NoSuchEntityException
     */
    private function getAmountSelector(string $page): string
    {
        return trim((string) $this->scopeConfig->getValue(
            $this->getWidgetConfigPath($page, 'amount_selector'),
            ScopeInterface::SCOPE_STORE,
            $this->getStoreId()
        ));
    }

    /**
     * Get the Scalapay order total limits in cents of the current currency
     *
     * @return array|null Null when Payplug provides no limits or no amount fits both limits
     * @throws NoSuchEntityException
     */
    private function getBounds(): ?array
    {
        $store = $this->storeManager->getStore();

        return $this->amountBounds->getEffectiveBounds(
            ScalapayConfig::METHOD_CODE,
            (string) $store->getCurrentCurrencyCode(),
            ScopeInterface::SCOPE_STORE,
            (int) $store->getId()
        );
    }

    /**
     * Get the decimal separator of prices in the current locale and currency
     *
     * @return string
     */
    private function getAmountSeparator(): string
    {
        $separator = (string) ($this->localeFormat->getPriceFormat()['decimalSymbol'] ?? '');

        return in_array($separator, self::AMOUNT_SEPARATORS, true) ? $separator : self::AMOUNT_SEPARATORS[0];
    }

    /**
     * Get the widget locale from the store language, English when Scalapay does not support it
     *
     * @return string
     */
    private function getLocale(): string
    {
        $language = (string) Locale::getPrimaryLanguage($this->localeResolver->getLocale());

        return in_array($language, self::WIDGET_LOCALES, true) ? $language : self::DEFAULT_WIDGET_LOCALE;
    }

    /**
     * Format an amount for the widget attributes
     *
     * @param float $amount
     * @param string $decimalSeparator
     * @return string
     */
    private function formatAmount(float $amount, string $decimalSeparator): string
    {
        return number_format($amount, 2, $decimalSeparator, '');
    }

    /**
     * Get the configuration path of a widget field (enabled, amount_selector) for a page
     *
     * @param string $page
     * @param string $field
     * @return string
     */
    private function getWidgetConfigPath(string $page, string $field): string
    {
        return 'payment/' . ScalapayConfig::METHOD_CODE . '/widget_' . $page . '_' . $field;
    }

    /**
     * Is a configuration flag set in a store
     *
     * @param string $path
     * @param int $storeId
     * @return bool
     */
    private function isSetFlag(string $path, int $storeId): bool
    {
        return $this->scopeConfig->isSetFlag($path, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Get current store id
     *
     * @return int
     * @throws NoSuchEntityException
     */
    private function getStoreId(): int
    {
        return (int) $this->storeManager->getStore()->getId();
    }
}
