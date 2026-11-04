/* global wp: false */
/* jshint strict: true, undef: true, unused: true, browser: true */
(function () {
	'use strict';
	var tqhSquareNext = 0;

	/**
	 * Mounts provider-owned fields and returns only single-use card tokens.
	 * The server independently checks the quote, account and charged amount.
	 */
	function tqhMountSquare(element, config) {
		var ready;
		var selector;
		var message = wp.i18n.__('Card entry is unavailable. Review the payment configuration and try again.', 'torqueharbor');
		if (!element || element.nodeType !== 1 || !config || !window.Square || !window.isSecureContext) {
			return window.Promise.reject(new Error(message));
		}
		if (element.tqhSquareReady) {
			return element.tqhSquareReady;
		}
		if (!element.id || !/^[A-Za-z][A-Za-z0-9_-]*$/.test(element.id)) {
			tqhSquareNext += 1;
			element.id = 'tqh-square-card-' + tqhSquareNext;
		}
		selector = '#' + element.id;
		ready = window.Promise.resolve().then(function () {
			return window.Square.payments(config.applicationId, config.locationId).card();
		}).then(function (card) {
			return card.attach(selector).then(function () {
				return {
					tokenize: function (billingContact) {
						return card.tokenize({
							amount: config.amount,
							currencyCode: config.currencyCode,
							billingContact: billingContact || {},
							intent: 'CHARGE',
							customerInitiated: true,
							sellerKeyedIn: false
						}).then(function (result) {
							if (result.status !== 'OK' || typeof result.token !== 'string') {
								throw new Error(wp.i18n.__('Card verification was not completed. Review your card details or choose another payment method.', 'torqueharbor'));
							}
							return result.token;
						});
					},
					destroy: function () {
						delete element.tqhSquareReady;
						return card.destroy();
					}
				};
			});
		}).catch(function (error) {
			delete element.tqhSquareReady;
			throw error;
		});
		element.tqhSquareReady = ready;
		return ready;
	}

	window.tqhPaymentsSquare = {mount: tqhMountSquare};
}());
