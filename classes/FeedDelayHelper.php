<?php
/**
 * フィード単位の記事取り込み遅延および保留状態ファイル管理ヘルパー。
 *
 * 集約フィードと集約元の個別フィードの両方を購読している環境で、
 * 先着優先の重複排除（UrlDedupeHelper）により集約フィード側が先に登録されるのを防ぐため、
 * 遅延対象フィードの新規記事候補を初回観測時刻（first_seen）から指定分数だけ保留する。
 */
class FeedDelayHelper {
	/** 保留状態エントリの自動掃除を行う経過上限（秒：7日） */
	private const DEFAULT_MAX_AGE_SECONDS = 604800;

	/** UI および設定値検証で許可する遅延時間（分）と表示ラベルの対応表 */
	private const DELAY_OPTIONS = [
		0 => 'Disabled',
		30 => '30 minutes',
		60 => '1 hour',
		120 => '2 hours',
		180 => '3 hours',
		360 => '6 hours',
		720 => '12 hours',
		1440 => '24 hours',
	];

	/**
	 * フィード設定画面のセレクトボックス用オプション一覧を返す。
	 *
	 * スタンドアロン単体テスト等で翻訳関数 __() が未定義の場合でも動作するよう配慮する。
	 *
	 * @return array<int, string>
	 */
	public static function get_delay_options(): array {
		if (!function_exists('__')) {
			return self::DELAY_OPTIONS;
		}

		$options = [];
		foreach (self::DELAY_OPTIONS as $minutes => $label) {
			$options[$minutes] = __($label);
		}
		return $options;
	}

	/**
	 * 入力された遅延時間（分）を許可リストの値へ正規化する。
	 *
	 * @param int $minutes 指定された遅延時間（分）
	 * @return int 許可リストに含まれる値（不正値・負数の場合は 0）
	 */
	public static function sanitize_delay_minutes(int $minutes): int {
		return array_key_exists($minutes, self::DELAY_OPTIONS) ? $minutes : 0;
	}

	/**
	 * 保留管理用の一意キーを生成する。
	 *
	 * URL の正規化（トラッキングパラメータ除去等）が可能な場合は正規化 URL の SHA-1 を用い、
	 * 不正 URL などで正規化できない場合はハッシュ済み GUID の SHA-1 へフォールバックする。
	 *
	 * @param string $entry_link 記事 URL
	 * @param string $entry_guid_hashed ハッシュ済み GUID
	 * @return string 保留管理キー
	 */
	public static function build_item_key(string $entry_link, string $entry_guid_hashed): string {
		$normalized = UrlDedupeHelper::normalize_url($entry_link);
		if ($normalized !== null) {
			return 'url:' . sha1($normalized);
		}
		return 'guid:' . sha1($entry_guid_hashed);
	}

	/**
	 * 指定フィードに遅延保留中の記事が 1 件以上存在するか判定する。
	 *
	 * @param int $feed_id フィード ID
	 * @param string|null $state_dir 状態ファイル保存ディレクトリ（省略時は Config::CACHE_DIR/feed-delay）
	 * @return bool 保留中の記事が存在する場合 true
	 */
	public static function has_pending_items(int $feed_id, ?string $state_dir = null): bool {
		try {
			$file = self::state_file_path($feed_id, $state_dir);
			if (!is_file($file)) {
				return false;
			}

			$raw = @file_get_contents($file);
			if (!is_string($raw) || $raw === '') {
				return false;
			}

			$decoded = json_decode($raw, true);
			return is_array($decoded) && $decoded !== [];
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * 新規記事候補を取り込み遅延でスキップすべきか判定し、保留状態を更新する。
	 *
	 * - delay_minutes <= 0 の場合は状態ファイルを作らず即 false（通過）を返す。
	 * - 初回観測時は現在時刻を first_seen として記録し true（遅延）を返す。
	 * - 遅延分数未満の経過であれば first_seen を維持して true（遅延継続）を返す。
	 * - 遅延分数以上が経過していれば保留ストアから削除し false（通過）を返す。
	 * - I/O 障害等の例外時はフェイルオープン（false）とし、記事欠損を防ぐ。
	 *
	 * @param int $feed_id フィード ID
	 * @param string $item_key build_item_key() で生成した一意キー
	 * @param int $delay_minutes 遅延時間（分）
	 * @param int|null $now 現在 UNIX タイムスタンプ（テスト用注入、省略時は time()）
	 * @param string|null $state_dir 状態ファイル保存ディレクトリ
	 * @param array{link?: string, title?: string} $meta デバッグ参照用の付加情報
	 * @return bool 遅延対象として今回スキップする場合 true、取り込む場合 false
	 */
	public static function evaluate_item(
		int $feed_id,
		string $item_key,
		int $delay_minutes,
		?int $now = null,
		?string $state_dir = null,
		array $meta = []
	): bool {
		if ($delay_minutes <= 0) {
			return false;
		}

		try {
			$now ??= time();
			$dir = self::resolve_state_dir($state_dir);
			if (!self::ensure_state_dir($dir)) {
				return false;
			}

			$file = self::state_file_path($feed_id, $dir);
			$fp = @fopen($file, 'c+');
			if ($fp === false) {
				return false;
			}
			@chmod($file, 0666);

			try {
				if (!@flock($fp, LOCK_EX)) {
					return false;
				}

				$state = self::read_state_from_fp($fp);

				if (!isset($state[$item_key]) || !is_array($state[$item_key]) || !isset($state[$item_key]['first_seen'])) {
					$state[$item_key] = [
						'first_seen' => $now,
						'link' => (string)($meta['link'] ?? ''),
						'title' => (string)($meta['title'] ?? ''),
					];
					if (!self::write_state_to_fp($fp, $state)) {
						return false;
					}
					return true;
				}

				$first_seen = (int)$state[$item_key]['first_seen'];
				$elapsed = $now - $first_seen;
				if ($elapsed < ($delay_minutes * 60)) {
					return true;
				}

				unset($state[$item_key]);
				self::write_state_to_fp($fp, $state);
				return false;
			} finally {
				@flock($fp, LOCK_UN);
				@fclose($fp);
			}
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * 既存登録済み・別フィード重複スキップ済みの記事キーを保留ストアから削除する。
	 *
	 * @param int $feed_id フィード ID
	 * @param string $item_key 削除対象キー
	 * @param string|null $state_dir 状態ファイル保存ディレクトリ
	 */
	public static function clear_pending_item(int $feed_id, string $item_key, ?string $state_dir = null): void {
		try {
			$file = self::state_file_path($feed_id, $state_dir);
			if (!is_file($file)) {
				return;
			}

			$fp = @fopen($file, 'c+');
			if ($fp === false) {
				return;
			}

			try {
				if (!@flock($fp, LOCK_EX)) {
					return;
				}

				$state = self::read_state_from_fp($fp);
				if (!isset($state[$item_key])) {
					return;
				}

				unset($state[$item_key]);
				self::write_state_to_fp($fp, $state);
			} finally {
				@flock($fp, LOCK_UN);
				@fclose($fp);
			}
		} catch (\Throwable) {
			// 掃除失敗時もフィード更新全体には影響させない
		}
	}

	/**
	 * フィードから消えて長期間経過した古い保留エントリを掃除する。
	 *
	 * @param int $feed_id フィード ID
	 * @param int|null $now 現在 UNIX タイムスタンプ（テスト用注入、省略時は time()）
	 * @param string|null $state_dir 状態ファイル保存ディレクトリ
	 * @param int $max_age_seconds 保持上限秒数（既定: 7日）
	 */
	public static function prune_expired(
		int $feed_id,
		?int $now = null,
		?string $state_dir = null,
		int $max_age_seconds = self::DEFAULT_MAX_AGE_SECONDS
	): void {
		try {
			$file = self::state_file_path($feed_id, $state_dir);
			if (!is_file($file)) {
				return;
			}

			$now ??= time();
			$expire_before = $now - $max_age_seconds;

			$fp = @fopen($file, 'c+');
			if ($fp === false) {
				return;
			}

			try {
				if (!@flock($fp, LOCK_EX)) {
					return;
				}

				$state = self::read_state_from_fp($fp);
				if ($state === []) {
					return;
				}

				$changed = false;
				foreach ($state as $key => $entry) {
					$first_seen = is_array($entry) ? (int)($entry['first_seen'] ?? 0) : 0;
					if ($first_seen < $expire_before) {
						unset($state[$key]);
						$changed = true;
					}
				}

				if ($changed) {
					self::write_state_to_fp($fp, $state);
				}
			} finally {
				@flock($fp, LOCK_UN);
				@fclose($fp);
			}
		} catch (\Throwable) {
			// 掃除失敗時もフィード更新全体には影響させない
		}
	}

	/**
	 * 状態ファイル保存先ディレクトリを解決する。
	 *
	 * @param string|null $state_dir 明示指定ディレクトリ
	 * @return string 末尾スラッシュなしのディレクトリパス
	 */
	private static function resolve_state_dir(?string $state_dir): string {
		if ($state_dir === null) {
			return rtrim((string)Config::get(Config::CACHE_DIR), '/') . '/feed-delay';
		}
		return rtrim($state_dir, '/');
	}

	/**
	 * フィード ID に対応する状態ファイルパスを返す。
	 *
	 * @param int $feed_id フィード ID
	 * @param string|null $state_dir 明示指定ディレクトリ
	 * @return string 状態ファイルの絶対パス
	 */
	private static function state_file_path(int $feed_id, ?string $state_dir): string {
		return self::resolve_state_dir($state_dir) . '/feed_' . $feed_id . '.json';
	}

	/**
	 * 状態ファイル保存ディレクトリを作成する（存在しない場合のみ）。
	 *
	 * @param string $dir ディレクトリパス
	 * @return bool 使用可能であれば true
	 */
	private static function ensure_state_dir(string $dir): bool {
		if (is_dir($dir)) {
			return true;
		}
		if (!@mkdir($dir, 0777, true) && !is_dir($dir)) {
			return false;
		}
		@chmod($dir, 0777);
		return true;
	}

	/**
	 * ロック済みファイルハンドルから JSON 状態を読み込む。
	 *
	 * @param resource $fp オープン済みファイルハンドル
	 * @return array<string, mixed>
	 */
	private static function read_state_from_fp($fp): array {
		rewind($fp);
		$raw = stream_get_contents($fp);
		if (!is_string($raw) || $raw === '') {
			return [];
		}
		$decoded = json_decode($raw, true);
		return is_array($decoded) ? $decoded : [];
	}

	/**
	 * ロック済みファイルハンドルへ JSON 状態を書き戻す。
	 *
	 * 空配列時は {} として保存し、JSON オブジェクト形式を維持する。
	 *
	 * @param resource $fp オープン済みファイルハンドル
	 * @param array<string, mixed> $state 状態配列
	 * @return bool 書き込み成功時 true
	 */
	private static function write_state_to_fp($fp, array $state): bool {
		$payload = $state === [] ? (object)[] : $state;
		$encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if ($encoded === false) {
			return false;
		}

		if (!rewind($fp) || !ftruncate($fp, 0)) {
			return false;
		}
		$written = fwrite($fp, $encoded);
		fflush($fp);
		return $written !== false;
	}
}
