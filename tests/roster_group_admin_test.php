<?php

declare(strict_types=1);

/**
 * 団体管理（第3段階・初版）：ID7 の一覧・詳細、Forms の団体選択に出るかの判定、代表者の履歴の手動記録
 *
 * kintone は FakeKintone（メモリ上の模擬）、DB はローカルの MariaDB を使う（roster_workflow_test.php と同じ準備）。
 *   php -d extension=pdo_mysql -d extension=mbstring tests/roster_group_admin_test.php
 * テストは fitsc_forms の roster_* テーブルを空にするため、本番・共有のDBでは絶対に実行しないこと。
 */

$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/roster_group_admin_test_' . getmypid();
@mkdir($tmp, 0700, true);
$db = [
    'driver' => 'mysql',
    'host' => getenv('ROSTER_TEST_DB_HOST') ?: '127.0.0.1',
    'port' => (int)(getenv('ROSTER_TEST_DB_PORT') ?: 33306),
    'charset' => 'utf8mb4',
    'user' => getenv('ROSTER_TEST_DB_USER') ?: 'root',
    'password' => getenv('ROSTER_TEST_DB_PASS') ?: 'roster-test-root',
];
$config = [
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
        'worker' => ['lock_file' => $tmp . '/worker.lock'],
        'verification' => ['mail_transport' => 'log'],
    ],
];
file_put_contents($tmp . '/config.php', '<?php return ' . var_export($config, true) . ';');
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
function rejects(callable $fn, string $needle): bool
{
    try {
        $fn();
    } catch (RosterException $e) {
        return str_contains($e->getMessage(), $needle);
    }
    return false;
}
function item_of(array $list, string $rawCode): ?array
{
    foreach ($list['items'] as $item) {
        if ($item['group']['raw_code'] === $rawCode) {
            return $item;
        }
    }
    return null;
}
function codes_of(array $list): array
{
    return array_map(static fn(array $i): string => $i['group']['raw_code'], $list['items']);
}

require_once __DIR__ . '/support/fake_kintone.php';
$fake = new FakeKintone();
$fake->groups = [
    ['id' => 'CA056', 'name' => '福工大謎解きサークル', 'name_kana' => 'ふっこうだいなぞときさーくる', 'rank' => '同好会', 'status' => '活動中', 'mail' => 'nazo@example.jp', 'belong' => ['B_DOUKOU'], 'founding_day' => '2020-04-01', 'founder_name' => '結成 太郎', 'founder_student_id' => 'BM20001', 'updated_at' => '2026-04-01T00:00:00Z'],
    ['id' => 'CA001', 'name' => 'アイスホッケー', 'rank' => '部', 'status' => '活動中', 'mail' => 'hockey@example.jp'],
    ['id' => 'CA099', 'name' => '解散した部', 'rank' => '部', 'status' => '解散', 'mail' => 'gone@example.jp'],
    ['id' => 'PR001', 'name' => '手続き中の団体', 'rank' => '手続き中', 'status' => '結成登録中', 'mail' => 'pr@example.jp'],
    ['id' => 'CA077', 'name' => 'メールのない部', 'rank' => '部', 'status' => '活動中', 'mail' => ''],
    ['id' => 'ca 08', 'name' => '識別記号に空白', 'rank' => '部', 'status' => '活動中', 'mail' => 'space@example.jp'],
];
roster_kintone_test_transport(fn(string $m, string $p, array $payload, int $t): array => $fake->handle($m, $p, $payload, $t), true);

$pdo = roster_db();
$tables = ['roster_apply_steps', 'roster_group_apply_guards', 'roster_officer_history', 'roster_apply_attempts', 'roster_apply_jobs', 'roster_acceptances', 'roster_reviews', 'roster_revisions', 'roster_row_links', 'roster_cases', 'roster_group_verifications', 'roster_group_directory', 'roster_worker_heartbeats'];
$truncate = static function () use ($pdo, $tables): void {
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($tables as $table) {
        $pdo->exec('TRUNCATE TABLE ' . $table);
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
};
$truncate();
$pdo->exec("DELETE FROM managed_forms WHERE slug LIKE 'roster-group-admin-test-%'");
$pdo->prepare('INSERT INTO managed_forms (slug, name, is_active, settings_json) VALUES (:slug, :name, 1, :settings)')->execute([
    ':slug' => 'roster-group-admin-test-' . getmypid(),
    ':name' => '2026年度 部員名簿（団体管理テスト）',
    ':settings' => json_encode(['form_type' => 'roster', 'roster_fiscal_year' => 2026], JSON_UNESCAPED_UNICODE),
]);
$formId = (int)$pdo->lastInsertId();
$form = roster_form_row($pdo, $formId);
$staff = ['id' => 9001, 'login_id' => 'staff01', 'display_name' => '担当 花子'];

section('一覧と Forms の団体選択（キャッシュ取得の直後）');
$before = roster_group_admin_list();
check($before['source'] === 'kintone' && $before['counts']['shown'] === 0, 'キャッシュがないうちは、どの団体も Forms に出ない', $before['counts']);
check(item_of($before, 'CA056')['forms']['now_reason'] === '団体一覧（キャッシュ）にまだない' && item_of($before, 'CA056')['forms']['next'] === true && item_of($before, 'CA056')['forms']['pending'], 'キャッシュにない団体は「まだない」、次の更新で表示される', item_of($before, 'CA056')['forms']);
roster_directory_refresh($pdo);
$list = roster_group_admin_list();
check(codes_of($list) === ['CA001', 'CA056', 'CA077', 'CA099', 'PR001', 'ca 08'], '識別記号の順に並び、識別記号が正しくないレコードも最後に出す', codes_of($list));
$ca056 = item_of($list, 'CA056');
check($ca056['in_kintone'] && $ca056['forms']['now'] && $ca056['forms']['next'] && !$ca056['forms']['pending'] && $ca056['forms']['cache_diff'] === [], '活動中の同好会は Forms に表示中で、キャッシュと ID7 が同じ', $ca056['forms']);
check($ca056['group']['name_kana'] === 'ふっこうだいなぞときさーくる' && $ca056['group']['belong'][0]['code'] === 'B_DOUKOU' && $ca056['group']['org'][0]['code'] === 'CA056' && $ca056['group']['founder_student_id'] === 'BM20001', 'かな・所属・組織・結成者を ID7 から読む', $ca056['group']);
check($ca056['group']['updated_at'] === '2026-04-01 09:00', 'ID7 の更新日時を日本時間で表示する', $ca056['group']['updated_at']);
check(item_of($list, 'CA099')['forms']['now'] === false && item_of($list, 'CA099')['forms']['now_reason'] === '活動状況「解散」は対象外', '解散した団体は出ない（理由つき）', item_of($list, 'CA099')['forms']);
check(item_of($list, 'PR001')['forms']['now_reason'] === '格「手続き中」は対象外', '格が対象外の団体は出ない（理由つき）', item_of($list, 'PR001')['forms']);
check(item_of($list, 'ca 08')['group']['code'] === '' && str_contains(item_of($list, 'ca 08')['forms']['next_reason'], '識別記号「ca 08」が正しくない') && !item_of($list, 'ca 08')['forms']['now'], '識別記号が正しくない団体は Forms に出ない（理由つき）', item_of($list, 'ca 08')['forms']);
check(item_of($list, 'CA077')['forms']['now'] && str_contains(implode('', item_of($list, 'CA077')['forms']['warnings']), '団体メールがない') && $list['counts']['no_mail'] === 1, '団体メールのない団体は、表示中でも確認コードを送れないと警告する', item_of($list, 'CA077')['forms']);
check($list['counts'] === ['total' => 6, 'shown' => 3, 'hidden' => 3, 'pending' => 0, 'no_mail' => 1], '件数（表示中・出ない・次の更新で変わる・メールなし）', $list['counts']);

section('ID7 が変わったとき（次の更新で変わる）');
$fake->groups[0]['name'] = '福工大謎解き同好会';
$fake->groups[1]['status'] = '休止';
$fake->groups[] = ['id' => 'CA200', 'name' => '新しい部', 'rank' => '部', 'status' => '結成登録中', 'mail' => 'new@example.jp'];
array_splice($fake->groups, 2, 1); // CA099 を ID7 から消す
$list = roster_group_admin_list();
$ca056 = item_of($list, 'CA056');
check($ca056['forms']['pending'] && $ca056['forms']['now'] && $ca056['forms']['cache_diff'] === [['label' => '団体名', 'kintone' => '福工大謎解き同好会', 'cache' => '福工大謎解きサークル']], '団体名の変更は、ID7 とキャッシュの違いとして出す', $ca056['forms']);
$ca001 = item_of($list, 'CA001');
check($ca001['forms']['now'] && !$ca001['forms']['next'] && $ca001['forms']['next_reason'] === '活動状況「休止」は対象外' && $ca001['forms']['pending'], '休止にした団体は、いまは表示中・次の更新で出なくなる', $ca001['forms']);
check(item_of($list, 'CA200')['forms']['now'] === false && item_of($list, 'CA200')['forms']['next'] === true, 'ID7 に追加した団体は、次の更新で表示される');
$ca099 = item_of($list, 'CA099');
check(is_array($ca099) && !$ca099['in_kintone'] && $ca099['forms']['next_reason'] === 'ID7 にない' && $ca099['group']['name'] === '解散した部', 'ID7 から消えた団体も、キャッシュの内容で「ID7 にない」として出す', $ca099);
check($list['counts']['pending'] === 3, '次の更新で変わる団体の件数', $list['counts']);

section('絞り込み');
check(codes_of(roster_group_admin_list(['q' => 'なぞとき'])) === ['CA056'], 'かなで検索できる');
check(codes_of(roster_group_admin_list(['q' => 'ca0'])) === ['CA001', 'CA056', 'CA077', 'CA099'], '識別記号を大文字・小文字を区別せずに検索できる', codes_of(roster_group_admin_list(['q' => 'ca0'])));
check(codes_of(roster_group_admin_list(['rank' => '部', 'status' => '活動中'])) === ['CA077', 'ca 08'], '格と活動状況で絞り込める', codes_of(roster_group_admin_list(['rank' => '部', 'status' => '活動中'])));
check(codes_of(roster_group_admin_list(['forms' => 'pending'])) === ['CA001', 'CA056', 'CA200'], '「次の更新で変わる」で絞り込める', codes_of(roster_group_admin_list(['forms' => 'pending'])));
check(codes_of(roster_group_admin_list(['forms' => 'hidden'])) === ['CA099', 'CA200', 'PR001', 'ca 08'], '「Forms に出ない」で絞り込める', codes_of(roster_group_admin_list(['forms' => 'hidden'])));

section('kintone に接続できないとき');
$fake->inject = static function (string $method, string $path, array $payload): mixed {
    if ($method === 'GET' && (int)($payload['app'] ?? 0) === 7) {
        throw new RosterKintoneError('接続できません（テスト）', 0, 'TEST');
    }
    return null;
};
$down = roster_group_admin_list();
$fake->inject = null;
check($down['source'] === 'cache' && str_contains($down['error'], '接続できません') && codes_of($down) === ['CA001', 'CA056', 'CA077', 'CA099', 'PR001'], 'キャッシュの内容で一覧を出し、理由を返す', [$down['source'], $down['error'], codes_of($down)]);
check(item_of($down, 'CA001')['forms']['pending'] === false && item_of($down, 'CA001')['forms']['now'] === true, 'ID7 を読めないときは「次の更新で変わる」を判定しない');

section('詳細');
roster_directory_refresh($pdo);
$case = roster_case_lock_or_create($pdo, $formId, 2026, 'CA056', '福工大謎解き同好会');
$detail = roster_group_admin_detail('ca056');
check(is_array($detail) && $detail['group']['code'] === 'CA056' && $detail['source'] === 'kintone' && count($detail['cases']) === 1 && $detail['cases'][0]['form_name'] === '2026年度 部員名簿（団体管理テスト）', '小文字の識別記号でも開け、その団体の名簿の提出をフォーム名つきで返す', $detail['cases'] ?? null);
check($detail['history'] === [] && $detail['current_representative'] === null && $detail['officer_target'] === null, '履歴・書込み対象がなければ空');
check(roster_group_admin_detail('ZZ999') === null && roster_group_admin_detail('ca 08') === null && roster_group_admin_detail('') === null, 'ID7 にもキャッシュにもない・識別記号が正しくない団体は null');
check(roster_group_kintone_url(['app_id' => 7, 'base_url' => 'https://example.cybozu.com/'], 12) === 'https://example.cybozu.com/k/7/show#record=12' && roster_group_kintone_url(null, 12) === '' && roster_group_kintone_url(['app_id' => 7, 'base_url' => 'http://x'], 12) === '', 'kintone のレコードの URL（https のときだけ）');

section('代表者の履歴と手動の記録');
roster_officer_history_insert($pdo, [
    'tenant' => roster_guard_tenant_or_default(), 'group_code' => 'CA056', 'event_key' => 'baseline:test:CA056', 'event_type' => 'baseline',
    'previous_student_id' => '', 'previous_name' => '', 'new_student_id' => 'BM23001', 'new_name' => '福岡　太郎',
    'applied_at' => '2026-05-01 10:00:00', 'acceptance_id' => 1, 'job_id' => 1, 'revision_id' => 1, 'ledger_record_id' => 60, 'recorded_by' => '担当 花子',
]);
$detail = roster_group_admin_detail('CA056');
check($detail['current_representative'] === ['student_id' => 'BM23001', 'name' => '福岡　太郎'], '履歴から、いまの代表者（最後の記録の後任）が分かる', $detail['current_representative']);
check(rejects(fn() => roster_officer_history_record_manual('CA056', ['new_student_id' => '', 'new_name' => '工大 次郎'], $staff), '学籍番号と氏名を入力'), '新しい代表者の学籍番号は必須');
check(rejects(fn() => roster_officer_history_record_manual('CA056', ['new_student_id' => 'X1', 'new_name' => '工大 次郎'], $staff), '形式が正しくありません'), '新しい代表者の学籍番号の形式を確認する');
check(rejects(fn() => roster_officer_history_record_manual('CA056', ['previous_student_id' => 'BM24002', 'new_student_id' => 'ｂｍ２４００２', 'new_name' => '工大 次郎'], $staff), '同じ学籍番号'), '前と新しいが同じ学籍番号なら拒否（全角・小文字も正規化して比べる）');
check(rejects(fn() => roster_officer_history_record_manual('CA056', ['previous_name' => '福岡 太郎', 'new_student_id' => 'BM24002', 'new_name' => '工大 次郎'], $staff), '前の代表者の学籍番号も入力'), '前の代表者の氏名だけは拒否');
check(rejects(fn() => roster_officer_history_record_manual('CA056', ['new_student_id' => 'BM24002', 'new_name' => '工大 次郎', 'appointed_on' => roster_now()->modify('+1 day')->format('Y-m-d')], $staff), '未来の日付'), '就任日に未来の日付は記録できない');
check(rejects(fn() => roster_officer_history_record_manual('CA056', ['new_student_id' => 'BM24002', 'new_name' => '工大 次郎', 'appointed_on' => '2026-02-30'], $staff), '日付が正しくありません'), '存在しない日付は拒否');
check(rejects(fn() => roster_officer_history_record_manual('ZZ999', ['new_student_id' => 'BM24002', 'new_name' => '工大 次郎'], $staff), '団体一覧にない団体'), '団体一覧にない団体には記録しない');
$manual = roster_officer_history_record_manual('ca056', ['previous_student_id' => 'bm23001', 'previous_name' => '福岡　太郎', 'new_student_id' => 'ｂｍ２４００２', 'new_name' => ' 工大　次郎 ', 'appointed_on' => '2026-10-01'], $staff);
$detail = roster_group_admin_detail('CA056');
$last = end($detail['history']);
check($manual['group_code'] === 'CA056' && $last['event_type'] === 'manual' && $last['previous_student_id'] === 'BM23001' && $last['new_student_id'] === 'BM24002' && $last['new_name'] === '工大　次郎' && $last['appointed_on'] === '2026-10-01' && $last['applied_at'] === null && $last['recorded_by'] === '担当 花子（staff01）', '学籍番号・氏名を正規化して手動の記録を残す（就任日・記録者つき、反映日時は空）', $last);
check($detail['current_representative'] === ['student_id' => 'BM24002', 'name' => '工大　次郎'], '手動の記録の後任が、いまの代表者になる', $detail['current_representative']);
check(str_starts_with((string)$last['event_key'], 'manual:') && roster_officer_history_type_label('manual') === '交代（手動の記録）', '手動の記録は manual: のキーと種類で区別する');
$baseline = $detail['history'][0];
check(rejects(fn() => roster_officer_history_delete_manual('CA056', (int)$baseline['id']), '取り消せるのは手動の記録だけ'), '名簿の反映で記録した履歴は取り消せない');
check(rejects(fn() => roster_officer_history_delete_manual('CA001', (int)$last['id']), '記録が見つかりません'), '別の団体の画面からは取り消せない');
$deleted = roster_officer_history_delete_manual('ca056', (int)$last['id']);
$detail = roster_group_admin_detail('CA056');
check((int)$deleted['id'] === (int)$last['id'] && count($detail['history']) === 1 && $detail['current_representative']['student_id'] === 'BM23001', '手動の記録を取り消すと、履歴といまの代表者が元に戻る', $detail['history']);

$truncate();
$pdo->prepare('DELETE FROM managed_forms WHERE id = :id')->execute([':id' => $formId]);
echo "\n" . $GLOBALS['passes'] . ' passed, ' . $GLOBALS['failures'] . " failed\n";
exit($GLOBALS['failures'] > 0 ? 1 : 0);
