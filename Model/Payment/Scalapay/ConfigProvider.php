<?php
/**
 * Payplug - https://www.payplug.com/
 * Copyright © Payplug. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace Payplug\Payments\Model\Payment\Scalapay;

use Throwable;
use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Asset\Repository;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Payment\Model\MethodInterface;
use Payplug\Payments\Gateway\Config\Scalapay;
use Payplug\Payments\Helper\Scalapay as ScalapayHelper;
use Payplug\Payments\Logger\Logger as PayplugLogger;
use Payplug\Payments\Model\Payment\PayplugConfigProvider;

class ConfigProvider extends PayplugConfigProvider implements ConfigProviderInterface
{
    /**
     * @var string
     */
    private string $methodCode = Scalapay::METHOD_CODE;

    /**
     * @var MethodInterface
     */
    private MethodInterface $method;

    /**
     * @param Repository $assetRepo
     * @param RequestInterface $request
     * @param PaymentHelper $paymentHelper
     * @param ScalapayHelper $scalapayHelper
     * @param PayplugLogger $payplugLogger
     * @throws LocalizedException
     */
    public function __construct(
        Repository $assetRepo,
        RequestInterface $request,
        PaymentHelper $paymentHelper,
        private readonly ScalapayHelper $scalapayHelper,
        private readonly PayplugLogger $payplugLogger
    ) {
        parent::__construct($assetRepo, $request);
        $this->method = $paymentHelper->getMethodInstance($this->methodCode);
    }

    /**
     * Get Standard payment config
     *
     * @return array
     */
    public function getConfig(): array
    {
        return $this->method->isAvailable() ? [
            'payment' => [
                $this->methodCode => [
                    'logo' => $this->getViewFileUrl('Payplug_Payments::images/logos/scalapay.svg'),
                    'widget' => $this->getWidgetAttributes(),
                ],
            ],
        ] : [];
    }

    /**
     * Get the Scalapay widget attributes of the checkout, null when the widget cannot be displayed
     *
     * @return array|null
     */
    private function getWidgetAttributes(): ?array
    {
        try {
            return $this->scalapayHelper->getWidgetAttributes(ScalapayHelper::PAGE_CHECKOUT) ?: null;
        } catch (Throwable $e) {
            $this->payplugLogger->error('Could not build Scalapay widget attributes', ['exception' => $e]);

            return null;
        }
    }
}
