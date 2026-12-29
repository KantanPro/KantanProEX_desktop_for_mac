// 起動中のアプリ（ポートは引数、既定 9556）で「税率の確認」を試す。先に scripts/app-check-prep.php でデータを用意する。
// 帯 → 画面 → 1 件だけ残して戻す → 取り消す → 全部戻す → 帯が消える
import { createRequire } from 'node:module';
const { chromium } = createRequire(process.env.KTP_PLAYWRIGHT || '/Users/kantanpro/Desktop/PromoStudio/package.json')('playwright');
const browser = await chromium.connectOverCDP(`http://127.0.0.1:${process.argv[2] || '9556'}`);
let page; // 起動した直後は、まだ「起動しています」の画面のことがある
for (let i = 0; i < 40 && !page; i++) {
  page = browser.contexts().flatMap((c) => c.pages()).find((p) => p.url().startsWith('http://127.0.0.1:'));
  if (!page) await new Promise((r) => setTimeout(r, 500));
}
page.setDefaultTimeout(20000);
const base = new URL(page.url()).origin; const errors = [];
page.on('pageerror', (e) => errors.push(e.message)); page.on('dialog', (d) => d.accept().catch(() => {}));
const ok = (name, good, detail = '') => console.log(`${good ? '✓' : '!'} ${name} ${detail}`);
const bar = page.locator('#ktp-dt-tax-review'); const boxes = page.locator('input[name="items[]"]');
const press = (selector) => Promise.all([page.waitForNavigation(), page.locator(selector).first().click()]);
await page.goto(`${base}/`, { waitUntil: 'load' });
ok('帯が出る', await bar.count() === 1, (await bar.count()) ? (await bar.innerText()).replace(/\s+/g, ' ') : '');
await Promise.all([page.waitForURL(/tax-rate-review/), bar.locator('a').click()]);
ok('変わった 10 件が出る', await boxes.count() === 10, String(await boxes.count()));
await page.locator('.ktp-tax-review-all').first().check(); await boxes.first().uncheck(); await press('.ktp-tax-review-form button[value=restore]');
ok('選んだ 9 件だけ戻る', await boxes.count() === 1, (await page.locator('.notice-success').innerText()).trim());
await press('button[value^="undo"]'); ok('取り消せる', await boxes.count() === 10);
await page.locator('.ktp-tax-review-all').first().check(); await press('.ktp-tax-review-form button[value=restore]');
ok('全部戻る', await boxes.count() === 0);
await page.goto(`${base}/`, { waitUntil: 'load' }); ok('帯が消える', await bar.count() === 0); ok('画面のエラーなし', errors.length === 0, errors.join(' / '));
await browser.close();
