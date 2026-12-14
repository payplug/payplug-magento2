<?php
/**
 * Payplug - https://www.payplug.com/
 * Copyright © Payplug. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace Payplug\Payments\Service;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Payplug\Payments\Api\Data\PaymentTokenInterface;
use Payplug\Payments\Helper\Card;
use Payplug\Payments\Helper\Config as PayplugConfig;
use Throwable;

class GetCustomerSavedCards
{
    /**
     * @param PayplugConfig $payplugConfig
     * @param Card $cardHelper
     * @param GetHostedFieldsSavedCards $getHostedFieldsSavedCards
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly PayplugConfig $payplugConfig,
        private readonly Card $cardHelper,
        private readonly GetHostedFieldsSavedCards $getHostedFieldsSavedCards,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Get customer saved cards, normalized as ['id', 'brand', 'last4', 'exp_date']
     *
     * @param int $customerId
     * @param int $storeId
     * @return array
     * @throws NoSuchEntityException
     */
    public function execute(int $customerId, int $storeId): array
    {
        $websiteId = (int) $this->storeManager->getStore($storeId)->getWebsiteId();

        if ($this->payplugConfig->isHostedFieldsActive($websiteId) === true) {
            return $this->getHostedFieldsSavedCards($customerId, $storeId);
        }

        return $this->getPayplugRetailSavedCards($customerId);
    }

    /**
     * Get Payplug Retail saved cards
     *
     * @param int $customerId
     * @return array
     */
    private function getPayplugRetailSavedCards(int $customerId): array
    {
        $customerCards = $this->cardHelper->getCardsByCustomer($customerId);

        $cards = [];

        foreach ($customerCards as $card) {
            $cards[] = [
                'id' => $card->getCustomerCardId(),
                'brand' => $card->getBrand(),
                'last4' => $card->getLastFour(),
                'exp_date' => $this->cardHelper->getFormattedExpDate($card->getExpDate()),
            ];
        }

        return $cards;
    }

    /**
     * Get Hosted Fields saved cards
     *
     * @param int $customerId
     * @param int $storeId
     * @return array
     */
    private function getHostedFieldsSavedCards(int $customerId, int $storeId): array
    {
        try {
            $customerCards = $this->getHostedFieldsSavedCards->execute($customerId, $storeId);
        } catch (Throwable) {
            return [];
        }

        $cards = [];

        foreach ($customerCards as $customerCard) {
            $token = $customerCard[GetHostedFieldsSavedCards::TOKEN_OBJECT_KEY];
            $tokenDetails = $customerCard[GetHostedFieldsSavedCards::TOKEN_DETAILS_KEY];

            $brand = $tokenDetails[PaymentTokenInterface::DETAIL_BRAND] ?? null;
            $last4 = $tokenDetails[PaymentTokenInterface::MASKED_CC] ?? null;
            $expDate = $tokenDetails[PaymentTokenInterface::EXP_DATE] ?? null;

            if (empty($brand) || empty($last4) || empty($expDate)) {
                continue;
            }

            $cards[] = [
                'id' => $token->getPublicHash(),
                'brand' => $brand,
                'last4' => $last4,
                'exp_date' => $expDate,
            ];
        }

        return $cards;
    }
}
