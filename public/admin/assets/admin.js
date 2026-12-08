/* TST MCP License Admin: confirmations, custom site limit field, copy key. No inline JS (CSP). */
(function () {
	'use strict';

	// <button data-confirm="..."> asks before submitting its form.
	document.addEventListener('click', function (event) {
		var el = event.target.closest('[data-confirm]');
		if (el && !window.confirm(el.getAttribute('data-confirm'))) {
			event.preventDefault();
		}
	});

	// Show the site limit field only for the custom plan.
	document.querySelectorAll('[data-plan-form]').forEach(function (form) {
		var plan = form.querySelector('[data-plan]');
		var box = form.querySelector('[data-custom-limit]');
		if (!plan || !box) { return; }
		var input = box.querySelector('input');
		var sync = function () {
			var custom = plan.value === 'custom';
			box.hidden = !custom;
			input.required = custom;
		};
		plan.addEventListener('change', sync);
		sync();
	});

	// Choosing a custom date selects the "custom" expiry option.
	document.querySelectorAll('input[name="expiry_date"]').forEach(function (date) {
		date.addEventListener('focus', function () {
			var radio = date.closest('label') && date.closest('label').querySelector('input[type=radio]');
			if (radio) { radio.checked = true; }
		});
	});

	// Copy license key.
	document.querySelectorAll('[data-copy]').forEach(function (btn) {
		btn.addEventListener('click', function () {
			if (!navigator.clipboard) { return; }
			navigator.clipboard.writeText(btn.getAttribute('data-copy')).then(function () {
				var old = btn.textContent;
				btn.textContent = 'Copied';
				setTimeout(function () { btn.textContent = old; }, 1500);
			});
		});
	});
})();
