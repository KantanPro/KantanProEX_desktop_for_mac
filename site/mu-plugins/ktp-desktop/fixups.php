<?php
/**
 * 一度だけ行うデータの手直し。
 *
 * - 会社情報の <br />: 0.2.1 までの KantanBiz 取り込みは、会社情報の改行を <br /> にして保存していた。
 *   プラグインは会社情報をメールの署名にそのまま入れるので、メール本文に <br /> が出ていた。
 *   「各行の終わりに <br /> が付いているだけ」（取り込みが作った形）のときだけ取り除く。自分で HTML を書いた会社情報には触れない。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'init',
	function () {
		if ( get_option( 'ktp_desktop_fixup_company_info_br' ) ) {
			return;
		}
		$general = get_option( 'ktp_general_settings', array() );
		if ( is_array( $general ) && ! empty( $general['company_info'] ) ) {
			$info     = (string) $general['company_info'];
			$stripped = preg_replace( '/<br\s*\/?>(\r?\n)/i', '$1', $info );
			// 取り除いたあとに HTML タグが残っていなければ、取り込みが作った形とみなして保存する
			if ( $stripped !== $info && $stripped === wp_strip_all_tags( $stripped ) ) {
				$general['company_info'] = $stripped;
				update_option( 'ktp_general_settings', $general );
			}
		}
		update_option( 'ktp_desktop_fixup_company_info_br', 1, true );
	},
	5
);

/**
 * KantanProEX を使ってよいユーザーか。本体の ktpwp_current_user_can_access()（edit_others_posts || ktpwp_access）に合わせる。
 * 本体が古い・無効で関数が無いときは同じ条件で自前に判定する（LAN スタッフは editor ロール + ktpwp_access）。
 * 呼ぶのは実行時（フック内）なので、本体の読み込み順には依存しない。
 */
function ktp_dt_can_access() {
	if ( function_exists( 'ktpwp_current_user_can_access' ) ) {
		return (bool) ktpwp_current_user_can_access();
	}
	return current_user_can( 'edit_others_posts' ) || current_user_can( 'ktpwp_access' );
}
