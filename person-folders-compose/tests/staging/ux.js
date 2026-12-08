// Usage: node ux.js <before|after>. Runs against local staging with synthetic data.
const { chromium } = require('playwright');
const fs = require('fs'), path = require('path'), { execFileSync } = require('child_process');
const MODE = process.argv[2] || 'after';
const BASE = process.env.BASE_URL || 'http://127.0.0.1:8080';
const OUT = (process.env.OUT_DIR || 'results') + '/' + MODE; fs.mkdirSync(OUT, { recursive: true });
const MAIL = process.env.MAIL_DIR || 'mail';
const findings = [];
const log = (scenario, ok, detail) => { findings.push({ scenario, ok, detail }); console.log((ok ? 'PASS' : 'FAIL') + ' ' + scenario + ': ' + detail); };
const sql = q => execFileSync('mysql', ['-uroot', 'fs', '-N', '-e', q]).toString().trim();
const mails = () => fs.readdirSync(MAIL).filter(f => f.endsWith('.eml')).sort();
async function waitMail(before, ms = 40000) {
  const end = Date.now() + ms;
  while (Date.now() < end) { const now = mails(); if (now.length > before.length) { await new Promise(r => setTimeout(r, 4000)); const all = mails(); return all.filter(f => !before.includes(f)).map(f => fs.readFileSync(path.join(MAIL, f), 'latin1')); } await new Promise(r => setTimeout(r, 1000)); }
  return [];
}
const hdr = (eml, h) => { const m = eml.match(new RegExp('^' + h + ':\\s*([^\\r\\n]*(?:\\r?\\n[ \\t][^\\r\\n]*)*)', 'mi')); return m ? m[1].replace(/\s+/g, ' ').trim() : ''; };
const attNames = eml => [...eml.matchAll(/filename="?([^";\r\n]+)"?/gi)].map(m => m[1]);
const BOQ = () => sql("SELECT id FROM conversations WHERE subject='BOQ for 12 Smith St' AND mailbox_id=1 LIMIT 1");
const QUINN = () => sql(`SELECT id FROM threads WHERE conversation_id=${BOQ()} AND \`from\`='qs@quantity.test' LIMIT 1`);

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 }, deviceScaleFactor: 1 });
  const page = await ctx.newPage();
  page.on('pageerror', e => log('js-error', false, e.message));
  await page.goto(BASE + '/login');
  await page.fill('input[name=email]', 'alex@test.local'); await page.fill('input[name=password]', 'Passw0rd!');
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
  const shot = async (name, p = page) => p.screenshot({ path: `${OUT}/${name}.png`, fullPage: false });
  const openConv = async (p = page) => { await p.goto(`${BASE}/conversation/${BOQ()}`); await p.waitForTimeout(1200); };
  const discardAll = () => { sql(`DELETE FROM threads WHERE conversation_id=${BOQ()} AND state=1`); sql(`UPDATE conversations SET has_attachments=1 WHERE id=${BOQ()}`); };

  // 1. Sidebar folders
  await page.goto(`${BASE}/mailbox/1`); await page.waitForTimeout(800);
  const folders = await page.$$eval('#folders > li', els => els.map(e => e.innerText.replace(/\s+/g, ' ').trim()));
  await shot('01-sidebar');
  const people = ['Alex Owner', 'Rae Tester', 'Mimi Ng'].filter(n => folders.some(f => f.startsWith(n)));
  log('1 person folders', people.length === 3, `sidebar: ${folders.join(' | ')}`);
  if (people.length === 3) {
    const mimi = folders.find(f => f.startsWith('Mimi'));
    // In open/closed mode (personfolders.open_closed = 1) pending counts as open, so the seeded pending one is included.
    const openClosed = sql("SELECT value FROM options WHERE name='personfolders.open_closed'") === '1';
    const want = openClosed ? 2 : 1;
    log('1 person folder count', new RegExp('\\b' + want + '\\b').test(mimi), `Mimi folder shows "${mimi}" (1 open, 1 pending, 1 closed seeded; expect ${want}${openClosed ? ', open/closed mode' : ''})`);
    await page.click('#folders > li >> text=Mimi Ng'); await page.waitForTimeout(800);
    const rows = await page.$$eval('tr.conv-row', r => r.map(x => x.innerText.replace(/\s+/g, ' ')));
    log('1 person folder list', rows.length === 2 && !rows.some(r => /Old invoice/.test(r)), `Mimi folder rows: ${rows.length} (${rows.map(r => r.slice(0, 60)).join(' / ')})`);
    await shot('01b-mimi-folder');
  }

  // 2. Reply on the BOQ thread: who is it going to?
  discardAll(); await openConv(); await shot('02a-conversation');
  await page.locator('.cc-mode-bar [data-cc-mode=reply]:visible, #conv-toolbar .conv-reply:visible').first().click(); await page.waitForTimeout(800);
  const vis = sel => page.$eval(sel, e => !!(e.offsetWidth || e.offsetHeight)).catch(() => false);
  const toVisible = await vis('.conv-recipient-to');
  const toText = toVisible ? await page.$eval('.conv-recipient-to', e => e.innerText.replace(/\s+/g, ' ').trim()) : '';
  const ccVisible = await vis('#cc + .select2, .field-cc:not(.hidden) #cc');
  const summary = await page.$eval('.hsc-summary', e => e.innerText).catch(() => '');
  await shot('02b-reply-open');
  log('2 reply To visible', toVisible && /bob@builder\.test/.test(toText), toVisible ? `To row: "${toText}"` : 'No To row shown in the reply editor');
  log('2 reply Cc carried over', ccVisible, ccVisible ? 'Cc row visible with ' + await page.$eval('#cc', s => [...s.selectedOptions].map(o => o.value).join(', ')) : 'Cc row hidden behind the Cc/Bcc link');
  log('2 send summary', !!summary, summary ? `Summary: "${summary}"` : 'No statement of who the email goes to before Send');

  // 4. Add Bcc and send; check what leaves the server
  await page.evaluate(() => { const b = jQuery('#bcc'); b.closest('.form-group').removeClass('hidden'); b.append(new Option('valuer@valuers.test', 'valuer@valuers.test', true, true)).trigger('change'); });
  await page.click('.note-editable'); await page.keyboard.type('Thanks all, v2 looks right. Sending to the bank today.');
  await page.waitForTimeout(500);
  await shot('04a-reply-with-bcc');
  let before = mails();
  await page.click('.btn-send-text'); await page.waitForTimeout(2500);
  let sent = await waitMail(before);
  if (sent.length) {
    const e = sent.find(x => /bob@builder/.test(hdr(x, 'X-Envelope-To'))) || sent[0];
    const b = sent.find(x => /valuer@valuers/.test(hdr(x, 'X-Envelope-To')));
    log('4 reply email recipients', /bob@builder\.test/.test(hdr(e, 'To')) && /qs@quantity\.test/.test(hdr(e, 'Cc')) && !!b && !/valuer/.test(hdr(e, 'Bcc') + hdr(e, 'X-Envelope-To')),
      `Main email To: ${hdr(e, 'To')} | Cc: ${hdr(e, 'Cc')} | delivered to ${hdr(e, 'X-Envelope-To')}; Bcc copy ${b ? 'sent separately to ' + hdr(b, 'X-Envelope-To') : 'NOT sent'}`);
  } else log('4 reply email recipients', false, 'No email left the server within 40s');

  // 5. Timeline recipients on every message
  await openConv();
  const recips = await page.$$eval('.thread', ts => ts.filter(t => !t.classList.contains('thread-type-note') && t.querySelector('.thread-person')).map(t => {
    const r = t.querySelector('.thread-recipients'); return (t.querySelector('.thread-person')?.innerText || '').trim().slice(0, 30) + ' => ' + (r ? r.innerText.replace(/\s+/g, ' ').trim() : '(none)'); }));
  const allTo = recips.every(r => /To:/.test(r));
  log('5 timeline shows To on every message', allTo, recips.join(' || '));
  await shot('05-timeline');

  // 3/2b. Forward one specific message (Quinn's BOQ v2)
  discardAll(); await openConv();
  const qid = QUINN();
  const perMsg = await page.$(`.hsc-forward-thread[data-thread-id="${qid}"]`);
  const menuItems = await page.$eval(`#thread-${qid} .thread-options .dropdown-menu`, m => m.innerText.replace(/\s+/g, ' ').trim()).catch(() => '(no menu)');
  log('3 forward a single message exists', !!perMsg, `Message menu: "${menuItems}"`);
  if (perMsg) {
    await page.click(`#thread-${qid} .hsc-forward-link`); await page.waitForTimeout(2500);
    const hint = await page.$eval('.cc-mode-hint', e => e.innerText).catch(() => '');
    const atts = await page.$$eval('.attachments-upload li.attachment-loaded', l => l.map(x => x.innerText.split('(')[0].replace('…', '').trim()));
    log('3 forward target shown', /one message/.test(hint), `Composer says: "${hint}"; attachments: ${atts.join(', ')}`);
    log('3 forward carries only that message\'s attachments', atts.length === 2 && !atts.some(a => /v1/.test(a)), atts.join(', '));
    await page.click('#to_email + .select2 .select2-search__field'); await page.keyboard.type('mimi@team.test'); await page.keyboard.press('Enter');
    await page.click('.note-editable'); await page.keyboard.type('Mimi, v2 BOQ for the valuer.');
    await page.waitForTimeout(800);
    const fsum = await page.$eval('.hsc-summary', e => e.innerText).catch(() => '');
    log('3 forward summary', /mimi@team\.test/.test(fsum) && /only/.test(fsum), fsum);
    await shot('03a-forward-one-message');
    before = mails(); await page.click('.btn-send-forward'); await page.waitForTimeout(2500);
    sent = await waitMail(before);
    if (sent.length) {
      const e = sent.find(x => /mimi@team/.test(hdr(x, 'X-Envelope-To')) && /Fwd/.test(hdr(x, 'Subject'))) || sent[0], names = attNames(e);
      const hasV2 = /412,300/.test(e), hasV1Text = /first cut of the BOQ/.test(e), hasFeedback = /Any feedback on v2/.test(e);
      log('3 forwarded email content', hasV2 && !hasV1Text && !hasFeedback && names.length === 2, `To: ${hdr(e, 'To')} | Subject: ${hdr(e, 'Subject')} | includes v2 msg: ${hasV2}, v1 msg: ${hasV1Text}, later msg: ${hasFeedback} | attachments: ${names.join(', ')}`);
    } else log('3 forwarded email content', false, 'No email sent');
    await openConv(); await shot('03b-forward-note-in-timeline');
    const note = await page.$$eval('.hsc-forwarded-what', n => n.map(x => x.innerText.replace(/\s+/g, ' ')));
    log('3 timeline says what was forwarded', note.some(n => /message from/.test(n)), note.join(' | ') || '(nothing)');
  }

  // 3b. Forward the whole conversation (toolbar)
  discardAll(); await openConv();
  await page.locator('.cc-mode-bar [data-cc-mode=forward]:visible, .hs-forward-action:visible').first().click();
  await page.waitForTimeout(2500);
  const allAtts = await page.$$eval('.attachments-upload li.attachment-loaded', l => l.length);
  await page.click('#to_email + .select2 .select2-search__field'); await page.keyboard.type('pm@site.test'); await page.keyboard.press('Enter');
  await page.click('.note-editable'); await page.keyboard.type('Full history for you.');
  await page.waitForTimeout(800); await shot('03c-forward-whole');
  before = mails(); await page.click('.btn-send-forward'); await page.waitForTimeout(2500);
  sent = await waitMail(before);
  if (sent.length) { const e = sent.find(x => /pm@site/.test(hdr(x, 'X-Envelope-To'))) || sent[0]; log('3 whole-conversation forward', /first cut/.test(e) && /412,300/.test(e) && attNames(e).length === 3, `composer attachments ${allAtts}; email attachments ${attNames(e).join(', ')}`); }
  else log('3 whole-conversation forward', false, 'No email sent');

  // 7. Drafts: forward one message, switch to Reply and back, reload, send
  if (perMsg) {
    discardAll(); await openConv();
    await page.click(`#thread-${qid} .hsc-forward-link`); await page.waitForTimeout(2500);
    await page.click('#to_email + .select2 .select2-search__field'); await page.keyboard.type('mimi@team.test'); await page.keyboard.press('Enter');
    await page.click('.note-editable'); await page.keyboard.type('Draft forward.');
    await page.waitForTimeout(1500);
    await page.locator('.cc-mode-bar [data-cc-mode=reply]:visible, #conv-toolbar .conv-reply:visible').first().click(); await page.waitForTimeout(2000);
    await page.locator('.cc-mode-bar [data-cc-mode=forward]:visible, .hs-forward-action:visible').first().click(); await page.waitForTimeout(2000);
    let hint = await page.$eval('.cc-mode-hint', e => e.innerText);
    log('7 mode switch keeps forward target', /one message/.test(hint), hint);
    // Try forwarding a different message while this one is open
    const bobId = sql(`SELECT id FROM threads WHERE conversation_id=${BOQ()} AND \`from\`='bob@builder.test' ORDER BY id LIMIT 1`);
    await page.click(`#thread-${bobId} .hsc-forward-link`); await page.waitForTimeout(1500);
    const alert = await page.$eval('.alert-floating', e => e.innerText).catch(() => '');
    log('7 second forward is refused clearly', /already forwarding/.test(alert), alert.replace(/\s+/g, ' ').slice(0, 140));
    await page.waitForTimeout(2000);
    const draftMeta = sql(`SELECT meta FROM threads WHERE conversation_id=${BOQ()} AND state=1 AND subtype=1 ORDER BY id DESC LIMIT 1`);
    log('7 draft remembers the message', draftMeta.includes(qid), `draft meta: ${draftMeta}`);
    // Reload and reopen the draft
    await openConv();
    const editBtn = await page.$('.thread-draft .edit-draft-trigger, .edit-draft-trigger, a.thread-draft-edit, .draft-edit');
    if (editBtn) { await editBtn.click(); await page.waitForTimeout(2500); }
    else { await page.goto(`${BASE}/conversation/${BOQ()}?show_draft=1`); await page.waitForTimeout(2500); }
    hint = await page.$eval('.cc-mode-hint', e => e.innerText).catch(() => '');
    const s2 = await page.$eval('.hsc-summary', e => e.innerText).catch(() => '');
    await shot('07-reopened-draft');
    log('7 reopened draft shows target', /only/.test(s2) || /one message/.test(hint), `hint "${hint}" / summary "${s2}"`);
    before = mails(); await page.click('.btn-send-forward').catch(() => {}); await page.waitForTimeout(2500);
    sent = await waitMail(before);
    if (sent.length) { const e = sent.find(x => /Fwd/.test(hdr(x, 'Subject'))) || sent[0]; log('7 reopened draft sends only that message', /412,300/.test(e) && !/first cut/.test(e), `attachments ${attNames(e).join(', ')}`); }
    else log('7 reopened draft sends only that message', false, 'No email sent');
  }

  // 8. Phone width
  const phone = await browser.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 1, isMobile: true, hasTouch: true, storageState: await ctx.storageState() });
  const pp = await phone.newPage();
  discardAll(); await openConv(pp); await shot('08a-phone-conversation', pp);
  const pf = await pp.$(`#thread-${qid} .hsc-forward-link`);
  if (pf) { await pf.click(); await pp.waitForTimeout(2500); await shot('08b-phone-forward', pp); }
  const overflow = await pp.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 2);
  log('8 phone layout no sideways scroll', !overflow, `scrollWidth ${await pp.evaluate(() => document.documentElement.scrollWidth)}`);
  await pp.goto(`${BASE}/mailbox/1`); await pp.waitForTimeout(800); await shot('08c-phone-mailbox', pp);

  fs.writeFileSync(`${OUT}/findings.json`, JSON.stringify(findings, null, 2));
  await browser.close();
})().catch(e => { console.error(e); fs.writeFileSync(`${OUT}/findings.json`, JSON.stringify(findings, null, 2)); process.exit(1); });
