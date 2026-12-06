(function () {
	'use strict';

	function sanitizeSafeUrl(rawUrl) {
		var str = String(rawUrl || '').trim();
		if (str.indexOf('https://') === 0 || str.indexOf('http://') === 0 || str.indexOf('/') === 0) {
			return str;
		}
		return '#';
	}

	function decodeEntities(str) {
		return String(str || '')
			.replace(/&amp;/g, '&')
			.replace(/&#038;/g, '&')
			.replace(/&#8211;/g, '\u2013')
			.replace(/&#8212;/g, '\u2014')
			.replace(/&#8217;/g, '\u2019')
			.replace(/&quot;/g, '"')
			.replace(/&#039;/g, "'");
	}

	function showFeedback(feedbackEl, message, isError) {
		if (!feedbackEl) return;
		feedbackEl.textContent = '';
		if (!message) return;

		var alert = document.createElement('div');
		alert.className = 'tb-alert ' + (isError ? 'tb-alert-error' : 'tb-alert-success');
		alert.setAttribute('role', isError ? 'alert' : 'status');
		alert.textContent = message;
		feedbackEl.appendChild(alert);
	}

	function formatText(template, val1, val2) {
		var out = String(template || '');
		if (val1 !== undefined) {
			out = out.replace('%1$d', String(val1)).replace('%1$s', String(val1)).replace('%d', String(val1)).replace('%s', String(val1));
		}
		if (val2 !== undefined) {
			out = out.replace('%2$d', String(val2)).replace('%2$s', String(val2));
		}
		return out;
	}

	function buildTourCard(tour, i18n) {
		var article = document.createElement('article');
		article.className = 'tb-tour-card';

		var body = document.createElement('div');
		body.className = 'tb-card-body';

		var tags = document.createElement('div');
		tags.className = 'tb-card-tags';

		var dests = Array.isArray(tour.destinations) ? tour.destinations : [];
		for (var i = 0; i < dests.length; i++) {
			var destBadge = document.createElement('span');
			destBadge.className = 'tb-badge';
			destBadge.textContent = String(dests[i].name || '');
			tags.appendChild(destBadge);
		}

		var duration = parseInt(tour.duration_days || 1, 10) || 1;
		var durBadge = document.createElement('span');
		durBadge.className = 'tb-badge';
		durBadge.textContent = duration === 1
			? formatText(i18n.daySingular || '%d Day', duration)
			: formatText(i18n.dayPlural || '%d Days', duration);
		tags.appendChild(durBadge);
		body.appendChild(tags);

		var safePermalink = sanitizeSafeUrl(tour.permalink);

		var titleEl = document.createElement('h3');
		titleEl.className = 'tb-card-title';
		var titleLink = document.createElement('a');
		titleLink.href = safePermalink;
		titleLink.textContent = decodeEntities(tour.title || '');
		titleEl.appendChild(titleLink);
		body.appendChild(titleEl);

		var excerptEl = document.createElement('p');
		excerptEl.className = 'tb-card-excerpt';
		excerptEl.textContent = decodeEntities(tour.excerpt || '');
		body.appendChild(excerptEl);

		article.appendChild(body);

		var footer = document.createElement('div');
		footer.className = 'tb-card-footer';

		var pricing = document.createElement('div');
		pricing.className = 'tb-card-pricing';

		var priceSpan = document.createElement('span');
		priceSpan.className = 'tb-price-from';
		if (tour.min_price_formatted) {
			priceSpan.textContent = formatText(i18n.fromPrice || 'From %s', tour.min_price_formatted);
		} else {
			priceSpan.textContent = 'Schedule pending';
		}
		pricing.appendChild(priceSpan);

		var openCount = parseInt(
			tour.open_departures_count !== undefined
				? tour.open_departures_count
				: (Array.isArray(tour.departures) ? tour.departures.length : 0),
			10
		) || 0;
		var depsSpan = document.createElement('span');
		depsSpan.className = 'tb-open-deps';
		var depLabel = openCount === 1
			? formatText(i18n.openSingular || '%d open departure', openCount)
			: formatText(i18n.openPlural || '%d open departures', openCount);
		if (tour.next_departure_date) {
			depLabel += ' · ' + (i18n.nextDeparture || 'Next:') + ' ' + String(tour.next_departure_date).slice(0, 10);
		}
		depsSpan.textContent = depLabel;
		pricing.appendChild(depsSpan);

		footer.appendChild(pricing);

		var ctaLink = document.createElement('a');
		ctaLink.className = 'tb-btn tb-btn-primary';
		ctaLink.href = safePermalink;
		ctaLink.textContent = i18n.bookTour || 'Book Tour';
		footer.appendChild(ctaLink);

		article.appendChild(footer);
		return article;
	}

	function renderResults(wrap, data, i18n) {
		var resultsEl = wrap.querySelector('.tb-tour-results');
		var countEl = wrap.querySelector('.tb-results-count');
		var paginationEl = wrap.querySelector('.tb-pagination');
		if (!resultsEl) return;

		var tours = Array.isArray(data.tours) ? data.tours : [];
		var total = parseInt(data.total || 0, 10) || 0;
		var page = parseInt(data.page || 1, 10) || 1;
		var totalPages = parseInt(data.total_pages || 0, 10) || 0;

		if (countEl) {
			countEl.textContent = formatText(i18n.showingResults || 'Showing %1$d of %2$d bookable tours', tours.length, total);
		}

		resultsEl.textContent = '';
		if (tours.length === 0) {
			var empty = document.createElement('p');
			empty.className = 'tb-empty-state';
			empty.textContent = i18n.noResults || 'No bookable tours match your filters.';
			resultsEl.appendChild(empty);
		} else {
			var layout = wrap.getAttribute('data-layout') || 'grid';
			var columns = wrap.getAttribute('data-columns') || '3';
			var grid = document.createElement('div');
			grid.className = 'tb-tour-grid tb-layout-' + layout + ' tb-cols-' + columns;
			for (var i = 0; i < tours.length; i++) {
				grid.appendChild(buildTourCard(tours[i], i18n));
			}
			resultsEl.appendChild(grid);
		}

		if (paginationEl) {
			paginationEl.textContent = '';
			if (totalPages > 1) {
				for (var p = 1; p <= totalPages; p++) {
					var link = document.createElement('a');
					link.href = '#page-' + String(p);
					link.className = 'tb-page-link' + (p === page ? ' is-active' : '');
					link.setAttribute('data-page', String(p));
					if (p === page) {
						link.setAttribute('aria-current', 'page');
					}
					link.textContent = String(p);
					paginationEl.appendChild(link);
				}
			}
		}
	}

	function validateClientFilters(values, i18n) {
		if (values.date_from && values.date_to && values.date_from > values.date_to) {
			return i18n.invalidDates || 'Start date cannot be after end date.';
		}
		if (values.min_price !== '') {
			var minVal = Number(values.min_price);
			if (isNaN(minVal) || minVal < 0) {
				return i18n.negativePrice || 'Prices cannot be negative.';
			}
		}
		if (values.max_price !== '') {
			var maxVal = Number(values.max_price);
			if (isNaN(maxVal) || maxVal < 0) {
				return i18n.negativePrice || 'Prices cannot be negative.';
			}
		}
		if (values.min_price !== '' && values.max_price !== '') {
			if (Number(values.min_price) > Number(values.max_price)) {
				return i18n.invalidPrices || 'Minimum price cannot exceed maximum price.';
			}
		}
		return '';
	}

	function initCatalog(wrap) {
		if (wrap.getAttribute('data-ajax-enabled') !== '1') {
			return;
		}
		var form = wrap.querySelector('.tb-catalog-filters');
		if (!form || !window.fetch || !window.tbSearchConfig || !window.tbSearchConfig.searchUrl) {
			return;
		}

		var cfg = window.tbSearchConfig;
		var i18n = cfg.i18n || {};
		var feedbackEl = wrap.querySelector('.tb-search-feedback');
		var countEl = wrap.querySelector('.tb-results-count');
		var resetBtn = form.querySelector('.tb-filter-reset');
		var paginationEl = wrap.querySelector('.tb-pagination');
		var activeController = null;

		function readFormValues(pageOverride) {
			var fd = new FormData(form);
			return {
				destination: String(fd.get('tb_dest') || '').trim(),
				date_from: String(fd.get('tb_date_from') || '').trim(),
				date_to: String(fd.get('tb_date_to') || '').trim(),
				min_price: String(fd.get('tb_min_price') || '').trim(),
				max_price: String(fd.get('tb_max_price') || '').trim(),
				search: String(fd.get('tb_q') || '').trim(),
				sort: String(fd.get('tb_sort') || 'date_asc').trim() || 'date_asc',
				page: pageOverride || 1,
				per_page: parseInt(wrap.getAttribute('data-per-page') || '24', 10) || 24
			};
		}

		function syncHistoryUrl(values) {
			if (!window.history || !window.history.replaceState) return;
			var url = new URL(window.location.href);
			var map = {
				tb_dest: values.destination,
				tb_date_from: values.date_from,
				tb_date_to: values.date_to,
				tb_min_price: values.min_price,
				tb_max_price: values.max_price,
				tb_q: values.search,
				tb_sort: values.sort && values.sort !== 'date_asc' ? values.sort : '',
				tb_page: values.page > 1 ? String(values.page) : ''
			};
			var keys = Object.keys(map);
			for (var i = 0; i < keys.length; i++) {
				var k = keys[i];
				if (map[k]) {
					url.searchParams.set(k, map[k]);
				} else {
					url.searchParams.delete(k);
				}
			}
			window.history.replaceState({}, '', url.toString());
		}

		function executeSearch(pageOverride) {
			var values = readFormValues(pageOverride || 1);
			var clientError = validateClientFilters(values, i18n);
			if (clientError) {
				showFeedback(feedbackEl, clientError, true);
				return;
			}

			showFeedback(feedbackEl, '', false);
			if (countEl) {
				countEl.textContent = i18n.loading || 'Searching tours...';
			}

			if (activeController && typeof activeController.abort === 'function') {
				activeController.abort();
			}
			activeController = typeof AbortController !== 'undefined' ? new AbortController() : null;

			var endpoint = new URL(cfg.searchUrl, window.location.origin);
			if (values.destination) endpoint.searchParams.set('destination', values.destination);
			if (values.date_from) endpoint.searchParams.set('date_from', values.date_from);
			if (values.date_to) endpoint.searchParams.set('date_to', values.date_to);
			if (values.min_price !== '') endpoint.searchParams.set('min_price', values.min_price);
			if (values.max_price !== '') endpoint.searchParams.set('max_price', values.max_price);
			if (values.search) endpoint.searchParams.set('search', values.search);
			if (values.sort) endpoint.searchParams.set('sort', values.sort);
			endpoint.searchParams.set('page', String(values.page));
			endpoint.searchParams.set('per_page', String(values.per_page));

			syncHistoryUrl(values);

			var fetchOpts = { method: 'GET', credentials: 'same-origin' };
			if (activeController) {
				fetchOpts.signal = activeController.signal;
			}

			fetch(endpoint.toString(), fetchOpts)
				.then(function (res) {
					return res.json().then(function (data) {
						return { ok: res.ok, status: res.status, data: data };
					});
				})
				.then(function (result) {
					if (!result.ok || !result.data || !Array.isArray(result.data.tours)) {
						var msg = (result.data && result.data.message) ? String(result.data.message) : (i18n.searchError || 'Search error.');
						showFeedback(feedbackEl, msg, true);
						if (countEl) countEl.textContent = '';
						return;
					}
					renderResults(wrap, result.data, i18n);
				})
				.catch(function (err) {
					if (err && err.name === 'AbortError') return;
					showFeedback(feedbackEl, i18n.searchError || 'Could not load tours.', true);
				});
		}

		form.addEventListener('submit', function (event) {
			event.preventDefault();
			executeSearch(1);
		});

		var autoSelects = form.querySelectorAll('select[name="tb_dest"], select[name="tb_sort"]');
		for (var i = 0; i < autoSelects.length; i++) {
			autoSelects[i].addEventListener('change', function () {
				executeSearch(1);
			});
		}

		if (resetBtn) {
			resetBtn.addEventListener('click', function (event) {
				event.preventDefault();
				var destSel = form.querySelector('select[name="tb_dest"]');
				var dateFrom = form.querySelector('input[name="tb_date_from"]');
				var dateTo = form.querySelector('input[name="tb_date_to"]');
				var minPrice = form.querySelector('input[name="tb_min_price"]');
				var maxPrice = form.querySelector('input[name="tb_max_price"]');
				var searchInput = form.querySelector('input[name="tb_q"]');
				var sortSel = form.querySelector('select[name="tb_sort"]');

				if (destSel) destSel.value = wrap.getAttribute('data-default-destination') || '';
				if (dateFrom) dateFrom.value = wrap.getAttribute('data-default-date-from') || '';
				if (dateTo) dateTo.value = wrap.getAttribute('data-default-date-to') || '';
				if (minPrice) minPrice.value = wrap.getAttribute('data-default-min-price') || '';
				if (maxPrice) maxPrice.value = wrap.getAttribute('data-default-max-price') || '';
				if (searchInput) searchInput.value = '';
				if (sortSel) sortSel.value = wrap.getAttribute('data-default-sort') || 'date_asc';

				executeSearch(1);
			});
		}

		if (paginationEl) {
			paginationEl.addEventListener('click', function (event) {
				var target = event.target;
				if (!target || !target.classList || !target.classList.contains('tb-page-link')) {
					return;
				}
				event.preventDefault();
				var targetPage = parseInt(target.getAttribute('data-page') || '1', 10) || 1;
				executeSearch(targetPage);
			});
		}
	}

	document.addEventListener('DOMContentLoaded', function () {
		var catalogs = document.querySelectorAll('.tb-catalog-wrap[data-tb-catalog="1"]');
		for (var i = 0; i < catalogs.length; i++) {
			initCatalog(catalogs[i]);
		}
	});
})();
