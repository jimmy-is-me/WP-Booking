(() => {
	'use strict';
	const dayLabels = { available: '可預約', closed: '公休', full: '額滿', outside: '未開放' };

	async function request(path, params = {}, options = {}) {
		const url = new URL(path, window.location.href);
		for (const [key, value] of Object.entries(params)) {
			url.searchParams.set(key, value);
		}
		const response = await fetch(url, { cache: 'no-store', ...options });
		const body = await response.json().catch(() => null);
		if (!response.ok || !body) {
			const error = new Error(body?.message || '目前無法連線，請稍後再試。');
			error.code = body?.code;
			error.challenge = body?.data?.challenge;
			throw error;
		}
		return body;
	}

	function monthAt(month, offset = 0) {
		const [year, number] = month.split('-').map(Number);
		return new Date(Date.UTC(year, number - 1 + offset, 1));
	}

	function makeChoice(label, className) {
		const button = document.createElement('button');
		button.type = 'button';
		button.className = className;
		button.textContent = label;
		button.setAttribute('aria-pressed', 'false');
		return button;
	}

	function choose(container, selected) {
		for (const button of container.querySelectorAll('[aria-pressed]')) {
			button.setAttribute('aria-pressed', String(button === selected));
		}
	}

	const mounted = new WeakSet();

	function mount(root) {
		if (mounted.has(root)) return;
		mounted.add(root);
		const availabilityOnly = root.dataset.wpbMode === 'availability';
		const part = (name) => Array.from(root.querySelectorAll(`[data-wpb="${name}"]`))
			.find((node) => node.closest('.wpb[data-wpb-mode]') === root);
		const frontend = root.classList.contains('wpb-embedded');
		const panels = new Map(Array.from(root.querySelectorAll('[data-wpb-panel]'))
			.filter((node) => node.closest('.wpb[data-wpb-mode]') === root)
			.map((node) => [Number(node.dataset.wpbPanel), node]));
		const steps = Array.from(root.querySelectorAll('[data-wpb-step]'))
			.filter((node) => node.closest('.wpb[data-wpb-mode]') === root);
		const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
		let heightMotion, panelMotion;
		const form = part('form');
		const math = frontend && form && part('math-answer');
		let token;
		function setChallenge(challenge) {
			if (!math) return;
			token = challenge?.token;
			math.value = '';
			message('math-question', challenge?.question);
		}
		const services = part('services');
		const days = part('days');
		const slots = part('slots');
		const wizard = part('wizard');
		const submit = part('submit');
		const contactNext = part('contact-next');
		const dateNext = part('date-next');
		let phase = 1;
		let service, defaults, limits, month, date, slot, monthRequest, slotRequest, previousRequest;
		let submitting = false;

		function message(name, value = '') {
			const node = part(name);
			if (!node) return;
			node.textContent = value;
			node.hidden = !value;
		}

		function refreshSteps() {
			for (const item of steps) {
				const value = Number(item.dataset.wpbStep);
				item.classList.toggle('wpb-step-done', value < phase);
				if (value === phase) item.setAttribute('aria-current', 'step');
				else item.removeAttribute('aria-current');
				const back = item.querySelector('[data-wpb-step-back]');
				if (!back) continue;
				back.disabled = submitting || phase === 4 || value >= phase;
				back.querySelector('.wpb-step-number').textContent = value < phase ? '✓' : String(value);
			}
		}

		function decorateTicket(panel, confirmed) {
			panel.dataset.confirmed = String(confirmed);
			const layer = panel.querySelector('.wpb-confetti');
			if (!layer) return;
			layer.replaceChildren();
			if (!confirmed || reducedMotion.matches) return;
			const colors = ['#f97462', '#5595ff', '#46c78c', '#ffc43d', '#ae88ef'];
			const pieces = document.createDocumentFragment();
			for (let i = 0; i < 64; i++) {
				const piece = document.createElement('span');
				piece.style.left = Math.random() * 100 + '%';
				piece.style.backgroundColor = colors[i % colors.length];
				piece.style.animationDelay = Math.random() * 1.3 + 's';
				piece.style.animationDuration = 2.4 + Math.random() * 1.5 + 's';
				piece.style.setProperty('--drift', (Math.random() - .5) * 140 + 'px');
				piece.addEventListener('animationend', () => piece.remove(), { once: true });
				pieces.appendChild(piece);
			}
			layer.appendChild(pieces);
		}

		function showPhase(number, focus = true, animate = true) {
			const panel = panels.get(number);
			if (!panel) return;
			const moving = frontend && animate && !wizard.hidden && phase !== number &&
				!reducedMotion.matches && typeof wizard.animate === 'function';
			const fromHeight = moving ? wizard.getBoundingClientRect().height : 0;
			heightMotion?.cancel();
			panelMotion?.cancel();
			const direction = number > phase ? 1 : -1;
			phase = number;
			for (const next of panels.values()) next.hidden = next !== panel;
			refreshSteps();
			if (focus) panel.querySelector('h3').focus({ preventScroll: frontend });
			if (moving && fromHeight) {
				const easing = 'cubic-bezier(.19, 1, .22, 1)';
				heightMotion = wizard.animate({ height: [fromHeight + 'px', wizard.getBoundingClientRect().height + 'px'] }, { duration: 250, easing });
				panelMotion = panel.animate({
					opacity: [.35, 1], transform: ['translateX(' + direction * 16 + 'px)', 'translateX(0)'],
				}, { duration: 250, easing });
				const mark = number === 4 && panel.querySelector('.wpb-confirm-icon');
				if (mark) mark.animate({ transform: ['scale(.83)', 'scale(1)'] }, { duration: 250, easing });
			}
		}

		for (const item of steps) {
			const back = item.querySelector('[data-wpb-step-back]');
			back?.addEventListener('click', () => {
				const target = Number(item.dataset.wpbStep);
				if (!submitting && phase !== 4 && target < phase) showPhase(target);
			});
		}

		function refreshDateSummary() {
			if (!frontend || !service) return;
			message('date-summary', [
				service.name, service.duration + ' 分鐘', service.price, slot && date + ' ' + slot.label,
			].filter(Boolean).join(' · '));
		}

		function clearSlots() {
			slotRequest?.abort();
			slot = undefined;
			slots.replaceChildren();
			slots.removeAttribute('aria-busy');
			if (contactNext) contactNext.disabled = true;
			refreshDateSummary();
			message('slot-hint', date ? '請先選擇可預約時段。' : '請先選擇日期。');
			message('date-label', date ? `${date} 可預約時段` : '可預約時段');
			message('slot-message', '請先選擇日期。');
		}

		function serviceCard(entry) {
			const card = makeChoice('', 'wpb-service');
			const icon = document.createElement('span');
			icon.className = 'wpb-service-icon';
			icon.textContent = '◈';
			icon.setAttribute('aria-hidden', 'true');
			const title = document.createElement('strong');
			title.textContent = entry.name;
			const info = document.createElement('span');
			info.className = 'wpb-service-meta';
			info.textContent = `${entry.duration} 分鐘${entry.price ? ` · ${entry.price}` : ''}`;
			if (entry.image) {
				const image = document.createElement('img');
				image.src = entry.image; image.alt = ''; image.className = 'wpb-service-image'; image.loading = 'lazy';
				card.append(image);
			} else { card.append(icon); }
			card.append(title, info);
			if (entry.label) { const badge = document.createElement('span'); badge.className = 'wpb-badge'; badge.textContent = entry.label; card.append(badge); }
			if (entry.description) {
				const desc = document.createElement('span');
				desc.className = 'wpb-service-description';
				desc.textContent = entry.description;
				card.append(desc);
			}
			card.addEventListener('click', () => {
				choose(services, card);
				if (service?.id !== entry.id) {
					monthRequest?.abort();
					service = entry;
					limits = service.dates || defaults;
					month = undefined;
					date = undefined;
					clearSlots();
				}
				dateNext.disabled = false;
				message('service-hint');
				refreshDateSummary();
			});
			return card;
		}

		async function loadServices(focus = false, notice = '') {
			heightMotion?.cancel();
			panelMotion?.cancel();
			monthRequest?.abort();
			slotRequest?.abort();
			wizard.hidden = true;
			if (frontend && !availabilityOnly) root.dataset.wpbLoading = '1';
			part('retry').hidden = true;
			message('calendar-message', '正在載入預約服務…');
			try {
				const calendar = await request(root.dataset.wpbCalendar);
				if (!calendar.services.length) {
					message('calendar-message', '目前沒有開放預約的服務。');
					return;
				}
				setChallenge(calendar.challenge);
				defaults = calendar.dates;
				service = undefined;
				month = undefined;
				date = undefined;
				clearSlots();
				message('flow-message', notice);
				message('timezone', `網站時區 ${calendar.timezone}`);
				services.replaceChildren(...calendar.services.map(serviceCard));
				if (root.dataset.wpbServiceView === 'select') {
					const select = document.createElement('select');
					select.className = 'wpb-service-select';
					select.setAttribute('aria-label','選擇服務');
					const placeholder = document.createElement('option');
					placeholder.value = ''; placeholder.textContent = '請選擇服務'; select.append(placeholder);
					for (const entry of calendar.services) {
						const option = document.createElement('option');
						option.value = entry.id; option.textContent = entry.name + ' · ' + entry.duration + ' 分鐘';
						select.append(option);
					}
					const cards = Array.from(services.children);
					cards.forEach(card => { card.hidden = true; });
					select.addEventListener('change', () => {
						const index = calendar.services.findIndex(entry => entry.id === select.value);
						if (index >= 0) cards[index].click();
						else { service = undefined; dateNext.disabled = true; }
						cards.forEach((card, i) => { card.hidden = i !== index; });
					});
					services.append(select);
				}
				dateNext.disabled = true;
				message('calendar-message');
				wizard.hidden = false;
				message('service-hint', '請先選擇一項服務。');
				showPhase(1, focus, false);
				const preset = calendar.services.findIndex(entry => entry.id === root.dataset.wpbService);
				if (preset >= 0) {
					services.children[preset].click();
					if (root.dataset.wpbServiceView === 'select') { services.lastElementChild.value = calendar.services[preset].id; services.children[preset].hidden = false; }
					dateNext.click();
				}
			} catch (error) {
				message('calendar-message', error.message);
				part('retry').hidden = false;
			} finally {
				delete root.dataset.wpbLoading;
			}
		}

		function renderDays(availability) {
			const first = monthAt(month);
			const last = monthAt(month, 1);
			const fragment = document.createDocumentFragment();
			for (let blank = 0; blank < first.getUTCDay(); blank++) {
				fragment.append(document.createElement('span'));
			}
			for (const day = first; day < last; day.setUTCDate(day.getUTCDate() + 1)) {
				const key = day.toISOString().slice(0, 10);
				const status = availability[key] || 'outside';
				const choice = makeChoice(String(day.getUTCDate()), `wpb-day wpb-${status}`);
				choice.title = dayLabels[status];
				if (key === defaults.min) choice.setAttribute('aria-current', 'date');
				choice.setAttribute('aria-label', `${key} ${dayLabels[status]}`);
				choice.setAttribute('aria-pressed', String(key === date));
				choice.disabled = status !== 'available';
				choice.addEventListener('click', () => {
					date = key;
					choose(days, choice);
					loadSlots();
				});
				fragment.append(choice);
			}
			days.replaceChildren(fragment);
		}

		async function loadMonth() {
			monthRequest?.abort();
			const controller = new AbortController();
			monthRequest = controller;
			const first = monthAt(month);
			message('month-label', `${first.getUTCFullYear()} 年 ${first.getUTCMonth() + 1} 月`);
			part('previous').disabled = month <= limits.min.slice(0, 7);
			part('next').disabled = month >= limits.max.slice(0, 7);
			part('retry-month').hidden = true;
			days.replaceChildren();
			days.setAttribute('aria-busy', 'true');
			message('month-message', '正在查詢月曆…');
			try {
				const calendar = await request(root.dataset.wpbMonth, { service: service.id, month }, { signal: controller.signal });
				if (controller.signal.aborted) {
					return;
				}
				if (date && calendar.days[date] !== 'available') {
					date = undefined;
					clearSlots();
				}
				days.removeAttribute('aria-busy');
				renderDays(calendar.days);
				message('month-message', Object.values(calendar.days).includes('available') ? '' : '本月沒有可預約的日期。');
				if (date && !slot) {
					loadSlots();
				}
			} catch (error) {
				if (!controller.signal.aborted) {
					days.removeAttribute('aria-busy');
					message('month-message', error.message);
					part('retry-month').hidden = false;
				}
			}
		}

		async function loadSlots() {
			clearSlots();
			const controller = new AbortController();
			slotRequest = controller;
			slots.setAttribute('aria-busy', 'true');
			message('slot-message', '正在查詢可預約時段…');
			try {
				const available = await request(root.dataset.wpbSlots, { service: service.id, date }, { signal: controller.signal });
				if (controller.signal.aborted) {
					return;
				}
				slots.removeAttribute('aria-busy');
				message('slot-message', available.slots.length ? '' : '當天已無可預約時段，請選擇其他日期。');
				let previousPeriod;
				for (const item of available.slots) {
					const hour = Number(item.label.slice(0, 2));
					const period = hour < 12 ? '上午' : hour < 18 ? '下午' : '晚上';
					if (period !== previousPeriod) {
						const heading = document.createElement('h5');
						heading.className = 'wpb-slot-period'; heading.textContent = period;
						slots.append(heading); previousPeriod = period;
					}
					if (availabilityOnly) {
						const label = document.createElement('span');
						label.className = 'wpb-slot wpb-slot-label';
						label.textContent = item.label;
						slots.append(label);
						continue;
					}
					const label = service.capacity_unit === 'people' ? item.label + ' · 剩 ' + item.remaining + ' 人' : item.label;
					const choice = makeChoice(label, 'wpb-slot');
					choice.addEventListener('click', () => {
						slot = item;
						choose(slots, choice);
						contactNext.disabled = false;
						refreshDateSummary();
						message('slot-hint');
						message('flow-message');
					});
					slots.append(choice);
				}
			} catch (error) {
				if (!controller.signal.aborted) {
					slots.removeAttribute('aria-busy');
					message('slot-message', error.message);
					const retry = makeChoice('重新查詢時段', 'wpb-button wpb-secondary');
					retry.removeAttribute('aria-pressed');
					retry.addEventListener('click', loadSlots);
					slots.append(retry);
				}
			}
		}

		dateNext.addEventListener('click', () => {
			if (phase !== 1 || !service) return;
			showPhase(2);
			if (!month) {
				const initial = root.dataset.wpbDate;
				date = initial && initial >= limits.min && initial <= limits.max ? initial : undefined;
				month = (date || limits.min).slice(0, 7);
				loadMonth();
			}
		});

		function moveMonth(offset) {
			month = monthAt(month, offset).toISOString().slice(0, 7);
			date = undefined;
			clearSlots();
			loadMonth();
		}

		part('previous').addEventListener('click', () => moveMonth(-1));
		part('next').addEventListener('click', () => moveMonth(1));
		part('retry-month').addEventListener('click', loadMonth);
		part('back-service').addEventListener('click', () => showPhase(1));
		part('back-date')?.addEventListener('click', () => showPhase(2));
		contactNext?.addEventListener('click', () => {
			if (phase !== 2 || !slot || !service) return;
			const byPerson = service.capacity_unit === 'people';
			part('party-field').hidden = !byPerson;
			form.elements.party_size.max = byPerson ? slot.remaining : 1;
			form.elements.party_size.value = Math.min(Number(form.elements.party_size.value) || 1, Number(form.elements.party_size.max));
			message('summary-service', service.name);
			message('summary-time', `${date} ${slot.label}`);
			message('summary-duration', `${service.duration} 分鐘`);
			part('summary-price-row').hidden = !service.price;
			message('summary-price', service.price || '');
			message('submit-message');
			showPhase(3);
		});

		form?.addEventListener('submit', async (event) => {
			event.preventDefault();
			if (submitting || phase !== 3 || !slot || !service) {
				return;
			}
			const payload = {
				...Object.fromEntries(new FormData(form)),
				service_id: service.id, starts_at: slot.start,
				expected_duration: service.duration, expected_price: service.price_amount,
				party_size: Number(form.elements.party_size.value),
			};
			// Re-answering a challenge must not create a second booking on a retry.
			const signature = JSON.stringify(payload);
			if (math) {
				payload.math_token = token;
				payload.math_answer = math.value.trim();
			}
			const controls = Array.from(form.elements).filter((control) => !control.disabled);
			try {
				if (previousRequest?.signature !== signature) {
					const bytes = crypto.getRandomValues(new Uint8Array(16));
					const id = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
					previousRequest = { signature, id };
				}
				submitting = true;
				refreshSteps();
				controls.forEach((control) => { control.disabled = true; });
				form.setAttribute('aria-busy', 'true');
				submit.textContent = '送出中…';
				message('submit-message');
				const headers = { 'Content-Type': 'application/json', 'X-WPB-Request': '1' };
				if (root.dataset.wpbNonce) {
					headers['X-WP-Nonce'] = root.dataset.wpbNonce;
				}
				const confirmation = await request(root.dataset.wpbBookings, {}, {
					method: 'POST', headers, body: JSON.stringify({ ...payload, request_id: previousRequest.id }),
				});
				for (const key of ['reference', 'service', 'time', 'status']) {
					message(key, confirmation[key]);
				}
				part('result-price-row').hidden = !confirmation.price;
				message('result-price', confirmation.price || '');
				const descriptions = {
					待確認: '預約已登記，請等候店家確認。',
					已確認: '預約已登記，請依預約時段出席。',
				};
				part('result').querySelector('h3').textContent = confirmation.status === '已確認' ? '預約已確認' : '預約申請已送出';
				message('result-message', descriptions[confirmation.status] || '請查看目前的預約狀態。');
				message('result-party', String(confirmation.party_size) + (frontend ? ' 人' : ''));
				part('result').querySelector('[data-wpb-qr]').dispatchEvent(new CustomEvent('wpb:receipt', { detail: confirmation.receipt }));
				const manage = part('manage-result');
				if (manage) { manage.hidden = !confirmation.manage; if (confirmation.manage) manage.href = confirmation.manage; }
				const google = part('google-calendar');
				const ics = part('download-ics');
				if (google && ics) {
					google.hidden = ics.hidden = !confirmation.calendar;
					if (confirmation.calendar) {
						const stamp = time => new Date(time * 1000).toISOString().replace(/[-:]/g,'').replace(/\.\d{3}Z/,'Z');
						const start = stamp(confirmation.calendar.start), end = stamp(confirmation.calendar.end);
						const url = new URL('https://calendar.google.com/calendar/render');
						url.search = new URLSearchParams({ action: 'TEMPLATE', text: confirmation.service, dates: start + '/' + end });
						google.href = url.href;
						ics.onclick = () => {
							const safe = value => String(value).replace(/\\/g,'\\\\').replace(/\r?\n/g,'\\n').replace(/([,;])/g,'\\$1');
							const body = ['BEGIN:VCALENDAR','VERSION:2.0','PRODID:-//WUMETAX//WP Booking//ZH','BEGIN:VEVENT','UID:' + safe(confirmation.reference) + '@wp-booking','DTSTAMP:' + stamp(Date.now()/1000),'DTSTART:' + start,'DTEND:' + end,'SUMMARY:' + safe(confirmation.service),'END:VEVENT','END:VCALENDAR',''].join('\r\n');
							const link = document.createElement('a'); link.href = URL.createObjectURL(new Blob([body], {type:'text/calendar;charset=utf-8'})); link.download = 'WP-Booking.ics'; link.click(); setTimeout(() => URL.revokeObjectURL(link.href), 1000);
						};
					}
				}
				form.reset();
				previousRequest = undefined;
				showPhase(4);
				if (frontend) {
					const result = part('result');
					decorateTicket(result, confirmation.status === '已確認');
					// Measure after the wizard has settled and the QR canvas has rendered.
					setTimeout(() => {
						if (phase !== 4 || result.hidden || wizard.hidden) return;
						const bounds = result.getBoundingClientRect();
						if (bounds.top < 48 || bounds.bottom > window.innerHeight) {
							result.scrollIntoView({
								block: bounds.height + 96 <= window.innerHeight ? 'center' : 'start',
								behavior: reducedMotion.matches ? 'instant' : 'smooth',
							});
						}
					}, reducedMotion.matches ? 0 : 270);
				}
			} catch (error) {
				if (error.code === 'wpb_math') {
					setChallenge(error.challenge);
					message('submit-message', math ? error.message : '預約表單已更新，請重新整理頁面。');
					if (math) requestAnimationFrame(() => math.focus());
				} else if (['wpb_unavailable', 'wpb_request_mismatch'].includes(error.code)) {
					previousRequest = undefined;
					clearSlots();
					message('flow-message', error.message);
					showPhase(2);
					loadMonth();
				} else if (error.code === 'wpb_service_changed') {
					previousRequest = undefined;
					loadServices(true, error.message);
				} else {
					message('submit-message', error.message);
				}
			} finally {
				submitting = false;
				refreshSteps();
				form.removeAttribute('aria-busy');
				controls.forEach((control) => { control.disabled = false; });
				submit.textContent = '送出預約';
			}
		});

		part('another')?.addEventListener('click', () => loadServices(true));
		part('retry').addEventListener('click', () => loadServices(true));
		const dialog = root.closest('dialog');
		if (dialog && !dialog.open) {
			dialog.addEventListener('wpb:open', () => loadServices(), { once: true });
		} else {
			loadServices();
		}
	}

	function init() {
		document.querySelectorAll('.wpb[data-wpb-calendar][data-wpb-mode]').forEach(mount);
	}
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();

