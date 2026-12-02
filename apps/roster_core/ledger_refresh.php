<?php

declare(strict_types=1);

/* =====================================================================
   役員台帳（ID21）の団体情報の取り直し
   - ID21 の団体識別記号（group_id）は ID7 へのルックアップで、団体名・組織・活動状況などをコピーしている。
     kintone のコピーはキーを送ったときにしか更新されず、反映ワーカーも ID21 の新規作成時にしか group_id を送らない。
     そのため ID7 で団体を解散にしても、ID21 の一覧「活動中の団体」（group_status != "解散"）から外れない。
   - 反映ワーカーの中で一定間隔ごとに ID7 と ID21 を読み、コピーが ID7 の現在値と違うレコードだけ group_id を同じ値で再送する。
     比べる項目は ID21 のルックアップ設定（fieldMappings）から読むので、コピー項目を増減してもコードは変えなくてよい。
   - 反映待ちのジョブがある団体は飛ばす（ID21 のリビジョンが変わると、そのジョブが REVISION_CHANGED で止まるため）。
     団体の書込み予約（accept と同じ行ロック）を取ってから確認・再送するので、accept とも競合しない。
   - kintone は API の更新でもレコード全体の必須項目を検査する。必須の空欄が残る旧レコードは保存できないので、記録して次へ進む。
   - 結果は roster_worker_heartbeats（worker_key = roster_ledger_refresh）に団体コード・件数・項目コードだけを記録する（個人情報は含めない）。
   ===================================================================== */

const ROSTER_LEDGER_REFRESH_KEY = 'roster_ledger_refresh';

/** 設定（roster.officers.ledger_refresh）。既定は無効・1日1回・再試行は1時間後・1回100件まで */
function roster_ledger_refresh_settings(): array
{
    $s = roster_config('officers.ledger_refresh', []);
    $s = is_array($s) ? $s : [];
    $on = $s['enabled'] ?? false;
    return [
        'enabled' => $on === true || $on === 1 || $on === '1' || $on === 'true',
        'interval_minutes' => max(5, (int)($s['interval_minutes'] ?? 1440)),
        'retry_minutes' => max(5, (int)($s['retry_minutes'] ?? 60)),
        'max_updates' => max(1, (int)($s['max_updates'] ?? 100)),
    ];
}

/**
 * 前回の結果と、いま実行すべきか。
 * 正常に終わった後は interval_minutes、飛ばした団体・失敗・中断があった後は retry_minutes を待つ。
 */
function roster_ledger_refresh_status(?PDO $pdo = null, ?array $settings = null): array
{
    $pdo = $pdo ?? roster_db();
    $settings = $settings ?? roster_ledger_refresh_settings();
    $stmt = $pdo->prepare('SELECT * FROM roster_worker_heartbeats WHERE worker_key = :key LIMIT 1');
    $stmt->execute([':key' => ROSTER_LEDGER_REFRESH_KEY]);
    $row = $stmt->fetch() ?: null;
    $minutesSince = static function (mixed $at): ?int {
        if (!is_string($at) || $at === '') {
            return null;
        }
        return (int)floor((roster_now()->getTimestamp() - (new DateTimeImmutable($at, kintone_timezone()))->getTimestamp()) / 60);
    };
    $started = $minutesSince(is_array($row) ? ($row['last_started_at'] ?? null) : null);
    $finished = $minutesSince(is_array($row) ? ($row['last_finished_at'] ?? null) : null);
    $status = is_array($row) ? (string)($row['last_status'] ?? '') : '';
    if (!$settings['enabled']) {
        $due = false;
    } elseif ($started === null) {
        $due = true;
    } elseif ($status === 'ok') {
        $due = $finished === null || $finished >= $settings['interval_minutes'];
    } else {
        // retry・error のほか、running のまま残っている（途中で止まった）場合も再試行の間隔で取り直す
        $due = $started >= $settings['retry_minutes'];
    }
    return [
        'enabled' => $settings['enabled'],
        'interval_minutes' => $settings['interval_minutes'],
        'row' => $row,
        'status' => $status,
        'minutes_since_start' => $started,
        'minutes_since_finish' => $finished,
        'is_due' => $due,
        'summary' => is_array($row) ? roster_json_decode((string)($row['last_summary'] ?? ''), []) : [],
    ];
}

function roster_ledger_refresh_record(PDO $pdo, string $status, array $summary = []): void
{
    try {
        $now = roster_now_sql();
        if ($status === 'running') {
            $pdo->prepare('INSERT INTO roster_worker_heartbeats (worker_key, last_started_at, last_status) VALUES (:key, :now, "running") ON DUPLICATE KEY UPDATE last_started_at = VALUES(last_started_at), last_status = "running"')->execute([':key' => ROSTER_LEDGER_REFRESH_KEY, ':now' => $now]);
            return;
        }
        $pdo->prepare('UPDATE roster_worker_heartbeats SET last_finished_at = :now, last_status = :status, last_summary = :summary WHERE worker_key = :key')->execute([
            ':now' => $now,
            ':status' => $status,
            ':summary' => mb_substr(roster_json($summary), 0, 4000, 'UTF-8'),
            ':key' => ROSTER_LEDGER_REFRESH_KEY,
        ]);
    } catch (Throwable $e) {
        roster_log('warning', 'ledger refresh heartbeat failed', ['error' => $e->getMessage()]);
    }
}

/**
 * ID21 のコピーを ID7 の現在値と比べ、違うレコードだけ group_id を同じ値で再送する。
 * 反映ワーカーのロック（roster_worker_acquire_lock）を持った状態で呼ぶこと。
 */
function roster_ledger_refresh_run(PDO $pdo, ?array $settings = null): array
{
    $settings = $settings ?? roster_ledger_refresh_settings();
    roster_ledger_refresh_record($pdo, 'running');
    $summary = [
        'checked' => 0, 'outdated' => 0, 'updated' => 0, 'verified' => 0, 'deferred' => 0,
        'busy' => [], 'missing_group' => [], 'failed' => [], 'unverified' => [],
    ];
    $retry = false;
    try {
        $contexts = roster_kintone_officer_write_contexts();
        $lookup = roster_ledger_group_lookup($contexts);
        $summary['fields'] = array_keys($lookup['mappings']);
        $groups = roster_ledger_fetch_group_values($contexts[1], $lookup);
        $outdated = [];
        foreach (roster_ledger_fetch_ledger($contexts[0], $lookup) as $record) {
            if ($record['group_id'] === '') {
                continue;
            }
            $summary['checked']++;
            $source = $groups[$record['group_id']] ?? null;
            if ($source === null) {
                // ID7 にない団体はルックアップが失敗するので送らない
                $summary['missing_group'][] = $record['group_id'];
                continue;
            }
            if ($record['values'] !== $source) {
                $outdated[] = $record;
            }
        }
        $summary['outdated'] = count($outdated);
        $tenant = roster_guard_tenant_or_default();
        $updated = [];
        foreach ($outdated as $i => $record) {
            if ($i >= $settings['max_updates']) {
                $summary['deferred'] = count($outdated) - $i;
                $retry = true;
                break;
            }
            $result = roster_ledger_refresh_one($pdo, $tenant, $record);
            if ($result['result'] === 'updated') {
                $updated[] = $record;
            } elseif ($result['result'] === 'busy') {
                $summary['busy'][] = $record['group_id'];
                $retry = true;
            } else {
                $summary['failed'][] = ['group' => $record['group_id']] + $result['failure'];
                $retry = $retry || $result['failure']['retryable'];
            }
        }
        $summary['updated'] = count($updated);
        if ($updated !== []) {
            // 読み戻して、コピーが ID7 の値になったことを確かめる（間に ID7 が変わった場合は次回に取り直す）
            $after = [];
            foreach (roster_ledger_fetch_ledger($contexts[0], $lookup) as $record) {
                $after[$record['record_id']] = $record;
            }
            foreach ($updated as $record) {
                $now = $after[$record['record_id']] ?? null;
                if ($now !== null && $now['values'] === ($groups[$record['group_id']] ?? null)) {
                    $summary['verified']++;
                } else {
                    $summary['unverified'][] = $record['group_id'];
                    $retry = true;
                }
            }
        }
        $status = $retry ? 'retry' : 'ok';
    } catch (Throwable $e) {
        $status = 'error';
        $summary['error'] = $e instanceof RosterKintoneError
            ? roster_ledger_failure($e)['code'] . ' ' . mb_substr($e->getMessage(), 0, 300, 'UTF-8')
            : mb_substr($e->getMessage(), 0, 300, 'UTF-8');
        roster_log('warning', 'ledger refresh failed', ['error' => $e->getMessage()]);
    }
    foreach (['busy', 'missing_group', 'failed', 'unverified'] as $key) {
        $summary[$key] = array_slice($summary[$key], 0, 50);
    }
    $summary = ['status' => $status] + $summary;
    roster_ledger_refresh_record($pdo, $status, $summary);
    roster_log($status === 'error' ? 'warning' : 'info', 'ledger refresh finished', roster_ledger_refresh_brief($summary));
    return $summary;
}

/** 反映ワーカーの記録・CLI の出力に載せる件数だけの要約 */
function roster_ledger_refresh_brief(array $summary): array
{
    return [
        'status' => $summary['status'] ?? null,
        'checked' => $summary['checked'] ?? 0,
        'updated' => $summary['updated'] ?? 0,
        'busy' => count($summary['busy'] ?? []),
        'failed' => count($summary['failed'] ?? []),
        'error' => $summary['error'] ?? null,
    ];
}

/** 1件を再送する。団体の書込み予約を取り、反映待ちのジョブがあれば送らない */
function roster_ledger_refresh_one(PDO $pdo, string $tenant, array $record): array
{
    $pdo->beginTransaction();
    try {
        if ($record['group_code'] !== '') {
            roster_guard_lock($pdo, $tenant, $record['group_code']);
            if (roster_ledger_group_busy($pdo, $record['group_code'])) {
                $pdo->commit();
                return ['result' => 'busy'];
            }
        }
        try {
            // 予約を持ったまま送る（accept は同じ行ロックを待つので、送信の前後で反映待ちが割り込まない）
            roster_kintone_update_officer_record($record['record_id'], $record['revision'], ['group_id' => $record['group_id_raw']]);
        } catch (RosterKintoneError $e) {
            $pdo->commit();
            return ['result' => 'failed', 'failure' => roster_ledger_failure($e)];
        }
        $pdo->commit();
        return ['result' => 'updated'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** 反映待ち（未処理・実行中・結果確認待ち）のジョブがある団体か */
function roster_ledger_group_busy(PDO $pdo, string $groupCode): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM roster_apply_jobs j JOIN roster_cases c ON c.id = j.case_id WHERE c.group_code = :g AND j.status IN (:queued, :running, :unknown) AND j.invalidated_at IS NULL');
    $stmt->execute([':g' => $groupCode, ':queued' => ROSTER_JOB_QUEUED, ':running' => ROSTER_JOB_RUNNING, ':unknown' => ROSTER_JOB_UNKNOWN]);
    return (int)$stmt->fetchColumn() > 0;
}

/** 失敗の分類（項目コードだけを残し、値は残さない） */
function roster_ledger_failure(RosterKintoneError $e): array
{
    $fields = [];
    foreach (array_keys($e->errors) as $path) {
        if (preg_match('/^records?(?:\[\d+\])?\.([^.]+)\./', (string)$path, $m) === 1) {
            $fields[] = $m[1];
        }
    }
    $fields = array_values(array_unique($fields));
    sort($fields, SORT_STRING);
    $code = $e->kintoneCode !== '' ? $e->kintoneCode : ($e->transport ? 'TRANSPORT' : 'HTTP_' . $e->httpStatus);
    $reason = match (true) {
        $e->kintoneCode === 'GAIA_CO02' => 'revision_changed',
        $e->kintoneCode === 'GAIA_LO04' => 'lookup',
        $e->kintoneCode === 'CB_VA01' => 'validation',
        $e->transport => 'transport',
        $e->httpStatus === 401 || $e->httpStatus === 403 => 'permission',
        $e->httpStatus === 429 || $e->httpStatus >= 500 => 'server',
        default => 'error',
    };
    $out = ['reason' => $reason, 'code' => $code, 'retryable' => in_array($reason, ['revision_changed', 'transport', 'server'], true)];
    if ($fields !== []) {
        $out['fields'] = $fields;
    }
    return $out;
}

/** ID21 の group_id のルックアップ設定（参照先の閲覧権限があるトークンの組合せで読む） */
function roster_ledger_group_lookup(array $contexts): array
{
    $res = roster_kintone_request('GET', '/k/v1/app/form/fields.json', ['app' => $contexts[0]['app_id']], $contexts);
    $props = is_array($res['properties'] ?? null) ? $res['properties'] : [];
    $lookup = $props['group_id']['lookup'] ?? null;
    if (!is_array($lookup)) {
        throw new RosterKintoneError('ID21 の「group_id」のルックアップ設定を読めません（参照先 ID7 のトークンを確認してください）。', 0, 'ROSTER_LEDGER_LOOKUP');
    }
    $relatedApp = (int)($lookup['relatedApp']['app'] ?? 0);
    if ($relatedApp !== (int)$contexts[1]['app_id']) {
        throw new RosterKintoneError('ID21 の「group_id」の参照先（アプリ ' . $relatedApp . '）が、団体アプリ（' . (int)$contexts[1]['app_id'] . '）と一致しません。', 0, 'ROSTER_LEDGER_LOOKUP');
    }
    $mappings = [];
    foreach ((array)($lookup['fieldMappings'] ?? []) as $mapping) {
        $field = (string)($mapping['field'] ?? '');
        $related = (string)($mapping['relatedField'] ?? '');
        if ($field !== '' && $related !== '' && isset($props[$field])) {
            $mappings[$field] = $related;
        }
    }
    return ['key_field' => (string)($lookup['relatedKeyField'] ?? 'id'), 'mappings' => $mappings];
}

function roster_ledger_fetch_all(array $ctx, array $fields): array
{
    $records = [];
    $offset = 0;
    while (true) {
        $res = roster_kintone_request('GET', '/k/v1/records.json', [
            'app' => $ctx['app_id'],
            'fields' => $fields,
            'query' => 'order by $id asc limit 500 offset ' . $offset,
        ], [$ctx]);
        $page = is_array($res['records'] ?? null) ? $res['records'] : [];
        foreach ($page as $record) {
            if (is_array($record)) {
                $records[] = $record;
            }
        }
        if (count($page) < 500 || $offset >= 9500) {
            break;
        }
        $offset += 500;
    }
    return $records;
}

/** 比較用の値（組織・ユーザー選択などはコードの並び、それ以外は文字列） */
function roster_ledger_value(mixed $value): string
{
    if (is_array($value)) {
        $items = [];
        foreach ($value as $item) {
            $items[] = is_array($item) ? (string)($item['code'] ?? '') : (string)$item;
        }
        sort($items, SORT_STRING);
        return implode("\n", $items);
    }
    return (string)($value ?? '');
}

/** ID7 の団体ごとの、コピー元の値（キーは kintone のルックアップと同じく末尾の半角空白を除く） */
function roster_ledger_fetch_group_values(array $ctx, array $lookup): array
{
    $fields = array_values(array_unique(array_merge([$lookup['key_field']], array_values($lookup['mappings']))));
    $out = [];
    foreach (roster_ledger_fetch_all($ctx, $fields) as $record) {
        $key = rtrim((string)($record[$lookup['key_field']]['value'] ?? ''), ' ');
        if ($key === '') {
            continue;
        }
        $values = [];
        foreach ($lookup['mappings'] as $field => $related) {
            $values[$field] = roster_ledger_value($record[$related]['value'] ?? null);
        }
        $out[$key] = $values;
    }
    return $out;
}

/** ID21 の全レコード（団体識別記号とコピー先の値） */
function roster_ledger_fetch_ledger(array $ctx, array $lookup): array
{
    $fields = array_values(array_unique(array_merge(['$id', '$revision', 'group_id'], array_keys($lookup['mappings']))));
    $out = [];
    foreach (roster_ledger_fetch_all($ctx, $fields) as $record) {
        $raw = (string)($record['group_id']['value'] ?? '');
        $values = [];
        foreach ($lookup['mappings'] as $field => $related) {
            $values[$field] = roster_ledger_value($record[$field]['value'] ?? null);
        }
        $out[] = [
            'record_id' => (int)($record['$id']['value'] ?? 0),
            'revision' => (int)($record['$revision']['value'] ?? 0),
            'group_id' => rtrim($raw, ' '),
            'group_id_raw' => $raw,
            'group_code' => roster_normalize_group_code($raw),
            'values' => $values,
        ];
    }
    return $out;
}

/** 手動実行（CLI の --refresh-ledger）。間隔は待たないが、無効の設定と反映ワーカーのロックには従う */
function roster_ledger_refresh_now(): array
{
    $settings = roster_ledger_refresh_settings();
    if (!$settings['enabled']) {
        return ['status' => 'disabled', 'message' => 'roster.officers.ledger_refresh.enabled が無効です。'];
    }
    $lock = roster_worker_acquire_lock();
    if ($lock === null) {
        return ['status' => 'locked', 'message' => '反映ワーカーが実行中です。少し待ってから実行してください。'];
    }
    try {
        return roster_ledger_refresh_run(roster_db(), $settings);
    } finally {
        roster_worker_release_lock($lock);
    }
}
