param([Parameter(Mandatory)][string]$Build)
$ErrorActionPreference='Stop'
$Build=(Resolve-Path $Build).Path
Set-Location $PSScriptRoot
$compiler="$env:WINDIR\Microsoft.NET\Framework64\v4.0.30319\csc.exe"
if(!(Test-Path "$Build/w/lib/net462/Microsoft.Web.WebView2.Core.dll")){
 Invoke-WebRequest 'https://api.nuget.org/v3-flatcontainer/microsoft.web.webview2/1.0.2903.40/microsoft.web.webview2.1.0.2903.40.nupkg' -OutFile "$Build/w.zip"
 Expand-Archive "$Build/w.zip" "$Build/w"
}
$lib="$Build/w/lib/net462"
$common=@('/nologo','/target:winexe','/platform:x64','/optimize+',"/win32icon:$PSScriptRoot/CloudDrop.ico")
& $compiler @common /r:System.Web.Extensions.dll /r:System.Security.dll "/r:$lib/Microsoft.Web.WebView2.Core.dll" "/r:$lib/Microsoft.Web.WebView2.WinForms.dll" "/out:$Build/CloudDrop.Client.exe" Client.cs
if($LASTEXITCODE){throw 'Client'}
$files=@("$Build/CloudDrop.Client.exe","$lib/Microsoft.Web.WebView2.Core.dll","$lib/Microsoft.Web.WebView2.WinForms.dll","$Build/w/runtimes/win-x64/native/WebView2Loader.dll","$Build/w/LICENSE.txt","$PSScriptRoot/desktop.js","$PSScriptRoot/../target/release/agent.exe")
$res=$files | ForEach-Object { "/resource:$_,$([IO.Path]::GetFileName($_))" }
& $compiler @common @res "/out:$Build/CloudDrop.exe" Launcher.cs
if($LASTEXITCODE){throw 'Launcher'}
