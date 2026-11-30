(() => {
	'use strict';

	async function updateQR(box, url) {
		if (!url) return;
		const canvas = box.querySelector('canvas');
		const links = box.querySelectorAll('a');
		box.hidden = false;
		links[0].href = url;
		try {
			await window.WPBQRCode.toCanvas(canvas, url, { width: 224, margin: 3, errorCorrectionLevel: 'M' });
			canvas.hidden = false;
			links[1].href = canvas.toDataURL('image/png');
			links[1].hidden = false;
		} catch {
			canvas.hidden = links[1].hidden = true;
		}
	}
	for (const box of document.querySelectorAll('[data-wpb-qr]')) {
		updateQR(box, box.dataset.wpbQr);
		box.addEventListener('wpb:receipt', (event) => updateQR(box, event.detail));
	}

	for (const panel of document.querySelectorAll('[data-wpb-receipt-panel]')) {
		const form = panel.querySelector('form');
		const message = panel.querySelector('[data-wpb-receipt-message]');
		const result = panel.querySelector('[data-wpb-receipt-result]');
		const checkIn = panel.querySelector('[data-wpb-scan-in]');
		const token = location.hash.slice(1);
		const headers = { 'Content-Type': 'application/json', 'X-WPB-Request': '1' };
		if (panel.dataset.nonce) headers['X-WP-Nonce'] = panel.dataset.nonce;

		async function read(data, trigger) {
			if (trigger) trigger.disabled = true;
			message.textContent = data.check_in ? '正在報到…' : '查詢中…';
			if (!data.check_in) result.hidden = true;
			try {
				const response = await fetch(panel.dataset.endpoint, {
					method: 'POST', cache: 'no-store', headers, body: JSON.stringify(data),
				});
				const booking = await response.json();
				if (!response.ok) throw new Error(booking.message || '請稍後再試。');
				const details = [
					['預約編號', booking.reference],
					['服務', booking.service],
					['日期與時段', booking.time],
					['服務時間', booking.duration > 0 ? booking.duration + ' 分鐘' : ''],
					['人數', booking.party_size + ' 人'],
					['狀態', booking.status],
					['報到', booking.checked_in ? '已報到' : '尚未報到'],
					['服務費用', booking.price],
				];
				const summary = panel.querySelector('[data-wpb-receipt-summary]');
				summary.replaceChildren();
				for (const [label, value] of details) {
					if (!value) continue;
					const row = document.createElement('div');
					const term = document.createElement('dt');
					const detail = document.createElement('dd');
					term.textContent = label;
					detail.textContent = value;
					row.append(term, detail);
					summary.append(row);
				}
				const manage = panel.querySelector('[data-wpb-receipt-manage]');
				manage.hidden = !booking.manage;
				if (booking.manage) manage.href = booking.manage;
				const qr = panel.querySelector('[data-wpb-qr]');
				if (qr && booking.receipt) {
					qr.dispatchEvent(new CustomEvent('wpb:receipt', { detail: booking.receipt }));
				}
				checkIn.hidden = !booking.can_check_in;
				result.hidden = false;
				message.textContent = data.check_in ? '報到成功。' : '';
			} catch (error) {
				message.textContent = error.message || '目前無法查詢，請稍後再試。';
			} finally {
				if (trigger) trigger.disabled = false;
			}
		}

		if (form) {
			form.hidden = false;
			form.addEventListener('submit', (event) => {
				event.preventDefault();
				read(Object.fromEntries(new FormData(form)), event.submitter);
			});
		} else {
			checkIn.addEventListener('click', () => read({ token, check_in: true }, checkIn));
			read({ token });
		}
	}
})();
