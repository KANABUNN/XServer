<?php

declare(strict_types=1);

/* =====================================================================
   幹部の抽出（Teams の団体幹部用チームへ追加するための一覧・CSV）
   - 年度ごとに、部員名簿を accept した団体の「最後に accept した版」から、入部・在籍で役職のある部員（幹部）を取り出す。
   - accept の後に再提出があって確認待ち・差し戻し中でも、確認が済むまでは受理済みの版を使う。
     取り消された accept（revoked_at あり）は使わない。
   - 読むのは XServer の提出原本（roster_revisions.payload_json）だけで、kintone には接続しない。
   - Teams に追加するアドレスは roster_student_profile() の規則（学部・短大 s＋学籍番号、大学院 m＋学籍番号）で作る。
     規則に合わない学籍番号は推測しない（別人を追加しないよう、アドレスを空にして知らせる）。
   - Teams への追加・削除は tools/teams/officer_team.ps1 で行う（手順は docs/roster/teams.md）。
   ===================================================================== */

/**
 * CSV の列（見出し => 値のキー）。ps1 は「学籍番号」「メールアドレス」の見出しで読むため、見出しを変えるときは ps1 も直す。
 */
function roster_officer_export_columns(): array
{
    return [
        '学籍番号' => 'student_id',
        'メールアドレス' => 'mail',
        '氏名' => 'name',
        '役職' => 'roles_label',
        '団体識別記号' => 'group_code',
        '団体名' => 'group_name',
        '年度' => 'fiscal_year',
        '版' => 'revision_number',
        '受理日時' => 'accepted_at',
    ];
}

/** 名簿の提出がある年度（新しい順）。名簿の提出・承認の一覧と同じく、最も新しい年度を既定にする */
function roster_officer_export_years(PDO $pdo): array
{
    return array_map('intval', $pdo->query('SELECT DISTINCT fiscal_year FROM roster_cases ORDER BY fiscal_year DESC')->fetchAll(PDO::FETCH_COLUMN) ?: []);
}

/**
 * 提出原本から幹部（入部・在籍で役職のある部員）を取り出す。
 * 役職のチェックを持たない旧形式の行は roster_rows_upgrade() で補ってから読む。
 * 並びは役職の順（roster_role_order）、同じなら名簿の順。兼務は1人にまとめて役職を並べる。
 */
function roster_officer_export_people(array $payload): array
{
    $rows = array_values(array_filter((array)($payload['rows'] ?? []), 'is_array'));
    $rows = roster_rows_upgrade($rows, is_array($payload['officers'] ?? null) ? $payload['officers'] : null);
    $active = roster_active_statuses();
    $people = [];
    foreach ($rows as $index => $row) {
        if (!in_array((string)($row['membership_status'] ?? ''), $active, true)) {
            continue;
        }
        $roles = roster_normalize_roles($row['roles'] ?? null, (string)($row['role'] ?? ''));
        if ($roles === []) {
            continue;
        }
        $studentId = roster_normalize_student_id($row['student_id'] ?? '');
        $key = $studentId !== '' ? $studentId : '#' . $index;
        if (isset($people[$key])) {
            // 名簿内の学籍番号の重複は提出時の検証で弾くが、念のため役職をまとめる
            $people[$key]['roles'] = roster_normalize_roles(array_merge($people[$key]['roles'], $roles), '');
            continue;
        }
        $profile = $studentId !== '' ? roster_student_profile($studentId) : null;
        $people[$key] = [
            'student_id' => $studentId,
            'name' => (string)($row['name'] ?? ''),
            'roles' => $roles,
            'mail' => (string)($profile['mail'] ?? ''),
            'order' => $index,
        ];
    }
    $people = array_values($people);
    usort($people, static fn(array $a, array $b): int
        => [roster_role_order(roster_primary_role($a['roles'])), $a['order']] <=> [roster_role_order(roster_primary_role($b['roles'])), $b['order']]);
    return array_map(static function (array $person): array {
        unset($person['order']);
        $person['roles_label'] = implode('、', array_map('roster_role_label', $person['roles']));
        return $person;
    }, $people);
}

/**
 * 年度の受理済み団体と幹部。
 * 団体ごとに最後に accept した版（取り消されていない accept のうち accept 日時が最も新しいもの）を使う。
 * 同じ年度に複数の名簿フォームがあっても、団体識別記号でまとめて最後の accept を使う。
 *
 * @param string[] $groupCodes 絞り込む団体識別記号（空なら全団体）
 * @return array{fiscal_year:int, groups:list<array>, pending:list<array>, totals:array<string,int>}
 */
function roster_officer_export_list(PDO $pdo, int $fiscalYear, array $groupCodes = []): array
{
    $only = [];
    foreach ($groupCodes as $code) {
        $code = roster_normalize_group_code(is_scalar($code) ? (string)$code : '');
        if ($code !== '') {
            $only[$code] = true;
        }
    }
    $stmt = $pdo->prepare(
        'SELECT a.id AS acceptance_id, a.case_id, a.revision_id, a.revision_number, a.accepted_at, a.accepted_by_name, '
        . 'c.form_id, c.group_code, c.group_name, r.payload_json, j.status AS job_status, j.applied_at, f.name AS form_name '
        . 'FROM roster_acceptances a '
        . 'JOIN roster_cases c ON c.id = a.case_id '
        . 'JOIN roster_revisions r ON r.id = a.revision_id '
        . 'LEFT JOIN roster_apply_jobs j ON j.acceptance_id = a.id '
        . 'LEFT JOIN managed_forms f ON f.id = c.form_id '
        . 'WHERE c.fiscal_year = :year AND a.revoked_at IS NULL AND a.active_revision_id IS NOT NULL '
        . 'ORDER BY a.accepted_at DESC, a.id DESC'
    );
    $stmt->execute([':year' => $fiscalYear]);
    $groups = [];
    foreach ($stmt->fetchAll() ?: [] as $row) {
        $code = (string)$row['group_code'];
        if (isset($groups[$code]) || ($only !== [] && !isset($only[$code]))) {
            continue;
        }
        $payload = roster_json_decode((string)$row['payload_json'], []);
        $officers = roster_officer_export_people(is_array($payload) ? $payload : []);
        $groups[$code] = [
            'group_code' => $code,
            'group_name' => (string)$row['group_name'],
            'case_id' => (int)$row['case_id'],
            'form_id' => (int)$row['form_id'],
            'form_name' => (string)($row['form_name'] ?? ''),
            'acceptance_id' => (int)$row['acceptance_id'],
            'revision_id' => (int)$row['revision_id'],
            'revision_number' => (int)$row['revision_number'],
            'accepted_at' => (string)$row['accepted_at'],
            'accepted_by_name' => (string)($row['accepted_by_name'] ?? ''),
            'job_status' => (string)($row['job_status'] ?? ''),
            'applied_at' => (string)($row['applied_at'] ?? ''),
            'officers' => $officers,
            'missing_mail' => count(array_filter($officers, static fn(array $p): bool => $p['mail'] === '')),
            'newer' => [],
        ];
    }
    ksort($groups, SORT_STRING);

    // 確認待ち・差し戻し中の提出。受理済みの団体なら「新しい版が確認待ち」として添え、それ以外は未受理の団体として返す
    $pendingStmt = $pdo->prepare(
        'SELECT c.id AS case_id, c.group_code, c.group_name, c.review_state, c.latest_revision_number, c.last_submitted_at, f.name AS form_name '
        . 'FROM roster_cases c LEFT JOIN managed_forms f ON f.id = c.form_id '
        . 'WHERE c.fiscal_year = :year AND c.review_state IN (:submitted, :returned) ORDER BY c.group_code ASC, c.id ASC'
    );
    $pendingStmt->execute([':year' => $fiscalYear, ':submitted' => ROSTER_REVIEW_SUBMITTED, ':returned' => ROSTER_REVIEW_RETURNED]);
    $pending = [];
    foreach ($pendingStmt->fetchAll() ?: [] as $row) {
        $code = (string)$row['group_code'];
        if ($only !== [] && !isset($only[$code])) {
            continue;
        }
        $entry = [
            'case_id' => (int)$row['case_id'],
            'group_code' => $code,
            'group_name' => (string)$row['group_name'],
            'review_state' => (string)$row['review_state'],
            'revision_number' => (int)$row['latest_revision_number'],
            'submitted_at' => (string)($row['last_submitted_at'] ?? ''),
            'form_name' => (string)($row['form_name'] ?? ''),
        ];
        if (isset($groups[$code])) {
            $groups[$code]['newer'][] = $entry;
        } else {
            $pending[] = $entry;
        }
    }

    $rowCount = 0;
    $missing = 0;
    $unique = [];
    foreach ($groups as $group) {
        foreach ($group['officers'] as $person) {
            $rowCount++;
            if ($person['mail'] === '') {
                $missing++;
            }
            $unique[$person['mail'] !== '' ? strtolower($person['mail']) : '#' . $person['student_id']] = true;
        }
    }
    return [
        'fiscal_year' => $fiscalYear,
        'groups' => array_values($groups),
        'pending' => $pending,
        'totals' => [
            'groups' => count($groups),
            'rows' => $rowCount,
            'people' => count($unique),
            'missing_mail' => $missing,
            'pending' => count($pending),
        ],
    ];
}

/** Excel で開いたときに式として解釈されないよう、先頭が = + - @ などのセルに ' を付ける */
function roster_officer_export_cell(string $value): string
{
    return preg_match('/\A[=+\-@\t\r\n]/u', $value) === 1 ? "'" . $value : $value;
}

/** CSV の行（1行目が見出し）。同じ人が複数の団体の幹部なら団体ごとに1行ずつ出す（ps1 が重複を除く） */
function roster_officer_export_csv_rows(array $list): array
{
    $columns = roster_officer_export_columns();
    $rows = [array_keys($columns)];
    foreach ($list['groups'] as $group) {
        foreach ($group['officers'] as $person) {
            $values = [
                'student_id' => $person['student_id'],
                'mail' => $person['mail'],
                'name' => $person['name'],
                'roles_label' => $person['roles_label'],
                'group_code' => $group['group_code'],
                'group_name' => $group['group_name'],
                'fiscal_year' => (string)$list['fiscal_year'],
                'revision_number' => (string)$group['revision_number'],
                'accepted_at' => $group['accepted_at'],
            ];
            $rows[] = array_map(static fn(string $key): string => roster_officer_export_cell((string)$values[$key]), array_values($columns));
        }
    }
    return $rows;
}

/** CSV の本文（UTF-8・BOM 付き・CRLF。Excel でそのまま開け、ps1 の Import-Csv でも読める） */
function roster_officer_export_csv(array $list): string
{
    $handle = fopen('php://temp', 'w+');
    if ($handle === false) {
        throw new RuntimeException('CSV を作れませんでした。');
    }
    foreach (roster_officer_export_csv_rows($list) as $row) {
        fputcsv($handle, $row, ',', '"', '', "\r\n");
    }
    rewind($handle);
    $csv = (string)stream_get_contents($handle);
    fclose($handle);
    return "\xEF\xBB\xBF" . $csv;
}

/** ダウンロードするファイル名（officers_年度_範囲_日時.csv） */
function roster_officer_export_filename(int $fiscalYear, string $scope, ?DateTimeImmutable $now = null): string
{
    $scope = preg_replace('/[^A-Za-z0-9_-]/', '', $scope) ?: 'all';
    return sprintf('officers_%d_%s_%s.csv', $fiscalYear, $scope, ($now ?? roster_now())->format('Ymd_His'));
}
