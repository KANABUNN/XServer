<?php

declare(strict_types=1);

/**
 * 団体管理（第3段階・PR2）：ID7 への保存（基本情報の変更・団体の登録）、確認コード・セッションの無効化、
 * Forms の団体一覧（キャッシュ）の更新、部室（ID28）の団体名の取り直し、変更履歴
 *
 * kintone は FakeKintone（メモリ上の模擬）、DB はローカルの MariaDB を使う（roster_workflow_test.php と同じ準備）。
 *   php -d extension=pdo_mysql -d extension=mbstring tests/roster_group_edit_test.php
 * テストは fitsc_forms の roster_* テーブルを空にするため、本番・共有のDBでは絶対に実行しないこと。
 */

$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/roster_group_edit_test_' . getmypid();
@mkdir($tmp, 0700, true);
$db = [
    'driver' => 'mysql',
    'host' => getenv('ROSTER_TEST_DB_HOST') ?: '127.0.0.1',
    'port' => (int)(getenv('ROSTER_TEST_DB_PORT') ?: 33306),
    'charset' => 'utf8mb4',
    'user' => getenv('ROSTER_TEST_DB_USER') ?: 'root',
    'password' => getenv('ROSTER_TEST_DB_PASS') ?: 'roster-test-root',
];
$makeConfig = static function (bool $writable) use ($db, $tmp): array {
    return [
        'timezone' => 'Asia/Tokyo',
        'db_connections' => [
            'forms' => $db + ['dbname' => 'fitsc_forms'],
            'org' => $db + ['dbname' => 'fitsc_org'],
            'account' => $db + ['dbname' => 'fitsc_account'],
        ],
        'db' => $db + ['dbname' => 'fitsc_book', 'pass' => $db['password']],
        'forms_db' => $db + ['dbname' => 'fitsc_forms', 'pass' => $db['password']],
        'kintone' => ['storage_root' => $tmp . '/kintone_storage'],
        'roster' => [
            'groups' => ['write_enabled' => $writable],
            'worker' => ['lock_file' => $tmp . '/worker.lock'],
            'verification' => ['mail_transport' => 'log'],
        ],
    ];
};
file_put_contents($tmp . '/config.php', '<?php return ' . var_export($makeConfig(true), true) . ';');
file_put_contents($tmp . '/config_off.php', '<?php return ' . var_export($makeConfig(false), true) . ';');
putenv('FITSC_CONFIG_FILE=' . $tmp . '/config.php');
putenv('FITSC_ROSTER_DEV_MAIL=1');

require_once dirname(__DIR__) . '/apps/roster_core/bootstrap.php';

$GLOBALS['failures'] = 0;
$GLOBALS['passes'] = 0;
function check(bool $condition, string $label, mixed $detail = null): void
{
    if ($condition) {
        $GLOBALS['passes']++;
        echo "  ok  - {$label}\n";
        return;
    }
    $GLOBALS['failures']++;
    echo "  NG  - {$label}" . ($detail !== null ? ' :: ' . (is_scalar($detail) ? (string)$detail : json_encode($detail, JSON_UNESCAPED_UNICODE)) : '') . "\n";
}
function section(string $title): void
{
    echo "\n# {$title}\n";
}
/** 例外のメッセージ（投げられなければ空文字） */
function error_of(callable $fn): string
{
    try {
        $fn();
    } catch (RosterException $e) {
        return $e->getMessage();
    }
    return '';
}
function group_of(FakeKintone $fake, string $code): array
{
    foreach ($fake->groups as $g) {
        if ($g['id'] === $code) {
            return $g;
        }
    }
    return [];
}
/** 画面の入力の形（いまの ID7 の値） */
function input_of(FakeKintone $fake, string $code, array $override = []): array
{
    $g = group_of($fake, $code);
    return $override + [
        'name' => $g['name'], 'name_kana' => $g['name_kana'] ?? '', 'status' => $g['status'], 'rank' => $g['rank'],
        'founding_day' => $g['founding_day'] ?? '', 'mail' => $g['mail'], 'belong' => $g['belong'][0] ?? '',
    ];
}

require_once __DIR__ . '/support/fake_kintone.php';
$fake = new FakeKintone();
roster_kintone_test_transport(fn(string $m, string $p, array $payload, int $t): array => $fake->handle($m, $p, $payload, $t), true);

$pdo = roster_db();
$tables = ['roster_apply_steps', 'roster_group_apply_guards', 'roster_officer_history', 'roster_apply_attempts', 'roster_apply_jobs', 'roster_acceptances', 'roster_reviews', 'roster_revisions', 'roster_row_links', 'roster_cases', 'roster_group_verifications', 'roster_group_directory', 'roster_worker_heartbeats', 'roster_group_changes'];
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($tables as $table) {
    $pdo->exec('TRUNCATE TABLE ' . $table);
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$pdo->exec("DELETE FROM managed_forms WHERE slug LIKE 'roster-group-edit-test-%'");
$pdo->prepare('INSERT INTO managed_forms (slug, name, is_active, settings_json) VALUES (:slug, :name, 1, :settings)')->execute([
    ':slug' => 'roster-group-edit-test-' . getmypid(),
    ':name' => '2026年度 部員名簿（団体変更テスト）',
    ':settings' => json_encode(['form_type' => 'roster', 'roster_fiscal_year' => 2026], JSON_UNESCAPED_UNICODE),
]);
$formId = (int)$pdo->lastInsertId();
$form = roster_form_row($pdo, $formId);
$staff = ['id' => 9001, 'login_id' => 'staff01', 'display_name' => '担当 花子'];
roster_directory_refresh($pdo);
// 全件更新の時刻を過去にしておき、1団体の保存で最終更新日時が変わらないことを確かめる
$pdo->exec("UPDATE roster_group_directory SET refreshed_at = '2026-12-01 09:00:00'");

section('書込みが無効のとき');
file_put_contents($tmp . '/disabled.php', '<?php require ' . var_export(dirname(__DIR__) . '/apps/roster_core/bootstrap.php', true) . ';'
    . 'try { roster_group_update("CA056", 1, [], []); echo "saved"; } catch (RosterException $e) { echo $e->reason, "|", $e->getMessage(); }');
$cmd = escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql -d extension=mbstring ' . escapeshellarg($tmp . '/disabled.php');
$env = ['FITSC_CONFIG_FILE' => $tmp . '/config_off.php'] + getenv();
$proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
$out = stream_get_contents($pipes[1]);
proc_close($proc);
check(str_starts_with((string)$out, 'disabled|') && str_contains((string)$out, 'roster.groups.write_enabled'), 'write_enabled が false なら変更を拒否する（kintone を読む前に止まる）', $out);
check(roster_group_write_enabled(), 'このテストの設定では write_enabled が true');

section('入力の確認');
$formDef = roster_kintone_group_form();
check($formDef['status']['options'] === FakeKintone::GROUP_STATUSES && $formDef['rank']['options'] === FakeKintone::GROUP_RANKS && $formDef['name_kana']['required'], 'ID7 のフォームから選択肢（並び順）と必須を読む', $formDef['status']);
$choices = roster_group_belong_choices(roster_kintone_fetch_group_records()['groups']);
check(array_column($choices, 'code') === ['B_CULTURE', 'B_ORG', 'B_SPORTS'], '所属の選択肢は ID7 で使われている所属', $choices);
$base = input_of($fake, 'CA056');
check(str_contains(error_of(fn() => roster_group_validate_input(['name' => ''] + $base, $formDef, false, $choices)), '団体名を入力してください'), '団体名が空なら拒否');
check(str_contains(error_of(fn() => roster_group_validate_input(['mail' => 'not-a-mail'] + $base, $formDef, false, $choices)), '団体メールの形式'), '団体メールの形式を確かめる');
check(str_contains(error_of(fn() => roster_group_validate_input(['status' => '休部'] + $base, $formDef, false, $choices)), 'ID7 の選択肢にありません'), '活動状況は ID7 の選択肢から');
check(str_contains(error_of(fn() => roster_group_validate_input(['belong' => 'B_UNKNOWN'] + $base, $formDef, false, $choices)), '所属は一覧から選んでください'), '所属は一覧から');
check(str_contains(error_of(fn() => roster_group_validate_input(['founding_day' => '2026-02-30'] + $base, $formDef, false, $choices)), '結成日の日付'), '結成日の日付を確かめる');
check(str_contains(error_of(fn() => roster_group_validate_input(['name_kana' => ''] + $base, $formDef, false, $choices)), '団体名かなを入力してください'), 'ID7 で必須の団体名かなも必須');
$v = roster_group_validate_input(['mail' => 'ＮＡＺＯ２@example.jp', 'name' => '　謎解き　'] + $base, $formDef, false, $choices);
check($v['mail'] === 'NAZO2@example.jp' && $v['name'] === '謎解き' && !isset($v['code']) && !isset($v['org']), '全角を半角に・前後の空白を除く。変更では識別記号・組織を読まない', $v);
check(!isset(roster_group_validate_input(['belong' => ROSTER_GROUP_KEEP] + $base, $formDef, false, $choices)['belong']), '所属「変えない」は所属を送らない');
check(str_contains(error_of(fn() => roster_group_validate_input(['code' => '日本語', 'org' => 'X'] + $base, $formDef, true, $choices)), '識別記号は半角英数字'), '登録：識別記号の形式');
check(str_contains(error_of(fn() => roster_group_validate_input(['code' => 'CA100', 'org' => ''] + $base, $formDef, true, $choices)), '組織（cybozu の組織コード）を入力'), '登録：組織コードは必須');

section('変更：リビジョン・変更なし');
$writes = $fake->groupWrites;
check(str_contains(error_of(fn() => roster_group_update('CA056', 5, $base, $staff)), '画面を開いた後に kintone で更新されています'), '画面を開いた後に kintone で変わっていたら保存しない');
$r = roster_group_update('CA056', 1, $base, $staff);
check($r['status'] === 'unchanged' && $fake->groupWrites === $writes && $r['history_id'] === null, '変わった項目がなければ保存しない', $r);
check(str_contains(error_of(fn() => roster_group_update('ZZ999', 1, $base, $staff)), 'ID7 にありません'), 'ID7 にない団体は変更できない');

section('変更：かな・結成日（確認コードも部室も触らない）');
$latestBefore = (string)$pdo->query('SELECT MAX(refreshed_at) FROM roster_group_directory')->fetchColumn();
$r = roster_group_update('CA056', 1, input_of($fake, 'CA056', ['name_kana' => 'なぞときさーくる', 'founding_day' => '2019-04-01']), $staff);
check($r['status'] === 'saved' && array_keys($r['diff']) === ['name_kana', 'founding_day'] && $r['revision_before'] === 1 && $r['revision_after'] === 2, '変わった2項目だけを送って保存し、リビジョンが進む', $r);
check(group_of($fake, 'CA056')['name_kana'] === 'なぞときさーくる' && group_of($fake, 'CA056')['founding_day'] === '2019-04-01', 'ID7 に保存される');
check(!array_key_exists('revoked', $r['effects']) && !array_key_exists('clubroom', $r['effects']) && $r['effects']['cache'] === 'ok', '団体メール・活動状況・団体名を変えていなければ、確認コードと部室はそのまま', $r['effects']);
check((string)$pdo->query('SELECT MAX(refreshed_at) FROM roster_group_directory')->fetchColumn() === $latestBefore, '1団体の保存では、団体一覧の最終更新日時を変えない');
$changes = roster_group_changes($pdo, 'CA056');
check(count($changes) === 1 && $changes[0]['action'] === 'update' && (int)$changes[0]['revision_before'] === 1 && (int)$changes[0]['revision_after'] === 2 && $changes[0]['changes']['name_kana']['before'] === 'ふっこうだいなぞときさーくる' && $changes[0]['changes']['name_kana']['after'] === 'なぞときさーくる' && $changes[0]['actor_login'] === 'staff01', '変更履歴に担当者・変更前後・リビジョンを残す', $changes[0] ?? null);

section('変更：団体名（Forms のキャッシュと部室を取り直す）');
$r = roster_group_update('CA056', 2, input_of($fake, 'CA056', ['name' => '福工大謎解き同好会']), $staff);
check($r['status'] === 'saved' && ($r['effects']['clubroom']['status'] ?? '') === 'synced' && $r['effects']['clubroom']['updated'] === 1, '団体名を変えると、部室の該当レコードを取り直す', $r['effects']);
check($fake->clubRooms[0]['group_name'] === '福工大謎解き同好会' && $fake->clubRooms[0]['revision'] === 4 && $fake->clubRooms[1]['revision'] === 1, '部室（ID28）の CA056 のレコードだけが新しい団体名になる', $fake->clubRooms);
check(roster_directory_get('CA056', $pdo)['group_name'] === '福工大謎解き同好会', 'Forms の団体一覧（キャッシュ）もすぐに新しい団体名になる');
$lines = roster_group_effect_lines($r['effects']);
check(str_contains(implode(' ', array_column($lines, 1)), '部室（ID28）の 1件の団体名を取り直しました'), '結果の文：部室を取り直した件数', $lines);

section('変更：団体メール（確認コード・確認済みセッションを無効にする）');
$insertVerification = static function (string $group, ?string $verifiedAt, string $expiresAt, string $sessionId, string $code) use ($pdo, $formId): int {
    $salt = bin2hex(random_bytes(16));
    $pdo->prepare('INSERT INTO roster_group_verifications (form_id, group_code, email_masked, code_salt, code_hash, session_ref, attempts, expires_at, verified_at, created_at) VALUES (:f, :g, :m, :s, :h, :r, 0, :e, :v, :c)')->execute([
        ':f' => $formId, ':g' => $group, ':m' => 'n***@example.jp', ':s' => $salt, ':h' => hash('sha256', $salt . ':' . $code), ':r' => hash('sha256', $sessionId),
        ':e' => $expiresAt, ':v' => $verifiedAt, ':c' => roster_now_sql(-60),
    ]);
    return (int)$pdo->lastInsertId();
};
$pending = $insertVerification('CA056', null, roster_now_sql(600), 'sess-pending', '123456');
$verified = $insertVerification('CA056', roster_now_sql(-600), roster_now_sql(-300), 'sess-verified', '111111');
$oldExpired = $insertVerification('CA056', null, roster_now_sql(-86400), 'sess-old', '222222');
$otherGroup = $insertVerification('CA001', roster_now_sql(-600), roster_now_sql(-300), 'sess-other', '333333');
$sessionOf = static fn(int $vid, string $group): array => ['roster_auth' => [$formId => ['group_code' => $group, 'verification_id' => $vid, 'verified_at' => time() - 600, 'expires_at' => time() + 3600]]];
check(roster_session_group($sessionOf($verified, 'CA056'), $formId) !== null, '変更前：確認済みのセッションは使える');
$r = roster_group_update('CA056', 3, input_of($fake, 'CA056', ['mail' => 'nazo-new@example.jp']), $staff);
check($r['status'] === 'saved' && $r['effects']['revoked'] === 2, 'いま有効な確認コード1件と確認済みセッション1件を無効にする', $r['effects']);
$revoked = $pdo->query('SELECT id, revoked_at IS NOT NULL AS r FROM roster_group_verifications ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
check((int)$revoked[$pending] === 1 && (int)$revoked[$verified] === 1 && (int)$revoked[$oldExpired] === 0 && (int)$revoked[$otherGroup] === 0, '期限切れの古いコードとほかの団体のものは変えない', $revoked);
check(roster_session_group($sessionOf($verified, 'CA056'), $formId) === null, '無効にした確認済みのセッションでは名簿を開けない');
check(roster_session_group($sessionOf($otherGroup, 'CA001'), $formId) !== null, 'ほかの団体のセッションは使える');
check(roster_session_group($sessionOf($otherGroup, 'CA056'), $formId) === null && roster_session_group($sessionOf(0, 'CA056'), $formId) === null, '別の団体の確認・確認の記録がないセッションは使えない');
check(str_contains(error_of(fn() => roster_verification_confirm($form, $pending, '123456', 'sess-pending')), '団体の登録内容（団体メール・活動状況）が変わった'), '無効にした確認コードは、正しいコードでも使えない');
check(roster_directory_get('CA056', $pdo)['group_email'] === 'nazo-new@example.jp', '確認コードは新しい団体メールへ送られる（キャッシュを更新済み）');
check(!array_key_exists('clubroom', $r['effects']), '団体名を変えていなければ部室は触らない');

section('変更：kintone が拒否・失敗したとき');
$writes = $fake->groupWrites;
check(str_contains(error_of(fn() => roster_group_update('CA056', 4, input_of($fake, 'CA056', ['mail' => 'hockey@example.jp']), $staff)), '団体メール：値がほかのレコードと重複しています'), 'ほかの団体と同じ団体メールは kintone が拒否し、その理由を出す');
check($fake->groupWrites === $writes && group_of($fake, 'CA056')['mail'] === 'nazo-new@example.jp', '拒否されたら ID7 は変わらない');
$fake->inject = static fn(string $m, string $p, array $payload): ?array => $m === 'PUT' && (int)$payload['app'] === 7 ? ['status' => 403, 'body' => ['code' => 'GAIA_NO01', 'message' => 'no permission']] : null;
$e = error_of(fn() => roster_group_update('CA056', 4, input_of($fake, 'CA056', ['name_kana' => 'てすと']), $staff));
check(str_contains($e, 'API トークンに編集の権限がありません') && str_contains($e, 'groups'), '編集の権限がないトークンなら、トークンを替えるよう案内する', $e);
$fake->inject = static fn(string $m, string $p, array $payload): ?string => $m === 'PUT' && (int)$payload['app'] === 7 ? 'apply_then_timeout' : null;
$r = roster_group_update('CA056', 4, input_of($fake, 'CA056', ['name_kana' => 'なぞとき']), $staff);
check($r['status'] === 'saved' && $r['revision_after'] === 5, '応答が届かなくても、読み戻して保存できていれば続ける', $r);
$fake->inject = static fn(string $m, string $p, array $payload): ?string => $m === 'PUT' && (int)$payload['app'] === 7 ? 'timeout_not_applied' : null;
check(str_contains(error_of(fn() => roster_group_update('CA056', 5, input_of($fake, 'CA056', ['name_kana' => 'ぬ']), $staff)), '保存できたか確認できませんでした'), '応答が届かず保存されていなければ、確かめるよう案内する');
$fake->inject = null;
check(group_of($fake, 'CA056')['name_kana'] === 'なぞとき', '保存されなかった値は ID7 に入っていない');

section('変更：活動状況（Forms から外れる）と所属');
$r = roster_group_update('CA056', 5, input_of($fake, 'CA056', ['status' => '休止', 'belong' => 'B_SPORTS']), $staff);
check($r['status'] === 'saved' && array_keys($r['diff']) === ['status', 'belong'] && array_key_exists('revoked', $r['effects']), '活動状況を変えると確認コードの無効化も行う', $r);
check(group_of($fake, 'CA056')['belong'] === ['B_SPORTS'] && $r['diff']['belong']['after'] === 'B_SPORTSの所属（B_SPORTS）', '所属は組織コードで保存し、読み戻した名前を履歴に残す', $r['diff']);
check(!roster_directory_is_eligible(roster_directory_get('CA056', $pdo)), '休止にすると、すぐに Forms の団体選択から外れる');

section('部室（ID28）');
$state = roster_group_clubroom_state(roster_kintone_find_group_record('CA001'));
check($state['configured'] && count($state['records']) === 2 && $state['out_of_sync'] === 0, '部室のその団体のレコードと、ID7 と同じかを読む', $state);
// kintone の画面以外（API など）で ID7 の団体名が変わり、部室が古いまま
foreach ($fake->groups as &$g) {
    if ($g['id'] === 'CA001') {
        $g['name'] = 'アイスホッケー部';
    }
}
unset($g);
$state = roster_group_clubroom_state(roster_kintone_find_group_record('CA001'));
check($state['out_of_sync'] === 2, '団体名が違う部室のレコードを数える', $state);
$fake->lookupSourcesReadable = false;
$res = roster_group_clubroom_sync_now('CA001', $staff);
check($res['status'] === 'failed' && $res['failed'] === 2 && str_contains((string)$res['error'], 'トークンの権限'), 'ID7 のトークンを読めないと部室を更新できず、理由を返す', $res);
$fake->lookupSourcesReadable = true;
$res = roster_group_clubroom_sync_now('CA001', $staff);
check($res['status'] === 'synced' && $res['updated'] === 2 && $fake->clubRooms[1]['group_name'] === 'アイスホッケー部' && $fake->clubRooms[2]['group_name'] === 'アイスホッケー部', '「部室を合わせる」で2件とも取り直す', $res);
check(roster_group_clubroom_sync_now('CA001', $staff)['status'] === 'in_sync', '同じなら書き込まない');
check(roster_group_changes($pdo, 'CA001')[0]['action'] === 'clubroom', '部室の取り直しも変更履歴に残す');
$r = roster_group_update('OR001', 1, input_of($fake, 'OR001', ['name' => '学生自治会（本部）']), $staff);
check(($r['effects']['clubroom']['status'] ?? '') === 'none', '部室のない団体は、部室の取り直しをしない', $r['effects']);

section('登録');
$new = ['code' => 'ca100', 'org' => 'CA100', 'name' => '新しい同好会', 'name_kana' => 'あたらしいどうこうかい', 'status' => '結成登録中', 'rank' => '手続き中', 'founding_day' => '', 'mail' => 'new@example.jp', 'belong' => 'B_ORG'];
check(str_contains(error_of(fn() => roster_group_create(['code' => 'CA001'] + $new, $staff)), 'すでに ID7 にあります'), '既にある識別記号は登録できない');
check(str_contains(error_of(fn() => roster_group_create(['org' => 'NOPE'] + $new, $staff)), '組織：組織が存在しません'), 'cybozu にない組織コードは kintone が拒否し、その理由を出す');
check(str_contains(error_of(fn() => roster_group_create(['mail' => 'hockey@example.jp'] + $new, $staff)), '重複'), 'ほかの団体と同じ団体メールは登録できない');
$count = count($fake->groups);
$r = roster_group_create($new, $staff);
check($r['status'] === 'created' && $r['code'] === 'CA100' && $r['record_id'] === $count + 1 && count($fake->groups) === $count + 1, '識別記号を大文字にして ID7 に登録する', $r);
$added = group_of($fake, 'CA100');
check($added['org'] === ['CA100'] && $added['belong'] === ['B_ORG'] && $added['status'] === '結成登録中' && ($added['founding_day'] ?? '') === '', '組織・所属・活動状況を保存し、空の結成日は送らない', $added);
$cached = roster_directory_get('CA100', $pdo);
check(is_array($cached) && $cached['group_name'] === '新しい同好会' && !roster_directory_is_eligible($cached), 'Forms の団体一覧にすぐ入る（格が手続き中なので団体選択には出ない）', $cached);
check(roster_group_changes($pdo, 'CA100')[0]['action'] === 'create' && roster_group_changes($pdo, 'CA100')[0]['revision_before'] === null, '登録も変更履歴に残す');

echo "\n" . $GLOBALS['passes'] . ' passed, ' . $GLOBALS['failures'] . " failed\n";
exit($GLOBALS['failures'] > 0 ? 1 : 0);
