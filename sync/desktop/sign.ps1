param([string]$Installer,[switch]$Initialize)
$ErrorActionPreference='Stop'
$keyName='CloudDrop.Windows.Update.v1'
$public="$PSScriptRoot\update-public.der"
if($Initialize -and ![Security.Cryptography.CngKey]::Exists($keyName)){
 if(Test-Path $public){throw 'La clé publique existe déjà. Utilisez le PC de signature.'}
 $options=[Security.Cryptography.CngKeyCreationParameters]::new()
 $options.ExportPolicy=[Security.Cryptography.CngExportPolicies]::None
 $options.KeyUsage=[Security.Cryptography.CngKeyUsages]::Signing
 $options.Parameters.Add([Security.Cryptography.CngProperty]::new('Length',[BitConverter]::GetBytes([int]3072),0))
 [Security.Cryptography.CngKey]::Create([Security.Cryptography.CngAlgorithm]::Rsa,$keyName,$options).Dispose()
}
$key=[Security.Cryptography.RSACng]::new([Security.Cryptography.CngKey]::Open($keyName))
$bytes=$key.ExportRSAPublicKey()
if($Initialize -and !(Test-Path $public)){[IO.File]::WriteAllBytes($public,$bytes)}
if([Convert]::ToBase64String($bytes) -ne [Convert]::ToBase64String([IO.File]::ReadAllBytes($public))){throw 'Mauvaise clé de signature'}
if(!$Initialize){
 $file=Get-Item -LiteralPath $Installer
 $version=(Get-Content "$PSScriptRoot\version.txt" -Raw).Trim()
 if($version -notmatch '^\d+\.\d+\.\d+$'){throw 'Version invalide'}
 $sha=(Get-FileHash $file.FullName).Hash.ToLowerInvariant()
 $message="CloudDrop-win64-v1|$version|$($file.Length)|$sha"
 $sig=$key.SignData([Text.Encoding]::ASCII.GetBytes($message),[Security.Cryptography.HashAlgorithmName]::SHA256,[Security.Cryptography.RSASignaturePadding]::Pkcs1)
 @{version=$version;size=$file.Length;sha256=$sha;signature=[Convert]::ToHexString($sig).ToLowerInvariant()} | ConvertTo-Json -Compress | Set-Content -Encoding utf8NoBOM "$($file.DirectoryName)\windows.json"
}
$key.Dispose()
