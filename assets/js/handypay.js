/**
 * HandyPay public-side bootstrap.
 * Looks for [handypay_pay] buttons and wires up the AJAX → redirect-to-checkout flow.
 */
(function () {
	'use strict';

	if (typeof window.HandypayConfig === 'undefined') {
		return;
	}

	var cfg = window.HandypayConfig;

	function setBusy(btn, busy) {
		if (busy) {
			btn.setAttribute('disabled', 'disabled');
			btn.classList.add('is-loading');
		} else {
			btn.removeAttribute('disabled');
			btn.classList.remove('is-loading');
		}
	}

	function showMessage(container, text, kind) {
		var msg = container.querySelector('.handypay-message');
		if (!msg) return;
		msg.textContent = text || '';
		msg.classList.remove('is-error', 'is-info');
		if (kind) msg.classList.add('is-' + kind);
	}

	function onClick(e) {
		var btn = e.currentTarget;
		var container = btn.closest('[data-handypay]');
		var token = btn.getAttribute('data-handypay-token');
		if (!token) return;

		e.preventDefault();
		setBusy(btn, true);
		showMessage(container, cfg.i18n.paying, 'info');

		var form = new FormData();
		form.append('action', 'handypay_create_session');
		form.append('nonce', cfg.nonce);
		form.append('token', token);

		fetch(cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: form,
		})
			.then(function (r) {
				return r.json().then(function (json) {
					return { ok: r.ok, json: json };
				});
			})
			.then(function (result) {
				if (!result.ok || !result.json || !result.json.success) {
					var msg = (result.json && result.json.data && result.json.data.message) || cfg.i18n.error;
					setBusy(btn, false);
					showMessage(container, msg, 'error');
					return;
				}
				var url = result.json.data && result.json.data.checkout_url;
				if (!url) {
					setBusy(btn, false);
					showMessage(container, cfg.i18n.error, 'error');
					return;
				}
				window.location.assign(url);
			})
			.catch(function () {
				setBusy(btn, false);
				showMessage(container, cfg.i18n.error, 'error');
			});
	}

	function init() {
		var buttons = document.querySelectorAll('[data-handypay] .handypay-button');
		Array.prototype.forEach.call(buttons, function (btn) {
			if (btn.__handypayWired) return;
			btn.__handypayWired = true;
			btn.addEventListener('click', onClick);
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
