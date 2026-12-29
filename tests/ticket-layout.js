'use strict';
// Check the front-end template with a full set of actions, not a live reservation.
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const { execFileSync } = require('node:child_process');
const assert = require('node:assert/strict');
const read = file => fs.readFileSync(path.join(__dirname, '..', file), 'utf8');
const source = read('includes/public.php');
const qr = read('includes/receipts.php').match(/<div class="wpb-qr"[^]*?<\/div>/)[0];
const ticket = source.slice(source.indexOf('<div class="wpb-stage wpb-result"'), source.indexOf('<?php render_lookup_panel();'))
	.split('<?php endif; ?>\n\t\t</div>')[0]
	.replace(/<\?php else : \?>[^]*?<\?php endif; \?>/, '')
	.replace(/<\?php if \( \$admin \) : \?>[^]*?<\?php else : \?>/, '')
	.replace(/<\?php echo \$admin \? 'wpb-summary'.*?\?>/, 'wpb-ticket-info')
	.replace('<?php render_booking_qr(); ?>', qr)
	.replace(/<\?php esc_html_e\( '([^']+)'.*?\?>/g, '$1')
	.replace(/<\?php.*?\?>/g, '').replace(/ hidden/g, '');
const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'wpb-layout-'));
try {
	const html = path.join(dir, 'ticket.html');
	fs.writeFileSync(html, `<!doctype html><meta charset="utf-8"><style>body{margin:0}${read('assets/booking.css')}</style>
	<div class="wpb wpb-embedded" data-wpb-theme="minimal"><div class="wpb-wizard">${ticket}</div></div>
	<script>
	const data = {reference:'WPB-6CAD40F44C5E3E77',service:'冬季護膚體驗會',time:'2026/12/30 14:15–15:15 (UTC+08:00)',status:'已確認','result-party':'1 人','result-price':'NT$ 1,200','result-message':'預約已登記，請依預約時段出席。'};
	for (const [key,value] of Object.entries(data)) document.querySelector('[data-wpb="'+key+'"]').textContent=value;
	const qr=document.querySelector('canvas');
	qr.width=qr.height=224;
	const panel=document.querySelector('.wpb-result');
	const results=[320,375,390,768,1200].map(width=>{
		document.body.style.width=width+'px';
		// Measure layout, independent of the entrance scale animation.
		return [width,panel.offsetHeight,panel.scrollWidth-panel.clientWidth,qr.offsetWidth,qr.offsetHeight,document.querySelector('[data-wpb="another"]').offsetHeight];
	});
	document.title=JSON.stringify(results);
	</script>`);
	const output = execFileSync('google-chrome', ['--headless','--disable-gpu','--window-size=1200,900','--no-first-run','--user-data-dir='+path.join(dir,'profile'),'--dump-dom',require('node:url').pathToFileURL(html).href], {encoding:'utf8',timeout:20000});
	const sizes = JSON.parse(output.match(/<title>(.*?)<\/title>/)[1]);
	console.log('Ticket measurements', sizes);
	for (const [width,height,overflow,w,h,action] of sizes) {
		assert.ok(!overflow && w >= 130 && w === h && action >= 40, 'Ticket content fits at '+width);
		assert.ok(height <= (width < 360 ? 665 : width < 600 ? 619 : 500), 'Ticket height at '+width+' was '+height);
	}
} finally {
	fs.rmSync(dir, {recursive:true,force:true,maxRetries:3});
}
