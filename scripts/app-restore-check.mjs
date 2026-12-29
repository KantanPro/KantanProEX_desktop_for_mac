// 起動中のアプリ（ポートは引数、既定 9556）で、バックアップ画面のリストアを往復させて確かめる。
// **データを入れ替えるので、必ずテスト用データ（KTP_TEST_USER_DATA）で起動したアプリに使う。**
// 書き出し → 書き換えた内容を復元 → 元の内容を復元 → 途中で失敗するファイル（今のデータが残ること）
import { createRequire } from 'node:module';
const require = createRequire('/Users/kantanpro/Desktop/PromoStudio/package.json');
const { chromium } = require('playwright');
const browser = await chromium.connectOverCDP(`http://127.0.0.1:${process.argv[2] || '9556'}`);
const page = browser.contexts().flatMap((c) => c.pages()).find((p) => p.url().startsWith('http://127.0.0.1:'));
const base = new URL(page.url()).origin;
const url = `${base}/wp-admin/admin.php?page=ktp-data-tools`;
let dialogs = 0;
page.on('dialog', async (d) => { dialogs++; await d.accept().catch(() => {}); });
const open = async () => { await page.goto(url, { waitUntil: 'domcontentloaded' }); await page.waitForSelector('#ktp-restore-form'); };
const dump = async (format = 'json') => {
  await open();
  return page.evaluate(async (f) => {
    const form = document.querySelector('#ktp_export_format').form;
    const d = new FormData(form); d.set('format', f);
    return (await fetch(form.getAttribute('action'), { method: 'POST', body: d })).text();
  }, format);
};
const restore = async (text, format = 'json') => {
  await open(); dialogs = 0;
  await page.selectOption('#ktp_import_format', format);
  await page.setInputFiles('input[name=ktp_import_file]', { name: `t.${format}`, mimeType: 'text/plain', buffer: Buffer.from(text) });
  await page.click('#ktp-restore-button', { noWaitAfter: true });
  await page.waitForSelector('.ktp-admin-wrap .notice.is-dismissible', { timeout: 60000 });
  return (await page.locator('.ktp-admin-wrap .notice.is-dismissible').first().innerText()).split('\n')[0];
};
const tables = (t, blank) => JSON.stringify(JSON.parse(t).tables, (k, v) => (blank && v === null ? '' : v));
const report = (name, message, same) => console.log(`${same && dialogs === 1 ? '✓' : '!'} ${name}: 確認${dialogs}回・${message}・中身${same ? '一致' : '不一致'}`);

const original = await dump();
const csv = await dump('csv');
const changed = JSON.parse(original);
const find = (n) => Object.keys(changed.tables).find((t) => t.endsWith(n));
const clients = changed.tables[find('ktp_client')];
if (clients.length < 2) { console.log('! 顧客が 2 件以上必要です（先に app-dummy-check を）'); process.exit(1); }
clients[0].memo = '1行目\n2行目,"引用" \\円\\';
clients.pop();
const changedText = JSON.stringify(changed);
report('書き換えた内容', await restore(changedText), tables(await dump()) === tables(changedText));
report('CSV', await restore(csv, 'csv'), tables(await dump(), true) === tables(original, true));
const changedCsv = (await restore(changedText), await dump('csv'));
await restore(original);
report('改行入りの CSV', await restore(changedCsv, 'csv'), tables(await dump(), true) === tables(changedText, true));
report('元の内容', await restore(original), tables(await dump()) === tables(original));
const broken = JSON.parse(original); const s = broken.tables[find('ktp_client')]; s[1].id = s[0].id;
report('途中で失敗するファイル', await restore(JSON.stringify(broken)), tables(await dump()) === tables(original));
await page.goto(`${base}/`, { waitUntil: 'domcontentloaded' });
await browser.close();
