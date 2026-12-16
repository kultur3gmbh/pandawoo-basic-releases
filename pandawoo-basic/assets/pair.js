(function () {
	'use strict';
	const match = /^#pair=([A-Za-z0-9]{48})$/.exec(window.location.hash);
	if (!match) return;
	const form = document.getElementById('pandawoo-web-pair');
	form.elements.code.value = match[1];
	form.querySelector('button').hidden = false;
	window.history.replaceState(null, '', window.location.pathname + window.location.search);
})();
