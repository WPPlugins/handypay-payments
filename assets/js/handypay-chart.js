/**
 * HandyPay — dashboard revenue chart (Chart.js, MIT). Original config; reads
 * data from HandypayChart (localized) and draws a smooth area/line chart with
 * money-formatted hover tooltips.
 */
(function () {
	'use strict';
	var el = document.getElementById('handypay-revenue-chart');
	// If the chart can't render (lib missing / no canvas), clear the skeleton
	// rather than shimmering forever over an empty panel.
	function clearSkeleton() {
		var w = el && el.closest ? el.closest('.hp-chart') : null;
		if (w) w.classList.add('is-ready');
	}
	if (typeof Chart === 'undefined' || !window.HandypayChart || !el) {
		clearSkeleton();
		return;
	}

	var cfg = window.HandypayChart;
	var labels = cfg.labels || [];
	var values = (cfg.values || []).map(Number); // dollars
	var sym = cfg.symbol || '$';
	var cur = cfg.currency || 'USD';
	var font = "'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif";

	function money(v) {
		return sym + v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
	}

	var ctx = el.getContext('2d');
	var fill = ctx.createLinearGradient(0, 0, 0, 220);
	fill.addColorStop(0, 'rgba(17,172,53,0.18)');
	fill.addColorStop(1, 'rgba(17,172,53,0.00)');

	Chart.defaults.font.family = font;
	Chart.defaults.color = '#9aa1ab';

	new Chart(ctx, {
		type: 'line',
		data: {
			labels: labels,
			datasets: [{
				data: values,
				borderColor: '#11ac35',
				borderWidth: 2,
				backgroundColor: fill,
				fill: true,
				tension: 0.35,
				pointRadius: 0,
				pointHoverRadius: 5,
				pointHoverBackgroundColor: '#11ac35',
				pointHoverBorderColor: '#fff',
				pointHoverBorderWidth: 2,
				pointHitRadius: 16
			}]
		},
		options: {
			responsive: true,
			maintainAspectRatio: false,
			interaction: { intersect: false, mode: 'index' },
			layout: { padding: { top: 6 } },
			plugins: {
				legend: { display: false },
				tooltip: {
					backgroundColor: '#101318',
					cornerRadius: 10,
					padding: { x: 12, y: 9 },
					displayColors: false,
					titleFont: { family: font, size: 12, weight: '500' },
					titleColor: 'rgba(255,255,255,0.6)',
					bodyFont: { family: font, size: 15, weight: '600' },
					bodyColor: '#fff',
					callbacks: {
						label: function (c) { return money(c.parsed.y) + ' ' + cur; }
					}
				}
			},
			scales: {
				x: {
					grid: { display: false },
					border: { display: false },
					ticks: { color: '#9aa1ab', font: { size: 11 }, maxRotation: 0, autoSkip: true, maxTicksLimit: 8, padding: 6 }
				},
				y: {
					beginAtZero: true,
					grid: { color: '#f1f2f4' },
					border: { display: false },
					ticks: {
						color: '#9aa1ab', font: { size: 11 }, maxTicksLimit: 5, padding: 8,
						callback: function (v) { return sym + (v >= 1000 ? (v / 1000) + 'k' : v); }
					}
				}
			}
		}
	});

	// Chart has painted — fade out the CSS skeleton placeholder.
	var wrap = el.closest('.hp-chart');
	if (wrap) wrap.classList.add('is-ready');
})();
