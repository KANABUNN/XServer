<?php

declare(strict_types=1);

/**
 * 団体管理の操作（POST のみ・operator 以上・CSRF 必須）
 * action: refresh_cache（Forms の団体一覧を ID7 から取り直す）/ history_add（代表者の交代の手動記録）/ history_delete（手動の記録の取り消し）
 *         update（基本情報の変更）/ create（団体の登録）/ clubroom_sync（部室 ID28 の団体名の取り直し）
 * update・create・clubroom_sync は ID7・ID28 へ書き込む（roster.groups.write_enabled が true のときだけ）。
 */

require_once dirname(__DIR__) . '/_roster.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'POST only';
    exit;
}
$user = kintone_auth_require_operator_access();
kintone_auth_require_csrf();
$actor = kt_roster_actor($user);
$action = (string)($_POST['action'] ?? '');
$code = roster_normalize_group_code((string)($_POST['code'] ?? ''));
$back = $code !== '' ? '../group_detail.php?code=' . rawurlencode($code) : '../groups.php';
$ref = kintone_reference_id('GRP');

try {
    switch ($action) {
        case 'refresh_cache':
            $result = roster_directory_refresh();
            kintone_write_audit_log('kintone.groups.refresh_cache', 'roster_group_directory', $code !== '' ? $code : null, ['count' => $result['count']], $user);
            kt_roster_flash_redirect($back, 'success', 'Forms の団体一覧を ID7 から更新しました（' . $result['count'] . '団体）。');

        case 'history_add':
            $result = roster_officer_history_record_manual($code, $_POST, $actor);
            kintone_write_audit_log('kintone.groups.officer_history_add', 'roster_group', $result['group_code'], $result, $user);
            kt_roster_flash_redirect($back, 'success', '代表者の交代を記録しました（' . ($result['previous_student_id'] !== '' ? $result['previous_student_id'] . ' → ' : '') . $result['new_student_id'] . '）。役員台帳（ID21）は変わっていません。');

        case 'history_delete':
            $row = roster_officer_history_delete_manual($code, (int)($_POST['history_id'] ?? 0));
            kintone_write_audit_log('kintone.groups.officer_history_delete', 'roster_group', $code, [
                'history_id' => (int)$row['id'],
                'previous_student_id' => (string)($row['previous_student_id'] ?? ''),
                'new_student_id' => (string)($row['new_student_id'] ?? ''),
                'appointed_on' => (string)($row['appointed_on'] ?? ''),
                'recorded_by' => (string)($row['recorded_by'] ?? ''),
                'created_at' => (string)($row['created_at'] ?? ''),
            ], $user);
            kt_roster_flash_redirect($back, 'success', '手動の記録を取り消しました。');

        case 'update':
            $back = '../group_edit.php?code=' . rawurlencode($code);
            kt_group_form_keep($code, $_POST);
            $result = roster_group_update($code, (int)($_POST['revision'] ?? 0), $_POST, $actor);
            kt_group_form_take($code);
            $detailUrl = '../group_detail.php?code=' . rawurlencode($code);
            if ($result['status'] === 'unchanged') {
                kt_roster_flash_redirect($detailUrl, 'warn', '変わった項目がないため、ID7 には保存しませんでした。');
            }
            kintone_write_audit_log('kintone.groups.update', 'roster_group', $code, [
                'fields' => array_keys($result['diff']),
                'record_id' => $result['record_id'],
                'revision_before' => $result['revision_before'],
                'revision_after' => $result['revision_after'],
                'effects' => $result['effects'],
                'history_id' => $result['history_id'],
            ], $user);
            [$type, $message] = kt_group_result_message('ID7 に保存しました（' . implode('・', array_column($result['diff'], 'label')) . '）。', $result);
            kt_roster_flash_redirect($detailUrl, $type, $message);

        case 'create':
            $back = '../group_edit.php';
            kt_group_form_keep('new', $_POST);
            $result = roster_group_create($_POST, $actor);
            kt_group_form_take('new');
            kintone_write_audit_log('kintone.groups.create', 'roster_group', $result['code'], [
                'record_id' => $result['record_id'],
                'revision_after' => $result['revision_after'],
                'effects' => $result['effects'],
                'history_id' => $result['history_id'],
            ], $user);
            [$type, $message] = kt_group_result_message('団体「' . $result['code'] . '」を ID7 に登録しました（レコード #' . $result['record_id'] . '）。', $result);
            kt_roster_flash_redirect('../group_detail.php?code=' . rawurlencode($result['code']), $type, $message);

        case 'clubroom_sync':
            $result = roster_group_clubroom_sync_now($code, $actor);
            kintone_write_audit_log('kintone.groups.clubroom_sync', 'roster_group', $code, $result, $user);
            [$type, $message] = kt_group_result_message('', ['effects' => ['clubroom' => $result], 'history_id' => 0]);
            kt_roster_flash_redirect($back, $type, $message);

        default:
            kt_roster_flash_redirect($back, 'error', '不明な操作です。');
    }
} catch (RosterException $e) {
    if ($e->reason === 'conflict') {
        // kintone で先に変更されたときは、入力を捨てて最新の ID7 の値で画面を開き直してもらう
        kt_group_form_take($action === 'create' ? 'new' : $code);
    }
    kt_roster_flash_redirect($back, $e->httpStatus >= 500 ? 'error' : 'warn', $e->getMessage());
} catch (RosterKintoneError $e) {
    error_log('[kintone group action][' . $ref . '][' . $action . '] ' . $e->getMessage());
    kt_roster_flash_redirect($back, 'error', 'kintone との通信に失敗しました：' . mb_substr($e->getMessage(), 0, 200, 'UTF-8') . '（参照ID: ' . $ref . '）');
} catch (Throwable $e) {
    error_log('[kintone group action][' . $ref . '][' . $action . '] ' . get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
    kt_roster_flash_redirect($back, 'error', '処理に失敗しました（参照ID: ' . $ref . '）。');
}

/** 保存の結果を1つの通知にまとめる（後ろの処理に失敗があれば警告にする） */
function kt_group_result_message(string $head, array $result): array
{
    $lines = roster_group_effect_lines((array)($result['effects'] ?? []));
    $warn = in_array('warn', array_column($lines, 0), true);
    if (($result['history_id'] ?? 0) === null) {
        $lines[] = ['warn', '変更履歴を記録できませんでした（監査ログには残っています）。'];
        $warn = true;
    }
    $message = trim($head . ' ' . implode(' ', array_column($lines, 1)));
    return [$warn ? 'warn' : 'success', $message];
}
