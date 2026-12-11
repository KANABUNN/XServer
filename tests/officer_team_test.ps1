<#
  幹部チーム管理の ps1（tools/teams/officer_team.ps1）の確認。
  Teams のコマンド（Connect-MicrosoftTeams・Get-Team・Get-TeamUser・Add-TeamUser・Remove-TeamUser）と入力（Read-Host）は
  模擬に置き換えるので、実際のチームには接続しない。

    powershell -NoProfile -ExecutionPolicy Bypass -File tests\officer_team_test.ps1 [<kintone管理サイトでダウンロードした CSV>]

  このファイルも UTF-8（BOM 付き）で保存すること。
#>
param([string]$DownloadedCsv = '')

$testRoot = $PSScriptRoot
. (Join-Path (Split-Path -Parent $testRoot) 'tools\teams\officer_team.ps1')
# ↑ ドットソースでは関数の定義だけを読み込む（Set-StrictMode 2.0・ErrorActionPreference Stop もこのスクリプトにかかる）

try { [Console]::OutputEncoding = [System.Text.Encoding]::UTF8 } catch { }
$tmp = Join-Path ([System.IO.Path]::GetTempPath()) ('officer_team_test_' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $tmp | Out-Null
$LogDir = Join-Path $tmp 'logs'

$script:Passes = 0
$script:Failures = 0
function Assert-That {
    param([bool]$Condition, [string]$Label, $Detail = $null)
    if ($Condition) {
        $script:Passes++
        Microsoft.PowerShell.Utility\Write-Host ('  ok  - ' + $Label)
    } else {
        $script:Failures++
        $text = ''
        if ($null -ne $Detail) { $text = ' :: ' + (($Detail | ConvertTo-Json -Compress -Depth 5) -replace '\s+', ' ') }
        Microsoft.PowerShell.Utility\Write-Host ('  NG  - ' + $Label + $text) -ForegroundColor Red
    }
}
function Write-TestSection([string]$Title) { Microsoft.PowerShell.Utility\Write-Host ("`n# " + $Title) }

# ---- 模擬 ----
$script:Members = New-Object System.Collections.Generic.List[object]
$script:Calls = New-Object System.Collections.Generic.List[string]
$script:AddErrors = @{}
$script:Inputs = New-Object System.Collections.Generic.Queue[string]
$script:Out = New-Object System.Collections.Generic.List[string]

function Set-TeamMembers([object[]]$List) {
    $script:Members.Clear()
    foreach ($m in $List) { $script:Members.Add([pscustomobject]@{ User = $m[0]; Name = $m[1]; Role = $m[2] }) }
}
function Set-Inputs([string[]]$List) {
    $script:Inputs.Clear()
    foreach ($item in $List) { $script:Inputs.Enqueue($item) }
}
function Reset-Calls { $script:Calls.Clear(); $script:Out.Clear() }
function Get-CallList([string]$Prefix) { return @($script:Calls | Where-Object { $_.StartsWith($Prefix) }) }

function Read-Host {
    [CmdletBinding()]
    param([Parameter(Position = 0)][object]$Prompt = '')
    if ($script:Inputs.Count -eq 0) { throw ('入力が足りません（' + [string]$Prompt + '）') }
    $value = $script:Inputs.Dequeue()
    $script:Out.Add('> ' + [string]$Prompt + ' : ' + $value)
    return $value
}
function Write-Host {
    [CmdletBinding()]
    param([Parameter(Position = 0)][object]$Object = '', [object]$ForegroundColor = $null, [switch]$NoNewline)
    $script:Out.Add([string]$Object)
}
function Write-Progress { [CmdletBinding()] param([string]$Activity, [string]$Status, [int]$PercentComplete, [switch]$Completed) }
function Start-Sleep { [CmdletBinding()] param([int]$Seconds) $script:Calls.Add('Sleep ' + $Seconds) }
function Connect-MicrosoftTeams { [CmdletBinding()] param() $script:Calls.Add('Connect'); return [pscustomobject]@{ Account = [pscustomobject]@{ Id = 'admin@bene.fit.ac.jp'; Type = 'User' } } }
function Disconnect-MicrosoftTeams { [CmdletBinding()] param() $script:Calls.Add('Disconnect') }
function Get-Team {
    [CmdletBinding()]
    param([string]$GroupId = '', [string]$User = '')
    $teams = @([pscustomobject]@{ GroupId = '11111111-2222-3333-4444-555555555555'; DisplayName = '総合管理事務局' }, [pscustomobject]@{ GroupId = '99999999-8888-7777-6666-555555555555'; DisplayName = '団体幹部（2026）' })
    if ($GroupId -ne '') {
        $found = @($teams | Where-Object { $_.GroupId -eq $GroupId })
        if ($found.Count -eq 0) { throw 'Team not found' }
        return $found[0]
    }
    $script:Calls.Add('Get-Team -User ' + $User)
    return $teams
}
function Get-TeamUser {
    [CmdletBinding()]
    param([string]$GroupId, [string]$Role = '')
    $script:Calls.Add('Get-TeamUser')
    return @($script:Members | ForEach-Object { [pscustomobject]@{ UserId = [guid]::NewGuid().ToString(); User = $_.User; Name = $_.Name; Role = $_.Role } })
}
function Add-TeamUser {
    [CmdletBinding()]
    param([string]$GroupId, [string]$User, [string]$Role = '')
    $script:Calls.Add('Add-TeamUser ' + $User + ' ' + $Role)
    if ($script:AddErrors.ContainsKey($User)) { throw $script:AddErrors[$User] }
    $script:Members.Add([pscustomobject]@{ User = $User; Name = $User; Role = 'member' })
}
function Remove-TeamUser {
    [CmdletBinding()]
    param([string]$GroupId, [string]$User, [string]$Role = '')
    $script:Calls.Add('Remove-TeamUser ' + $User + ' ' + $Role)
    $target = @($script:Members | Where-Object { $_.User -eq $User })
    if ($target.Count -eq 0) { throw 'User not found in team' }
    [void]$script:Members.Remove($target[0])
}
function Initialize-TeamsModule { return $true }

$officerTeam = [pscustomobject]@{ GroupId = '99999999-8888-7777-6666-555555555555'; DisplayName = '団体幹部（2026）' }
$utf8Bom = New-Object System.Text.UTF8Encoding $true
$header = '学籍番号,メールアドレス,氏名,役職,団体識別記号,団体名,年度,版,受理日時'
function New-TestCsv([string]$Name, [string[]]$Lines, [System.Text.Encoding]$Encoding) {
    $path = Join-Path $tmp $Name
    [System.IO.File]::WriteAllText($path, (($Lines -join "`r`n") + "`r`n"), $Encoding)
    return $path
}

# ==================================================================
Write-TestSection 'ドラッグ＆ドロップされたパス'
Assert-That ((ConvertFrom-DroppedPath '"C:\Users\fit\Downloads\officers 2026.csv"') -eq 'C:\Users\fit\Downloads\officers 2026.csv') 'cmd の画面（" で囲む）'
Assert-That ((ConvertFrom-DroppedPath "'C:\Users\fit\Downloads\officers 2026.csv'") -eq 'C:\Users\fit\Downloads\officers 2026.csv') 'PowerShell 系の端末（'' で囲む）'
Assert-That ((ConvertFrom-DroppedPath "& 'C:\Users\fit\Downloads\officers 2026.csv'") -eq 'C:\Users\fit\Downloads\officers 2026.csv') 'Windows Terminal の PowerShell（& を付ける）'
Assert-That ((ConvertFrom-DroppedPath "'C:\Users\fit\it''s\a.csv'") -eq "C:\Users\fit\it's\a.csv") '単一引用符の中の '''' は '' に戻す'
Assert-That ((ConvertFrom-DroppedPath '  C:\data\officers.csv  ') -eq 'C:\data\officers.csv') '空白のないパスはそのまま（前後の空白は除く）'
Assert-That ((ConvertFrom-DroppedPath '') -eq '' -and (ConvertFrom-DroppedPath $null) -eq '') '空の入力は空'

# ==================================================================
Write-TestSection '学籍番号 → アドレス（kintone管理サイトと同じ規則）'
# ハッシュのキーは大文字・小文字を区別しないので、組の配列で並べる
$cases = @(
    @('23F1001', 's23f1001@bene.fit.ac.jp'),
    @('２３ｆ１００１', 's23f1001@bene.fit.ac.jp'),
    @(' 23-F 1001 ', 's23f1001@bene.fit.ac.jp'),
    @('2381001', 's2381001@bene.fit.ac.jp'),
    @('23510010', 's23510010@bene.fit.ac.jp'),
    @('235100100', ''),
    @('2351001', 's2351001@bene.fit.ac.jp'),
    @('BM23001', 'mbm23001@bene.fit.ac.jp'),
    @('bm23001', 'mbm23001@bene.fit.ac.jp'),
    @('MD12345', 'mmd12345@bene.fit.ac.jp'),
    @('s23f1001', 's23f1001@bene.fit.ac.jp'),
    @('mbm23001', 'mbm23001@bene.fit.ac.jp'),
    @('sbm23001', ''),
    @('m23f1001', ''),
    @('S23F1001@BENE.FIT.AC.JP', 's23f1001@bene.fit.ac.jp'),
    @('taro@gmail.com', ''),
    @('T12345', ''),
    @('23Z1001', ''),
    @('', '')
)
foreach ($case in $cases) {
    $actual = Resolve-StudentMail $case[0]
    Assert-That ($actual -ceq $case[1]) ('「' + $case[0] + '」→「' + $case[1] + '」') $actual
}

# ==================================================================
Write-TestSection 'CSV の読み込み'
$siteLines = @(
    $header,
    'BM23001,mbm23001@bene.fit.ac.jp,福岡 太郎,部長・主将,CA056,福工大謎解きサークル,2026,2,2026-12-03 10:00:00',
    '23F1001,s23f1001@bene.fit.ac.jp,工大 花子,会計長、総務,CA056,福工大謎解きサークル,2026,2,2026-12-03 10:00:00',
    'T12345,,天神 三郎,副部長・副主将,CA056,福工大謎解きサークル,2026,2,2026-12-03 10:00:00',
    '23F1001,S23F1001@bene.fit.ac.jp,工大 花子,総務,CA200,書道部,2026,1,2026-12-04 11:00:00',
    "'-1,'@x.example,'=危ない,マネージャー,CA200,書道部,2026,1,2026-12-04 11:00:00",
    '24E1005,taro@gmail.com,香椎 七子,部長・主将,CA200,書道部,2026,1,2026-12-04 11:00:00',
    '"25K1001","s25k1001@bene.fit.ac.jp","箱崎, ""九郎""",部長・主将,OR001,学生自治会,2026,1,2026-12-05 09:00:00',
    ',,,,,,,,'
)
$utf8Path = New-TestCsv 'site_utf8.csv' $siteLines $utf8Bom
$csv = Read-OfficerCsv -Path $utf8Path
Assert-That ($csv.RowCount -eq 7 -and $csv.GroupCount -eq 3 -and (@($csv.Years) -join ',') -eq '2026') '行数・団体数・年度（空の行は数えない）' @($csv.RowCount, $csv.GroupCount)
Assert-That ((@($csv.People | ForEach-Object { $_.Mail }) -join ',') -eq 'mbm23001@bene.fit.ac.jp,s23f1001@bene.fit.ac.jp,s25k1001@bene.fit.ac.jp') '追加する人は大学のアドレスの3人（同じ人は1人にまとめ、大文字は小文字に直す）' @($csv.People | ForEach-Object { $_.Mail })
$hanako = @($csv.People | Where-Object { $_.Mail -eq 's23f1001@bene.fit.ac.jp' })[0]
Assert-That ($hanako.Groups.Count -eq 2 -and $hanako.Groups[0] -eq 'CA056 福工大謎解きサークル（会計長、総務）' -and $hanako.Groups[1] -eq 'CA200 書道部（総務）') '2団体の幹部を兼ねる人は、団体と役職を並べる' @($hanako.Groups)
$kuro = @($csv.People | Where-Object { $_.Mail -eq 's25k1001@bene.fit.ac.jp' })[0]
Assert-That ($kuro.Name -eq '箱崎, "九郎"') '引用符で囲んだセル（カンマ・引用符を含む）を読む' $kuro.Name
$reasons = @($csv.Skipped | ForEach-Object { $_.StudentId + ':' + $_.Reason })
Assert-That ($csv.Skipped.Count -eq 3) '追加しない行は3行' $reasons
Assert-That ((@($csv.Skipped | ForEach-Object { $_.StudentId }) -join ',') -eq 'T12345,-1,24E1005') 'アドレスが空・大学のアドレスでない行は飛ばす（サイトが付けた先頭の '' は外す）' $reasons
Assert-That ($csv.Skipped[0].Reason -like '*アドレスを決められません*' -and $csv.Skipped[2].Reason -like '*taro@gmail.com*') '飛ばす理由を出す' $reasons

$sjisPath = New-TestCsv 'excel_sjis.csv' $siteLines ([System.Text.Encoding]::GetEncoding(932))
$sjis = Read-OfficerCsv -Path $sjisPath
Assert-That ((@($sjis.People | ForEach-Object { $_.Mail }) -join ',') -eq (@($csv.People | ForEach-Object { $_.Mail }) -join ',') -and $sjis.People[0].Name -eq '福岡 太郎') 'Excel で上書き保存した Shift_JIS の CSV も読める' @($sjis.People | ForEach-Object { $_.Name })
$lfPath = Join-Path $tmp 'lf.csv'
[System.IO.File]::WriteAllText($lfPath, (($siteLines -join "`n") + "`n"), (New-Object System.Text.UTF8Encoding $false))
Assert-That ((Read-OfficerCsv -Path $lfPath).People.Count -eq 3) 'BOM なし・LF の CSV も読める'
$wrongPath = New-TestCsv 'wrong.csv' @('name,mail', 'a,b') $utf8Bom
$message = ''
try { Read-OfficerCsv -Path $wrongPath | Out-Null } catch { $message = $_.Exception.Message }
Assert-That ($message -like '*「学籍番号」「メールアドレス」の列がありません*') '見出しが違う CSV は理由を出して読まない' $message

if ($DownloadedCsv -ne '') {
    $downloaded = Read-OfficerCsv -Path $DownloadedCsv
    Assert-That ($downloaded.People.Count -ge 1 -and @($downloaded.People | Where-Object { -not (Test-UniversityMail $_.Mail) }).Count -eq 0) ('kintone管理サイトでダウンロードした CSV を読める（追加 ' + $downloaded.People.Count + ' 人・飛ばす ' + $downloaded.Skipped.Count + ' 行）') @($downloaded.People | ForEach-Object { $_.Mail })
}

# ==================================================================
Write-TestSection '混雑時の再試行'
Reset-Calls
$script:Attempts = 0
$result = Invoke-TeamsCall -Label 'テスト' -Action { $script:Attempts++; if ($script:Attempts -lt 3) { throw 'Response status code does not indicate success: 429 (Too Many Requests).' }; 'done' }
Assert-That ($result -eq 'done' -and $script:Attempts -eq 3 -and (@(Get-CallList 'Sleep') -join ',') -eq 'Sleep 5,Sleep 15') '429 は待って再試行し、成功すれば結果を返す' @($script:Calls)
Reset-Calls
$script:Attempts = 0
$message = ''
try { Invoke-TeamsCall -Label 'テスト' -Action { $script:Attempts++; throw 'User not found' } | Out-Null } catch { $message = $_.Exception.Message }
Assert-That ($message -eq 'User not found' -and $script:Attempts -eq 1 -and @(Get-CallList 'Sleep').Count -eq 0) '一時的でない失敗は再試行しない' @($script:Attempts, $message)
Reset-Calls
$script:Attempts = 0
try { Invoke-TeamsCall -Label 'テスト' -Action { $script:Attempts++; throw '503 Service Unavailable' } | Out-Null } catch { $message = $_.Exception.Message }
Assert-That ($script:Attempts -eq 5 -and (@(Get-CallList 'Sleep') -join ',') -eq 'Sleep 5,Sleep 15,Sleep 30,Sleep 60') '再試行は4回まで（だめならエラー）' @($script:Calls)

# ==================================================================
Write-TestSection 'CSV から追加'
$Team = $officerTeam
$Account = 'admin@bene.fit.ac.jp'
Set-TeamMembers @(, @('admin@bene.fit.ac.jp', '管理者', 'owner'))
$script:Members.Add([pscustomobject]@{ User = 'S23F1001@bene.fit.ac.jp'; Name = '工大 花子'; Role = 'member' })
Reset-Calls
Set-Inputs @('n')
Invoke-AddFromCsv -Path $utf8Path
Assert-That (@(Get-CallList 'Add-TeamUser').Count -eq 0 -and ($script:Out -join "`n") -like '*追加する人     : 2 人*' -and ($script:Out -join "`n") -like '*チームにいる人 : 1 人*') 'n と答えると追加しない（チームにいる人は大文字・小文字を区別せずに数える）' @($script:Out)

Reset-Calls
$script:AddErrors = @{ 's25k1001@bene.fit.ac.jp' = 'Resource s25k1001@bene.fit.ac.jp does not exist or one of its queried reference-property objects are not present.' }
Set-Inputs @('y')
Invoke-AddFromCsv -Path $utf8Path
Assert-That ((@(Get-CallList 'Add-TeamUser') -join ',') -eq 'Add-TeamUser mbm23001@bene.fit.ac.jp Member,Add-TeamUser s25k1001@bene.fit.ac.jp Member') 'y と答えると、チームにいない人だけをメンバーとして追加する' @(Get-CallList 'Add-TeamUser')
$all = $script:Out -join "`n"
Assert-That ($all -like '*追加: 1 人*' -and $all -like '*失敗: 1 人*' -and $all -like '*s25k1001@bene.fit.ac.jp*does not exist*') '失敗した人は理由を出して、ほかの人は続ける' @($script:Out)
$logs = @(Get-ChildItem -LiteralPath $LogDir -Filter 'officer_team_*_add.csv')
Assert-That ($logs.Count -eq 1) '結果を logs に CSV で残す' @($logs | ForEach-Object { $_.Name })
if ($logs.Count -ge 1) {
    $log = @(Import-Csv -LiteralPath $logs[0].FullName -Encoding UTF8)
    Assert-That ($log.Count -eq 2 -and $log[0].'結果' -eq '追加' -and $log[0].'学籍番号' -eq 'BM23001' -and $log[1].'結果' -eq '失敗' -and $log[0].'チーム' -eq '団体幹部（2026）') 'ログに操作・チーム・アドレス・学籍番号・結果を残す' $log
}

Reset-Calls
$script:AddErrors = @{ 's25k1001@bene.fit.ac.jp' = 'One or more added object references already exist for the following modified properties: members.' }
Set-Inputs @('y')
Invoke-AddFromCsv -Path $utf8Path
Assert-That (($script:Out -join "`n") -like '*既にいる: 1 人*' -and ($script:Out -join "`n") -notlike '*失敗:*') '追加の直前にほかの人が追加していた（already exist）は失敗にしない' @($script:Out)
$script:AddErrors = @{}

Reset-Calls
Set-Inputs @('y')
Set-TeamMembers @(@('admin@bene.fit.ac.jp', '管理者', 'owner'), @('mbm23001@bene.fit.ac.jp', '福岡 太郎', 'member'), @('s23f1001@bene.fit.ac.jp', '工大 花子', 'member'), @('s25k1001@bene.fit.ac.jp', '箱崎 九郎', 'member'))
Invoke-AddFromCsv -Path $utf8Path
Assert-That (@(Get-CallList 'Add-TeamUser').Count -eq 0 -and ($script:Out -join "`n") -like '*追加する人はいません*' -and $script:Inputs.Count -eq 1) '全員がチームにいれば、確認せずに終わる'

Reset-Calls
Set-Inputs @('0')
Invoke-AddFromCsv -Path ''
Assert-That (@(Get-CallList 'Get-TeamUser').Count -eq 0 -and $script:Inputs.Count -eq 0) 'メニューの 1 で 0 を入力するとやめる'
Reset-Calls
Set-Inputs @(('"' + (Join-Path $tmp 'ない ファイル.csv') + '"'))
Invoke-AddFromCsv -Path ''
Assert-That (($script:Out -join "`n") -like '*ファイルが見つかりません*ない ファイル.csv*' -and @(Get-CallList 'Get-TeamUser').Count -eq 0) 'ないファイルは知らせて、チームには触らない' @($script:Out)

# ==================================================================
Write-TestSection '学籍番号を入力して追加・削除'
Set-TeamMembers @(@('admin@bene.fit.ac.jp', '管理者', 'owner'), @('mbm23001@bene.fit.ac.jp', '福岡 太郎', 'owner'), @('s23f1001@bene.fit.ac.jp', '工大 花子', 'member'))
Reset-Calls
Set-Inputs @('２４ｅ１００５', 'T12345', '23F1001', '')
Invoke-AddById
Assert-That ((@(Get-CallList 'Add-TeamUser') -join ',') -eq 'Add-TeamUser s24e1005@bene.fit.ac.jp Member' -and ($script:Out -join "`n") -like '*アドレスを決められません: T12345*' -and ($script:Out -join "`n") -like '*s23f1001@bene.fit.ac.jp はチームにいます*') '学籍番号（全角可）から追加し、規則に合わない番号・チームにいる人は追加しない' @($script:Out)
Reset-Calls
Set-Inputs @('s23f1001', 'n', 'BM23001', '23F1001', 'y', '24A9999', '')
Invoke-RemoveById
Assert-That ((@(Get-CallList 'Remove-TeamUser') -join ',') -eq 'Remove-TeamUser s23f1001@bene.fit.ac.jp Member') '1人ずつ確認して削除し、所有者・いない人は削除しない' @(Get-CallList 'Remove-TeamUser')
$all = $script:Out -join "`n"
Assert-That ($all -like '*mbm23001@bene.fit.ac.jp はチームの所有者なので削除しません*' -and $all -like '*s24a9999@bene.fit.ac.jp はチームにいません*') '所有者・いない人はその旨を出す' @($script:Out)

# ==================================================================
Write-TestSection '所有者以外を全員削除'
$KeepUsers = @('Sogokanri@bene.fit.ac.jp')
$Account = 'staff@bene.fit.ac.jp'
$clearMembers = @(
    @('admin@bene.fit.ac.jp', '管理者', 'owner'),
    @('teacher@bene.fit.ac.jp', '顧問', 'owner'),
    @('staff@bene.fit.ac.jp', '事務局（サインイン中）', 'member'),
    @('sogokanri@bene.fit.ac.jp', '総合管理', 'member'),
    @('mbm23001@bene.fit.ac.jp', '福岡 太郎', 'member'),
    @('s23f1001@bene.fit.ac.jp', '工大 花子', 'member'),
    @('s2381001@bene.fit.ac.jp', '博多 次郎', 'member'),
    @('guest_example.com#EXT#@fit.onmicrosoft.com', 'ゲスト', 'guest')
)
Set-TeamMembers $clearMembers
Reset-Calls
Set-Inputs @('delete')
Invoke-RemoveAll
$all = $script:Out -join "`n"
Assert-That (@(Get-CallList 'Remove-TeamUser').Count -eq 0 -and $all -like '*削除する人     : 4 人（メンバー 3 人・ゲスト 1 人）*') 'DELETE（大文字）以外の入力では削除しない（人数と内訳を先に出す）' @($script:Out)
Reset-Calls
Set-Inputs @('DELETE')
Invoke-RemoveAll
Assert-That ((@(Get-CallList 'Remove-TeamUser') -join ',') -eq 'Remove-TeamUser mbm23001@bene.fit.ac.jp Member,Remove-TeamUser s23f1001@bene.fit.ac.jp Member,Remove-TeamUser s2381001@bene.fit.ac.jp Member,Remove-TeamUser guest_example.com#EXT#@fit.onmicrosoft.com Member') 'DELETE で、メンバーとゲストを削除する' @(Get-CallList 'Remove-TeamUser')
Assert-That ((@($script:Members | ForEach-Object { $_.User }) -join ',') -eq 'admin@bene.fit.ac.jp,teacher@bene.fit.ac.jp,staff@bene.fit.ac.jp,sogokanri@bene.fit.ac.jp') '所有者・サインイン中の自分・残すアカウント（大文字・小文字を区別しない）は残る' @($script:Members | ForEach-Object { $_.User })
Assert-That (@(Get-ChildItem -LiteralPath $LogDir -Filter 'officer_team_*_clear.csv').Count -eq 1) '削除の結果も logs に残す'
Reset-Calls
Set-Inputs @()
Invoke-RemoveAll
Assert-That (($script:Out -join "`n") -like '*削除する人はいません*' -and @(Get-CallList 'Remove-TeamUser').Count -eq 0) '削除する人がいなければ、確認せずに終わる'
$KeepUsers = @()

# ==================================================================
Write-TestSection '起動からメニュー（サインイン → チームを選ぶ → CSV をドロップ → 一覧 → 終了）'
$Team = $null
$Account = ''
$GroupId = ''
$DefaultGroupId = ''
$CsvPath = ''
$ExtraPaths = @()
Set-TeamMembers @(, @('admin@bene.fit.ac.jp', '管理者', 'owner'))
Reset-Calls
Set-Inputs @('幹部', '1', 'y', ('& ''' + $utf8Path + ''''), 'y', '4', '９', '0')
Start-OfficerTeam
$all = $script:Out -join "`n"
Assert-That ($script:Inputs.Count -eq 0 -and $script:Calls[0] -eq 'Connect' -and @(Get-CallList 'Get-Team -User admin@bene.fit.ac.jp').Count -eq 1) 'サインインして、サインインしたアカウントのチームを一覧する' @($script:Calls)
Assert-That ($null -ne $Team -and $Team.DisplayName -eq '団体幹部（2026）') 'チーム名の一部で絞り込んで番号で選ぶ' $Team
Assert-That (@(Get-CallList 'Add-TeamUser').Count -eq 3) 'メニューの画面に CSV をドロップすると読み込んで追加する' @(Get-CallList 'Add-TeamUser')
Assert-That ($all.Contains('[メンバー] s23f1001@bene.fit.ac.jp') -and $all -like '*合計 4 人（所有者 1 人・メンバー 3 人・ゲスト 0 人）*') '4 でメンバー一覧を出す' @($script:Out)
Assert-That ($all -like '*0〜6 の番号を入力するか*' -and $script:Calls[$script:Calls.Count - 1] -eq 'Disconnect') 'メニューにない番号は知らせ、0 でサインアウトして終わる' @($script:Calls)

Set-TeamMembers @(, @('admin@bene.fit.ac.jp', '管理者', 'owner'))
Reset-Calls
$GroupId = '99999999-8888-7777-6666-555555555555'
$CsvPath = '"' + $utf8Path + '"'
$ExtraPaths = @('C:\other.csv')
Set-Inputs @('y', 'y', '0')
Start-OfficerTeam
$all = $script:Out -join "`n"
Assert-That (@(Get-CallList 'Get-Team -User').Count -eq 0 -and @(Get-CallList 'Add-TeamUser').Count -eq 3) 'cmd に CSV をドロップして起動すると、GroupId のチームを確かめてすぐ読み込む' @($script:Calls)
Assert-That ($all -like '*最初の1つだけを読み込みます*') '複数のファイルをドロップしたら、最初の1つだけを使うと知らせる' @($script:Out)

Reset-Calls
$GroupId = ''
$CsvPath = ''
$ExtraPaths = @()
Set-Inputs @('', '')
Start-OfficerTeam
Assert-That (($script:Out -join "`n") -like '*チームを選ばなかったので終了します*' -and @(Get-CallList 'Add-TeamUser').Count -eq 0) 'チームを選ばなければ何もせずに終わる' @($script:Out)

Remove-Item -LiteralPath $tmp -Recurse -Force
Microsoft.PowerShell.Utility\Write-Host ("`n" + $script:Passes + ' passed, ' + $script:Failures + ' failed')
if ($script:Failures -gt 0) { exit 1 }
exit 0
