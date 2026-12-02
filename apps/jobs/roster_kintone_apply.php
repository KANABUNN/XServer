<?php

declare(strict_types=1);

/**
 * 部員名簿の反映ワーカー（accept 済みの提出だけを kintone ID20 へ反映する）
 *
 * cron 例（5分ごと）:
 *   *\/5 * * * * /usr/bin/php8.2 /home/USER/PROJECT/apps/jobs/roster_kintone_apply.php >> /home/USER/PROJECT/apps/kintone_core/storage/roster_worker_cron.log 2>&1
 *
 * オプション:
 *   --job=ID          指定ジョブだけを処理する（定期実行を待たずに確認したいとき）
 *   --skip-directory  団体一覧（ID7）の更新を行わない
 *   --refresh-groups  団体一覧（ID7）だけを今すぐ更新する
 *   --refresh-ledger  役員台帳（ID21）の団体情報（団体名・組織・活動状況のコピー）を ID7 から今すぐ取り直す
 *                     （roster.officers.ledger_refresh.enabled が有効なときだけ。ワーカーと同じロックを取る）
 *   --skip-ledger     定期実行で、役員台帳の団体情報の取り直しを行わない
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once dirname(__DIR__) . '/roster_core/bootstrap.php';

$options = getopt('', ['job::', 'skip-directory', 'refresh-groups', 'refresh-ledger', 'skip-ledger']);

if (!roster_config('enabled', true)) {
    echo "roster worker disabled\n";
    exit(0);
}

try {
    if (isset($options['refresh-groups'])) {
        $result = roster_directory_refresh();
        echo roster_json(['directory' => $result]) . "\n";
        exit(0);
    }
    if (isset($options['refresh-ledger'])) {
        $result = roster_ledger_refresh_now();
        echo roster_now_sql() . ' ' . roster_json(['ledger' => $result]) . "\n";
        exit(in_array((string)($result['status'] ?? ''), ['ok', 'retry'], true) ? 0 : 1);
    }
    $summary = roster_worker_run([
        'only_job_id' => isset($options['job']) ? (int)$options['job'] : 0,
        'skip_directory' => isset($options['skip-directory']),
        'skip_ledger' => isset($options['skip-ledger']),
        'worker_name' => 'cron',
    ]);
    echo roster_now_sql() . ' ' . roster_json([
        'status' => $summary['status'],
        'recovered' => $summary['recovered'] ?? 0,
        'processed' => array_map(static fn(array $p): array => [
            'job_id' => $p['job_id'] ?? null,
            'status' => $p['status'] ?? null,
            'error_class' => $p['error_class'] ?? null,
        ], $summary['processed'] ?? []),
        'directory' => $summary['directory'] ?? null,
        'ledger' => $summary['ledger'] ?? null,
        'error' => $summary['error'] ?? null,
    ]) . "\n";
    exit(($summary['status'] ?? '') === 'error' ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, roster_now_sql() . ' roster worker fatal: ' . $e->getMessage() . "\n");
    exit(1);
}
