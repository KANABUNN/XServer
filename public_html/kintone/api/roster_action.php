<?php

declare(strict_types=1);

/**
 * 部員名簿の審査・反映の操作（POST のみ・operator 以上・CSRF 必須）
 * action: return / accept / revoke / retry / run_now / refresh_groups / officer_target_set / officer_target_clear / officer_target_bulk（admin のみ）
 * 権限・対象リビジョン・状態はすべてサーバー側（apps/roster_core）で確認する。ボタンの表示有無には依存しない。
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
$caseId = (int)($_POST['case_id'] ?? 0);
$back = $caseId > 0 ? '../roster_detail.php?case_id=' . $caseId : '../roster.php';
$ref = kintone_reference_id('RST');

try {
    switch ($action) {
        case 'return':
            $revisionId = (int)($_POST['revision_id'] ?? 0);
            roster_staff_return($caseId, $revisionId, (string)($_POST['reason'] ?? ''), $actor);
            // 差し戻しは保存済み。通知メールの失敗は差し戻しを取り消さず、警告として表示する
            $notice = roster_review_notify($caseId, $revisionId, 'return', $actor);
            kintone_write_audit_log('kintone.roster.return', 'roster_case', (string)$caseId, ['revision_id' => $revisionId, 'notify' => $notice['status']], $user);
            kt_roster_flash_redirect($back, kt_roster_notify_flash_type($notice), '差し戻しました。団体の提出画面に理由が表示されます。' . kt_roster_notify_message($notice));

        case 'accept':
            $revisionId = (int)($_POST['revision_id'] ?? 0);
            $result = roster_staff_accept($caseId, $revisionId, (string)($_POST['compare_token'] ?? ''), $actor, (string)($_POST['officer_fingerprint'] ?? ''));
            // 承認の通知は accept を新しく保存したときだけ（連打・再送では送らない）
            $notice = $result['already'] ? null : roster_review_notify($caseId, $revisionId, 'accept', $actor);
            kintone_write_audit_log('kintone.roster.accept', 'roster_case', (string)$caseId, [
                'revision_id' => $revisionId,
                'acceptance_id' => $result['acceptance_id'],
                'job_id' => $result['job_id'],
                'already' => $result['already'],
                'notify' => $notice['status'] ?? null,
            ], $user);
            kt_roster_flash_redirect($back, $notice !== null ? kt_roster_notify_flash_type($notice) : 'success', $result['already']
                ? 'この版はすでに accept 済みです（ジョブ #' . $result['job_id'] . '）。'
                : 'accept しました。反映ジョブ #' . $result['job_id'] . ' を登録しました。次回の定期実行で kintone へ反映されます。' . (!empty($result['officers']) ? '役員（登録者・役員台帳）も計画どおりに反映します。' : '') . kt_roster_notify_message($notice));

        case 'revoke':
            $jobId = (int)($_POST['job_id'] ?? 0);
            roster_staff_revoke($caseId, $jobId, (string)($_POST['reason'] ?? ''), $actor);
            kintone_write_audit_log('kintone.roster.revoke', 'roster_case', (string)$caseId, ['job_id' => $jobId], $user);
            kt_roster_flash_redirect($back, 'success', 'accept を取り消しました。反映ジョブは失効し、提出は確認中に戻りました。');

        case 'retry':
            $jobId = (int)($_POST['job_id'] ?? 0);
            $result = roster_staff_retry($caseId, $jobId, $actor);
            kintone_write_audit_log('kintone.roster.' . $result['action'], 'roster_case', (string)$caseId, ['job_id' => $jobId], $user);
            kt_roster_flash_redirect($back, 'success', $result['action'] === 'retry' ? '再試行を登録しました。次回の定期実行で反映します。' : '次回の定期実行で kintone を照合します。');

        case 'run_now':
            $jobId = (int)($_POST['job_id'] ?? 0);
            $case = roster_case_by_id(roster_db(), $caseId);
            if (!is_array($case) || (int)$case['current_job_id'] !== $jobId) {
                throw new RosterException('対象の反映ジョブが現在のものではありません。', 'stale', 409);
            }
            // 定期実行と同じ処理（ロック・accept の有効性確認を含む）で、このジョブだけを処理する
            $summary = roster_worker_run(['only_job_id' => $jobId, 'skip_directory' => true, 'worker_name' => 'web:' . ($actor['login_id'] ?: 'operator')]);
            kintone_write_audit_log('kintone.roster.run_now', 'roster_case', (string)$caseId, ['job_id' => $jobId, 'status' => $summary['status']], $user);
            if (($summary['status'] ?? '') === 'locked') {
                kt_roster_flash_redirect($back, 'warn', '定期実行が処理中です。しばらくしてから画面を更新してください。');
            }
            $processed = $summary['processed'][0] ?? null;
            if (!is_array($processed)) {
                kt_roster_flash_redirect($back, 'warn', 'このジョブは処理されませんでした（取り消し・失効、または対象外になった可能性があります）。');
            }
            $label = roster_apply_state_label((string)$processed['status']);
            kt_roster_flash_redirect($back, (string)$processed['status'] === ROSTER_JOB_APPLIED ? 'success' : 'warn', '処理しました：' . $label . ((string)($processed['message'] ?? '') !== '' ? '（' . mb_substr((string)$processed['message'], 0, 200, 'UTF-8') . '）' : ''));

        case 'refresh_groups':
            $result = roster_directory_refresh();
            kintone_write_audit_log('kintone.roster.refresh_groups', 'roster_group_directory', null, ['count' => $result['count']], $user);
            kt_roster_flash_redirect('../roster_settings.php', 'success', '団体一覧を更新しました（' . $result['count'] . '団体）。');

        case 'officer_target_set':
        case 'officer_target_clear':
            if (!kintone_auth_user_has_role($user, 'admin')) {
                kt_roster_flash_redirect('../roster_settings.php', 'error', '役員の書込み対象の変更には admin 権限が必要です。');
            }
            $groupCode = (string)($_POST['group_code'] ?? '');
            if ($action === 'officer_target_set') {
                $result = roster_officer_target_set($groupCode, (int)($_POST['form_id'] ?? 0), $actor);
                kintone_write_audit_log('kintone.roster.officer_target_set', 'roster_group', $result['group_code'], $result, $user);
                kt_roster_flash_redirect('../roster_settings.php', 'success', $result['group_code'] . ' を役員の書込み対象に指定しました（' . $result['fiscal_year'] . '年度）。指定前の accept は実行時に止まります。');
            }
            roster_officer_target_clear($groupCode, $actor);
            kintone_write_audit_log('kintone.roster.officer_target_clear', 'roster_group', roster_normalize_group_code($groupCode), [], $user);
            kt_roster_flash_redirect('../roster_settings.php', 'success', '役員の書込み対象から外しました。処理待ちの役員の反映は実行時に止まります。');

        case 'officer_target_bulk':
            if (!kintone_auth_user_has_role($user, 'admin')) {
                kt_roster_flash_redirect('../roster_settings.php', 'error', '役員の書込み対象の変更には admin 権限が必要です。');
            }
            $scope = (string)($_POST['scope'] ?? '');
            if (!in_array($scope, [ROSTER_BULK_SCOPE_ALL, ROSTER_BULK_SCOPE_SELECTED], true)) {
                throw new RosterException('指定する団体の範囲を選んでください。');
            }
            $codes = $scope === ROSTER_BULK_SCOPE_ALL ? null : array_values(array_filter((array)($_POST['group_codes'] ?? []), 'is_string'));
            $result = roster_officer_target_set_many($codes, (int)($_POST['form_id'] ?? 0), $actor);
            kintone_write_audit_log('kintone.roster.officer_target_bulk', 'roster_group', null, [
                'form_id' => $result['form_id'],
                'fiscal_year' => $result['fiscal_year'],
                'scope' => $result['scope'],
                'counts' => array_map('count', array_intersect_key($result, array_flip(['set', 'switched', 'unchanged', 'skipped', 'failed']))),
                'set' => $result['set'],
                'switched' => $result['switched'],
                'skipped' => $result['skipped'],
                'failed' => $result['failed'],
            ], $user);
            kt_roster_flash_redirect('../roster_settings.php', $result['failed'] === [] ? 'success' : 'warn', kt_roster_bulk_target_message($result));

        default:
            kt_roster_flash_redirect($back, 'error', '不明な操作です。');
    }
} catch (RosterException $e) {
    kt_roster_flash_redirect(in_array($action, ['refresh_groups', 'officer_target_set', 'officer_target_clear', 'officer_target_bulk'], true) ? '../roster_settings.php' : $back, $e->httpStatus >= 500 ? 'error' : 'warn', $e->getMessage());
} catch (RosterKintoneError $e) {
    error_log('[kintone roster action][' . $ref . '][' . $action . '] ' . $e->getMessage());
    kt_roster_flash_redirect(in_array($action, ['refresh_groups', 'officer_target_set', 'officer_target_clear', 'officer_target_bulk'], true) ? '../roster_settings.php' : $back, 'error', 'kintone との通信に失敗しました：' . mb_substr($e->getMessage(), 0, 200, 'UTF-8') . '（参照ID: ' . $ref . '）');
} catch (Throwable $e) {
    error_log('[kintone roster action][' . $ref . '][' . $action . '] ' . get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
    kt_roster_flash_redirect(in_array($action, ['refresh_groups', 'officer_target_set', 'officer_target_clear', 'officer_target_bulk'], true) ? '../roster_settings.php' : $back, 'error', '処理に失敗しました（参照ID: ' . $ref . '）。');
}
