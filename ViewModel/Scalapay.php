<?php
/**
 * Payplug - https://www.payplug.com/
 * Copyright © Payplug. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace Payplug\Payments\ViewModel;

use Throwable;
use Magento\Catalog\Pricing\Price\FinalPrice;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Pricing\SaleableInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Payplug\Payments\Helper\Scalapay as ScalapayHelper;
use Payplug\Payments\Logger\Logger as PayplugLogger;

class Scalapay implements ArgumentInterface
{
    /**
     * @param ScalapayHelper $scalapayHelper
     * @param CheckoutSession $checkoutSession
     * @param PayplugLogger $payplugLogger
     */
    public function __construct(
        private readonly ScalapayHelper $scalapayHelper,
        private readonly CheckoutSession $checkoutSession,
        private readonly PayplugLogger $payplugLogger
    ) {
    }

    /**
     * Can the Scalapay widget be displayed on a page (product, cart or checkout)
     *
     * @param string $page
     * @return bool
     */
    public function canDisplay(string $page): bool
    {
        try {
            return $this->scalapayHelper->canDisplay($page);
        } catch (Throwable $e) {
            $this->payplugLogger->error('Could not determine Scalapay widget availability', ['exception' => $e]);

            return false;
        }
    }

    /**
     * Get the Scalapay widget attributes for a page, empty when the widget cannot be displayed
     *
     * @param string $page
     * @param float|null $amount
     * @return array
     */
    public function getWidgetAttributes(string $page, ?float $amount = null): array
    {
        try {
            return $this->scalapayHelper->getWidgetAttributes($page, $amount);
        } catch (Throwable $e) {
            $this->payplugLogger->error('Could not build Scalapay widget attributes', ['exception' => $e]);

            return [];
        }
    }

    /**
     * Get the Scalapay widget script url
     *
     * @return string
     */
    public function getScriptUrl(): string
    {
        return $this->scalapayHelper->getScriptUrl();
    }

    /**
     * Get the product final price displayed to the customer
     *
     * @param SaleableInterface $product
     * @return float|null
     */
    public function getProductAmount(SaleableInterface $product): ?float
    {
        try {
            return (float) $product->getPriceInfo()->getPrice(FinalPrice::PRICE_CODE)->getAmount()->getValue();
        } catch (Throwable $e) {
            $this->payplugLogger->error('Could not retrieve product amount for Scalapay widget', ['exception' => $e]);

            return null;
        }
    }

    /**
     * Get current cart grand total
     *
     * @return float|null
     */
    public function getCartAmount(): ?float
    {
        try {
            return (float) $this->checkoutSession->getQuote()->getGrandTotal();
        } catch (Throwable $e) {
            $this->payplugLogger->error('Could not retrieve cart amount for Scalapay widget', ['exception' => $e]);

            return null;
        }
    }
}
