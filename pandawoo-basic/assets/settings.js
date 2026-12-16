document.addEventListener('DOMContentLoaded', () => {
	document.querySelectorAll('[data-pwb-switch]').forEach((control) => {
		const input = control.querySelector('input');
		const button = control.querySelector('button');
		function sync() {
			button.setAttribute('aria-checked', String(input.checked));
			button.querySelector('[data-pwb-on]').hidden = !input.checked;
			button.querySelector('[data-pwb-off]').hidden = input.checked;
		}
		input.addEventListener('change', sync);
		button.addEventListener('click', () => input.click());
		input.hidden = true;
		button.hidden = false;
		sync();
	});

	const panel = document.querySelector('[data-pwb-custom-buttons]');
	if (!panel) return;

	const toggle = document.querySelector('input[name="pandawoo_basic_product_search[custom_buttons]"]');
	function updatePanel() {
		panel.hidden = !toggle.checked;
	}
	toggle.addEventListener('change', updatePanel);
	updatePanel();

	panel.querySelectorAll('[data-pwb-color]').forEach((input) => {
		window.ContactPandaAdminUI?.enhanceColorPicker(input);
	});
}, { once: true });
