<?php
/**
 * 本体の「税率の確認」（以前の更新で 10% に変わった請求項目を戻す画面）を、デスクトップ版向けに補う。
 *
 * 1. 書類フォルダのバックアップから、更新前の税率を読む。
 *    「更新前」は日時ではなく、バックアップの中に移行の済みの印が無いことで見分ける（時計や時差に左右されない）。
 * 2. 管理画面のお知らせは普段の画面では見えないので、アプリの一番上に帯を出す。
 *
 * 本体は、請求項目の更新日時から変わった行を見つけるが、デスクトップ版の表（SQLite）は更新日時が自動では変わらない。
 * そのためバックアップがほぼ唯一の手がかりになる。バックアップは 30 回分で古いものから消えるので、
 * 最初に読めたときに元の税率をデータベースに控え、次からはそれを使う。
 *
 * バックアップの場所は本体（Electron の lib/php.js）が環境変数 KTP_DESKTOP_BACKUPS で渡す。読むだけで、書き込まない。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 更新前のいちばん新しいバックアップから、税率なし・0% だった請求項目を読む。
 *
 * @return array<int, array{order_id: int, rate: float|null}>
 */
function ktp_dt_tax_review_originals() {
	$mark  = 'ktp_migration_' . md5( '20250131_fix_null_tax_rates.php' );
	$run   = (string) get_option( $mark . '_timestamp', '' );
	$saved = get_option( 'ktp_dt_tax_review_originals' );
	if ( is_array( $saved ) && isset( $saved['run'], $saved['items'] ) && $saved['run'] === $run ) {
		return $saved['items'];
	}
	$dir = (string) getenv( 'KTP_DESKTOP_BACKUPS' );
	if ( '' === $dir || ! is_dir( $dir ) || ! class_exists( 'PDO' ) ) {
		return array();
	}
	$names = array_filter(
		(array) scandir( $dir ),
		function ( $name ) use ( $dir ) {
			return preg_match( '/^\d{4}-\d{2}-\d{2}_\d{6}$/', $name ) && is_file( $dir . '/' . $name . '/kantanpro.sqlite' );
		}
	);
	rsort( $names );

	global $wpdb;
	$marks = array(
		$mark,
		'ktpwp_migration_' . md5( '20250131_fix_null_tax_rates.php' ),
	);
	foreach ( $names as $name ) {
		try {
			$pdo = new PDO( 'sqlite:' . $dir . '/' . $name . '/kantanpro.sqlite', null, null, array( PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY ) );
			$pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
			$st = $pdo->prepare( "SELECT COUNT(*) FROM `{$wpdb->options}` WHERE option_name IN (?, ?)" );
			$st->execute( $marks );
			if ( (int) $st->fetchColumn() > 0 ) {
				continue; // 更新の後のバックアップ
			}
			$out = array();
			foreach ( $pdo->query( "SELECT id, order_id, tax_rate FROM `{$wpdb->prefix}ktp_order_invoice_items` WHERE tax_rate IS NULL OR tax_rate = 0", PDO::FETCH_ASSOC ) as $row ) {
				$out[ (int) $row['id'] ] = array(
					'order_id' => (int) $row['order_id'],
					'rate'     => null === $row['tax_rate'] ? null : 0.0,
				);
			}
			update_option(
				'ktp_dt_tax_review_originals',
				array(
					'run'   => $run,
					'items' => $out,
				),
				false
			);
			return $out;
		} catch ( Throwable $e ) {
			continue; // 壊れている・読めないバックアップは飛ばす
		}
	}
	return array();
}
add_filter( 'ktpwp_tax_rate_review_originals', 'ktp_dt_tax_review_originals' );

/**
 * アプリの一番上の帯。閉じたら、件数が変わるまで出さない（「設定」の「税率の確認」からはいつでも開ける）。
 */
add_action(
	'wp_footer',
	function () {
		if ( is_admin() || ! is_user_logged_in() || defined( 'KTP_DESKTOP_LAN_REQUEST' ) || ! class_exists( 'KTPWP_Tax_Rate_Review' ) ) {
			return;
		}
		$count = KTPWP_Tax_Rate_Review::notice_count();
		if ( ! $count ) {
			return;
		}
		?>
<style id="ktp-dt-tax-review-style">
	#ktp-dt-tax-review { box-sizing: border-box; width: 100%; padding: 6px 40px 6px 12px; background: #fef9e7; border-bottom: 1px solid #e0b93a; color: #5c4400; font-size: 13px; line-height: 1.6; text-align: center; position: relative; }
	#ktp-dt-tax-review a { color: #5c4400; font-weight: bold; text-decoration: underline; margin-left: 8px; }
	#ktp-dt-tax-review button { position: absolute; top: 50%; right: 8px; transform: translateY(-50%); border: 0; background: transparent; color: #5c4400; font-size: 18px; line-height: 1; cursor: pointer; padding: 2px 6px; }
	@media print { #ktp-dt-tax-review { display: none !important; } }
</style>
<script id="ktp-dt-tax-review-script">
(function () {
	var count = <?php echo wp_json_encode( (string) $count ); ?>;
	var KEY = 'ktpDtTaxReviewDismissed';
	function start() {
		try { if (localStorage.getItem(KEY) === count) { return; } } catch (e) { /* 覚えられないときは毎回出す */ }
		var bar = document.createElement('div');
		bar.id = 'ktp-dt-tax-review';
		bar.setAttribute('role', 'note');
		bar.appendChild(document.createTextNode(<?php echo wp_json_encode( KTPWP_Tax_Rate_Review::notice_text( $count ) ); ?>));
		var a = document.createElement('a');
		a.href = <?php echo wp_json_encode( KTPWP_Tax_Rate_Review::page_url() ); ?>;
		a.textContent = <?php echo wp_json_encode( __( '税率を確認する', 'ktpwp' ) ); ?>;
		bar.appendChild(a);
		var b = document.createElement('button');
		b.type = 'button';
		b.setAttribute('aria-label', <?php echo wp_json_encode( ktp_dt__( '閉じる' ) ); ?>);
		b.textContent = '\u00d7';
		b.addEventListener('click', function () {
			try { localStorage.setItem(KEY, count); } catch (e) { /* 覚えられなくても帯は消す */ }
			bar.remove();
		});
		bar.appendChild(b);
		var header = document.querySelector('.ktp_header');
		if (header && header.parentNode) { header.parentNode.insertBefore(bar, header); } else { document.body.insertBefore(bar, document.body.firstChild); }
	}
	if ('loading' === document.readyState) { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
</script>
		<?php
	},
	98
);
