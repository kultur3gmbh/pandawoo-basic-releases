(() => {
	'use strict';

	function safeURL(value) {
		try {
			const url = new URL(value, document.baseURI);
			return ['http:', 'https:'].includes(url.protocol) ? url.href : '';
		} catch {
			return '';
		}
	}

	function suggestion(item) {
		const url = safeURL(item.url);
		if (!url) return null;

		const link = document.createElement('a');
		link.href = url;
		link.className = 'pwb-suggestion';

		const imageURL = item.image && safeURL(item.image);
		if (imageURL) {
			const image = document.createElement('img');
			image.src = imageURL;
			image.alt = '';
			link.append(image);
		}

		const content = document.createElement('div');
		const title = document.createElement('strong');
		title.textContent = item.title;
		content.append(title);
		[item.sku, item.categories].filter(Boolean).forEach((value) => {
			const meta = document.createElement('small');
			meta.textContent = value;
			content.append(meta);
		});
		if (item.price) {
			const price = document.createElement('div');
			// The endpoint returns WooCommerce price markup filtered through wp_kses_post.
			price.innerHTML = item.price;
			content.append(price);
		}

		link.append(content);
		return link;
	}

	function enableSuggestions(root, form) {
		const input = form.elements.pwb_term;
		const panel = form.querySelector('.pwb-suggestions');
		const status = form.querySelector('[data-pwb-suggestion-status]');
		let controller;
		let timer;

		function close() {
			clearTimeout(timer);
			controller?.abort();
			panel.hidden = true;
			panel.replaceChildren();
			status.textContent = '';
		}

		function update() {
			close();
			const term = input.value.trim();
			if (Array.from(term).length < Number(root.dataset.minChars)) return;

			timer = setTimeout(async () => {
				controller = new AbortController();
				const signal = controller.signal;
				const url = new URL(root.dataset.endpoint, document.baseURI);
				url.searchParams.set('scope', root.dataset.scope);
				url.searchParams.set('term', term);
				['category', 'min_price', 'max_price', 'in_stock'].forEach((key) => {
					const field = form.elements.namedItem('pwb_' + key);
					if (field && field.value && (field.type !== 'checkbox' || field.checked)) {
						url.searchParams.set(key, field.value);
					}
				});

				try {
					const response = await fetch(url, { signal, credentials: 'same-origin' });
					if (!response.ok) return;
					const results = await response.json();
					if (signal.aborted || !Array.isArray(results)) return;
					panel.replaceChildren(...results.map(suggestion).filter(Boolean));
					panel.hidden = !panel.childElementCount;
					status.textContent = panel.hidden ? '' : status.dataset.message;
				} catch {
					// Submitting the form remains available when suggestions cannot be loaded.
				}
			}, 250);
		}

		input.addEventListener('input', update);
		input.addEventListener('focus', update);
		form.addEventListener('submit', close);
		form.addEventListener('focusout', (event) => {
			if (!form.contains(event.relatedTarget)) close();
		});
		form.addEventListener('keydown', (event) => {
			if (panel.hidden || (event.target !== input && !panel.contains(event.target))) return;
			if (event.key === 'Escape') {
				event.preventDefault();
				if (event.target !== input) input.focus();
				close();
			}
			if (['ArrowDown', 'ArrowUp'].includes(event.key)) {
				const links = Array.from(panel.querySelectorAll('a'));
				const index = links.indexOf(event.target);
				const next = event.key === 'ArrowDown' ? Math.min(links.length - 1, index + 1) : index - 1;
				event.preventDefault();
				(links[next] || input).focus();
			}
		});
	}

	function enableDrawer(form) {
		const details = form.querySelector('.pwb-filter-drawer');
		if (!details || !window.HTMLDialogElement || typeof HTMLDialogElement.prototype.showModal !== 'function') return;

		const toggle = details.querySelector('summary');
		const dialog = document.createElement('dialog');
		const filters = details.querySelector('.pwb-filter-body');
		const close = filters.querySelector('.pwb-drawer-close');
		dialog.className = 'pwb-drawer-dialog';
		dialog.setAttribute('aria-label', toggle.textContent.trim());
		details.append(dialog);
		dialog.append(filters);
		close.hidden = false;
		toggle.setAttribute('aria-haspopup', 'dialog');
		toggle.addEventListener('click', (event) => {
			event.preventDefault();
			details.open = true;
			if (!dialog.open) dialog.showModal();
		});
		close.addEventListener('click', () => dialog.close());
		dialog.addEventListener('close', () => {
			details.open = false;
			toggle.focus();
		});
	}

	function enableMore(root) {
		const list = root.querySelector('[data-pwb-items]');
		const pager = root.querySelector('[data-pwb-pages]');
		const next = pager?.querySelector('[data-pwb-next]');
		if (!list || !next || root.dataset.pagination === 'normal') return;

		let pending = false;
		let observer;
		async function load() {
			if (pending || !next.isConnected) return;
			pending = true;
			observer?.unobserve(next);
			list.setAttribute('aria-busy', 'true');
			try {
				const response = await fetch(next.href, { credentials: 'same-origin' });
				if (!next.isConnected) return;
				if (!response.ok) throw new Error();
				const page = new DOMParser().parseFromString(await response.text(), 'text/html');
				const continuation = page.getElementById(root.id);
				const following = continuation?.querySelector('[data-pwb-next]');
				const items = continuation?.querySelector('[data-pwb-items]');
				if (!items?.children.length) throw new Error();
				const moveFocus = document.activeElement === next;
				const firstLink = items.querySelector('a');
				list.append(...Array.from(items.children));
				if (following) {
					next.href = following.getAttribute('href');
					observer?.observe(next);
				} else {
					next.remove();
				}
				if (moveFocus) firstLink?.focus();
			} catch {
				// The paginated page also works as a regular navigation.
				window.location.assign(next.href);
			} finally {
				list.removeAttribute('aria-busy');
				pending = false;
			}
		}

		next.addEventListener('click', (event) => {
			if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
			event.preventDefault();
			load();
		});
		if (root.dataset.pagination === 'infinite' && 'IntersectionObserver' in window) {
			observer = new IntersectionObserver((entries) => {
				if (entries.some((entry) => entry.isIntersecting)) load();
			}, { rootMargin: '100px' });
			observer.observe(next);
		}
	}

	function enableInstantFilters(root, form) {
		let request;
		form.addEventListener('submit', () => request?.abort());
		form.querySelector('.pwb-filter-body')?.addEventListener('change', async (event) => {
			if (!event.target.matches('select, input')) return;

			request?.abort();
			request = new AbortController();
			const signal = request.signal;
			const url = new URL(form.action, document.baseURI);
			url.search = new URLSearchParams(new FormData(form)).toString();
			const workspace = root.querySelector('.pwb-workspace');
			workspace.setAttribute('aria-busy', 'true');
			try {
				const response = await fetch(url, { signal, credentials: 'same-origin' });
				if (!response.ok) throw new Error();
				const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
				const results = doc.getElementById(root.id)?.querySelector('[data-pwb-results]');
				if (signal.aborted) return;
				if (!results) throw new Error();
				const current = workspace.querySelector('[data-pwb-results]');
				if (current) current.replaceWith(results);
				else workspace.append(results);
				history.replaceState(history.state, '', url.pathname + url.search + location.hash);
				enableMore(root);
			} catch {
				if (!signal.aborted) form.requestSubmit();
			} finally {
				if (!signal.aborted) workspace.removeAttribute('aria-busy');
			}
		});
	}

	function init() {
		document.querySelectorAll('[data-pwb-search]').forEach((root) => {
			const form = root.querySelector('form');
			if (root.dataset.live === '1') enableSuggestions(root, form);
			enableDrawer(form);
			enableMore(root);
			if (root.dataset.instant === '1') enableInstantFilters(root, form);
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init, { once: true });
	} else {
		init();
	}
})();
