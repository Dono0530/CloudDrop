#ifndef Version
#error Version required
#endif
[Setup]
AppId={{E4429EF0-6803-4E15-9429-B61D18125A2D}
AppName=CloudDrop
AppVersion={#Version}
AppPublisher=CloudDrop
AppPublisherURL=https://clouddrop.dono0530.online
DefaultDirName={localappdata}\Programs\CloudDrop
PrivilegesRequired=lowest
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
DisableProgramGroupPage=yes
DisableDirPage=yes
WizardStyle=modern
SetupIconFile=CloudDrop.ico
UninstallDisplayIcon={app}\CloudDrop.exe
OutputBaseFilename=CloudDrop-Setup
Compression=lzma2
SolidCompression=yes
CloseApplications=yes
RestartApplications=no
VersionInfoVersion={#Version}.0
[Languages]
Name: "fr"; MessagesFile: "compiler:Languages\French.isl"
[Tasks]
Name: "desktopicon"; Description: "Créer un raccourci sur le Bureau"; Flags: unchecked
[Files]
Source: "..\target\release\agent.exe"; DestDir: "{app}"; DestName: "CloudDrop.exe"; Flags: ignoreversion
Source: "..\..\assets\vendor\bootstrap-icons\LICENSE.txt"; DestDir: "{app}"; DestName: "Bootstrap-Icons-LICENSE.txt"; Flags: ignoreversion
[Icons]
Name: "{userprograms}\CloudDrop"; Filename: "{app}\CloudDrop.exe"; WorkingDir: "{app}"
Name: "{userdesktop}\CloudDrop"; Filename: "{app}\CloudDrop.exe"; Tasks: desktopicon
[Registry]
Root: HKCU; Subkey: "Software\CloudDrop"; ValueType: string; ValueName: "InstallDir"; ValueData: "{app}"; Flags: uninsdeletevalue uninsdeletekeyifempty

[Run]
Filename: "{app}\CloudDrop.exe"; Description: "Ouvrir CloudDrop"; Flags: nowait postinstall skipifsilent
Filename: "{app}\CloudDrop.exe"; Parameters: "{code:LaunchArgs}"; Flags: nowait skipifnotsilent; Check: IsUpdate
[Code]
const
  RunPath = 'Software\Microsoft\Windows\CurrentVersion\Run';
procedure CurUninstallStepChanged(Step: TUninstallStep);
var
  Value: String;
begin
  if (Step = usUninstall) and RegQueryStringValue(HKCU, RunPath, 'CloudDrop', Value) then
    if CompareText(Value, '"' + ExpandConstant('{app}\CloudDrop.exe') + '" --background') = 0 then
      RegDeleteValue(HKCU, RunPath, 'CloudDrop');
end;
function OpenLock(Name: String; Access, Share, Security, Disposition, Flags, Template: LongWord): Integer;
  external 'CreateFileW@kernel32.dll stdcall';
function ReleaseLock(Handle: Integer): Boolean;
  external 'CloseHandle@kernel32.dll stdcall';
function PrepareToInstall(var NeedsRestart: Boolean): String;
var
  Lock: String;
  Handle: Integer;
begin
  Result := '';
  Lock := GetEnv('LOCALAPPDATA') + '\CloudDropNative\app.lock';
  if FileExists(Lock) then begin
    Handle := OpenLock(Lock, $80000000, 0, 0, 3, 0, 0);
    if Handle < 0 then
      Result := 'CloudDrop est ouvert. Cliquez avec le bouton droit sur le nuage près de l''horloge, choisissez « Quitter CloudDrop », puis réessayez.'
    else ReleaseLock(Handle);
  end;
end;
function LaunchArgs(Param: String): String;
begin
  Result := '';
  if ExpandConstant('{param:Hidden|0}') = '1' then Result := '--background';
end;
function IsUpdate: Boolean;
begin
  Result := ExpandConstant('{param:Update|0}') = '1';
end;
