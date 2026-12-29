fn main() {
    if std::env::var("CARGO_CFG_TARGET_OS").as_deref() != Ok("windows")
        || std::env::var_os("CARGO_FEATURE_NATIVE").is_none()
    {
        return;
    }
    for name in ["CloudDrop.ico", "version.txt"] {
        println!("cargo:rerun-if-changed=../desktop/{name}");
    }
    let version = std::fs::read_to_string("../desktop/version.txt").unwrap();
    let version = version.trim();
    println!("cargo:rustc-env=CLOUDDROP_VERSION={version}");
    let out = std::path::PathBuf::from(std::env::var_os("OUT_DIR").unwrap());
    let source = out.join("cloud.rc");
    let icon = std::fs::canonicalize("../desktop/CloudDrop.ico")
        .unwrap()
        .display()
        .to_string()
        .replace("\\\\?\\", "")
        .replace('\\', "/");
    let fields = version.replace('.', ",");
    std::fs::write(
        &source,
        format!(
            r#"
1 ICON "{icon}"
1 VERSIONINFO
FILEVERSION {fields},0
PRODUCTVERSION {fields},0
FILEOS 0x40004
FILETYPE 1
BEGIN
 BLOCK "StringFileInfo"
 BEGIN
  BLOCK "040904B0"
  BEGIN
   VALUE "CompanyName", "CloudDrop"
   VALUE "FileDescription", "CloudDrop"
   VALUE "FileVersion", "{version}"
   VALUE "ProductName", "CloudDrop"
   VALUE "ProductVersion", "{version}"
   VALUE "OriginalFilename", "CloudDrop.exe"
  END
 END
 BLOCK "VarFileInfo"
 BEGIN
  VALUE "Translation", 0x0409, 1200
 END
END
"#
        ),
    )
    .unwrap();
    let msvc = std::env::var("CARGO_CFG_TARGET_ENV").unwrap() == "msvc";
    let res = out.join(if msvc { "cloud.res" } else { "cloud.o" });
    let mut cmd = std::process::Command::new(if msvc { "rc.exe" } else { "windres" });
    if msvc {
        cmd.arg("/fo").arg(&res).arg(source);
    } else {
        cmd.arg("-i")
            .arg(source)
            .args(["-O", "coff", "-o"])
            .arg(&res);
    }
    assert!(cmd.status().unwrap().success());
    println!("cargo:rustc-link-arg={}", res.display());
}
