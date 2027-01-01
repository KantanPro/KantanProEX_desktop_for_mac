<?php
/**
 * スタッフルーム（スタッフ同士のチャット）。KantanBiz のスタッフルームと同じ働き。
 *
 * - 投稿、返信、宛先（任意・複数）、スタッフへのメール通知、オーナーによる「アーカイブしてクリア」と履歴（最新 100 件）
 * - 親機では設定メニュー（KantanProEX 設定）の「LAN 共有」の下。LAN からは設定の画面を開けないので、
 *   同じ中身を独自画面（?ktp_dt_page=staffroom）で出し、ヘッダーにボタンを付ける
 * - 新しい投稿は 10 秒ごとに見に行く（画面を見ている間だけ）
 * - スタッフが使うのは LAN 共有（有料版）なので、これも有料版の機能
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const KTP_DT_ROOM_DB_VERSION = '1';
const KTP_DT_ROOM_DB_OPTION  = 'ktp_dt_room_db_version';
const KTP_DT_ROOM_NONCE      = 'ktp_dt_room';
const KTP_DT_ROOM_PAGE       = 'ktp-dt-staffroom';
const KTP_DT_ROOM_MAX_CHARS  = 3000;
const KTP_DT_ROOM_LIMIT      = 100;

function ktp_dt_room_table() {
	global $wpdb;
	return $wpdb->prefix . 'ktp_staff_message';
}

/** テーブルを用意する（版が変わったときだけ dbDelta） */
function ktp_dt_room_install() {
	if ( get_option( KTP_DT_ROOM_DB_OPTION ) === KTP_DT_ROOM_DB_VERSION ) {
		return;
	}
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table   = ktp_dt_room_table();
	$charset = $wpdb->get_charset_collate();
	// user_name は、スタッフを削除したあとも誰の投稿か分かるように控える名前。addressees は ID の JSON。日時は UTC
	dbDelta(
		"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			user_name varchar(250) NOT NULL DEFAULT '',
			body text NOT NULL,
			reply_to_id bigint(20) unsigned NOT NULL DEFAULT 0,
			addressees text DEFAULT NULL,
			created_at datetime NOT NULL,
			archived_at datetime DEFAULT NULL,
			archived_by bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY archived_at (archived_at)
		) {$charset};"
	);
	update_option( KTP_DT_ROOM_DB_OPTION, KTP_DT_ROOM_DB_VERSION, true );
}
add_action( 'init', 'ktp_dt_room_install', 20 );

/** スタッフルームを使える人（オーナーと、「スタッフ管理」でオンのスタッフ） */
function ktp_dt_room_can() {
	return is_user_logged_in() && ( current_user_can( 'manage_options' ) || current_user_can( 'ktpwp_access' ) );
}

function ktp_dt_room_is_owner() {
	return current_user_can( 'manage_options' );
}

/** 送信元が決まっているか（メール・SMTP設定） */
function ktp_dt_room_mail_from() {
	$smtp = get_option( 'ktp_smtp_settings', array() );
	return is_array( $smtp ) && ! empty( $smtp['email_address'] ) ? sanitize_email( $smtp['email_address'] ) : '';
}

/** 会社名（メールの差出人・件名に使う） */
function ktp_dt_room_office() {
	$smtp = get_option( 'ktp_smtp_settings', array() );
	return is_array( $smtp ) && ! empty( $smtp['smtp_from_name'] ) ? sanitize_text_field( $smtp['smtp_from_name'] ) : get_bloginfo( 'name' );
}

// ---------------------------------------------------------------------------
// 読み書き
// ---------------------------------------------------------------------------

function ktp_dt_room_rows( $archived ) {
	global $wpdb;
	$t = ktp_dt_room_table();
	return $archived
		? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$t}` WHERE archived_at IS NOT NULL ORDER BY archived_at DESC, id DESC LIMIT %d", KTP_DT_ROOM_LIMIT ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		: $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$t}` WHERE archived_at IS NULL ORDER BY id DESC LIMIT %d", KTP_DT_ROOM_LIMIT ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

function ktp_dt_room_row( $id ) {
	global $wpdb;
	$t = ktp_dt_room_table();
	return $id ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$t}` WHERE id = %d", $id ) ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

/** 今の名前。削除ずみなら控えの名前 */
function ktp_dt_room_name( $user_id, $saved = '' ) {
	$u = get_userdata( (int) $user_id );
	if ( $u ) {
		return '' !== $u->display_name ? $u->display_name : $u->user_login;
	}
	return '' !== (string) $saved ? (string) $saved : ktp_dt__( '（不明なユーザー）' );
}

/** 宛先の ID => 名前（削除ずみのスタッフは控えの名前） */
function ktp_dt_room_addressees( $row ) {
	$raw = json_decode( (string) $row->addressees, true );
	$out = array();
	foreach ( is_array( $raw ) ? $raw : array() as $id => $saved ) {
		$out[ (int) $id ] = ktp_dt_room_name( $id, $saved );
	}
	return $out;
}

function ktp_dt_room_time( $utc ) {
	return get_date_from_gmt( $utc, 'Y-m-d H:i' );
}

/** 画面に渡す形 */
function ktp_dt_room_json( $rows ) {
	$out  = array();
	$byid = array();
	foreach ( $rows as $r ) {
		$byid[ (int) $r->id ] = $r;
	}
	foreach ( $rows as $r ) {
		$parent = null;
		if ( (int) $r->reply_to_id ) {
			$p      = $byid[ (int) $r->reply_to_id ] ?? ktp_dt_room_row( (int) $r->reply_to_id );
			if ( $p ) {
				$parent = array(
					'name' => ktp_dt_room_name( $p->user_id, $p->user_name ),
					'body' => mb_strlen( $p->body ) > 80 ? mb_substr( $p->body, 0, 80 ) . '…' : $p->body,
				);
			}
		}
		$out[] = array(
			'id'         => (int) $r->id,
			'user'       => (int) $r->user_id,
			'name'       => ktp_dt_room_name( $r->user_id, $r->user_name ),
			'avatar'     => get_userdata( (int) $r->user_id ) ? (string) get_avatar_url( (int) $r->user_id, array( 'size' => 64 ) ) : '',
			'body'       => (string) $r->body,
			'to'         => array_values( ktp_dt_room_addressees( $r ) ),
			'reply'      => $parent,
			'at'         => ktp_dt_room_time( $r->created_at ),
			'archivedAt' => $r->archived_at ? ktp_dt_room_time( $r->archived_at ) : '',
			'archivedBy' => $r->archived_at ? ktp_dt_room_name( $r->archived_by ) : '',
		);
	}
	return $out;
}

/** 入口の確認。だめなら止める */
function ktp_dt_room_guard( $owner_only = false ) {
	check_ajax_referer( KTP_DT_ROOM_NONCE, 'nonce' );
	if ( ! ktp_dt_room_can() || ( $owner_only && ! ktp_dt_room_is_owner() ) ) {
		wp_send_json_error( array( 'message' => ktp_dt__( '権限がありません。' ) ), 403 );
	}
	if ( ! ktp_dt_is_paid() ) {
		wp_send_json_error( array( 'message' => ktp_dt__( 'この機能は有料版で使えます（KantanProEX 設定 → ライセンス）。' ) ), 403 );
	}
}

/** 一覧。v が前と同じなら中身を返さない */
add_action(
	'wp_ajax_ktp_dt_room_list',
	function () {
		ktp_dt_room_guard( ! empty( $_POST['archived'] ) );
		$rows = ktp_dt_room_json( ktp_dt_room_rows( ! empty( $_POST['archived'] ) ) );
		$v    = md5( (string) wp_json_encode( $rows ) );
		if ( isset( $_POST['v'] ) && $v === $_POST['v'] ) {
			wp_send_json_success( array( 'same' => true ) );
		}
		wp_send_json_success( array( 'v' => $v, 'messages' => $rows ) );
	}
);

add_action(
	'wp_ajax_ktp_dt_room_post',
	function () {
		ktp_dt_room_guard();
		global $wpdb;
		$me   = wp_get_current_user();
		$body = isset( $_POST['body'] ) && is_string( $_POST['body'] ) ? wp_check_invalid_utf8( wp_unslash( $_POST['body'] ) ) : ''; // 画面では文字として入れる（HTML にしない）ので、タグは消さずに残す
		$body = trim( str_replace( array( "\r\n", "\r" ), "\n", $body ) );
		if ( '' === $body ) {
			wp_send_json_error( array( 'message' => ktp_dt__( 'メッセージを入力してください。' ) ) );
		}
		if ( mb_strlen( $body ) > KTP_DT_ROOM_MAX_CHARS ) {
			wp_send_json_error( array( 'message' => sprintf( ktp_dt__( 'メッセージは %d 文字までです。' ), KTP_DT_ROOM_MAX_CHARS ) ) );
		}
		$reply = isset( $_POST['reply_to_id'] ) ? absint( $_POST['reply_to_id'] ) : 0;
		if ( $reply ) {
			$p = ktp_dt_room_row( $reply );
			if ( ! $p || $p->archived_at ) {
				wp_send_json_error( array( 'message' => ktp_dt__( '返信先のメッセージは、もうありません。返信をやめて送ってください。' ) ) );
			}
		}
		$staff = ktp_dt_tasks_staff();
		$to    = array();
		foreach ( isset( $_POST['to'] ) && is_array( $_POST['to'] ) ? array_map( 'absint', $_POST['to'] ) : array() as $id ) {
			if ( $id === (int) $me->ID ) {
				continue;
			}
			if ( ! isset( $staff[ $id ] ) ) {
				wp_send_json_error( array( 'message' => ktp_dt__( '宛先のスタッフが見つかりません。画面を開き直してください。' ) ) );
			}
			$to[ $id ] = $staff[ $id ];
		}
		$ok = $wpdb->insert(
			ktp_dt_room_table(),
			array(
				'user_id'     => (int) $me->ID,
				'user_name'   => ktp_dt_room_name( $me->ID ),
				'body'        => $body,
				'reply_to_id' => $reply,
				'addressees'  => $to ? wp_json_encode( (object) $to, JSON_UNESCAPED_UNICODE ) : null,
				'created_at'  => current_time( 'mysql', true ),
			)
		);
		if ( ! $ok ) {
			wp_send_json_error( array( 'message' => ktp_dt__( '保存できませんでした。' ) ) );
		}
		$message = ktp_dt__( '送信しました。' );
		$warn    = false;
		if ( ! empty( $_POST['notify'] ) ) {
			list( $sent, $failed ) = ktp_dt_room_notify( ktp_dt_room_row( (int) $wpdb->insert_id ), $me );
			if ( $failed ) {
				$warn    = true;
				$message = sprintf( ktp_dt__( '投稿しましたが、%d 人にメールを送れませんでした（「メール・SMTP設定」を確認してください）。' ), $failed );
			} elseif ( $sent ) {
				$message = sprintf( ktp_dt__( '送信し、%d 人にメールで知らせました。' ), $sent );
			} else {
				$message = ktp_dt__( '送信しました（メールアドレスを登録しているスタッフがいないため、メールは送っていません）。' );
			}
		}
		wp_send_json_success( array( 'message' => $message, 'warn' => $warn ) );
	}
);

/** 今のチャットをまとめてアーカイブする（オーナーだけ） */
add_action(
	'wp_ajax_ktp_dt_room_archive',
	function () {
		ktp_dt_room_guard( true );
		global $wpdb;
		$t = ktp_dt_room_table();
		// 確認している間に届いた投稿を、見ないまま片付けないよう、画面に出ていた分までにする
		$last = isset( $_POST['last'] ) ? absint( $_POST['last'] ) : 0;
		$ok   = $wpdb->query( $wpdb->prepare( "UPDATE `{$t}` SET archived_at = %s, archived_by = %d WHERE archived_at IS NULL AND id <= %d", current_time( 'mysql', true ), get_current_user_id(), $last ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( false === $ok ) {
			wp_send_json_error( array( 'message' => ktp_dt__( '保存できませんでした。' ) ) );
		}
		wp_send_json_success( array( 'message' => ktp_dt__( 'アーカイブして、一覧を空にしました。' ) ) );
	}
);

/**
 * メールで知らせる。宛先があればその人だけ、なければ全員（自分は除く）
 *
 * @return int[] 送れた人数・送れなかった人数
 */
function ktp_dt_room_notify( $row, WP_User $sender ) {
	$to  = ktp_dt_room_addressees( $row );
	$ids = $to ? array_keys( $to ) : array_keys( ktp_dt_tasks_staff() );
	$list = array();
	foreach ( $ids as $id ) {
		$u = (int) $id !== (int) $sender->ID ? get_userdata( (int) $id ) : false;
		// メールアドレスなしのスタッフ（内部用のダミー）には送らない
		if ( $u && is_email( $u->user_email ) && ! preg_match( '/(@invalid\.example|\.invalid)$/i', $u->user_email ) ) {
			$list[ strtolower( $u->user_email ) ] = $u->user_email;
		}
	}
	if ( ! $list ) {
		return array( 0, 0 );
	}
	$from = ktp_dt_room_mail_from();
	if ( '' === $from ) {
		return array( 0, count( $list ) );
	}
	$office  = ktp_dt_room_office();
	$name    = ktp_dt_room_name( $sender->ID );
	$subject = $to
		? sprintf( ktp_dt__( '【KantanProEX】%1$s さんからメッセージ（%2$s）' ), $name, $office )
		: sprintf( ktp_dt__( '【KantanProEX】スタッフチャット: %s' ), $office );

	$body = sprintf( ktp_dt__( '%s さんがスタッフチャットに投稿しました。' ), $name ) . "\n\n";
	if ( $to ) {
		$body .= ktp_dt__( '宛先' ) . ': ' . implode( ktp_dt_is_en() ? ', ' : '、', $to ) . "\n\n";
	}
	$p = (int) $row->reply_to_id ? ktp_dt_room_row( (int) $row->reply_to_id ) : null;
	if ( $p ) {
		$short = mb_strlen( $p->body ) > 120 ? mb_substr( $p->body, 0, 120 ) . '…' : $p->body;
		$body .= sprintf( ktp_dt__( '%s への返信' ), ktp_dt_room_name( $p->user_id, $p->user_name ) ) . "\n> " . str_replace( "\n", "\n> ", $short ) . "\n\n";
	}
	$body .= "----------------------------------------\n" . $row->body . "\n----------------------------------------\n\n";
	$st    = ktp_dt_lan_status();
	$urls  = ! empty( $st['enabled'] ) && isset( $st['urls'] ) && is_array( $st['urls'] ) ? $st['urls'] : array();
	if ( $urls ) {
		$body .= ktp_dt__( 'スタッフチャットを見る（事務所のネットワークにつないで開きます）:' ) . "\n";
		foreach ( $urls as $u ) {
			$body .= rtrim( (string) $u, '/' ) . "/?ktp_dt_page=staffroom\n";
		}
	}
	$sent = 0;
	foreach ( $list as $addr ) {
		$sent += wp_mail( $addr, $subject, $body, array( 'From: ' . $office . ' <' . $from . '>', 'Content-Type: text/plain; charset=UTF-8' ) ) ? 1 : 0;
	}
	return array( $sent, count( $list ) - $sent );
}

// ---------------------------------------------------------------------------
// 画面
// ---------------------------------------------------------------------------

/** 設定メニューの画面と、独自画面（LAN）の共通の中身 */
function ktp_dt_room_page_html() {
	$staff = ktp_dt_tasks_staff();
	unset( $staff[ get_current_user_id() ] );
	$owner = ktp_dt_room_is_owner();
	$mail  = '' !== ktp_dt_room_mail_from();
	$l10n  = array(
		'to'       => ktp_dt__( '%s 宛' ),
		'reply'    => ktp_dt__( '返信' ),
		'replyTo'  => ktp_dt__( '%s への返信' ),
		'empty'    => ktp_dt__( 'まだメッセージがありません。' ),
		'posted'   => ktp_dt__( '投稿' ),
		'archived' => ktp_dt__( 'アーカイブ' ),
		'sending'  => ktp_dt__( '送信しています…' ),
		'confirm'  => ktp_dt__( '現在のチャットをアーカイブして一覧をクリアします。よろしいですか？' ),
		'failed'   => ktp_dt__( '通信に失敗しました。' ),
		'loading'  => ktp_dt__( '読み込んでいます…' ),
	);
	ob_start();
	?>
<div id="ktp-dt-room" data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( KTP_DT_ROOM_NONCE ) ); ?>" data-me="<?php echo (int) get_current_user_id(); ?>">
<style>
	#ktp-dt-room { max-width: 860px; margin: 0 auto; font-size: 14px; line-height: 1.7; color: #1f2937; }
	#ktp-dt-room h2 { margin: 6px 0 4px; font-size: 22px; line-height: 1.4; }
	#ktp-dt-room .room-box { background: #fff; border: 1px solid #d1d5db; border-radius: 8px; margin: 14px 0; overflow: hidden; }
	#ktp-dt-room .room-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 18px; border-bottom: 1px solid #e5e7eb; font-weight: 700; }
	#ktp-dt-room .room-list { padding: 14px 18px; max-height: 420px; overflow-y: auto; }
	#ktp-dt-room .room-msg { display: flex; gap: 12px; padding: 0 0 12px; margin: 0 0 12px; border-bottom: 1px solid #f0f1f3; }
	#ktp-dt-room .room-msg:last-child { border-bottom: 0; margin-bottom: 0; padding-bottom: 0; }
	#ktp-dt-room .room-avatar { flex: 0 0 32px; width: 32px; height: 32px; border-radius: 50%; overflow: hidden; background: #e5e7eb; color: #4b5563; font-size: 13px; font-weight: 700; display: flex; align-items: center; justify-content: center; }
	#ktp-dt-room .room-avatar img { width: 32px; height: 32px; object-fit: cover; display: block; }
	#ktp-dt-room .room-main { flex: 1; min-width: 0; }
	#ktp-dt-room .room-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 2px 8px; font-size: 12px; color: #6b7280; }
	#ktp-dt-room .room-meta b { color: #374151; }
	#ktp-dt-room .room-to { background: #e0e7ff; color: #312e81; border-radius: 999px; padding: 0 8px; font-size: 11px; }
	#ktp-dt-room .room-link { min-height: 0; padding: 2px 4px; border: 0; background: none; color: #2563eb; font-size: 12px; font-weight: 600; cursor: pointer; }
	#ktp-dt-room .room-link:hover { text-decoration: underline; }
	#ktp-dt-room .room-quote { margin: 6px 0 0; padding: 4px 10px; border-left: 3px solid #c7d2fe; background: #f9fafb; font-size: 12px; color: #4b5563; white-space: pre-wrap; overflow-wrap: anywhere; }
	#ktp-dt-room .room-body { margin: 4px 0 0; white-space: pre-wrap; overflow-wrap: anywhere; }
	#ktp-dt-room .room-form { padding: 14px 18px; border-top: 1px solid #e5e7eb; background: #f9fafb; }
	#ktp-dt-room .room-replying { display: flex; justify-content: space-between; gap: 10px; margin: 0 0 10px; padding: 6px 12px; border: 1px solid #c7d2fe; border-radius: 6px; background: #eef2ff; font-size: 12px; }
	#ktp-dt-room .room-replying[hidden] { display: none; }
	#ktp-dt-room .room-replying span { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
	#ktp-dt-room .room-people { margin: 4px 0; max-height: 150px; overflow-y: auto; border: 1px solid #d1d5db; border-radius: 6px; background: #fff; }
	#ktp-dt-room .room-people label { display: flex; align-items: center; gap: 8px; padding: 6px 12px; border-top: 1px solid #f0f1f3; cursor: pointer; }
	#ktp-dt-room .room-people label:first-child { border-top: 0; }
	#ktp-dt-room input[type=checkbox] { margin: 0; flex: 0 0 auto; }
	#ktp-dt-room .room-hint { margin: 0 0 10px; font-size: 12px; color: #6b7280; }
	#ktp-dt-room textarea { width: 100%; padding: 8px 10px; border: 1px solid #d1d5db; border-radius: 6px; background: #fff; color: #1f2937; font-size: 14px; line-height: 1.6; resize: vertical; }
	#ktp-dt-room .room-send { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 14px; margin-top: 10px; }
	#ktp-dt-room .room-send button { padding: 7px 22px; border: 0; border-radius: 6px; background: #2563eb; color: #fff; font-size: 14px; font-weight: 700; cursor: pointer; }
	#ktp-dt-room .room-send button:disabled { opacity: .5; cursor: default; }
	#ktp-dt-room .room-archive { padding: 5px 12px; border: 1px solid #d1d5db; border-radius: 6px; background: #fff; color: #b45309; font-size: 12px; font-weight: 700; cursor: pointer; }
	#ktp-dt-room summary { padding: 12px 18px; cursor: pointer; font-weight: 600; }
</style>
	<p><a href="<?php echo esc_url( home_url( '/' ) ); ?>">← アプリに戻る</a></p>
	<h2>スタッフルーム</h2>
	<p class="room-hint">スタッフ同士で連絡を取り合う場です。オーナーと、「スタッフ管理」でオンにしているスタッフが読み書きできます。</p>
	<?php if ( ! ktp_dt_is_lan() && $owner ) : ?>
		<p class="room-hint">スタッフは、ほかのパソコンや iPad・iPhone から「LAN 共有」でログインし、画面の上の「スタッフルーム」から開きます。</p>
	<?php endif; ?>

	<div class="room-box">
		<div class="room-head"><span>スタッフチャット</span>
			<?php if ( $owner ) : ?><button type="button" class="room-archive" id="room-archive">アーカイブしてクリア</button><?php endif; ?>
		</div>
		<div class="room-list ktp-dt-no-i18n" id="room-list" aria-live="polite"></div>
		<form class="room-form" id="room-form">
			<div class="room-replying ktp-dt-no-i18n" id="room-replying" hidden><span></span><button type="button" class="room-link"><?php echo esc_html( ktp_dt__( 'キャンセル' ) ); ?></button></div>
			<div style="font-weight:600;font-size:12px;">宛先（任意）</div>
			<div class="room-people">
				<?php foreach ( $staff as $id => $name ) : ?>
					<label><input type="checkbox" name="to" value="<?php echo (int) $id; ?>"><span class="ktp-dt-no-i18n"><?php echo esc_html( $name ); ?></span></label>
				<?php endforeach; ?>
				<?php if ( ! $staff ) : ?><p style="margin:0;padding:6px 12px;font-size:12px;color:#6b7280;">ほかのスタッフはまだいません。</p><?php endif; ?>
			</div>
			<p class="room-hint">宛先を選ぶと、そのスタッフ向けのメッセージとして表示されます（ほかのスタッフにも見えます）。複数選択できます。未選択の場合は全体向けです。</p>
			<textarea id="room-body" rows="3" maxlength="<?php echo (int) KTP_DT_ROOM_MAX_CHARS; ?>" placeholder="メッセージを入力…" aria-label="メッセージ" required></textarea>
			<label style="display:flex;align-items:flex-start;gap:8px;margin-top:8px;"><input type="checkbox" id="room-notify" style="margin-top:5px;" <?php checked( $mail ); ?> <?php disabled( ! $mail ); ?>><span><span style="font-weight:600;">スタッフにメール通知する</span><br>
				<span class="room-hint"><?php echo esc_html( ktp_dt__( $mail ? 'チェックを入れると、参加スタッフ（宛先指定時は選んだスタッフ）のうち、メールアドレスを登録している人にメールが届きます。' : 'メールで知らせるには、親機の「メール・SMTP設定」が必要です。' ) ); ?></span></span></label>
			<div class="room-send"><button type="submit" id="room-send">送信</button><span class="room-hint" style="margin:0;">⌘ Enter / Ctrl+Enter でも送信できます</span></div>
			<p id="room-status" role="status" style="margin:8px 0 0;font-weight:600;"></p>
		</form>
		<?php if ( $owner ) : ?>
		<details id="room-history" style="border-top:1px solid #e5e7eb;">
			<summary>アーカイブ履歴（最新100件）</summary>
			<div class="room-list ktp-dt-no-i18n" id="room-old"></div>
		</details>
		<?php endif; ?>
	</div>
</div>
<script>
(function(){
	var L=<?php echo wp_json_encode( $l10n, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ); ?>;
	var w=document.getElementById('ktp-dt-room'),list=document.getElementById('room-list'),form=document.getElementById('room-form');
	var body=document.getElementById('room-body'),send=document.getElementById('room-send'),status=document.getElementById('room-status');
	var replying=document.getElementById('room-replying'),version='',last=0,reply=0,busy=false;
	function el(tag,cls,text){var e=document.createElement(tag);if(cls){e.className=cls;}if(text!==undefined){e.textContent=text;}return e;}
	function post(action,data){
		var d=new URLSearchParams();d.set('action','ktp_dt_room_'+action);d.set('nonce',w.dataset.nonce);
		Object.keys(data||{}).forEach(function(k){[].concat(data[k]).forEach(function(v){d.append(k,v);});});
		return fetch(w.dataset.ajax,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'},body:d.toString()}).then(function(r){return r.json();}).then(function(j){
			if(!j||!j.success){throw new Error((j&&j.data&&j.data.message)||L.failed);}
			return j.data;
		},function(){throw new Error(L.failed);});
	}
	function say(text,color){status.style.color=color;status.textContent=text;}
	// 文字として入れ、URL とメールアドレスだけリンクにする
	function rich(box,text){
		var re=/https?:\/\/[^\s<>"「」『』【】（）、。]+|[\w.+-]+@[\w-]+(?:\.[\w-]+)+/g,m,at=0;
		while((m=re.exec(text))){
			var s=m[0].replace(/[.,;:!?)\]]+$/,'');
			box.appendChild(document.createTextNode(text.slice(at,m.index)));
			var a=el('a','',s);a.href=/^https?:/i.test(s)?s:'mailto:'+s;a.target='_blank';a.rel='noopener noreferrer';
			box.appendChild(a);at=m.index+s.length;re.lastIndex=at;
		}
		box.appendChild(document.createTextNode(text.slice(at)));
	}
	function card(m,old){
		var c=el('div','room-msg'),av=el('div','room-avatar'),main=el('div','room-main'),meta=el('div','room-meta');
		av.textContent=Array.from(m.name)[0]||'?';
		if(m.avatar){var i=new Image();i.alt='';i.onload=function(){av.textContent='';av.appendChild(i);};i.src=m.avatar;}
		meta.appendChild(el('b','',m.name));
		meta.appendChild(el('span','',(old?L.posted+': ':'')+m.at));
		if(old){meta.appendChild(el('span','',L.archived+': '+m.archivedAt+' — '+m.archivedBy));}
		m.to.forEach(function(n){meta.appendChild(el('span','room-to',L.to.replace('%s',function(){return n;})));});
		if(!old){var b=el('button','room-link',L.reply);b.type='button';b.onclick=function(){startReply(m);};meta.appendChild(b);}
		main.appendChild(meta);
		if(m.reply){var q=el('div','room-quote');q.appendChild(el('b','',L.replyTo.replace('%s',function(){return m.reply.name;})));q.appendChild(document.createTextNode('\n'+m.reply.body));main.appendChild(q);}
		var t=el('div','room-body');rich(t,m.body);main.appendChild(t);
		c.appendChild(av);c.appendChild(main);return c;
	}
	function draw(box,items,old){
		box.textContent='';
		if(!items.length){box.appendChild(el('p','room-hint',L.empty));return;}
		items.forEach(function(m){box.appendChild(card(m,old));});
	}
	function load(){
		return post('list',{v:version}).then(function(d){
			if(d.same){return;}
			version=d.v;last=d.messages.length?d.messages[0].id:0;draw(list,d.messages,false);
		});
	}
	function loadOld(){
		var h=document.getElementById('room-history'),box=document.getElementById('room-old');
		if(!h||!h.open){return;}
		post('list',{archived:1}).then(function(d){draw(box,d.messages,true);}).catch(function(e){box.textContent=e.message;});
	}
	// 返信すると、相手を宛先にも入れる（KantanBiz と同じ）
	function startReply(m){
		reply=m.id;replying.hidden=false;
		replying.firstElementChild.textContent=L.replyTo.replace('%s',function(){return m.name;})+': '+m.body.replace(/\s+/g,' ').slice(0,45);
		var c=form.querySelector('input[name=to][value="'+m.user+'"]');if(c){c.checked=true;}
		body.focus();
	}
	function endReply(){reply=0;replying.hidden=true;}
	replying.querySelector('button').onclick=endReply;
	form.onsubmit=function(e){
		e.preventDefault();
		if(busy||!body.value.trim()){return;}
		busy=true;send.disabled=true;say(L.sending,'#1f2937');
		var to=[].map.call(form.querySelectorAll('input[name=to]:checked'),function(c){return c.value;});
		post('post',{body:body.value,reply_to_id:reply,'to[]':to,notify:document.getElementById('room-notify').checked?'1':''}).then(function(d){
			body.value='';endReply();form.querySelectorAll('input[name=to]:checked').forEach(function(c){c.checked=false;});
			say(d.message,d.warn?'#b45309':'#166534');list.scrollTop=0;
			return load().catch(function(){});
		}).catch(function(err){say(err.message,'#b91c1c');}).then(function(){busy=false;send.disabled=false;});
	};
	body.onkeydown=function(e){if(e.key==='Enter'&&(e.metaKey||e.ctrlKey)&&!e.isComposing){e.preventDefault();form.requestSubmit();}};
	var ar=document.getElementById('room-archive');
	if(ar){ar.onclick=function(){
		if(!last||!window.confirm(L.confirm)){return;}
		post('archive',{last:last}).then(function(d){endReply();say(d.message,'#166534');loadOld();return load();}).catch(function(err){say(err.message,'#b91c1c');});
	};document.getElementById('room-history').ontoggle=loadOld;}
	list.appendChild(el('p','room-hint',L.loading));
	load().catch(function(err){list.textContent=err.message;});
	// 見ている間だけ、新しい投稿を確かめる
	setInterval(function(){if(!document.hidden&&!busy){load().catch(function(){});}},10000);
	document.addEventListener('visibilitychange',function(){if(!document.hidden&&!busy){load().catch(function(){});}});
})();
</script>
	<?php
	return (string) ob_get_clean();
}

/** 設定メニューの「LAN 共有」の下（親機だけ。LAN から来た要求には出さない） */
add_action(
	'admin_menu',
	function () {
		if ( ktp_dt_is_lan() ) {
			return;
		}
		add_submenu_page(
			'ktp-settings',
			'スタッフルーム',
			'スタッフルーム',
			'manage_options',
			KTP_DT_ROOM_PAGE,
			function () {
				echo '<div class="wrap">' . ( ktp_dt_is_paid() ? ktp_dt_room_page_html() : ktp_dt_locked_screen_html( 'staffroom', home_url( '/' ) ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		);
	},
	PHP_INT_MAX
);

/** 独自画面（?ktp_dt_page=staffroom）。LAN のスタッフと、通知メールのリンクから開く */
add_filter(
	'ktp_desktop_custom_page',
	function ( $page ) {
		if ( null !== $page || ! isset( $_GET['ktp_dt_page'] ) || 'staffroom' !== $_GET['ktp_dt_page'] || ! ktp_dt_room_can() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return $page;
		}
		return ktp_dt_is_paid() ? ktp_dt_room_page_html() : ktp_dt_locked_screen_html( 'staffroom', home_url( '/' ) );
	}
);

/** LAN から使うスタッフは設定の画面を開けないので、ヘッダーに入口を付ける */
add_action(
	'wp_footer',
	function () {
		if ( ! ktp_dt_is_lan() || ! ktp_dt_room_can() ) {
			return;
		}
		?>
<style>
	.ktp_header .navigation-links a.ktp-dt-room-link { display: inline-flex !important; align-items: center; justify-content: center; flex: 0 0 auto !important; width: auto !important; min-width: 0 !important; height: auto !important; min-height: 42px !important; padding: 4px 14px !important; gap: 6px !important; font-size: 14px !important; font-weight: 600 !important; white-space: nowrap; overflow: visible !important; border-radius: 10px !important; text-decoration: none; }
	@media screen and (max-width: 767px) { .ktp_header .navigation-links a.ktp-dt-room-link { padding: 4px 8px !important; } .ktp_header .navigation-links a.ktp-dt-room-link span { display: none !important; } }
	/* iPhone の幅では、ボタンが 1 つ増えた分、両隣の余白を詰めてロゴに重ならないようにする */
	@media screen and (max-width: 480px) { html .ktp_header .navigation-links { gap: 5px !important; } html .ktp_header .navigation-links a[href*="action=logout"], html .ktp_header .navigation-links a[title="ヘルプ"], html .ktp_header .navigation-links a[title="Help"] { padding: 4px 7px !important; } }
</style>
<script id="ktp-desktop-room-link">
(function () {
	var url = <?php echo wp_json_encode( add_query_arg( 'ktp_dt_page', 'staffroom', home_url( '/' ) ), JSON_HEX_TAG ); ?>, label = <?php echo wp_json_encode( ktp_dt__( 'スタッフルーム' ), JSON_HEX_TAG ); ?>;
	document.querySelectorAll('.ktp_header .navigation-links').forEach(function (nav) {
		var a = document.createElement('a');
		a.href = url; a.className = 'ktp-dt-room-link'; a.title = label; a.setAttribute('aria-label', label);
		a.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M20 2H4a2 2 0 0 0-2 2v18l4-4h14a2 2 0 0 0 2-2V4a2 2 0 0 0-2-2zM7 9h10v2H7V9zm7 5H7v-2h7v2zm3-6H7V6h10v2z"/></svg>';
		var s = document.createElement('span'); s.textContent = label; a.appendChild(s);
		nav.insertBefore(a, nav.firstChild);
	});
})();
</script>
		<?php
	}
);
