/* global taoBlockEditor */
(function () {
	const { route, label, help, policy } = taoBlockEditor;
	wp.apiFetch.use((options, next) => {
		if (options.path?.split('?')[0] !== route) {
			return next(options);
		}
		return next({
			...options,
			headers: { ...options.headers, 'X-TAO-Editor': '1' },
		});
	});

	const el = wp.element.createElement;
	wp.plugins.registerPlugin('tao-scheduled-update', {
		render: () =>
			el(
				wp.editor.PluginPostStatusInfo,
				null,
				el(
					'div',
					null,
					el('strong', null, label),
					el('p', null, help),
					policy && el('p', null, policy)
				)
			),
	});
})();
