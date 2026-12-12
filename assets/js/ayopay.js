(function ($) {
	'use strict';

	$(function () {
		// Render QRIS QR codes locally using QRCode.
		$('.ayopay-qr-wrapper').each(function () {
			var $el = $(this);
			var text = $el.data('qr-content');
			if (text && typeof QRCode !== 'undefined') {
				new QRCode(this, {
					text: String(text),
					width: 240,
					height: 240,
					correctLevel: QRCode.CorrectLevel.M
				});
			}
		});

		// Copy VA / Retail payment code button.
		$(document).on('click', '.ayopay-copy-btn', function () {
			var $btn = $(this);
			var text = String($btn.data('copy-text') || '');
			if (!text) return;

			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(text).then(function () {
					var orig = $btn.text();
					$btn.text('Tersalin!');
					setTimeout(function () { $btn.text(orig); }, 2000);
				});
			}
		});

		// Payment status check & auto-polling on order-received page.
		var $box = $('.ayopay-instructions-box[data-ayopay-order-id]');
		if (!$box.length || String($box.data('ayopay-paid')) === '1' || typeof ayopayData === 'undefined') {
			return;
		}

		var orderId = $box.data('ayopay-order-id');
		var orderKey = $box.data('ayopay-order-key');
		var pollTimer = null;

		function checkStatus(manual) {
			$.post(ayopayData.ajaxUrl, {
				action: 'ayopay_check_order_status',
				nonce: ayopayData.nonce,
				order_id: orderId,
				order_key: orderKey
			}).done(function (res) {
				if (res && res.success && res.data && res.data.paid) {
					clearInterval(pollTimer);
					window.location.reload();
				} else if (manual) {
					$box.find('.ayopay-poll-status').text('Pembayaran belum diterima. Silakan coba lagi beberapa saat.');
				}
			});
		}

		$box.on('click', '.ayopay-check-status-btn', function () {
			checkStatus(true);
		});

		// Poll every 8 seconds while waiting for payment (max 30 checks = ~4 mins).
		var checks = 0;
		pollTimer = setInterval(function () {
			checks++;
			if (checks > 30) {
				clearInterval(pollTimer);
				return;
			}
			checkStatus(false);
		}, 8000);
	});
})(jQuery);
