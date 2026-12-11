<?php
/**
 * Payplug - https://www.payplug.com/
 * Copyright © Payplug. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace Payplug\Payments\CustomerData;

use Magento\Checkout\Model\Session as CustomerSession;
use Magento\Customer\CustomerData\SectionSourceInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Payplug\Payments\Service\GetCustomerSavedCards;

class Cards implements SectionSourceInterface
{
    /**
     * @param CustomerSession $checkoutSession
     * @param GetCustomerSavedCards $getCustomerSavedCards
     */
    public function __construct(
        private readonly CustomerSession $checkoutSession,
        private readonly GetCustomerSavedCards $getCustomerSavedCards
    ) {
    }

    /**
     * Get cards section data
     *
     * @return array
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function getSectionData(): array
    {
        $quote = $this->checkoutSession->getQuote();
        $customerId = (int) $quote->getCustomer()->getId();

        $cards = $this->getCustomerSavedCards->execute($customerId, (int) $quote->getStoreId());

        if (!empty($cards)) {
            $cards[] = [
                'id' => '',
            ];
        }

        return ['cards' => $cards];
    }
}
