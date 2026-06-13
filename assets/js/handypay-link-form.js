(function () {
	var f = document.querySelector('.hp-form');
	if (!f) { return; }
	// Reusable → toggle max-uses field.
	var reusable = f.querySelector('[data-handypay-reusable]');
	var maxRow   = f.querySelector('[data-handypay-max-uses]');
	function sync() { if (maxRow) { maxRow.style.display = (reusable && reusable.checked) ? '' : 'none'; } }
	if (reusable) { reusable.addEventListener('change', sync); sync(); }

	// Native colour picker ↔ hex text input.
	f.querySelectorAll('[data-color-for]').forEach(function (picker) {
		var hex = document.getElementById(picker.getAttribute('data-color-for'));
		if (!hex) { return; }
		picker.addEventListener('input', function () { hex.value = picker.value; hex.dispatchEvent(new Event('input', { bubbles: true })); });
		hex.addEventListener('input', function () { if (/^#?[0-9a-fA-F]{6}$/.test(hex.value)) { picker.value = (hex.value[0] === '#' ? hex.value : '#' + hex.value); } });
	});

	// Live preview.
	var btn   = f.querySelector('[data-prev-btn]');
	var desc  = document.querySelector('[data-prev-desc]');
	var amtOut = document.querySelector('[data-prev-amount-out]');
	var label = f.querySelector('[data-prev-label]');
	var bg    = f.querySelector('[data-prev-bg]');
	var fg    = f.querySelector('[data-prev-fg]');
	var rad   = f.querySelector('[data-prev-rad]');
	var amt   = f.querySelector('[data-prev-amount]');
	var cur   = f.querySelector('[data-prev-cur]');
	var descSrc = f.querySelector('[data-prev-desc-src]');
	function val(el) { return el ? (el.value || el.getAttribute('placeholder') || el.getAttribute('data-default') || '') : ''; }
	function paint() {
		if (btn) {
			btn.textContent = val(label);
			btn.style.background = val(bg);
			btn.style.color = val(fg);
			var r = rad && rad.value !== '' ? rad.value : (rad ? rad.getAttribute('data-default') : '10');
			btn.style.borderRadius = (parseInt(r, 10) || 0) + 'px';
		}
		if (desc && descSrc) { desc.textContent = descSrc.value; desc.style.display = descSrc.value ? '' : 'none'; }
		if (amtOut && amt) { amtOut.textContent = amt.value ? (parseFloat(amt.value).toFixed(2) + ' ' + (cur ? cur.value : '')) : ''; }
	}
	[label, bg, fg, rad, amt, cur, descSrc].forEach(function (el) { if (el) { el.addEventListener('input', paint); el.addEventListener('change', paint); } });
	paint();
})();
