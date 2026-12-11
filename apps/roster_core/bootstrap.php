<?php

declare(strict_types=1);

/**
 * 部員名簿（Forms 提出 → 担当者 accept → kintone ID20 反映）の共通基盤。
 *
 * - 名簿の下書き・提出原本・審査・accept・反映ジョブは fitsc_forms に保存する（kintone_pdo('forms')）。
 * - kintone への書込みは apps/roster_core/worker.php（cron の CLI）からだけ行う。
 *   Forms の提出・下書き・差し戻し・画面表示は kintone を更新しない。
 */

require_once dirname(__DIR__) . '/kintone_core/bootstrap.php';

function roster_default_config(): array
{
    return [
        'enabled' => true,
        'kintone' => [
            // kintone管理サイト「アプリ設定」に登録する app_key（APIトークンもこのキーで保存される）
            'roster_app_key' => 'member_roster', // ID20 部員名簿（同期ロールは manual で登録）
            'group_app_key' => 'groups',         // ID7 公認団体・組織（団体一覧・団体確認・ルックアップ参照用）
            'people_app_key' => 'roster_people',    // ID22 登録者（第2段階）
            'officer_app_key' => 'roster_officers', // ID21 役員台帳（第2段階）
            'clubroom_app_key' => 'club_rooms',     // ID28 部室（第3段階・団体名を変えたときに group_id を再送して取り直す）
            'record_fields' => [
                'group_code' => 'group_id',
                'group_name' => 'group_name',
                'rank' => 'rank',
                'org' => 'org',
                'table' => 'list',
            ],
            'row_fields' => [
                'name' => 'name',
                'student_id' => 'student_id',
                'phone_number' => 'phone_number',
                'role' => 'role',
                'role_name' => 'role_name',
                'membership_status' => 'membership_status',
                'uses_group_email' => 'uses_group_email',
                'is_website_editor' => 'is_website_editor',
            ],
            'checkbox_options' => [
                'uses_group_email' => '使用',
                'is_website_editor' => '担当',
            ],
            'group_fields' => [
                'code' => 'id',
                'name' => 'name',
                'rank' => 'rank',
                'status' => 'status',
                'mail' => 'mail',
                // 団体管理（第3段階）で表示する項目
                'name_kana' => 'name_kana',
                'belong' => 'belong',
                'org' => 'org',
                'founding_day' => 'founding_day',
                'founder_name' => '文字列__1行__2',
                'founder_student_id' => '文字列__1行__3',
            ],
            // 部室（ID28）の項目。group_id は ID7 の識別記号をキーにしたルックアップ（団体名・組織をコピーする）
            'clubroom_fields' => [
                'group_code' => 'group_id',
                'group_name' => 'group_name',
                'org' => 'group_org',
            ],
            'timeout_seconds' => 30,
            'connect_timeout_seconds' => 10,
        ],
        'groups' => [
            'allowed_ranks' => ['部', '同好会', '愛好会', '組織'],
            'allowed_statuses' => ['活動中', '結成登録中'],
            'directory_max_age_minutes' => 360,
            // 団体管理（kintone管理サイト）から ID7 へ保存するスイッチ。false の間は一覧・詳細の表示と代表者の手動記録だけが動く。
            // ID7 の API トークンを閲覧・追加・編集の権限があるものに替えてから true にする
            'write_enabled' => false,
            // 団体名を変えたら、部室（ID28）の該当レコードへ group_id を再送して団体名を取り直す
            // （ID7 の「他アプリ更新プラグイン」は kintone の画面で保存したときだけ動き、API の保存では動かないため）
            'clubroom_sync' => true,
        ],
        'officers' => [
            // 第2段階の書込みスイッチ。比較・計画のプレビューは false のままで動く。
            // true にしても、書込みは「反映・接続の確認」で admin が指定した団体・フォーム・年度に限られる
            'write_enabled' => false,
            // 空席にした枠の自動解除。ルックアップを空にするとコピー先も空になることは試作アプリで確認済み（2026-12-02）。
            // ID21 の総務1の必須を解除してから、サーバー設定で true にする
            'clear_enabled' => false,
            'depend_options' => [
                '知能機械工学科', '生命環境化学科', '電子情報工学科', '電気工学科', '情報工学科', '情報通信工学科',
                '情報システム工学科', 'システムマネジメント学科', '情報マネジメント学科', '社会環境学科', '短期大学部', '大学院', 'その他',
            ],
            'student_types' => ['大学 学生', '短期大学部 学生', '大学院 学生'],
            'person_mail_domains' => ['bene.fit.ac.jp', 'fit.ac.jp'],
            'org_depend_states' => ['有', '無'],
            // 執行・議会組織への所属（ID22 org_depend_state）は、この記号で始まる団体の部員名簿（ID20）に
            // 入部・在籍で載っている人を「有」、それ以外を「無」とする（団体には入力させない）
            'org_depend_group_prefix' => 'EA',
            // 役員の学籍番号から登録者（ID22）の所属・学生区分・メールを決める規則（roster_student_profile()）
            'student_id_rules' => [
                'mail_domain' => 'bene.fit.ac.jp',
                'undergraduate_mail_prefix' => 's', // 学部・短大生: s＋学籍番号（小文字）
                'graduate_mail_prefix' => 'm',      // 大学院生: m＋学籍番号（小文字）
            ],
            'min_active_members' => 5, // 新幹部部員名簿の提出に必要な「入部」「在籍」の人数
            // ID21 の団体情報（group_id のルックアップがコピーする団体名・組織・活動状況）を ID7 から定期的に取り直す。
            // 反映ワーカーの中で実行し、ID7 と違うレコードだけ group_id を再送する（apps/roster_core/ledger_refresh.php）
            'ledger_refresh' => [
                'enabled' => false,
                'interval_minutes' => 1440, // 正常に終わった後の間隔
                'retry_minutes' => 60,      // 反映待ちで飛ばした団体・一時的な失敗があった後の間隔
                'max_updates' => 100,       // 1回に再送する上限
            ],
        ],
        'rules' => [
            'max_rows' => 500,
            'min_rows' => 1,
            'name_max_length' => 100,
        ],
        'verification' => [
            'code_ttl_minutes' => 15,
            'max_attempts' => 5,
            'session_ttl_minutes' => 240,
            'max_requests_per_group_per_hour' => 5,
            'max_requests_per_ip_per_hour' => 20,
            // smtp: 共通SMTP設定で送信 / log: 開発用（環境変数 FITSC_ROSTER_DEV_MAIL=1 のときだけ有効）
            'mail_transport' => 'smtp',
            'mail_from_name' => '総合管理事務局 提出フォーム',
            'mail_subject' => '【部員名簿】団体確認コードのお知らせ',
        ],
        'worker' => [
            'lock_file' => '',
            'lease_seconds' => 600,
            'max_jobs_per_run' => 20,
            'max_attempts' => 6,
            'retry_backoff_seconds' => [60, 300, 900, 1800, 3600],
            'unknown_reconcile_delay_seconds' => 300,
            'heartbeat_stale_minutes' => 30,
            'verification_retention_days' => 30,
        ],
        // 差し戻し・承認の団体メールへの通知（送るかどうかはフォームごとの設定。送信方法は verification.mail_transport と同じ）
        'notify' => [
            // 通知メールに入れる提出フォームのURL（このURL + #URL用の名前）。空ならリンクを入れない
            'form_base_url' => 'https://forms.fit-sc.jp/',
            'return_subject' => '【部員名簿】差し戻しのお知らせ',
            'accept_subject' => '【部員名簿】承認のお知らせ',
        ],
        // Forms 管理画面の提出一覧から kintone管理サイトの提出詳細へ移動するときのURL（末尾 /）
        'kintone_site_base_url' => '',
    ];
}

function roster_array_merge(array $base, array $override): array
{
    foreach ($override as $key => $value) {
        if (is_array($value) && isset($base[$key]) && is_array($base[$key]) && !array_is_list($base[$key])) {
            $base[$key] = roster_array_merge($base[$key], $value);
            continue;
        }
        $base[$key] = $value;
    }
    return $base;
}

function roster_config(?string $key = null, mixed $default = null): mixed
{
    static $config = null;
    if (!is_array($config)) {
        $configured = kintone_config_value('roster', []);
        $config = roster_array_merge(roster_default_config(), is_array($configured) ? $configured : []);
    }
    if ($key === null) {
        return $config;
    }
    $value = $config;
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

function roster_db(): PDO
{
    $pdo = kintone_pdo('forms');
    roster_ensure_schema($pdo);
    return $pdo;
}

/** テスト用: 現在時刻を固定する（日付をまたぐ accept と反映の確認に使う） */
function roster_test_clock(?DateTimeImmutable $now = null, bool $set = false): ?DateTimeImmutable
{
    static $clock = null;
    if ($set) {
        $clock = $now;
    }
    return $clock;
}

function roster_now(): DateTimeImmutable
{
    return roster_test_clock() ?? kintone_now();
}

function roster_now_sql(int $offsetSeconds = 0): string
{
    $now = roster_now();
    if ($offsetSeconds !== 0) {
        $now = $now->modify(($offsetSeconds >= 0 ? '+' : '') . $offsetSeconds . ' seconds');
    }
    return $now->format('Y-m-d H:i:s');
}

function roster_json(mixed $value): string
{
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        throw new RuntimeException('JSON の生成に失敗しました。');
    }
    return $json;
}

function roster_json_decode(?string $json, mixed $default = []): mixed
{
    if (!is_string($json) || trim($json) === '') {
        return $default;
    }
    $decoded = json_decode($json, true);
    return $decoded === null ? $default : $decoded;
}

function roster_log(string $level, string $message, array $context = []): void
{
    kintone_write_log($level, '[roster] ' . $message, $context);
}

/** 業務上の例外（利用者・担当者にそのまま表示してよい） */
class RosterException extends RuntimeException
{
    public function __construct(string $message, public string $reason = 'invalid', public int $httpStatus = 422, public array $detail = [])
    {
        parent::__construct($message);
    }
}

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/domain.php';
require_once __DIR__ . '/officers.php';
require_once __DIR__ . '/kintone_adapter.php';
require_once __DIR__ . '/directory.php';
require_once __DIR__ . '/case_service.php';
require_once __DIR__ . '/notify.php';
require_once __DIR__ . '/officer_plan.php';
require_once __DIR__ . '/officer_apply.php';
require_once __DIR__ . '/ledger_refresh.php';
require_once __DIR__ . '/groups.php';
require_once __DIR__ . '/group_write.php';
require_once __DIR__ . '/officer_export.php';
require_once __DIR__ . '/verification.php';
require_once __DIR__ . '/worker.php';
