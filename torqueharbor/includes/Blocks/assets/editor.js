/**
 * Native TorqueHarbor editor rendering bridge.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

/* global wp: false, tqhEmbedEditor: false */
(function () {
	'use strict';
	var el        = wp.element.createElement;
	var fields    = tqhEmbedEditor.fields;
	var translate = wp.i18n.__;
	function Preview(props) {
		var state      = wp.element.useState( { html: '', busy: true, error: '' } );
		var current    = state[0];
		var setCurrent = state[1];
		var root       = wp.element.useRef( null );
		var encoded    = JSON.stringify( props.attributes );
		wp.element.useEffect(
			function () {
				var live = true;
				var key  = 'block:' + Date.now() + ':' + Math.random().toString( 36 ).slice( 2 );
				setCurrent( { html: '', busy: true, error: '' } );
				var timer = window.setTimeout(
					function () {
						wp.apiFetch( { path: '/torqueharbor/v1/embed-preview', method: 'POST', data: { attributes: props.attributes, request_key: key } } ).then(
							function (reply) {
								if (live && reply.request_key === key && typeof reply.html === 'string') {
									setCurrent( { html: reply.html, busy: false, error: '' } );
								} else if (live) {
									setCurrent( { html: '', busy: false, error: translate( 'The preview could not be loaded.', 'torqueharbor' ) } );
								}
							}
						).catch(
							function () {
								if (live) {
									setCurrent( { html: '', busy: false, error: translate( 'The preview could not be loaded. Review the settings and try again.', 'torqueharbor' ) } );
								}
							}
						);
					},
					250
				);
				return function () {
					live = false; window.clearTimeout( timer ); };
			},
			[encoded]
		);
		wp.element.useEffect(
			function () {
				if (root.current && current.html) {
					root.current.ownerDocument.dispatchEvent( new CustomEvent( 'tqh:embed-rendered', { detail: { root: root.current } } ) );
				}
			},
			[current.html]
		);
		if (current.busy || current.error) {
			return el( 'p', { role: 'status' }, current.error || translate( 'Loading live preview…', 'torqueharbor' ) );
		}
		return el( 'div', { ref: root, className: 'tqh-native-preview', dangerouslySetInnerHTML: { __html: current.html } } );
	}
	function control(key, props) {
		var field  = fields[key];
		var value  = props.attributes[key];
		var change = function (next) {
			var update = {}; update[key] = next; props.setAttributes( update ); };
		if (field.type === 'boolean') {
			return el( wp.components.ToggleControl, { key: key, label: field.label, checked: value, onChange: change } );
		}
		if (field.type === 'integer' && Object.keys( field.options ).length > 1) {
			var options = Object.keys( field.options ).map(
				function (id) {
					return { value: id, label: field.options[id] }; }
			);
			if ( ! Object.prototype.hasOwnProperty.call( field.options, String( value ) )) {
				options.push( { value: String( value ), label: translate( 'Current selection', 'torqueharbor' ) + ' (' + value + ')' } );
			}
			return el(
				wp.components.SelectControl,
				{ key: key, label: field.label, value: String( value ), options: options, onChange: function (next) {
					change( Number( next ) ); } }
			);
		}
		return el(
			wp.components.TextControl,
			{ key: key, label: field.label, type: field.type === 'integer' ? 'number' : 'text', maxLength : field.type === 'integer' ? undefined : 100, min : field.type === 'integer' ? 0 : undefined, value : value, onChange : function (next) {
				if (field.type !== 'integer') {
					change( next ); return; }
				if (/^(0|[1-9][0-9]*)$/.test( next ) && Number( next ) <= Number.MAX_SAFE_INTEGER) {
					change( Number( next ) ); }
				if (next === '') {
					change( 0 ); }
			} }
		);
	}
	['booking', 'catalog', 'portal'].forEach(
		function (view) {
			var schema = {};
			Object.keys( fields ).forEach(
				function (key) {
					schema[key] = { type: fields[key].type, default: key === 'view' ? view : fields[key].default }; }
			);
			wp.blocks.registerBlockType(
				'torqueharbor/' + view,
				{
					apiVersion: 3,
					title: view === 'booking' ? translate( 'TorqueHarbor booking', 'torqueharbor' ) : (view === 'catalog' ? translate( 'TorqueHarbor service catalog', 'torqueharbor' ) : translate( 'TorqueHarbor customer portal', 'torqueharbor' )),
					icon: 'car', category: 'widgets', attributes: schema, supports: { html: false },
					edit: function (props) {
						var attrs = Object.assign( {}, props.attributes, { view: view } );
						return el(
							wp.element.Fragment,
							null,
							el(
								wp.blockEditor.InspectorControls,
								null,
								el(
									wp.components.PanelBody,
									{ title: translate( 'View settings', 'torqueharbor' ), initialOpen: true },
									Object.keys( fields ).filter(
										function (key) {
											return key !== 'view'; }
									).map(
										function (key) {
															return control( key, props ); }
									)
								)
							),
							el( 'div', wp.blockEditor.useBlockProps(), el( Preview, { attributes: attrs } ) )
						);
					},
					save: function () {
						return null; }
				}
			);
		}
	);
}());
