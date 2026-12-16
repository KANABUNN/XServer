<?php

declare(strict_types=1);

/**
 * フォーム管理の保存・複製の規則（フォームの種類の固定、追加項目の管理用の名前）
 *
 * DB はローカルの MariaDB を使う（roster_workflow_test.php と同じ準備）。
 *   php -d extension=pdo_mysql -d extension=mbstring tests/forms_admin_settings_test.php
 * 作ったフォームはテストの最後に削除する。本番・共有のDBでは実行しないこと。
 */

$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/forms_admin_test_' . getmypid();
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
    'db' => $db + ['dbname' => 'fitsc_forms', 'pass' => $db['password']],
    'forms_db' => $db + ['dbname' => 'fitsc_forms', 'pass' => $db['password']],
];
file_put_contents($tmp . '/config.php', '<?php return ' . var_export($config, true) . ';');
putenv('FITSC_CONFIG_FILE=' . $tmp . '/config.php');
$GLOBALS['config'] = $config;
require_once dirname(__DIR__) . '/apps/forms_module.php';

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
    } catch (InvalidArgumentException $e) {
        return str_contains($e->getMessage(), $needle);
    }
    return false;
}

$suffix = getmypid();
$created = [];

section('フォームの種類は作成時に決め、あとから変えない');
$standard = forms_save_form(['name' => '種類テスト 通常', 'slug' => 'forms-admin-test-standard-' . $suffix, 'is_active' => false], []);
$created[] = (int)$standard['id'];
check(($standard['settings']['form_type'] ?? '') === 'standard', '種類を指定しなければ通常のフォーム');
$roster = forms_save_form(['name' => '種類テスト 名簿', 'slug' => 'forms-admin-test-roster-' . $suffix, 'is_active' => false, 'form_type' => 'roster', 'roster_fiscal_year' => 2027], []);
$created[] = (int)$roster['id'];
check(($roster['settings']['form_type'] ?? '') === 'roster' && (int)$roster['settings']['roster_fiscal_year'] === 2027, '作成時に部員名簿を選べる');
check(rejects(static fn() => forms_save_form(['id' => $standard['id'], 'name' => '種類テスト 通常', 'slug' => $standard['slug'], 'form_type' => 'roster', 'roster_fiscal_year' => 2027], []), '作成後に変更できません'), '通常のフォームをあとから部員名簿にはできない');
check(rejects(static fn() => forms_save_form(['id' => $roster['id'], 'name' => '種類テスト 名簿', 'slug' => $roster['slug'], 'form_type' => 'standard'], []), '作成後に変更できません'), '提出がなくても部員名簿をあとから通常のフォームにはできない');
$kept = forms_save_form(['id' => $roster['id'], 'name' => '種類テスト 名簿（改）', 'slug' => $roster['slug'], 'roster_fiscal_year' => 2028], []);
check(($kept['settings']['form_type'] ?? '') === 'roster' && (int)$kept['settings']['roster_fiscal_year'] === 2028 && $kept['name'] === '種類テスト 名簿（改）', '種類を送らずに保存しても種類は変わらず、ほかの設定は保存できる', $kept['settings']);
$keptStandard = forms_save_form(['id' => $standard['id'], 'name' => '種類テスト 通常', 'slug' => $standard['slug'], 'form_type' => 'standard', 'enable_date_field' => true], []);
check(($keptStandard['settings']['form_type'] ?? '') === 'standard' && $keptStandard['settings']['enable_date_field'] === true, '同じ種類を送る通常の保存は従来どおり');

section('複製はコピー元と同じ種類');
forms_save_form(['id' => $roster['id'], 'name' => '種類テスト 名簿（改）', 'slug' => $roster['slug'], 'roster_fiscal_year' => 2028, 'roster_officer_sync' => true], []);
$copy = forms_duplicate_form((int)$roster['id'], ['name' => '種類テスト 名簿のコピー']);
$created[] = (int)$copy['id'];
check(($copy['settings']['form_type'] ?? '') === 'roster' && (int)$copy['settings']['roster_fiscal_year'] === 2028 && $copy['is_active'] === false, '部員名簿を複製すると部員名簿（年度も引き継ぎ、非公開）', $copy['settings']);
check(($copy['settings']['roster_officer_sync'] ?? null) === false, '複製した部員名簿の「役員の登録も受け付ける」はオフ');
$copyStandard = forms_duplicate_form((int)$standard['id'], ['name' => '種類テスト 通常のコピー']);
$created[] = (int)$copyStandard['id'];
check(($copyStandard['settings']['form_type'] ?? '') === 'standard', '通常のフォームを複製すると通常のフォーム');

section('差し戻し・承認を団体メールで知らせる');
check(($roster['settings']['roster_review_notify'] ?? null) === true, '部員名簿を作ると「団体メールで知らせる」はオン');
$off = forms_save_form(['id' => $roster['id'], 'name' => '種類テスト 名簿（改）', 'slug' => $roster['slug'], 'roster_fiscal_year' => 2028, 'roster_review_notify' => false], []);
check(($off['settings']['roster_review_notify'] ?? null) === false, 'オフにして保存できる');
$keptOff = forms_save_form(['id' => $roster['id'], 'name' => '種類テスト 名簿（改）', 'slug' => $roster['slug'], 'roster_fiscal_year' => 2028], []);
check(($keptOff['settings']['roster_review_notify'] ?? null) === false, '項目を送らない保存ではオフのまま');
$copyOff = forms_duplicate_form((int)$roster['id'], ['name' => '種類テスト 名簿のコピー（通知オフ）']);
$created[] = (int)$copyOff['id'];
check(($copyOff['settings']['roster_review_notify'] ?? null) === false, '複製はコピー元の設定を引き継ぐ');
forms_save_form(['id' => $roster['id'], 'name' => '種類テスト 名簿（改）', 'slug' => $roster['slug'], 'roster_fiscal_year' => 2028, 'roster_review_notify' => true], []);
$legacy = forms_db()->prepare('SELECT settings_json FROM managed_forms WHERE id = :id');
$legacy->execute([':id' => $roster['id']]);
$legacySettings = json_decode((string)$legacy->fetchColumn(), true);
unset($legacySettings['roster_review_notify']);
forms_db()->prepare('UPDATE managed_forms SET settings_json = :s WHERE id = :id')->execute([':s' => json_encode($legacySettings, JSON_UNESCAPED_UNICODE), ':id' => $roster['id']]);
$legacySaved = forms_save_form(['id' => $roster['id'], 'name' => '種類テスト 名簿（改）', 'slug' => $roster['slug'], 'roster_fiscal_year' => 2028], []);
check(($legacySaved['settings']['roster_review_notify'] ?? null) === true, '設定を持たない（④より前の）名簿フォームは保存し直してもオン');

section('追加項目の管理用の名前');
$fields = [
    ['field_label' => '利用目的', 'field_key' => '', 'field_type' => 'text'],
    ['field_label' => '人数', 'field_key' => '', 'field_type' => 'number'],
    ['field_label' => '備考', 'field_key' => '備考', 'field_type' => 'textarea'],
    ['field_label' => '連絡先', 'field_key' => 'contact', 'field_type' => 'text'],
    ['field_label' => '連絡先（予備）', 'field_key' => 'contact', 'field_type' => 'text'],
    ['field_label' => 'メール', 'field_key' => 'email', 'field_type' => 'text'],
    ['field_label' => '指定済み', 'field_key' => 'item_2', 'field_type' => 'text'],
    ['field_label' => '', 'field_key' => 'empty_label', 'field_type' => 'text'],
];
$saved = forms_save_form(['id' => $standard['id'], 'name' => '種類テスト 通常', 'slug' => $standard['slug'], 'form_type' => 'standard'], $fields);
$keys = array_column($saved['fields'], 'field_key', 'field_label');
check(count($saved['fields']) === 7, '名前が空欄・日本語だけ・重複・予約語の項目も消えずに保存される（項目名が空の行だけ捨てる）', $keys);
check(($keys['連絡先'] ?? '') === 'contact' && ($keys['指定済み'] ?? '') === 'item_2', '半角英数字で指定した名前はそのまま使う', $keys);
check(count(array_unique($keys)) === 7 && str_starts_with($keys['利用目的'], 'item_') && $keys['利用目的'] !== 'item_2' && $keys['人数'] !== 'item_2', '自動の名前は item_表示順 で、指定済みの名前と重ならない', $keys);
check(str_starts_with($keys['備考'], 'item_') && str_starts_with($keys['連絡先（予備）'], 'item_') && str_starts_with($keys['メール'], 'item_'), '日本語だけ・重複・予約語の名前は自動の名前に置き換える', $keys);
$resaved = forms_save_form(['id' => $standard['id'], 'name' => '種類テスト 通常', 'slug' => $standard['slug'], 'form_type' => 'standard'], array_map(static fn(array $f): array => [
    'field_label' => $f['field_label'], 'field_key' => $f['field_key'], 'field_type' => $f['field_type'],
], $saved['fields']));
check(array_column($resaved['fields'], 'field_key', 'field_label') === $keys, '保存し直しても付いた名前は変わらない（回答との対応を保つ）');

section('空のフォームは作成時に非公開で作る');
$blank = forms_create_form(['name' => '  作成テスト 通常  ', 'folder_id' => null, 'form_type' => 'standard']);
$created[] = (int)$blank['id'];
check($blank['is_active'] === false && $blank['name'] === '作成テスト 通常' && ($blank['settings']['form_type'] ?? '') === 'standard', '通常のフォームを非公開で作る（名前の前後の空白は除く）', $blank);
check($blank['settings']['enable_date_field'] === true && $blank['settings']['allow_file_upload'] === false && $blank['settings']['submit_button_label'] === '送信する' && $blank['fields'] === [], '設定は今までの空のフォームと同じ初期値（日付入力あり・添付なし）で、追加項目はない', $blank['settings']);
check(preg_match('/^form-\d{14}/', (string)$blank['slug']) === 1, 'URL用の名前は自動で付ける', $blank['slug']);
$blankRoster = forms_create_form(['name' => '作成テスト 名簿', 'form_type' => 'roster', 'roster_fiscal_year' => 2026, 'is_active' => true]);
$created[] = (int)$blankRoster['id'];
check($blankRoster['is_active'] === false && ($blankRoster['settings']['form_type'] ?? '') === 'roster' && (int)$blankRoster['settings']['roster_fiscal_year'] === 2026, '部員名簿も非公開で作る（公開を指定しても非公開）', $blankRoster);
check($blankRoster['settings']['enable_date_field'] === false && $blankRoster['settings']['allow_file_upload'] === false && $blankRoster['settings']['roster_review_notify'] === true, '部員名簿は日付入力・添付を使わず、団体メールへの通知はオン', $blankRoster['settings']);
check(rejects(static fn() => forms_create_form(['name' => '作成テスト 年度なし', 'form_type' => 'roster']), '対象年度'), '部員名簿は対象年度がないと作れない');
check(rejects(static fn() => forms_create_form(['name' => '   ', 'form_type' => 'standard']), 'フォーム名を入力'), 'フォーム名が空なら作れない');

section('基本設定をダイアログごとに保存する（送った設定だけを変え、追加項目は残す）');
$target = forms_save_form([
    'name' => '部分保存テスト', 'slug' => 'forms-admin-test-partial-' . $suffix, 'description' => '説明文', 'is_active' => true, 'sort_order' => 7,
    'enable_date_field' => true, 'date_required' => true, 'date_label' => '利用日',
    'allow_file_upload' => true, 'file_required' => true, 'file_label' => '計画書', 'max_upload_size_mb' => 10, 'max_upload_files' => 3, 'allowed_extensions' => 'pdf,docx',
    'distribution_enabled' => true, 'distribution_title' => '様式', 'distribution_body' => '案内', 'distribution_download_label' => '様式を取得',
    'public_start_date' => '2026-12-01', 'public_start_time' => '09:00', 'public_end_date' => '2026-12-25', 'public_end_time' => '17:00',
    'submit_button_label' => '提出する', 'completion_message' => '提出を受け付けました。',
], [['field_label' => '利用目的', 'field_key' => 'purpose', 'field_type' => 'text'], ['field_label' => '人数', 'field_key' => 'people', 'field_type' => 'number', 'is_required' => true]]);
$created[] = (int)$target['id'];
$settingsWithout = static function (array $settings, array $keys): array {
    return array_diff_key($settings, array_flip($keys));
};
$period = forms_save_settings_changes((int)$target['id'], ['public_start_date' => '2026-12-02', 'public_start_time' => '', 'public_end_date' => '2026-12-28', 'public_end_time' => '18:30']);
check($period['settings']['public_start_date'] === '2026-12-02' && $period['settings']['public_start_time'] === '' && $period['settings']['public_end_date'] === '2026-12-28' && $period['settings']['public_end_time'] === '18:30', '公開期間だけを保存できる', $period['settings']);
$periodKeys = ['public_start_date', 'public_start_time', 'public_end_date', 'public_end_time'];
check($settingsWithout($period['settings'], $periodKeys) === $settingsWithout($target['settings'], $periodKeys), 'ほかの設定は保存済みの値のまま');
check($period['name'] === '部分保存テスト' && $period['slug'] === $target['slug'] && $period['description'] === '説明文' && $period['is_active'] === true && $period['sort_order'] === 7, 'フォーム名・URL用の名前・説明・公開・並び順も変わらない', $period);
check(array_column($period['fields'], 'field_key') === ['purpose', 'people'] && array_column($period['fields'], 'id') === array_column($target['fields'], 'id'), '追加項目は消えず、入れ直しもしない（項目の ID が同じ）', $period['fields']);
$basic = forms_save_settings_changes((int)$target['id'], ['name' => '部分保存テスト（改）', 'slug' => $target['slug'], 'description' => '', 'folder_id' => null, 'sort_order' => 3, 'is_active' => false]);
check($basic['name'] === '部分保存テスト（改）' && $basic['is_active'] === false && $basic['sort_order'] === 3 && $basic['description'] === '' && $basic['settings'] === $period['settings'], '基本情報だけを保存できる（非公開にもできる）', $basic);
$date = forms_save_settings_changes((int)$target['id'], ['enable_date_field' => false, 'date_required' => true, 'date_label' => '利用日']);
check($date['settings']['enable_date_field'] === false && $date['settings']['date_required'] === false, '日付入力を使わないときは必須も外す（今までの保存と同じ）', $date['settings']);
check(rejects(static fn() => forms_save_settings_changes((int)$target['id'], ['public_start_date' => '2026-12-30', 'public_end_date' => '2026-12-01']), '公開期間の開始日時は終了日時以前'), '開始が終了より後の公開期間は保存しない');
check(rejects(static fn() => forms_save_settings_changes((int)$target['id'], ['public_end_date' => '', 'public_end_time' => '10:00']), '受付終了時刻を設定する場合は公開終了日も設定'), '時刻だけの終了は保存しない');
check(rejects(static fn() => forms_save_settings_changes((int)$target['id'], ['name' => ' ']), 'フォーム名を入力'), 'フォーム名を空にはできない');
check(rejects(static fn() => forms_save_settings_changes((int)$target['id'], ['form_type' => 'roster']), '未対応の設定'), 'フォームの種類は送れない');
check(rejects(static fn() => forms_save_settings_changes((int)$target['id'], ['settings_json' => '{}']), '未対応の設定'), '決めた項目以外は受け付けない');
check(rejects(static fn() => forms_save_settings_changes((int)$target['id'], []), '変更内容が指定されていません'), '何も送らない保存は受け付けない');
check(rejects(static fn() => forms_save_settings_changes(999999999, ['name' => 'x']), '見つかりません'), 'ないフォームは保存しない');
$afterRejects = forms_load_form((int)$target['id']);
check($afterRejects['settings'] === $date['settings'] && $afterRejects['name'] === '部分保存テスト（改）', '保存しなかったときは何も変わらない');
$rosterYear = forms_save_settings_changes((int)$roster['id'], ['roster_fiscal_year' => 2029, 'roster_phone_required_scope' => 'all', 'roster_officer_sync' => true]);
check(($rosterYear['settings']['form_type'] ?? '') === 'roster' && (int)$rosterYear['settings']['roster_fiscal_year'] === 2029 && $rosterYear['settings']['roster_phone_required_scope'] === 'all' && $rosterYear['settings']['roster_officer_sync'] === true, '部員名簿の設定だけを保存できる', $rosterYear['settings']);
check(rejects(static fn() => forms_save_settings_changes((int)$roster['id'], ['roster_fiscal_year' => '']), '対象年度'), '部員名簿の対象年度は空にできない');
$changes = forms_settings_audit_changes($target, $period, array_merge($periodKeys, ['name']));
check(array_keys($changes) === ['public_start_date', 'public_start_time', 'public_end_date', 'public_end_time'] && $changes['public_end_time'] === ['before' => '17:00', 'after' => '18:30'], '監査ログには変えた設定の前後の値だけを残す', $changes);

section('追加項目だけを保存する（基本設定は変えない）');
$fieldsOnly = forms_save_form_fields((int)$target['id'], [['field_label' => '参加人数', 'field_key' => 'people', 'field_type' => 'number']]);
check(array_column($fieldsOnly['fields'], 'field_label', 'field_key') === ['people' => '参加人数'], '追加項目を入れ替えられる', $fieldsOnly['fields']);
check($fieldsOnly['settings'] === $afterRejects['settings'] && $fieldsOnly['name'] === $afterRejects['name'] && $fieldsOnly['is_active'] === $afterRejects['is_active'], '基本設定は保存済みの値のまま');
check(rejects(static fn() => forms_save_form_fields((int)$roster['id'], [['field_label' => 'x', 'field_type' => 'text']]), '部員名簿フォームには追加項目を設定できません'), '部員名簿フォームには追加項目を保存しない');
check(rejects(static fn() => forms_save_form_fields(999999999, []), '見つかりません'), 'ないフォームには保存しない');

foreach ($created as $id) {
    forms_db()->prepare('DELETE FROM managed_form_fields WHERE form_id = :id')->execute([':id' => $id]);
    forms_db()->prepare('DELETE FROM managed_forms WHERE id = :id')->execute([':id' => $id]);
}

echo "\n" . $GLOBALS['passes'] . ' passed, ' . $GLOBALS['failures'] . " failed\n";
exit($GLOBALS['failures'] > 0 ? 1 : 0);
