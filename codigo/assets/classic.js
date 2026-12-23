/* Classic editor meta box. */
( function ( wp ) {
	'use strict';
	const { createElement: el, createRoot, useState, useEffect } = wp.element;
	const { Panel } = window.pexSeo;
	const field = ( id ) => ( document.getElementById( id ) || {} ).value || '';
	const content = () => {
		const mce = window.tinymce && window.tinymce.get( 'content' );
		return mce && ! mce.isHidden() ? mce.getContent() : field( 'content' );
	};

	function Box( { id, input } ) {
		const [ value, setValue ] = useState( () => JSON.parse( input.value || '{}' ) );
		const [ key, setKey ] = useState( '' );
		useEffect( () => {
			const timer = setInterval( () => setKey( field( 'title' ) + content() ), 3000 );
			return () => clearInterval( timer );
		}, [] );
		return el( Panel, {
			id,
			value,
			onChange: ( next ) => {
				setValue( next );
				input.value = JSON.stringify( next );
			},
			getDraft: () => ( { name: field( 'title' ), content: content(), excerpt: field( 'excerpt' ) } ),
			contentKey: key,
		} );
	}
	const node = document.getElementById( 'pex-seo-box' );
	if ( node ) {
		createRoot( node ).render( el( Box, { id: Number( node.dataset.id ), input: document.getElementById( 'pex-seo-value' ) } ) );
	}
} )( window.wp );
