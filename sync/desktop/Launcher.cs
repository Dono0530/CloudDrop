using System;
using System.IO;
using System.Diagnostics;
using System.Reflection;
using System.Windows.Forms;
class Launcher {
 [STAThread] static void Main(){
  try{
   var a=Assembly.GetExecutingAssembly();
   var dir=Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),"CloudDropDesktop","bin",a.ManifestModule.ModuleVersionId.ToString("N"));
   Directory.CreateDirectory(dir);
   foreach(string name in a.GetManifestResourceNames()){
    var file=Path.Combine(dir,name);
    if(File.Exists(file))continue;
    var tmp=file+".tmp-"+Guid.NewGuid().ToString("N");
    using(var s=a.GetManifestResourceStream(name))using(var output=File.Create(tmp))s.CopyTo(output);
    File.Move(tmp,file);
   }
   Process.Start(new ProcessStartInfo(Path.Combine(dir,"CloudDrop.Client.exe")){WorkingDirectory=dir,UseShellExecute=false});
  }catch(Exception e){MessageBox.Show(e.Message,"CloudDrop");}
 }
}
