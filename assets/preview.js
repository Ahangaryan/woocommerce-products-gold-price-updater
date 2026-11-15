/* Gold Price Updater — product-edit price preview (accessories + overrides aware). */
(function () {
	'use strict';

	/*
	 * A gold bullion is priced as metal + one variable amount, so labour, profit,
	 * VAT and the accessory/stone extras do not apply. Those fields are disabled
	 * (and dimmed) while the bullion box is ticked. They stay disabled rather
	 * than removed: GPU_Meta::save() leaves the stored values untouched for a
	 * bullion, so unticking the box does not lose them.
	 */
	var bullionBox = document.getElementById('gpu_bullion');
	var bullionOnly = [
		'gpu_making_charge',
		'gpu_seller_profit',
		'gpu_vat',
		'gpu_accessory_weight',
		'gpu_stone_fee',
		'gpu_acc_in_making'
	];
	var bullionExtraRows = ['gpu_accessories_title'];

	function dimRow(el, on) {
		var row = el.parentNode;
		while (row && row.tagName !== 'P' && row.tagName !== 'TR') {
			row = row.parentNode;
		}
		if (row) {
			row.style.opacity = on ? '0.45' : '';
		}
	}

	function syncBullionFields() {
		var on = !!(bullionBox && bullionBox.checked);

		bullionOnly.forEach(function (id) {
			var field = document.getElementById(id);
			if (!field) {
				return;
			}

			field.disabled = on;
			dimRow(field, on);
		});

		bullionExtraRows.forEach(function (id) {
			var row = document.getElementById(id);
			if (row) {
				row.style.opacity = on ? '0.45' : '';
			}
		});
	}

	if (bullionBox) {
		bullionBox.addEventListener('change', syncBullionFields);
		syncBullionFields();
	}

	var btn = document.getElementById('gpu-preview-btn');
	var box = document.getElementById('gpu-preview-result');
	var input = document.getElementById('gpu_making_charge');
	if (!btn || !box || !input || typeof gpuPreview === 'undefined') {
		return;
	}

	function val(id) {
		var el = document.getElementById(id);
		return el ? el.value : '';
	}

	btn.addEventListener('click', function () {
		var productId = document.getElementById('post_ID');
		if (!productId) {
			return;
		}

		var body = 'action=gpu_preview_price&nonce=' + encodeURIComponent(gpuPreview.nonce) +
			'&product_id=' + encodeURIComponent(productId.value) +
			'&making_charge=' + encodeURIComponent(val('gpu_making_charge')) +
			'&accessory_weight=' + encodeURIComponent(val('gpu_accessory_weight')) +
			'&stone_fee=' + encodeURIComponent(val('gpu_stone_fee')) +
			'&seller_profit=' + encodeURIComponent(val('gpu_seller_profit')) +
			'&vat=' + encodeURIComponent(val('gpu_vat')) +
			'&bullion=' + (document.getElementById('gpu_bullion') &&
				document.getElementById('gpu_bullion').checked ? 'yes' : 'no') +
			'&bullion_fee=' + encodeURIComponent(val('gpu_bullion_fee')) +
			'&acc_in_making=' + (document.getElementById('gpu_acc_in_making') &&
				document.getElementById('gpu_acc_in_making').checked ? 'yes' : 'no');

		btn.disabled = true;
		box.style.display = 'block';
		box.textContent = '...';

		var request = new XMLHttpRequest();
		request.open('POST', gpuPreview.ajaxUrl, true);
		request.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
		request.onload = function () {
			btn.disabled = false;
			try {
				var response = JSON.parse(request.responseText);
				if (response.success) {
					var d = response.data;
					var isBullion = document.getElementById('gpu_bullion') &&
						document.getElementById('gpu_bullion').checked;
					var lines = isBullion ? [
						'Raw gold value: ' + d.raw_gold_value,
						'Bullion fee: ' + d.bullion_fee
					] : [
						'Raw gold value: ' + d.raw_gold_value,
						'Making charge: ' + d.making_charge
					];
					if (d.accessory_gold_value > 0) {
						lines.push('Accessory gold value: ' + d.accessory_gold_value);
					}
					if (d.stone_fee > 0) {
						lines.push('Stone fee: ' + d.stone_fee);
					}
					if (!isBullion) {
						lines.push('Seller profit: ' + d.seller_profit);
						lines.push('VAT: ' + d.vat);
					}
					lines.push('Final price: ' + d.final_price);
					box.textContent = lines.join('\n');
				} else {
					box.textContent = (response.data && response.data.message) ? response.data.message : 'Preview failed.';
				}
				box.style.display = 'block';
			} catch (e) {
				box.textContent = 'Preview failed.';
				box.style.display = 'block';
			}
		};
		request.send(body);
	});
})();
