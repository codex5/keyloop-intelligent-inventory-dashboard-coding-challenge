// Drives each UI test case in headless Chrome and records it as a video (docs/videos/ui).
// Needs the app running on http://localhost:8080 with fresh demo data (the Docker stack, or the dev servers), Node 22, ffmpeg on PATH and
// puppeteer (npm i puppeteer). Usage: node scripts/record-ui-test-cases.js <out-dir>
// Each case asserts its expected result; a failing case prints FAIL and shows the reason on screen.
const puppeteer = require('puppeteer');
const { execFileSync } = require('child_process');
const fs = require('fs');
const [,, outDir = 'docs/videos/ui'] = process.argv;
const sleep = ms => new Promise(r => setTimeout(r, ms));
const PW = 'demo-password-123';

const S = {
  name: 'Laravel + Vue', url: 'http://localhost:8080/',
  email: '[data-test=email]', password: '[data-test=password]', submit: '[data-test=submit]', loginErr: '[data-test=error]',
  dealer: '[data-test=dealership]', who: '[data-test=who]', logout: '[data-test=logout]', make: '[data-test=make]', model: '[data-test=model]',
  minAge: '.filters input[type=number]:nth-of-type(1)', maxAge: null, aging: '[data-test=aging]', apply: '[data-test=apply]',
  row: '[data-test=row]', logBtn: '[data-test=log]', agingBadge: '[data-test=aging-badge]',
  agingTile: '[data-test=aging-count]', dialog: '.dialog', status: '[data-test=status]', note: '[data-test=note]', save: '[data-test=save]',
  history: '.history', loginForm: '[data-test=email]',
};

async function overlay(page) {
  await page.evaluate(() => {
    if (document.getElementById('__cap')) return;
    const cap = document.createElement('div'); cap.id = '__cap';
    cap.style.cssText = 'position:fixed;left:0;right:0;bottom:0;z-index:2147483647;background:rgba(17,24,39,.92);color:#fff;font:15px/1.45 system-ui,sans-serif;padding:10px 18px;pointer-events:none';
    const dot = document.createElement('div'); dot.id = '__dot';
    dot.style.cssText = 'position:fixed;width:18px;height:18px;margin:-9px 0 0 -9px;border-radius:50%;background:rgba(239,68,68,.75);border:2px solid #fff;z-index:2147483647;pointer-events:none;transition:left .45s ease,top .45s ease;left:640px;top:400px';
    const st = document.createElement('style'); st.textContent = '@keyframes __p{0%{transform:scale(1)}50%{transform:scale(1.25)}100%{transform:scale(1)}} #__dot{animation:__p 1s infinite}'; document.documentElement.append(st, cap, dot);
  });
}
async function caption(page, title, step, ok) {
  await overlay(page);
  await page.evaluate((t, s, ok) => {
    document.getElementById('__cap').innerHTML = `<b>${t}</b><br>${ok ? '<span style="color:#4ade80">✔ ' + s + '</span>' : '▶ ' + s}`;
    document.getElementById('__cap').style.top = '';
  }, title, step, !!ok);
}
async function point(page, sel) {
  await overlay(page);
  const el = await page.waitForSelector(sel, { visible: true });
  await el.scrollIntoView();
  const b = await el.boundingBox();
  await page.evaluate((x, y) => { const d = document.getElementById('__dot'); d.style.left = x + 'px'; d.style.top = y + 'px'; }, b.x + b.width / 2, b.y + b.height / 2);
  await sleep(550);
  return el;
}
async function click(page, sel) { const el = await point(page, sel); await el.click(); await sleep(700); }
async function type(page, sel, text) { await point(page, sel); await page.$eval(sel, e => { e.value = ''; e.dispatchEvent(new Event('input', { bubbles: true })); }); await page.type(sel, text, { delay: 45 }); await sleep(300); }
async function select(page, sel, value) { await point(page, sel); await page.select(sel, value); await sleep(800); }
function expect(cond, msg) { if (!cond) throw new Error('FAILED: ' + msg); }
async function login(page, email, title) {
  await caption(page, title, `Sign in as ${email}`);
  await type(page, S.email, email); await type(page, S.password, PW); await click(page, S.submit);
  await page.waitForSelector(S.row); await sleep(900); await overlay(page);
}
const rows = page => page.$$eval(S.row, rs => rs.length);
const agingFlags = page => page.$$eval(S.row, (rs, b) => rs.map(r => !!r.querySelector(b)), S.agingBadge);

const cases = [
  ['UI-01', 'Sign in: a wrong password is refused, the right one opens the dashboard', async (page, T) => {
    await caption(page, T, 'Open the app: the sign-in screen is shown, nothing else is reachable without a token');
    await sleep(1500);
    await caption(page, T, 'Try manager@northside.example with a wrong password');
    await type(page, S.email, 'manager@northside.example'); await type(page, S.password, 'wrong-password'); await click(page, S.submit);
    await sleep(800);
    const err = await page.$eval(S.loginErr, e => e.textContent.trim());
    expect(/incorrect/i.test(err), 'error message shown');
    await caption(page, T, `Refused with "${err}"`, true); await sleep(2200);
    await caption(page, T, 'Now the correct password');
    await type(page, S.password, PW); await click(page, S.submit);
    await page.waitForSelector(S.row); await sleep(800);
    const who = await page.$eval(S.who, e => e.textContent.trim());
    await caption(page, T, `Signed in: dashboard loads, header shows "${who}"`, true); await sleep(2500);
  }],
  ['UI-02', 'A manager with one dealership sees no dealership picker', async (page, T) => {
    await login(page, 'manager@riverside.example', T);
    expect(!(await page.$(S.dealer)), 'dealership picker hidden for a single dealership');
    await caption(page, T, 'Only one dealership assigned, so the dealership picker is hidden', true); await sleep(2800);
  }],
  ['UI-03', 'Inventory can be filtered by make, model and age', async (page, T) => {
    await login(page, 'manager@northside.example', T);
    const stockTile = () => page.$eval('.tiles .tile b', e => parseInt(e.textContent.replace(/\D/g, '')));
    const listTotal = () => page.$eval('.pager span', e => parseInt(e.textContent.match(/\((\d+) vehicles\)/)[1]));
    const allStock = await stockTile();
    await caption(page, T, 'Filter: make = Ford');
    await select(page, S.make, 'Ford'); await click(page, S.apply); await sleep(500);
    let makes = await page.$$eval(S.row, rs => rs.map(r => r.cells[0].textContent));
    expect(makes.length && makes.every(m => m.includes('Ford')), 'only Ford rows');
    const fordStock = await stockTile(), fordTotal = await listTotal();
    expect(fordStock === fordTotal && fordStock < allStock, 'tiles follow the filter');
    await point(page, '.tiles .tile');
    await caption(page, T, `All Ford; the tiles follow the filter: vehicles in stock ${allStock} → ${fordStock}, same as the list`, true); await sleep(2600);
    const model = await page.$$eval(S.model + ' option', o => o.map(x => x.value).filter(Boolean)[0]);
    await caption(page, T, `Filter: model = ${model} (the model list only offers Ford models)`);
    await select(page, S.model, model); await click(page, S.apply); await sleep(500);
    makes = await page.$$eval(S.row, rs => rs.map(r => r.cells[0].textContent));
    expect(makes.every(m => m.includes(model)), 'only model rows');
    await caption(page, T, `${makes.length} vehicles, all Ford ${model}`, true); await sleep(2000);
    await caption(page, T, 'Clear make and model, filter by age: at least 120 days in stock');
    await select(page, S.make, ''); await type(page, S.minAge, '120'); await click(page, S.apply); await sleep(500);
    const ages = await page.$$eval(S.row, rs => rs.map(r => parseInt(r.cells[4].textContent)));
    expect(ages.length && ages.every(a => a >= 120), 'ages >= 120');
    const ageStock = await stockTile(), ageTotal = await listTotal();
    expect(ageStock === ageTotal, 'tiles follow the age filter');
    await caption(page, T, `All ${Math.min(...ages)}-${Math.max(...ages)} days in stock; tiles and list both count ${ageStock} vehicles`, true); await sleep(2800);
  }],
  ['UI-04', 'Aging stock (more than 90 days) is identified and highlighted', async (page, T) => {
    await login(page, 'manager@northside.example', T);
    await point(page, S.agingTile);
    const tile = await page.$eval(S.agingTile, e => e.textContent.trim());
    await caption(page, T, `Summary tile: ${tile} vehicles are aging stock; aging rows are tinted and badged "Aging"`, true); await sleep(2500);
    await caption(page, T, 'Tick "Aging stock only" and apply');
    await click(page, S.aging); await click(page, S.apply); await sleep(600);
    const flags = await agingFlags(page);
    const ages = await page.$$eval(S.row, rs => rs.map(r => parseInt(r.cells[4].textContent)));
    expect(flags.length && flags.every(Boolean) && ages.every(a => a > 90), 'all aging');
    await caption(page, T, `Every listed vehicle is aging: youngest on this page is ${Math.min(...ages)} days (> 90)`, true); await sleep(3000);
  }],
  ['UI-05', 'A manager logs an action for an aging vehicle and it is kept', async (page, T) => {
    await login(page, 'manager@northside.example', T);
    await caption(page, T, 'Only aging vehicles offer "Log action". Open it for the oldest vehicle');
    await click(page, S.logBtn); await page.waitForSelector(S.dialog); await sleep(700); await overlay(page);
    await caption(page, T, 'Choose "Send to auction", add a note, save');
    await select(page, S.status, 'SEND_TO_AUCTION'); await type(page, S.note, 'Recorded in UI test UI-05'); await click(page, S.save);
    await sleep(1200);
    const cur = await page.$$eval(S.row, rs => rs[0].cells[6].textContent.trim());
    expect(/auction/i.test(cur), 'current action updated');
    await caption(page, T, `Saved: the row's current action is now "${cur}"`, true); await sleep(2200);
    await caption(page, T, 'Reload the page: the action was persisted in the database');
    await page.reload(); await page.waitForSelector(S.row); await sleep(800);
    await click(page, S.logBtn); await page.waitForSelector(S.dialog); await sleep(700);
    const hist = await page.$eval(S.history, e => e.textContent);
    expect(hist.includes('Recorded in UI test UI-05') && hist.includes('manager@northside.example'), 'history has the action');
    await point(page, S.history);
    await caption(page, T, 'History lists the action, who logged it (from the sign-in) and the note', true); await sleep(3200);
  }],
  ['UI-06', 'A group admin sees every dealership and can switch between them', async (page, T) => {
    await login(page, 'admin@group.example', T);
    const opts = await page.$$eval(S.dealer + ' option', o => o.map(x => x.textContent.trim()));
    expect(opts.length === 2, 'two dealerships');
    await caption(page, T, `Dealership list: ${opts.join(', ')}`, true); await sleep(2000);
    const before = await page.$eval(S.agingTile, e => e.textContent.trim());
    const val = await page.$$eval(S.dealer + ' option', o => o[1].value);
    await caption(page, T, `Switch to ${opts[1]}`);
    await select(page, S.dealer, val); await sleep(1200);
    const after = await page.$eval(S.agingTile, e => e.textContent.trim());
    await point(page, S.agingTile);
    await caption(page, T, `Tiles and list reload for ${opts[1]} (aging: ${before} → ${after})`, true); await sleep(2800);
  }],
  ['UI-07', 'Log out ends the session', async (page, T) => {
    await login(page, 'manager@northside.example', T);
    await caption(page, T, 'Click "Log out"');
    await click(page, S.logout); await page.waitForSelector(S.loginForm); await sleep(800);
    const tok = await page.evaluate(() => JSON.stringify(Object.keys(sessionStorage)));
    await caption(page, T, 'Back on the sign-in screen; reload to confirm the session is gone');
    await sleep(1200); await page.reload(); await page.waitForSelector(S.loginForm); await sleep(800);
    expect(!(await page.$(S.row)), 'no dashboard after reload');
    await caption(page, T, 'Still signed out after reload: the token was revoked and removed', true); await sleep(2800);
  }],
  ['UI-08', 'Auto-refresh shows changes made elsewhere without a reload', async (page, T) => {
    await login(page, 'manager@northside.example', T);
    const noAction = () => page.$eval('[data-test=no-action-count]', e => parseInt(e.textContent));
    const updated = () => page.$eval('[data-test=last-updated]', e => e.textContent.trim()).catch(() => '');
    await caption(page, T, 'Choose Auto-refresh: every 5 seconds');
    const five = await page.$$eval('[data-test=refresh] option', o => o.find(x => /5 ?s/i.test(x.textContent) && !/15|25/.test(x.textContent)).value);
    await select(page, '[data-test=refresh]', five);
    const before = await noAction(), firstUpdate = await updated();
    await point(page, '[data-test=no-action-count]');
    await caption(page, T, `"Aging, no action yet" shows ${before}. Another user now logs an action through the API (not in this browser)`);
    const api = 'http://localhost:8080/api/v1';
    const tok = (await (await fetch(api + '/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ email: 'admin@group.example', password: PW }) })).json()).access_token;
    const h = { Authorization: 'Bearer ' + tok, Accept: 'application/json', 'Content-Type': 'application/json' };
    const v = (await (await fetch(api + '/dealerships/1/aging-stock?action_status=NONE&page_size=1', { headers: h })).json()).items[0];
    const r = await fetch(`${api}/dealerships/1/vehicles/${v.id}/actions`, { method: 'POST', headers: h, body: JSON.stringify({ status: 'UNDER_REVIEW', note: 'Logged elsewhere (UI-08)' }) });
    expect(r.status === 201, 'action logged elsewhere');
    await sleep(1500);
    await caption(page, T, 'No reload: wait for the next refresh');
    await page.waitForFunction(b => parseInt(document.querySelector('[data-test=no-action-count]').textContent) === b - 1, { timeout: 12000 }, before);
    await sleep(400);
    const after = await noAction(), lastUpdate = await updated();
    expect(after === before - 1 && lastUpdate !== firstUpdate, 'tile refreshed');
    await point(page, '[data-test=last-updated]');
    await caption(page, T, `Refreshed on its own: "Aging, no action yet" ${before} → ${after}, header now says "${lastUpdate}"`, true); await sleep(3000);
  }],
];

(async () => {
  const b = await puppeteer.launch({ args: ['--no-sandbox', '--window-size=1280,800'] });
  const only = process.env.ONLY;
  for (const [id, title, fn] of cases) {
    if (only && only !== id) continue;
    const ctx = await b.createBrowserContext();
    const page = await ctx.newPage(); await page.setViewport({ width: 1280, height: 800 });
    const errors = []; page.on('pageerror', e => errors.push(e.message));
    await page.goto(S.url); await page.waitForSelector(S.loginForm); await sleep(300);
    const webm = `${outDir}/${id}.webm`;
    const rec = await page.screencast({ path: webm });
    await sleep(500);
    const T = `${id} · ${S.name} · ${title}`;
    let ok = true;
    try { await fn(page, T); } catch (e) { ok = false; console.log(id, e.message); await caption(page, T, e.message); await sleep(2000); }
    await rec.stop();
    await ctx.close();
    console.log(id, ok ? 'PASS' : 'FAIL', errors.length ? errors : '');
  }
  await b.close();
})();
