/**
 * The public page of a payment button: pick an amount where the customer
 * chooses, then ask the site for a checkout and go there.
 */
(function () {
	'use strict';
	var cfg = window.HandypayLinkConfig;
	var form = document.querySelector('[data-handypay-link-form]');
	if (!cfg || !form) return;

	var btn     = form.querySelector('.handypay-button');
	var label   = form.querySelector('.handypay-button__label');
	var msg     = form.querySelector('.handypay-message');
	var amount  = form.querySelector('input[name="amount"]');
	var email   = form.querySelector('input[name="email"]');
	var quick   = Array.prototype.slice.call(form.querySelectorAll('[data-handypay-amount]'));
	var origLbl = label.textContent;

	function setBusy(busy) {
		btn.disabled = !!busy;
		btn.classList.toggle('is-loading', !!busy);
		label.textContent = busy ? cfg.i18n.paying : origLbl;
	}

	function showMessage(text, field) {
		msg.textContent = text || '';
		msg.classList.toggle('is-error', !!text);
		[amount, email].forEach(function (el) {
			if (el) el.setAttribute('aria-invalid', field === el.name ? 'true' : 'false');
		});
		if (field && form.elements[field]) form.elements[field].focus();
	}

	function markQuick() {
		quick.forEach(function (b) {
			b.setAttribute('aria-pressed', b.getAttribute('data-handypay-amount') === amount.value ? 'true' : 'false');
		});
	}

	if (amount) {
		amount.addEventListener('input', markQuick);
		quick.forEach(function (b) {
			b.addEventListener('click', function () {
				amount.value = b.getAttribute('data-handypay-amount');
				markQuick();
				showMessage('');
			});
		});
	}

	form.addEventListener('submit', function (e) {
		e.preventDefault();
		setBusy(true);
		showMessage('');

		var body = new FormData();
		body.append('action', 'handypay_create_link_session');
		body.append('nonce', cfg.nonce);
		body.append('slug', cfg.slug);
		if (amount) body.append('amount', amount.value);
		if (email) body.append('email', email.value);

		fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json(); })
			.then(function (json) {
				var data = json.data || {};
				if (!json.success || !data.checkout_url) {
					setBusy(false);
					showMessage(data.message || cfg.i18n.error, data.field);
					return;
				}
				window.location.assign(data.checkout_url);
			})
			.catch(function () {
				setBusy(false);
				showMessage(cfg.i18n.error);
			});
	});

	// Coming back from checkout with the browser's back button.
	window.addEventListener('pageshow', function (e) { if (e.persisted) setBusy(false); });
})();
