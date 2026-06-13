/**
 * Public payment-link landing page logic.
 * Submits the form → AJAX → redirects to HandyPay checkout.
 */
(function () {
	'use strict';
	var cfg = window.HandypayLinkConfig;
	if (!cfg) return;

	var form = document.querySelector('[data-handypay-link-form]');
	if (!form) return;

	var btn     = form.querySelector('.handypay-button');
	var label   = form.querySelector('.handypay-button__label');
	var msg     = form.querySelector('.handypay-message');
	var origLbl = label ? label.textContent : '';

	function setBusy(busy) {
		if (!btn) return;
		btn.disabled = !!busy;
		btn.classList.toggle('is-loading', !!busy);
		if (label) label.textContent = busy ? cfg.i18n.paying : origLbl;
	}

	function showError(text) {
		if (!msg) return;
		msg.textContent = text || cfg.i18n.error;
		msg.classList.remove('is-info');
		msg.classList.add('is-error');
	}

	form.addEventListener('submit', function (e) {
		e.preventDefault();
		setBusy(true);
		if (msg) { msg.textContent = ''; msg.classList.remove('is-error', 'is-info'); }

		var body = new FormData();
		body.append('action', 'handypay_create_link_session');
		body.append('nonce', cfg.nonce);
		body.append('slug', cfg.slug);

		var emailInput = form.querySelector('input[name="email"]');
		if (emailInput) body.append('email', emailInput.value);

		fetch(cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body,
		})
			.then(function (r) {
				return r.json().then(function (json) { return { ok: r.ok, json: json }; });
			})
			.then(function (res) {
				if (!res.ok || !res.json || !res.json.success) {
					setBusy(false);
					showError(res.json && res.json.data && res.json.data.message);
					return;
				}
				var url = res.json.data && res.json.data.checkout_url;
				if (!url) { setBusy(false); showError(); return; }
				window.location.assign(url);
			})
			.catch(function () {
				setBusy(false);
				showError();
			});
	});
})();
