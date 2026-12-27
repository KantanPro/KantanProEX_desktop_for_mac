// Mac のアプリに、Apple の「Developer ID Application」証明書で署名する（electron-builder の afterPack）。
//
// 2026-12-27 に自作の証明書から切り替えた。公証（notarytool）を通すには、Hardened Runtime とタイムスタンプ付きの署名が、
// 中の実行ファイル（同梱の PHP も）すべてに要る。
// 証明書は手元のキーチェーンファイル（既定 ~/.kantanpro/dt-codesign/developer-id/、リポジトリの外）に置き、署名のあいだだけ
// キーチェーンの一覧に加える。有効期限は 2028-01-26（タイムスタンプ付きなので、期限までに署名した版はその後も開ける）。
// macOS は「書類」フォルダなどへのアクセスの許可を署名に結び付けて覚えるので、証明書の持ち主（チーム XJDV72BFZ4）を変えないこと。
// ユニバーサル版は x64 と arm64 を別々に作ってから1つにまとめる。まとめる前に署名すると
// 両者のファイルが食い違ってまとめられないので、まとめた後（-temp でない出力）だけ署名する。
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { withKeychain, IDENTITY } = require('./codesign-keychain.js');
const { notarize } = require('./notarize.js');

const ENTITLEMENTS = path.join(__dirname, '..', 'build', 'entitlements');

// Linux: 実行ファイルを kantanproex.bin に改名し、起動用の小さなスクリプトを kantanproex に置く。
// Ubuntu 23.10 以降などは非特権のユーザー名前空間が AppArmor で制限され、AppImage では chrome-sandbox に SUID も
// 付けられないので、Chromium のサンドボックスが立ち上がらず起動できない（画面のプロセスが落ちる）。
// そこで、ユーザー名前空間が使えるとき（kernel.apparmor_restrict_unprivileged_userns が 1 でない・kernel.unprivileged_userns_clone が 0 でない・
// user.max_user_namespaces が 0 でない・unshare --user で実際に作れる）はサンドボックスを有効のまま起動し、使えないときだけ --no-sandbox を付ける。
// main.js の app.commandLine.appendSwitch('no-sandbox') では、先に起動する zygote に効かないので、起動時の引数で渡す。
// 画面が開くのは同梱 PHP の 127.0.0.1 だけで、外部への読み込みは webRequest で止めている。
function wrapLinuxExecutable(context) {
  const name = context.packager.executableName;
  const exe = path.join(context.appOutDir, name);
  fs.renameSync(exe, `${exe}.bin`);
  const script = [
    '#!/bin/sh',
    'dir="$(dirname "$(readlink -f "$0")")"',
    'flag=""',
    'if [ "$(cat /proc/sys/kernel/apparmor_restrict_unprivileged_userns 2>/dev/null)" = "1" ] \\',
    '  || [ "$(cat /proc/sys/kernel/unprivileged_userns_clone 2>/dev/null)" = "0" ] \\',
    '  || [ "$(cat /proc/sys/user/max_user_namespaces 2>/dev/null)" = "0" ]; then',
    '  flag="--no-sandbox"',
    'elif command -v unshare >/dev/null 2>&1 && ! unshare --user true >/dev/null 2>&1; then',
    '  flag="--no-sandbox"',
    'fi',
    `exec "$dir/${name}.bin" $flag "$@"`,
    '',
  ].join('\n');
  fs.writeFileSync(exe, script, { mode: 0o755 });
  console.log(`  • 起動スクリプトを置きました（ユーザー名前空間が使えないときだけ --no-sandbox） ${exe}`);
}

async function signMacApp(app) {
  const { signAsync } = require('@electron/osx-sign');
  const php = path.join(app, 'Contents/Resources/bin/php');
  await withKeychain((keychain) => signAsync({
    app,
    identity: IDENTITY,
    keychain,
    platform: 'darwin',
    type: 'distribution',
    preAutoEntitlements: false,
    preEmbedProvisioningProfile: false,
    optionsForFile: (file) => ({
      hardenedRuntime: true,
      // PHP は正規表現の JIT が実行可能なメモリを使うので、アプリ本体より 1 つ多く許可する
      entitlements: path.join(ENTITLEMENTS, file === php ? 'php.plist' : 'app.plist'),
    }),
  }));
  execFileSync('codesign', ['--verify', '--deep', '--strict', app], { stdio: 'inherit' });
  execFileSync('codesign', ['--verify', '--strict', php], { stdio: 'inherit' });
  console.log(`  • 署名しました（Developer ID） ${app}`);
}

exports.signMacApp = signMacApp;
exports.default = async function afterPack(context) {
  if (context.electronPlatformName === 'linux') return wrapLinuxExecutable(context);
  if (context.electronPlatformName !== 'darwin' || context.appOutDir.endsWith('-temp')) return;
  const app = path.join(context.appOutDir, `${context.packager.appInfo.productFilename}.app`);
  await signMacApp(app);
  notarize(app);
};
