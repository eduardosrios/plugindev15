/**
 * Native TorqueHarbor editor rendering bridge.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

/* global jQuery: false, WeakSet: false */
(function ($) {
	'use strict';
	var seen = new WeakSet();
	function announce(root) {
		if ( ! seen.has( root )) {
			seen.add( root );
			document.dispatchEvent( new CustomEvent( 'tqh:embed-rendered', { detail: { root: root } } ) );
		}
	}
	function scan(root) {
		if ( ! root || root.nodeType !== 1) {
			return;
		}
		if (root.matches( '.tqh-native-embed' )) {
			announce( root );
		}
		Array.prototype.forEach.call( root.querySelectorAll( '.tqh-native-embed' ), announce );
	}
	function start() {
		scan( document.documentElement );
		new MutationObserver(
			function (records) {
				records.forEach(
					function (record) {
						Array.prototype.forEach.call( record.addedNodes, scan );
					}
				);
			}
		).observe( document.documentElement, { childList: true, subtree: true } );
	}
	if (document.readyState === 'loading') {
		document.addEventListener( 'DOMContentLoaded', start, { once: true } );
	} else {
		start();
	}
	$( window ).on(
		'elementor/frontend/init.tqhEmbeds',
		function () {
			['booking', 'catalog', 'portal'].forEach(
				function (view) {
					window.elementorFrontend.hooks.addAction(
						'frontend/element_ready/tqh_' + view + '.default',
						function (scope) {
							scan( scope[0] );
						}
					);
				}
			);
		}
	);
}(jQuery));
