(function ($) {
	'use strict';

	$(function () {
		$('.ayopay-qr-wrapper').each(function () {
			var text = $(this).data('qr-content');
			if (text && typeof QRCode !== 'undefined') {
				new QRCode(this, {
					text: String(text),
					width: 240,
					height: 240,
					correctLevel: QRCode.CorrectLevel.M
				});
			}
		});

		$(document).on('click', '.ayopay-copy-btn', function () {
			var $btn = $(this);
			var text = String($btn.data('copy-text') || '');
			if (!text || !navigator.clipboard || !navigator.clipboard.writeText) {
				return;
			}

			navigator.clipboard.writeText(text).then(function () {
				var orig = $btn.text();
				$btn.text('Copied!');
				setTimeout(function () { $btn.text(orig); }, 2000);
			});
		});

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
					$box.find('.ayopay-poll-status').text('Payment not received yet. Please try again shortly.');
				}
			});
		}

		$box.on('click', '.ayopay-check-status-btn', function () {
			checkStatus(true);
		});

		var checks = 0;
		pollTimer = setInterval(function () {
			if (++checks > 30) {
				clearInterval(pollTimer);
				return;
			}
			checkStatus(false);
		}, 8000);
	});
})(jQuery);
