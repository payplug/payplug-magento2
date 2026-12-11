/**
 * Payplug - https://www.payplug.com/
 * Copyright © Payplug. All rights reserved.
 * See LICENSE for license details.
 */

define([
    'jquery',
    'ko',
    'Magento_Checkout/js/model/totals',
    'Payplug_Payments/js/view/payment/method-renderer/ppro-payment-renderer'
], function ($, ko, cartTotals, Component) {
    'use strict';

    return Component.extend({
        defaults: {
            widgetTemplate: 'Payplug_Payments/payment/scalapay-widget'
        },

        /**
         * Init component
         *
         * @return {Object}
         */
        initialize: function () {
            this._super();

            this.widgetAttributes = ko.pureComputed(this.getWidgetAttributes, this);

            return this;
        },

        /**
         * Get the configuration of Scalapay payment method from the global checkout config.
         *
         * @return {Object}
         */
        getConfiguration: function () {
            return window.checkoutConfig.payment.payplug_payments_scalapay;
        },

        /**
         * Get the Scalapay widget attributes, with the grand total used when the amount selector matches no element
         *
         * @return {Object|null}
         */
        getWidgetAttributes: function () {
            var attributes = (this.getConfiguration() || {}).widget,
                grandTotal,
                amount;

            if (!attributes) {
                return null;
            }

            grandTotal = cartTotals.getSegment('grand_total');
            amount = grandTotal ? parseFloat(grandTotal.value) : NaN;

            if (isNaN(amount) || amount <= 0) {
                return attributes;
            }

            return $.extend({}, attributes, {
                amount: amount.toFixed(2).replace('.', attributes['amount-separator'] || '.')
            });
        }
    });
});
