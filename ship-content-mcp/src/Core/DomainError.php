<?php
/**
 * 業務の失敗（制作担当者に見せる文と、管理者向けの補足を分ける）。
 *
 * コードは spec/07 の表（MCP-001 など）に合わせる。制作担当者向けの文に秘密・サーバーの詳細を入れない。
 *
 * @package ShipContentMcp
 */

namespace ShipContentMcp\Core;

defined( 'ABSPATH' ) || exit;

final class DomainError extends \RuntimeException {

	/** 制作担当者に表示する文（コードごとの決まった文）。 */
	public const MESSAGES = array(
		'MCP-001'      => '接続できません。サイト管理者へ確認してください',
		'MCP-002'      => '認証に失敗しました',
		'MCP-003'      => 'この投稿タイプは利用できません',
		'MCP-004'      => 'この投稿は下書きではありません',
		'ACF-000'      => 'このサイトでは入力欄（ACF）を使えません。サイト管理者へ確認してください',
		'ACF-001'      => '最新の入力構造が変わりました。再確認が必要です',
		'ACF-002'      => '保存データの形式に問題があります',
		'ACF-003'      => '入力欄の構造が、サイト管理者が確かめた後に変わりました。サイト管理者に確認を依頼してください',
		'MEDIA-001'    => '写真の転送に失敗しました',
		'MEDIA-002'    => 'この写真は受け付けられません（JPEG・PNG・WebP の画像で、大きさの上限以内のものだけ）',
		'MEDIA-003'    => '写真の URL から取り込めませんでした',
		'PHOTO-001'    => 'このサーバーでは写真を扱えません（画像の処理に失敗しました）',
		'PHOTO-002'    => '写真の作業が見つからないか、もう登録が済んでいます',
		'PHOTO-003'    => '写真の確かめが終わっていません',
		'PHOTO-004'    => '写真の直し方の指定が正しくありません',
		'PHOTO-005'    => 'この写真は差し替えられません',
		'SRC-001'      => '元の記事のページを読めませんでした',
		'POLICY-002'   => '制作方針が変わったか、方針の版が付いていません。読み直してから送ってください',
		'POLICY-003'   => 'このサイトでは、AI がこの制作方針を直すことは許可されていません',
		'POLICY-004'   => '制作方針の直し方の指定が正しくありません',
		'TERM-001'     => 'このサイトでは、AI がカテゴリを足すことは許可されていません',
		'TERM-002'     => '似たカテゴリがすでにあります',
		'CONFLICT-001' => '他の編集があったため保存できません',
		'POLICY-001'   => '制作方針を現在の構造で適用できません',
		'AUTH-001'     => 'この操作は許可されていません',
		'INPUT-001'    => '指定の内容に問題があります',
		'POST-001'     => '指定の投稿が見つからないか、読み取りが許可されていません',
		'EDIT-001'     => '既存の内容を消す変更が含まれています。消してよい場合は allow_removals を true にしてください',
		'WRITE-001'    => 'この投稿タイプは、まだ書き込みが許可されていません（サイト管理者が状態を「試験中」以上にする必要があります）',
		'IDEM-001'     => '同じ idempotency_key で、違う内容が送られました。新しい idempotency_key を使ってください',
		'IDEM-002'     => '同じ依頼を処理しています。少し待ってから、同じ内容でもう一度送ってください',
		'SYS-001'      => 'サーバーで問題が起きました。時間をおいて、もう一度お試しください',
	);

	/**
	 * 誰が直すか（admin＝サイトの管理者・requester＝制作担当者・ai＝AI が自分で）と、次にすること。
	 * admin のときだけ、AI は制作担当者に「管理者に送る文」を作る（招待コード・トークン・パスワードは入れない）。
	 */
	public const FIX = array(
		'MCP-001'      => array( 'admin', 'サイトの管理者が「MCP を受け付ける」を有効にする必要があります。制作担当者に「管理者に送る文」を作ってください' ),
		'MCP-002'      => array( 'admin', '接続の期限切れか停止です。ブラウザで許可する接続なら一度ログインし直し、それでも同じなら管理者に新しい招待コード（またはトークン）を頼むよう制作担当者に伝えてください' ),
		'MCP-003'      => array( 'admin', 'この投稿タイプは管理者が許可していません。list-post-types で使えるものを確かめ、必要なら制作担当者から管理者に頼んでもらってください' ),
		'MCP-004'      => array( 'ai', '公開済みの記事は直せません。search-posts で下書きを探すか、新しい下書きを作ってください' ),
		'ACF-000'      => array( 'admin', 'サイトで ACF が使えません。制作担当者に「管理者に送る文」を作ってください' ),
		'ACF-001'      => array( 'ai', 'get-acf-schema で入力欄の構造を読み直してから、もう一度送ってください' ),
		'ACF-002'      => array( 'ai', 'error.details の欄を直して、もう一度送ってください' ),
		'ACF-003'      => array( 'admin', '管理者が入力欄の構造を確かめ直す必要があります。制作担当者に「管理者に送る文」を作ってください' ),
		'MEDIA-001'    => array( 'ai', '届いていない分割だけを送り直してください（prepare-upload の how_to_send のコマンド）。2回失敗したら、写真の URL があれば stage-photo、手元のファイルは get-upload-url（to_stage=true）に移ってください（list-post-types の meta.photos）' ),
		'MEDIA-002'    => array( 'requester', '写真の形式か大きさが合いません。JPEG・PNG・WebP に変えるか小さくするよう制作担当者に伝えてください（できるならあなたが変換してもよい）' ),
		'MEDIA-003'    => array( 'ai', '写真そのものの、誰でも開ける http・https の URL か確かめてください。ログインが要る URL や手元のファイルは get-upload-url（コマンドを実行できなければ prepare-upload から）で送ってください' ),
		'PHOTO-001'    => array( 'admin', 'このサーバーの画像の処理（Imagick）が使えないか、この写真の処理に失敗しました。ほかの写真で1回だけ試し、だめなら写真なしで下書きを保存して、「サーバーで写真を扱えない」と書いた「管理者に送る文」を制作担当者に作ってください' ),
		'PHOTO-002'    => array( 'ai', 'stage_id の写し間違いか、24時間たって消えたか、もう register-photo が済んでいます。済んでいれば返事の attachment_id を使い、そうでなければ stage-photo からやり直してください' ),
		'PHOTO-003'    => array( 'ai', 'error.details の need_view の場所を view-photo で開いて見てから、もう一度 register-photo を呼んでください（直したら、直した後の全体も見直す）。privacy の答えが足りないときは、error.details の missing の物ごとに、写真を見て答えてください（迷う物は area=region で拡大して確かめる）' ),
		'PHOTO-004'    => array( 'ai', 'error.message のとおりに直して送り直してください（場所は区画の名前と、その区画の中の %。隠す範囲は写真の 1/4 まで）' ),
		'PHOTO-005'    => array( 'ai', 'replace_attachment_id を外して新しく登録し、下書きの画像の欄の値を新しい attachment_id に変えてください。使わなくなった写真は、その attachment_id を報告に書いて制作担当者に知らせます' ),
		'SRC-001'      => array( 'ai', 'URL が誰でも開ける記事のページか確かめてください。ログインが要るページは読めないので、制作担当者に元の記事の文と写真をこの会話に貼ってもらってください' ),
		'POLICY-002'   => array( 'ai', '今の制作方針を読み直し（list-post-types の data.creation_policy か get-creation-policy）、内容を方針に合わせてから、その version を policy_version に入れて送り直してください' ),
		'POLICY-003'   => array( 'admin', '管理者が、AI にこの方針を直させない設定にしています（基本設定「AI が制作方針を直せる場所」）。直したい行と理由を書いた「管理者に送る文」を制作担当者に作ってください' ),
		'POLICY-004'   => array( 'ai', 'error.message のとおりに直してください。行の指定がずれたときは get-creation-policy で読み直し、行の文を1字も変えずに line・after に入れます。confirm_token が合わないときは、confirm_token なしで呼び直して差分を制作担当者に見せ直してください' ),
		'TERM-001'     => array( 'admin', '管理者が、AI にカテゴリを足させない設定にしています。下書きはそのカテゴリなしで保存し、足してほしいカテゴリ（分類・親・名前）を書いた「管理者に送る文」を制作担当者に作ってください' ),
		'TERM-002'     => array( 'ai', 'error.details の similar_terms から合うカテゴリを使ってください。どれも違うときは、候補を制作担当者に見せて確かめてから、new_anyway を true にして送り直してください' ),
		'CONFLICT-001' => array( 'requester', '人が管理画面でこの記事を編集中か、読んだ後に変わりました。制作担当者に編集を閉じてもらってから、get-post で読み直して送ってください' ),
		'POLICY-001'   => array( 'admin', '制作方針がいまの入力欄に合いません。制作担当者に「管理者に送る文」を作ってください' ),
		'AUTH-001'     => array( 'admin', 'このユーザー・接続元では使えません。制作担当者に「管理者に送る文」を作ってください' ),
		'INPUT-001'    => array( 'ai', 'error.details を見て入力を直し、もう一度送ってください' ),
		'POST-001'     => array( 'ai', '投稿 ID と投稿タイプを確かめてください（search-posts で探せます）' ),
		'EDIT-001'     => array( 'requester', '既存の内容を消す変更です。消してよいか制作担当者に確かめ、よければ allow_removals を true にして送ってください' ),
		'WRITE-001'    => array( 'admin', 'この投稿タイプは、管理者がまだ書き込みを許可していません。制作担当者に「管理者に送る文」を作ってください' ),
		'IDEM-001'     => array( 'ai', '新しい idempotency_key を作って送ってください' ),
		'IDEM-002'     => array( 'ai', '少し待ってから、同じ内容でもう一度送ってください' ),
		'SYS-001'      => array( 'ai', '少し待ってからもう一度試してください。何度も続くときは、制作担当者に「管理者に送る文」を作ってください' ),
	);

	private string $error_code;
	private string $admin_detail;
	private bool $retryable;

	/** @var list<array<string,mixed>> どの欄の何が悪いか（制作担当者・AI に見せてよい内容だけ） */
	private array $details;

	/**
	 * @param list<array<string,mixed>> $details
	 */
	public function __construct( string $code, string $admin_detail = '', bool $retryable = false, string $message = '', array $details = array() ) {
		$this->error_code   = $code;
		$this->admin_detail = $admin_detail;
		$this->retryable    = $retryable;
		$this->details      = $details;
		parent::__construct( '' !== $message ? $message : ( self::MESSAGES[ $code ] ?? self::MESSAGES['SYS-001'] ) );
	}

	public function error_code(): string {
		return $this->error_code;
	}

	/** 誰が直すか：admin / pm / ai。 */
	public function who_fixes(): string {
		return self::FIX[ $this->error_code ][0] ?? 'ai';
	}

	public function next_step(): string {
		return self::FIX[ $this->error_code ][1] ?? self::FIX['SYS-001'][1];
	}

	public function admin_detail(): string {
		return $this->admin_detail;
	}

	public function retryable(): bool {
		return $this->retryable;
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	public function details(): array {
		return $this->details;
	}
}
