// Apple の公証（notarytool）と、結果の貼り付け（stapler）。Mac 版のビルドの途中で呼ばれる:
//   - scripts/after-pack.js … 署名したアプリ（.app）
//   - package.json の afterAllArtifactBuild … できあがった dmg
// アプリと dmg の両方に貼り付けるのは、ネットにつながっていない Mac でも警告なしで開けるようにするため。
// 認証情報は、ログインキーチェーンの notarytool のプロファイル「kantanpro-notary」（Apple のアプリ用パスワード）。
// 手元で試すだけのビルドは KTP_SKIP_NOTARIZE=1 で飛ばせる（配布には使わない）。
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { withKeychain, IDENTITY } = require('./codesign-keychain.js');

const PROFILE = process.env.KTP_NOTARY_PROFILE || 'kantanpro-notary';

function submit(file) {
  let out = '';
  // 遅い回線では、アップロードが途中で切れる（deadlineExceeded）。結果が返らなかったときだけ、送り直す
  for (let n = 1; !out; n++) {
    try {
      out = execFileSync('xcrun', ['notarytool', 'submit', file, '--keychain-profile', PROFILE, '--wait', '--timeout', '60m', '--output-format', 'json', ...(n % 2 ? [] : ['--no-s3-acceleration'])], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] });
    } catch (e) {
      out = e.stdout || '';
      if (!out && n >= 5) throw e;
      if (!out) console.log(`  • 公証への送信が途中で切れたので、送り直します（${n + 1} 回目）`);
    }
  }
  const r = JSON.parse(out);
  if (r.status === 'Accepted') return;
  if (r.id) { try { execFileSync('xcrun', ['notarytool', 'log', r.id, '--keychain-profile', PROFILE], { stdio: 'inherit' }); } catch { /* 理由が取れなくても下で止める */ } }
  throw new Error(`公証が通りませんでした（${r.status || r.message || '不明'}）: ${file}`);
}

/** .app か .dmg を公証に出し、通ったら貼り付けて確かめる */
function notarize(target) {
  if (process.env.KTP_SKIP_NOTARIZE === '1') { console.log(`  • 公証を飛ばしました（KTP_SKIP_NOTARIZE=1） ${target}`); return; }
  console.log(`  • 公証に出しています（数分かかります） ${target}`);
  if (target.endsWith('.app')) {
    const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'ktp-notary-'));
    try {
      const zip = path.join(tmp, 'app.zip');
      execFileSync('ditto', ['-c', '-k', '--keepParent', target, zip]);
      submit(zip);
    } finally { fs.rmSync(tmp, { recursive: true, force: true }); }
  } else submit(target);
  execFileSync('xcrun', ['stapler', 'staple', target], { stdio: 'inherit' });
  execFileSync('xcrun', ['stapler', 'validate', target], { stdio: 'inherit' });
  console.log(`  • 公証が通りました ${target}`);
}

exports.notarize = notarize;
/** electron-builder の afterAllArtifactBuild。dmg に署名して公証に出す（Windows・Linux のビルドでは何もしない） */
exports.default = async function afterAllArtifactBuild(result) {
  for (const dmg of result.artifactPaths.filter((p) => p.endsWith('.dmg'))) {
    await withKeychain((keychain) => execFileSync('codesign', ['--force', '--timestamp', '--sign', IDENTITY, '--keychain', keychain, dmg], { stdio: 'inherit' }));
    notarize(dmg);
  }
  return [];
};
