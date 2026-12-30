/**
 * Revenue chart on Overview and Reports (Chart.js, MIT). Figures come from
 * HandypayChart, printed by Handypay_Dashboard::chart().
 */
( function () {
	'use strict';
	var el = document.getElementById( 'handypay-revenue-chart' );
	var cfg = window.HandypayChart;
	if ( ! el || ! cfg || typeof window.Chart === 'undefined' ) { return; }

	var font = getComputedStyle( document.body ).fontFamily;
	var ctx = el.getContext( '2d' );
	var fill = ctx.createLinearGradient( 0, 0, 0, 260 );
	fill.addColorStop( 0, 'rgba(17,172,53,0.16)' );
	fill.addColorStop( 1, 'rgba(17,172,53,0)' );
	var money = function ( v, digits ) {
		return cfg.symbol + v.toLocaleString( undefined, { minimumFractionDigits: digits, maximumFractionDigits: digits } );
	};
	var still = window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

	new window.Chart( ctx, {
		type: 'line',
		data: { labels: cfg.labels, datasets: [ {
			data: cfg.values, borderColor: '#11ac35', borderWidth: 2, backgroundColor: fill, fill: true, cubicInterpolationMode: 'monotone',
			pointRadius: cfg.values.length < 3 ? 4 : 0, pointBackgroundColor: '#11ac35', pointHoverRadius: 5, pointHoverBorderColor: '#fff', pointHoverBorderWidth: 2, pointHitRadius: 16
		} ] },
		options: {
			responsive: true, maintainAspectRatio: false, animation: still ? false : { duration: 300 },
			interaction: { intersect: false, mode: 'index' },
			plugins: {
				legend: { display: false },
				tooltip: {
					backgroundColor: '#101318', cornerRadius: 8, padding: 10, displayColors: false,
					titleFont: { family: font, size: 12, weight: '500' }, titleColor: '#d3d7dd', bodyFont: { family: font, size: 14, weight: '600' },
					callbacks: { label: function ( c ) { return money( c.parsed.y, 2 ) + ' ' + cfg.currency; } }
				}
			},
			scales: {
				x: { grid: { display: false }, border: { display: false }, ticks: { color: '#6a717d', font: { family: font, size: 12 }, maxRotation: 0, autoSkip: true, maxTicksLimit: 8 } },
				y: { beginAtZero: true, grid: { color: '#eef0f2' }, border: { display: false }, ticks: { color: '#6a717d', font: { family: font, size: 12 }, maxTicksLimit: 5, padding: 8, callback: function ( v ) { return v >= 10000 ? money( v / 1000, 0 ) + 'k' : money( v, 0 ); } } }
			}
		}
	} );
} )();
