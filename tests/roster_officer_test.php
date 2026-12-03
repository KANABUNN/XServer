<?php

declare(strict_types=1);

/**
 * 部員名簿 第2段階（役員入力・提出原本の版管理・ID22/ID21 の比較と反映計画）の検証
 *
 * 実レコードは使わず、kintone は FakeKintone で置き換える。fitsc_forms の roster_* テーブルを空にするため、
 * ローカルの使い捨てDB以外では実行しないこと（接続先は tests/roster_workflow_test.php と同じ）。
 *
 *   php -d extension=pdo_mysql -d extension=mbstring tests/roster_officer_test.php
 */

$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/roster_officer_test_' . getmypid();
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
    'kintone' => ['storage_root' => $tmp . '/kintone_storage'],
    'roster' => ['worker' => ['lock_file' => $tmp . '/worker.lock']],
];
file_put_contents($tmp . '/config.php', '<?php return ' . var_export($config, true) . ';');
putenv('FITSC_CONFIG_FILE=' . $tmp . '/config.php');

require_once dirname(__DIR__) . '/apps/roster_core/bootstrap.php';
require_once dirname(__DIR__) . '/apps/kintone_core/kintone_sync_service.php';
require_once __DIR__ . '/support/fake_kintone.php';

$GLOBALS['failures'] = 0;
$GLOBALS['passes'] = 0;
function check(bool $condition, string $label, mixed $detail = null): void
{
    $GLOBALS[$condition ? 'passes' : 'failures']++;
    echo ($condition ? '  ok  - ' : '  NG  - ') . $label . ($condition || $detail === null ? '' : ' :: ' . (is_scalar($detail) ? (string)$detail : json_encode($detail, JSON_UNESCAPED_UNICODE))) . "\n";
}
function section(string $title): void
{
    echo "\n# {$title}\n";
}
function has_message(array $items, string $needle): bool
{
    foreach ($items as $item) {
        if (str_contains(is_array($item) ? (string)$item['message'] : (string)$item, $needle)) {
            return true;
        }
    }
    return false;
}
/** 画面から送られる部員行（姓・名は別欄、役職はチェック。兼務は配列で渡す） */
function member(string $sid, string $name, string|array $role = '-', string $status = '在籍', string $phone = '090-0000-0000'): array
{
    $roles = is_array($role) ? $role : ($role === '-' ? [] : [$role]);
    [$family, $personal] = array_pad(preg_split('/\s+/u', $name, 2) ?: [$name], 2, '');
    return ['key' => 'k' . $sid, 'kintone_row_id' => null, 'membership_status' => $status, 'family_name' => $family, 'personal_name' => $personal, 'student_id' => $sid, 'roles' => $roles, 'phone_number' => $phone, 'uses_group_email' => false, 'is_website_editor' => false];
}
function officers(array $slots, array $people = []): array
{
    return ['slots' => $slots, 'people' => $people];
}
const TEST_NAMES = ['BM24001' => ['代表', '一郎'], 'BM24002' => ['会計', '二郎'], 'BM24003' => ['総務', '三郎'], 'BM24004' => ['副代', '四郎'], 'BM24006' => ['部員', '六郎'], 'BM24005' => ['卒業', '五郎'], 'A1' => ['兼務', '太郎']];
function declared(string $sid, array $over = []): array
{
    [$family, $given] = TEST_NAMES[$sid] ?? ['新規', '太郎'];
    return $over + ['student_id' => $sid, 'family_name' => $family, 'personal_name' => $given, 'mail' => strtolower($sid) . '@bene.fit.ac.jp', 'depend' => '情報工学科', 'type' => '大学 学生', 'org_depend_state' => '無'];
}
function person(int $id, string $sid, string $family, string $given, string $type = '大学 学生'): array
{
    return ['id' => $id, 'revision' => 3, 'student_id' => $sid, 'family_name' => $family, 'personal_name' => $given, 'mail' => roster_student_profile($sid)['mail'] ?? strtolower($sid) . '@bene.fit.ac.jp', 'depend' => '情報工学科', 'type' => $type, 'org_depend_state' => '無'];
}

$fake = new FakeKintone();
roster_kintone_test_transport(fn(string $m, string $p, array $payload, int $t): array => $fake->handle($m, $p, $payload, $t), true);

$pdo = roster_db();
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['roster_apply_attempts', 'roster_apply_jobs', 'roster_acceptances', 'roster_reviews', 'roster_revisions', 'roster_row_links', 'roster_cases', 'roster_group_verifications', 'roster_group_directory', 'roster_worker_heartbeats'] as $table) {
    $pdo->exec('TRUNCATE TABLE ' . $table);
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$pdo->exec("DELETE FROM managed_forms WHERE slug LIKE 'roster-officer-test-%'");
$makeForm = static function (string $suffix, array $settings) use ($pdo): array {
    $pdo->prepare('INSERT INTO managed_forms (slug, name, is_active, settings_json) VALUES (:s, :n, 1, :j)')->execute([
        ':s' => 'roster-officer-test-' . $suffix . '-' . getmypid(),
        ':n' => '役員連携テスト ' . $suffix,
        ':j' => json_encode(['form_type' => 'roster', 'roster_fiscal_year' => 2026] + $settings, JSON_UNESCAPED_UNICODE),
    ]);
    return roster_form_row($pdo, (int)$pdo->lastInsertId());
};
$form = $makeForm('on', ['roster_officer_sync' => true]);
$formOff = $makeForm('off', []);
roster_directory_refresh($pdo);
$staff = ['id' => 9001, 'login_id' => 'staff01', 'display_name' => '担当 花子'];
$submit = static function (array $form, array $rows, string $code = 'CA056') use ($pdo): array {
    $case = roster_case_find($pdo, $form['id'], 2026, $code);
    return roster_group_submit($form, roster_directory_get($code, $pdo), ['verification_id' => 0], $rows, (int)($case['draft_version'] ?? 0), '提出 者', '127.0.0.1');
};
$planFor = static function (array $saved) use ($pdo): ?array {
    return roster_officer_build_plan(roster_case_by_id($pdo, $saved['case_id']), roster_revision_by_id($pdo, $saved['revision_id']));
};

$baseRows = [
    member('BM24001', '代表 一郎', '代表者'),
    member('BM24002', '会計 二郎', '会計長'),
    member('BM24003', '総務 三郎', '総務'),
    member('BM24004', '副代 四郎', '副代表者'),
    member('BM24006', '部員 六郎'),
    member('BM24005', '卒業 五郎', '副代表者', '卒部'),
];
$normalizedRows = roster_normalize_rows($baseRows);
$snapshot = roster_snapshot_rows($normalizedRows);
$good = roster_officers_from_rows($normalizedRows);
$validate = static function (array $rows): array {
    $rows = roster_normalize_rows($rows);
    $officers = roster_officers_from_rows($rows);
    $rowCheck = roster_validate_rows($rows, ['phone_required_scope' => 'officers', 'phone_required_manager' => false]);
    $officerCheck = roster_validate_officers($officers, $rows);
    return ['errors' => array_merge($rowCheck['errors'], $officerCheck['errors']), 'warnings' => $officerCheck['warnings'], 'officers' => $officers];
};
/** 提出済みの版の原本だけを書き換えて計画を作る（提出時の検証を通らない状態の確認用） */
$planWith = static function (array $saved, callable $mutate) use ($pdo): ?array {
    $revision = roster_revision_by_id($pdo, $saved['revision_id']);
    $payload = json_decode((string)$revision['payload_json'], true);
    $revision['payload_json'] = json_encode($mutate($payload), JSON_UNESCAPED_UNICODE);
    return roster_officer_build_plan(roster_case_by_id($pdo, $saved['case_id']), $revision);
};

section('役員枠の定義と正規化');
$defs = array_column(roster_officer_slot_definitions(), null, 'key');
check(count($defs) === 9, '役職枠は9枠');
check($defs['representative']['required'] && $defs['deputy_representative_1']['required'] && $defs['accountant']['required'], '代表者・副代表者1・会計長は必須');
check(!$defs['general_affairs_1']['required'] && !$defs['deputy_representative_2']['required'] && !$defs['deputy_accountant_1']['required'], '総務・副代表者2・副会計長は空席にできる');
check($defs['representative']['student_field'] === 'representative_stundet_id' && $defs['general_affairs_1']['student_field'] === 'general_affairs_1_stundet_id', 'ID21 のフィールドコードは stundet の綴りのまま');
check(!in_array('マネージャー', array_column($defs, 'role'), true), 'マネージャーに ID21 の枠はない');
check(roster_officer_role_limits() === ['代表者' => 1, '副代表者' => 2, '会計長' => 1, '副会計長' => 2, '総務' => 3], '役職の上限は枠の数（長は1人、副長は2人、総務は3人）', roster_officer_role_limits());
check(roster_officer_required_roles() === ['代表者', '副代表者', '会計長'], '必須の役職は代表者・副代表者・会計長', roster_officer_required_roles());
$norm = roster_normalize_officers(['slots' => ['representative' => 'ｂｍ２４００１', 'hacked' => 'X'], 'people' => [declared('BM24001'), declared('BM24001', ['family_name' => '二重']), declared('BM24999')]]);
check($norm['slots']['representative'] === 'BM24001' && !isset($norm['slots']['hacked']), '学籍番号を既存の規則で正規化し、未定義の枠は捨てる', $norm['slots']);
check(count($norm['people']) === 1 && $norm['people'][0]['family_name'] === '代表', '人物の情報は枠に割り当てられた人の分を1人1件だけ残す', $norm['people']);

section('学籍番号から登録者の所属・区分・メールを決める');
$profile = static fn(string $sid): ?array => roster_student_profile($sid);
check(($profile('26A1001') ?? []) === ['category' => 'undergraduate', 'depend' => '情報工学科', 'type' => '大学 学生', 'mail' => 's26a1001@bene.fit.ac.jp'], '学部生は3文字目で学科、メールは s＋学籍番号（小文字）', $profile('26A1001'));
$departments = ['26F1001' => '電子情報工学科', '26G1001' => '生命環境化学科', '26E1001' => '知能機械工学科', '2651001' => '電気工学科', '26B1001' => '情報通信工学科', '26C1001' => '情報システム工学科', '26M1001' => 'システムマネジメント学科', '26H1001' => '情報マネジメント学科', '26K1001' => '社会環境学科', '26X1001' => 'その他', '26Y1001' => 'その他'];
$wrong = array_filter($departments, static fn(string $d, string $sid): bool => ($profile($sid)['depend'] ?? null) !== $d, ARRAY_FILTER_USE_BOTH);
check($wrong === [], '学科の対応（数字5は電気工学科、X科目等履修生・Y留学生別科は「その他」）', $wrong);
check(($profile('2681999') ?? []) === ['category' => 'junior_college', 'depend' => '短期大学部', 'type' => '短期大学部 学生', 'mail' => 's2681999@bene.fit.ac.jp'], '短大生は3・4文字目が「81」', $profile('2681999'));
check(($profile('AM25100') ?? []) === ['category' => 'graduate', 'depend' => '大学院', 'type' => '大学院 学生', 'mail' => 'mam25100@bene.fit.ac.jp'], '大学院生（修士）は所属「大学院」、メールは m＋学籍番号（小文字）', $profile('AM25100'));
check(($profile('bd24201')['depend'] ?? null) === '大学院', '博士後期課程（2文字目 D）も大学院。小文字の入力も正規化して判定');
check($profile('99Q8888') === null && $profile('26A') === null && $profile('ABC') === null && $profile('') === null, '規則に当てはまらない学籍番号は判定しない');

section('氏名の姓・名と役職のチェック');
$r = roster_normalize_rows([['key' => 'a', 'membership_status' => '在籍', 'family_name' => ' 山田 ', 'personal_name' => '健一', 'student_id' => '26a1001', 'roles' => ['会計長', '副代表者', '会計長', '班長']]])[0];
check($r['name'] === '山田　健一' && $r['family_name'] === '山田', '部員名簿の氏名は「姓＋全角空白＋名」', $r);
check($r['roles'] === ['会計長', '副代表者'] && $r['role'] === '会計長', '役職のチェックは選択肢の順に整え、名簿の役職は最も上のもの', $r);
$old = roster_normalize_rows([['key' => 'b', 'membership_status' => '在籍', 'name' => '福岡 太郎', 'student_id' => '26A1002', 'role' => '部長']])[0];
check($old['family_name'] === '福岡' && $old['personal_name'] === '太郎' && $old['roles'] === ['代表者'] && $old['role'] === '代表者', '姓・名とチェックのない旧形式の行は、氏名を空白で分け、単一の役職からチェックを作る', $old);
$joined = roster_normalize_rows([['key' => 'c', 'membership_status' => '在籍', 'name' => 'ダミー太郎', 'student_id' => '26A1003']])[0];
check($joined['family_name'] === 'ダミー太郎' && $joined['personal_name'] === '', '空白のない氏名は推測で分けず、全体を姓に入れる', $joined);
$v = roster_validate_rows([$joined], ['phone_required_scope' => 'none']);
check(has_message($v['errors'], '名を入力してください'), '名が空ならエラー（団体に分けてもらう）', $v['errors']);
$kept = roster_normalize_rows([['key' => 'd', 'kintone_row_id' => '10', 'membership_status' => '在籍', 'family_name' => '福岡', 'personal_name' => '太郎', 'student_id' => '26A1004', 'roles' => []]], ['10'], ['10' => '福岡 太郎'])[0];
check($kept['name'] === '福岡 太郎', '既存の名簿から読み込んだ行は、区切りだけの違いなら元の表記（半角空白）のまま', $kept);
$renamed = roster_normalize_rows([['key' => 'd', 'kintone_row_id' => '10', 'membership_status' => '在籍', 'family_name' => '福岡', 'personal_name' => '次郎', 'student_id' => '26A1004', 'roles' => []]], ['10'], ['10' => '福岡 太郎'])[0];
check($renamed['name'] === '福岡　次郎', '氏名を直した行は新しい表記で保存', $renamed);
$v = roster_validate_rows(roster_normalize_rows([member('26A1005', '兼務 不可', ['代表者', '副代表者']), member('26A1006', '会計 兼務', ['会計長', '副会計長'])]), ['phone_required_scope' => 'none']);
check(has_message($v['errors'], '部長・主将と副部長・副主将は兼務できません') && has_message($v['errors'], '会計長と副会計長は兼務できません'), '長と副長の兼務はエラー', $v['errors']);
$v = roster_validate_rows(roster_normalize_rows([member('26A2001', '代表 甲', '代表者'), member('26A2002', '代表 乙', '代表者'), member('26A2003', '代表 丙', '代表者', '卒部')]), ['phone_required_scope' => 'none']);
check(has_message($v['errors'], '部長・主将は1人までです（在籍・入部の2人にチェック') && count(array_filter($v['errors'], static fn(array $e): bool => $e['field'] === 'roles')) === 2, '上限を超えたら該当の行にエラー（卒部・退部は数えない）', $v['errors']);
$four = array_map(static fn(int $i): array => member('26A300' . $i, '総務 ' . $i, '総務'), [1, 2, 3, 4]);
$v = roster_validate_rows(roster_normalize_rows($four), ['phone_required_scope' => 'none']);
check(has_message($v['errors'], '総務は3人までです'), '総務は3人まで', $v['errors']);
$managers = array_map(static fn(int $i): array => member('26A400' . $i, 'マネ ' . $i, 'マネージャー'), [1, 2, 3, 4, 5]);
$v = roster_validate_rows(roster_normalize_rows($managers), ['phone_required_scope' => 'none']);
check(!has_message($v['errors'], 'までです'), 'マネージャーは上限なし', $v['errors']);

section('提出時の検証：人数と必須の役職');
$v = $validate($baseRows);
check($v['errors'] === [], '必須3役職がそろい入部・在籍が5人なら通る', $v['errors']);
$four = $baseRows;
$four[4] = member('BM24006', '部員 六郎', '-', '退部');
$v = $validate($four);
check(has_message($v['errors'], '5人以上必要') && has_message($v['errors'], '現在4人'), '入部・在籍が4人で卒部・退部が1人なら人数不足を表示', $v['errors']);
foreach ([0 => '部長・主将', 3 => '副部長・副主将', 1 => '会計長'] as $index => $label) {
    $rows = $baseRows;
    $rows[$index]['roles'] = [];
    $v = $validate($rows);
    check(has_message($v['errors'], '役職「' . $label . '」のチェックを入れてください'), $label . 'がいなければ提出時にエラー', $v['errors']);
}
$rows = $baseRows;
$rows[2]['roles'] = [];
check($validate($rows)['errors'] === [], '総務がいなくても受け付ける');
$rows = $baseRows;
$rows[2]['student_id'] = '99Q8888';
$rows[4]['student_id'] = 'NOPE1';
$v = $validate($rows);
check(has_message($v['errors'], '3行目：役員の学籍番号の形式を確認') && count($v['errors']) === 1 && $v['errors'][0]['key'] === 'kBM24003', '役員の学籍番号が規則に当てはまらなければその行にエラー（役員以外の部員は対象外）', $v['errors']);

section('役職のチェックから役員台帳の枠を決める');
check($good['slots']['representative'] === 'BM24001' && $good['slots']['deputy_representative_1'] === 'BM24004' && $good['slots']['accountant'] === 'BM24002' && $good['slots']['general_affairs_1'] === 'BM24003' && $good['slots']['deputy_representative_2'] === '', '在籍・入部の部員のチェックから枠を決める（卒部の副代表者は入れない）', $good['slots']);
$person = array_column($good['people'], null, 'student_id')['BM24001'];
check($person === ['student_id' => 'BM24001', 'family_name' => '代表', 'personal_name' => '一郎', 'mail' => 'mbm24001@bene.fit.ac.jp', 'depend' => '大学院', 'type' => '大学院 学生', 'org_depend_state' => ''], '登録者の情報は姓・名と学籍番号から作る（執行・議会組織への所属は計画で判定）', $person);
$concurrent = roster_officers_from_rows(roster_normalize_rows([member('BM24001', '代表 一郎', ['代表者', '会計長']), member('BM24004', '副代 四郎', '副代表者'), member('BM24007', '副代 七郎', '副代表者'), member('BM24006', '部員 六郎', 'マネージャー')]));
check($concurrent['slots']['representative'] === 'BM24001' && $concurrent['slots']['accountant'] === 'BM24001' && count($concurrent['people']) === 3, '兼務する人は両方の枠に入り、登録者の情報は1人分（マネージャーは枠に入らない）', $concurrent);
check($concurrent['slots']['deputy_representative_1'] === 'BM24004' && $concurrent['slots']['deputy_representative_2'] === 'BM24007', '同じ役職が複数なら名簿の上から順に1・2', $concurrent['slots']);
$reversed = roster_officers_from_rows(roster_normalize_rows([member('BM24007', '副代 七郎', '副代表者'), member('BM24004', '副代 四郎', '副代表者')]));
check($reversed['slots']['deputy_representative_1'] === 'BM24007', '並べ替えると番号も入れ替わる', $reversed['slots']);
check(roster_primary_role(['会計長', '代表者']) === '代表者' && roster_primary_role([]) === '-', '名簿の役職は選択肢の順で最も上（なければ役職なし）');

section('提出原本の版管理');
$h1 = roster_payload_hash_v2($snapshot, $good);
$reordered = $good;
$reordered['slots'] = array_reverse($reordered['slots'], true);
check($h1 === roster_payload_hash_v2($snapshot, $reordered), 'キーの順序が違っても同じ内容なら同じハッシュ');
$changed = $good;
$changed['slots']['representative'] = 'BM24002';
check($h1 !== roster_payload_hash_v2($snapshot, $changed), '役員情報が変わるとハッシュも変わる');

$fake->appCalls = [];
$fake->writes = 0;
$draft = roster_group_save_draft($form, 'CA056', '謎解き', $baseRows, 0);
$state = roster_group_state($form, 'CA056');
$draftRow = $state['draft']['rows'][0] ?? [];
check($state['settings']['officer_sync'] === true && $draftRow['family_name'] === '代表' && $draftRow['roles'] === ['代表者'] && !isset($state['draft']['officers']), '下書きには姓・名と役職のチェックを保存して再開できる', $draftRow);
$preview = roster_group_preview($form, 'CA056', $baseRows);
check($preview['validation']['errors'] === [] && $preview['officers'][0]['name'] === '代表　一郎', '提出前の確認に、チェックから決まった役員を表示', $preview['officers'][0]);
$s1 = $submit($form, $baseRows);
$rev1 = roster_revision_by_id($pdo, $s1['revision_id']);
$payload1 = json_decode((string)$rev1['payload_json'], true);
check(($payload1['payload_version'] ?? null) === 2 && ($payload1['officers']['slots']['representative'] ?? '') === 'BM24001' && count($payload1['rows']) === 6 && !isset($payload1['rows'][0]['officers']), '対象フォームの提出は版2。役員情報はチェックから作って別キーに保存', array_keys($payload1));
check(($payload1['rows'][0]['roles'] ?? null) === ['代表者'] && ($payload1['rows'][0]['family_name'] ?? '') === '代表', '提出原本の部員行に姓・名とチェックを残す', $payload1['rows'][0]);
check($rev1['payload_hash'] === roster_payload_hash_v2($payload1['rows'], $payload1['officers']), '提出原本のハッシュに役員情報を含める');
$latest = roster_group_state($form, 'CA056');
check(($latest['latest']['officers'][0]['student_id'] ?? '') === 'BM24001' && $latest['draft']['exists'] === false, '団体の画面に提出済みの役員を表示できる');
roster_group_edit_from_latest($form, 'CA056', (int)roster_case_find($pdo, $form['id'], 2026, 'CA056')['draft_version']);
$again = roster_group_state($form, 'CA056');
check(($again['draft']['rows'][2]['roles'] ?? null) === ['総務'] && ($again['draft']['rows'][2]['personal_name'] ?? '') === '三郎', '修正して再提出するときに姓・名と役職を引き継ぐ', $again['draft']['rows'][2] ?? null);
$caseVersion = (int)roster_case_find($pdo, $form['id'], 2026, 'CA056')['draft_version'];
$bad = $baseRows;
$bad[1]['roles'] = [];
try {
    roster_group_submit($form, roster_directory_get('CA056', $pdo), ['verification_id' => 0], $bad, $caseVersion, '提出 者', '');
    check(false, '必須の役職がいない提出は拒否');
} catch (RosterException $e) {
    check($e->reason === 'validation' && has_message($e->detail['validation']['errors'], '役職「会計長」のチェック'), '必須の役職がいない提出は拒否', $e->getMessage());
}
$concurrentRows = $baseRows;
$concurrentRows[0] = member('BM24001', '代表 一郎', ['代表者', '会計長']);
$concurrentRows[1] = member('BM24002', '会計 二郎', '副会計長');
$check = roster_validate_submission(roster_normalize_rows($concurrentRows), roster_officers_from_rows(roster_normalize_rows($concurrentRows)), ['phone_required_scope' => 'officers']);
check($check['errors'] === [] && !has_message($check['warnings'], '部長・主将」がいません'), '代表者が会計長を兼務しても通り、「部長・主将がいない」とも警告しない', $check);

section('旧形式の下書き（役員の割り当てメニューがあった頃）');
$oldDraft = ['rows' => [
    ['key' => 'o1', 'kintone_row_id' => null, 'membership_status' => '在籍', 'name' => '代表一郎', 'student_id' => 'BM24001', 'role' => '代表者', 'phone_number' => '', 'uses_group_email' => false, 'is_website_editor' => false],
    ['key' => 'o2', 'kintone_row_id' => null, 'membership_status' => '在籍', 'name' => '会計 二郎', 'student_id' => 'BM24002', 'role' => '副代表者', 'phone_number' => '', 'uses_group_email' => false, 'is_website_editor' => false],
], 'officers' => ['slots' => ['representative' => 'BM24001', 'deputy_representative_2' => 'BM24002', 'accountant' => 'BM24002'], 'people' => [declared('BM24001')]]];
$pdo->prepare('UPDATE roster_cases SET draft_json = :d WHERE form_id = :f AND group_code = :c')->execute([':d' => json_encode($oldDraft, JSON_UNESCAPED_UNICODE), ':f' => $form['id'], ':c' => 'CA056']);
$upgraded = roster_group_state($form, 'CA056')['draft']['rows'];
check($upgraded[0]['family_name'] === '代表' && $upgraded[0]['personal_name'] === '一郎', '空白のない氏名でも、役員の申告があれば姓・名を引き継ぐ', $upgraded[0]);
check($upgraded[1]['roles'] === ['会計長', '副代表者'] && $upgraded[1]['family_name'] === '会計', '割り当てられていた役員枠（兼務）を役職のチェックに加える', $upgraded[1]);

section('第1段階との互換性');
$sOff = $submit($formOff, $baseRows, 'CA001');
$revOff = roster_revision_by_id($pdo, $sOff['revision_id']);
$payloadOff = json_decode((string)$revOff['payload_json'], true);
check(!isset($payloadOff['payload_version']) && !isset($payloadOff['officers']), '対象外フォームは第1段階と同じ形（役員情報は保存しない）', array_keys($payloadOff));
check($revOff['payload_hash'] === roster_payload_hash($payloadOff['rows']), '対象外フォームのハッシュは従来の部員行のみ');
check($planFor($sOff) === null, '版1の提出には反映計画を作らない（全枠空席に変換しない）');
$stateOff = roster_group_state($formOff, 'CA001');
check($stateOff['settings']['officer_sync'] === false && ($stateOff['latest']['officers'] ?? null) === null, '対象外フォームの画面には役員欄を出さない');
check($fake->officerWrites() === 0 && $fake->writes === 0, '下書き・提出・再開で3アプリへの書込みは0回', $fake->appCalls);

section('反映計画：ID22 の照合');
$fake->people = [person(1, 'BM24001', '代表', '一郎'), person(2, 'BM24002', '会計', '二郎')];
$plan = $planFor($s1);
$byStep = array_column($plan['people'], null, 'student_id');
check($plan['ok'] === true && $byStep['BM24001']['operation'] === 'reference' && $byStep['BM24001']['differences'] === [], '学籍番号が1件一致し矛盾がなければ既存の登録者を参照（空白の違いは氏名の差にしない）', $byStep['BM24001']);
check($byStep['BM24003']['operation'] === 'create' && $byStep['BM24003']['kintone'] === null, '未登録で学籍番号から登録内容を決められれば新規登録の候補', $byStep['BM24003']);
check(str_starts_with($byStep['BM24001']['step_key'], 'person_'), 'ステップは学籍番号ではなく person_N で識別', $byStep['BM24001']['step_key']);
check(($byStep['BM24003']['declared']['org_depend_state'] ?? '') === '無' && ($byStep['BM24003']['declared']['mail'] ?? '') === 'mbm24003@bene.fit.ac.jp', '新規登録の内容は学籍番号から求め、執行・議会組織（EA で始まる団体）の名簿にいなければ所属「無」', $byStep['BM24003']['declared'] ?? null);
$eaRow = static fn(string $id, string $sid, string $status): array => ['id' => $id, 'values' => ['name' => '総務　三郎', 'student_id' => $sid, 'phone_number' => '', 'role' => '-', 'role_name' => '', 'membership_status' => $status, 'uses_group_email' => [], 'is_website_editor' => []]];
$fake->records[90] = ['id' => 90, 'revision' => 1, 'group_id' => 'EA001', 'group_name' => '学生自治会', 'list' => [$eaRow('900', 'BM24003', '卒部')]];
$eaPlan = $planFor($s1);
check((array_column($eaPlan['people'], null, 'student_id')['BM24003']['declared']['org_depend_state'] ?? '') === '無', 'EA の名簿でも卒部・退部なら「無」');
$fake->records[90]['list'] = [$eaRow('900', 'bm24003', '在籍')];
$eaPlan = $planFor($s1);
check((array_column($eaPlan['people'], null, 'student_id')['BM24003']['declared']['org_depend_state'] ?? '') === '有' && $eaPlan['fingerprint'] !== $plan['fingerprint'], 'EA の名簿に在籍していれば「有」（小文字の学籍番号も同じ人）。判定が変われば計画の指紋も変わる', $eaPlan['people']);
unset($fake->records[90]);
$fake->appCalls = [];
$eaOfficers = roster_officer_fill_org_depend(roster_officers_from_rows($normalizedRows), 'EA002');
check(array_unique(array_column($eaOfficers['people'], 'org_depend_state')) === ['有'] && $fake->appCalls === [], 'EA で始まる団体の役員は全員「有」（部員名簿は検索しない）', $eaOfficers['people']);
$fake->people[] = ['id' => 3, 'revision' => 1, 'student_id' => 'ZZ999', 'family_name' => '別', 'personal_name' => '人', 'mail' => 'mbm24003@bene.fit.ac.jp', 'depend' => '情報工学科', 'type' => '大学 学生', 'org_depend_state' => '無'];
$plan = $planFor($s1);
$byStep = array_column($plan['people'], null, 'student_id');
check($byStep['BM24003']['operation'] === 'review' && has_message($plan['blockers'], 'メールアドレスが別の学籍番号'), '未登録者のメールが別の学籍番号と重複すれば競合で保留', $byStep['BM24003']);
$fake->people[2]['mail'] = 'mbm24001@bene.fit.ac.jp';
$plan = $planFor($s1);
$byStep = array_column($plan['people'], null, 'student_id');
check($byStep['BM24001']['operation'] === 'review' && has_message($plan['blockers'], 'メールアドレスが別の学籍番号'), '既存の人でも学籍番号から決めたメールが別人と重複すれば競合で保留', $byStep['BM24001']['notes']);
array_pop($fake->people);
$fake->people[0]['type'] = '教職員';
$plan = $planFor($s1);
check(array_column($plan['people'], null, 'student_id')['BM24001']['operation'] === 'review' && has_message($plan['blockers'], '区分が対象外'), '既存の区分が対象外なら競合で保留');
$fake->people[0]['type'] = '大学 学生';
$fake->people[0]['family_name'] = '別姓';
$plan = $planFor($s1);
$first = array_column($plan['people'], null, 'student_id')['BM24001'];
check($first['operation'] === 'review' && $first['differences'][0]['label'] === '氏名' && has_message($plan['blockers'], '氏名が登録者と一致しない'), '氏名が実質的に不一致なら競合で保留（推測で紐付けない）', $first);
$fake->people[0]['family_name'] = '代表';
$fake->people[] = person(4, 'BM24001', '代表', '一郎');
$plan = $planFor($s1);
check(array_column($plan['people'], null, 'student_id')['BM24001']['operation'] === 'review' && has_message($plan['blockers'], '複数ある'), '同じ学籍番号が複数件なら競合で保留');
array_pop($fake->people);
// 実機の kintone は検索・一意制約・ルックアップで大文字と小文字を区別する（2026-12 試作アプリで確認）
$fake->people[0]['student_id'] = 'bm24001';
$plan = $planFor($s1);
check(array_column($plan['people'], null, 'student_id')['BM24001']['operation'] === 'review' && has_message($plan['blockers'], '表記が提出と異なる'), '小文字で登録された登録者は表記の違いとして保留（ルックアップできず、新規登録すると2件になる）', $plan['blockers']);
$fake->people[0]['student_id'] = 'BM 24001';
$plan = $planFor($s1);
check(array_column($plan['people'], null, 'student_id')['BM24001']['operation'] === 'review' && has_message($plan['blockers'], '表記が提出と異なる'), '空白入りの学籍番号もメールの一致から見つけて保留', $plan['blockers']);
// 末尾の半角空白は kintone 自身が検索・重複禁止・ルックアップで無視する（先頭の空白は無視しない）
$fake->people[0]['student_id'] = 'BM24001 ';
$plan = $planFor($s1);
check(array_column($plan['people'], null, 'student_id')['BM24001']['operation'] === 'reference' && !has_message($plan['blockers'], '表記が提出と異なる'), '末尾の空白だけの違いは kintone と同じく同じ学籍番号として参照する', $plan['blockers']);
$fake->people[0]['student_id'] = ' BM24001';
$plan = $planFor($s1);
check(array_column($plan['people'], null, 'student_id')['BM24001']['operation'] === 'review' && has_message($plan['blockers'], '表記が提出と異なる'), '先頭の空白は kintone でも別の値なので保留', $plan['blockers']);
$fake->people[0]['student_id'] = 'BM24001';
$fake->people[0]['depend'] = '電気工学科';
$fake->people[0]['org_depend_state'] = '有';
$plan = $planFor($s1);
$first = array_column($plan['people'], null, 'student_id')['BM24001'];
check($first['operation'] === 'reference' && $first['differences'] === [], '既存の登録者は所属などを比べず参照する（学籍番号から求めた値で上書きしない）', $first);
check($plan['ready'] === true, '差分だけなら役員反映を止めない', $plan['blockers']);
$fake->people[0]['depend'] = '情報工学科';
$fake->people[0]['org_depend_state'] = '無';
$plan = $planWith($s1, static function (array $payload): array {
    $payload['officers']['people'] = array_values(array_filter($payload['officers']['people'], static fn(array $p): bool => $p['student_id'] !== 'BM24003'));
    return $payload;
});
$third = array_column($plan['people'], null, 'student_id')['BM24003'];
check($third['operation'] === 'needs_info' && count($third['missing']) === 6, '未登録で登録内容がなければ情報不足（作成しない）', $third);
$suggestion = roster_officer_return_suggestion($plan);
check(str_contains($suggestion, '総務　三郎') && str_contains($suggestion, '大学メールアドレス') && str_contains($suggestion, '学籍番号') && !str_contains($suggestion, '代表　一郎'), '差し戻し理由の下書きは判定できなかった人と項目だけを示す', $suggestion);
$plan = $planWith($s1, static function (array $payload): array {
    $payload['officers']['slots']['accountant'] = 'BM24001';
    return $payload;
});
$holder = array_column($plan['people'], null, 'student_id')['BM24001'];
check(count($plan['people']) === 3 && $holder['holds'] === ['代表者', '会計長'], '兼務する人の ID22 の照合は1人分で、担当の枠をすべて示す', $holder['holds']);
check(in_array('兼務', array_column($plan['slots'], null, 'key')['accountant']['flags'], true), '枠の比較に兼務を表示', array_column($plan['slots'], null, 'key')['accountant']);

section('反映計画：ID21 の現行1件と登録日');
$plan = $planFor($s1);
check($plan['ledger']['operation'] === 'create' && $plan['ledger']['record_count'] === 0 && $plan['ledger']['register_date_mode'] === 'accept_date', '現行レコードがなければ新規作成で、登録日は accept 日', $plan['ledger']);
$ledgerSlots = ['representative_stundet_id' => 'BM24001', 'representative_name' => '代表一郎', 'deputy_representative_1_stundet_id' => 'BM24004', 'accountant_stundet_id' => 'BM24002', 'general_affairs_1_stundet_id' => 'BM24003'];
$fake->officerRecords = [['id' => 500, 'revision' => 7, 'group_id' => 'CA056', 'group_name' => '福工大謎解きサークル', 'group_org' => ['CA056'], 'register_date' => '2025-04-01', 'group_key' => 'CA056', 'slots' => $ledgerSlots]];
$plan = $planFor($s1);
check($plan['ledger']['operation'] === 'update' && $plan['ledger']['record_id'] === 500 && $plan['ledger']['revision'] === 7, '1件なら更新対象としてレコードIDとリビジョンを比較元にする', $plan['ledger']);
check($plan['ledger']['register_date_mode'] === 'keep' && $plan['ledger']['composition_changed'] === false, '幹部構成が同じなら登録日を維持', $plan['ledger']);
$fake->officerRecords[0]['slots']['representative_name'] = '表記訂正';
check($planFor($s1)['ledger']['register_date_mode'] === 'keep', '同じ幹部の氏名の訂正だけなら登録日を維持');
$fake->officerRecords[0]['slots'] = ['representative_stundet_id' => 'BM24001', 'deputy_representative_1_stundet_id' => 'BM24004', 'deputy_representative_2_stundet_id' => '', 'accountant_stundet_id' => 'OLD01', 'accountant_name' => '旧会計', 'general_affairs_1_stundet_id' => 'BM24003', 'general_affairs_2_stundet_id' => 'BM24006', 'general_affairs_2_name' => '部員六郎', 'deputy_accountant_1_stundet_id' => 'BM24005', 'deputy_accountant_2_stundet_id' => 'GONE1'];
$plan = $planFor($s1);
$slots = array_column($plan['slots'], null, 'key');
check($slots['representative']['operation'] === 'keep', '同じ人物は維持');
check($slots['accountant']['operation'] === 'replace' && $slots['accountant']['current_student_id'] === 'OLD01' && in_array('現在の役員は今回の名簿に見当たりません', $slots['accountant']['flags'], true), '別の人物なら交代（前任が名簿にいないことも示す）', $slots['accountant']);
check($slots['deputy_representative_2']['operation'] === 'none', '双方空席は変更なし');
check($slots['general_affairs_2']['operation'] === 'clear' && $slots['general_affairs_2']['planned_student_id'] === '', '空席で提出された枠は既存の担当者を解除', $slots['general_affairs_2']);
check($slots['deputy_accountant_1']['operation'] === 'clear' && in_array('現在の役員は卒部・退部です', $slots['deputy_accountant_1']['flags'], true), '卒部・退部した現任をそのまま維持せず解除として示す', $slots['deputy_accountant_1']);
check($plan['ledger']['register_date_mode'] === 'accept_date' && $plan['ledger']['composition_changed'] === true, '就任・交代・解除があれば登録日は accept 日', $plan['ledger']);
check($plan['ready'] === true && $plan['write_enabled'] === false, '解除や交代があっても準備は完了にできる（書込みは既定で無効）', $plan['blockers']);
check(has_message($plan['write_blockers'], '自動解除が無効です（サーバー設定 clear_enabled）'), '空席の自動解除が無効なら、解除を含む計画は書き込む前に手動解除が必要と示す', $plan['write_blockers']);
check($plan['gate']['enabled'] === false && $plan['writable'] === false && str_contains($plan['gate']['reason'], 'write_enabled'), 'サーバー設定が無効なら書込み対象にならない', $plan['gate']);
$fake->officerRecords[0]['slots'] = $ledgerSlots;
// 総務の2人を名簿の上で入れ替えて提出する（総務1 = BM24007、総務2 = BM24003）
$swapRows = [$baseRows[0], $baseRows[1], member('BM24007', '総務 七郎', '総務'), $baseRows[2], $baseRows[3], $baseRows[4], $baseRows[5]];
$s4 = $submit($form, $swapRows, 'CA001');
$fake->officerRecords[] = ['id' => 600, 'revision' => 2, 'group_id' => 'CA001', 'group_name' => 'x', 'register_date' => '2024-04-01', 'group_key' => 'CA001', 'slots' => ['representative_stundet_id' => 'BM24001', 'deputy_representative_1_stundet_id' => 'BM24004', 'accountant_stundet_id' => 'BM24002', 'general_affairs_1_stundet_id' => 'BM24003', 'general_affairs_2_stundet_id' => 'BM24007']];
$plan = $planFor($s4);
$slots = array_column($plan['slots'], null, 'key');
check($plan['ledger']['register_date_mode'] === 'keep' && $slots['general_affairs_1']['operation'] === 'keep' && $slots['general_affairs_1']['planned_student_id'] === 'BM24003' && $slots['general_affairs_2']['planned_student_id'] === 'BM24007', '同じ役職内の番号の入替えは変更にせず、既存の枠位置を再利用', $slots['general_affairs_1']);
check(in_array('既存の枠位置に合わせました', $slots['general_affairs_1']['flags'], true), '提出と別の番号に合わせたことを表示', $slots['general_affairs_1']);
array_pop($fake->officerRecords);
$current = ['deputy_representative_1' => 'A', 'deputy_representative_2' => 'B'];
$target = roster_officer_target_slots(['slots' => ['deputy_representative_1' => 'B', 'deputy_representative_2' => '']], $current);
check($target['deputy_representative_1'] === 'B' && $target['deputy_representative_2'] === '', '既存の枠を再利用しても必須の枠は空けない', $target);
$target = roster_officer_target_slots(['slots' => ['general_affairs_2' => 'X']], []);
check($target['general_affairs_2'] === 'X' && $target['general_affairs_1'] === '', '総務1を空席にした提出はその枠位置のまま', $target);
$fp1 = $planFor($s1)['fingerprint'];
check($planFor($s1)['fingerprint'] === $fp1, '同じ比較元なら計画の指紋は同じ');
$fake->officerRecords[0]['revision'] = 8;
check($planFor($s1)['fingerprint'] !== $fp1, '比較後に役員台帳が更新されると計画の指紋が変わる');
$fake->people[1]['revision'] = 9;
$fp2 = $planFor($s1)['fingerprint'];
$fake->people[1]['revision'] = 3;
check($planFor($s1)['fingerprint'] !== $fp2, '比較後に登録者が更新されても計画の指紋が変わる');
$fake->officerRecords[0]['group_key'] = '';
check(has_message($planFor($s1)['write_blockers'], 'forms_current_group_key') && $planFor($s1)['ready'] === true, '現行レコードに団体キーがなければ、書き込む前に移行が必要と示す（比較は続ける）');
$fake->officerRecords[0]['group_key'] = 'CA999';
check(has_message($planFor($s1)['blockers'], '団体キーが団体識別記号と一致しません'), '団体キーの不一致は止める');
$fake->officerRecords[0]['group_key'] = 'CA056';
$fake->officerRecords[] = ['id' => 501, 'revision' => 1, 'group_id' => 'CA056', 'group_name' => 'x', 'register_date' => '2024-04-01', 'slots' => []];
$plan = $planFor($s1);
check($plan['ledger']['operation'] === 'review' && $plan['ledger']['record_count'] === 2 && $plan['ledger']['register_date_mode'] === 'undetermined' && has_message($plan['blockers'], '2件あります'), '複数件なら最初の1件を選ばず止める', $plan['ledger']);
array_pop($fake->officerRecords);
$fake->officerRecords[0]['group_name'] = '旧団体名';
check(has_message($planFor($s1)['warnings'], '団体名が'), '役員台帳の団体名が ID7 と違えば差分として示す');
$fake->officerRecords[0]['group_name'] = '福工大謎解きサークル';
$plan = $planWith($s1, static function (array $payload): array {
    $payload['officers']['slots']['accountant'] = '';
    $payload['officers']['slots']['general_affairs_1'] = 'BM24005';
    return $payload;
});
check(has_message($plan['blockers'], '会計長が空席') && has_message($plan['blockers'], '総務1：入部・在籍'), '必須の役職と候補の在籍状態は計画の作成時にも検証', $plan['blockers']);
check(!has_message($plan['blockers'], '卒業'), '担当者画面の解消項目に氏名を出さない', $plan['blockers']);
$capacityPlan = $planWith($s1, static function (array $payload): array {
    foreach (['X1', 'X2', 'X3'] as $sid) {
        $payload['rows'][] = roster_snapshot_rows(roster_normalize_rows([member($sid, $sid, '総務')]))[0];
    }
    return $payload;
});
check(has_message($capacityPlan['warnings'], '「総務」の部員が4人'), '定員超過は担当者の画面にも表示', $capacityPlan['warnings']);
check(is_array($plan['group']) && $plan['group']['record_id'] > 0, 'ID7 の現在値（レコードID・リビジョン）を比較元にする', $plan['group']);
$saved = $fake->inject;
$fake->inject = static fn($m, $p, $payload) => (int)($payload['app'] ?? 0) === 21 ? 'connect_fail' : null;
$planDown = $planFor($s1);
$fake->inject = $saved;
check($planDown['ok'] === false && str_contains($planDown['error'], '比較できません'), 'kintone に接続できなければ確認済みとして扱わない', $planDown);

section('接続の確認（ID22 / ID21）');
$pre = roster_kintone_officer_preflight();
check($pre['ok'] === true && has_message($pre['write_blockers'], 'forms_current_group_key'), '調査時の設定でも比較はできるが、一意キーがなければ書込みの前提を満たさない', $pre);
check(has_message($pre['write_blockers'], '「general_affairs_1_stundet_id」の必須指定を解除') && has_message($pre['write_blockers'], '「general_affairs_1_mail」の必須指定を解除'), '総務1が必須の旧設定を書込みの前提未達として検出', $pre['write_blockers']);
check(has_message($pre['write_blockers'], '「deputy_representative_1_stundet_id」を必須に'), '副代表者1が任意の旧設定を検出', $pre['write_blockers']);
$fake->officerFieldsMigrated = true;
$pre = roster_kintone_officer_preflight();
$fake->officerFieldsMigrated = false;
check($pre['ok'] === true && $pre['write_blockers'] === [], '業務ルールへ移行後は書込みの前提を満たす', $pre['write_blockers']);
$fake->officerFieldsMigrated = true;
$fake->lookupSourcesReadable = false;
$pre = roster_kintone_officer_preflight();
$fake->lookupSourcesReadable = true;
$fake->officerFieldsMigrated = false;
check($pre['ok'] === true && has_message($pre['write_blockers'], 'ルックアップの参照先（ID7（公認団体）・ID22（登録者）'), '参照先のトークンで lookup を読めなければ、書き込む前に止める（比較は続ける）', $pre['write_blockers']);
$fake->officerFieldsComplete = false;
$pre = roster_kintone_officer_preflight();
$fake->officerFieldsComplete = true;
check($pre['ok'] === false && has_message($pre['errors'], 'org_depend_state') && has_message($pre['errors'], '重複を禁止') && has_message($pre['errors'], 'accountant_stundet_id'), 'フィールド不足・一意制約なしを検出', $pre['errors']);

section('書込みをしないこと');
$fake->appCalls = [];
$fake->writes = 0;
$fake->inject = null;
$case1 = roster_case_by_id($pdo, $s1['case_id']);
$found = roster_kintone_find_group_records('CA056');
$peopleBefore = count($fake->people);
$a = roster_staff_accept($s1['case_id'], (int)$case1['latest_revision_id'], roster_compare_token($found), $staff);
$planAfterAccept = roster_officer_build_plan(roster_case_by_id($pdo, $s1['case_id']), roster_revision_by_id($pdo, $s1['revision_id']));
$summary = roster_worker_run(['only_job_id' => $a['job_id'], 'skip_directory' => true, 'worker_name' => 'test']);
check(($summary['processed'][0]['status'] ?? '') === 'applied' && count($fake->records) === 1, '版2の提出を accept すると、ID20 だけが反映される', $summary);
check($fake->officerWrites() === 0, 'accept・反映でも ID21 / ID22 への書込みは0回', $fake->appCalls);
check($fake->officerRecords[0]['revision'] === 8 && count($fake->people) === $peopleBefore, 'ID21 / ID22 の内容は変わらない');
$snap = json_decode((string)roster_acceptance_by_id($pdo, $a['acceptance_id'])['snapshot_json'], true);
check(!isset($snap['officers']), 'この段階の accept スナップショットは ID20 の部員行だけ（役員は次の PR で固定）', array_keys($snap));

section('汎用同期のガード');
$org = kintone_pdo('org');
$org->exec("DELETE FROM kintone_apps WHERE app_key LIKE 'guard_%' OR app_key IN ('roster_people', 'roster_officers')");
$org->exec("INSERT INTO kintone_apps (app_key, display_name, kintone_subdomain, kintone_app_id, app_role) VALUES ('roster_people', 'ID22', 'fit-sc', 22, 'manual'), ('roster_officers', 'ID21', 'fit-sc', 21, 'manual'), ('guard_alias', '別名', 'fit-sc', 22, 'pull'), ('guard_other', '別アプリ', 'fit-sc', 99, 'pull')");
$blocked = static function (string $key) use ($org): bool {
    $stmt = $org->prepare('SELECT * FROM kintone_apps WHERE app_key = :k');
    $stmt->execute([':k' => $key]);
    try {
        kintone_sync_assert_not_roster_app($stmt->fetch());
        return false;
    } catch (KintoneSyncException) {
        return true;
    }
};
check($blocked('roster_people') && $blocked('roster_officers'), 'ID22 / ID21 は汎用同期から操作できない');
check($blocked('guard_alias'), '同じアプリIDを別名で登録しても汎用同期から操作できない');
check(!$blocked('guard_other'), '別のアプリは止めない');
$org->exec("DELETE FROM kintone_apps WHERE app_key LIKE 'guard_%' OR app_key IN ('roster_people', 'roster_officers')");

echo "\n" . $GLOBALS['passes'] . ' passed, ' . $GLOBALS['failures'] . " failed\n";
exit($GLOBALS['failures'] > 0 ? 1 : 0);
