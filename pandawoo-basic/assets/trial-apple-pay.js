/* Payment Plugins supplies the Apple Pay sheet for the active checkout. */
window.wcStripe.actions.addFilter('express_click_data', function (details, gateway, event) {
	if (event.expressPaymentType !== 'applePay') return details;
	var terms = document.querySelector('[data-pandawoo-apple-trial]');
	if (!terms) return details;
	var schedule = JSON.parse(terms.dataset.pandawooAppleTrial);
	var firstCharge = new Date(schedule.firstCharge);
	details.applePay = {
		recurringPaymentRequest: {
			paymentDescription: schedule.product,
			managementURL: schedule.manage,
			regularBilling: {
				label: schedule.product,
				amount: schedule.amount,
				recurringPaymentStartDate: firstCharge,
				recurringPaymentIntervalUnit: 'year',
				recurringPaymentIntervalCount: 1
			},
			trialBilling: {
				label: schedule.trialLabel,
				amount: 0,
				recurringPaymentEndDate: firstCharge
			}
		}
	};
	return details;
});
