<?php
/**
 * PHP 内蔵サーバー用のルーター（php -S 127.0.0.1:PORT -t site php/router.php）。
 *
 * - 初回セットアップ用ファイル（/ktp-desktop/）・wp-config.php・隠しファイルは外から見せない
 * - 実在するファイル／フォルダはそのまま返し、それ以外は WordPress（index.php）に渡す
 * - Host の確認（DNS リバインディング対策）: Host が 127.0.0.1:<待ち受けポート> / localhost:<待ち受けポート> 以外なら 403。
 *   ただし LAN 共有の窓口（lib/lan.js）経由は、起動ごとの合言葉（X-KTP-LAN。wp-config.php と同じ照合）が合うときだけ通す
 */
$ktp_host  = strtolower( isset( $_SERVER['HTTP_HOST'] ) ? (string) $_SERVER['HTTP_HOST'] : '' );
$ktp_port  = isset( $_SERVER['SERVER_PORT'] ) ? (string) (int) $_SERVER['SERVER_PORT'] : '';
$ktp_lan_s = getenv( 'KTP_LAN_SECRET' );
$ktp_lan_g = isset( $_SERVER['HTTP_X_KTP_LAN'] ) ? (string) $_SERVER['HTTP_X_KTP_LAN'] : '';
$ktp_is_lan = is_string( $ktp_lan_s ) && strlen( $ktp_lan_s ) >= 32 && $ktp_lan_g !== '' && hash_equals( $ktp_lan_s, $ktp_lan_g );
if ( ! $ktp_is_lan && ( $ktp_port === '' || ( $ktp_host !== '127.0.0.1:' . $ktp_port && $ktp_host !== 'localhost:' . $ktp_port ) ) ) {
	http_response_code( 403 );
	header( 'Content-Type: text/plain; charset=utf-8' );
	echo 'Forbidden host';
	exit;
}
unset( $ktp_host, $ktp_port, $ktp_lan_s, $ktp_lan_g, $ktp_is_lan );

$path = rawurldecode( (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) );

if ( preg_match( '#^/(ktp-desktop(/|$)|wp-config\.php$)#', $path ) || strpos( $path, '/.' ) !== false ) {
	http_response_code( 404 );
	exit;
}

$file = $_SERVER['DOCUMENT_ROOT'] . $path;
if ( $path !== '/' && file_exists( $file ) ) {
	return false;
}

// 無い静的ファイル（.js / .css / 画像など）は WordPress に渡さず 404 にする。
// 渡すと WordPress の HTML が返り、<script> として読まれて構文エラーになる
if ( preg_match( '#\.(js|css|map|png|jpe?g|gif|webp|svg|ico|woff2?|ttf|eot|json|txt|pdf)$#i', $path ) ) {
	http_response_code( 404 );
	exit;
}

$_SERVER['SCRIPT_NAME']     = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $_SERVER['DOCUMENT_ROOT'] . '/index.php';
require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
