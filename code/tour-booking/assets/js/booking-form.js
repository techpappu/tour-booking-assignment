(function () {
	'use strict';

	function formatCents(cents) {
		var amount = Number(cents || 0) / 100;
		return '$' + amount.toLocaleString('en-US', {
			minimumFractionDigits: 2,
			maximumFractionDigits: 2
		});
	}

	function setFeedback(box, isError, titleText, detailText) {
		if (!box) return;
		box.textContent = '';
		box.className = 'tb-form-feedback ' + (isError ? 'tb-feedback-error' : 'tb-feedback-success');

		if (titleText) {
			var strong = document.createElement('strong');
			strong.textContent = titleText + ' ';
			box.appendChild(strong);
		}
		if (detailText) {
			var span = document.createElement('span');
			span.textContent = detailText;
			box.appendChild(span);
		}
	}

	function updateWidgetPricing(widget) {
		var select = widget.querySelector('.tb-departure-select');
		var seatsInput = widget.querySelector('.tb-seats-input');
		var preview = widget.querySelector('.tb-price-preview');
		if (!select || !seatsInput || !preview) return;

		var option = select.options[select.selectedIndex];
		if (!option) return;

		var priceCents = parseInt(option.getAttribute('data-price-cents') || '0', 10);
		var remaining = parseInt(option.getAttribute('data-remaining') || '0', 10);
		var maxSeats = Math.max(1, Math.min(50, remaining || 1));

		seatsInput.max = String(maxSeats);
		var currentSeats = parseInt(seatsInput.value || '1', 10);
		if (isNaN(currentSeats) || currentSeats < 1) {
			currentSeats = 1;
		} else if (currentSeats > maxSeats) {
			currentSeats = maxSeats;
			seatsInput.value = String(maxSeats);
		}

		preview.textContent = formatCents(priceCents * currentSeats);
	}

	function updateDepartureDom(widget, departure) {
		if (!departure || !departure.id) return;
		var cfg = window.tbBookingConfig || {};
		var i18n = cfg.i18n || {};

		var row = widget.querySelector('tr[data-departure-row="' + String(departure.id) + '"]');
		if (row) {
			var cell = row.querySelector('.tb-dep-availability');
			if (cell) {
				cell.textContent = '';
				var span = document.createElement('span');
				if (Number(departure.remaining_seats) <= 0) {
					span.className = 'tb-status-soldout';
					span.textContent = i18n.soldOut || 'Sold Out';
				} else {
					span.className = 'tb-status-open';
					span.textContent = String(departure.remaining_seats) + ' of ' + String(departure.capacity) + ' seats left';
				}
				cell.appendChild(span);
			}
		}

		var select = widget.querySelector('.tb-departure-select');
		if (select) {
			var opt = select.querySelector('option[value="' + String(departure.id) + '"]');
			if (opt) {
				opt.setAttribute('data-remaining', String(departure.remaining_seats));
				var baseLabel = String(departure.departure_date) + ' — ' + formatCents(departure.price_cents);
				if (Number(departure.remaining_seats) <= 0) {
					opt.disabled = true;
					opt.textContent = baseLabel + ' (' + (i18n.soldOut || 'Sold Out') + ')';
				} else {
					opt.disabled = false;
					opt.textContent = baseLabel + ' (' + String(departure.remaining_seats) + ' ' + (i18n.seatsAvailable || 'seats left') + ')';
				}
			}
		}

		updateWidgetPricing(widget);
	}

	function initWidget(widget) {
		var form = widget.querySelector('.tb-booking-form');
		var select = widget.querySelector('.tb-departure-select');
		var seatsInput = widget.querySelector('.tb-seats-input');
		var feedback = widget.querySelector('.tb-form-feedback');
		var submitBtn = widget.querySelector('.tb-submit-btn');
		var wooBtn = widget.querySelector('.tb-wc-checkout-btn');
		var activeMode = 'direct';

		if (select) {
			select.addEventListener('change', function () {
				updateWidgetPricing(widget);
			});
		}
		if (seatsInput) {
			seatsInput.addEventListener('input', function () {
				updateWidgetPricing(widget);
			});
		}
		updateWidgetPricing(widget);

		if (submitBtn) {
			submitBtn.addEventListener('click', function () {
				activeMode = 'direct';
			});
		}
		if (wooBtn) {
			wooBtn.addEventListener('click', function () {
				activeMode = 'woocommerce';
			});
		}

		if (!form || !window.fetch || !window.tbBookingConfig || !window.tbBookingConfig.restUrl) {
			return;
		}

		form.addEventListener('submit', function (event) {
			event.preventDefault();

			var cfg = window.tbBookingConfig;
			var i18n = cfg.i18n || {};
			var formData = new FormData(form);
			var submitter = event.submitter || null;
			var isWooMode = (submitter && submitter.classList && submitter.classList.contains('tb-wc-checkout-btn')) ||
				(!submitter && activeMode === 'woocommerce');
			var targetUrl = (isWooMode && cfg.checkoutHoldUrl) ? cfg.checkoutHoldUrl : cfg.restUrl;

			var payload = {
				departure_id: parseInt(String(formData.get('departure_id') || '0'), 10),
				seats: parseInt(String(formData.get('seats') || '1'), 10),
				customer_name: String(formData.get('customer_name') || ''),
				customer_email: String(formData.get('customer_email') || ''),
				customer_phone: String(formData.get('customer_phone') || ''),
				notes: String(formData.get('notes') || '')
			};

			if (submitBtn) {
				submitBtn.disabled = true;
				if (!isWooMode) {
					submitBtn.textContent = i18n.submitting || 'Submitting booking...';
				}
			}
			if (wooBtn) {
				wooBtn.disabled = true;
				if (isWooMode) {
					wooBtn.textContent = i18n.reservingHold || 'Creating checkout hold...';
				}
			}
			if (feedback) {
				feedback.textContent = '';
				feedback.className = 'tb-form-feedback';
			}

			var headers = {
				'Content-Type': 'application/json'
			};
			if (cfg.restNonce) {
				headers['X-WP-Nonce'] = cfg.restNonce;
			}

			fetch(targetUrl, {
				method: 'POST',
				headers: headers,
				body: JSON.stringify(payload),
				credentials: 'same-origin'
			})
				.then(function (res) {
					return res.json().then(function (data) {
						return { ok: res.ok, status: res.status, data: data };
					});
				})
				.then(function (result) {
					if (!result.ok || !result.data || !result.data.booking) {
						var msg = (result.data && result.data.message) ? String(result.data.message) : (i18n.bookingError || 'Booking failed.');
						setFeedback(feedback, true, '', msg);
						return;
					}

					if (isWooMode && result.data.checkout_url) {
						window.location.href = String(result.data.checkout_url);
						return;
					}

					var booking = result.data.booking;
					var detail = (i18n.referenceLabel || 'Reference:') + ' ' + String(booking.booking_ref) +
						' — ' + String(booking.seats) + ' seat(s) — ' +
						(i18n.totalLabel || 'Total:') + ' ' + String(booking.total_formatted || formatCents(booking.total_cents));

					setFeedback(feedback, false, i18n.bookingSuccess || 'Booking confirmed!', detail);

					if (result.data.departure) {
						updateDepartureDom(widget, result.data.departure);
					}
					form.reset();
					updateWidgetPricing(widget);
				})
				.catch(function () {
					setFeedback(feedback, true, '', i18n.bookingError || 'Network error while booking.');
				})
				.finally(function () {
					activeMode = 'direct';
					if (submitBtn) {
						submitBtn.disabled = false;
						submitBtn.textContent = i18n.submitLabel || 'Complete Booking';
					}
					if (wooBtn) {
						wooBtn.disabled = false;
						wooBtn.textContent = i18n.wooSubmitLabel || 'Reserve & Pay via WooCommerce';
					}
				});
		});
	}

	function initHoldCountdowns() {
		var nodes = document.querySelectorAll('.tb-hold-countdown[data-hold-expires-at]');
		if (!nodes.length) return;

		function tick() {
			var nowMs = Date.now();
			for (var i = 0; i < nodes.length; i++) {
				var raw = nodes[i].getAttribute('data-hold-expires-at');
				if (!raw) continue;
				var expMs = Date.parse(raw.replace(' ', 'T') + 'Z');
				if (isNaN(expMs)) continue;
				var diffSec = Math.max(0, Math.floor((expMs - nowMs) / 1000));
				if (diffSec <= 0) {
					nodes[i].textContent = 'Hold expired';
				} else {
					var m = Math.floor(diffSec / 60);
					var s = diffSec % 60;
					nodes[i].textContent = 'Hold: ' + m + 'm ' + (s < 10 ? '0' : '') + s + 's left';
				}
			}
		}
		tick();
		window.setInterval(tick, 1000);
	}

	document.addEventListener('DOMContentLoaded', function () {
		var widgets = document.querySelectorAll('.tb-booking-widget');
		for (var i = 0; i < widgets.length; i++) {
			initWidget(widgets[i]);
		}
		initHoldCountdowns();
	});
})();

