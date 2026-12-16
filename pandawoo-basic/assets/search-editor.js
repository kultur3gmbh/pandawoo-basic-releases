document.addEventListener('DOMContentLoaded', () => {
	const editor = document.querySelector('[data-pwb-search-editor]');
	if (!editor) return;

	const form = editor.closest('form');
	const preview = editor.querySelector('[data-pwb-preview]');
	const list = preview.querySelector('[data-pwb-filter-order]');
	const results = preview.querySelector('.pwb-result-items');
	const drawer = preview.querySelector('.pwb-filter-drawer');
	const field = (name) => form.elements.namedItem('pandawoo_basic_product_search[' + name + ']');
	const items = () => Array.from(list.children);
	const choice = (name) => field(name).value;
	const checked = (name) => field(name).checked;

	function refresh() {
		const view = choice('view');
		preview.className = 'pwb-search pwb-view-' + view + ' pwb-layout-' + choice('layout') +
			' pwb-side-' + choice('sidebar_position');
		preview.classList.toggle('pwb-theme', checked('inherit_theme'));
		preview.classList.toggle('pwb-sticky', checked('sidebar_sticky'));
		preview.classList.toggle('pwb-custom-buttons', checked('custom_buttons'));
		preview.style.setProperty('--pwb-sidebar-width', choice('sidebar_width'));
		['button_bg', 'button_text', 'button_border', 'button_hover_bg', 'button_hover_text', 'button_radius'].forEach((key) => {
			preview.style.setProperty('--pwb-' + key.replaceAll('_', '-'), choice(key));
		});
		preview.querySelector('[data-preview-placeholder]').placeholder = choice('placeholder');
		results.className = 'pwb-result-items pwb-items-' + choice('result_layout');
		preview.querySelectorAll('[data-preview-field]').forEach((element) => {
			element.hidden = !checked(element.dataset.previewField);
		});
		preview.querySelectorAll('[data-pwb-page-nav]').forEach((element) => {
			element.hidden = element.dataset.pwbPageNav !== choice('pagination');
		});
		items().forEach((item) => {
			item.hidden = !checked('filter_' + item.dataset.pwbFilter);
			item.querySelectorAll('[data-preview-filter-view]').forEach((element) => {
				element.hidden = element.dataset.previewFilterView !== (view === 'buttons' ? 'buttons' : 'direct');
			});
		});
		drawer.hidden = items().every((item) => item.hidden);
		drawer.querySelector('summary').hidden = view !== 'drawer';
		if (view !== 'drawer' || drawer.dataset.view !== view) drawer.open = true;
		drawer.dataset.view = view;
		preview.querySelector('.pwb-apply').hidden = checked('instant');
	}

	function storeOrder() {
		field('filter_order').value = items().map((item) => item.dataset.pwbFilter).join(',');
	}

	form.addEventListener('input', refresh);
	form.addEventListener('change', refresh);
	form.addEventListener('keydown', (event) => {
		if (event.key === 'Enter' && event.target.closest('[data-pwb-preview] input')) event.preventDefault();
	});

	list.addEventListener('click', (event) => {
		const control = event.target.closest('[data-pwb-move]');
		if (!control) return;
		const item = control.closest('[data-pwb-filter]');
		const visible = items().filter((entry) => !entry.hidden);
		const offset = Number(control.dataset.pwbMove);
		const target = visible[visible.indexOf(item) + offset];
		if (!target) return;
		list.insertBefore(item, offset === -1 ? target : target.nextSibling);
		storeOrder();
		control.focus();
	});

	let indicator;
	window.PandaEditorUI.bindPointerDrag(editor, {
		source(target) {
			const handle = target.closest('[data-pwb-drag]');
			if (!handle) return null;
			return { element: handle, key: handle.dataset.pwbDrag || handle.closest('[data-pwb-filter]').dataset.pwbFilter };
		},
		target(x, y, source) {
			const inside = document.elementFromPoint(x, y);
			if (!inside?.closest('[data-pwb-preview]')) return null;
			const item = inside.closest('[data-pwb-filter]');
			if (!item || item.dataset.pwbFilter === source.key) return list.contains(inside) ? null : { item: null };
			const rect = item.getBoundingClientRect();
			const horizontal = getComputedStyle(list).gridTemplateColumns.split(' ').length > 1;
			return { item, after: horizontal ? x > rect.left + rect.width / 2 : y > rect.top + rect.height / 2 };
		},
		draw(target) {
			indicator?.classList.remove('pwb-drop-before', 'pwb-drop-after', 'pwb-drop-area');
			indicator = target ? target.item || preview : null;
			if (indicator) indicator.classList.add(target.item ? (target.after ? 'pwb-drop-after' : 'pwb-drop-before') : 'pwb-drop-area');
		},
		clear() { this.draw(null); },
		drop(source, target) {
			const item = items().find((entry) => entry.dataset.pwbFilter === source.key);
			const checkbox = field('filter_' + source.key);
			if (!checkbox.checked) checkbox.click();
			if (target.item) {
				list.insertBefore(item, target.after ? target.item.nextSibling : target.item);
			} else {
				list.append(item);
			}
			storeOrder();
		}
	});

	refresh();
}, { once: true });
