/* The PEX SEO screen. */
( function ( wp ) {
	'use strict';
	const { createElement: el, Fragment, createRoot, useState, useEffect, useMemo, useRef } = wp.element;
	const { TabPanel, Modal, TextControl, TextareaControl, SelectControl, ToggleControl, Button, Notice, Spinner } = wp.components;
	const { api, message, Panel, Dot, Scale, level, fix, i18n: t, conflict, ai } = window.pexSeo;
	const conf = window.pexSeoAdmin;
	const card = ( title, ...children ) => el( 'section', { className: 'pex-card' }, title && el( 'h2', null, title ), ...children );
	const problem = ( error ) => error && el( Notice, { status: 'error', isDismissible: false }, error );
	const lang = document.documentElement.lang || undefined;
	const num = ( n, digits ) => Number( n ).toLocaleString( lang, { maximumFractionDigits: digits || 0 } );
	const pct = ( n ) => num( n * 100, 1 ) + '%';
	const money = ( n, currency ) => Number( n ).toLocaleString( lang, { style: 'currency', currency } );
	const day = ( iso ) => new Date( iso + 'T12:00' ).toLocaleDateString( lang, { day: 'numeric', month: 'short' } );
	const rate = ( r ) => ( r.impressions ? r.clicks / r.impressions : 0 );
	const when = ( utc ) => ( utc ? new Date( utc.replace( ' ', 'T' ) + 'Z' ).toLocaleDateString( lang ) : '' );

	function useLoad( path ) {
		const [ data, setData ] = useState( null );
		const [ error, setError ] = useState( '' );
		const load = () => api( path ).then( ( d ) => {
			setData( d );
			setError( '' );
		}, ( e ) => setError( message( e ) ) );
		useEffect( () => {
			load();
		}, [ path ] );
		return { data, setData, error, setError, load };
	}

	const Tips = ( { tips } ) => el( 'ul', { className: 'pex-tips' }, tips.map( ( tip ) => el( 'li', { key: tip.text }, tip.text, tip.links.map( ( l, i ) => el( Fragment, { key: l.edit }, i ? ', ' : ' ', el( 'a', { href: l.edit, target: '_blank', rel: 'noreferrer' }, l.title ) ) ) ) ) );

	const verdicts = { pass: 'good', neutral: 'warn', fail: 'bad' };

	/* How Google sees one page: results of the last 28 days and, on request, its index status. */
	function GoogleBlock( { id, google } ) {
		const [ state, setState ] = useState( {} );
		const ask = () => {
			setState( { busy: true } );
			api( '/post/' + id + '/inspect', 'POST' ).then( ( status ) => setState( { status } ), ( e ) => setState( { error: message( e ) } ) );
		};
		const s = state.status;
		return el( 'section', { className: 'pex-google' },
			el( 'p', { className: 'pex-label' }, t.google28 ),
			el( 'dl', null, [ [ t.mClicks, num( google.clicks ) ], [ t.mImpressions, num( google.impressions ) ], [ t.mPosition, google.impressions ? num( google.position, 1 ) : '·' ] ].map( ( [ label, v ] ) => el( 'div', { key: label }, el( 'dt', null, label ), el( 'dd', null, v ) ) ) ),
			google.queries.length > 0 && el( 'details', null, el( 'summary', null, t.searches ), el( 'table', { className: 'pex-table' }, el( 'tbody', null, google.queries.map( ( q ) => el( 'tr', { key: q.query }, el( 'td', null, q.query ), el( 'td', { className: 'pex-num' }, num( q.impressions ) + ' ' + t.views ), el( 'td', { className: 'pex-num' }, num( q.position, 1 ) + '.º' ) ) ) ) ) ),
			s ? el( 'div', { className: 'pex-verdict' }, el( Dot, { status: verdicts[ s.verdict ] || 'warn' } ), el( 'div', null, el( 'strong', null, s.state || t.unknown ),
				s.crawled && el( 'p', null, t.crawled + ' ' + new Date( s.crawled ).toLocaleDateString( lang ) ),
				s.canonical && el( 'p', null, t.otherCanonical + ' ' + s.canonical ),
				s.link && el( 'a', { href: s.link, target: '_blank', rel: 'noreferrer' }, t.openConsole )
			) ) : el( Button, { variant: 'secondary', size: 'compact', isBusy: state.busy, disabled: state.busy, onClick: ask }, t.inspect ),
			problem( state.error )
		);
	}

	/* Edit one page after another without leaving the screen. */
	function Drawer( { ids, hint, onClose, onSaved } ) {
		const [ at, setAt ] = useState( 0 );
		const [ row, setRow ] = useState( null );
		const [ value, setValue ] = useState( {} );
		const [ state, setState ] = useState( {} );
		const id = ids[ at ];
		useEffect( () => {
			let live = true;
			setRow( null );
			setState( {} );
			api( '/post/' + id ).then( ( r ) => {
				if ( live ) {
					setRow( r );
					setValue( r.meta );
				}
			}, ( e ) => live && setState( { error: message( e ) } ) );
			return () => {
				live = false;
			};
		}, [ id ] );
		const save = ( go ) => {
			setState( { busy: true } );
			api( '/post/' + id, 'POST', value ).then( ( r ) => {
				setRow( r );
				setValue( r.meta );
				setState( { saved: true } );
				onSaved( r );
				if ( go ) {
					setAt( at + 1 );
				}
			}, ( e ) => setState( { error: message( e ) } ) );
		};
		const more = at < ids.length - 1;
		return el( Modal, { className: 'pex-drawer', overlayClassName: 'pex-drawer-back', title: row ? row.name || '#' + id : 'PEX SEO', onRequestClose: onClose, closeButtonLabel: t.close, shouldCloseOnClickOutside: false },
			problem( state.error ),
			row ? el( Fragment, null,
				el( 'p', { className: 'pex-drawer-links' }, el( 'a', { href: row.url, target: '_blank', rel: 'noreferrer' }, t.viewPage ), el( 'a', { href: row.edit, target: '_blank', rel: 'noreferrer' }, t.openEditor ) ),
				hint && el( 'section', { className: 'pex-google pex-hint' }, el( 'p', { className: 'pex-label' }, t.toRise.replace( '%s', hint.query ) ), el( Tips, { tips: hint.tips } ),
					! value.keyword && el( Button, { variant: 'secondary', size: 'compact', onClick: () => setValue( { ...value, keyword: hint.query } ) }, t.useKeyword ) ),
				row.google && el( GoogleBlock, { key: 'g' + id, id, google: row.google } ),
				el( Panel, { key: id, id, value, onChange: ( v ) => {
					setValue( v );
					setState( {} );
				}, getDraft: () => ( {} ), contentKey: '' } )
			) : ! state.error && el( Spinner ),
			el( 'div', { className: 'pex-drawer-foot' },
				el( Button, { variant: 'primary', isBusy: state.busy, disabled: ! row || state.busy, onClick: () => save( more ) }, more ? t.saveNext : t.save ),
				el( 'span', { role: 'status' }, state.saved ? t.saved : '' ),
				ids.length > 1 && el( 'span', { className: 'pex-drawer-nav' },
					el( Button, { variant: 'tertiary', disabled: at < 1, onClick: () => setAt( at - 1 ) }, t.previous ),
					( at + 1 ) + ' / ' + ids.length,
					el( Button, { variant: 'tertiary', disabled: ! more, onClick: () => setAt( at + 1 ) }, t.next )
				)
			)
		);
	}

	const stateOf = ( n ) => ( n.place === 'lost' ? 'lost' : level( n.score ) );

	/* Places every page on an orbit: its distance is the number of clicks from the home page. */
	function chart( graph, width, height, byClicks ) {
		const top = Math.max( 1, ...graph.nodes.map( ( n ) => n.clicks || 0 ) );
		const small = width < 640;
		const cx = small ? width / 2 : width * 0.6;
		const cy = height / 2;
		const maxX = ( small ? width / 2 : width * 0.38 ) - 18;
		const maxY = height / 2 - 26;
		const deepest = Math.min( 5, graph.nodes.reduce( ( m, n ) => Math.max( m, n.depth || 0 ), 1 ) );
		const has = ( place ) => graph.nodes.some( ( n ) => n.place === place );
		const rings = [];
		for ( let i = 1; i <= deepest; i++ ) {
			rings.push( { key: i, label: i === 1 ? t.click : t.clicks.replace( '%d', i === 5 ? '5+' : i ) } );
		}
		if ( has( 'listed' ) ) {
			rings.push( { key: 'listed', label: t.listed } );
		}
		if ( has( 'lost' ) ) {
			rings.push( { key: 'lost', label: t.lost } );
		}
		rings.forEach( ( r, i ) => {
			const f = 0.24 + 0.76 * ( ( i + 1 ) / rings.length );
			r.rx = maxX * f;
			r.ry = maxY * f;
		} );
		const ringOf = ( n ) => rings.find( ( r ) => r.key === ( n.place === 'route' ? Math.min( 5, n.depth ) : n.place ) );

		// Pages stay next to the page that leads to them, so each branch of the site is a sector.
		const kids = {};
		graph.nodes.forEach( ( n ) => n.parent !== null && ( kids[ n.parent ] = kids[ n.parent ] || [] ).push( n.id ) );
		const weight = {};
		const weigh = ( id ) => ( weight[ id ] = Math.max( 1, ( kids[ id ] || [] ).reduce( ( sum, k ) => sum + weigh( k ), 0 ) ) );
		weigh( graph.home );
		const angle = {};
		const spread = ( id, from, to ) => {
			angle[ id ] = ( from + to ) / 2;
			let a = from;
			( kids[ id ] || [] ).forEach( ( k ) => {
				const step = ( to - from ) * weight[ k ] / weight[ id ];
				spread( k, a, a + step );
				a += step;
			} );
		};
		// The bottom stays free for the names of the orbits.
		const from = Math.PI / 2 + 0.3;
		const turn = 2 * Math.PI - 0.6;
		spread( graph.home, from, from + turn );
		[ 'listed', 'lost' ].forEach( ( place ) => {
			const group = graph.nodes.filter( ( n ) => n.place === place );
			group.forEach( ( n, i ) => {
				angle[ n.id ] = from + turn * ( i + 0.5 ) / group.length;
			} );
		} );
		const crowd = {};
		const nodes = graph.nodes.map( ( n ) => {
			if ( n.id === graph.home ) {
				return { ...n, x: cx, y: cy, r: 11, state: 'home' };
			}
			const ring = ringOf( n );
			// On busy orbits, neighbours sit a little in and out so they do not cover each other.
			const i = crowd[ ring.key ] = ( crowd[ ring.key ] || 0 ) + 1;
			const off = 1 + ( i % 3 - 1 ) * 0.035;
			return { ...n, x: cx + Math.cos( angle[ n.id ] ) * ring.rx * off, y: cy + Math.sin( angle[ n.id ] ) * ring.ry * off, r: byClicks ? 3 + 13 * Math.sqrt( ( n.clicks || 0 ) / top ) : Math.min( 10, 4 + Math.sqrt( n.links ) * 1.5 ), state: stateOf( n ) };
		} );
		return { cx, cy, rings, nodes, small, at: Object.fromEntries( nodes.map( ( n ) => [ n.id, n ] ) ) };
	}

	/* The same map for several sites: the better the score, the closer to the centre. */
	function constellation( graph, width, height ) {
		const small = width < 640;
		const cx = small ? width / 2 : width * 0.6;
		const cy = height / 2;
		const maxX = ( small ? width / 2 : width * 0.38 ) - 18;
		const maxY = height / 2 - 26;
		const top = Math.max( 1, ...graph.nodes.map( ( n ) => n.clicks ) );
		const lost = graph.nodes.some( ( n ) => n.place === 'lost' );
		const edge = lost ? 0.84 : 1;
		// The orbits are where the states change: good above 75, weak below 45.
		const far = ( s ) => edge * ( s >= 75 ? 0.2 + 0.26 * ( 100 - s ) / 25 : s >= 45 ? 0.46 + 0.28 * ( 75 - s ) / 30 : 0.74 + 0.26 * ( 45 - s ) / 45 );
		const rings = [ [ 75, t.points.replace( '%d', 75 ), far( 75 ) ], [ 45, t.points.replace( '%d', 45 ), far( 45 ) ] ].concat( lost ? [ [ 'lost', t.noAnswer, 1 ] ] : [] )
			.map( ( [ key, label, f ] ) => ( { key, label, rx: maxX * f, ry: maxY * f } ) );
		const others = graph.nodes.filter( ( n ) => n.id !== 0 );
		const from = Math.PI / 2 + 0.3;
		const turn = 2 * Math.PI - 0.6;
		const nodes = graph.nodes.map( ( n ) => {
			if ( n.id === 0 ) {
				return { ...n, x: cx, y: cy, r: 11, state: 'home' };
			}
			const a = from + turn * ( others.indexOf( n ) + 0.5 ) / others.length;
			const f = n.place === 'lost' ? 1 : far( n.score );
			return { ...n, x: cx + Math.cos( a ) * maxX * f, y: cy + Math.sin( a ) * maxY * f, r: 6 + 14 * Math.sqrt( n.clicks / top ), state: stateOf( n ) };
		} );
		return { cx, cy, rings, nodes, small, at: Object.fromEntries( nodes.map( ( n ) => [ n.id, n ] ) ) };
	}

	function star( n ) {
		const r = n.r;
		if ( n.state === 'home' ) {
			return el( 'path', { d: `M0 ${ -r * 1.7 }L${ r * 0.38 } ${ -r * 0.38 } ${ r * 1.7 } 0 ${ r * 0.38 } ${ r * 0.38 } 0 ${ r * 1.7 } ${ -r * 0.38 } ${ r * 0.38 } ${ -r * 1.7 } 0 ${ -r * 0.38 } ${ -r * 0.38 }z` } );
		}
		if ( n.state === 'good' ) {
			return el( 'circle', { r } );
		}
		return n.state === 'bad' ? el( 'path', { d: `M0 ${ -r * 1.15 }L${ r * 1.15 } 0 0 ${ r * 1.15 } ${ -r * 1.15 } 0z` } ) : el( 'circle', { r: r - 1 } );
	}

	const clip = ( text, max ) => ( text.length > max ? text.slice( 0, max - 1 ).trim() + '…' : text );

	function SiteMap( { graph, only, byClicks, onOpen } ) {
		const box = useRef();
		const [ size, setSize ] = useState( null );
		const [ over, setOver ] = useState( null );
		useEffect( () => {
			const watch = new window.ResizeObserver( ( [ e ] ) => {
				const w = Math.round( e.contentRect.width );
				setSize( ( old ) => ( old && old[ 0 ] === w ? old : [ w, w < 640 ? Math.min( 460, w * 1.15 ) : 540 ] ) );
			} );
			watch.observe( box.current );
			return () => watch.disconnect();
		}, [] );
		const map = useMemo( () => size && ( graph.sites ? constellation( graph, size[ 0 ], size[ 1 ] ) : chart( graph, size[ 0 ], size[ 1 ], byClicks ) ), [ graph, size, byClicks ] );
		const base = useMemo( () => {
			if ( ! map ) {
				return null;
			}
			const taken = [];
			const labels = map.small ? [] : map.nodes.filter( ( n ) => n.id !== graph.home ).sort( ( a, b ) => b.links - a.links || a.depth - b.depth ).filter( ( n ) => {
				const w = Math.min( 26, n.title.length ) * 6.6;
				const a = [ n.x + n.r + 6, n.y - 9, n.x + n.r + 6 + w, n.y + 9 ];
				const clash = ( b ) => a[ 0 ] < b[ 2 ] && a[ 2 ] > b[ 0 ] && a[ 1 ] < b[ 3 ] && a[ 3 ] > b[ 1 ];
				if ( taken.length >= 14 || a[ 2 ] > size[ 0 ] - 8 || taken.some( clash ) || map.nodes.some( ( o ) => o !== n && clash( [ o.x - o.r, o.y - o.r, o.x + o.r, o.y + o.r ] ) ) || map.rings.some( ( r ) => clash( [ map.cx - 50, map.cy + r.ry - 9, map.cx + 50, map.cy + r.ry + 9 ] ) ) ) {
					return false;
				}
				taken.push( a );
				return true;
			} );
			return el( Fragment, null,
				map.rings.map( ( r ) => el( 'ellipse', { key: r.key, className: 'pex-orbit' + ( typeof r.key === 'string' ? ' is-' + r.key : '' ), cx: map.cx, cy: map.cy, rx: r.rx, ry: r.ry } ) ),
				map.nodes.filter( ( n ) => map.at[ n.parent ] ).map( ( n ) => el( 'line', { key: n.id, className: 'pex-route', x1: map.at[ n.parent ].x, y1: map.at[ n.parent ].y, x2: n.x, y2: n.y } ) ),
				map.rings.map( ( r ) => el( 'text', { key: r.key, className: 'pex-orbit-name', x: map.cx, y: map.cy + r.ry + 4, textAnchor: 'middle' }, r.label ) ),
				map.nodes.map( ( n ) => el( 'g', { key: n.id, className: 'pex-star is-' + n.state + ( only && n.state !== only && n.state !== 'home' ? ' is-dim' : '' ), transform: `translate(${ n.x } ${ n.y })` }, star( n ) ) ),
				labels.map( ( n ) => el( 'text', { key: n.id, className: 'pex-star-name' + ( only && n.state !== only ? ' is-dim' : '' ), x: n.x + n.r + 6, y: n.y + 4 }, clip( n.title, 26 ) ) )
			);
		}, [ map, only ] );
		// The nearest page within reach, so small marks are easy to hit.
		const nearest = ( e ) => {
			const b = box.current.getBoundingClientRect();
			const [ x, y ] = [ e.clientX - b.left, e.clientY - b.top ];
			let best = null;
			let far = 22;
			map.nodes.forEach( ( n ) => {
				const d = Math.hypot( n.x - x, n.y - y ) - n.r;
				if ( d < far ) {
					best = n;
					far = d;
				}
			} );
			return best;
		};
		return el( 'div', { className: 'pex-map', ref: box },
			map && el( 'svg', {
				width: size[ 0 ], height: size[ 1 ], role: 'img', 'aria-label': graph.sites ? t.sitesMap : t.mapTitle, style: { cursor: over ? 'pointer' : 'default' },
				onPointerMove: ( e ) => setOver( nearest( e ) ), onPointerLeave: () => setOver( null ),
				onClick: ( e ) => {
					const n = nearest( e );
					if ( n && n.id ) {
						onOpen( n.id );
					}
				},
			},
				base,
				over && el( 'g', { className: 'pex-hover' },
					graph.edges.filter( ( e ) => e.includes( over.id ) ).map( ( e, i ) => el( 'line', { key: i, x1: map.at[ e[ 0 ] ].x, y1: map.at[ e[ 0 ] ].y, x2: map.at[ e[ 1 ] ].x, y2: map.at[ e[ 1 ] ].y } ) ),
					el( 'circle', { cx: over.x, cy: over.y, r: over.r + 6 } )
				)
			),
			over && el( 'div', { className: 'pex-tip', style: { left: Math.max( 8, Math.min( over.x - 110, size[ 0 ] - 228 ) ), top: over.y > 110 ? over.y - over.r - 14 : over.y + over.r + 14, transform: over.y > 110 ? 'translateY(-100%)' : 'none' } },
				el( 'strong', null, over.title || '#' + over.id ),
				over.notes && over.notes.map( ( n ) => el( 'span', { key: n }, n ) ),
				! over.notes && over.score !== null && el( 'span', null, over.score + '/100 · ' + over.links + ' ' + t.linksIn ),
				! over.notes && over.clicks > 0 && el( 'span', null, num( over.clicks ) + ' ' + t.googleClicks ),
				! over.notes && over.place === 'lost' && el( 'span', null, t.lostHelp )
			)
		);
	}

	function Overview( { go } ) {
		const { data, error, setError, load } = useLoad( '/report' );
		const map = useLoad( '/graph' );
		const todo = useLoad( '/audit' );
		const [ left, setLeft ] = useState( null );
		const [ only, setOnly ] = useState( '' );
		const [ byClicks, setByClicks ] = useState( false );
		const [ open, setOpen ] = useState( null );
		const refresh = () => Promise.all( [ load(), map.load() ] );
		// The server rests as long as it worked. After a failure it gets more and more time, and nothing already done is lost.
		const run = async ( from ) => {
			const wait = ( ms ) => new Promise( ( done ) => setTimeout( done, ms ) );
			const waits = [ 5, 15, 30, 60, 120 ];
			let after = from;
			let failed = 0;
			let stopped = '';
			setError( '' );
			setLeft( '…' );
			for ( ;; ) {
				const began = Date.now();
				try {
					const step = await api( '/audit', 'POST', { after } );
					failed = 0;
					after = step.next;
					if ( step.left !== null ) {
						setLeft( num( step.left ) );
					}
					if ( ! after && ! step.busy ) {
						break;
					}
					await wait( step.busy ? 5000 : Math.min( 15000, Math.max( 400, Date.now() - began ) ) );
				} catch ( e ) {
					if ( failed === waits.length || ( e && e.data && e.data.status >= 400 && e.data.status < 500 && e.data.status !== 429 ) ) {
						stopped = t.auditStopped + ' (' + message( e ) + ')';
						break;
					}
					setLeft( t.auditWait.replace( '%d', waits[ failed ] ) );
					await wait( 1000 * waits[ failed++ ] );
				}
			}
			await Promise.all( [ refresh(), todo.load() ] );
			setError( stopped ); // After loading, which clears the message.
			setLeft( null );
		};
		if ( ! data || ! map.data ) {
			return el( 'div', { className: 'pex-body' }, problem( error || map.error ) || el( Spinner ) );
		}
		const resume = todo.data ? todo.data.after : 0;
		const total = todo.data ? Object.values( todo.data.types ).reduce( ( a, b ) => a + b, 0 ) : 0;
		const pages = map.data.nodes.filter( ( n ) => n.id && n.score !== null );
		const count = ( s ) => pages.filter( ( n ) => stateOf( n ) === s ).length;
		const states = [ [ 'good', t.strong ], [ 'warn', t.medium ], [ 'bad', t.weak ], [ 'lost', t.lost ] ];
		const change = data.first === null ? 0 : data.score - data.first;
		const mostGain = Math.max( 0, ...data.issues.map( ( i ) => i.gain ) );
		const most = Math.max( 1, ...data.issues.map( ( i ) => i.count ) );
		return el( Fragment, null,
			el( 'section', { className: 'pex-hero' + ( data.audited ? '' : ' is-empty' ) },
				el( 'div', { className: 'pex-hero-read' },
					data.audited > 0 && el( Fragment, null,
						el( Scale, { score: data.score } ),
						el( 'p', null, t.average + ', ' + data.pages + ' ' + ( data.pages === 1 ? t.nPage : t.nPages ) ),
						change !== 0 && el( 'p', null, ( change > 0 ? '+' : '−' ) + Math.abs( change ) + ' ' + t.sinceFirst.replace( '%s', new Date( data.since + 'T12:00' ).toLocaleDateString( lang ) ) ),
						el( 'div', { className: 'pex-states' }, states.map( ( [ s, label ] ) => el( 'button', { key: s, type: 'button', 'aria-pressed': only === s, onClick: () => setOnly( only === s ? '' : s ) },
							s === 'lost' ? el( 'svg', { className: 'pex-mark pex-lost', viewBox: '0 0 12 12', 'aria-hidden': true }, el( 'circle', { cx: 6, cy: 6, r: 4.4, fill: 'none', stroke: 'currentColor', strokeWidth: 1.6, strokeDasharray: '2.4 2' } ) ) : el( Dot, { status: s } ),
							label, el( 'b', null, count( s ) )
						) ) )
					),
					! data.audited && el( 'p', { className: 'pex-first' }, t.firstRun ),
					el( Button, { variant: 'primary', className: 'pex-run', onClick: () => run( resume ), isBusy: left !== null, disabled: left !== null }, resume ? t.auditResume : t.runAudit ),
					resume > 0 && left === null && el( 'p', { className: 'pex-when' }, el( 'button', { type: 'button', className: 'pex-again', onClick: () => run( 0 ) }, t.auditAgain ) ),
					left === null && ! data.audited && total > 0 && el( 'p', { className: 'pex-when' }, t.auditFound.replace( '%s', num( total ) ) + ' ' + Object.entries( todo.data.types ).slice( 0, 4 ).map( ( [ k, n ] ) => num( n ) + ' ' + k.toLowerCase() ).join( ', ' ) + ( total > 1500 ? '. ' + t.auditLong : '' ) ),
					el( 'p', { role: 'status', className: 'pex-when' }, left !== null ? ( /^[^a-z]*$/i.test( left ) ? t.running + ' ' : '' ) + left : data.audited ? t.lastRun + ' ' + new Date( data.audited * 1000 ).toLocaleString( lang, { dateStyle: 'short', timeStyle: 'short' } ) : '' )
				),
				data.audited > 0 && el( SiteMap, { graph: map.data, only, byClicks, onOpen: ( id ) => setOpen( [ id ] ) } ),
				data.audited > 0 && el( 'p', { className: 'pex-hero-foot' }, t.mapTitle + '. ' + t.mapHelp + ' ' + ( map.data.hidden ? t.mapHidden.replace( '%d', map.data.hidden ) + ' ' : '' ), el( 'button', { type: 'button', onClick: () => go( 'pages' ) }, t.asList ),
					map.data.nodes.some( ( n ) => n.clicks > 0 ) && el( Fragment, null, ' ', el( 'button', { type: 'button', 'aria-pressed': byClicks, onClick: () => setByClicks( ! byClicks ) }, byClicks ? t.sizeLinks : t.sizeClicks ) ) )
			),
			el( 'div', { className: 'pex-body pex-split' },
				problem( error ),
				data.audited > 0 && card( t.nextSteps,
					data.issues.some( ( i ) => i.gain > 0 ) && el( 'p', null, t.gainHelp ),
					data.issues.length ? el( 'ol', { className: 'pex-steps' }, data.issues.map( ( issue ) => el( 'li', { key: issue.id },
						el( Dot, { status: issue.status } ),
						el( 'div', null,
							el( 'button', { type: 'button', className: 'pex-link', onClick: () => go( 'pages', issue.id ) }, issue.label ),
							el( 'span', { className: 'pex-reach', 'aria-hidden': true }, el( 'i', { style: { width: 100 * ( mostGain ? issue.gain / mostGain : issue.count / most ) + '%' } } ) )
						),
						el( 'span', { className: 'pex-num' }, issue.count + ' ' + ( issue.count === 1 ? t.nPage : t.nPages ), issue.gain > 0 && el( 'b', { className: 'pex-gain' }, t.gain.replace( '%s', num( issue.gain ) ) ) ),
						el( Button, { variant: 'secondary', size: 'compact', onClick: () => setOpen( issue.pages.map( ( p ) => p.id ) ), 'aria-label': t.fixIt + ': ' + issue.label }, t.fixIt )
					) ) ) : el( 'p', null, t.allGood )
				),
				card( t.siteChecks,
					el( 'ul', { className: 'pex-checks' }, data.site.map( ( c ) => el( 'li', { key: c.label }, el( Dot, { status: c.status } ), el( 'span', null, c.label ) ) ) ),
					! conflict && el( 'p', null, el( 'a', { href: conf.sitemap, target: '_blank', rel: 'noreferrer' }, t.sitemap ) )
				)
			),
			open && open.length > 0 && el( Drawer, { ids: open, onSaved: () => {}, onClose: () => {
				setOpen( null );
				refresh();
			} } )
		);
	}

	function Pager( { page, pages, onChange } ) {
		return pages > 1 && el( 'div', { className: 'pex-bar' },
			el( Button, { variant: 'secondary', disabled: page < 2, onClick: () => onChange( page - 1 ) }, t.previous ),
			el( 'span', null, page + ' / ' + pages ),
			el( Button, { variant: 'secondary', disabled: page >= pages, onClick: () => onChange( page + 1 ) }, t.next )
		);
	}

	function Length( { text, max } ) {
		const n = Array.from( text ).length;
		return el( 'span', { className: 'pex-length' + ( n > max ? ' is-over' : '' ) }, el( 'span', { className: 'pex-length-bar', 'aria-hidden': true }, el( 'i', { style: { width: Math.min( 100, 100 * n / max ) + '%' } } ) ), el( 'span', null, n ) );
	}

	function Pages( { start } ) {
		const [ filter, setFilter ] = useState( { page: 1, type: '', search: '', issue: start || '' } );
		const [ typed, setTyped ] = useState( '' );
		const { data, setData, error, setError } = useLoad( '/pages?page=' + filter.page + '&type=' + filter.type + '&issue=' + filter.issue + '&search=' + encodeURIComponent( filter.search ) );
		const [ open, setOpen ] = useState( null );
		const [ ideas, setIdeas ] = useState( {} );
		const [ busy, setBusy ] = useState( false );
		useEffect( () => {
			const timer = setTimeout( () => typed !== filter.search && setFilter( { ...filter, page: 1, search: typed } ), 500 );
			return () => clearTimeout( timer );
		}, [ typed ] );
		const replace = ( row ) => setData( ( d ) => ( { ...d, rows: d.rows.map( ( r ) => ( r.id === row.id ? row : r ) ) } ) );
		const drop = ( id ) => setIdeas( ( all ) => {
			const { [ id ]: gone, ...rest } = all;
			return rest;
		} );
		const missing = data ? data.rows.filter( ( r ) => ! r.meta.description && ! r.meta.noindex && ! ideas[ r.id ] ) : [];
		// One request at a time: nothing is saved until the person accepts it.
		const suggest = async () => {
			setBusy( true );
			setError( '' );
			for ( const row of missing ) {
				try {
					const options = await api( '/post/' + row.id + '/ai', 'POST', { keyword: row.meta.keyword } );
					setIdeas( ( all ) => ( { ...all, [ row.id ]: options[ 0 ].description } ) );
				} catch ( e ) {
					setError( message( e ) );
					break;
				}
			}
			setBusy( false );
		};
		const accept = ( id ) => api( '/post/' + id, 'POST', { description: ideas[ id ] } ).then( ( row ) => {
			replace( row );
			drop( id );
		}, ( e ) => setError( message( e ) ) );
		const acceptAll = async () => {
			setBusy( true );
			for ( const id of Object.keys( ideas ) ) {
				await accept( id );
			}
			setBusy( false );
		};
		const waiting = Object.keys( ideas ).length;
		return el( 'div', { className: 'pex-body' }, card( null,
			el( 'div', { className: 'pex-bar' },
				el( TextControl, { ...fix, label: t.search, value: typed, onChange: setTyped } ),
				el( SelectControl, { ...fix, label: t.type, value: filter.type, onChange: ( type ) => setFilter( { ...filter, page: 1, type } ), options: [ { label: t.all, value: '' } ].concat( Object.entries( conf.types ).map( ( [ value, label ] ) => ( { value, label } ) ) ) } ),
				el( SelectControl, { ...fix, label: t.problem, value: filter.issue, onChange: ( issue ) => setFilter( { ...filter, page: 1, issue } ), options: [ { label: t.all, value: '' } ].concat( Object.entries( conf.issues ).map( ( [ value, label ] ) => ( { value, label } ) ) ) } ),
				ai && ( missing.length > 0 || busy ) && el( Button, { variant: 'secondary', isBusy: busy, disabled: busy, onClick: suggest }, t.aiMissing + ' (' + missing.length + ')' ),
				waiting > 0 && el( Button, { variant: 'primary', disabled: busy, onClick: acceptAll }, t.saveAll + ' (' + waiting + ')' )
			),
			problem( error ),
			! data ? el( Spinner ) : data.rows.length ? el( 'ul', { className: 'pex-pages' }, data.rows.map( ( row ) => el( 'li', { key: row.id },
				el( 'div', { className: 'pex-page-score' }, el( Dot, { status: level( row.score ) } ), el( 'b', null, row.score ) ),
				el( 'div', { className: 'pex-page-name' }, el( 'button', { type: 'button', className: 'pex-link', onClick: () => setOpen( row.id ) }, row.name || '#' + row.id ), el( 'span', null, row.type ) ),
				el( 'div', { className: 'pex-page-text' },
					el( 'div', null, el( 'strong', null, row.rendered.title ), el( Length, { text: row.rendered.title, max: 60 } ) ),
					el( 'div', null, el( 'span', null, row.rendered.description || el( 'em', null, conf.issues.description ) ), row.rendered.description && el( Length, { text: row.rendered.description, max: 160 } ) ),
					row.rendered.description && el( 'small', null, row.meta.description ? t.written : t.automatic ),
					ideas[ row.id ] && el( 'div', { className: 'pex-idea' },
						el( TextareaControl, { ...fix, label: t.suggestion, rows: 2, value: ideas[ row.id ], onChange: ( v ) => setIdeas( { ...ideas, [ row.id ]: v } ) } ),
						el( Button, { variant: 'primary', size: 'compact', onClick: () => accept( row.id ) }, t.save ),
						el( Button, { variant: 'tertiary', size: 'compact', onClick: () => drop( row.id ) }, t.ignore )
					)
				),
				el( Button, { variant: 'secondary', size: 'compact', onClick: () => setOpen( row.id ), 'aria-label': t.edit + ': ' + row.name }, t.edit )
			) ) ) : el( 'p', null, t.nothing ),
			data && el( Pager, { page: filter.page, pages: data.pages, onChange: ( page ) => setFilter( { ...filter, page } ) } ),
			open && el( Drawer, { ids: [ open ], onSaved: replace, onClose: () => setOpen( null ) } )
		) );
	}

	function ImagesTab() {
		const [ page, setPage ] = useState( 1 );
		const { data, error, setError, load } = useLoad( '/images?page=' + page );
		const [ texts, setTexts ] = useState( {} );
		const [ saved, setSaved ] = useState( {} );
		const [ busy, setBusy ] = useState( '' );
		if ( ! data ) {
			return problem( error ) || el( Spinner );
		}
		const suggest = ( id ) => api( '/images/' + id + '/ai', 'POST' ).then( ( r ) => setTexts( ( all ) => ( { ...all, [ id ]: r.alt } ) ) );
		const save = ( id ) => api( '/images/' + id, 'POST', { alt: texts[ id ] } ).then( () => setSaved( ( all ) => ( { ...all, [ id ]: true } ) ) );
		// One at a time, and it stops at the first failure: nothing is saved until the person accepts it.
		const each = async ( name, ids, act ) => {
			setBusy( name );
			setError( '' );
			try {
				for ( const id of ids ) {
					await act( id );
				}
			} catch ( e ) {
				setError( message( e ) );
			}
			setBusy( '' );
		};
		const ids = data.rows.map( ( r ) => r.id ).filter( ( id ) => ! saved[ id ] );
		const empty = ids.filter( ( id ) => ! texts[ id ] );
		const ready = ids.filter( ( id ) => ( texts[ id ] || '' ).trim() );
		// Saved images leave the list, so the next group is the first page again unless some were left behind.
		const go = ( to ) => {
			const same = to === page;
			setTexts( {} );
			setSaved( {} );
			setPage( to );
			if ( same ) {
				load();
			}
		};
		return card( t.altMissing + ' ' + Math.max( 0, data.total - Object.keys( saved ).length ),
			problem( error ),
			data.rows.length > 0 && el( 'div', { className: 'pex-bar pex-bulk' },
				ai && ( empty.length > 0 || busy === 'ai' ) && el( Button, { variant: 'secondary', isBusy: busy === 'ai', disabled: !! busy, onClick: () => each( 'ai', empty, suggest ) }, t.aiAlts + ' (' + empty.length + ')' ),
				ready.length > 0 && el( Button, { variant: 'primary', isBusy: busy === 'save', disabled: !! busy, onClick: () => each( 'save', ready, save ) }, t.saveAll + ' (' + ready.length + ')' ),
				! ai && window.pexSeo.connectors && el( 'span', null, t.noAi + ' ', el( 'a', { href: window.pexSeo.connectors }, t.connect ) )
			),
			data.rows.length ? data.rows.map( ( row ) => el( 'div', { key: row.id, className: 'pex-image' },
				el( 'img', { src: row.thumb, alt: '' } ),
				el( TextControl, { ...fix, label: t.alt + ': ' + row.name, value: texts[ row.id ] || '', disabled: !! saved[ row.id ], onChange: ( v ) => setTexts( { ...texts, [ row.id ]: v } ), help: row.used ? t.usedIn + ' ' + row.used : undefined } ),
				el( 'div', { className: 'pex-bar' }, saved[ row.id ] ? el( 'span', { role: 'status' }, t.saved ) : el( Fragment, null,
					ai && el( Button, { variant: 'secondary', disabled: !! busy, onClick: () => each( 'one', [ row.id ], suggest ) }, t.suggest ),
					el( Button, { variant: 'primary', disabled: !! busy || ! ( texts[ row.id ] || '' ).trim(), onClick: () => each( 'one', [ row.id ], save ) }, t.save )
				) )
			) ) : el( 'p', null, t.allGood ),
			data.total > 20 && el( 'div', { className: 'pex-bar pex-actions' },
				el( Button, { variant: 'secondary', disabled: !! busy || page < 2, onClick: () => go( page - 1 ) }, t.previous ),
				el( Button, { variant: 'secondary', disabled: !! busy, onClick: () => go( Object.keys( saved ).length || page * 20 >= data.total ? 1 : page + 1 ) }, t.next )
			)
		);
	}

	/* Paste or open a list of old and new addresses, check it, then save it all at once. */
	function RedirectList( { onDone } ) {
		const [ text, setText ] = useState( '' );
		const [ state, setState ] = useState( {} );
		const [ off, setOff ] = useState( false );
		const file = useRef();
		const change = ( v ) => {
			setText( v );
			setState( {} );
		};
		const run = ( dry ) => {
			setState( { ...state, busy: true } );
			api( '/redirects/import', 'POST', { text, dry, off } ).then( ( d ) => {
				setState( { rows: d.rows, done: ! dry } );
				if ( dry && d.rows.some( ( r ) => r.gone ) ) {
					// Turning these on now would send visitors to a 404 page.
					setOff( true );
				}
				if ( ! dry ) {
					onDone( d );
				}
			}, ( e ) => setState( { error: message( e ) } ) );
		};
		const good = ( state.rows || [] ).filter( ( r ) => ! r.error ).length;
		return card( t.listTitle,
			el( 'p', null, t.listHelp ),
			problem( state.error ),
			el( TextareaControl, { ...fix, label: t.list, rows: 6, value: text, onChange: change, placeholder: t.listExample } ),
			el( 'input', { ref: file, type: 'file', accept: '.csv,.txt,.tsv', hidden: true, onChange: ( e ) => {
				if ( e.target.files[ 0 ] ) {
					e.target.files[ 0 ].text().then( change );
					e.target.value = '';
				}
			} } ),
			state.rows && ( state.rows.length ? el( 'div', { className: 'pex-scroll pex-field' }, el( 'table', { className: 'pex-table' },
				el( 'thead', null, el( 'tr', null, [ '', t.oldUrl, t.newUrl, t.code, '' ].map( ( h, i ) => el( 'th', { key: i }, h ) ) ) ),
				el( 'tbody', null, state.rows.map( ( r, i ) => el( 'tr', { key: i },
					el( 'td', null, el( Dot, { status: r.error ? 'bad' : r.note ? 'warn' : 'good' } ) ), el( 'td', null, r.source ), el( 'td', null, r.target ), el( 'td', null, r.code ), el( 'td', null, r.error || r.note )
				) ) )
			) ) : el( 'p', null, t.nothing ) ),
			good > 0 && ! state.done && el( ToggleControl, { ...fix, label: t.listOff, help: t.listOffHelp, checked: off, onChange: setOff } ),
			el( 'div', { className: 'pex-bar pex-actions' },
				state.done ? el( 'span', { role: 'status' }, t.listDone.replace( '%d', good ) ) : el( Fragment, null,
					el( Button, { variant: good ? 'secondary' : 'primary', isBusy: state.busy && ! good, disabled: state.busy || ! text.trim(), onClick: () => run( true ) }, t.listCheck ),
					good > 0 && el( Button, { variant: 'primary', isBusy: state.busy, disabled: state.busy, onClick: () => run( false ) }, t.listSave.replace( '%d', good ) )
				),
				el( Button, { variant: 'tertiary', onClick: () => file.current.click() }, t.openFile )
			)
		);
	}

	function RedirectsTab() {
		const { data, setData, error, setError } = useLoad( '/redirects' );
		const empty = { source: '', target: '', code: '301', regex: false };
		const [ form, setForm ] = useState( empty );
		const send = ( path, method, body ) => api( path, method, body ).then( ( d ) => {
			setData( d );
			setError( '' );
			return true;
		}, ( e ) => setError( message( e ) ) );
		if ( ! data ) {
			return problem( error ) || el( Spinner );
		}
		const sleeping = data.redirects.filter( ( r ) => ! Number( r.active ) );
		const names = { 301: t.permanent, 302: t.temporary, 410: t.gone };
		return el( Fragment, null,
			card( t.add,
				problem( error ),
				el( 'form', { className: 'pex-bar', onSubmit: ( e ) => {
					e.preventDefault();
					send( '/redirects', 'POST', { ...form, code: Number( form.code ) } ).then( ( ok ) => ok && setForm( empty ) );
				} },
					el( TextControl, { ...fix, id: 'pex-source', label: t.oldUrl, value: form.source, onChange: ( source ) => setForm( { ...form, source } ) } ),
					form.code !== '410' && el( TextControl, { ...fix, id: 'pex-target', label: t.newUrl, value: form.target, onChange: ( target ) => setForm( { ...form, target } ) } ),
					el( SelectControl, { ...fix, label: t.code, value: form.code, options: Object.entries( names ).map( ( [ value, label ] ) => ( { value, label } ) ), onChange: ( code ) => setForm( { ...form, code } ) } ),
					el( ToggleControl, { ...fix, label: t.regex, checked: form.regex, onChange: ( regex ) => setForm( { ...form, regex } ) } ),
					el( Button, { variant: 'primary', type: 'submit' }, t.add )
				)
			),
			el( RedirectList, { onDone: setData } ),
			card( t.redirects,
				sleeping.length > 0 && el( 'div', { className: 'pex-bar pex-bulk' }, el( 'span', null, t.sleeping.replace( '%d', sleeping.length ) ), el( Button, { variant: 'secondary', size: 'compact', onClick: () => send( '/redirects/active', 'POST', { ids: sleeping.map( ( r ) => r.id ), active: true } ) }, t.wakeAll ) ),
				data.redirects.length ? el( 'div', { className: 'pex-scroll' }, el( 'table', { className: 'pex-table' },
					el( 'thead', null, el( 'tr', null, [ t.oldUrl, t.newUrl, t.code, t.hits, '' ].map( ( h, i ) => el( 'th', { key: i }, h ) ) ) ),
					el( 'tbody', null, data.redirects.map( ( r ) => el( 'tr', { key: r.id, className: Number( r.active ) ? '' : 'is-off' },
						el( 'td', null, r.source ), el( 'td', null, r.target ), el( 'td', null, r.code + ( Number( r.is_regex ) ? ' regex' : '' ) ), el( 'td', null, r.hits ),
						el( 'td', { className: 'pex-row-actions' }, el( Button, { variant: 'link', onClick: () => send( '/redirects/active', 'POST', { ids: [ r.id ], active: ! Number( r.active ) } ) }, Number( r.active ) ? t.turnOff : t.turnOn ), ' ', el( Button, { variant: 'link', isDestructive: true, onClick: () => send( '/redirects/' + r.id, 'DELETE' ) }, t.delete ) )
					) ) )
				) ) : el( 'p', null, t.nothing )
			),
			card( t.missing,
				data.missing.length ? el( Fragment, null,
					el( 'div', { className: 'pex-scroll' }, el( 'table', { className: 'pex-table' },
						el( 'thead', null, el( 'tr', null, [ t.oldUrl, t.referrer, t.hits, '', '' ].map( ( h, i ) => el( 'th', { key: i }, h ) ) ) ),
						el( 'tbody', null, data.missing.map( ( m ) => el( 'tr', { key: m.hash },
							el( 'td', null, m.path ), el( 'td', null, m.referrer ), el( 'td', null, m.hits ), el( 'td', null, when( m.last_hit ) ),
							el( 'td', null, el( Button, { variant: 'link', onClick: () => {
								setForm( { ...empty, source: m.path } );
								document.getElementById( 'pex-target' ).focus();
							} }, t.fix ) )
						) ) )
					) ),
					el( Button, { variant: 'secondary', onClick: () => send( '/missing', 'DELETE' ) }, t.clear )
				) : el( 'p', null, t.nothing )
			)
		);
	}

	function SettingsTab() {
		const { data, setData, error, setError } = useLoad( '/settings' );
		const [ state, setState ] = useState( '' );
		const [ pasted, setPasted ] = useState( null );
		if ( ! data ) {
			return problem( error ) || el( Spinner );
		}
		const put = ( next ) => {
			setState( '' );
			setData( next );
		};
		const text = ( key, label, area ) => el( area ? TextareaControl : TextControl, { ...fix, key, label, value: data[ key ], onChange: ( v ) => put( { ...data, [ key ]: v } ) } );
		const toggle = ( key, label, help ) => el( 'div', { className: 'pex-field', key }, el( ToggleControl, { ...fix, label, help, checked: data[ key ], onChange: ( v ) => put( { ...data, [ key ]: v } ) } ) );
		const biz = ( key, label, area ) => el( area ? TextareaControl : TextControl, { ...fix, key, label, value: data.business[ key ], onChange: ( v ) => put( { ...data, business: { ...data.business, [ key ]: v } } ) } );
		const save = ( body ) => {
			setState( 'busy' );
			return api( '/settings', 'POST', body ).then( ( d ) => {
				setData( d );
				setError( '' );
				setPasted( null );
				setState( 'saved' );
			}, ( e ) => {
				setError( message( e ) );
				setState( '' );
			} );
		};
		const rows = ( group, names ) => Object.entries( names ).map( ( [ name, label ] ) => {
			const row = data[ group ][ name ];
			const change = ( k ) => ( v ) => put( { ...data, [ group ]: { ...data[ group ], [ name ]: { ...row, [ k ]: v } } } );
			return el( 'details', { key: group + name }, el( 'summary', null, label ),
				el( TextControl, { ...fix, label: t.title, value: row.title, onChange: change( 'title' ) } ),
				el( TextControl, { ...fix, label: t.description, value: row.description, onChange: change( 'description' ) } ),
				el( ToggleControl, { ...fix, label: t.hideType, checked: row.noindex, onChange: change( 'noindex' ) } )
			);
		} );
		const { business, google_verify: g, bing_verify: b, pinterest_verify: p, yandex_verify: y, sitemap_exclude: x, sitemap_exclude_terms: z, indexnow_key: k, og_image: o, report, ...rest } = data;
		const { to, alert_to: alertTo, ...style } = report;
		const shared = { ...rest, report: style };
		return el( Fragment, null,
			card( t.business, el( 'p', null, t.businessHelp ),
				el( 'div', { className: 'pex-grid' },
					biz( 'name', t.bName ),
					el( SelectControl, { ...fix, label: t.bType, value: data.business.type, options: conf.businessTypes.map( ( v ) => ( { value: v, label: v } ) ), onChange: ( type ) => put( { ...data, business: { ...data.business, type } } ) } ),
					biz( 'phone', t.bPhone ), biz( 'email', t.bEmail ), biz( 'street', t.bStreet ), biz( 'postal_code', t.bPostal ), biz( 'locality', t.bLocality ), biz( 'country', t.bCountry ),
					biz( 'latitude', t.bLat ), biz( 'longitude', t.bLng ), biz( 'price_range', t.bPrice ), biz( 'logo', t.bLogo ), biz( 'hours', t.bHours, true ), biz( 'profiles', t.bProfiles, true )
				)
			),
			card( t.templates, el( 'p', null, t.templatesHelp ),
				text( 'separator', t.separator ),
				toggle( 'title_fit', t.titleFit, t.titleFitHelp ),
				el( 'details', null, el( 'summary', null, t.home ), text( 'home_title', t.title ), text( 'home_description', t.description ) ),
				rows( 'types', conf.types ), rows( 'taxonomies', conf.taxonomies ),
				text( 'og_image', t.defaultImage )
			),
			card( t.behaviour,
				toggle( 'auto_redirect', t.autoRedirect ), toggle( 'log_404', t.log404 ), toggle( 'fill_alt', t.fillAlt ),
				toggle( 'author_redirect', t.authorHome, t.authorHomeHelp ), ! data.author_redirect && toggle( 'noindex_author', t.noAuthor ),
				toggle( 'date_redirect', t.dateHome ), ! data.date_redirect && toggle( 'noindex_date', t.noDate ), toggle( 'attachment_redirect', t.mediaHome ),
				toggle( 'indexnow', t.indexnow, t.indexnowHelp ), toggle( 'block_ai', t.blockAi, t.blockAiHelp ), toggle( 'llms_txt', t.llms, t.llmsHelp ),
				toggle( 'delete_data', t.deleteData )
			),
			card( t.sitemap, el( 'p', null, t.leaveOutHelp ), el( 'div', { className: 'pex-grid' }, text( 'sitemap_exclude', t.leaveOut ), text( 'sitemap_exclude_terms', t.leaveOutTerms ) ) ),
			card( t.verification, el( 'div', { className: 'pex-grid' }, text( 'google_verify', 'Google' ), text( 'bing_verify', 'Bing' ), text( 'pinterest_verify', 'Pinterest' ), text( 'yandex_verify', 'Yandex' ) ) ),
			el( NetworkCard, { key: 'network' } ),
			card( t.copySettings,
				el( TextareaControl, { ...fix, label: t.copySettings, hideLabelFromVision: true, help: t.copyHelp, rows: 4, value: pasted === null ? JSON.stringify( shared ) : pasted, onChange: setPasted } ),
				pasted !== null && el( Button, { variant: 'secondary', onClick: () => {
					try {
						save( JSON.parse( pasted ) );
					} catch ( e ) {
						setError( t.invalid );
					}
				} }, t.apply )
			),
			problem( error ),
			el( 'div', { className: 'pex-savebar' }, el( Button, { variant: 'primary', isBusy: state === 'busy', disabled: state === 'busy', onClick: () => save( data ) }, t.save ), el( 'span', { role: 'status' }, state === 'saved' ? t.saved : '' ) )
		);
	}

	function ImportSource( { source } ) {
		const [ state, setState ] = useState( {} );
		const run = ( dry ) => {
			setState( { busy: true } );
			api( '/import', 'POST', { from: source.id, dry } ).then( ( stats ) => setState( { stats, done: ! dry } ), ( e ) => setState( { error: message( e ) } ) );
		};
		const s = state.stats;
		return card( source.name,
			problem( state.error ),
			s && el( Fragment, null,
				state.done && el( Notice, { status: 'success', isDismissible: false }, t.importDone ),
				el( 'table', { className: 'pex-table' }, el( 'tbody', null,
					[ [ t.iPosts, s.posts ], [ t.iTerms, s.terms ], [ t.iSchemas, s.schemas ], [ t.iRedirects, s.redirects ], [ t.iSettings, s.settings ], [ t.iKept, s.kept ] ].map( ( [ label, n ] ) => el( 'tr', { key: label }, el( 'td', null, label ), el( 'td', null, n ) ) )
				) ),
				s.skipped.length > 0 && el( 'details', null, el( 'summary', null, t.iSkipped + ' (' + s.skipped.length + ')' ), el( 'ul', null, s.skipped.map( ( x, i ) => el( 'li', { key: i }, x ) ) ) ),
				( s.notes || [] ).map( ( note ) => el( Notice, { key: note, status: 'warning', isDismissible: false }, note ) )
			),
			! state.done && el( 'p', null, el( Button, { variant: s ? 'primary' : 'secondary', isBusy: state.busy, disabled: state.busy, onClick: () => run( ! s ) }, s ? t.importNow : t.check ) )
		);
	}

	/* The numbers of every connected site. This one is always in it. */
	function SitesTab( { go } ) {
		const { data, setData, error, setError } = useLoad( '/network/sites' );
		const [ only, setOnly ] = useState( '' );
		const [ open, setOpen ] = useState( null );
		const [ code, setCode ] = useState( '' );
		const [ busy, setBusy ] = useState( '' );
		if ( ! data ) {
			return el( 'div', { className: 'pex-body' }, problem( error ) || el( Spinner ) );
		}
		const name = ( s ) => s.name + ( data.some( ( o ) => o.key !== s.key && o.name === s.name ) ? ' (' + s.host + ')' : '' );
		const place = ( s ) => ( s.error || s.score === null ? 'lost' : 'site' );
		const state = ( s ) => stateOf( { place: place( s ), score: s.score } );
		const older = ( s ) => s.version && s.version !== conf.version && s.version.localeCompare( conf.version, 'en', { numeric: true } ) < 0;
		const fall = ( s ) => s.google && s.google.before.clicks >= 80 && s.google.now.clicks < 0.7 * s.google.before.clicks;
		const alarm = ( s ) => ( s.error ? s.error : s.hidden ? t.siteHidden : fall( s ) ? t.siteFall : s.score === null ? t.siteNew : '' );
		// What needs care comes first, then the weakest.
		const rows = data.map( ( s ) => ( { ...s, alarm: alarm( s ) } ) ).sort( ( a, b ) => ( b.alarm ? 1 : 0 ) - ( a.alarm ? 1 : 0 ) || ( a.score || 0 ) - ( b.score || 0 ) );
		const nodes = data.map( ( s, i ) => ( {
			id: i + 1, parent: null, place: place( s ), score: s.score, title: name( s ), clicks: s.google ? s.google.now.clicks : 0, links: s.google ? s.google.now.clicks : 0, depth: 1,
			notes: [ s.error ? t.noAnswer : s.score === null ? t.siteNew : s.score + '/100', s.google && num( s.google.now.clicks ) + ' ' + t.googleClicks, alarm( s ) && ! s.error && s.score !== null && alarm( s ) ].filter( Boolean ),
		} ) );
		const graph = { sites: true, home: 0, edges: [], nodes: [ { id: 0, parent: null, place: 'route', score: null, title: t.yourSites, clicks: 0, links: 0, depth: 0, notes: [ data.length + ' ' + ( data.length === 1 ? t.nSite : t.nSites ) ] }, ...nodes ] };
		const sum = ( k ) => data.reduce( ( n, s ) => n + ( s.google ? s.google[ k ].clicks : 0 ), 0 );
		const care = rows.filter( ( s ) => s.alarm ).length;
		const states = [ [ 'good', t.strong ], [ 'warn', t.medium ], [ 'bad', t.weak ], [ 'lost', t.noAnswer ] ];
		const all = async () => {
			setError( '' );
			const keys = data.map( ( s ) => s.key ).filter( Boolean );
			for ( const [ i, key ] of keys.entries() ) {
				setBusy( ( i + 1 ) + '/' + keys.length );
				try {
					setData( await api( '/network/sites/' + key, 'POST' ) );
				} catch ( e ) {
					setError( message( e ) );
				}
			}
			setBusy( '' );
		};
		const connect = () => {
			setBusy( 'add' );
			setError( '' );
			api( '/network/sites', 'POST', { code } ).then( ( d ) => {
				setData( d );
				setCode( '' );
			}, ( e ) => setError( message( e ) ) ).then( () => setBusy( '' ) );
		};
		const site = open !== null && data.find( ( s ) => s.key === open );
		return el( Fragment, null,
			el( 'section', { className: 'pex-hero' },
				el( 'div', { className: 'pex-hero-read' },
					el( 'div', { className: 'pex-total' }, num( sum( 'now' ) ) ),
					el( 'p', null, t.allClicks, ' ', el( Change, { metric: 'clicks', now: { clicks: sum( 'now' ) }, before: { clicks: sum( 'before' ) } } ) ),
					el( 'p', null, care ? ( care === 1 ? t.careOne : t.careMany.replace( '%d', care ) ) : t.careNone ),
					el( 'div', { className: 'pex-states' }, states.map( ( [ s, label ] ) => el( 'button', { key: s, type: 'button', 'aria-pressed': only === s, onClick: () => setOnly( only === s ? '' : s ) },
						s === 'lost' ? el( 'svg', { className: 'pex-mark pex-lost', viewBox: '0 0 12 12', 'aria-hidden': true }, el( 'circle', { cx: 6, cy: 6, r: 4.4, fill: 'none', stroke: 'currentColor', strokeWidth: 1.6, strokeDasharray: '2.4 2' } ) ) : el( Dot, { status: s } ),
						label, el( 'b', null, data.filter( ( x ) => state( x ) === s ).length )
					) ) ),
					data.length > 1 && el( Button, { variant: 'primary', className: 'pex-run', onClick: all, disabled: !! busy }, t.refreshAll ),
					el( 'p', { role: 'status', className: 'pex-when' }, busy && busy !== 'add' ? t.updating + ' ' + busy : '' )
				),
				el( SiteMap, { graph, only, onOpen: ( id ) => setOpen( data[ id - 1 ].key ) } ),
				el( 'p', { className: 'pex-hero-foot' }, t.sitesHelp )
			),
			el( 'div', { className: 'pex-body' },
				problem( error ),
				card( t.yourSites, el( 'div', { className: 'pex-scroll' }, el( 'table', { className: 'pex-table pex-results pex-sites' },
					el( 'thead', null, el( 'tr', null, el( 'th', null, t.site ), el( 'th', { className: 'pex-num' }, t.scoreShort ), el( 'th', { className: 'pex-num' }, t.googleVisits ), el( 'th', null, t.firstFix ), el( 'th', { className: 'pex-num' }, t.missing404 ), el( 'th', null ) ) ),
					el( 'tbody', null, rows.filter( ( s ) => ! only || state( s ) === only ).map( ( s ) => el( 'tr', { key: s.key },
						el( 'td', null, el( 'div', { className: 'pex-site' }, el( Dot, { status: state( s ) === 'lost' ? 'bad' : state( s ) } ), el( 'div', null,
							el( 'button', { type: 'button', className: 'pex-link', onClick: () => setOpen( s.key ) }, name( s ) ),
							s.alarm && el( 'span', { className: 'pex-bad' }, s.alarm ),
							! s.error && older( s ) && el( 'span', null, t.oldVersion.replace( '%s', s.version ) ),
							s.error && s.ok > 0 && el( 'span', null, t.lastContact + ' ' + new Date( s.ok * 1000 ).toLocaleDateString( lang ) )
						) ) ),
						el( 'td', { className: 'pex-num' }, s.score === null ? '·' : s.score, s.score !== null && s.then !== null && s.then !== s.score && el( 'span', { className: 'pex-change ' + ( s.score > s.then ? 'pex-good' : 'pex-bad' ) }, ( s.score > s.then ? '▲ ' : '▼ ' ) + Math.abs( s.score - s.then ) ) ),
						el( 'td', { className: 'pex-num' }, s.google ? num( s.google.now.clicks ) : t.notConnected, s.google && el( Change, { metric: 'clicks', now: s.google.now, before: s.google.before } ) ),
						el( 'td', null, s.issues.length ? s.issues[ 0 ].label + ' (' + s.issues[ 0 ].count + ')' : '·' ),
						el( 'td', { className: 'pex-num' }, num( s.missing ) ),
						el( 'td', { className: 'pex-num' }, s.key ? s.admin && el( 'a', { href: s.admin, target: '_blank', rel: 'noreferrer', 'aria-label': t.openPanel + ': ' + s.name }, t.openPanel ) : t.thisSite )
					) ) )
				) ) ),
				card( t.addSite,
					el( 'p', null, t.addSiteHelp ),
					el( 'div', { className: 'pex-field' }, el( TextareaControl, { ...fix, label: t.siteCode, rows: 3, value: code, onChange: setCode } ) ),
					el( Button, { variant: 'primary', isBusy: busy === 'add', disabled: !! busy || ! code.trim(), onClick: connect }, t.connect )
				)
			),
			site && el( Modal, { title: site.name, className: 'pex-drawer', overlayClassName: 'pex-drawer-back', closeButtonLabel: t.close, onRequestClose: () => setOpen( null ) },
				el( 'p', { className: 'pex-drawer-links' }, el( 'a', { href: site.url, target: '_blank', rel: 'noreferrer' }, site.host ), site.key && site.admin && el( 'a', { href: site.admin, target: '_blank', rel: 'noreferrer' }, t.openPanel ), ! site.key && el( 'button', { type: 'button', className: 'pex-link', onClick: () => go( 'overview' ) }, t.openPanel ) ),
				alarm( site ) && el( Notice, { status: 'warning', isDismissible: false }, alarm( site ) ),
				site.score !== null && el( Scale, { score: site.score } ),
				site.google && el( 'section', { className: 'pex-google' }, el( 'p', { className: 'pex-label' }, t.google28 ), el( 'dl', null, [ 'clicks', 'impressions', 'position' ].map( ( m ) => el( 'div', { key: m }, el( 'dt', null, METRICS[ m ].label() ), el( 'dd', null, METRICS[ m ].show( METRICS[ m ].of( site.google.now ) ), el( Change, { metric: m, now: site.google.now, before: site.google.before } ) ) ) ) ) ),
				site.issues.length > 0 && el( 'div', null, el( 'p', { className: 'pex-label' }, t.nextSteps ), el( 'ul', { className: 'pex-checks' }, site.issues.map( ( i ) => el( 'li', { key: i.id }, el( Dot, { status: i.status } ), el( 'span', null, i.label + ': ' + i.count + ' ' + ( i.count === 1 ? t.nPage : t.nPages ) + ( i.gain > 0 ? ', ' + t.gain.replace( '%s', num( i.gain ) ) : '' ) ) ) ) ) ),
				el( 'p', null, site.pages + ' ' + ( site.pages === 1 ? t.nPage : t.nPages ) + ' · ' + num( site.missing ) + ' ' + t.missingLong + ' · PEX SEO ' + site.version ),
				site.key && el( Button, { variant: 'secondary', isDestructive: true, onClick: () => api( '/network/sites/' + site.key, 'DELETE' ).then( ( d ) => {
					setOpen( null );
					setData( d );
				}, ( e ) => setError( message( e ) ) ) }, t.removeSite )
			)
		);
	}

	/* Lets another site read this one, or turns this one into the panel. */
	function NetworkCard() {
		const { data, setData, error, setError } = useLoad( '/network' );
		const [ code, setCode ] = useState( '' );
		if ( ! data ) {
			return card( t.sitesPanel, problem( error ) || el( Spinner ) );
		}
		const act = ( method, path, body ) => api( path, method, body ).then( ( d ) => {
			setData( d );
			setCode( d.code || '' );
			setError( '' );
			return d;
		}, ( e ) => setError( message( e ) ) );
		const date = ( n ) => new Date( n * 1000 ).toLocaleString( lang, { dateStyle: 'short', timeStyle: 'short' } );
		return card( t.sitesPanel,
			problem( error ),
			el( 'div', { className: 'pex-field' }, el( ToggleControl, { ...fix, label: t.panelOn, help: t.panelHelp, checked: data.panel, onChange: ( v ) => {
				setData( { ...data, panel: v } );
				act( 'POST', '/network', { panel: v } ).then( ( d ) => {
					if ( d ) {
						// The tabs are drawn when the page loads.
						window.history.replaceState( null, '', v ? '#sites' : '#settings' );
						window.location.reload();
					}
				} );
			} } ) ),
			el( 'h3', null, t.shareTitle ),
			el( 'p', null, t.shareHelp ),
			data.shared && ! code && el( 'p', null, data.read ? t.shareRead.replace( '%s', date( data.read ) ) : t.shareWaiting ),
			code && el( 'div', { className: 'pex-field' }, el( TextareaControl, { ...fix, label: t.siteCode, help: t.codeOnce, rows: 4, readOnly: true, value: code, onChange: () => {}, onFocus: ( e ) => e.target.select() } ) ),
			el( 'div', { className: 'pex-bar' },
				el( Button, { variant: 'secondary', onClick: () => act( 'POST', '/network/code' ) }, data.shared ? t.newCode : t.makeCode ),
				data.shared && el( Button, { variant: 'secondary', isDestructive: true, onClick: () => act( 'DELETE', '/network/code' ) }, t.stopSharing )
			)
		);
	}

	/* Shows the email exactly as it leaves, in a frame of its own. */
	function Preview( { refresh } ) {
		const { data, error } = useLoad( '/reports/preview?v=' + refresh );
		return problem( error ) || ( data ? el( 'iframe', { className: 'pex-mail', title: data.subject, srcDoc: data.html, sandbox: '' } ) : el( Spinner ) );
	}

	function ReportsTab() {
		const { data, setData, error, setError } = useLoad( '/settings' );
		const status = useLoad( '/reports' );
		const [ state, setState ] = useState( '' );
		const [ seen, setSeen ] = useState( 1 );
		if ( ! data || ! status.data ) {
			return problem( error || status.error ) || el( Spinner );
		}
		const o = data.report;
		const put = ( k ) => ( v ) => {
			setState( '' );
			const more = k === 'alerts' && v && ! o.alert_to ? { alert_to: status.data.me } : {};
			setData( { ...data, report: { ...o, ...more, [ k ]: v } } );
		};
		const fail = ( e ) => {
			setError( message( e ) );
			setState( '' );
		};
		const save = () => {
			setState( 'busy' );
			setError( '' );
			return api( '/settings', 'POST', { report: o } ).then( ( d ) => {
				setData( d );
				setState( 'saved' );
				setSeen( seen + 1 );
				status.load();
			} );
		};
		const test = () => save().then( () => {
			setState( 'busy' );
			return api( '/reports/test', 'POST' );
		} ).then( ( r ) => setState( t.testSent.replace( '%s', r.to ) ) ).catch( fail );
		const text = ( k, label, help ) => el( TextControl, { ...fix, label, help, value: o[ k ], onChange: put( k ) } );
		const date = ( d ) => new Date( d ).toLocaleDateString( lang, { day: 'numeric', month: 'long' } );
		return el( Fragment, null,
			problem( error ),
			el( 'div', { className: 'pex-reports' },
				el( 'div', null,
					card( t.monthly,
						el( 'p', null, t.monthlyHelp ),
						! status.data.google && el( Notice, { status: 'warning', isDismissible: false }, t.monthlyNoGoogle ),
						status.data.error && el( Notice, { status: 'error', isDismissible: false }, status.data.error ),
						el( 'div', { className: 'pex-field' }, el( ToggleControl, { ...fix, label: t.monthlyOn, checked: o.enabled, onChange: put( 'enabled' ), help: o.enabled && state === '' ? undefined : o.enabled ? t.nextReport.replace( '%s', date( status.data.next + 'T12:00' ) ) : undefined } ) ),
						o.enabled && el( 'div', { className: 'pex-field' }, text( 'to', t.recipients, t.recipientsHelp ) ),
						el( 'div', { className: 'pex-field' }, text( 'brand', t.brandName, t.brandHelp ) ),
						el( 'div', { className: 'pex-field' }, text( 'logo', t.bLogo ) ),
						el( 'div', { className: 'pex-field pex-color' }, el( 'label', { htmlFor: 'pex-color' }, t.brandColor ), el( 'input', { id: 'pex-color', type: 'color', value: o.color, onChange: ( e ) => put( 'color' )( e.target.value ) } ) ),
						el( 'div', { className: 'pex-field' }, el( TextareaControl, { ...fix, label: t.intro, help: t.introHelp, rows: 3, value: o.intro, onChange: put( 'intro' ) } ) ),
						el( ToggleControl, { ...fix, label: t.withSteps, checked: o.steps, onChange: put( 'steps' ) } )
					),
					card( t.alerts,
						el( 'p', null, t.alertsHelp ),
						el( 'div', { className: 'pex-field' }, el( ToggleControl, { ...fix, label: t.alertsOn, checked: o.alerts, onChange: put( 'alerts' ) } ) ),
						o.alerts && text( 'alert_to', t.recipients, t.recipientsHelp )
					),
					el( 'div', { className: 'pex-savebar' },
						el( Button, { variant: 'primary', isBusy: state === 'busy', disabled: state === 'busy', onClick: () => save().catch( fail ) }, t.save ),
						el( Button, { variant: 'secondary', disabled: state === 'busy', onClick: test }, t.sendTest ),
						el( 'span', { role: 'status' }, state === 'saved' ? t.saved : state === 'busy' ? '' : state )
					)
				),
				card( t.mailPreview, el( Preview, { refresh: seen } ) )
			)
		);
	}

	function ImportTab() {
		const { data, error } = useLoad( '/import' );
		return el( Fragment, null,
			el( 'p', null, t.importHelp ),
			problem( error ),
			! data ? el( Spinner ) : data.length ? data.map( ( source ) => el( ImportSource, { key: source.id, source } ) ) : card( null, el( 'p', null, t.importNone ) )
		);
	}

	const METRICS = {
		clicks: { label: () => t.mClicks, of: ( r ) => r.clicks, show: ( v ) => num( v ) },
		impressions: { label: () => t.mImpressions, of: ( r ) => r.impressions, show: ( v ) => num( v ) },
		ctr: { label: () => t.mCtr, of: rate, show: pct },
		position: { label: () => t.mPosition, of: ( r ) => ( r.impressions ? r.position : null ), show: ( v ) => ( v === null ? '·' : num( v, 1 ) ), down: true },
	};

	/* A round number at or above v that splits into four. */
	function ceiling( v ) {
		const unit = Math.pow( 10, Math.floor( Math.log10( v || 1 ) ) );
		return [ 1, 2, 4, 6, 8, 10 ].map( ( m ) => m * unit ).find( ( m ) => m >= v ) || v;
	}

	function Trend( { series, metric } ) {
		const box = useRef();
		const [ width, setWidth ] = useState( 0 );
		const [ at, setAt ] = useState( null );
		useEffect( () => {
			const watch = new window.ResizeObserver( ( [ e ] ) => setWidth( Math.round( e.contentRect.width ) ) );
			watch.observe( box.current );
			return () => watch.disconnect();
		}, [] );
		const m = METRICS[ metric ];
		const h = 260;
		const pad = { l: 52, r: 12, t: 12, b: 28 };
		const now = series.map( ( d ) => m.of( d.now ) );
		const old = series.map( ( d ) => m.of( d.before ) );
		const low = m.down ? 1 : 0;
		const most = Math.max( ...now, ...old );
		let high = metric === 'ctr' ? Math.max( 0.01, most ) : ceiling( most );
		high = Math.max( high, low + ( metric === 'ctr' ? 0.01 : 4 ) );
		const x = ( i ) => pad.l + i * ( width - pad.l - pad.r ) / ( series.length - 1 );
		// A position of 1 is the best, so it goes at the top.
		const y = ( v ) => {
			const f = ( v - low ) / ( high - low );
			return pad.t + ( m.down ? f : 1 - f ) * ( h - pad.t - pad.b );
		};
		const line = ( values ) => {
			let pen = 'M';
			return values.map( ( v, i ) => {
				if ( v === null ) {
					pen = 'M';
					return '';
				}
				const step = pen + x( i ).toFixed( 1 ) + ' ' + y( v ).toFixed( 1 );
				pen = 'L';
				return step;
			} ).join( '' );
		};
		const ticks = [ 0, 0.5, 1 ].map( ( f ) => low + f * ( high - low ) );
		const move = ( e ) => {
			const px = e.clientX - box.current.getBoundingClientRect().left;
			setAt( Math.max( 0, Math.min( series.length - 1, Math.round( ( px - pad.l ) / ( width - pad.l - pad.r ) * ( series.length - 1 ) ) ) ) );
		};
		const key = ( e ) => {
			if ( e.key === 'ArrowLeft' || e.key === 'ArrowRight' ) {
				e.preventDefault();
				setAt( Math.max( 0, Math.min( series.length - 1, ( at === null ? series.length : at ) + ( e.key === 'ArrowLeft' ? -1 : 1 ) ) ) );
			}
		};
		return el( 'div', null,
			el( 'p', { className: 'pex-legend' }, el( 'span', null, el( 'i', { className: 'is-now' } ), t.last28 ), el( 'span', null, el( 'i', { className: 'is-before' } ), t.prev28 ) ),
			el( 'div', { className: 'pex-trend', ref: box, tabIndex: 0, role: 'img', 'aria-label': m.label() + ', ' + t.last28, onPointerMove: move, onPointerLeave: () => setAt( null ), onKeyDown: key, onBlur: () => setAt( null ) },
				width > 0 && el( 'svg', { width, height: h, 'aria-hidden': true },
					ticks.map( ( v ) => el( Fragment, { key: v }, el( 'line', { className: 'pex-gridline', x1: pad.l, x2: width - pad.r, y1: y( v ), y2: y( v ) } ), el( 'text', { x: pad.l - 8, y: y( v ) + 4, textAnchor: 'end' }, m.show( v ) ) ) ),
					[ 0, 9, 18, 27 ].map( ( i ) => el( 'text', { key: i, x: x( i ), y: h - 6, textAnchor: i === 0 ? 'start' : i === 27 ? 'end' : 'middle' }, day( series[ i ].date ) ) ),
					el( 'path', { className: 'is-before', d: line( old ) } ),
					el( 'path', { className: 'is-now', d: line( now ) } ),
					at !== null && el( Fragment, null, el( 'line', { className: 'pex-cross', x1: x( at ), x2: x( at ), y1: pad.t, y2: h - pad.b } ),
						old[ at ] !== null && el( 'circle', { className: 'is-before', cx: x( at ), cy: y( old[ at ] ), r: 4 } ),
						now[ at ] !== null && el( 'circle', { className: 'is-now', cx: x( at ), cy: y( now[ at ] ), r: 5 } ) )
				),
				at !== null && el( 'div', { className: 'pex-tip', style: { top: 8, left: Math.max( 0, Math.min( width - 224, x( at ) + ( x( at ) > width / 2 ? -236 : 12 ) ) ), width: 200 } },
					el( 'strong', null, day( series[ at ].date ) ), el( 'span', null, m.show( now[ at ] ) + ' ' + m.label().toLowerCase() ), el( 'span', null, t.before + ' ' + m.show( old[ at ] ) )
				)
			),
			el( 'details', null, el( 'summary', null, t.asTable ), el( 'div', { className: 'pex-scroll' }, el( 'table', { className: 'pex-table' },
				el( 'thead', null, el( 'tr', null, [ t.date, t.last28, t.prev28 ].map( ( c ) => el( 'th', { key: c }, c ) ) ) ),
				el( 'tbody', null, series.map( ( d, i ) => el( 'tr', { key: d.date }, el( 'td', null, day( d.date ) ), el( 'td', null, m.show( now[ i ] ) ), el( 'td', null, m.show( old[ i ] ) ) ) ) )
			) ) )
		);
	}

	function Change( { now, before, metric } ) {
		const m = METRICS[ metric ];
		const [ a, b ] = [ m.of( now ), m.of( before ) ];
		if ( ! b || a === null ) {
			return null;
		}
		const diff = metric === 'position' ? b - a : ( a - b ) / b;
		if ( Math.abs( diff ) < 0.005 ) {
			return el( 'span', { className: 'pex-change' }, t.same );
		}
		return el( 'span', { className: 'pex-change ' + ( diff > 0 ? 'pex-good' : 'pex-bad' ) }, ( diff > 0 ? '▲ ' : '▼ ' ) + ( metric === 'position' ? num( Math.abs( diff ), 1 ) : Math.abs( Math.round( diff * 100 ) ) + '%' ) );
	}

	/* One table for every list: the first column is the page or the search. */
	function Results( { title, help, rows, columns, onOpen, empty } ) {
		const [ all, setAll ] = useState( false );
		return card( title,
			help && el( 'p', null, help ),
			rows.length ? el( 'div', { className: 'pex-scroll' }, el( 'table', { className: 'pex-table pex-results' },
				el( 'thead', null, el( 'tr', null, columns.map( ( c, i ) => el( 'th', { key: i, className: i ? 'pex-num' : '' }, c.name ) ) ) ),
				el( 'tbody', null, rows.slice( 0, all ? 100 : 8 ).map( ( r, i ) => el( 'tr', { key: i }, columns.map( ( c, j ) => el( 'td', { key: j, className: j ? 'pex-num' : '' },
					j ? c.get( r ) : el( Fragment, null, c.get( r ) && el( 'span', { className: 'pex-query' }, c.get( r ) ), ( r.title || r.path ) && ( r.id ? el( 'button', { type: 'button', className: 'pex-link', onClick: () => onOpen( r.id ) }, r.title || r.path ) : el( 'span', null, r.path ) ) )
				) ) ) ) )
			) ) : el( 'p', null, empty || t.nothing ),
			rows.length > 8 && el( Button, { variant: 'tertiary', onClick: () => setAll( ! all ) }, all ? t.showLess : t.seeMore )
		);
	}

	/* Searches close to the first places, each with what to change on its page. */
	function Close( { rows, onOpen } ) {
		const [ count, setCount ] = useState( 5 );
		const [ tips, setTips ] = useState( [] );
		const [ error, setError ] = useState( '' );
		useEffect( () => {
			const next = rows.slice( tips.length, count );
			if ( next.length ) {
				api( '/google/advice', 'POST', { rows: next.map( ( r ) => ( { id: r.id, query: r.query } ) ) } ).then( ( more ) => setTips( tips.concat( more ) ), ( e ) => setError( message( e ) ) );
			}
		}, [ count ] );
		return card( t.close20,
			el( 'p', null, t.close20Help ),
			problem( error ),
			rows.length ? el( 'ol', { className: 'pex-close' }, rows.slice( 0, count ).map( ( r, i ) => el( 'li', { key: r.query + r.path },
				el( 'div', { className: 'pex-close-place' }, el( 'b', null, num( r.position, 0 ) + '.º' ), el( 'span', null, num( r.impressions ) + ' ' + t.views ) ),
				el( 'div', null,
					el( 'h3', null, r.query ),
					el( 'p', null, r.title || r.path ),
					tips[ i ] ? el( Tips, { tips: tips[ i ] } ) : r.id > 0 && ! error && el( Spinner )
				),
				r.id > 0 && el( Button, { variant: 'secondary', size: 'compact', onClick: () => onOpen( r.id, { query: r.query, tips: tips[ i ] || [] } ), 'aria-label': t.fixIt + ': ' + r.query }, t.fixIt )
			) ) ) : el( 'p', null, t.nothing ),
			rows.length > count && el( Button, { variant: 'tertiary', onClick: () => setCount( count + 5 ) }, t.seeMore )
		);
	}

	function GoogleSetup( { state, onState } ) {
		const [ id, setId ] = useState( state.clientId );
		const [ secret, setSecret ] = useState( '' );
		const [ error, setError ] = useState( '' );
		const [ copied, setCopied ] = useState( false );
		const cloud = 'https://console.cloud.google.com/';
		const link = ( path, label ) => el( 'a', { href: cloud + path, target: '_blank', rel: 'noreferrer' }, label );
		const connect = () => api( '/google', 'POST', { clientId: id, secret } ).then( ( s ) => {
			onState( s );
			window.location.href = s.connectUrl.replace( /&amp;/g, '&' );
		}, ( e ) => setError( message( e ) ) );
		return card( t.gConnect,
			el( 'p', null, t.gIntro ),
			problem( error || state.error ),
			el( 'ol', { className: 'pex-guide' },
				el( 'li', null, el( 'strong', null, t.g1 ), el( 'p', null, t.g1Help + ' ' ), link( 'apis/library/searchconsole.googleapis.com', t.g1Link ) ),
				el( 'li', null, el( 'strong', null, t.g2 ), el( 'p', null, t.g2Help ), link( 'auth/audience', t.g2Link ) ),
				el( 'li', null, el( 'strong', null, t.g3 ), el( 'p', null, t.g3Help ), el( 'div', { className: 'pex-copy' }, el( 'code', null, state.redirectUri ), el( Button, { variant: 'secondary', size: 'compact', onClick: () => {
					if ( window.navigator.clipboard ) {
						window.navigator.clipboard.writeText( state.redirectUri ).then( () => setCopied( true ), () => {} );
					}
				} }, copied ? t.copied : t.copy ) ), link( 'auth/clients/create', t.g3Link ) ),
				el( 'li', null, el( 'strong', null, t.g4 ), el( 'p', null, t.g4Help ),
					el( 'div', { className: 'pex-grid' },
						el( TextControl, { ...fix, label: t.clientId, value: id, onChange: setId, autoComplete: 'off' } ),
						el( TextControl, { ...fix, label: t.clientSecret, type: 'password', autoComplete: 'new-password', value: secret, onChange: setSecret, placeholder: state.hasSecret ? t.kept : '' } )
					),
					el( 'p', null, el( Button, { variant: 'primary', disabled: ! id.trim() || ( ! secret && ! state.hasSecret ), onClick: connect }, t.gConnect ) )
				)
			),
			el( 'p', { className: 'pex-count' }, t.gPrivacy )
		);
	}

	function GoogleTab() {
		const { data: state, setData, error, setError } = useLoad( '/google' );
		const [ sites, setSites ] = useState( null );
		const [ busy, setBusy ] = useState( false );
		const [ metric, setMetric ] = useState( 'clicks' );
		const [ open, setOpen ] = useState( null );
		const run = ( path, body, method ) => {
			setBusy( true );
			return api( path, method || 'POST', body ).then( ( s ) => {
				setData( s );
				setError( '' );
				setBusy( false );
				return s;
			}, ( e ) => {
				setError( message( e ) );
				setBusy( false );
			} );
		};
		const sync = () => run( '/google/sync' );
		const ready = state && state.connected;
		useEffect( () => {
			if ( ready ) {
				api( '/google/properties' ).then( setSites, ( e ) => setError( message( e ) ) );
				if ( state.property && ! state.data ) {
					sync();
				}
			}
		}, [ ready ] );
		if ( ! state ) {
			return problem( error ) || el( Spinner );
		}
		if ( ! ready ) {
			return el( GoogleSetup, { state, onState: setData } );
		}
		const d = state.data;
		const page = { name: t.page, get: () => '' };
		const clicks = { name: t.mClicks, get: ( r ) => el( Fragment, null, num( r.clicks ), ' ', r.before && el( Change, { now: r, before: r.before, metric: 'clicks' } ) ) };
		const views = { name: t.mImpressions, get: ( r ) => num( r.impressions ) };
		const place = { name: t.mPosition, get: ( r ) => ( r.impressions ? num( r.position, 1 ) : '·' ) };
		const ctr = { name: t.mCtr, get: ( r ) => pct( rate( r ) ) };
		return el( Fragment, null,
			problem( error || state.error ),
			el( 'div', { className: 'pex-bar' },
				el( SelectControl, { ...fix, label: t.property, value: state.property, disabled: ! sites || busy, options: ( state.property ? [] : [ { label: t.choose, value: '' } ] ).concat( ( sites || [ state.property ].filter( Boolean ) ).map( ( s ) => ( { value: s, label: s.replace( 'sc-domain:', '' ) } ) ) ), onChange: ( property ) => property && run( '/google/property', { property } ).then( ( s ) => s && sync() ) } ),
				el( Button, { variant: 'secondary', isBusy: busy, disabled: busy || ! state.property, onClick: sync }, t.refresh ),
				el( Button, { variant: 'tertiary', isDestructive: true, disabled: busy, onClick: () => run( '/google', undefined, 'DELETE' ) }, t.disconnect ),
				d && el( 'span', { className: 'pex-count' }, day( d.from ) + ' – ' + day( d.to ) + '. ' + t.delay )
			),
			sites && ! sites.length && el( Notice, { status: 'warning', isDismissible: false }, t.noSites ),
			! d && busy && el( Spinner ),
			d && el( Fragment, null,
				el( 'section', { className: 'pex-card' },
					el( 'div', { className: 'pex-kpis' }, Object.keys( METRICS ).map( ( k ) => el( 'button', { key: k, type: 'button', 'aria-pressed': metric === k, onClick: () => setMetric( k ) },
						el( 'span', null, METRICS[ k ].label() ), el( 'b', null, METRICS[ k ].show( METRICS[ k ].of( d.now ) ) ), el( Change, { now: d.now, before: d.before, metric: k } )
					) ) ),
					el( Trend, { series: d.series, metric } )
				),
				el( Close, { key: d.synced, rows: d.close, onOpen: ( id, hint ) => setOpen( { id, hint } ) } ),
				el( 'div', { className: 'pex-pair' },
					el( Results, { title: t.lowCtr, help: t.lowCtrHelp, rows: d.low, onOpen: ( id ) => setOpen( { id } ), empty: t.allGood, columns: [ page, views, ctr, { name: t.typical, get: ( r ) => pct( r.typical ) } ] } ),
					el( Results, { title: t.losing, help: t.losingHelp, rows: d.losing, onOpen: ( id ) => setOpen( { id } ), empty: t.allGood, columns: [ page, { name: t.before, get: ( r ) => num( r.before.clicks ) }, { name: t.nowCol, get: ( r ) => num( r.clicks ) } ] } )
				),
				d.keywords.length > 0 && el( Results, { title: t.keywords, help: t.keywordsHelp, rows: d.keywords, onOpen: ( id ) => setOpen( { id } ), columns: [ { name: t.keyword, get: ( r ) => r.keyword }, { name: t.mPosition, get: ( r ) => ( r.now ? el( Fragment, null, num( r.now.position, 1 ), ' ', r.before && el( Change, { now: r.now, before: r.before, metric: 'position' } ) ) : t.notSeen ) }, { name: t.mImpressions, get: ( r ) => ( r.now ? num( r.now.impressions ) : '·' ) } ] } ),
				el( 'div', { className: 'pex-pair' },
					el( Results, { title: t.topQueries, rows: d.queries, onOpen: ( id ) => setOpen( { id } ), columns: [ { name: t.searchCol, get: ( r ) => r.query }, clicks, views, place ] } ),
					el( Results, { title: t.topPages, rows: d.pages, onOpen: ( id ) => setOpen( { id } ), columns: [ page, clicks, views, place ] } )
				)
			),
			open && el( Drawer, { ids: [ open.id ], hint: open.hint, onSaved: () => {}, onClose: () => setOpen( null ) } )
		);
	}

	const OTHER = '…';

	/* Only the fields that can hold this kind of value, unless the person asks for all of them. */
	function FieldChoice( { label, value, fields, all, numbers, onChange } ) {
		const [ typed, setTyped ] = useState( value !== '' && ! fields.some( ( f ) => f.key === value ) );
		const shown = fields.filter( ( f ) => all || f.key === value || ( f.useful && ( ! numbers || f.number ) ) );
		return el( 'div', null,
			el( SelectControl, { ...fix, label, value: typed ? OTHER : value, onChange: ( v ) => {
				setTyped( v === OTHER );
				onChange( v === OTHER ? '' : v );
			}, options: [ { label: t.none, value: '' } ].concat( shown.map( ( f ) => ( { value: f.key, label: f.key + ( f.sample ? ' (' + f.sample + ')' : '' ) } ) ), { label: t.otherField, value: OTHER } ) } ),
			typed && el( TextControl, { ...fix, label: t.fieldName, value, onChange } )
		);
	}

	const stockNames = () => ( { InStock: t.inStock, OutOfStock: t.outOfStock, PreOrder: t.preOrder, BackOrder: t.backOrder } );

	function ProductsTab() {
		const { data, setData, error, setError } = useLoad( '/products' );
		const [ form, setForm ] = useState( null );
		const [ state, setState ] = useState( '' );
		const [ open, setOpen ] = useState( null );
		const [ picked, setPicked ] = useState( [] );
		const [ every, setEvery ] = useState( false );
		const [ edit, setEdit ] = useState( false );
		useEffect( () => {
			if ( data && ! form ) {
				setForm( { ...data.settings, type: data.type, ...data.suggest } );
			}
		}, [ data ] );
		if ( ! data || ! form ) {
			return problem( error ) || el( Spinner );
		}
		const put = ( k ) => ( v ) => {
			setState( '' );
			setForm( { ...form, [ k ]: v } );
		};
		const fail = ( e ) => {
			setError( message( e ) );
			setState( '' );
		};
		const pick = ( type ) => api( '/products?type=' + type ).then( ( d ) => {
			setData( { ...data, fields: d.fields, woo: d.woo } );
			setState( '' );
			setForm( { ...form, type, ...( type ? d.suggest : {} ) } );
		}, fail );
		const reload = () => api( '/products' ).then( setData, fail );
		const save = () => {
			setState( 'busy' );
			api( '/settings', 'POST', { products: form } ).then( reload ).then( () => {
				setState( 'saved' );
				setEdit( false );
			}, fail );
		};
		const mark = ( availability ) => {
			setState( 'busy' );
			api( '/products/availability', 'POST', { ids: picked, availability } ).then( ( d ) => {
				setData( d );
				setPicked( [] );
				setState( '' );
			}, fail );
		};
		const proposed = ! data.woo && form.type && form.price_field && ( data.settings.type !== form.type || ! data.settings.price_field );
		const bad = data.rows.filter( ( r ) => r.price === null || ! r.image );
		const states = stockNames();
		const canMark = ! data.woo && data.rows.length > 0;
		const set = data.active && ( data.woo || data.settings.price_field );
		const folded = set && ! edit;
		return el( Fragment, null,
			folded && el( 'section', { className: 'pex-card pex-folded' },
				el( 'p', null, el( 'strong', null, data.types[ data.active ] ), data.woo ? t.wooHelp : [ [ t.priceField, data.settings.price_field ], [ t.stockField, data.settings.stock_field ], [ t.skuField, data.settings.sku_field ] ].filter( ( x ) => x[ 1 ] ).map( ( x ) => el( 'span', { key: x[ 0 ] }, x[ 0 ] + ': ' + x[ 1 ] ) ), data.settings.feed && el( 'a', { href: data.feedUrl, target: '_blank', rel: 'noreferrer' }, t.feedLink ) ),
				el( Button, { variant: 'secondary', size: 'compact', 'aria-expanded': false, onClick: () => setEdit( true ) }, t.changeSettings )
			),
			! folded && card( t.productsTitle,
				el( 'p', null, t.productsHelp ),
				problem( error ),
				proposed && el( Notice, { status: 'info', isDismissible: false }, t.proposed ),
				el( 'div', { className: 'pex-grid' },
					el( SelectControl, { ...fix, label: t.productType, value: form.type, onChange: pick, options: [ { label: t.noProducts, value: '' } ].concat( Object.entries( data.types ).map( ( [ value, label ] ) => ( { value, label } ) ) ) } ),
					form.type && ! data.woo && el( Fragment, { key: form.type },
						el( FieldChoice, { label: t.priceField, value: form.price_field, fields: data.fields, all: every, numbers: true, onChange: put( 'price_field' ) } ),
						el( FieldChoice, { label: t.stockField, value: form.stock_field, fields: data.fields, all: every, onChange: put( 'stock_field' ) } ),
						el( SelectControl, { ...fix, label: t.stockDefault, value: form.stock_default, onChange: put( 'stock_default' ), options: Object.entries( states ).map( ( [ value, label ] ) => ( { value, label } ) ).concat( { value: '', label: t.stockSilent } ) } ),
						el( FieldChoice, { label: t.skuField, value: form.sku_field, fields: data.fields, all: every, onChange: put( 'sku_field' ) } ),
						el( TextControl, { ...fix, label: t.currency, value: form.currency, maxLength: 3, onChange: put( 'currency' ) } )
					),
					form.type && el( TextControl, { ...fix, label: t.brand, value: form.brand, onChange: put( 'brand' ) } )
				),
				form.type && ! data.woo && data.fields.some( ( f ) => ! f.useful ) && el( Button, { variant: 'link', className: 'pex-every', 'aria-expanded': every, onClick: () => setEvery( ! every ) }, every ? t.fewFields : t.allFields.replace( '%d', data.fields.length ) ),
				form.type && data.woo && el( 'p', null, t.wooHelp ),
				form.type && el( 'div', { className: 'pex-field' }, el( ToggleControl, { ...fix, label: t.feed, help: t.feedHelp, checked: form.feed, onChange: put( 'feed' ) } ), data.settings.feed && data.active && el( 'p', null, el( 'a', { href: data.feedUrl, target: '_blank', rel: 'noreferrer' }, data.feedUrl ) ) ),
				el( 'div', { className: 'pex-bar' }, el( Button, { variant: 'primary', isBusy: state === 'busy', disabled: state === 'busy', onClick: save }, t.save ), el( 'span', { role: 'status' }, state === 'saved' ? t.saved : '' ) )
			),
			data.active && card( t.productsList,
				el( 'p', null, t.productsReady.replace( '%1$s', data.rows.length - bad.length ).replace( '%2$s', data.rows.length ) ),
				canMark && el( 'div', { className: 'pex-bar pex-bulk' },
					el( 'span', { role: 'status' }, picked.length ? t.picked.replace( '%d', picked.length ) : t.pickHelp ),
					picked.length > 0 && Object.entries( states ).concat( [ [ '', t.automatic ] ] ).map( ( [ value, label ] ) => el( Button, { key: value, variant: 'secondary', size: 'compact', disabled: state === 'busy', onClick: () => mark( value ) }, label ) )
				),
				data.rows.length ? el( 'div', { className: 'pex-scroll' }, el( 'table', { className: 'pex-table pex-products' },
					el( 'thead', null, el( 'tr', null, canMark && el( 'th', null, el( 'input', { type: 'checkbox', 'aria-label': t.pickAll, checked: picked.length === data.rows.length, onChange: ( e ) => setPicked( e.target.checked ? data.rows.map( ( r ) => r.id ) : [] ) } ) ), [ '', t.product, t.price, t.stock, '' ].map( ( h, i ) => el( 'th', { key: i }, h ) ) ) ),
					el( 'tbody', null, data.rows.map( ( r ) => el( 'tr', { key: r.id },
						canMark && el( 'td', null, el( 'input', { type: 'checkbox', 'aria-label': r.title, checked: picked.includes( r.id ), onChange: ( e ) => setPicked( e.target.checked ? [ ...picked, r.id ] : picked.filter( ( x ) => x !== r.id ) ) } ) ),
						el( 'td', null, r.image ? el( 'img', { src: r.image, alt: '', loading: 'lazy' } ) : el( Dot, { status: 'bad' } ) ),
						el( 'td', null, el( 'button', { type: 'button', className: 'pex-link', onClick: () => setOpen( r.id ) }, r.title || '#' + r.id ), ! r.image && el( 'small', null, t.noImage ) ),
						el( 'td', null, r.price !== null ? money( r.price, r.currency ) : el( 'span', { className: 'pex-verdict' }, el( Dot, { status: 'bad' } ), el( 'span', null, r.raw ? t.badPrice.replace( '%s', r.raw ) : t.noPrice ) ) ),
						el( 'td', null, states[ r.availability ] || t.stockSilent, r.chosen && el( 'small', { className: 'pex-by-hand' }, t.byHand ) ),
						el( 'td', null, el( Button, { variant: 'secondary', size: 'compact', onClick: () => setOpen( r.id ), 'aria-label': t.edit + ': ' + r.title }, t.edit ) )
					) ) )
				) ) : el( 'p', null, t.nothing )
			),
			open && el( Drawer, { ids: [ open ], onSaved: reload, onClose: () => setOpen( null ) } )
		);
	}

	const TABS = { overview: Overview, pages: Pages, google: GoogleTab, products: ProductsTab, images: ImagesTab, redirects: RedirectsTab, reports: ReportsTab, settings: SettingsTab, import: ImportTab, ...( conf.network && { sites: SitesTab } ) };

	function App() {
		const start = window.location.hash.slice( 1 );
		const [ goal, setGoal ] = useState( { tab: TABS[ start ] ? start : 'overview', key: 0 } );
		// Jumping from one screen to another remounts the tabs on the right one.
		const go = ( tab, issue ) => {
			window.history.replaceState( null, '', '#' + tab );
			setGoal( { tab, issue, key: goal.key + 1 } );
			window.scrollTo( 0, 0 );
		};
		return el( 'div', { className: 'pex-app' },
			el( 'header', { className: 'pex-top' },
				el( 'svg', { viewBox: '0 0 32 32', 'aria-hidden': true }, el( 'ellipse', { cx: 16, cy: 16, rx: 14.5, ry: 8, fill: 'none', stroke: 'currentColor', strokeWidth: 1.6, transform: 'rotate(-28 16 16)' } ), el( 'path', { d: 'M16 3 18.6 13.4 29 16 18.6 18.6 16 29 13.4 18.6 3 16 13.4 13.4z', fill: 'currentColor' } ) ),
				el( 'strong', null, 'PEX SEO' ), el( 'span', null, window.pexSeo.site )
			),
			el( TabPanel, {
				key: goal.key,
				className: 'pex-tabs',
				initialTabName: goal.tab,
				onSelect: ( name ) => window.history.replaceState( null, '', '#' + name ),
				tabs: Object.keys( TABS ).map( ( name ) => ( { name, title: name === 'google' ? 'Google' : t[ name ] } ) ),
			}, ( tab ) => el( Fragment, null,
				conflict && el( 'div', { className: 'pex-safe' }, el( Notice, { status: 'warning', isDismissible: false }, t.safe.replace( '%s', conflict ), ' ', el( Button, { variant: 'link', onClick: () => go( 'import' ) }, t.import ) ) ),
				tab.name === 'sites' ? el( SitesTab, { key: 'sites', go } )
					: tab.name === 'overview' ? el( Overview, { key: 'overview', go } )
					: tab.name === 'pages' ? el( Pages, { key: 'pages', start: goal.tab === 'pages' ? goal.issue : '' } )
					: el( 'div', { className: 'pex-body', key: tab.name }, el( TABS[ tab.name ] ) )
			) )
		);
	}
	createRoot( document.getElementById( 'pex-seo-app' ) ).render( el( App ) );
} )( window.wp );
