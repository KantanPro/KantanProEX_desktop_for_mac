<?php
/**
 * 配布版の確認に使うデータを用意する（アプリを止めた状態で、同梱の PHP で実行する）。
 *   php scripts/app-check-prep.php <テスト用の userData>
 * **データを書き換えるので、必ずテスト用データに使う。** 先に app-dummy-check でダミーデータを入れておく。
 *
 * 1. 以前の更新で税率が 10% に変わった状態を作る（更新前のバックアップつき。app-tax-check.mjs が使う）
 * 2. 値引きのある受注を作る（単価×数量と金額が違う行。app-order-keep-check.mjs が使う）
 */
$dir = rtrim( $argv[1] ?? '', '/\\' );
$db  = $dir . '/data/kantanpro.sqlite';
if ( ! is_file( $db ) || preg_match( '#(Application Support|AppData[\\\\/]Roaming|\.config)[\\\\/]KantanProEX$#', $dir ) && ! getenv( 'CI' ) ) {
	fwrite( STDERR, "テスト用の userData を指定してください: $dir\n" );
	exit( 1 );
}
$pdo = new PDO( 'sqlite:' . $db );
$pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
$items = 'wp_ktp_order_invoice_items';
$mark  = 'ktp_migration_' . md5( '20250131_fix_null_tax_rates.php' );
$ids   = $pdo->query( "SELECT id FROM $items WHERE tax_rate = 10 ORDER BY id LIMIT 10" )->fetchAll( PDO::FETCH_COLUMN );
if ( count( $ids ) < 10 ) {
	fwrite( STDERR, "請求項目が足りません（先に app-dummy-check を）\n" );
	exit( 1 );
}
$pdo->exec( "UPDATE $items SET tax_rate = NULL WHERE id IN (" . implode( ',', array_slice( $ids, 0, 6 ) ) . ')' );
$pdo->exec( "UPDATE $items SET tax_rate = 0 WHERE id IN (" . implode( ',', array_slice( $ids, 6 ) ) . ')' );
$pdo->exec( "DELETE FROM wp_options WHERE option_name LIKE '%" . md5( '20250131_fix_null_tax_rates.php' ) . "%' OR option_name IN ('ktp_tax_rate_review', 'ktp_dt_tax_review_originals')" );
// 更新前（済みの印が無い）のいちばん新しいバックアップが使われるので、時差に関わらずいちばん後になる名前（明日）で作る
$backup = $dir . '/backups/' . date( 'Y-m-d_His', time() + 86400 );
mkdir( $backup, 0777, true );
$pdo->exec( 'VACUUM INTO ' . $pdo->quote( $backup . '/kantanpro.sqlite' ) );
$pdo->exec( "UPDATE $items SET tax_rate = 10 WHERE id IN (" . implode( ',', $ids ) . ')' );
$ins = $pdo->prepare( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES (?, ?, 'no')" );
$ins->execute( array( $mark, '1' ) );
$ins->execute( array( $mark . '_timestamp', '2026-01-02 09:00:00' ) );

$order = (int) $pdo->query( "SELECT order_id FROM $items WHERE id > " . max( $ids ) . ' ORDER BY id LIMIT 1' )->fetchColumn();
$pdo->exec( "UPDATE $items SET price = 1000, quantity = 2, amount = 1700 WHERE order_id = $order" );
file_put_contents( $dir . '/check.json', json_encode( array( 'ids' => $ids, 'order' => $order ) ) );
echo "用意: 税率 10 件・値引きの受注 $order\n";
