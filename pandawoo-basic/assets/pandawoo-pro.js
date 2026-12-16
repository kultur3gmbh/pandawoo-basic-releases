(function () {
	'use strict';

	function config(key, fallback) {
		return window.PANDAWOO_PRO && window.PANDAWOO_PRO[key] ? window.PANDAWOO_PRO[key] : fallback;
	}

	function usableColor(value) {
		return value && value !== 'transparent' && !/^rgba\([^)]*,\s*0\s*\)$/.test(value);
	}

	function buttonInk(background) {
		var rgb = background.match(/^rgb[a]?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/);
		if (!rgb) return null;
		var linear = rgb.slice(1).map(function (value) {
			var channel = Number(value) / 255;
			return channel <= 0.04045 ? channel / 12.92 : Math.pow((channel + 0.055) / 1.055, 2.4);
		});
		var luminance = linear[0] * 0.2126 + linear[1] * 0.7152 + linear[2] * 0.0722;
		return luminance > 0.179 ? '#000' : '#fff';
	}

	function inheritThemeTokens() {
		if (!document.body || !document.body.classList.contains('pandawoo-pro-theme')) return;
		var probe = document.createElement('button');
		probe.type = 'button';
		probe.className = 'button alt pandawoo-pro-theme-probe';
		probe.setAttribute('aria-hidden', 'true');
		probe.tabIndex = -1;
		document.body.appendChild(probe);
		var button = window.getComputedStyle(probe);
		var body = window.getComputedStyle(document.body);
		var target = document.body.style;
		if (usableColor(button.backgroundColor)) target.setProperty('--contactpanda-commerce-accent', button.backgroundColor);
		var ink = usableColor(button.backgroundColor) && buttonInk(button.backgroundColor);
		if (ink) target.setProperty('--contactpanda-commerce-accent-contrast', ink);
		if (usableColor(body.color)) target.setProperty('--contactpanda-commerce-text', body.color);
		if (usableColor(body.backgroundColor)) target.setProperty('--contactpanda-commerce-surface', body.backgroundColor);
		if (usableColor(button.borderColor)) target.setProperty('--contactpanda-commerce-border', button.borderColor);
		probe.remove();
	}

	function quantityControl(quantity, action) {
		var classSelector = action === 'minus' ? '.minus, [data-quantity="minus"]' : '.plus, [data-quantity="plus"]';
		var generatedClass = 'contactpanda-quantity-' + action;
		var control = Array.prototype.find.call(quantity.querySelectorAll(classSelector), function (candidate) {
			return !candidate.classList.contains(generatedClass);
		});
		if (control) return control;
		var words = action === 'minus' ? /decrease|decrement|reduce|weniger|minus/i : /increase|increment|add|mehr|plus/i;
		var symbol = action === 'minus' ? /^[-−–—]$/ : /^\+$/;
		return Array.prototype.find.call(quantity.querySelectorAll('button, input[type="button"], a'), function (candidate) {
			if (candidate.classList.contains(generatedClass)) return false;
			var label = [candidate.getAttribute('aria-label'), candidate.getAttribute('title'), candidate.getAttribute('name'), candidate.getAttribute('data-action')].filter(Boolean).join(' ');
			var visible = String(candidate.value || candidate.textContent || '').trim();
			return words.test(label) || symbol.test(visible);
		}) || null;
	}

	function enhanceQuantities(root) {
		(root || document).querySelectorAll('.quantity').forEach(function (quantity) {
			var input = quantity.querySelector('input.qty');
			if (!input || input.type === 'hidden') return;
			quantity.dataset.contactpandaReady = '1';
			['minus', 'plus'].forEach(function (action) {
				var generated = quantity.querySelector('.contactpanda-quantity-' + action);
				var nativeControl = quantityControl(quantity, action);
				if (nativeControl) {
					nativeControl.classList.add('contactpanda-quantity-' + action);
					nativeControl.setAttribute('aria-label', config(action === 'minus' ? 'decrease' : 'increase', action));
				}
				if (nativeControl && generated) {
					if (generated !== nativeControl) generated.remove();
					return;
				}
				if (nativeControl || generated) return;
				var button = document.createElement('button');
				button.type = 'button';
				button.className = 'contactpanda-quantity-' + action;
				var symbol = document.createElement('span');
				symbol.setAttribute('aria-hidden', 'true');
				symbol.textContent = action === 'minus' ? '−' : '+';
				button.appendChild(symbol);
				button.setAttribute('aria-label', config(action === 'minus' ? 'decrease' : 'increase', action));
				button.addEventListener('click', function () {
					var step = parseFloat(input.step) || 1;
					var min = input.min === '' ? 0 : parseFloat(input.min);
					var max = input.max === '' ? Infinity : parseFloat(input.max);
					var value = parseFloat(input.value) || 0;
					input.value = String(Math.min(max, Math.max(min, value + (action === 'minus' ? -step : step))));
					input.dispatchEvent(new Event('change', { bubbles: true }));
				});
				quantity.insertBefore(button, action === 'minus' ? input : input.nextSibling);
			});
		});
	}

	function fieldIsValid(field) {
		if (!field || field.disabled || field.offsetParent === null) return true;
		if (field.type === 'checkbox' || field.type === 'radio') return !field.required || field.checked;
		return !field.required && !field.closest('.validate-required') || String(field.value || '').trim() !== '';
	}

	function validateSection(section) {
		var invalid = null;
		var notice = section.querySelector('.contactpanda-section-error');
		section.querySelectorAll('input, select, textarea').forEach(function (field) {
			if (!invalid && !fieldIsValid(field)) invalid = field;
		});
		section.classList.toggle('contactpanda-section-invalid', !!invalid);
		if (!invalid && notice) notice.remove();
		if (invalid) {
			if (!notice) {
				notice = document.createElement('p');
				notice.className = 'contactpanda-section-error';
				notice.setAttribute('role', 'alert');
				var nav = section.querySelector('.pandawoo-pro-step-nav');
				section.insertBefore(notice, nav || null);
			}
			notice.textContent = config('required', 'Please complete the required fields in this section.');
			invalid.setAttribute('aria-invalid', 'true');
			invalid.focus();
		}
		return !invalid;
	}

	function sectionHeader(section, title, index) {
		var header = document.createElement('button');
		header.type = 'button';
		header.className = 'pandawoo-pro-section-header';
		header.innerHTML = '<span class="contactpanda-section-number">' + (index + 1) + '</span><strong></strong><span class="contactpanda-section-edit">' + config('edit', 'Edit') + '</span>';
		header.querySelector('strong').textContent = title;
		section.insertBefore(header, section.firstChild);
		return header;
	}

	function addContinue(form, section, nav, advance) {
		var next = document.createElement('button');
		next.type = 'button';
		next.className = 'button alt contactpanda-step-next';
		next.textContent = config('next', 'Continue');
		next.addEventListener('click', function () {
			if (!validateSection(section)) return;
			if (form.contactpandaSyncBilling) form.contactpandaSyncBilling();
			advance();
		});
		nav.appendChild(next);
	}

	function setupAccordion(form, sections, withContinue) {
		sections.forEach(function (item, index) {
			var header = sectionHeader(item.node, item.title, index);
			item.node.classList.add('pandawoo-pro-section');
			if (index > 0) item.node.classList.add('is-collapsed');
			header.setAttribute('aria-expanded', index === 0 ? 'true' : 'false');
			if (withContinue && index < sections.length - 1) {
				var nav = document.createElement('div');
				nav.className = 'pandawoo-pro-step-nav';
				addContinue(form, item.node, nav, function () {
					var target = sections[index + 1].node.querySelector('.pandawoo-pro-section-header');
					target.click();
					target.focus();
				});
				item.node.appendChild(nav);
			}
			header.addEventListener('click', function () {
				var opening = item.node.classList.contains('is-collapsed');
				sections.forEach(function (other) {
					other.node.classList.add('is-collapsed');
					var otherHeader = other.node.querySelector('.pandawoo-pro-section-header');
					if (otherHeader) otherHeader.setAttribute('aria-expanded', 'false');
				});
				if (opening) {
					item.node.classList.remove('is-collapsed');
					header.setAttribute('aria-expanded', 'true');
				}
			});
		});
	}

	function organizePayment(stage) {
		if (!stage) return;
		var payment = stage.querySelector('#payment');
		if (!payment) return;
		payment.classList.add('pandawoo-pro-payment');
		payment.querySelectorAll('ul.payment_methods > li').forEach(function (method) {
			method.classList.add('pandawoo-pro-payment-method');
			var radio = method.querySelector('input[type="radio"]');
			method.classList.toggle('is-selected', !!(radio && radio.checked));
			if (radio && !radio.dataset.pandawooPaymentReady) {
				radio.dataset.pandawooPaymentReady = '1';
				radio.addEventListener('change', function () {
					payment.querySelectorAll('.pandawoo-pro-payment-method').forEach(function (item) {
						var itemRadio = item.querySelector('input[type="radio"]');
						item.classList.toggle('is-selected', !!(itemRadio && itemRadio.checked));
					});
				});
			}
		});
		var placeOrder = payment.querySelector('.place-order');
		if (placeOrder) placeOrder.classList.add('pandawoo-pro-confirmation');
	}

	function setupSteps(form, sections) {
		var progress = document.createElement('div');
		progress.className = 'pandawoo-pro-progress';
		progress.setAttribute('aria-live', 'polite');
		form.insertBefore(progress, form.firstChild);
		var current = 0;
		var total = sections.length;

		function show(index, shouldScroll) {
			current = Math.max(0, Math.min(total - 1, index));
			sections.forEach(function (item, itemIndex) {
				item.node.hidden = itemIndex !== current;
			});
			form.dataset.contactpandaStep = String(current + 1);
			form.classList.toggle('contactpanda-final-step', current === total - 1);
			progress.innerHTML = '<strong>' + config('step', 'Step') + ' ' + (current + 1) + ' ' + config('of', 'of') + ' ' + total + '</strong><span><i style="width:' + (((current + 1) / total) * 100) + '%"></i></span>';
			if (shouldScroll) sections[current].node.scrollIntoView({ block: 'start', behavior: 'smooth' });
		}

		sections.forEach(function (item, index) {
			item.node.classList.add('pandawoo-pro-section', 'pandawoo-pro-step');
			sectionHeader(item.node, item.title, index);
			var nav = document.createElement('div');
			nav.className = 'pandawoo-pro-step-nav';
			if (index > 0) {
				var back = document.createElement('button');
				back.type = 'button';
				back.className = 'button contactpanda-step-back';
				back.textContent = config('back', 'Back');
				back.addEventListener('click', function () { show(index - 1, true); });
				nav.appendChild(back);
			}
			if (index < total - 1) {
				addContinue(form, item.node, nav, function () { show(index + 1, true); });
			}
			item.node.appendChild(nav);
		});
		show(0, false);
	}

	function updateMiniSummary(form) {
		var total = form.querySelector('#order_review .order-total .amount, #order_review .order-total .woocommerce-Price-amount');
		var output = form.querySelector('.contactpanda-mini-cart-total');
		if (output) output.textContent = total ? total.textContent.trim() : '';
	}

	function setupMiniSummary(form) {
		var heading = form.querySelector('#order_review_heading');
		if (!heading || heading.dataset.contactpandaReady) return;
		heading.dataset.contactpandaReady = '1';
		var total = document.createElement('span');
		total.className = 'contactpanda-mini-cart-total';
		var toggle = document.createElement('button');
		toggle.type = 'button';
		toggle.className = 'contactpanda-mini-cart-toggle';
		toggle.setAttribute('aria-expanded', 'false');
		toggle.setAttribute('aria-label', config('toggleSummary', 'Show or hide order summary'));
		toggle.textContent = '⌄';
		heading.appendChild(total);
		heading.appendChild(toggle);
		toggle.addEventListener('click', function () {
			var open = form.classList.toggle('contactpanda-summary-open');
			toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
			toggle.textContent = open ? '⌃' : '⌄';
		});
		updateMiniSummary(form);
	}

	function setupOrderSummary(form, heading, orderReview) {
		var summary = form.querySelector('.pandawoo-pro-summary');
		if (!summary) {
			summary = document.createElement('aside');
			summary.className = 'pandawoo-pro-summary';
			form.appendChild(summary);
		}
		if (heading.parentNode !== summary) summary.appendChild(heading);
		if (orderReview.parentNode !== summary) summary.appendChild(orderReview);
		return summary;
	}

	function placePayment(form) {
		var stage = form.querySelector('.pandawoo-pro-payment-stage');
		var orderReview = form.querySelector('#order_review');
		if (!stage || !orderReview) return;
		Array.prototype.slice.call(orderReview.children).forEach(function (child) {
			if (child.matches('#order_review_heading, .woocommerce-checkout-review-order-table, table.shop_table')) return;
			stage.appendChild(child);
		});
		var payment = form.querySelector('#payment');
		if (payment && payment.parentNode !== stage) stage.appendChild(payment);
		organizePayment(stage);
	}

	function contactSection(form, billing) {
		var section = document.createElement('section');
		section.className = 'pandawoo-pro-contact';
		if (String(config('isLoggedIn', '0')) !== '1' && config('loginUrl', '') && !document.querySelector('.woocommerce-form-login-toggle, form.woocommerce-form-login')) {
			var login = document.createElement('p');
			login.className = 'pandawoo-pro-login';
			login.appendChild(document.createTextNode(config('loginQuestion', 'Already a customer?') + ' '));
			var link = document.createElement('a');
			link.href = config('loginUrl', '');
			link.textContent = config('logIn', 'Log in');
			login.appendChild(link);
			var guest = document.createElement('small');
			guest.textContent = config('continueGuest', 'Continue as a guest or create an account during checkout.');
			login.appendChild(guest);
			section.appendChild(login);
		}
		['#billing_email_field', '#billing_phone_field'].forEach(function (selector) {
			var field = billing.querySelector(selector);
			if (field) section.appendChild(field);
		});
		var account = billing.querySelector('.woocommerce-account-fields') || form.querySelector('.woocommerce-account-fields');
		if (account) section.appendChild(account);
		return section;
	}

	function setupBillingAddressMatch(form, billing) {
		if (billing.querySelector('.contactpanda-billing-match')) return;
		var shippingFields = ['first_name', 'last_name', 'company', 'country', 'address_1', 'address_2', 'postcode', 'city', 'state'];
		var meaningfulFields = ['first_name', 'last_name', 'company', 'address_1', 'address_2', 'postcode', 'city'];
		var shippingHasAddress = meaningfulFields.some(function (key) {
			var field = form.querySelector('[name="shipping_' + key + '"]');
			return field && String(field.value || '').trim() !== '';
		});
		var billingHasAddress = meaningfulFields.some(function (key) {
			var field = form.querySelector('[name="billing_' + key + '"]');
			return field && String(field.value || '').trim() !== '';
		});
		if (!shippingHasAddress && billingHasAddress) {
			shippingFields.forEach(function (key) {
				var shipping = form.querySelector('[name="shipping_' + key + '"]');
				var billingField = form.querySelector('[name="billing_' + key + '"]');
				if (shipping && billingField) shipping.value = billingField.value;
			});
		}
		var same = shippingFields.every(function (key) {
			var shipping = form.querySelector('[name="shipping_' + key + '"]');
			var billingField = form.querySelector('[name="billing_' + key + '"]');
			return !shipping || !billingField || !shipping.value || !billingField.value || String(shipping.value) === String(billingField.value);
		});
		var label = document.createElement('label');
		label.className = 'contactpanda-billing-match';
		var checkbox = document.createElement('input');
		checkbox.type = 'checkbox';
		checkbox.checked = same;
		label.appendChild(checkbox);
		label.appendChild(document.createTextNode(' ' + config('sameBilling', 'Billing address is the same as shipping address')));
		billing.insertBefore(label, billing.firstChild);
		function sync() {
			if (!checkbox.checked) return;
			shippingFields.forEach(function (key) {
				var shipping = form.querySelector('[name="shipping_' + key + '"]');
				var billingField = form.querySelector('[name="billing_' + key + '"]');
				if (shipping && billingField) billingField.value = shipping.value;
			});
		}
		function update() {
			billing.classList.toggle('contactpanda-billing-is-shipping', checkbox.checked);
			sync();
		}
		checkbox.addEventListener('change', update);
		form.addEventListener('input', function (event) { if (checkbox.checked && event.target.name && event.target.name.indexOf('shipping_') === 0) sync(); });
		form.addEventListener('change', function (event) { if (checkbox.checked && event.target.name && event.target.name.indexOf('shipping_') === 0) sync(); });
		form.addEventListener('submit', sync);
		form.contactpandaSyncBilling = sync;
		update();
	}

	function placeShippingMethods(form) {
		var shipping = form.querySelector('#customer_details .col-2');
		if (!shipping) return;
		var methods = form.querySelector('#order_review #shipping_method') || form.querySelector('#shipping_method');
		var target = shipping.querySelector('.contactpanda-shipping-methods');
		if (!target) {
			target = document.createElement('div');
			target.className = 'contactpanda-shipping-methods';
			var title = document.createElement('strong');
			title.textContent = config('shippingMethod', 'Shipping method');
			target.appendChild(title);
			shipping.appendChild(target);
		}
		if (!methods) {
			target.hidden = true;
			return;
		}
		target.hidden = false;
		if (methods.parentNode !== target) {
			var previous = target.querySelector('#shipping_method');
			if (previous && previous !== methods) previous.remove();
			var source = methods.parentNode;
			target.appendChild(methods);
			var checked = methods.querySelector('input:checked');
			var selectedLabel = checked && checked.closest('li') ? checked.closest('li').querySelector('label') : null;
			if (source && selectedLabel) {
				var summary = document.createElement('span');
				summary.className = 'contactpanda-shipping-method-summary';
				summary.textContent = selectedLabel.textContent.trim();
				source.appendChild(summary);
			}
		}
	}

	function setupCart() {
		var shell = document.querySelector('.contactpanda-cart-shell');
		if (!shell) return;
		var form = shell.querySelector('.woocommerce-cart-form');
		var crossSells = shell.querySelector('.cart-collaterals .cross-sells');
		if (form && crossSells) form.insertAdjacentElement('afterend', crossSells);
		var couponInputs = Array.prototype.slice.call(shell.querySelectorAll('input[type="text"], input:not([type])')).filter(function (input) {
			var signature = [input.name, input.id, input.placeholder, input.getAttribute('aria-label')].filter(Boolean).join(' ');
			return /coupon|voucher|gift.?card|gutschein|geschenk/i.test(signature);
		});
		var coupons = couponInputs.map(function (input) {
			var container = input.closest('.coupon, .woocommerce-form-coupon, .wc_gc_giftcard_form, [class*="gift-card"], [class*="giftcard"], [class*="voucher"], [class*="coupon"]') || input.parentElement;
			var button = container && (container.querySelector('button[name="apply_coupon"], input[name="apply_coupon"]') || Array.prototype.find.call(container.querySelectorAll('button, input[type="submit"]'), function (candidate) {
				return /apply|einlösen|anwenden|redeem/i.test(String(candidate.value || candidate.textContent || candidate.getAttribute('aria-label') || ''));
			}));
			return button ? { input: input, button: button, container: container } : null;
		}).filter(Boolean);
		var totals = shell.querySelector('.cart_totals');
		coupons.forEach(function (source) {
			if (source.container) source.container.classList.add('contactpanda-coupon-source');
			var wrapper = source.container && source.container.closest('.shipping-coupon, .fusion-woo-cart_coupons, .fusion-woo-cart-coupons, .avada-cart-coupons, .woocommerce-cart-coupon');
			if (wrapper && wrapper !== form && wrapper !== totals) wrapper.classList.add('contactpanda-coupon-source-wrapper');
		});
		shell.querySelectorAll('th.product-subtotal, .cart_totals tr.cart-subtotal th').forEach(function (heading) { heading.textContent = config('sum', 'Sum'); });
		if (coupons.length && totals && !totals.querySelector('.contactpanda-cart-coupon')) {
			var couponPanel = document.createElement('div');
			couponPanel.className = 'contactpanda-cart-coupon';
			var couponToggle = document.createElement('button');
			couponToggle.type = 'button';
			couponToggle.className = 'contactpanda-coupon-toggle';
			couponToggle.textContent = '+ ' + config('coupon', 'Add coupon code');
			couponToggle.setAttribute('aria-expanded', 'false');
			var couponFields = document.createElement('div');
			couponFields.className = 'contactpanda-cart-coupon-fields';
			couponFields.hidden = true;
			var sourceSelect = null;
			if (coupons.length > 1) {
				sourceSelect = document.createElement('select');
				sourceSelect.setAttribute('aria-label', config('couponType', 'Voucher type'));
				coupons.forEach(function (source, index) {
					var option = document.createElement('option');
					option.value = String(index);
					option.textContent = source.input.placeholder || source.input.getAttribute('aria-label') || (index === 0 ? config('coupon', 'Add coupon code') : config('giftVoucher', 'Add gift voucher'));
					sourceSelect.appendChild(option);
				});
				couponFields.appendChild(sourceSelect);
			}
			var input = document.createElement('input');
			input.type = 'text';
			input.placeholder = config('coupon', 'Add coupon code');
			input.setAttribute('aria-label', config('coupon', 'Add coupon code'));
			var apply = document.createElement('button');
			apply.type = 'button';
			apply.className = 'button';
			apply.textContent = config('applyCoupon', 'Apply coupon');
			couponFields.appendChild(input);
			couponFields.appendChild(apply);
			couponPanel.appendChild(couponToggle);
			couponPanel.appendChild(couponFields);
			var totalsTable = totals.querySelector('table');
			totals.insertBefore(couponPanel, totalsTable || totals.firstChild);
			couponToggle.addEventListener('click', function () {
				couponFields.hidden = !couponFields.hidden;
				couponToggle.setAttribute('aria-expanded', couponFields.hidden ? 'false' : 'true');
				couponToggle.textContent = (couponFields.hidden ? '+ ' : '− ') + config(couponFields.hidden ? 'coupon' : 'closeCoupon', couponFields.hidden ? 'Add coupon code' : 'Hide coupon code');
				if (!couponFields.hidden) input.focus();
			});
			apply.addEventListener('click', function () {
				var source = coupons[sourceSelect ? parseInt(sourceSelect.value, 10) || 0 : 0];
				if (!source || !input.value.trim()) return;
				source.input.value = input.value.trim();
				source.input.dispatchEvent(new Event('change', { bubbles: true }));
				source.button.click();
			});
		}
	}

	function collapseOptionalFields(form) {
		[
			['#billing_company_field, #shipping_company_field', 'addCompany', 'Add company name'],
			['#billing_address_2_field, #shipping_address_2_field', 'addAddress2', 'Add address details'],
			['#order_comments_field', 'addNotes', 'Add order notes']
		].forEach(function (definition) {
			form.querySelectorAll(definition[0]).forEach(function (row) {
				if (row.dataset.contactpandaOptional) return;
				var input = row.querySelector('input, textarea');
				if (!input || String(input.value || '').trim() !== '') return;
				row.dataset.contactpandaOptional = '1';
				row.hidden = true;
				var toggle = document.createElement('button');
				toggle.type = 'button';
				toggle.className = 'contactpanda-optional-toggle';
				toggle.textContent = '+ ' + config(definition[1], definition[2]);
				row.parentNode.insertBefore(toggle, row);
				toggle.addEventListener('click', function () {
					row.hidden = false;
					toggle.remove();
					input.focus();
				});
			});
		});
	}

	function setupCheckout() {
		var form = document.querySelector('.pandawoo-pro-shell form.checkout');
		if (!form || form.dataset.contactpandaReady) return;
		var customerDetails = form.querySelector('#customer_details');
		var billing = form.querySelector('#customer_details .col-1');
		var shipping = form.querySelector('#customer_details .col-2');
		var orderHeading = form.querySelector('#order_review_heading');
		var orderReview = form.querySelector('#order_review');
		if (!billing || !shipping || !orderHeading || !orderReview) return;
		form.dataset.contactpandaReady = '1';
		orderHeading.textContent = config('orderSummary', 'Order summary');
		setupMiniSummary(form);
		setupOrderSummary(form, orderHeading, orderReview);
		var needsShipping = String(config('needsShipping', '0')) === '1';
		var shipCheckbox = form.querySelector('#ship-to-different-address-checkbox');
		if (needsShipping && shipCheckbox && !shipCheckbox.checked) {
			shipCheckbox.checked = true;
			shipCheckbox.dispatchEvent(new Event('change', { bubbles: true }));
		}
		var contact = contactSection(form, billing);
		var paymentStage = document.createElement('section');
		paymentStage.className = 'pandawoo-pro-payment-stage';
		paymentStage.setAttribute('aria-label', config('payment', 'Payment method'));
		customerDetails.insertBefore(contact, customerDetails.firstChild);
		if (needsShipping) {
			shipping.classList.add('pandawoo-pro-required-section');
			customerDetails.appendChild(shipping);
		} else {
			shipping.hidden = true;
		}
		customerDetails.appendChild(billing);
		customerDetails.appendChild(paymentStage);
		placePayment(form);
		if (needsShipping) {
			placeShippingMethods(form);
			setupBillingAddressMatch(form, billing);
		}
		// Avada delegates these links to body and targets #order_review after
		// payment has already moved into our own section. Keep its theme assets.
		var shell = form.closest('.pandawoo-pro-shell');
		var avadaNav = shell.querySelectorAll('.woocommerce-checkout-nav, a.continue-checkout[data-name]');
		if (avadaNav.length && !needsShipping) {
			// Avada previously exposed the notes via a separate shipping step.
			var notes = shipping.querySelector('.woocommerce-additional-fields');
			if (notes) billing.appendChild(notes);
		}
		collapseOptionalFields(form);
		var sections = [{ node: contact, title: config('contact', 'Contact') }];
		if (needsShipping) sections.push({ node: shipping, title: config('shipping', 'Shipping address and shipping method') });
		sections.push({ node: billing, title: config('billing', 'Billing address') });
		sections.push({ node: paymentStage, title: config('payment', 'Payment method') });
		if (config('flow', 'accordion') === 'steps') setupSteps(form, sections);
		else setupAccordion(form, sections, avadaNav.length > 0);
		if (shell.querySelector('a.continue-checkout.fusion-button[data-name]')) {
			form.querySelectorAll('.contactpanda-step-next').forEach(function (button) {
				button.classList.add('fusion-button', 'button-default', 'fusion-button-default-size');
			});
		}
		avadaNav.forEach(function (control) { control.remove(); });
	}

	function init() {
		inheritThemeTokens();
		enhanceQuantities(document);
		setupCart();
		setupCheckout();
		if (window.MutationObserver && document.body) {
			var quantityObserver = new MutationObserver(function (records) {
				var quantityChanged = records.some(function (record) {
					return record.target.closest && record.target.closest('.quantity') || Array.prototype.some.call(record.addedNodes, function (node) {
						return node.nodeType === 1 && (node.matches('.quantity, .quantity *') || node.querySelector('.quantity'));
					});
				});
				if (quantityChanged) enhanceQuantities(document);
			});
			quantityObserver.observe(document.body, { childList: true, subtree: true });
		}
	}

	document.addEventListener('DOMContentLoaded', init);
	document.body && document.body.addEventListener('updated_cart_totals', function () { enhanceQuantities(document); });
	if (window.jQuery) {
		window.jQuery(document.body).on('added_to_cart', function (event, fragments, cartHash, button) {
			if (!button || !button.length) return;
			var wrapper = button[0].closest('[data-pandawoo-product-id]');
			if (!wrapper) return;
			var count = wrapper.querySelector('.pandawoo-loop-cart-count');
			if (!count) return;
			count.hidden = false;
			if (!fragments || !Object.keys(fragments).some(function (key) { return key.indexOf('data-pandawoo-cart-count') >= 0; })) count.textContent = String((parseInt(count.textContent, 10) || 0) + 1);
		});
		window.jQuery(document.body).on('updated_cart_totals wc_fragments_refreshed', function () { enhanceQuantities(document); setupCart(); });
		window.jQuery(document.body).on('updated_checkout', function () {
			enhanceQuantities(document);
			var form = document.querySelector('.pandawoo-pro-shell form.checkout');
			if (!form) return;
			var heading = form.querySelector('#order_review_heading');
			var orderReview = form.querySelector('#order_review');
			if (heading && orderReview) setupOrderSummary(form, heading, orderReview);
			placePayment(form);
			placeShippingMethods(form);
			updateMiniSummary(form);
		});
	}
}());
