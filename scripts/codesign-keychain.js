// 署名用のキーチェーン（既定 ~/.kantanpro/dt-codesign/developer-id/、リポジトリの外）を、処理のあいだだけ一覧に加える
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const DIR = process.env.KTP_CODESIGN_DIR || path.join(os.homedir(), '.kantanpro', 'dt-codesign', 'developer-id');
const KEYCHAIN = path.join(DIR, 'developer-id.keychain-db');
exports.IDENTITY = '80C437476F7DDFC27529F02222F01974A89DB2F7'; // Developer ID Application: KATSUMI NONAKA (XJDV72BFZ4)・2028-01-26 まで

const security = (args) => execFileSync('security', args, { encoding: 'utf8' });

exports.withKeychain = async function withKeychain(fn) {
  if (!fs.existsSync(KEYCHAIN)) throw new Error(`署名用のキーチェーンがありません: ${KEYCHAIN}`);
  const before = security(['list-keychains', '-d', 'user']).split('\n').map((s) => s.trim().replace(/^"|"$/g, '')).filter(Boolean);
  try {
    security(['list-keychains', '-d', 'user', '-s', ...before, KEYCHAIN]);
    security(['unlock-keychain', '-p', fs.readFileSync(path.join(DIR, 'keychain-password.txt'), 'utf8').trim(), KEYCHAIN]);
    return await fn(KEYCHAIN);
  } finally {
    security(['list-keychains', '-d', 'user', '-s', ...before]);
  }
};
