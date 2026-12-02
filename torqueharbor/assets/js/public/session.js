/* global Promise: false */
( function ( window ) {
	'use strict';
	var tqhSessions = Object.create( null );
	window.tqhPublicSession = {
		tqh_refresh: function ( endpoint, start ) {
			delete tqhSessions[ endpoint ];
			return window.tqhPublicSession.tqh_start( endpoint, start );
		},
		tqh_start: function ( endpoint, start ) {
			if ( ! tqhSessions[ endpoint ] ) {
				tqhSessions[ endpoint ] = Promise.resolve().then( start ).catch( function ( error ) {
					delete tqhSessions[ endpoint ];
					throw error;
				} );
			}
			return tqhSessions[ endpoint ];
		}
	};
}( window ) );
