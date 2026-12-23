/* Block editor sidebar. */
( function ( wp ) {
	'use strict';
	const { createElement: el } = wp.element;
	const { useSelect, useDispatch } = wp.data;
	const { PluginSidebar, PluginSidebarMoreMenuItem } = wp.editor;
	const { Panel } = window.pexSeo;

	function Sidebar() {
		const { id, saved, value, content, name, excerpt } = useSelect( ( select ) => {
			const s = select( 'core/editor' );
			return {
				id: s.getCurrentPostId(),
				saved: ! s.isEditedPostNew(),
				value: s.getEditedPostAttribute( 'pex_seo' ) || {},
				content: s.getEditedPostContent(),
				name: s.getEditedPostAttribute( 'title' ),
				excerpt: s.getEditedPostAttribute( 'excerpt' ),
			};
		}, [] );
		const { editPost } = useDispatch( 'core/editor' );
		return el( wp.element.Fragment, null,
			el( PluginSidebarMoreMenuItem, { target: 'pex-seo', icon: 'chart-area' }, 'PEX SEO' ),
			el( PluginSidebar, { name: 'pex-seo', title: 'PEX SEO', icon: 'chart-area' },
				el( 'div', { style: { padding: 16 } }, el( Panel, {
					id: saved ? id : 0,
					value,
					onChange: ( next ) => editPost( { pex_seo: next } ),
					getDraft: () => ( { content, name, excerpt } ),
					contentKey: name + excerpt + content,
				} ) )
			)
		);
	}
	wp.plugins.registerPlugin( 'pex-seo', { render: Sidebar } );
} )( window.wp );
