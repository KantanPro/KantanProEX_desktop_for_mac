#!/usr/bin/env bash
# Windows 版に同梱するものを取得する（Mac / Windows どちらで実行してもよい）。
#   bin-win/        公式の PHP 8.3（NTS・x64）。拡張は ext/ の DLL で、lib/php.js が起動時に読み込む
#   bin-win/cacert.pem  メール送信（SMTP の TLS）で使う CA 証明書
#   build/vc_redist.x64.exe  PHP が必要とする VC++ ランタイム。インストーラーが、無い PC にだけ入れる
# （Windows 用の「静的ビルド」の PHP は拡張が足りない（mbstring・openssl・zip・pdo_sqlite が無い）ので使わない）
set -euo pipefail
cd "$(dirname "$0")/.."
VER="8.3.35"
# 固定値（2026-11-22。取得元の archives から取り直しても一致を確認。php.net の現行の一覧 sha256sum.txt には 8.3.35 がもう載っていないので、公式の一覧との突き合わせはできていない。
# 版を上げるときは https://downloads.php.net/~windows/releases/sha256sum.txt の値を使う）
SHA="25a8e2ac9ff30f1d768d1447c09a600617fa6e6082729f6e95f008b59c91fe45"
mkdir -p work/dl bin-win build
# 古い版は releases/ から archives/ へ移るので、両方を試す
[ -s "work/dl/php-${VER}-win.zip" ] || curl -fsSL -m 400 -o "work/dl/php-${VER}-win.zip" "https://downloads.php.net/~windows/releases/php-${VER}-nts-Win32-vs16-x64.zip" \
  || curl -fsSL -m 400 -o "work/dl/php-${VER}-win.zip" "https://downloads.php.net/~windows/releases/archives/php-${VER}-nts-Win32-vs16-x64.zip"
echo "${SHA}  work/dl/php-${VER}-win.zip" | shasum -a 256 -c - >/dev/null || { echo "SHA-256 が一致しません（ダウンロードを削除します）" >&2; rm -f "work/dl/php-${VER}-win.zip"; exit 1; }
rm -rf bin-win && mkdir -p bin-win
unzip -q -o "work/dl/php-${VER}-win.zip" -d bin-win
# 使わないものを外す（開発用ヘッダ・サンプル・CGI など）
rm -rf bin-win/dev bin-win/extras bin-win/php-cgi.exe bin-win/phar.phar.bat bin-win/pharcommand.phar bin-win/deplister.exe bin-win/README.md bin-win/news.txt
# CA 証明書は curl.se が公開する SHA-256（cacert.pem.sha256）と照合する。内容が日々変わるので固定値にはしない。
# 公式の値が取れないとき（オフライン）は、すでにある分をそのまま使う
CA_SHA="$(curl -fsSL -m 30 https://curl.se/ca/cacert.pem.sha256 2>/dev/null | awk '{print $1}')" || CA_SHA=""
if [ -n "$CA_SHA" ]; then
  echo "${CA_SHA}  work/dl/cacert.pem" | shasum -a 256 -c - >/dev/null 2>&1 || {
    curl -fsSL -m 60 -o work/dl/cacert.pem https://curl.se/ca/cacert.pem
    echo "${CA_SHA}  work/dl/cacert.pem" | shasum -a 256 -c - >/dev/null || { echo "cacert.pem の SHA-256 が curl.se の値と一致しません" >&2; rm -f work/dl/cacert.pem; exit 1; }
  }
else
  [ -s work/dl/cacert.pem ] || { echo "cacert.pem を確かめられません（curl.se に届きません）" >&2; exit 1; }
fi
cp work/dl/cacert.pem bin-win/cacert.pem
[ -s build/vc_redist.x64.exe ] || curl -fsSL -m 300 -L -o build/vc_redist.x64.exe https://aka.ms/vs/17/release/vc_redist.x64.exe
test -f bin-win/php.exe && test -f bin-win/ext/php_pdo_sqlite.dll && test -f bin-win/ext/php_mbstring.dll
echo "PHP ${VER} (Windows) → bin-win/  ($(du -sh bin-win | cut -f1))"
echo "VC++ ランタイム → build/vc_redist.x64.exe ($(du -h build/vc_redist.x64.exe | cut -f1))"
