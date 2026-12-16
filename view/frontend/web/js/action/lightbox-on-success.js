/**
 * Payplug - https://www.payplug.com/
 * Copyright © Payplug. All rights reserved.
 * See LICENSE for license details.
 */

define(
    [
        'mage/url',
        'jquery',
        'payplugIntegrated'
    ],
    function (url, jQuery, payplug) {
        'use strict';

        return {
            redirectUrl: window.PAYPLUG_ROUTES.paymentStandard,
            cancelUrl: window.PAYPLUG_ROUTES.paymentCancel,
            returnUrl: window.PAYPLUG_ROUTES.paymentReturn,

            initialize: function(context) {
                var closeIframe = payplug.Form._closeIframe;
                payplug.Form._closeIframe = function(callback) {
                    closeIframe.apply(this, callback);
                    if (typeof window.redirection_url !== 'undefined' && window.redirection_url) {
                        // Payment is completed and redirection is handled by PayPlug form.js
                        return;
                    }
                    context.cancelPayplugPayment(true);
                };
            },
            /**
             * Provide redirect to page
             */
            execute: function (isOneClick = false) {
                this.initialize(this);
                let _this = this;

                jQuery.ajax({
                    url: url.build(this.redirectUrl) + '?should_redirect=0',
                    type: "GET",
                    dataType: 'json',
                    success: function(response) {
                        if (response.error === true) {
                            alert(response.message);
                            window.location.replace(response.url);
                        } else {
                            if (typeof response.is_paid !== 'undefined' && response.is_paid === true) {
                                window.location.replace(url.build(_this.returnUrl));
                            } else {
                                if (typeof response.url !== 'undefined' && response.url !== false) {
                                    payplug.Form.showPayment(response.url, isOneClick);
                                } else {
                                    _this.cancelPayplugPayment();
                                }
                            }
                        }
                    }
                });
            },
            cancelPayplugPayment: function(isCanceledByCustomer = false) {
                let cancelUrl = url.build(this.cancelUrl) + '?form_key=' + jQuery.cookie('form_key');

                if (isCanceledByCustomer === true) {
                    cancelUrl += '&is_canceled_by_customer=1';
                }

                window.location.replace(cancelUrl);
            }
        };
    }
);
