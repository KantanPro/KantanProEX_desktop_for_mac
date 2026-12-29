// 起動中のアプリ（ポートは引数、既定 9556）で、受注書を開いただけで金額が変わらないこと、
// 今日の受注を 1 件消したあとも新しい受注を作れることを確かめる。先に scripts/app-check-prep.php でデータを用意する。
// 使い方: node scripts/app-order-keep-check.mjs <ポート> <app-check-prep が書いた check.json>
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
const { chromium } = createRequire(process.env.KTP_PLAYWRIGHT || '/Users/kantanpro/Desktop/PromoStudio/package.json')('playwright');
const browser = await chromium.connectOverCDP(`http://127.0.0.1:${process.argv[2] || '9556'}`);
let page; // 起動した直後は、まだ「起動しています」の画面のことがある
for (let i = 0; i < 40 && !page; i++) {
  page = browser.contexts().flatMap((c) => c.pages()).find((p) => p.url().startsWith('http://127.0.0.1:'));
  if (!page) await new Promise((r) => setTimeout(r, 500));
}
page.setDefaultTimeout(20000); page.on('dialog', (d) => d.accept().catch(() => {}));
const base = new URL(page.url()).origin; const { order } = JSON.parse(readFileSync(process.argv[3], 'utf8'));
const ok = (name, good, detail = '') => console.log(`${good ? '✓' : '!'} ${name} ${detail}`);
const amounts = () => page.locator('.invoice-items-table input[name*="[amount]"]').evaluateAll((e) => e.map((i) => Number(i.value)));
const saved = []; page.on('request', (r) => { const d = r.postData() || ''; if (/auto_save_item/.test(d) && new URLSearchParams(d).get('item_type') === 'invoice') saved.push(new URLSearchParams(d).get('field_value')); });
const open = async () => { await page.goto(`${base}/?tab_name=order&order_id=${order}`, { waitUntil: 'load' }); await page.waitForTimeout(2500); };
await open(); await open(); const now = await amounts();
ok('開いただけで値引き後の金額が残る', now.length > 0 && now.every((a) => a === 1700) && saved.length === 0, `金額 ${now.join(',')}・保存 ${saved.length} 回`);
const make = async () => {
  await page.goto(`${base}/?tab_name=client`, { waitUntil: 'load' });
  await Promise.all([page.waitForURL(/tab_name=order/), page.locator('#createOrderButton').click()]); await page.waitForTimeout(800);
  return Number(await page.locator('input[name="order_id"]').first().inputValue().catch(() => 0));
};
const a = await make(); const b = await make(); ok('受注書を 2 件作る', a > 0 && b > a, `${a}, ${b}`);
await page.goto(`${base}/?tab_name=order&order_id=${a}`, { waitUntil: 'load' });
await Promise.all([page.waitForNavigation(), page.locator('form:has(input[name="delete_order"]) button[type="submit"]').first().click()]).catch((e) => ok('受注書を削除', false, e.message.split('\n')[0]));
const c = await make(); ok('1 件消したあとも作れる', c > b, `${c}`);
await browser.close();
