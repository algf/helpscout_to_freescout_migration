const { chromium } = require('playwright'); const { execFileSync } = require('child_process');
const sql = q => execFileSync('mysql', ['-uroot', 'fs', '-N', '-e', q]).toString().trim();
const MODE = process.argv[2];
(async () => {
  const b = await chromium.launch(); const p = await (await b.newContext({ viewport: { width: 1440, height: 1000 } })).newPage();
  await p.goto((process.env.BASE_URL || 'http://127.0.0.1:8080') + '/login'); await p.fill('input[name=email]', 'alex@test.local'); await p.fill('input[name=password]', 'Passw0rd!');
  await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);
  // A: single-address conversation, is To shown?
  const kiln = sql("SELECT id FROM conversations WHERE subject='Kiln service booking'");
  await p.goto((process.env.BASE_URL || 'http://127.0.0.1:8080') + '/conversation/' + kiln); await p.waitForTimeout(1200);
  await p.locator('#conv-toolbar .conv-reply:visible, .cc-mode-bar [data-cc-mode=reply]:visible').first().click(); await p.waitForTimeout(1000);
  const toShown = await p.$eval('.conv-recipient-to', e => !!(e.offsetWidth || e.offsetHeight) ? e.innerText.replace(/\s+/g,' ') : 'HIDDEN');
  await p.screenshot({ path: (process.env.OUT_DIR || 'results') + `/${MODE}/A-single-address-reply.png` });
  console.log(`[${MODE}] A single-address reply To row: ${toShown}`);
  // B: forward draft on BOQ saves wrong To. Look the conversation up by subject: ids change when staging is re-seeded.
  const boq = sql("SELECT id FROM conversations WHERE subject='BOQ for 12 Smith St' LIMIT 1");
  sql(`DELETE FROM threads WHERE conversation_id=${boq} AND state=1`);
  await p.goto((process.env.BASE_URL || 'http://127.0.0.1:8080') + '/conversation/' + boq); await p.waitForTimeout(1200);
  await p.locator('.hs-forward-action:visible, .cc-mode-bar [data-cc-mode=forward]:visible').first().click(); await p.waitForTimeout(2500);
  await p.click('#to_email + .select2 .select2-search__field'); await p.keyboard.type('mimi@team.test'); await p.keyboard.press('Enter');
  await p.click('.note-editable'); await p.keyboard.type('Draft forward ' + Date.now()); await p.waitForTimeout(1500);
  await p.locator('#conv-toolbar .conv-reply:visible').first().click(); await p.waitForTimeout(2500);
  const savedTo = sql(`SELECT \`to\` FROM threads WHERE conversation_id=${boq} AND state=1 AND subtype=1`);
  console.log(`[${MODE}] B forward draft saved To: ${savedTo} (typed mimi@team.test)`);
  // C: Edit on the saved draft opens the editor?
  await p.goto((process.env.BASE_URL || 'http://127.0.0.1:8080') + '/conversation/' + boq); await p.waitForTimeout(1500);
  await p.click('.edit-draft-trigger'); await p.waitForTimeout(3000);
  const editorVisible = await p.$eval('.note-editable', e => !!(e.offsetWidth || e.offsetHeight)).catch(() => false);
  const toNow = await p.$$eval('#to_email option:checked', o => o.map(x => x.value).join(','));
  await p.screenshot({ path: (process.env.OUT_DIR || 'results') + `/${MODE}/C-edit-draft.png` });
  console.log(`[${MODE}] C after Edit on draft: editor visible=${editorVisible}; forward To now=${toNow}`);
  // Summary lines (expected to pass "after" and fail "before").
  const res = (ok, name) => console.log((ok ? 'PASS ' : 'FAIL ') + name);
  res(toShown !== 'HIDDEN' && /kilns\.test/.test(toShown), 'A To shown on a single-address reply');
  res(/mimi@team\.test/.test(savedTo) && !/builder\.test/.test(savedTo), 'B forward draft keeps the typed recipient');
  res(editorVisible === true, 'C Edit on a saved draft opens the editor');
  await b.close();
})();
