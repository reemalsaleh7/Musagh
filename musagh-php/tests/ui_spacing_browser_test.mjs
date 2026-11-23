// Native Chrome DevTools Protocol: no added npm dependencies. Called by item_photo_actions_test.php.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { readFile, writeFile, mkdir, rm } from 'node:fs/promises';
import path from 'node:path';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.match(fixture.root, /^\/tmp\/musagh-m3-test\.[A-Za-z0-9]+$/);
assert.match(fixture.database, /^musagh_m3_test_[a-f0-9]+$/);
assert.equal(fixture.base, 'http://127.0.0.1:55474');
const profile = path.join(fixture.root, 'chrome-profile');
const artifacts = path.join(fixture.root, 'screenshots');
await mkdir(artifacts, { recursive: true });
const chrome = spawn('/opt/google/chrome/chrome', [
  '--headless=new', '--no-sandbox', '--disable-dev-shm-usage', '--disable-gpu', '--no-first-run',
  '--no-default-browser-check', '--disable-background-networking', '--disable-extensions',
  '--remote-debugging-port=0', '--remote-debugging-address=127.0.0.1', `--user-data-dir=${profile}`,
], { stdio: 'ignore' });
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));
let socket; let session; let count = 0; let confirmedDialogs = 0; let acceptDialog = true;
const pending = new Map(); let nextId = 0; const exceptions = []; let documentDatabase; let mainNavigations = 0;
function call(method, params = {}, target = session) {
  const id = ++nextId;
  return new Promise((resolve, reject) => {
    const timer = setTimeout(() => { pending.delete(id); reject(new Error(`CDP timeout: ${method}`)); }, 15000);
    pending.set(id, { resolve, reject, timer });
    socket.send(JSON.stringify({ id, method, params, ...(target ? { sessionId: target } : {}) }));
  });
}
async function evaluate(expression) {
  const value = await call('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
  if (value.exceptionDetails) throw new Error('Browser evaluation failed: ' + (value.exceptionDetails.exception?.description || value.exceptionDetails.text));
  return value.result.value;
}
async function until(expression, label) {
  for (let i = 0; i < 100; i++) {
    try { if (await evaluate(expression)) return; } catch (e) { if (!String(e).includes('context')) throw e; }
    await delay(50);
  }
  throw new Error(label);
}
function check(condition, label) { assert.ok(condition, label); count++; }
async function settledNavigation(previous, label) {
  for (let i = 0; i < 150; i++) {
    if (mainNavigations > previous) {
      try { if (await evaluate(`document.readyState === 'complete'`)) return; } catch (e) { if (!String(e).includes('context')) throw e; }
    }
    await delay(50);
  }
  throw new Error(label);
}
async function navigate(route) {
  documentDatabase = null;
  const previous = mainNavigations;
  await call('Page.navigate', { url: fixture.base + route });
  await settledNavigation(previous, 'Navigation did not finish: ' + route);
  await until(`location.href === ${JSON.stringify(fixture.base + route)} && document.readyState === 'complete'`, 'Navigation incomplete: ' + route);
  assert.equal(documentDatabase, fixture.database, 'Browser document must be served by the disposable database guard');
  check(!(await evaluate(`document.body.innerText.includes("Something went wrong. Try again")`)), 'No server error: ' + route);
}
async function login(role) {
  await call('Network.clearBrowserCookies');
  await navigate('/index.php');
  const status = await evaluate(`(async () => {
    const response = await fetch('/api/login.php', { method: 'POST', headers: { 'Content-Type':'application/json',
      'X-CSRF-Token':document.querySelector('meta[name="csrf-token"]').content }, body: JSON.stringify(${JSON.stringify(fixture.users[role])}) });
    return response.status;
  })()`);
  assert.equal(status, 200, 'Browser test fixture login');
}
async function upload() {
  const previous = mainNavigations;
  const root = await call('DOM.getDocument');
  const input = await call('DOM.querySelector', { nodeId: root.root.nodeId, selector: '#photo-input' });
  await call('DOM.setFileInputFiles', { nodeId: input.nodeId, files: [fixture.photo] });
  await settledNavigation(previous, 'Photo upload did not reload item details');
  await until(`!!document.querySelector('.item-photo-panel .item-thumb img') && !!document.getElementById('photo-remove') && !document.getElementById('photo-input').disabled`, 'Photo upload/change did not update the item UI');
  await until(`document.querySelector('.item-photo-panel .item-thumb img')?.complete && document.querySelector('.item-photo-panel .item-thumb img').naturalWidth > 0`, 'Uploaded photo did not decode in Chrome');
  check(true, 'Uploaded photo decodes in Chrome');
}
try {
  let active;
  for (let i = 0; i < 150; i++) {
    try { active = (await readFile(path.join(profile, 'DevToolsActivePort'), 'utf8')).trim().split('\n'); break; } catch {}
    if (chrome.exitCode !== null) throw new Error('Chrome failed to start');
    await delay(50);
  }
  if (!active) throw new Error('Chrome DevTools endpoint unavailable');
  socket = new WebSocket(`ws://127.0.0.1:${active[0]}${active[1]}`);
  await new Promise((resolve, reject) => { socket.addEventListener('open', resolve, { once: true }); socket.addEventListener('error', reject, { once: true }); });
  socket.addEventListener('message', event => {
    const message = JSON.parse(event.data);
    if (message.id) {
      const request = pending.get(message.id); if (!request) return;
      clearTimeout(request.timer); pending.delete(message.id);
      message.error ? request.reject(new Error(message.error.message)) : request.resolve(message.result);
    } else if (message.method === 'Page.frameNavigated' && !message.params.frame.parentId) mainNavigations++;
    else if (message.method === 'Page.javascriptDialogOpening') {
      confirmedDialogs++;
      call('Page.handleJavaScriptDialog', { accept: acceptDialog }).catch(() => {});
    } else if (message.method === 'Runtime.exceptionThrown') exceptions.push(message.params.exceptionDetails.text);
    else if (message.method === 'Network.responseReceived' && message.params.type === 'Document') {
      documentDatabase = Object.entries(message.params.response.headers).find(([name]) => name.toLowerCase() === 'x-musagh-test-database')?.[1];
    }
  });
  const target = await call('Target.createTarget', { url: 'about:blank' }, null);
  session = (await call('Target.attachToTarget', { targetId: target.targetId, flatten: true }, null)).sessionId;
  await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable');
  await call('Network.setBlockedURLs', { urls: ['https://*'] }); // Local assets only; no font/provider requests.
  await login('branch'); await navigate('/item.php?id=' + fixture.item);
  check(await evaluate(`!document.querySelector('.item-photo-panel .item-thumb img') && !!document.querySelector('.item-photo-panel .item-thumb svg')`), 'Default placeholder rendered before upload');
  await upload(); await upload();
  check(await evaluate(`document.getElementById('photo-remove').parentElement === document.querySelector('.photo-actions') && document.getElementById('photo-input').closest('.photo-actions') === document.querySelector('.photo-actions')`), 'Change and Remove Photo share a visible action group');
  for (const width of [1440, 390]) {
    await call('Emulation.setDeviceMetricsOverride', { width, height: 1000, deviceScaleFactor: 1, mobile: width < 640 });
    for (const lang of ['ar', 'en']) {
      await call('Network.setCookie', { name: 'musagh_lang', value: lang, url: fixture.base });
      await navigate('/item.php?id=' + fixture.item);
      const shot = await call('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true });
      await writeFile(path.join(artifacts, `item-photo-${lang}-${width}.png`), Buffer.from(shot.data, 'base64'));
      check(await evaluate(`(() => {
        const change = document.querySelector('.photo-actions .file-button').getBoundingClientRect();
        const remove = document.getElementById('photo-remove').getBoundingClientRect();
        const panel = document.querySelector('.item-photo-panel').getBoundingClientRect();
        return Math.abs(change.top - remove.top) < 1 && change.left > panel.left && change.right < panel.right
          && remove.left > panel.left && remove.right < panel.right;
      })()`), `Change and Remove Photo are side by side inside the card: ${lang} ${width}`);
    }
  }
  acceptDialog = false;
  await evaluate(`document.getElementById('photo-remove').click()`);
  check(await evaluate(`!!document.querySelector('.item-photo-panel .item-thumb img')`), 'Cancel confirmation retains photo');
  acceptDialog = true;
  await evaluate(`document.getElementById('photo-remove').click()`);
  await until(`document.readyState === 'complete' && !!document.querySelector('.item-photo-panel .item-thumb svg') && !document.getElementById('photo-remove')`, 'Confirmed removal did not restore placeholder');
  check(await evaluate(`!!document.querySelector('.item-photo-panel .item-thumb svg')`), 'Confirmed removal restores default icon');
  check(confirmedDialogs === 2, 'Both remove attempts required a confirmation dialog');
  await upload();
  await login('manager'); await navigate('/item.php?id=' + fixture.item);
  check(await evaluate(`!!document.getElementById('photo-remove')`), 'Manager has visible Remove Photo action');
  await evaluate(`document.getElementById('photo-remove').click()`);
  await until(`!!document.querySelector('.item-photo-panel .item-thumb svg') && !document.getElementById('photo-remove')`, 'Manager removal UI did not finish');
  await login('viewer'); await navigate('/item.php?id=' + fixture.item);
  check(await evaluate(`!document.getElementById('photo-form') && !document.getElementById('photo-remove')`), 'Unauthorized viewer has no photo controls');

  const routes = {
    branch: ['/inventory.php', '/item.php?id=' + fixture.item, '/item-edit.php?id=' + fixture.item, '/inventory-new.php', '/inventory-import.php',
      '/labels.php?ids=' + fixture.item, '/sales.php', '/invoices.php', '/transfers.php', '/returns.php', '/support.php?id=' + fixture.ticket],
    manager: ['/overview.php', '/branches.php', '/settings.php', '/gold-prices.php', '/inventory.php', '/item.php?id=' + fixture.item,
      '/item-edit.php?id=' + fixture.item, '/approvals.php', '/reports.php', '/sales-reports.php', '/reports-movements.php', '/activity.php',
      '/subscription.php', '/account.php', '/insights.php', '/sales.php', '/invoices.php', '/transfers.php', '/support.php'],
    admin: ['/admin.php', '/admin-shops.php', '/admin-renewals.php', '/admin-subscription.php?shop_id=' + fixture.shop, '/admin-plans.php',
      '/admin-billing-settings.php', '/admin-support.php?ticket=' + fixture.ticket, '/admin-ticket.php?id=' + fixture.ticket, '/account.php'],
  };
  let layouts = 0; const layoutProblems = [];
  for (const [role, paths] of Object.entries(routes)) {
    await login(role);
    for (const width of [1440, 390]) {
      await call('Emulation.setDeviceMetricsOverride', { width, height: 1000, deviceScaleFactor: 1, mobile: width < 640 });
      for (const lang of ['ar', 'en']) {
        await call('Network.setCookie', { name: 'musagh_lang', value: lang, url: fixture.base });
        for (const route of paths) {
          await navigate(route);
          const geometry = await evaluate(`(() => {
            const visible = e => !!e.getClientRects().length;
            const panelProblems = [...document.querySelectorAll('.panel')].filter(visible).filter(e => {
              const s = getComputedStyle(e);
              if (parseFloat(s.paddingInlineStart) >= 12 && parseFloat(s.paddingInlineEnd) >= 12) return false;
              // Intentional edge-to-edge tables and already padded empty-state components.
              return !e.classList.contains('table-wrapper') && !e.querySelector('.empty-state') && !e.matches('.shops-panel,.subs-panel,.account-menu-panel');
            }).map(e => e.id || e.className);
            const inputProblems = [...document.querySelectorAll('.form-input')].filter(visible).filter(e => {
              const s = getComputedStyle(e); return parseFloat(s.paddingInlineStart) < 8 || parseFloat(s.paddingInlineEnd) < 8;
            }).map(e => e.id || e.name);
            return { lang: document.documentElement.lang, dir: document.documentElement.dir,
              overflow: document.documentElement.scrollWidth > innerWidth + 1, panelProblems, inputProblems,
              outside: [...document.querySelectorAll('body *')].filter(visible).filter(e => {
                const r=e.getBoundingClientRect(); return r.right > innerWidth + 1 || r.left < -1;
              }).slice(0, 8).map(e => ({ tag:e.tagName, cls:e.className, width:Math.round(e.getBoundingClientRect().width) })) };
          })()`);
          assert.equal(geometry.lang, lang, 'Page language'); assert.equal(geometry.dir, lang === 'ar' ? 'rtl' : 'ltr', 'Page direction');
          if (geometry.panelProblems.length || geometry.inputProblems.length || geometry.overflow) {
            layoutProblems.push({ role, route, width, lang, ...geometry });
          }
          layouts++;
          if (role === 'branch' && /^\/item(?:-edit)?\.php/.test(route)) {
            const name = `${route.startsWith('/item-edit') ? 'item-edit' : 'item'}-${lang}-${width}.png`;
            const shot = await call('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true });
            await writeFile(path.join(artifacts, name), Buffer.from(shot.data, 'base64'));
          }
        }
      }
    }
  }
  await writeFile(path.join(fixture.root, 'layout-results.json'), JSON.stringify({ layouts, layoutProblems }, null, 2));
  assert.deepEqual(layoutProblems, [], 'Card/input padding and viewport containment across tested layouts');
  check(exceptions.length === 0, 'No uncaught JavaScript exceptions on tested pages');
  console.log(`PASS real Chrome: ${count} navigation/photo checks and ${layouts} Arabic/English desktop/mobile layouts; no failures`);
} finally {
  if (socket?.readyState === WebSocket.OPEN) { try { await call('Browser.close', {}, null); } catch {} socket.close(); }
  chrome.kill();
  await new Promise(resolve => { if (chrome.exitCode !== null || chrome.signalCode !== null) resolve(); else { chrome.once('exit', resolve); setTimeout(resolve, 3000); } });
  await rm(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
}
