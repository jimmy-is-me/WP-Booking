'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function element() {
	const listeners = new Map();
	return {
		dataset: {}, hidden: false, disabled: false, children: [],
		classList: { contains: () => true, toggle() {} },
		setAttribute() {}, removeAttribute() {}, focus(options) { this.focusOptions = options; },
		addEventListener(name, callback) { listeners.set(name, callback); },
		click() { if (!this.disabled) listeners.get('click')?.(); },
		replaceChildren(...children) { this.children = children; },
		append(...children) { this.children.push(...children); },
		querySelectorAll() { return []; },
		getBoundingClientRect() { return { height: 350 }; },
		animations: [],
		animate(options) {
			this.animations.push(options);
			return { cancel() {} };
		},
	};
}

function widget(mode) {
	const root = element();
	root.dataset = { wpbMode: mode, wpbCalendar: '/calendar', wpbMonth: '/month' };
	const parts = new Map();
	const panels = [element(), element()];
	const steps = [element(), element()];
	for (const [index, panel] of panels.entries()) {
		panel.dataset.wpbPanel = index + 1;
		panel.closest = () => root;
		panel.heading = element();
		panel.querySelector = () => panel.heading;
	}
	for (const [index, step] of steps.entries()) {
		step.dataset.wpbStep = index + 1;
		step.closest = () => root;
		step.back = element();
		step.back.querySelector = () => element();
		step.querySelector = () => step.back;
	}
	root.querySelectorAll = (selector) => {
		if (selector === '[data-wpb-panel]') return panels;
		if (selector === '[data-wpb-step]') return steps;
		const name = selector.match(/^\[data-wpb="([^"]+)"\]$/)?.[1];
		if (!name || ['form', 'contact-next'].includes(name)) return [];
		if (!parts.has(name)) parts.set(name, element());
		const part = parts.get(name);
		part.closest = () => root;
		return [part];
	};
	root.closest = () => null;
	return { root, parts, panels, steps };
}

(async () => {
	const booking = widget('booking');
	const availability = widget('availability');
	const preset = widget('booking');
	preset.root.dataset.wpbService = 'a';
	const reducedMotion = { matches: false };
	vm.runInNewContext(fs.readFileSync(require.resolve('../assets/booking.js'), 'utf8'), {
		window: { location: { href: 'https://example.test/' }, matchMedia: () => reducedMotion },
		document: {
			readyState: 'complete',
			querySelectorAll: () => [availability.root, booking.root, preset.root],
			createElement: element, createDocumentFragment: element,
		},
		URL, AbortController,
		fetch: async (url) => ({
			ok: true,
			json: async () => url.pathname === '/calendar'
				? { services: [{ id: 'a', name: 'Test', duration: 30 }], dates: { min: '2027-01-01', max: '2027-01-31' } }
				: { days: {} },
		}),
	});
	assert.equal(booking.root.dataset.wpbLoading, '1', 'Lookup waits for calendar.');
	await new Promise(setImmediate);
	assert.equal(booking.root.dataset.wpbLoading, undefined);
	assert.equal(preset.panels[1].hidden, false, 'Specified open service proceeds to date.');
	booking.parts.get('services').children[0].click();
	booking.parts.get('date-next').click();
	assert.equal(booking.panels[1].hidden, false);
	assert.equal(availability.panels[1].hidden, true);
	assert.equal(booking.panels[1].heading.focusOptions.preventScroll, true);
	assert.equal(booking.parts.get('wizard').animations.length, 1);
	booking.steps[0].back.click();
	assert.equal(booking.panels[0].hidden, false);
	assert.equal(booking.parts.get('date-next').disabled, false);
	assert.equal(booking.parts.get('wizard').animations.length, 2);
	reducedMotion.matches = true;
	availability.parts.get('services').children[0].click();
	availability.parts.get('date-next').click();
	assert.equal(availability.panels[1].hidden, false);
	assert.equal(availability.parts.get('wizard').animations.length, 0);
})().catch((error) => { console.error(error); process.exitCode = 1; });


if (process.env.GITHUB_ACTIONS && fs.existsSync('/usr/bin/google-chrome')) require('./ticket-layout');
