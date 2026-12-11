<#
.SYNOPSIS
    団体幹部用の Teams チームに、kintone管理サイト「幹部の抽出（Teams）」の CSV から幹部を追加する。
    所有者以外の全員削除、学籍番号での1人ずつの追加・削除もできる。

.DESCRIPTION
    起動すると Microsoft Teams にサインインし、操作するチームを選んでから番号のメニューを表示します。

    ・CSV から追加 … メニューの画面に CSV をドラッグ＆ドロップして Enter を押すと読み込みます。
                     追加する人数と一覧を表示し、y と答えたときだけ追加します。チームにいる人は飛ばします。
    ・全員削除     … 所有者・サインイン中の自分・$KeepUsers を残して、ほかの全員（メンバー・ゲスト）を削除します。
                     DELETE と入力したときだけ実行します（年度替わり用）。
    ・結果はこのファイルと同じフォルダーの logs に CSV で残します（学籍番号・氏名を含むので取り扱いに注意）。

    同じフォルダーの officer_team.cmd をダブルクリックしても起動できます。
    CSV を officer_team.cmd にドラッグ＆ドロップすると、その CSV を読み込んだ状態で始まります。

    必要なもの: MicrosoftTeams モジュール（PowerShell で Install-Module MicrosoftTeams -Scope CurrentUser）
    手順書: docs/roster/teams.md

.PARAMETER CsvPath
    起動直後に読み込む CSV（officer_team.cmd に CSV をドロップしたときに渡されます）

.PARAMETER GroupId
    操作するチームの GroupId（省略すると $DefaultGroupId、それも空なら所属チームの一覧から選びます）

.NOTES
    Windows PowerShell 5.1 で日本語が化けないよう、このファイルは UTF-8（BOM 付き）で保存してください。
#>
[CmdletBinding()]
param(
    [Parameter(Position = 0)]
    [string]$CsvPath = '',
    [string]$GroupId = '',
    # officer_team.cmd に複数のファイルをドロップしたときの2つ目以降（使わずに知らせる）
    [Parameter(ValueFromRemainingArguments = $true)]
    [string[]]$ExtraPaths = @()
)

Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Stop'

# ============================== 設定 ==============================
# 団体幹部用チームの GroupId。書いておくと起動時のチーム選択を省けます
# （Teams でチームの「…」→「チームへのリンクを取得」の groupId= の後ろの値）
$DefaultGroupId = ''
# 所有者のほかに、全員削除でも残すアカウント（例: @('sogokanri@bene.fit.ac.jp')）
$KeepUsers = @()
# 大学のメールのドメイン（kintone管理サイトの roster.officers.student_id_rules.mail_domain と同じにする）
$MailDomain = 'bene.fit.ac.jp'
# 結果のログを書き出すフォルダー
$LogDir = Join-Path $PSScriptRoot 'logs'
# 追加・削除の前に画面に出す一覧の最大人数
$PreviewLimit = 300
# ==================================================================

$script:Team = $null
$script:Account = ''

# ---------------------------------------------------------------
# 画面への表示・入力
# ---------------------------------------------------------------
function Write-Note([string]$Text) { Write-Host $Text -ForegroundColor Cyan }
function Write-Ok([string]$Text) { Write-Host $Text -ForegroundColor Green }
function Write-Warn([string]$Text) { Write-Host $Text -ForegroundColor Yellow }
function Write-Err([string]$Text) { Write-Host $Text -ForegroundColor Red }

function Write-Section([string]$Title) {
    Write-Host ''
    Write-Host ('---- ' + $Title + ' ----') -ForegroundColor Cyan
}

function Read-YesNo {
    param([string]$Prompt, [bool]$Default = $false)
    $suffix = ' [y/N]'
    if ($Default) { $suffix = ' [Y/n]' }
    while ($true) {
        $answer = Read-Host ($Prompt + $suffix)
        if ($null -eq $answer) { return $false }
        $answer = $answer.Normalize([Text.NormalizationForm]::FormKC).Trim().ToLowerInvariant()
        if ($answer -eq '') { return $Default }
        if ($answer -in @('y', 'yes', 'はい')) { return $true }
        if ($answer -in @('n', 'no', 'いいえ')) { return $false }
        Write-Warn '  y（はい）か n（いいえ）で答えてください。'
    }
}

function Wait-BeforeExit {
    Write-Host ''
    [void](Read-Host 'Enter キーを押すと閉じます')
}

# ---------------------------------------------------------------
# ドラッグ＆ドロップされたパス・CSV の読み込み
# ---------------------------------------------------------------

# 画面にファイルをドラッグ＆ドロップすると、パスが文字として入る。
# 空白を含むパスは "..."（PowerShell 系の端末では '...' や & '...'）で囲まれるので外す。
function ConvertFrom-DroppedPath([string]$Text) {
    if ($null -eq $Text) { return '' }
    $value = $Text.Trim()
    if ($value.StartsWith('& ')) { $value = $value.Substring(2).TrimStart() }
    if ($value.Length -ge 2) {
        $first = $value[0]
        $last = $value[$value.Length - 1]
        if ($first -eq '"' -and $last -eq '"') {
            $value = $value.Substring(1, $value.Length - 2)
        } elseif ($first -eq "'" -and $last -eq "'") {
            $value = $value.Substring(1, $value.Length - 2).Replace("''", "'")
        }
    }
    return $value.Trim()
}

function Test-FilePath([string]$Path) {
    if ($null -eq $Path -or $Path -eq '') { return $false }
    try {
        return [bool](Test-Path -LiteralPath $Path -PathType Leaf)
    } catch {
        return $false
    }
}

function Select-CsvFileDialog {
    try {
        Add-Type -AssemblyName System.Windows.Forms
        $dialog = New-Object System.Windows.Forms.OpenFileDialog
        $dialog.Title = '幹部の CSV を選んでください'
        $dialog.Filter = 'CSV ファイル (*.csv)|*.csv|すべてのファイル (*.*)|*.*'
        $downloads = Join-Path $env:USERPROFILE 'Downloads'
        if (Test-Path -LiteralPath $downloads) { $dialog.InitialDirectory = $downloads }
        # コンソールの裏に隠れないよう、最前面のフォームを親にする
        $owner = New-Object System.Windows.Forms.Form
        $owner.TopMost = $true
        try {
            if ($dialog.ShowDialog($owner) -eq [System.Windows.Forms.DialogResult]::OK) {
                return [string]$dialog.FileName
            }
        } finally {
            $owner.Dispose()
            $dialog.Dispose()
        }
    } catch {
        Write-Warn ('ファイルを選ぶ画面を開けませんでした: ' + $_.Exception.Message)
    }
    return ''
}

function Test-OfficerCsvHeader([string]$Text) {
    $first = ($Text.TrimStart([char]0xFEFF) -split '\r?\n', 2)[0]
    $cells = @($first -split ',' | ForEach-Object { $_.Trim().Trim('"') })
    return (($cells -contains '学籍番号') -and ($cells -contains 'メールアドレス'))
}

function Get-CsvValue($Row, [string]$Name) {
    $property = $Row.PSObject.Properties[$Name]
    if ($null -eq $property -or $null -eq $property.Value) { return '' }
    $value = ([string]$property.Value).Trim()
    # サイトは Excel で式にならないよう、= + - @ タブ 改行で始まるセルの先頭に ' を付けている
    if ($value -match "^'[=+\-@\t\r\n]") { $value = $value.Substring(1) }
    return $value
}

function Test-UniversityMail([string]$Mail) {
    if ($null -eq $Mail) { return $false }
    return ($Mail -cmatch ('^[sm][0-9a-z]+@' + [regex]::Escape($MailDomain) + '$'))
}

<#
  kintone管理サイトの CSV を読む。同じ人（同じアドレス）は1人にまとめ、所属する団体・役職を並べる。
  アドレスが空の行（学籍番号から決められなかった人）と、大学のアドレスでない行は Skipped に入れて追加しない。
#>
function Read-OfficerCsv {
    param([Parameter(Mandatory = $true)][string]$Path)
    $full = (Resolve-Path -LiteralPath $Path).ProviderPath
    $text = [System.IO.File]::ReadAllText($full, [System.Text.Encoding]::UTF8)
    if (-not (Test-OfficerCsvHeader $text)) {
        # Excel で開いて「CSV（コンマ区切り）」で上書き保存すると Shift_JIS になる
        $text = [System.IO.File]::ReadAllText($full, [System.Text.Encoding]::GetEncoding(932))
        if (-not (Test-OfficerCsvHeader $text)) {
            throw 'この CSV には「学籍番号」「メールアドレス」の列がありません。kintone管理サイトの「幹部の抽出（Teams）」でダウンロードした CSV を使ってください。'
        }
    }
    $lines = @($text.TrimStart([char]0xFEFF) -split '\r?\n' | Where-Object { $_.Trim() -ne '' })
    $rows = @($lines | ConvertFrom-Csv)

    $people = [ordered]@{}
    $skipped = New-Object System.Collections.Generic.List[object]
    $groups = @{}
    $years = @{}
    $rowCount = 0
    foreach ($row in $rows) {
        $studentId = Get-CsvValue $row '学籍番号'
        $mail = (Get-CsvValue $row 'メールアドレス').ToLowerInvariant()
        if ($studentId -eq '' -and $mail -eq '') { continue }
        $rowCount++
        $name = Get-CsvValue $row '氏名'
        $code = Get-CsvValue $row '団体識別記号'
        $roles = Get-CsvValue $row '役職'
        $year = Get-CsvValue $row '年度'
        if ($code -ne '') { $groups[$code] = $true }
        if ($year -ne '') { $years[$year] = $true }
        $label = ($code + ' ' + (Get-CsvValue $row '団体名')).Trim()
        if ($roles -ne '') { $label += '（' + $roles + '）' }

        if ($mail -eq '') {
            $skipped.Add([pscustomobject]@{ StudentId = $studentId; Name = $name; Group = $label; Reason = '学籍番号からアドレスを決められません（手作業で確認してください）' })
            continue
        }
        if (-not (Test-UniversityMail $mail)) {
            $skipped.Add([pscustomobject]@{ StudentId = $studentId; Name = $name; Group = $label; Reason = ('大学のアドレス（s または m＋英数字@' + $MailDomain + '）ではありません: ' + $mail) })
            continue
        }
        if (-not $people.Contains($mail)) {
            $people[$mail] = [pscustomobject]@{
                Mail = $mail
                StudentId = $studentId
                Name = $name
                Groups = (New-Object System.Collections.Generic.List[string])
            }
        }
        $people[$mail].Groups.Add($label)
    }
    # Windows PowerShell 5.1 では [pscustomobject]@{ } の中に @(リスト) を書くと
    # 「Argument types do not match」になるため、配列は先に変数へ取り出す
    $peopleList = @($people.Values)
    $skippedList = $skipped.ToArray()
    $yearList = @($years.Keys | Sort-Object)
    return [pscustomobject]@{
        Path = $full
        RowCount = $rowCount
        People = $peopleList
        Skipped = $skippedList
        GroupCount = $groups.Count
        Years = $yearList
    }
}

# ---------------------------------------------------------------
# 学籍番号 → 大学のメールアドレス（kintone管理サイトの roster_student_profile() と同じ規則）
#   大学院生      : 専攻1文字＋M/D＋数字5桁（例 AM25100） → m＋学籍番号（小文字）
#   短期大学部生  : 数字2桁＋81＋数字3桁（例 2681999）     → s＋学籍番号
#   学部生        : 数字2桁＋学科1文字＋数字3〜5桁          → s＋学籍番号（小文字）
# ---------------------------------------------------------------
function Get-StudentMail([string]$StudentId) {
    $sid = $StudentId.ToUpperInvariant()
    $prefix = ''
    if ($sid -cmatch '^[A-Z][MD][0-9]{5}$') {
        $prefix = 'm'
    } elseif ($sid -cmatch '^[0-9]{2}81[0-9]{3}$') {
        $prefix = 's'
    } elseif ($sid -cmatch '^[0-9]{2}[FGE5ABCMHKXY][0-9]{3,5}$') {
        $prefix = 's'
    }
    if ($prefix -eq '') { return '' }
    return $prefix + $sid.ToLowerInvariant() + '@' + $MailDomain
}

# 手入力の学籍番号（全角・空白・ハイフン混じり、s/m 付き、メールアドレスでも可）からアドレスを決める。決められなければ ''
function Resolve-StudentMail([string]$Text) {
    if ($null -eq $Text) { return '' }
    $value = $Text.Normalize([Text.NormalizationForm]::FormKC)
    $value = $value -replace '[\s​-‍﻿]', ''
    $value = $value -replace '(?i)^mailto:', ''
    if ($value -eq '') { return '' }
    if ($value.Contains('@')) {
        $mail = $value.ToLowerInvariant()
        if (Test-UniversityMail $mail) { return $mail }
        return ''
    }
    $value = $value -replace '[-‐‑‒–—―ー_]', ''
    $mail = Get-StudentMail $value
    if ($mail -eq '' -and $value -match '^[sm].') {
        # メールアドレスの @ より前（s・m 付き）で入力された場合。付いていた文字と規則が合うときだけ使う
        $mail = Get-StudentMail $value.Substring(1)
        if ($mail -ne '' -and -not $mail.StartsWith($value.Substring(0, 1).ToLowerInvariant())) { $mail = '' }
    }
    return $mail
}

function Get-StudentIdFromMail([string]$Mail) {
    $local = $Mail.Split('@')[0]
    if ($local.Length -lt 2) { return '' }
    return $local.Substring(1).ToUpperInvariant()
}

# ---------------------------------------------------------------
# Teams の呼び出し（混雑・一時的な失敗は待って再試行）
# ---------------------------------------------------------------
function Test-TransientError([string]$Message) {
    return ($Message -match '429|Too ?Many ?Requests|throttl|timed? ?out|temporar|Service ?Unavailable|Bad ?Gateway|Gateway ?Time|\b50[234]\b')
}

function Test-AlreadyMemberError([string]$Message) {
    return ($Message -match 'already exist|already a member')
}

function Invoke-TeamsCall {
    param(
        [Parameter(Mandatory = $true)][scriptblock]$Action,
        [object[]]$ArgumentList = @(),
        [string]$Label = ''
    )
    $retryWaits = @(5, 15, 30, 60)
    $retryCount = 0
    while ($true) {
        try {
            return (& $Action @ArgumentList)
        } catch {
            $retryMessage = $_.Exception.Message
            if ($retryCount -lt $retryWaits.Count -and (Test-TransientError $retryMessage)) {
                Write-Warn ('  {0}：混み合っているため {1} 秒待って再試行します（{2}/{3}）' -f $Label, $retryWaits[$retryCount], ($retryCount + 1), $retryWaits.Count)
                Start-Sleep -Seconds $retryWaits[$retryCount]
                $retryCount++
                continue
            }
            throw
        }
    }
}

function New-UserSet {
    param([object[]]$Users = @())
    $set = [System.Collections.Generic.HashSet[string]]::new([StringComparer]::OrdinalIgnoreCase)
    foreach ($user in @($Users)) {
        if ($null -ne $user -and ([string]$user).Trim() -ne '') { [void]$set.Add(([string]$user).Trim()) }
    }
    return , $set
}

function Get-TeamMemberList {
    $teamId = [string]$script:Team.GroupId
    return @(Invoke-TeamsCall -Label 'メンバーの取得' -ArgumentList @($teamId) -Action { param($g) Get-TeamUser -GroupId $g -ErrorAction Stop })
}

function Add-TeamMemberSafely([string]$Mail) {
    try {
        Invoke-TeamsCall -Label $Mail -ArgumentList @([string]$script:Team.GroupId, $Mail) -Action { param($g, $u) Add-TeamUser -GroupId $g -User $u -Role Member -ErrorAction Stop } | Out-Null
        return [pscustomobject]@{ Result = '追加'; Detail = '' }
    } catch {
        $message = $_.Exception.Message
        if (Test-AlreadyMemberError $message) { return [pscustomobject]@{ Result = '既にいる'; Detail = $message } }
        return [pscustomobject]@{ Result = '失敗'; Detail = $message }
    }
}

# -Role Member を付けると、チームから完全に外れる（-Role Owner は所有者からメンバーに下げるだけ）
function Remove-TeamMemberSafely([string]$User) {
    try {
        Invoke-TeamsCall -Label $User -ArgumentList @([string]$script:Team.GroupId, $User) -Action { param($g, $u) Remove-TeamUser -GroupId $g -User $u -Role Member -ErrorAction Stop } | Out-Null
        return [pscustomobject]@{ Result = '削除'; Detail = '' }
    } catch {
        return [pscustomobject]@{ Result = '失敗'; Detail = $_.Exception.Message }
    }
}

# ---------------------------------------------------------------
# 結果の表示・ログ
# ---------------------------------------------------------------
function New-ResultRow {
    param([string]$Operation, [string]$Mail, [string]$StudentId = '', [string]$Name = '', [string]$Result = '', [string]$Detail = '')
    return [pscustomobject]@{
        '日時' = (Get-Date).ToString('yyyy-MM-dd HH:mm:ss')
        '操作' = $Operation
        'チーム' = [string]$script:Team.DisplayName
        'メールアドレス' = $Mail
        '学籍番号' = $StudentId
        '氏名' = $Name
        '結果' = $Result
        '詳細' = $Detail
    }
}

function Write-OutcomeLine {
    param([int]$Index, [int]$Total, $Outcome, [string]$Mail, [string]$Name)
    $line = '  [{0}/{1}] {2}  {3}  {4}' -f $Index, $Total, $Outcome.Result, $Mail, $Name
    if ($Outcome.Result -eq '失敗') {
        Write-Err ($line + '  … ' + $Outcome.Detail)
    } elseif ($Outcome.Result -eq '既にいる') {
        Write-Note $line
    } else {
        Write-Ok $line
    }
}

function Write-ResultSummary {
    param($Results)
    $counts = [ordered]@{}
    foreach ($row in $Results) {
        $key = [string]$row.'結果'
        if (-not $counts.Contains($key)) { $counts[$key] = 0 }
        $counts[$key] = $counts[$key] + 1
    }
    Write-Section '結果'
    foreach ($key in $counts.Keys) { Write-Host ('  {0}: {1} 人' -f $key, $counts[$key]) }
    $failed = @($Results | Where-Object { $_.'結果' -eq '失敗' })
    if ($failed.Count -gt 0) {
        Write-Err ('  うまくいかなかった人（{0} 人）:' -f $failed.Count)
        foreach ($row in $failed) { Write-Err ('    - {0} {1} … {2}' -f $row.'メールアドレス', $row.'氏名', $row.'詳細') }
        Write-Warn '  アドレスが Microsoft 365 にない（入学前・卒業後など）か、チームを変更する権限がない可能性があります。'
    }
}

function Save-ResultLog {
    param($Results, [string]$Operation)
    if ($null -eq $Results -or $Results.Count -eq 0) { return }
    try {
        if (-not (Test-Path -LiteralPath $LogDir)) { New-Item -ItemType Directory -Path $LogDir -Force | Out-Null }
        $file = Join-Path $LogDir ('officer_team_{0}_{1}.csv' -f (Get-Date).ToString('yyyyMMdd_HHmmss'), $Operation)
        $encoding = 'UTF8'
        if ($PSVersionTable.PSVersion.Major -ge 6) { $encoding = 'utf8BOM' }
        $Results | Export-Csv -LiteralPath $file -NoTypeInformation -Encoding $encoding
        Write-Note ('結果を保存しました: ' + $file)
    } catch {
        Write-Warn ('結果のログを保存できませんでした: ' + $_.Exception.Message)
    }
}

function Show-PersonList {
    param($People)
    $limit = [Math]::Min($People.Count, $PreviewLimit)
    for ($i = 0; $i -lt $limit; $i++) {
        $person = $People[$i]
        Write-Host ('  {0,3}. {1}  {2}  {3}' -f ($i + 1), $person.Mail, $person.Name, ($person.Groups -join ' / '))
    }
    if ($People.Count -gt $limit) { Write-Host ('  ……ほか {0} 人' -f ($People.Count - $limit)) -ForegroundColor DarkGray }
}

# ---------------------------------------------------------------
# サインイン・チームの選択
# ---------------------------------------------------------------
function Initialize-TeamsModule {
    if (-not (Get-Module -ListAvailable -Name MicrosoftTeams)) {
        Write-Err 'MicrosoftTeams モジュールが入っていません。'
        Write-Host '  PowerShell で次を実行してから、もう一度起動してください:'
        Write-Host '    Install-Module MicrosoftTeams -Scope CurrentUser' -ForegroundColor White
        return $false
    }
    try {
        Import-Module MicrosoftTeams -ErrorAction Stop
        return $true
    } catch {
        Write-Err ('MicrosoftTeams モジュールを読み込めませんでした: ' + $_.Exception.Message)
        return $false
    }
}

function Get-ConnectionAccount($Connection) {
    try {
        foreach ($item in @($Connection)) {
            if ($null -eq $item) { continue }
            $account = $item.PSObject.Properties['Account']
            if ($null -eq $account -or $null -eq $account.Value) { continue }
            $id = $account.Value.PSObject.Properties['Id']
            if ($null -ne $id -and [string]$id.Value -ne '') { return [string]$id.Value }
            return [string]$account.Value
        }
    } catch {
    }
    return ''
}

function Connect-Teams {
    Write-Note 'Microsoft Teams にサインインします（サインインの画面が開きます）...'
    try {
        $connection = Connect-MicrosoftTeams -ErrorAction Stop
    } catch {
        Write-Err ('サインインできませんでした: ' + $_.Exception.Message)
        return $false
    }
    $script:Account = Get-ConnectionAccount $connection
    if ($script:Account -ne '') { Write-Ok ('サインインしました: ' + $script:Account) } else { Write-Ok 'サインインしました。' }
    return $true
}

# 所属チームの一覧から選ぶ。番号・チーム名の一部（絞り込み）・GroupId を受け付ける。やめたら ''
function Read-TeamChoice {
    $all = @()
    if ($script:Account -ne '') {
        Write-Note '所属しているチームを取得しています...'
        try {
            $all = @(Invoke-TeamsCall -Label 'チームの取得' -ArgumentList @($script:Account) -Action { param($u) Get-Team -User $u -ErrorAction Stop } | Sort-Object DisplayName)
        } catch {
            Write-Warn ('所属チームの一覧を取得できませんでした: ' + $_.Exception.Message)
        }
    }
    $shown = $all
    $limit = 40
    while ($true) {
        Write-Section '操作するチームを選んでください'
        $count = [Math]::Min($shown.Count, $limit)
        for ($i = 0; $i -lt $count; $i++) { Write-Host ('  {0,3}  {1}' -f ($i + 1), $shown[$i].DisplayName) }
        if ($shown.Count -gt $limit) { Write-Host ('  ……ほか {0} チーム（チーム名の一部を入力すると絞り込めます）' -f ($shown.Count - $limit)) -ForegroundColor DarkGray }
        if ($all.Count -eq 0) { Write-Host '  （チームの一覧がないため、GroupId を入力してください）' -ForegroundColor DarkGray }
        elseif ($shown.Count -eq 0) { Write-Warn '  該当するチームがありません。' }

        $answer = Read-Host '番号・チーム名の一部・GroupId のどれかを入力（空のまま Enter でやめる）'
        if ($null -eq $answer) { return '' }
        $raw = $answer.Trim()
        if ($raw -eq '') { return '' }
        $normalized = $raw.Normalize([Text.NormalizationForm]::FormKC)
        if ($normalized -match '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$') { return $normalized }
        $number = 0
        if ([int]::TryParse($normalized, [ref]$number)) {
            if ($number -ge 1 -and $number -le $count) { return [string]$shown[$number - 1].GroupId }
            Write-Warn '  一覧の番号を入力してください。'
            continue
        }
        $shown = @($all | Where-Object { ([string]$_.DisplayName).IndexOf($raw, [StringComparison]::OrdinalIgnoreCase) -ge 0 })
    }
}

function Select-TargetTeam {
    param([string]$Preferred = '')
    $candidate = $Preferred.Trim()
    while ($true) {
        if ($candidate -eq '') {
            $candidate = Read-TeamChoice
            if ($candidate -eq '') { return $false }
        }
        $team = $null
        try {
            $team = Invoke-TeamsCall -Label 'チームの確認' -ArgumentList @($candidate) -Action { param($g) Get-Team -GroupId $g -ErrorAction Stop }
        } catch {
            Write-Err ('チームを取得できませんでした（GroupId: ' + $candidate + '）: ' + $_.Exception.Message)
        }
        $team = @($team | Where-Object { $null -ne $_ }) | Select-Object -First 1
        if ($null -eq $team) {
            $candidate = ''
            continue
        }
        Write-Host ''
        Write-Host ('  チーム : ' + $team.DisplayName) -ForegroundColor White
        Write-Host ('  GroupId: ' + $team.GroupId) -ForegroundColor DarkGray
        if (Read-YesNo 'このチームを操作しますか？' $true) {
            $script:Team = $team
            return $true
        }
        $candidate = ''
    }
}

# ---------------------------------------------------------------
# メニューの各操作
# ---------------------------------------------------------------
function Invoke-AddFromCsv {
    param([string]$Path = '')
    if ($Path -eq '') {
        Write-Section 'CSV から追加'
        Write-Note 'CSV ファイルをこの画面にドラッグ＆ドロップして Enter を押してください。'
        Write-Host '（空のまま Enter でファイルを選ぶ画面を開きます。やめるときは 0）' -ForegroundColor DarkGray
        $answer = Read-Host 'CSV'
        if ($null -eq $answer -or $answer.Trim() -eq '0') { return }
        $Path = ConvertFrom-DroppedPath $answer
        if ($Path -eq '') {
            $Path = Select-CsvFileDialog
            if ($Path -eq '') { Write-Note '取り消しました。'; return }
        }
    }
    if (-not (Test-FilePath $Path)) {
        Write-Err ('ファイルが見つかりません: ' + $Path)
        return
    }
    try {
        $csv = Read-OfficerCsv -Path $Path
    } catch {
        Write-Err ('CSV を読み込めませんでした: ' + $_.Exception.Message)
        return
    }
    Write-Note 'チームの今のメンバーを確認しています...'
    try {
        $members = @(Get-TeamMemberList)
    } catch {
        Write-Err ('チームのメンバーを取得できませんでした: ' + $_.Exception.Message)
        return
    }
    $existing = New-UserSet @($members | ForEach-Object { [string]$_.User })
    $toAdd = @($csv.People | Where-Object { -not $existing.Contains($_.Mail) })
    $already = @($csv.People | Where-Object { $existing.Contains($_.Mail) })

    Write-Section 'CSV の内容'
    Write-Host ('  ファイル       : ' + (Split-Path -Leaf $csv.Path))
    if ($csv.Years.Count -gt 0) { Write-Host ('  年度           : ' + ($csv.Years -join '、')) }
    Write-Host ('  団体           : {0} 団体' -f $csv.GroupCount)
    Write-Host ('  幹部           : {0} 行（同じ人をまとめると {1} 人）' -f $csv.RowCount, $csv.People.Count)
    Write-Host ('  チームにいる人 : {0} 人（飛ばします）' -f $already.Count)
    Write-Host ('  追加する人     : {0} 人' -f $toAdd.Count) -ForegroundColor White
    if ($csv.Skipped.Count -gt 0) {
        Write-Warn ('  追加できない行 : {0} 行' -f $csv.Skipped.Count)
        foreach ($skip in $csv.Skipped) { Write-Warn ('    - {0} {1}  {2}  … {3}' -f $skip.StudentId, $skip.Name, $skip.Group, $skip.Reason) }
    }
    if ($toAdd.Count -eq 0) {
        Write-Ok '追加する人はいません（CSV の全員がチームにいます）。'
        return
    }
    Write-Section ('追加する人（{0} 人）' -f $toAdd.Count)
    Show-PersonList $toAdd
    Write-Host ''
    if (-not (Read-YesNo ('チーム「{0}」に {1} 人を追加しますか？' -f $script:Team.DisplayName, $toAdd.Count))) {
        Write-Note '追加しませんでした。'
        return
    }

    $results = New-Object System.Collections.Generic.List[object]
    $index = 0
    foreach ($person in $toAdd) {
        $index++
        Write-Progress -Activity 'チームに追加しています' -Status ('{0} / {1}  {2}' -f $index, $toAdd.Count, $person.Mail) -PercentComplete ([int](($index - 1) * 100 / $toAdd.Count))
        $outcome = Add-TeamMemberSafely $person.Mail
        $results.Add((New-ResultRow -Operation '追加' -Mail $person.Mail -StudentId $person.StudentId -Name $person.Name -Result $outcome.Result -Detail $outcome.Detail))
        Write-OutcomeLine -Index $index -Total $toAdd.Count -Outcome $outcome -Mail $person.Mail -Name $person.Name
    }
    Write-Progress -Activity 'チームに追加しています' -Completed
    Write-ResultSummary $results
    Save-ResultLog -Results $results -Operation 'add'
    Write-Host 'Teams のアプリに表示されるまで、しばらく時間がかかることがあります。' -ForegroundColor DarkGray
}

function Invoke-AddById {
    Write-Section '学籍番号を入力して追加'
    Write-Note '学籍番号（またはメールアドレス）を1人ずつ入力して Enter。空のまま Enter でメニューに戻ります。'
    try {
        $members = @(Get-TeamMemberList)
    } catch {
        Write-Err ('チームのメンバーを取得できませんでした: ' + $_.Exception.Message)
        return
    }
    $existing = New-UserSet @($members | ForEach-Object { [string]$_.User })
    $results = New-Object System.Collections.Generic.List[object]
    while ($true) {
        $answer = Read-Host '学籍番号'
        if ($null -eq $answer -or $answer.Trim() -eq '') { break }
        $mail = Resolve-StudentMail $answer
        if ($mail -eq '') {
            Write-Warn ('  学籍番号の形が規則に合わないため、アドレスを決められません: ' + $answer.Trim())
            continue
        }
        if ($existing.Contains($mail)) {
            Write-Note ('  ' + $mail + ' はチームにいます。')
            continue
        }
        $outcome = Add-TeamMemberSafely $mail
        $results.Add((New-ResultRow -Operation '追加' -Mail $mail -StudentId (Get-StudentIdFromMail $mail) -Result $outcome.Result -Detail $outcome.Detail))
        if ($outcome.Result -eq '失敗') {
            Write-Err ('  追加できませんでした: ' + $mail + ' … ' + $outcome.Detail)
        } else {
            [void]$existing.Add($mail)
            Write-Ok ('  追加しました: ' + $mail)
        }
    }
    Save-ResultLog -Results $results -Operation 'add-id'
}

function Invoke-RemoveById {
    Write-Section '学籍番号を入力して削除'
    Write-Note '学籍番号（またはメールアドレス）を1人ずつ入力して Enter。空のまま Enter でメニューに戻ります。'
    try {
        $members = @(Get-TeamMemberList)
    } catch {
        Write-Err ('チームのメンバーを取得できませんでした: ' + $_.Exception.Message)
        return
    }
    $byUser = @{}
    foreach ($member in $members) { $byUser[([string]$member.User).ToLowerInvariant()] = $member }
    $results = New-Object System.Collections.Generic.List[object]
    while ($true) {
        $answer = Read-Host '学籍番号'
        if ($null -eq $answer -or $answer.Trim() -eq '') { break }
        $mail = Resolve-StudentMail $answer
        if ($mail -eq '') {
            Write-Warn ('  学籍番号の形が規則に合わないため、アドレスを決められません: ' + $answer.Trim())
            continue
        }
        $member = $byUser[$mail]
        if ($null -eq $member) {
            Write-Note ('  ' + $mail + ' はチームにいません。')
            continue
        }
        if (([string]$member.Role) -eq 'owner') {
            Write-Warn ('  ' + $mail + ' はチームの所有者なので削除しません（所有者を外すときは Teams で操作してください）。')
            continue
        }
        if (-not (Read-YesNo ('  {0}（{1}）をチームから削除しますか？' -f $mail, $member.Name))) { continue }
        $outcome = Remove-TeamMemberSafely ([string]$member.User)
        $results.Add((New-ResultRow -Operation '削除' -Mail $mail -StudentId (Get-StudentIdFromMail $mail) -Name ([string]$member.Name) -Result $outcome.Result -Detail $outcome.Detail))
        if ($outcome.Result -eq '失敗') {
            Write-Err ('  削除できませんでした: ' + $mail + ' … ' + $outcome.Detail)
        } else {
            $byUser.Remove($mail)
            Write-Ok ('  削除しました: ' + $mail)
        }
    }
    Save-ResultLog -Results $results -Operation 'remove-id'
}

function Show-Members {
    Write-Section ('メンバー一覧（' + $script:Team.DisplayName + '）')
    try {
        $members = @(Get-TeamMemberList)
    } catch {
        Write-Err ('チームのメンバーを取得できませんでした: ' + $_.Exception.Message)
        return
    }
    $roleOrder = @{ 'owner' = 0; 'member' = 1; 'guest' = 2 }
    $roleLabel = @{ 'owner' = '所有者'; 'member' = 'メンバー'; 'guest' = 'ゲスト' }
    $sorted = @($members | Sort-Object @{ Expression = { $r = ([string]$_.Role).ToLowerInvariant(); if ($roleOrder.ContainsKey($r)) { $roleOrder[$r] } else { 3 } } }, @{ Expression = { [string]$_.User } })
    foreach ($member in $sorted) {
        $role = ([string]$member.Role).ToLowerInvariant()
        $label = [string]$member.Role
        if ($roleLabel.ContainsKey($role)) { $label = $roleLabel[$role] }
        Write-Host ('  [{0}] {1}  {2}' -f $label, $member.User, $member.Name)
    }
    $owners = @($members | Where-Object { [string]$_.Role -eq 'owner' }).Count
    $guests = @($members | Where-Object { [string]$_.Role -eq 'guest' }).Count
    Write-Host ('  合計 {0} 人（所有者 {1} 人・メンバー {2} 人・ゲスト {3} 人）' -f $members.Count, $owners, ($members.Count - $owners - $guests), $guests) -ForegroundColor White
}

function Invoke-RemoveAll {
    Write-Section '所有者以外を全員削除'
    Write-Note 'チームの今のメンバーを確認しています...'
    try {
        $members = @(Get-TeamMemberList)
    } catch {
        Write-Err ('チームのメンバーを取得できませんでした: ' + $_.Exception.Message)
        return
    }
    $keep = New-UserSet (@($KeepUsers) + @($script:Account))
    $owners = @($members | Where-Object { [string]$_.Role -eq 'owner' })
    $kept = @($members | Where-Object { [string]$_.Role -ne 'owner' -and $keep.Contains([string]$_.User) })
    $targets = @($members | Where-Object { [string]$_.Role -ne 'owner' -and -not $keep.Contains([string]$_.User) })
    $guestCount = @($targets | Where-Object { [string]$_.Role -eq 'guest' }).Count

    Write-Host ('  チーム         : ' + $script:Team.DisplayName)
    Write-Host ('  所有者（残す） : {0} 人' -f $owners.Count)
    foreach ($owner in $owners) { Write-Host ('    - {0}  {1}' -f $owner.User, $owner.Name) -ForegroundColor DarkGray }
    if ($kept.Count -gt 0) {
        Write-Host ('  残すアカウント : {0} 人' -f $kept.Count)
        foreach ($member in $kept) { Write-Host ('    - {0}  {1}' -f $member.User, $member.Name) -ForegroundColor DarkGray }
    }
    Write-Host ('  削除する人     : {0} 人（メンバー {1} 人・ゲスト {2} 人）' -f $targets.Count, ($targets.Count - $guestCount), $guestCount) -ForegroundColor White
    if ($targets.Count -eq 0) {
        Write-Ok '削除する人はいません。'
        return
    }
    Write-Section ('削除する人（{0} 人）' -f $targets.Count)
    $limit = [Math]::Min($targets.Count, $PreviewLimit)
    for ($i = 0; $i -lt $limit; $i++) {
        $member = $targets[$i]
        $suffix = ''
        if ([string]$member.Role -eq 'guest') { $suffix = '（ゲスト）' }
        Write-Host ('  {0,3}. {1}  {2}{3}' -f ($i + 1), $member.User, $member.Name, $suffix)
    }
    if ($targets.Count -gt $limit) { Write-Host ('  ……ほか {0} 人' -f ($targets.Count - $limit)) -ForegroundColor DarkGray }
    Write-Host ''
    Write-Warn ('チーム「{0}」から {1} 人を削除します。元に戻すには追加し直す必要があります。' -f $script:Team.DisplayName, $targets.Count)
    $confirm = Read-Host '実行するには DELETE と入力して Enter（ほかの入力でやめます）'
    # -ne は大文字・小文字を区別しないので、-cne で DELETE（大文字）だけを受け付ける
    if ($null -eq $confirm -or $confirm.Trim() -cne 'DELETE') {
        Write-Note '削除しませんでした。'
        return
    }

    $results = New-Object System.Collections.Generic.List[object]
    $index = 0
    foreach ($member in $targets) {
        $index++
        $user = [string]$member.User
        Write-Progress -Activity 'チームから削除しています' -Status ('{0} / {1}  {2}' -f $index, $targets.Count, $user) -PercentComplete ([int](($index - 1) * 100 / $targets.Count))
        $outcome = Remove-TeamMemberSafely $user
        $results.Add((New-ResultRow -Operation '全員削除' -Mail $user -Name ([string]$member.Name) -Result $outcome.Result -Detail $outcome.Detail))
        Write-OutcomeLine -Index $index -Total $targets.Count -Outcome $outcome -Mail $user -Name ([string]$member.Name)
    }
    Write-Progress -Activity 'チームから削除しています' -Completed
    Write-ResultSummary $results
    Save-ResultLog -Results $results -Operation 'clear'
}

# ---------------------------------------------------------------
# メニュー
# ---------------------------------------------------------------
function Show-Menu {
    Write-Host ''
    Write-Host '============================================================' -ForegroundColor DarkCyan
    Write-Host (' チーム: ' + $script:Team.DisplayName) -ForegroundColor White
    if ($script:Account -ne '') { Write-Host (' サインイン: ' + $script:Account) -ForegroundColor DarkGray }
    Write-Host '============================================================' -ForegroundColor DarkCyan
    Write-Host '  1  CSV から追加（CSV をこの画面にドラッグ＆ドロップしても始められます）'
    Write-Host '  2  学籍番号を入力して追加'
    Write-Host '  3  学籍番号を入力して削除'
    Write-Host '  4  メンバー一覧'
    Write-Host '  5  所有者以外を全員削除（年度替わり用）'
    Write-Host '  6  チームを選び直す'
    Write-Host '  0  終了'
    Write-Host '------------------------------------------------------------' -ForegroundColor DarkCyan
}

function Start-OfficerTeam {
    try { $Host.UI.RawUI.WindowTitle = '団体幹部チームの管理（Teams）' } catch { }
    Write-Host ''
    Write-Host ' 団体幹部チームの管理（Teams）' -ForegroundColor White
    Write-Host ' kintone管理サイト「幹部の抽出（Teams）」の CSV で、団体幹部用のチームに幹部を追加します。' -ForegroundColor DarkGray
    if (-not (Initialize-TeamsModule)) { Wait-BeforeExit; return }
    if (-not (Connect-Teams)) { Wait-BeforeExit; return }
    $preferred = $GroupId
    if ($preferred -eq '') { $preferred = $DefaultGroupId }
    if (-not (Select-TargetTeam -Preferred $preferred)) {
        Write-Note 'チームを選ばなかったので終了します。'
        Wait-BeforeExit
        return
    }
    if (@($ExtraPaths).Count -gt 0) {
        Write-Warn ('ドロップされたファイルのうち、最初の1つだけを読み込みます（ほかの {0} 個はメニューから1つずつ読み込んでください）。' -f @($ExtraPaths).Count)
    }
    if ($CsvPath -ne '') { Invoke-AddFromCsv -Path (ConvertFrom-DroppedPath $CsvPath) }

    while ($true) {
        Show-Menu
        $answer = Read-Host '番号を入力するか、CSV をドラッグ＆ドロップして Enter'
        if ($null -eq $answer) { break }
        $choice = $answer.Normalize([Text.NormalizationForm]::FormKC).Trim()
        if ($choice -eq '') { continue }
        if ($choice -in @('0', 'exit', 'q')) { break }
        if ($choice -eq '1') { Invoke-AddFromCsv -Path '' }
        elseif ($choice -eq '2') { Invoke-AddById }
        elseif ($choice -eq '3') { Invoke-RemoveById }
        elseif ($choice -eq '4') { Show-Members }
        elseif ($choice -eq '5') { Invoke-RemoveAll }
        elseif ($choice -eq '6') {
            if (-not (Select-TargetTeam -Preferred '')) { Write-Note 'チームは変えていません。' }
        } else {
            # 番号でなければ、ドラッグ＆ドロップされたファイルのパスとして扱う（全角の文字を含むパスがあるので正規化前の入力を使う）
            $path = ConvertFrom-DroppedPath $answer
            if (Test-FilePath $path) {
                Invoke-AddFromCsv -Path $path
            } elseif ($path -match '[\\/:]|\.csv$') {
                Write-Err ('ファイルが見つかりません: ' + $path)
                Write-Warn '  CSV は1つずつドラッグ＆ドロップしてください。'
            } else {
                Write-Warn '0〜6 の番号を入力するか、CSV をこの画面にドラッグ＆ドロップしてください。'
            }
        }
    }
    Write-Note '終了します。'
    try { Disconnect-MicrosoftTeams -ErrorAction SilentlyContinue | Out-Null } catch { }
}

# ドットソース（. .\officer_team.ps1）で読み込んだときは関数の定義だけにする（テスト用）
if ($MyInvocation.InvocationName -ne '.') {
    try {
        Start-OfficerTeam
    } catch {
        Write-Err ('予期しないエラーで止まりました: ' + $_.Exception.Message)
        Write-Host $_.ScriptStackTrace -ForegroundColor DarkGray
        Wait-BeforeExit
    }
}
