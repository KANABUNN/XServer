<?php

declare(strict_types=1);

require_once __DIR__ . '/_layout.php';
require_once dirname(__DIR__, 2) . '/apps/roster_core/bootstrap.php';

function kt_roster_badge(string $label, string $tone, string $title = ''): string
{
    return '<span class="badge badge--dot' . ($tone !== '' ? ' badge--' . $tone : '') . '"' . ($title !== '' ? ' title="' . kintone_h($title) . '"' : '') . '>' . kintone_h($label) . '</span>';
}

function kt_roster_review_badge(string $state): string
{
    $tone = match ($state) {
        ROSTER_REVIEW_SUBMITTED => 'info',
        ROSTER_REVIEW_RETURNED => 'warning',
        ROSTER_REVIEW_ACCEPTED => 'accent',
        default => '',
    };
    return kt_roster_badge(roster_review_state_label($state), $tone, $state);
}

function kt_roster_apply_badge(string $state): string
{
    $tone = match ($state) {
        ROSTER_JOB_QUEUED, ROSTER_JOB_RUNNING => 'info',
        ROSTER_JOB_APPLIED => 'success',
        ROSTER_JOB_FAILED => 'danger',
        ROSTER_JOB_CONFLICT, ROSTER_JOB_UNKNOWN => 'warning',
        default => '',
    };
    return kt_roster_badge(roster_apply_state_label($state), $tone, $state);
}

function kt_roster_actor(array $user): array
{
    return [
        'id' => (int)($user['id'] ?? 0),
        'login_id' => (string)($user['login_id'] ?? ''),
        'display_name' => (string)($user['display_name'] ?? $user['login_id'] ?? ''),
    ];
}

function kt_roster_bool_cell(?bool $value, string $on): string
{
    if ($value === null) {
        return '<span class="text-subtle" title="kintone に項目がないか未設定">未設定</span>';
    }
    return $value ? kintone_h($on) : '<span class="text-subtle">—</span>';
}

/** 提出内容（読み取り専用） */
function kt_roster_rows_table(array $rows): string
{
    if ($rows === []) {
        return '<div class="empty"><span>部員はいません。</span></div>';
    }
    $html = '<div class="table-wrap is-stacked kt-table-flat"><table class="table table--compact"><thead><tr><th>No.</th><th>状態</th><th>氏名</th><th>学籍番号</th><th>役職</th><th>電話番号</th><th>団体メール</th><th>HP更新</th><th>kintone行</th></tr></thead><tbody>';
    foreach (array_values($rows) as $i => $r) {
        $html .= '<tr>'
            . '<td class="num">' . ($i + 1) . '</td>'
            . '<td>' . kintone_h((string)$r['membership_status']) . '</td>'
            . '<td class="allow-select">' . kintone_h((string)$r['name']) . '</td>'
            . '<td class="mono allow-select">' . kintone_h((string)$r['student_id']) . '</td>'
            . '<td>' . kintone_h(roster_role_label((string)$r['role'])) . kt_roster_concurrent_roles($r) . '</td>'
            . '<td class="mono allow-select">' . kintone_h((string)$r['phone_number']) . '</td>'
            . '<td>' . kt_roster_bool_cell((bool)$r['uses_group_email'], '使用') . '</td>'
            . '<td>' . kt_roster_bool_cell((bool)$r['is_website_editor'], '担当') . '</td>'
            . '<td class="mono text-xs text-subtle">' . kintone_h((string)($r['kintone_row_id'] ?? '') ?: '新規') . '</td>'
            . '</tr>';
    }
    return $html . '</tbody></table></div>';
}

function kt_roster_kind_badge(string $kind): string
{
    return match ($kind) {
        'added' => kt_roster_badge('追加', 'success'),
        'changed' => kt_roster_badge('変更', 'info'),
        'unchanged' => kt_roster_badge('変更なし', ''),
        'ambiguous' => kt_roster_badge('対応不明', 'danger'),
        default => kt_roster_badge($kind, ''),
    };
}

/** kintone 現在値との差分表 */
/** 役職のチェックが複数（兼務）なら、名簿に入る役職以外を添える */
function kt_roster_concurrent_roles(array $row): string
{
    $others = array_values(array_filter(array_map('strval', (array)($row['roles'] ?? [])), static fn(string $r): bool => $r !== (string)($row['role'] ?? '')));
    return $others === [] ? '' : '<span class="cell-sub">兼務：' . kintone_h(implode('・', array_map('roster_role_label', $others))) . '</span>';
}

function kt_roster_diff_table(array $diff, bool $showUnchanged = false): string
{
    $entries = array_values(array_filter($diff['entries'], static fn(array $e): bool => $showUnchanged || $e['kind'] !== 'unchanged'));
    $html = '';
    if ($entries === []) {
        $html .= '<p class="small-note">kintone の現在の名簿から変更はありません。</p>';
    } else {
        $html .= '<div class="table-wrap is-stacked kt-table-flat"><table class="table table--compact"><thead><tr><th>No.</th><th>区分</th><th>氏名・学籍番号</th><th>状態・役職</th><th>変更内容（kintone 現在値 → 提出）</th></tr></thead><tbody>';
        foreach ($entries as $e) {
            $flags = '';
            if (!empty($e['student_id_corrected'])) {
                $flags .= ' ' . kt_roster_badge('学籍番号の訂正', 'warning');
            }
            if (!empty($e['kintone_changed'])) {
                $flags .= ' ' . kt_roster_badge('団体の読込後に kintone で変更あり', 'danger');
            }
            if ($e['kind'] === 'ambiguous') {
                $changes = '<span class="text-danger">学籍番号が一致する kintone の行が複数あるため、どの行を更新するか決められません。</span>';
            } elseif ($e['kind'] === 'added') {
                $changes = '<span class="text-subtle">新しい行として追加</span>';
            } else {
                $changes = '';
                foreach ($e['changes'] as $c) {
                    $changes .= '<div' . ($c['kintone_changed'] ? ' class="text-danger" title="団体が名簿を読み込んだ後に kintone 側で変更された項目です。accept すると提出内容で上書きされます。"' : '') . '>'
                        . kintone_h($c['label']) . '：<span class="kt-old"><span>' . kintone_h($c['from']) . '</span></span> → <span class="kt-new">' . kintone_h($c['to']) . '</span></div>';
                }
                if ($changes === '') {
                    $changes = '<span class="text-subtle">—</span>';
                }
            }
            $html .= '<tr><td class="num">' . (int)$e['no'] . '</td>'
                . '<td><span class="kt-badges">' . kt_roster_kind_badge($e['kind']) . $flags . '</span></td>'
                . '<td><span class="cell-main allow-select">' . kintone_h($e['name']) . '</span><span class="cell-sub mono allow-select">' . kintone_h($e['student_id']) . '</span></td>'
                . '<td>' . kintone_h($e['status']) . '<span class="cell-sub">' . kintone_h($e['role_label']) . ($e['role_name'] !== '' ? '（職名: ' . kintone_h($e['role_name']) . '・保持）' : '') . '</span></td>'
                . '<td>' . $changes . '</td></tr>';
        }
        $html .= '</tbody></table></div>';
    }
    if ($diff['kept'] !== []) {
        $html .= '<details class="kt-roster-kept"><summary>提出に含まれない kintone の既存行（' . count($diff['kept']) . '行・削除せずに残します）</summary><ul>';
        foreach ($diff['kept'] as $k) {
            $html .= '<li class="allow-select">' . kintone_h($k['name']) . ' <span class="mono">' . kintone_h($k['student_id']) . '</span> ' . kintone_h($k['status'] !== '' ? $k['status'] : '状態未設定') . ' ・ ' . kintone_h($k['role_label']) . '</li>';
        }
        $html .= '</ul></details>';
    }
    return $html;
}

/** 第2段階の比較と反映計画。詳細な人物属性は operator 以上にだけ表示する。 */
function kt_roster_officer_plan_html(array $plan, bool $canSeePersonal): string
{
    if (empty($plan['ok'])) {
        return '<div class="alert alert--danger">' . fitsc_icon('alert-circle') . '<div class="alert__body">' . kintone_h((string)$plan['error']) . '</div></div>';
    }
    $list = static function (array $messages): string {
        $html = '<ul class="kt-plain-list">';
        foreach ($messages as $message) {
            $html .= '<li>' . kintone_h((string)$message) . '</li>';
        }
        return $html . '</ul>';
    };
    $html = '';
    if ($plan['blockers'] !== []) {
        $html .= '<div class="alert alert--danger">' . fitsc_icon('lock') . '<div class="alert__body"><strong>解消が必要な項目</strong>' . $list($plan['blockers']) . '</div></div>';
    } else {
        $html .= '<div class="alert alert--success">' . fitsc_icon('check-circle') . '<div class="alert__body">登録者・役員台帳との比較で、解消が必要な項目はありません。</div></div>';
    }
    if ($plan['write_blockers'] !== []) {
        $html .= '<div class="alert alert--' . (!empty($plan['gate']['enabled']) ? 'danger' : 'warning') . '">' . fitsc_icon('lock') . '<div class="alert__body"><strong>書き込む前に解消が必要な項目</strong>' . $list($plan['write_blockers']) . '</div></div>';
    }
    if ($plan['warnings'] !== []) {
        $html .= '<div class="alert alert--warning">' . fitsc_icon('alert-triangle') . '<div class="alert__body">' . $list($plan['warnings']) . '</div></div>';
    }
    $gate = $plan['gate'];
    $html .= '<p class="small-note">' . fitsc_icon(!empty($gate['enabled']) ? 'key' : 'lock', 'ico--sm')
        . (!empty($gate['enabled'])
            ? 'この団体・フォーム・年度は役員の書込み対象です。accept するとこの計画を固定し、部員名簿（ID20）→ 登録者（ID22）→ 役員台帳（ID21）の順に反映します。'
            : '役員の書込みは行いません：' . kintone_h((string)$gate['reason']) . ' accept しても反映されるのは部員名簿（ID20）だけです。')
        . '</p>';
    $rep = $plan['representative'];
    if (!empty($rep['changed'])) {
        $html .= '<p class="small-note">' . fitsc_icon('user', 'ico--sm') . '代表者の交代：'
            . ($canSeePersonal ? kintone_h($rep['previous_name'] ?: $rep['previous_student_id'] ?: '—') . ' → ' . kintone_h($rep['new_name'] ?: $rep['new_student_id']) : 'あり')
            . '（役員台帳の読戻しで交代を確認した時点で、代表者の履歴に一度だけ記録します）</p>';
    }
    $ledger = $plan['ledger'];
    $ledgerLabel = match ($ledger['operation']) {
        'create' => '新規作成（現行レコードなし）',
        'update' => '更新（レコード ID ' . (int)$ledger['record_id'] . ' ・ リビジョン ' . (int)$ledger['revision'] . ' ・ 登録日 ' . ((string)$ledger['register_date'] ?: '—') . '）',
        default => '要確認（' . (int)$ledger['record_count'] . '件：ID ' . implode(', ', array_map('intval', $ledger['record_ids'])) . '）',
    };
    $dateLabel = match ($ledger['register_date_mode']) {
        'accept_date' => '変更時はaccept日を使用（' . ($ledger['operation'] === 'create' ? '初回登録' : '今回は幹部構成に変更あり') . '）',
        'keep' => '幹部構成に変更がないため既存の日付を維持',
        default => '現行レコードを確定するまで判定しません',
    };
    $html .= '<p class="small-note">' . fitsc_icon('layers', 'ico--sm') . '役員台帳（ID21）：' . kintone_h($ledgerLabel) . '<br>' . fitsc_icon('calendar', 'ico--sm') . '登録日：' . kintone_h($dateLabel) . '</p>';

    $html .= '<div class="table-wrap is-stacked kt-table-flat"><table class="table table--compact"><thead><tr><th>役員枠</th><th>現在の役員台帳</th><th>提出</th><th>操作</th><th>確認事項</th></tr></thead><tbody>';
    foreach ($plan['slots'] as $slot) {
        $person = static function (string $sid, string $name, string $step = '') use ($canSeePersonal): string {
            if ($sid === '') {
                return '<span class="text-subtle">—</span>';
            }
            if (!$canSeePersonal) {
                return $step !== '' ? kintone_h($step) : '登録あり';
            }
            return '<span class="cell-main allow-select">' . kintone_h($name) . '</span><span class="cell-sub mono allow-select">' . kintone_h($sid) . '</span>';
        };
        $tone = match ($slot['operation']) {
            'replace', 'set' => 'info',
            'clear' => 'warning',
            default => '',
        };
        $html .= '<tr><td>' . kintone_h($slot['label']) . ($slot['required'] ? ' <span class="req">必須</span>' : '') . '</td>'
            . '<td>' . $person($slot['current_student_id'], $slot['current_name']) . '</td>'
            . '<td>' . $person($slot['planned_student_id'], $slot['planned_name'], $slot['planned_step']) . '</td>'
            . '<td>' . kt_roster_badge(roster_officer_slot_operation_label($slot['operation']), $tone) . '</td>'
            . '<td>' . ($slot['flags'] !== [] ? '<span class="text-warning">' . kintone_h(implode('・', $slot['flags'])) . '</span>' : '<span class="text-subtle">—</span>') . '</td></tr>';
    }
    $html .= '</tbody></table></div>';

    if ($plan['people'] !== []) {
        $html .= '<div class="table-wrap is-stacked kt-table-flat"><table class="table table--compact"><thead><tr><th>番号</th><th>部員</th><th>担当（兼務）</th><th>登録者（ID22）との照合</th><th>登録者の内容</th><th>確認事項</th></tr></thead><tbody>';
        foreach ($plan['people'] as $p) {
            $tone = match ($p['operation']) {
                'reference' => 'success',
                'create' => 'info',
                'needs_info' => 'warning',
                default => 'danger',
            };
            $notes = '';
            if ($canSeePersonal) {
                foreach ($p['differences'] as $d) {
                    $notes .= '<div>' . kintone_h($d['label']) . '：<span class="text-subtle">' . kintone_h($d['kintone']) . '</span> ／ 名簿 <strong>' . kintone_h($d['submitted']) . '</strong></div>';
                }
            } elseif ($p['differences'] !== []) {
                $notes .= '<div>相違あり（' . count($p['differences']) . '項目）</div>';
            }
            if ($p['missing'] !== []) {
                $notes .= '<div class="text-warning">不足：' . kintone_h(implode('・', $p['missing'])) . '</div>';
            }
            foreach ($p['notes'] as $note) {
                $notes .= '<div>' . kintone_h($note) . '</div>';
            }
            $k = $p['kintone'];
            $kintoneCell = '<span class="text-subtle">未登録</span>';
            $d = is_array($p['declared'] ?? null) ? $p['declared'] : null;
            if ($p['operation'] === 'create' && $d !== null) {
                // 新規登録する内容。所属・学生区分・メールは学籍番号から、執行・議会組織への所属は部員名簿から決めた値
                $kintoneCell = $canSeePersonal
                    ? '<span class="cell-main">未登録 → 新規登録</span><span class="cell-sub allow-select">' . kintone_h($d['family_name'] . ' ' . $d['personal_name']) . ' ・ ' . kintone_h($d['mail']) . ' ・ ' . kintone_h($d['depend']) . ' ・ ' . kintone_h($d['type']) . ' ・ 執行・議会組織 ' . kintone_h($d['org_depend_state'] !== '' ? $d['org_depend_state'] : '—') . '</span>'
                    : '未登録 → 新規登録';
            }
            if (is_array($k)) {
                $kintoneCell = $canSeePersonal
                    ? '<span class="cell-main allow-select">' . kintone_h($k['name']) . '</span><span class="cell-sub allow-select">' . kintone_h($k['mail']) . ' ・ ' . kintone_h($k['depend']) . ' ・ ' . kintone_h($k['type']) . ' ・ 執行・議会組織 ' . kintone_h($k['org_depend_state'] !== '' ? $k['org_depend_state'] : '—') . '</span>'
                    : '登録あり';
            }
            $html .= '<tr><td class="mono text-xs">' . kintone_h($p['step_key']) . '</td>'
                . '<td>' . ($canSeePersonal ? '<span class="cell-main allow-select">' . kintone_h($p['roster_name']) . '</span><span class="cell-sub mono allow-select">' . kintone_h($p['student_id']) . '</span>' : '<span class="text-subtle">（担当者のみ表示）</span>') . '</td>'
                . '<td>' . kintone_h(implode('・', $p['holds'])) . ($canSeePersonal ? '<span class="cell-sub">名簿の役職：' . kintone_h($p['primary_role']) . '</span>' : '') . '</td>'
                . '<td>' . kt_roster_badge(roster_officer_person_operation_label($p['operation']), $tone) . '</td>'
                . '<td>' . $kintoneCell . '</td>'
                . '<td>' . ($notes !== '' ? $notes : '<span class="text-subtle">—</span>') . '</td></tr>';
        }
        $html .= '</tbody></table></div>';
    }
    $html .= '<p class="small-note mono">計画の指紋 ' . kintone_h(substr((string)$plan['fingerprint'], 0, 16)) . '</p>';
    return $html;
}

/** 承認計画のステップ別の結果（個人情報は表示しない） */
function kt_roster_steps_html(array $steps): string
{
    $html = '<div class="table-wrap is-stacked kt-table-flat"><table class="table table--compact"><thead><tr><th>反映先</th><th>操作</th><th>状態</th><th>レコード</th><th>内容</th></tr></thead><tbody>';
    foreach ($steps as $step) {
        $status = (string)$step['status'];
        $tone = match ($status) {
            ROSTER_STEP_VERIFIED => 'success',
            ROSTER_STEP_FAILED => 'danger',
            ROSTER_STEP_CONFLICT, ROSTER_STEP_UNKNOWN => 'warning',
            default => '',
        };
        $operation = match ((string)$step['operation']) {
            'apply' => '名簿の反映',
            'reference' => '既存の登録者を参照',
            'create' => (string)$step['target_app'] === 'officers' ? '新規作成' : '新規登録',
            'update' => '更新',
            default => (string)$step['operation'],
        };
        $write = match ((string)($step['write_kind'] ?? '')) {
            'add' => '追加',
            'update' => '更新',
            'none' => '書込みなし（照合のみ）',
            default => '',
        };
        $html .= '<tr><td>' . kintone_h(roster_step_label($step)) . '</td><td>' . kintone_h($operation) . '</td>'
            . '<td>' . kt_roster_badge(roster_step_status_label($status), $tone) . ($write !== '' ? '<span class="cell-sub">' . kintone_h($write) . '</span>' : '') . '</td>'
            . '<td class="mono text-xs">' . ($step['target_record_id'] ? 'ID ' . (int)$step['target_record_id'] . ($step['after_revision'] !== null ? ' ・ rev ' . ($step['before_revision'] !== null && (int)$step['before_revision'] !== (int)$step['after_revision'] ? (int)$step['before_revision'] . ' → ' : '') . (int)$step['after_revision'] : '') : '—') . '</td>'
            . '<td class="text-xs allow-select">' . ((string)($step['error_message'] ?? '') !== '' ? '<span class="text-danger">' . kintone_h(roster_kintone_error_class_label((string)$step['error_class'])) . '：' . kintone_h(mb_substr((string)$step['error_message'], 0, 300, 'UTF-8')) . '</span>' : ($step['verified_at'] ? '確認 ' . kintone_h((string)$step['verified_at']) : '—')) . '</td></tr>';
    }
    return $html . '</tbody></table></div>';
}

/** 反映ジョブの書込みの種類。kintone と一致していて送らなかった場合（前後のリビジョンが同じ）は「書込みなし」と表示する。 */
function kt_roster_job_write_label(array $job): string
{
    $kind = (string)($job['write_kind'] ?? '');
    if ($kind === 'update' && $job['before_revision'] !== null && $job['after_revision'] !== null && (int)$job['before_revision'] === (int)$job['after_revision']) {
        return '書込みなし（照合のみ）';
    }
    return match ($kind) { 'add' => '新規作成', 'update' => '更新', default => '—' };
}

/** まとめて指定の結果を、件数と（少数のときは）団体識別記号で伝える */
function kt_roster_bulk_target_message(array $result): string
{
    $codes = static function (array $list): string {
        return count($list) <= 10 ? '（' . implode('・', $list) . '）' : '（' . implode('・', array_slice($list, 0, 10)) . ' ほか' . (count($list) - 10) . '団体）';
    };
    $parts = ['新しく指定 ' . count($result['set']) . '団体', '切り替え ' . count($result['switched']) . '団体', '変更なし ' . count($result['unchanged']) . '団体'];
    if ($result['skipped'] !== []) {
        $parts[] = '団体一覧の対象外で飛ばした ' . count($result['skipped']) . '団体' . $codes($result['skipped']);
    }
    $message = (int)$result['fiscal_year'] . '年度の書込み対象をまとめて指定しました：' . implode('・', $parts) . '。';
    if ($result['switched'] !== []) {
        $message .= '切り替えた団体の、切替前の accept は実行時に止まります。';
    }
    if ($result['failed'] !== []) {
        $message .= '指定できなかった団体が ' . count($result['failed']) . '団体あります' . $codes($result['failed']) . '。もう一度実行すると、指定済みの団体は変更なしとして飛ばし、残りだけを指定します。';
    }
    return $message;
}

/** 差し戻し・承認の団体メールへの通知の結果（操作の完了メッセージに続ける文） */
function kt_roster_notify_message(?array $notice): string
{
    return match ($notice['status'] ?? null) {
        ROSTER_NOTIFY_SENT => '団体メール（' . (string)$notice['email_masked'] . '）にもメールで知らせました。',
        ROSTER_NOTIFY_NO_EMAIL => 'ただし団体メールが登録されていないため、メールでは知らせていません。必要なら団体へ別途ご連絡ください。',
        ROSTER_NOTIFY_FAILED => 'ただし団体メールへの通知を送れませんでした。必要なら団体へ別途ご連絡ください。',
        default => '',
    };
}

function kt_roster_notify_flash_type(array $notice): string
{
    return in_array($notice['status'] ?? '', [ROSTER_NOTIFY_NO_EMAIL, ROSTER_NOTIFY_FAILED], true) ? 'warn' : 'success';
}

/** 団体の変更・登録で保存できなかったときの入力を、画面に戻すまで覚えておく（キー: 識別記号 / new） */
function kt_group_form_keep(string $key, array $input): void
{
    kintone_auth_bootstrap();
    $keep = [];
    foreach (['code', 'org', 'name', 'name_kana', 'status', 'rank', 'founding_day', 'mail', 'belong'] as $field) {
        if (isset($input[$field]) && is_scalar($input[$field])) {
            $keep[$field] = mb_substr((string)$input[$field], 0, 255, 'UTF-8');
        }
    }
    $_SESSION['kt_group_form'] = [$key => $keep];
}

function kt_group_form_take(string $key): ?array
{
    kintone_auth_bootstrap();
    $old = $_SESSION['kt_group_form'][$key] ?? null;
    unset($_SESSION['kt_group_form']);
    return is_array($old) ? $old : null;
}

function kt_roster_flash_redirect(string $location, string $type, string $message): never
{
    kintone_set_flash($type, $message);
    header('Location: ' . $location, true, 302);
    exit;
}
