/**
 * HandyPay admin-side glue. Tiny on purpose.
 */
(function ($) {
	'use strict';

	// ── Live preview ────────────────────────────────────────────────────

	function previewHost() { return document.querySelector('[data-handypay-preview]'); }

	function applyPreviewVar(name, value) {
		var host = previewHost();
		if (!host) return;
		host.style.setProperty(name, value);
	}

	function setPreviewLabel(text) {
		var el = document.querySelector('[data-handypay-preview-label]');
		if (el && typeof text === 'string') el.textContent = text;
	}

	// Map a settings field name → the CSS var we update.
	var fieldToVar = {
		button_bg:           ['--handypay-bg',          'color'],
		button_text_color:   ['--handypay-text',        'color'],
		button_hover_bg:     ['--handypay-hover-bg',    'color'],
		button_radius:       ['--handypay-radius',      'px'],
		button_padding_y:    ['--handypay-padding-y',   'px'],
		button_padding_x:    ['--handypay-padding-x',   'px'],
		button_font_size:    ['--handypay-font-size',   'px'],
		button_font_weight:  ['--handypay-font-weight', 'plain'],
	};

	// The preview <link>/<style> are created here (the server no longer prints
	// inline <link>/<style> tags — WordPress.org requires assets be enqueued).
	function getPreviewFontLink() {
		var link = document.getElementById('handypay-preview-font-stylesheet');
		if (!link) {
			link = document.createElement('link');
			link.rel = 'stylesheet';
			link.id = 'handypay-preview-font-stylesheet';
			document.head.appendChild(link);
		}
		return link;
	}
	function getPreviewFontInline() {
		var inline = document.getElementById('handypay-preview-font-inline');
		if (!inline) {
			inline = document.createElement('style');
			inline.id = 'handypay-preview-font-inline';
			document.head.appendChild(inline);
		}
		return inline;
	}

	function applyFontChoice(id) {
		var map = window.HandypayFontMap || {};
		var entry = map[id];
		if (!entry) return;
		applyPreviewVar('--handypay-font-family', entry.family);

		// Swap (or clear) the Google stylesheet.
		getPreviewFontLink().href = entry.stylesheet || '';

		// Always re-emit the @font-face block for ALL custom uploaded fonts so
		// any "custom:*" selection works without page reload.
		getPreviewFontInline().textContent = window.HandypayCustomFontCss || '';
	}

	function updateFromInput(field, rawValue) {
		if (field === 'button_text') {
			setPreviewLabel(rawValue || 'Pay with HandyPay');
			return;
		}
		if (field === 'button_font_family') {
			applyFontChoice(String(rawValue || ''));
			return;
		}
		var spec = fieldToVar[field];
		if (!spec) return;
		var value = String(rawValue == null ? '' : rawValue);
		if (spec[1] === 'px')    value = parseInt(value, 10) + 'px';
		if (spec[1] === 'plain') value = String(parseInt(value, 10) || 600);
		applyPreviewVar(spec[0], value);
	}

	function wirePreview() {
		if (!previewHost()) return;

		// Load the initially-selected font into the preview (the server no longer
		// emits the font <link>/<style>; we create them on demand).
		if (window.HandypayCurrentFont) {
			applyFontChoice(String(window.HandypayCurrentFont));
		}

		// Plain inputs / selects.
		document.querySelectorAll('[data-handypay-field]').forEach(function (el) {
			// Skip the color pickers — Iris fires its own events; we hook those below.
			if (el.classList.contains('handypay-color-picker')) return;
			el.addEventListener('input',  function () { updateFromInput(el.getAttribute('data-handypay-field'), el.value); });
			el.addEventListener('change', function () { updateFromInput(el.getAttribute('data-handypay-field'), el.value); });
		});

		// Size preset buttons.
		document.querySelectorAll('[data-handypay-preset]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var py = btn.getAttribute('data-padding-y');
				var px = btn.getAttribute('data-padding-x');
				var fs = btn.getAttribute('data-font-size');
				var rd = btn.getAttribute('data-radius');

				setInput('button_padding_y', py);
				setInput('button_padding_x', px);
				setInput('button_font_size', fs);
				setInput('button_radius',    rd);
			});
		});
	}

	function setInput(field, value) {
		var el = document.querySelector('[data-handypay-field="' + field + '"]');
		if (!el) return;
		el.value = value;
		updateFromInput(field, value);
		// Mirror UI toggles that aren't on plain inputs.
		el.dispatchEvent(new Event('change', { bubbles: true }));
	}

	// Init WP color pickers if jQuery + Iris are available; bridge into the preview.
	if (typeof $ === 'function' && $.fn && $.fn.wpColorPicker) {
		$(function () {
			$('.handypay-color-picker').each(function () {
				var input = this;
				var field = input.getAttribute('data-handypay-field') || '';
				$(input).wpColorPicker({
					change: function (_e, ui) {
						updateFromInput(field, ui.color.toString());
					},
					clear: function () {
						// Iris's clear handler — restore default for that field.
						var def = input.getAttribute('data-default-color') || '';
						updateFromInput(field, def);
					}
				});
			});

			wirePreview();
		});
	} else {
		// No jQuery? Still wire the non-color inputs.
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', wirePreview);
		} else {
			wirePreview();
		}
	}

	function flash(btn, text) {
		var orig = btn.textContent;
		btn.textContent = text;
		btn.disabled = true;
		setTimeout(function () {
			btn.textContent = orig;
			btn.disabled = false;
		}, 1400);
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-handypay-copy]');
		if (!btn) return;
		var value = btn.getAttribute('data-handypay-copy') || '';
		var copyText = (btn.getAttribute('data-handypay-copy-success')) || 'Copied!';

		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(value).then(function () { flash(btn, copyText); });
			return;
		}
		// Fallback for old browsers.
		var ta = document.createElement('textarea');
		ta.value = value;
		ta.style.position = 'fixed';
		ta.style.top = '-1000px';
		document.body.appendChild(ta);
		ta.select();
		try { document.execCommand('copy'); flash(btn, copyText); } catch (err) { /* swallow */ }
		document.body.removeChild(ta);
	});
})(typeof jQuery !== 'undefined' ? jQuery : null);
