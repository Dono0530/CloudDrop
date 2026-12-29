using System;
using System.IO;
using System.Linq;
using System.Drawing;
using System.Windows.Forms;
using System.Collections.Generic;
using System.Diagnostics;
using System.Security.Cryptography;
using System.Text;
using System.Web.Script.Serialization;
using Microsoft.Web.WebView2.WinForms;
using Microsoft.Web.WebView2.Core;

public class Settings {
 public long device;
 public string secret;
 public bool paused;
 public List<Map> folders=new List<Map>();
}
public class Map {public long group_id; public string root;}
public class Msg {public string op,token,message; public long device,group; public long[] devices;}
public class Client:Form {
 new const string Site="https://clouddrop.dono0530.online";
 const string Sync=Site+"/synchronisation";
 static string home=Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),"CloudDropDesktop");
 static string settings=Path.Combine(home,"settings.json");
 WebView2 web=new WebView2();
 NotifyIcon tray=new NotifyIcon();
 StatusStrip bar=new StatusStrip();
 ToolStripStatusLabel state=new ToolStripStatusLabel();
 JavaScriptSerializer json=new JavaScriptSerializer();
 Settings data=new Settings();
 Process engine;
 bool quitting,connected,welcomed;
 string pending;
 long requested;
 string script;
 public Client(){
  Text="CloudDrop"; Icon=Icon.ExtractAssociatedIcon(Application.ExecutablePath);
  StartPosition=FormStartPosition.CenterScreen; Size=new Size(1190,810);MinimumSize=new Size(740,540);
  web.Dock=DockStyle.Fill;Controls.Add(web);
  bar.BackColor=Color.FromArgb(19,31,53);bar.ForeColor=Color.White;bar.SizingGrip=false;
  state.Spring=true;state.TextAlign=ContentAlignment.MiddleLeft;state.Text="Connexion à CloudDrop…";bar.Items.Add(state);
  var sync=new ToolStripStatusLabel("Synchronisation  ↗");sync.IsLink=true;sync.LinkColor=Color.LightSkyBlue;
  sync.Click+=(s,e)=>web.Source=new Uri(Sync);bar.Items.Add(sync);Controls.Add(bar);
  tray.Icon=Icon;tray.Text="CloudDrop";tray.Visible=true;
  tray.DoubleClick+=(s,e)=>Restore();
  tray.ContextMenuStrip=new ContextMenuStrip();
  tray.ContextMenuStrip.Items.Add("Ouvrir CloudDrop",null,(s,e)=>Restore());
  tray.ContextMenuStrip.Items.Add("Quitter",null,(s,e)=>{quitting=true;Close();});
  FormClosing+=(s,e)=>{if(!quitting && e.CloseReason==CloseReason.UserClosing && engine!=null){
    e.Cancel=true;Hide();tray.ShowBalloonTip(2000,"CloudDrop","La synchronisation reste active. Double-cliquez sur cette icône pour ouvrir CloudDrop.",ToolTipIcon.Info);
   }else{Stop();tray.Dispose();}};
  Shown+=Initialize;
 }
 void Restore(){Show();WindowState=FormWindowState.Normal;Activate();}
 async void Initialize(object sender,EventArgs args){
  try{
   Directory.CreateDirectory(home);
   if(File.Exists(settings)) data=json.Deserialize<Settings>(File.ReadAllText(settings));
   script=File.ReadAllText(Path.Combine(Application.StartupPath,"desktop.js"));
   var env=await CoreWebView2Environment.CreateAsync(null,Path.Combine(home,"Web"));
   await web.EnsureCoreWebView2Async(env);
   var core=web.CoreWebView2;
   core.Settings.AreDevToolsEnabled=false;
   core.NewWindowRequested+=(s,e)=>{e.Handled=true;Uri u;if(Uri.TryCreate(e.Uri,UriKind.Absolute,out u)&&u.Scheme=="https")Process.Start(u.AbsoluteUri);};
   core.NavigationStarting+=(s,e)=>{
    pending=null;
    Uri u;
    if(!Uri.TryCreate(e.Uri,UriKind.Absolute,out u)||u.Scheme!="https"){e.Cancel=true;return;}
    if(u.AbsolutePath=="/deconnexion"||u.AbsolutePath=="/connexion"){Stop();connected=false;welcomed=false;state.Text="Connectez-vous à CloudDrop";}
   };
   core.WebMessageReceived+=Message;
   core.NavigationCompleted+=async(s,e)=>{
    if(!e.IsSuccess){state.Text="Connexion interrompue • F5 pour réessayer";return;}
    if(web.Source.GetLeftPart(UriPartial.Authority)!=Site)return;
    if(web.Source.AbsolutePath=="/synchronisation"){welcomed=true;await core.ExecuteScriptAsync(script);}
    else if(!welcomed && (await core.ExecuteScriptAsync("!!document.querySelector('.workspace-nav')"))=="true")core.Navigate(Sync);
    else if(engine==null)state.Text="CloudDrop";
   };
   core.Navigate(Sync);
  }catch(Exception ex){MessageBox.Show("Démarrage impossible. Vérifiez Microsoft Edge WebView2.\n"+ex.Message,Text);Close();}
 }
 void Save(){
  var tmp=settings+".tmp";File.WriteAllText(tmp,json.Serialize(data));
  if(File.Exists(settings))File.Replace(tmp,settings,null);else File.Move(tmp,settings);
 }
 void Stop(){
  var old=engine;engine=null;
  if(old!=null){try{if(!old.HasExited){old.Kill();old.WaitForExit(3000);}}catch(InvalidOperationException){}old.Dispose();}
 }
 void StartAgent(){
  Stop();
  if(!connected||data.paused||data.folders.Count==0){state.Text=data.paused?"Synchronisation en pause":"CloudDrop • Choisissez un dossier à synchroniser";return;}
  string config=Path.Combine(home,"agent.json");
  File.WriteAllText(config,json.Serialize(new {server=Site,token_file="-",state_dir=Path.Combine(home,"state-"+data.device),folders=data.folders}));
  var p=new Process();
  p.StartInfo=new ProcessStartInfo(Path.Combine(Application.StartupPath,"agent.exe"),"--config \""+config+"\" run"){
   UseShellExecute=false,CreateNoWindow=true,RedirectStandardInput=true,RedirectStandardError=true,StandardErrorEncoding=Encoding.UTF8};
  p.EnableRaisingEvents=true;
  p.ErrorDataReceived+=(s,e)=>{if(e.Data!=null && !IsDisposed)BeginInvoke((Action)(()=>{if(engine==p)state.Text=e.Data;}));};
  p.Exited+=(s,e)=>{if(!IsDisposed)BeginInvoke((Action)(()=>{if(engine==p){engine=null;state.Text="Agent arrêté • Actualisez la synchronisation";}}));};
  var raw=ProtectedData.Unprotect(Convert.FromBase64String(data.secret),null,DataProtectionScope.CurrentUser);
  p.Start();engine=p;p.BeginErrorReadLine();
  p.StandardInput.BaseStream.Write(raw,0,raw.Length);p.StandardInput.Close();Array.Clear(raw,0,raw.Length);
  state.Text="Synchronisation active • "+data.folders.Count+" dossier(s)";
 }
 async void Message(object sender,CoreWebView2WebMessageReceivedEventArgs e){
  if(e.Source!=Sync || web.Source.AbsoluteUri!=Sync)return;
  try{
   Msg m=json.Deserialize<Msg>(e.TryGetWebMessageAsString());
   switch(m.op){
    case "init":
     connected=m.devices.Contains(data.device);
     if(!connected){Stop();state.Text="CloudDrop • Choisissez un dossier à synchroniser";}
     else if(engine==null) StartAgent();
     break;
    case "choose":
     if(pending!=null)return;
     using(var dialog=new FolderBrowserDialog{Description="Choisissez le dossier à synchroniser avec CloudDrop"}){
      if(dialog.ShowDialog(this)!=DialogResult.OK)return;
      var path=Path.GetFullPath(dialog.SelectedPath);
      if(Path.GetPathRoot(path)==path || Inside(home,path)||Inside(path,home)||Inside(Application.StartupPath,path)
        || (File.GetAttributes(path)&FileAttributes.ReparsePoint)!=0
        || (connected&&data.folders.Any(f=>Inside(path,f.root)||Inside(f.root,path)))){
        MessageBox.Show("Choisissez un dossier dédié, hors des dossiers déjà synchronisés et des données de l’application.",Text);return;
      }
      if(MessageBox.Show(this,"Synchroniser ce dossier dans les deux sens ?\n\n"+path+"\n\nLes modifications et suppressions seront transmises aux PC du groupe.",Text,MessageBoxButtons.OKCancel,MessageBoxIcon.Question)!=DialogResult.OK)return;
      pending=path;requested=m.group;
      string pc=Environment.MachineName+" · "+Guid.NewGuid().ToString("N").Substring(0,6);
      await web.ExecuteScriptAsync("void cdDesktop.connect("+(connected?data.device:0)+","+json.Serialize(pc)+","+m.group+","+json.Serialize(Path.GetFileName(path))+")");return;
     }
    case "paired":
     if(pending==null||connected||m.device<=0||!System.Text.RegularExpressions.Regex.IsMatch(m.token,@"\Acds_[0-9a-f]{64}\z"))return;
     data=new Settings{device=m.device,secret=Convert.ToBase64String(ProtectedData.Protect(Encoding.UTF8.GetBytes(m.token),null,DataProtectionScope.CurrentUser))};
     connected=true;Save();return;
    case "ready":
     if(!connected||pending==null||m.device!=data.device||m.group<=0||(requested!=0&&m.group!=requested))return;
     data.folders.Add(new Map{root=pending,group_id=m.group});pending=null;Save();StartAgent();web.Reload();return;
    case "remove":
     if(!connected||MessageBox.Show("Arrêter la synchronisation locale de ce dossier ? Les fichiers resteront sur le PC. Vous pourrez gérer les membres du groupe sur le site.",Text,MessageBoxButtons.YesNo)!=DialogResult.Yes)return;
     data.folders.RemoveAll(f=>f.group_id==m.group);Save();StartAgent();break;
    case "pause":
     if(!connected)return;
     data.paused=!data.paused;Save();StartAgent();break;
    case "error":pending=null;MessageBox.Show(m.message,Text);web.Reload();return;
    default:return;
   }
   await web.ExecuteScriptAsync("cdDesktop.refresh("+data.device+","+json.Serialize(data.folders.Select(f=>f.group_id).ToArray())+","+(data.paused?"true":"false")+")");
  }catch(Exception ex){pending=null;state.Text="Erreur • "+ex.Message;}
 }
 static bool Inside(string path,string parent){return (path.TrimEnd('\\')+"\\").StartsWith(parent.TrimEnd('\\')+"\\",StringComparison.OrdinalIgnoreCase);}
 [STAThread] static void Main(){
  bool first;
  using(var mutex=new System.Threading.Mutex(true,@"Local\CloudDropDesktop",out first)){
   if(!first){MessageBox.Show("CloudDrop est déjà ouvert. Utilisez son icône près de l’horloge.","CloudDrop");return;}
   Application.EnableVisualStyles();Application.Run(new Client());
  }
 }
}
