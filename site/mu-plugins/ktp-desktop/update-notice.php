<?php
/**
 * ヘッダーの回転矢印を「デスクトップ版の更新確認」にする。
 *
 * 同梱している KantanProEX（WP 版）の更新チェックは ktp-desktop.php で止めてある
 * （デスクトップ版はアプリごと入れ替えて更新するので、WP 版の新しい版は関係がない）。
 * 代わりに、本体（Electron の lib/update.js）が控えた最新版の情報を読み、
 * 新しいデスクトップ版が出ていれば矢印に赤い丸を付ける。
 *
 * ここからは外へ通信しない（デスクトップ版の決まり。ktp-desktop.php の pre_http_request）。
 * 通信するのは本体だけで、起動時と 6 時間ごとに update-state.json を書き直す。
 * 矢印を押したときは ?ktp_desktop_update=1 へ進もうとし、それを本体が捕まえて
 * 「アップデートを確認…」と同じお知らせを出す（main.js の guardNavigation）。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** 本体が控えた最新版の情報（site/ の一つ上＝アプリのデータ置き場にある） */
function ktp_dt_update_state() {
	$file = dirname( untrailingslashit( ABSPATH ) ) . '/update-state.json';
	if ( ! is_readable( $file ) ) {
		return array();
	}
	$state = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	return is_array( $state ) ? $state : array();
}

/**
 * 新しい版が出ているか。
 * 本体がまだ一度も確認できていない（控えが無い）ときは false。
 * 「この版は知らせない」を選んだ版も false にする（押せば内容は見られる）。
 */
function ktp_dt_update_available() {
	$state   = ktp_dt_update_state();
	$current = ktp_desktop_app_version();
	$latest  = isset( $state['latest'] ) ? (string) $state['latest'] : '';
	if ( '' === $current || '' === $latest ) {
		return false;
	}
	if ( isset( $state['skippedVersion'] ) && $state['skippedVersion'] === $latest ) {
		return false;
	}
	return version_compare( $latest, $current, '>' );
}

/**
 * 画面側。矢印は本体の KantanProEX（ktpwp.php）が出しているので、出来上がった画面で捕まえて
 * 行き先と見た目だけ差し替える。
 */
add_action(
	'wp_footer',
	function () {
		if ( is_admin() || ! is_user_logged_in() || ! ktp_dt_can_access() ) {
			return;
		}
		// LAN（iPad など）から見ているときは、その端末でアプリを更新できないので何もしない
		if ( defined( 'KTP_DESKTOP_LAN_REQUEST' ) ) {
			return;
		}
		$available = ktp_dt_update_available();
		?>
<style id="ktp-dt-update-style">
	.ktp-dt-update-link { position: relative; }
	.ktp-dt-update-badge { position: absolute; top: -1px; right: -3px; width: 8px; height: 8px; border-radius: 50%; background: #d63638; }
</style>
<script id="ktp-dt-update-script">
(function () {
	var url = <?php echo wp_json_encode( home_url( '/?ktp_desktop_update=1' ) ); ?>;
	var available = <?php echo $available ? 'true' : 'false'; ?>;

	function start() {
		var nav = document.querySelector('.ktp_header .navigation-links');
		var a = nav && nav.querySelector('a[title="更新"], a#ktpwp-header-update-check');
		if (!a) { return; }
		a.id = 'ktp-dt-update-check';
		a.className = (a.className ? a.className + ' ' : '') + 'ktp-dt-update-link';
		a.setAttribute('href', url);
		a.title = available ? '更新が利用可能です' : '更新を確認';
		if (available && !a.querySelector('.ktp-dt-update-badge')) {
			var badge = document.createElement('span');
			badge.className = 'ktp-dt-update-badge';
			a.appendChild(badge);
		}
	}

	if ('loading' === document.readyState) { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
</script>
		<?php
	},
	99
);

/**
 * 画面の上部に出す告知（有料版を持たない人だけ）。
 * 本体が update.json から控えた promo を読むだけ（ここからは通信しない）。
 * 期限（until）が過ぎていれば、リンクが kantanpro.com の https でなければ、出さない（null）。
 */
function ktp_dt_promo() {
	$state = ktp_dt_update_state();
	$p     = isset( $state['promo'] ) && is_array( $state['promo'] ) ? $state['promo'] : null;
	if ( ! $p ) {
		return null;
	}
	foreach ( array( 'id', 'text', 'url', 'until' ) as $k ) {
		if ( empty( $p[ $k ] ) || ! is_string( $p[ $k ] ) ) {
			return null;
		}
	}
	$until = strtotime( $p['until'] );
	if ( ! $until || $until <= time() ) {
		return null;
	}
	$parts = wp_parse_url( $p['url'] );
	$host  = is_array( $parts ) && isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
	if ( ! is_array( $parts ) || ! isset( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] )
		|| ( 'kantanpro.com' !== $host && '.kantanpro.com' !== substr( $host, -14 ) ) ) {
		return null;
	}
	$p['text_en'] = isset( $p['text_en'] ) && is_string( $p['text_en'] ) ? $p['text_en'] : '';
	return $p;
}

/**
 * 告知の帯。有料版（体験中・無料の人を含む「有料版ではない人」）にだけ、アプリの一番上へ差し込む。
 * 閉じたら、その告知の id を localStorage に覚えて、次からは出さない（新しい告知は id が変わるのでまた出る）。
 */
add_action(
	'wp_footer',
	function () {
		if ( is_admin() || ! is_user_logged_in() || ! ktp_dt_can_access() ) {
			return;
		}
		if ( defined( 'KTP_DESKTOP_LAN_REQUEST' ) ) {
			return;
		}
		if ( ! function_exists( 'ktp_dt_has_paid_license' ) || ktp_dt_has_paid_license() ) {
			return;
		}
		$promo = ktp_dt_promo();
		if ( ! $promo ) {
			return;
		}
		$text = ktp_dt_is_en() ? $promo['text_en'] : $promo['text'];
		if ( '' === trim( $text ) ) {
			return;
		}
		?>
<style id="ktp-dt-promo-style">
	#ktp-dt-promo { box-sizing: border-box; width: 100%; padding: 6px 40px 6px 12px; background: #fff7ed; border-bottom: 1px solid #fdba74; color: #7c2d12; font-size: 13px; line-height: 1.6; text-align: center; position: relative; }
	#ktp-dt-promo a { color: #9a3412; font-weight: bold; text-decoration: underline; margin-left: 8px; }
	#ktp-dt-promo button { position: absolute; top: 50%; right: 8px; transform: translateY(-50%); border: 0; background: transparent; color: #7c2d12; font-size: 18px; line-height: 1; cursor: pointer; padding: 2px 6px; }
	@media print { #ktp-dt-promo { display: none !important; } }
</style>
<script id="ktp-dt-promo-script">
(function () {
	var id = <?php echo wp_json_encode( $promo['id'] ); ?>;
	var text = <?php echo wp_json_encode( $text ); ?>;
	var url = <?php echo wp_json_encode( esc_url_raw( $promo['url'] ) ); ?>;
	var more = <?php echo wp_json_encode( ktp_dt__( '詳しく見る' ) ); ?>;
	var closeLabel = <?php echo wp_json_encode( ktp_dt__( '閉じる' ) ); ?>;
	var KEY = 'ktpDtPromoDismissed';

	function start() {
		try { if (localStorage.getItem(KEY) === id) { return; } } catch (e) { /* 覚えられないときは毎回出す */ }
		if (document.getElementById('ktp-dt-promo')) { return; }
		var bar = document.createElement('div');
		bar.id = 'ktp-dt-promo';
		bar.setAttribute('role', 'note');
		bar.appendChild(document.createTextNode(text));
		var a = document.createElement('a');
		a.href = url;
		a.target = '_blank';
		a.rel = 'noopener';
		a.textContent = more;
		bar.appendChild(a);
		var b = document.createElement('button');
		b.type = 'button';
		b.setAttribute('aria-label', closeLabel);
		b.textContent = '\u00d7';
		b.addEventListener('click', function () {
			try { localStorage.setItem(KEY, id); } catch (e) { /* 覚えられなくても帯は消す */ }
			if (bar.parentNode) { bar.parentNode.removeChild(bar); }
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
	99
);
