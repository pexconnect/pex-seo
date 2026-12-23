/* The SEO panel shared by the block editor, the classic editor and the PEX SEO screen. */
( function ( wp ) {
	'use strict';
	const { createElement: el, Fragment, useState, useEffect, useRef } = wp.element;
	const { TextControl, TextareaControl, ToggleControl, SelectControl, Button, Notice, Spinner } = wp.components;
	const t = window.pexSeo.i18n;
	const api = ( path, method, data ) => wp.apiFetch( { path: '/pex-seo/v1' + path, method: method || 'GET', data } );
	// Some servers answer with a whole HTML page: only its words are shown.
	const message = ( e ) => ( ( e && e.message && new window.DOMParser().parseFromString( String( e.message ), 'text/html' ).body.textContent.trim() ) || t.error );
	const fix = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

	const stock = { InStock: t.inStock, OutOfStock: t.outOfStock, PreOrder: t.preOrder, BackOrder: t.backOrder };

	const TEMPLATES = {
		TouristTrip: { name: '', description: '', touristType: '', provider: { '@id': '#organization' }, offers: { '@type': 'Offer', price: '', priceCurrency: 'EUR', url: '' } },
		Event: { name: '', startDate: '2027-01-31T21:00', endDate: '', location: { '@type': 'Place', name: '', address: '' }, offers: { '@type': 'Offer', price: '', priceCurrency: 'EUR', url: '' } },
		Service: { name: '', description: '', areaServed: '', provider: { '@id': '#organization' } },
		Product: { name: '', image: '', description: '', brand: { '@type': 'Brand', name: '' }, offers: { '@type': 'Offer', price: '', priceCurrency: 'EUR', availability: 'https://schema.org/InStock' } },
		VacationRental: { name: '', image: [], address: '', numberOfRooms: '', occupancy: { '@type': 'QuantitativeValue', maxValue: '' } },
		Recipe: { name: '', image: '', recipeIngredient: [ '' ], recipeInstructions: [ { '@type': 'HowToStep', text: '' } ] },
		VideoObject: { name: '', description: '', thumbnailUrl: '', uploadDate: '', embedUrl: '' },
		FAQPage: { mainEntity: [ { '@type': 'Question', name: '', acceptedAnswer: { '@type': 'Answer', text: '' } } ] },
	};

	/* Shape as well as colour: filled circle, ring, diamond. */
	function Dot( { status } ) {
		return el( 'svg', { className: 'pex-mark pex-' + status, viewBox: '0 0 12 12', 'aria-hidden': true },
			status === 'good' ? el( 'circle', { cx: 6, cy: 6, r: 4.5, fill: 'currentColor' } )
				: status === 'warn' ? el( 'circle', { cx: 6, cy: 6, r: 3.7, fill: 'none', stroke: 'currentColor', strokeWidth: 2.4 } )
				: el( 'path', { d: 'M6 .6 11.4 6 6 11.4 .6 6z', fill: 'currentColor' } )
		);
	}

	/* The score as a reading on a ruled scale. */
	function Scale( { score } ) {
		return el( 'div', { className: 'pex-scale' },
			el( 'div', { className: 'pex-scale-read' }, el( 'b', null, score ), el( 'span', null, '/100' ) ),
			el( 'div', { className: 'pex-scale-rule', 'aria-hidden': true }, el( 'i', { style: { left: score + '%' } } ) )
		);
	}

	const ORDER = { bad: 0, warn: 1, good: 2 };
	const level = ( score ) => ( score >= 75 ? 'good' : score >= 45 ? 'warn' : 'bad' );

	function Preview( { title, description, url } ) {
		return el( 'div', { className: 'pex-serp' },
			el( 'div', { className: 'pex-serp-url' }, window.pexSeo.site + ' · ' + decodeURI( url || '' ).replace( /^https?:\/\//, '' ).replace( /\/$/, '' ).replace( /\//g, ' › ' ) ),
			el( 'div', { className: 'pex-serp-title' }, title ),
			el( 'div', { className: 'pex-serp-desc' }, description )
		);
	}

	function Counted( { area, label, value, onChange, max, placeholder, help } ) {
		const length = Array.from( value || '' ).length;
		return el( 'div', { className: 'pex-field' },
			el( area ? TextareaControl : TextControl, { ...fix, label, value: value || '', onChange, placeholder, help, rows: area ? 3 : undefined } ),
			length > 0 && el( 'div', { className: 'pex-length' + ( length > max ? ' is-over' : '' ) },
				el( 'span', { className: 'pex-length-bar', 'aria-hidden': true }, el( 'i', { style: { width: Math.min( 100, 100 * length / max ) + '%' } } ) ),
				el( 'span', null, length + ' / ' + max )
			)
		);
	}

	function AiSuggestions( { id, keyword, getContent, onUse } ) {
		const [ state, set ] = useState( {} );
		if ( ! window.pexSeo.ai ) {
			return window.pexSeo.connectors ? el( 'p', null, t.noAi + ' ', el( 'a', { href: window.pexSeo.connectors }, t.connect ) ) : null;
		}
		const run = () => {
			set( { busy: true } );
			api( '/post/' + id + '/ai', 'POST', { keyword, content: getContent ? getContent() : undefined } )
				.then( ( options ) => set( { options } ), ( e ) => set( { error: message( e ) } ) );
		};
		return el( 'div', { className: 'pex-field' },
			el( Button, { variant: 'secondary', onClick: run, isBusy: state.busy, disabled: state.busy }, t.suggest ),
			state.error && el( Notice, { status: 'error', isDismissible: false }, state.error ),
			( state.options || [] ).map( ( o, i ) => el( 'div', { key: i, className: 'pex-option' },
				el( 'p', null, el( 'strong', null, o.title ) ),
				el( 'p', null, o.description ),
				el( Button, { variant: 'link', onClick: () => onUse( o ) }, t.use )
			) )
		);
	}

	function SchemaField( { value, onChange } ) {
		const [ text, setText ] = useState( () => {
			try {
				return value ? JSON.stringify( JSON.parse( value ), null, 2 ) : '';
			} catch ( e ) {
				return value;
			}
		} );
		const [ bad, setBad ] = useState( false );
		const change = ( next ) => {
			setText( next );
			try {
				const data = next.trim() ? JSON.parse( next ) : null;
				setBad( data !== null && typeof data !== 'object' );
				onChange( data && typeof data === 'object' ? JSON.stringify( data ) : '' );
			} catch ( e ) {
				setBad( true );
			}
		};
		return el( 'div', { className: 'pex-schema pex-field' },
			! text && el( SelectControl, {
				...fix, label: t.template, value: '',
				options: [ { label: t.none, value: '' } ].concat( Object.keys( TEMPLATES ).map( ( k ) => ( { label: k, value: k } ) ) ),
				onChange: ( k ) => k && change( JSON.stringify( { '@type': k, ...TEMPLATES[ k ] }, null, 2 ).replace( '"#organization"', JSON.stringify( window.location.origin + '/#organization' ) ) ),
			} ),
			el( TextareaControl, { ...fix, label: t.schema, help: bad ? t.schemaBad : t.schemaHelp, value: text, onChange: change, rows: text ? 12 : 3 } )
		);
	}

	/**
	 * draft: { name, excerpt, content } with the unsaved text; contentKey changes when that text does.
	 */
	function Panel( { id, value, onChange, getDraft, contentKey } ) {
		const [ result, setResult ] = useState( null );
		const [ error, setError ] = useState( '' );
		const last = useRef( 0 );
		const set = ( field ) => ( v ) => onChange( { ...value, [ field ]: v } );
		const watch = JSON.stringify( [ value.title, value.description, value.keyword, value.price, value.availability, contentKey ] );
		useEffect( () => {
			if ( ! id ) {
				return undefined;
			}
			const timer = setTimeout( () => {
				const turn = ++last.current;
				const { title, description, keyword, price, availability } = value;
				api( '/post/' + id + '/analysis', 'POST', { ...getDraft(), meta: { title, description, keyword, price, availability } } ).then(
					( r ) => {
						if ( turn === last.current ) {
							setResult( r );
							setError( '' );
						}
					},
					( e ) => setError( message( e ) )
				);
			}, 700 );
			return () => clearTimeout( timer );
		}, [ id, watch ] );

		return el( 'div', { className: 'pex-panel' },
			result && el( Fragment, null,
				el( Scale, { score: result.score } ),
				el( 'p', { className: 'pex-label' }, t.preview ), el( Preview, result )
			),
			error && el( Notice, { status: 'error', isDismissible: false }, error ),
			el( Counted, { label: t.title, value: value.title, onChange: set( 'title' ), max: 60, help: t.auto } ),
			el( Counted, { area: true, label: t.description, value: value.description, onChange: set( 'description' ), max: 160 } ),
			el( 'div', { className: 'pex-field' }, el( TextControl, { ...fix, label: t.keyword, value: value.keyword || '', onChange: set( 'keyword' ) } ) ),
			id ? el( AiSuggestions, { id, keyword: value.keyword, getContent: () => getDraft().content, onUse: ( o ) => onChange( { ...value, title: o.title, description: o.description } ) } ) : null,
			result && el( 'div', { className: 'pex-field' },
				el( 'p', { className: 'pex-label' }, t.checks ),
				el( 'ul', { className: 'pex-checks' }, result.checks.slice().sort( ( a, b ) => ORDER[ a.status ] - ORDER[ b.status ] ).map( ( c ) => el( 'li', { key: c.id }, el( Dot, { status: c.status } ), el( 'span', null, c.label ) ) ) ),
				el( 'p', { className: 'pex-count' }, t.scoreHelp )
			),
			result && result.suggestions.length > 0 && el( 'div', { className: 'pex-field' },
				el( 'p', { className: 'pex-label' }, t.linksHere ),
				el( 'ul', null, result.suggestions.map( ( s ) => el( 'li', { key: s.edit }, el( 'a', { href: s.edit, target: '_blank', rel: 'noreferrer' }, s.title ) ) ) )
			),
			result && result.product && el( 'div', { className: 'pex-field pex-product' },
				el( 'p', { className: 'pex-label' }, t.productGoogle ),
				el( 'div', { className: 'pex-verdict' }, el( Dot, { status: result.product.price === null ? 'bad' : 'good' } ), el( 'span', null, result.product.price === null ? t.noPrice : Number( result.product.price ).toLocaleString( document.documentElement.lang || undefined, { style: 'currency', currency: result.product.currency } ) + ( stock[ result.product.availability ] ? ', ' + stock[ result.product.availability ].toLowerCase() : '' ) ) ),
				result.product.editable && el( Fragment, null,
					el( TextControl, { ...fix, label: t.priceOwn, help: t.priceOwnHelp, value: value.price || '', placeholder: result.product.raw, onChange: set( 'price' ) } ),
					el( SelectControl, { ...fix, label: t.stock, value: value.availability || '', onChange: set( 'availability' ), options: [ { label: t.automatic, value: '' } ].concat( Object.entries( stock ).map( ( [ v, label ] ) => ( { value: v, label } ) ) ) } )
				)
			),
			! id && el( 'p', null, t.saveFirst ),
			el( 'details', { className: 'pex-field' }, el( 'summary', null, t.social ),
				el( 'div', { className: 'pex-field' }, el( TextControl, { ...fix, label: t.ogTitle, value: value.og_title || '', onChange: set( 'og_title' ) } ) ),
				el( TextareaControl, { ...fix, label: t.ogDescription, value: value.og_description || '', onChange: set( 'og_description' ) } ),
				el( TextControl, { ...fix, label: t.ogImage, value: value.og_image || '', onChange: set( 'og_image' ) } )
			),
			el( 'details', { className: 'pex-field' }, el( 'summary', null, t.advanced ),
				el( 'div', { className: 'pex-field' }, el( ToggleControl, { ...fix, label: t.noindex, checked: !! value.noindex, onChange: set( 'noindex' ) } ) ),
				el( 'div', { className: 'pex-field' }, el( ToggleControl, { ...fix, label: t.nofollow, checked: !! value.nofollow, onChange: set( 'nofollow' ) } ) ),
				el( 'div', { className: 'pex-field' }, el( TextControl, { ...fix, label: t.canonical, help: t.canonicalHelp, value: value.canonical || '', onChange: set( 'canonical' ) } ) ),
				el( SchemaField, { value: value.schema, onChange: set( 'schema' ) } )
			)
		);
	}

	Object.assign( window.pexSeo, { Panel, Preview, Counted, AiSuggestions, Dot, Scale, level, api, message, fix, Spinner } );
} )( window.wp );
