<?php
/**
 * FeedDelayHelper のユニットテスト。
 *
 * 実行方法:
 *   php tests/FeedDelayHelperTest.php
 */

require_once __DIR__ . '/autoload.php';

/**
 * 簡易アサーション関数。一致しない場合は RuntimeException を送出する。
 *
 * @param mixed $expected 期待値
 * @param mixed $actual 実際の値
 * @param string $message テスト説明
 */
function assert_same_val(mixed $expected, mixed $actual, string $message): void {
	if ($expected !== $actual) {
		throw new RuntimeException(sprintf(
			"FAIL: %s\n  expected: %s\n  actual:   %s",
			$message,
			var_export($expected, true),
			var_export($actual, true)
		));
	}
}

/**
 * 真偽値アサーション関数。
 *
 * @param bool $cond 条件
 * @param string $message テスト説明
 */
function assert_true_val(bool $cond, string $message): void {
	if (!$cond) {
		throw new RuntimeException("FAIL: {$message}");
	}
}

$tmp_dir = sys_get_temp_dir() . '/ttrss_feed_delay_test_' . getmypid();
@mkdir($tmp_dir, 0777, true);

try {
	// 1. delay_minutes = 0（無効）のとき状態ファイルを作成せず常に false（即時通過）
	$key1 = FeedDelayHelper::build_item_key('https://example.com/post-1', 'guid-hash-1');
	assert_same_val(
		false,
		FeedDelayHelper::evaluate_item(904, $key1, 0, 1000, $tmp_dir),
		'delay_minutes=0 のときは遅延せず即時通過すること'
	);
	assert_same_val(
		false,
		is_file($tmp_dir . '/feed_904.json'),
		'delay_minutes=0 のときは状態ファイルを作成しないこと'
	);
	assert_same_val(
		false,
		FeedDelayHelper::has_pending_items(904, $tmp_dir),
		'状態ファイル未作成時は has_pending_items() が false を返すこと'
	);

	// 2. delay_minutes = 60 で初回観測 -> 59分後 -> 60分後の遷移
	$key2 = FeedDelayHelper::build_item_key('https://blog.fltech.dev/entry/2026/12/14/test', 'guid-hash-2');
	assert_same_val(
		true,
		FeedDelayHelper::evaluate_item(904, $key2, 60, 1000, $tmp_dir, [
			'link' => 'https://blog.fltech.dev/entry/2026/12/14/test',
			'title' => 'テスト記事',
		]),
		'初回観測時は遅延対象（true）となること'
	);
	assert_same_val(
		true,
		FeedDelayHelper::has_pending_items(904, $tmp_dir),
		'初回観測後は has_pending_items() が true になること'
	);

	// 59分後（3540秒後）も遅延継続し、first_seen が上書きされないこと
	assert_same_val(
		true,
		FeedDelayHelper::evaluate_item(904, $key2, 60, 1000 + 3540, $tmp_dir),
		'59分後は引き続き遅延対象（true）となること'
	);
	$state_after_59m = json_decode((string)file_get_contents($tmp_dir . '/feed_904.json'), true);
	assert_same_val(
		1000,
		$state_after_59m[$key2]['first_seen'] ?? null,
		'再評価時に first_seen が上書きされないこと'
	);

	// 60分後（3600秒後）で通過（false）し、保留ストアから削除されること
	assert_same_val(
		false,
		FeedDelayHelper::evaluate_item(904, $key2, 60, 1000 + 3600, $tmp_dir),
		'60分経過後は通過（false）となること'
	);
	assert_same_val(
		false,
		FeedDelayHelper::has_pending_items(904, $tmp_dir),
		'通過後は保留ストアから削除され has_pending_items() が false になること'
	);

	// 3. 保留中に clear_pending_item() を呼んだ場合（別フィード重複スキップ時）
	$key3 = FeedDelayHelper::build_item_key('https://example.com/post-3', 'guid-hash-3');
	assert_same_val(
		true,
		FeedDelayHelper::evaluate_item(905, $key3, 60, 2000, $tmp_dir),
		'別フィードで未登録の記事は初回遅延（true）となること'
	);
	assert_same_val(
		true,
		FeedDelayHelper::has_pending_items(905, $tmp_dir),
		'保留登録後は has_pending_items() が true になること'
	);
	FeedDelayHelper::clear_pending_item(905, $key3, $tmp_dir);
	assert_same_val(
		false,
		FeedDelayHelper::has_pending_items(905, $tmp_dir),
		'clear_pending_item() 後は即座に保留が削除され has_pending_items() が false になること'
	);

	// 4. build_item_key() の URL 正規化一致と不正 URL 時の GUID フォールバック
	$key_clean = FeedDelayHelper::build_item_key('https://blog.fltech.dev/entry/2026/12/14/test', 'guid-a');
	$key_utm = FeedDelayHelper::build_item_key('http://blog.fltech.dev/entry/2026/12/14/test/?utm_source=feed', 'guid-b');
	assert_same_val(
		$key_clean,
		$key_utm,
		'utm_source や末尾スラッシュ・スキーム違いでも同一の遅延キーが生成されること'
	);

	$key_invalid1 = FeedDelayHelper::build_item_key('not-a-valid-url', 'guid-hash-x');
	$key_invalid2 = FeedDelayHelper::build_item_key('not-a-valid-url', 'guid-hash-y');
	assert_true_val(
		str_starts_with($key_invalid1, 'guid:') && $key_invalid1 !== $key_invalid2,
		'不正 URL の場合は GUID ハッシュ由来のキーへフォールバックすること'
	);

	// 5. prune_expired() が 7日超のエントリのみ削除し、新しいエントリは残すこと
	$key_old = FeedDelayHelper::build_item_key('https://example.com/old', 'guid-old');
	$key_new = FeedDelayHelper::build_item_key('https://example.com/new', 'guid-new');
	FeedDelayHelper::evaluate_item(906, $key_old, 60, 1000, $tmp_dir);
	FeedDelayHelper::evaluate_item(906, $key_new, 60, 1000 + 604800, $tmp_dir);
	FeedDelayHelper::prune_expired(906, 1000 + 604800 + 1, $tmp_dir);
	$state_pruned = json_decode((string)file_get_contents($tmp_dir . '/feed_906.json'), true);
	assert_same_val(
		false,
		isset($state_pruned[$key_old]),
		'prune_expired() で 7日超の古い保留エントリが削除されること'
	);
	assert_same_val(
		true,
		isset($state_pruned[$key_new]),
		'prune_expired() で 7日以内の新しい保留エントリが残ること'
	);

	// 6. sanitize_delay_minutes() の入力検証
	assert_same_val(0, FeedDelayHelper::sanitize_delay_minutes(-10), '負数は 0 に正規化されること');
	assert_same_val(0, FeedDelayHelper::sanitize_delay_minutes(45), '許可リスト外の値は 0 に正規化されること');
	assert_same_val(60, FeedDelayHelper::sanitize_delay_minutes(60), '許可リスト内の値 60 はそのまま通ること');
	assert_same_val(1440, FeedDelayHelper::sanitize_delay_minutes(1440), '許可リスト内の値 1440 はそのまま通ること');

	// 7. 遅延時間短縮（120分 -> 30分）時の即時通過
	$key_shorten = FeedDelayHelper::build_item_key('https://example.com/shorten', 'guid-shorten');
	assert_same_val(
		true,
		FeedDelayHelper::evaluate_item(907, $key_shorten, 120, 5000, $tmp_dir),
		'120分設定時の初回観測は遅延（true）となること'
	);
	assert_same_val(
		false,
		FeedDelayHelper::evaluate_item(907, $key_shorten, 30, 5000 + 1800, $tmp_dir),
		'遅延設定を 30分に短縮したとき、既に 30分経過済みなら即通過（false）となること'
	);

	// 8. get_delay_options() のキー一覧確認
	assert_same_val(
		[0, 30, 60, 120, 180, 360, 720, 1440],
		array_keys(FeedDelayHelper::get_delay_options()),
		'get_delay_options() が期待される分数キー一覧を返すこと'
	);

	echo "OK: FeedDelayHelperTest all assertions passed.\n";
} finally {
	$files = glob($tmp_dir . '/*');
	if (is_array($files)) {
		foreach ($files as $f) {
			@unlink($f);
		}
	}
	@rmdir($tmp_dir);
}
