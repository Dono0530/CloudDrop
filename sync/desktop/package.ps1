param(
 [Parameter(Mandatory)][string]$ISCC,
 [Parameter(Mandatory)][string]$OutputDirectory
)
$ErrorActionPreference='Stop'
$compiler=(Resolve-Path $ISCC).Path
$out=(New-Item -ItemType Directory -Force $OutputDirectory).FullName
Push-Location "$PSScriptRoot\.."
try{
 $version=(Get-Content desktop/version.txt -Raw).Trim()
 if($version -notmatch '^\d+\.\d+\.\d+$'){throw 'Version invalide'}
 cargo build --locked --release -p agent --features native
 if($LASTEXITCODE){throw 'Compilation impossible'}
 if((Get-Item target/release/agent.exe).VersionInfo.ProductVersion -ne $version){throw 'Version du binaire incorrecte'}
 & $compiler "/O$out" "/DVersion=$version" desktop/CloudDrop.iss
 if($LASTEXITCODE){throw 'Échec Inno Setup'}
 & ./desktop/sign.ps1 -Installer "$out\CloudDrop-Setup.exe"
 $env:CLOUDDROP_MANIFEST="$out\windows.json"
 cargo test --release --locked -p agent --features native signed_release -- --ignored
 if($LASTEXITCODE){throw 'Signature invalide'}
}finally{Pop-Location}
