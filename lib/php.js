// 同梱 PHP の実行（wp-cli・内蔵サーバー）
const { spawn, execFile } = require('node:child_process');
const net = require('node:net');
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const { t } = require('./i18n');

const IS_WIN = process.platform === 'win32';
// Windows の公式 PHP は拡張が DLL（ext/）なので、読み込む拡張を明示する（mbstring は exif より先）
const WIN_EXTENSIONS = ['mbstring', 'openssl', 'curl', 'fileinfo', 'exif', 'gd', 'pdo_sqlite', 'sqlite3', 'zip', 'bz2', 'ftp', 'gmp', 'sockets'];

const PHP_INI = ['-d', 'memory_limit=512M', '-d', 'upload_max_filesize=64M', '-d', 'post_max_size=64M', '-d', 'max_execution_time=300', '-d', 'display_errors=0', '-d', 'date.timezone=Asia/Tokyo'];

/** PHP に渡す設定（-d）。Windows では拡張の場所と CA 証明書も入れる */
function phpArgs(paths) {
  const args = [...PHP_INI];
  if (IS_WIN) {
    const dir = path.dirname(paths.php);
    args.push('-d', `extension_dir=${path.join(dir, 'ext')}`);
    for (const e of WIN_EXTENSIONS) args.push('-d', `extension=${e}`);
    const ca = path.join(dir, 'cacert.pem');
    if (fs.existsSync(ca)) args.push('-d', `openssl.cafile=${ca}`, '-d', `curl.cainfo=${ca}`);
  }
  return args;
}

// サーバーにだけ渡す KTP_DESKTOP_BACKUPS: バックアップの場所（mu-plugin の tax-review.php が更新前の税率を読む）
/** PHP 側（mu-plugin）が画面の表記を切り替えるために見る環境変数 */
// KTP_DESKTOP_VERSION: アプリ（デスクトップ版）の版数。画面のヘッダー・フッターには、中の KantanProEX 本体の版数（1.4.x）ではなくこちらを出す
// KTP_DESKTOP_LANG: 表示言語（ja / en。lib/i18n.js）。mu-plugin の i18n.php が WordPress のロケールにする
const PHP_ENV = {
  KTP_DESKTOP_OS: IS_WIN ? 'Windows' : process.platform === 'linux' ? 'Linux' : 'Mac',
  KTP_DESKTOP_VERSION: require('../package.json').version,
  get KTP_DESKTOP_LANG() {
    return require('./i18n').lang();
  },
};

/** wp-cli を実行して標準出力を返す（失敗したら例外） */
function wpCli(paths, args, extraEnv = {}) {
  const phar = path.join(paths.site, 'ktp-desktop', 'wp-cli.phar');
  return new Promise((resolve, reject) => {
    execFile(
      paths.php,
      [...phpArgs(paths), '-d', 'memory_limit=-1', phar, `--path=${paths.site}`, ...args],
      { env: { ...process.env, ...PHP_ENV, ...extraEnv }, windowsHide: true, maxBuffer: 20 * 1024 * 1024, timeout: 300000 },
      (err, stdout, stderr) => {
        if (err) {
          err.message += `\nwp ${args.join(' ')}\n${stderr}`;
          reject(err);
        } else {
          resolve(stdout.trim());
        }
      },
    );
  });
}

/** 空いているポートを探す（希望ポートが使用中なら OS に任せる） */
function findPort(preferred) {
  const tryPort = (port) =>
    new Promise((resolve) => {
      const srv = net.createServer();
      srv.once('error', () => resolve(null));
      srv.listen(port, '127.0.0.1', () => {
        const p = srv.address().port;
        srv.close(() => resolve(p));
      });
    });
  return tryPort(preferred).then((p) => p || tryPort(0));
}

/** 応答が返るまで待つ */
function waitForServer(url, timeoutMs = 20000) {
  const start = Date.now();
  return new Promise((resolve, reject) => {
    const attempt = () => {
      const req = http.get(url, (res) => {
        res.resume();
        resolve();
      });
      req.on('error', () => {
        if (Date.now() - start > timeoutMs) reject(new Error(t('PHP サーバーが起動しませんでした')));
        else setTimeout(attempt, 200);
      });
      req.setTimeout(5000, () => req.destroy());
    };
    attempt();
  });
}

/** 内蔵サーバーを起動する。戻り値の stop() で子プロセスごと止める */
// onUnexpectedExit(code, signal): stop() を呼ばずに PHP が終了したとき（落ちたとき）に呼ばれる
async function startServer(paths, port, lanSecret = '', voiceSecret = '', onUnexpectedExit = null) {
  fs.mkdirSync(paths.logs, { recursive: true });
  const log = fs.openSync(path.join(paths.logs, 'php-server.log'), 'a');
  const child = spawn(
    paths.php,
    [...phpArgs(paths), '-d', `error_log=${path.join(paths.logs, 'php-error.log')}`, '-d', 'log_errors=1', '-S', `127.0.0.1:${port}`, '-t', paths.site, paths.router],
    {
      // ワーカーは fork された子プロセスなので、プロセスグループごと止められるよう detached にする
      // （Windows では detached にするとコンソール窓が出るので使わず、taskkill で子ごと止める。
      //  Windows の内蔵サーバーは同時処理（ワーカー）に未対応で 1 本で動く）
      detached: !IS_WIN,
      windowsHide: true,
      stdio: ['ignore', log, log],
      env: { ...process.env, ...PHP_ENV, PHP_CLI_SERVER_WORKERS: '4', KTP_LAN_SECRET: lanSecret, KTP_VOICE_SECRET: voiceSecret, KTP_DESKTOP_BACKUPS: paths.backups },
    },
  );
  let exited = false;
  let stopping = false;
  let started = false;
  child.on('exit', (code, signal) => {
    exited = true;
    // 起動に成功したあとで、stop() を呼んでいないのに終了した = 異常終了
    if (started && !stopping && onUnexpectedExit) {
      try {
        onUnexpectedExit(code, signal);
      } catch {}
    }
  });
  const baseUrl = `http://127.0.0.1:${port}`;

  const stop = () =>
    new Promise((resolve) => {
      stopping = true;
      if (exited) return resolve();
      child.once('exit', () => resolve());
      if (IS_WIN) {
        execFile('taskkill', ['/pid', String(child.pid), '/T', '/F'], () => resolve());
        return;
      }
      try {
        process.kill(-child.pid, 'SIGTERM');
      } catch {
        resolve();
      }
      setTimeout(() => {
        try {
          process.kill(-child.pid, 'SIGKILL');
        } catch {}
        resolve();
      }, 3000);
    });
  try {
    await waitForServer(`${baseUrl}/wp-login.php`);
  } catch (e) {
    // 起動が間に合わなかったときも、立ち上がりかけの PHP を残さない（残ると 47321 を握ったまま、アプリ終了後も居座る。2026-11-14 に実害）
    await stop();
    throw e;
  }
  started = true;
  return { baseUrl, stop, child };
}

module.exports = { wpCli, findPort, startServer, PHP_INI, phpArgs, PHP_ENV, IS_WIN };
