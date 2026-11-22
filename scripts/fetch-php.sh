#!/usr/bin/env bash
# 静的ビルドの PHP（static-php-cli の common 版）を取得して bin/php に置く。
# 使い方: scripts/fetch-php.sh [universal|x86_64|aarch64]   既定は universal
# universal は Intel 用と Apple シリコン用を lipo で1つにまとめる（配布はユニバーサル版。2026-11-03〜）
set -euo pipefail
cd "$(dirname "$0")/.."
ARCH="${1:-universal}"
VER="8.3.32"
# ダウンロードしたファイルの SHA-256（固定値。版を上げるときは新しいファイルから計算して差し替える。2026-11-22 に取得し直しても一致を確認済み）
# static-php.dev は公式のハッシュ一覧を出していないため、固定値は「取得元から 2 回取って一致した値」
sha_for() {
  case "$1" in
    x86_64)  echo "aad1365eb29a6788c59494d39bc71ef5f72a8a384495b0d6004007a768449f8b" ;;
    aarch64) echo "1cc8148750bd1722031daba1618825a8b7d0a3830bb92c50d8dd844a1dcfb306" ;;
    *) echo "固定の SHA-256 がありません: $1" >&2; exit 1 ;;
  esac
}
verify() { # verify <file> <arch>
  echo "$(sha_for "$2")  $1" | shasum -a 256 -c - >/dev/null || { echo "SHA-256 が一致しません: $1（ダウンロードを削除します）" >&2; rm -f "$1"; exit 1; }
}
URL="https://dl.static-php.dev/static-php-cli/common/php-${VER}-cli-macos-${ARCH}.tar.gz"
mkdir -p bin work/dl
if [ "$ARCH" = universal ]; then
  for a in x86_64 aarch64; do
    curl -fsSL -m 300 -o "work/dl/php-${a}.tar.gz" "https://dl.static-php.dev/static-php-cli/common/php-${VER}-cli-macos-${a}.tar.gz"
    verify "work/dl/php-${a}.tar.gz" "$a"
    mkdir -p "work/php-${a}" && tar xzf "work/dl/php-${a}.tar.gz" -C "work/php-${a}"
  done
  lipo -create work/php-x86_64/php work/php-aarch64/php -output bin/php
else
  curl -fsSL -m 300 -o "work/dl/php-${ARCH}.tar.gz" "$URL"
  verify "work/dl/php-${ARCH}.tar.gz" "$ARCH"
  tar xzf "work/dl/php-${ARCH}.tar.gz" -C bin
fi
chmod +x bin/php
# ダウンロードしたバイナリは Gatekeeper の隔離属性が付くことがあるので外す
xattr -d com.apple.quarantine bin/php 2>/dev/null || true
bin/php -v | head -1
bin/php -m | tr '\n' ' ' | head -c 900; echo
