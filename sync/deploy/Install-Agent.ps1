[CmdletBinding(SupportsShouldProcess)]
param(
    [Parameter(Mandatory)][string]$Agent,
    [Parameter(Mandatory)][string]$Config
)

$ErrorActionPreference = 'Stop'
foreach ($file in @($Agent, $Config)) {
    if ($file -notmatch '^[A-Za-z]:[\\/]' -or $file.Contains('%') -or
        -not (Test-Path -LiteralPath $file -PathType Leaf)) {
        throw "Expected an existing absolute local file path without environment variables."
    }
}
$binary = Get-Item -LiteralPath $Agent
$settingsFile = Get-Item -LiteralPath $Config
if ($binary.Extension -ne '.exe' -or $settingsFile.Extension -ne '.json') {
    throw 'Expected an agent executable and a JSON configuration file.'
}
$account = [Security.Principal.WindowsIdentity]::GetCurrent()
$taskName = 'CloudDropSync-' + $account.User.Value
$principal = New-ScheduledTaskPrincipal -UserId $account.Name -LogonType Interactive -RunLevel Limited
$trigger = New-ScheduledTaskTrigger -AtLogOn -User $account.Name
$settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -StartWhenAvailable `
    -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 3 -RestartInterval (New-TimeSpan -Minutes 2) `
    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
$action = New-ScheduledTaskAction -Execute $binary.FullName -WorkingDirectory $binary.DirectoryName `
    -Argument ('--config "{0}" run' -f $settingsFile.FullName)
if ($PSCmdlet.ShouldProcess($taskName, "Register agent at logon for $($account.Name)")) {
    Register-ScheduledTask -TaskName $taskName -Description 'CloudDrop Sync' -Principal $principal `
        -Trigger $trigger -Settings $settings -Action $action
}
