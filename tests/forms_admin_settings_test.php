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

foreach ($created as $id) {
    forms_db()->prepare('DELETE FROM managed_form_fields WHERE form_id = :id')->execute([':id' => $id]);
    forms_db()->prepare('DELETE FROM managed_forms WHERE id = :id')->execute([':id' => $id]);
}

echo "\n" . $GLOBALS['passes'] . ' passed, ' . $GLOBALS['failures'] . " failed\n";
exit($GLOBALS['failures'] > 0 ? 1 : 0);
