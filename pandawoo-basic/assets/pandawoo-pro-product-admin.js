(function () {
	'use strict';

	function filterTariffs(scope) {
		var product = scope.querySelector('.pandawoo-license-product');
		var tariff = scope.querySelector('.pandawoo-license-tariff');
		if (!product || !tariff) return;
		Array.prototype.forEach.call(tariff.options, function (option, index) {
			if (!index) return;
			option.hidden = !product.value || option.dataset.product !== product.value;
			option.disabled = option.hidden;
		});
		if (tariff.selectedOptions.length && tariff.selectedOptions[0].disabled) tariff.value = '';
	}

	function updateScope(scope) {
		var type = scope.querySelector('.pandawoo-commerce-type');
		if (!type) return;
		var isBundle = type.value === 'bundle';
		var isLicensed = type.value === 'licensed';
		var billing = scope.querySelector('.pandawoo-billing-type');
		scope.querySelectorAll('[data-pandawoo-license-fields]').forEach(function (block) {
			block.hidden = !isLicensed;
			block.querySelectorAll('select,input').forEach(function (field) { field.disabled = !isLicensed; });
		});
		scope.querySelectorAll('[data-pandawoo-bundle-fields]').forEach(function (block) { block.hidden = !isBundle; });
		scope.querySelectorAll('[data-pandawoo-subscription-fields]').forEach(function (block) { block.hidden = !billing || billing.value === 'one_time'; });
		filterTariffs(scope);
	}

	function setProductTabVisible(root, tabClass, panelId, visible) {
		var tab = root.querySelector('.product_data_tabs .' + tabClass);
		var panel = document.getElementById(panelId);
		if (tab) tab.hidden = !visible;
		if (panel) panel.dataset.pandawooAvailable = visible ? 'yes' : 'no';
		if (!visible && tab && tab.classList.contains('active')) {
			var overview = root.querySelector('.product_data_tabs .pandawoo-overview-tab a');
			if (overview) overview.click();
		}
	}

	function updateProductTabs() {
		var root = document.getElementById('woocommerce-product-data');
		var overview = document.getElementById('pandawoo_overview_product_data');
		if (!root || !overview) return;
		var type = overview.querySelector('.pandawoo-commerce-type');
		var billing = overview.querySelector('.pandawoo-billing-type');
		setProductTabVisible(root, 'pandawoo-subscription-tab', 'pandawoo_subscription_product_data', !!billing && billing.value !== 'one_time');
		setProductTabVisible(root, 'pandawoo-license-tab', 'pandawoo_license_product_data', !!type && type.value === 'licensed');
		setProductTabVisible(root, 'pandawoo-bundle-tab', 'pandawoo_bundle_product_data', !!type && type.value === 'bundle');
	}

	document.addEventListener('change', function (event) {
		if (event.target.matches('.pandawoo-commerce-type,.pandawoo-license-product,.pandawoo-billing-type')) {
			var scope = event.target.closest('.woocommerce_options_panel,.woocommerce_variation');
			if (scope) updateScope(scope);
			updateProductTabs();
		}
	});

	document.addEventListener('click', function (event) {
		var add = event.target.closest('[data-pandawoo-add-bundle]');
		if (add) {
			var block = add.closest('[data-pandawoo-bundle-fields]');
			var template = block.querySelector('[data-pandawoo-bundle-template]');
			block.querySelector('[data-pandawoo-bundle-rows]').insertAdjacentHTML('beforeend', template.innerHTML);
			if(window.jQuery)window.jQuery(document.body).trigger('wc-enhanced-select-init');
			return;
		}
		var remove = event.target.closest('[data-pandawoo-remove-bundle]');
		if (remove) {
			var body = remove.closest('tbody');
			remove.closest('tr').remove();
			if (body && !body.children.length) { body.insertAdjacentHTML('beforeend', body.closest('[data-pandawoo-bundle-fields]').querySelector('template').innerHTML); if(window.jQuery)window.jQuery(document.body).trigger('wc-enhanced-select-init'); }
		}
	});

	var draggedBundleRow = null;
	document.addEventListener('dragstart', function (event) {
		var row = event.target.closest('[data-pandawoo-bundle-rows] tr');
		if (!row) return;
		draggedBundleRow = row;
		row.classList.add('is-dragging');
		event.dataTransfer.effectAllowed = 'move';
	});
	document.addEventListener('dragover', function (event) {
		var row = event.target.closest('[data-pandawoo-bundle-rows] tr');
		if (!row || !draggedBundleRow || row === draggedBundleRow) return;
		event.preventDefault();
		var rect = row.getBoundingClientRect();
		row.parentNode.insertBefore(draggedBundleRow, event.clientY < rect.top + rect.height / 2 ? row : row.nextSibling);
	});
	document.addEventListener('dragend', function () {
		if (draggedBundleRow) draggedBundleRow.classList.remove('is-dragging');
		draggedBundleRow = null;
	});

	function initialise(root) {
		(root || document).querySelectorAll('.woocommerce_options_panel,.woocommerce_variation').forEach(updateScope);
		updateProductTabs();
	}

	document.addEventListener('DOMContentLoaded', function () { initialise(document); });
	document.addEventListener('woocommerce_variations_loaded', function () { initialise(document); });
	if (window.jQuery) jQuery(document.body).on('woocommerce_variations_loaded woocommerce_variations_added', function () { initialise(document); });
}());
