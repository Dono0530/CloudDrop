(() => {
 if (!document.querySelector('.sync-page') || window.cdDesktop) return;
 const q=(s,d=document)=>d.querySelector(s), all=(s,d=document)=>[...d.querySelectorAll(s)];
 const send=(op,data={})=>chrome.webview.postMessage(JSON.stringify({op,...data}));
 const groups=d=>all('.sync-group',d);
 const idOf=g=>Number(q('[name=id]',g).value);
 const title=g=>q('h3',g).textContent.trim();
 const devices=d=>all('.sync-device',d);
 const has=(d,id)=>devices(d).some(el=>Number(q('[name=id]',el).value)===id && !el.textContent.includes('Clé expirée'));
 const btn=(label,action,primary=true)=>{
   const b=document.createElement('button'); b.type='button';
   b.className='btn-modern '+(primary?'btn-primary-modern':'btn-outline-modern');
   b.textContent=label;b.onclick=action;return b;
 };
 const panel=document.createElement('section');
 panel.className='card-modern card-body-modern profile-section mb-4';
 panel.innerHTML='<h2><i class="bi bi-pc-display"></i> Sur cet ordinateur</h2><p class="mt-2">Choisissez un dossier à partager ou rejoignez un dossier existant depuis un autre PC. Les modifications et suppressions sont synchronisées dans les deux sens.</p><div class="d-flex flex-wrap gap-2"></div><small role="status" class="mt-2"></small>';
 q('.profile-layout').before(panel);
 const actions=q('div',panel), status=q('small',panel);
 const add=btn('Choisir un dossier',()=>send('choose',{group:0}));
 actions.append(add);
 q('#sync-config')?.closest('section').remove();
 q('.sync-right form.profile-form')?.remove();
 q('.sync-new')?.remove();
 if(!devices(document).length) q('.sync-right').style.display='none';
 if(!groups(document).length) q('.sync-empty p').textContent='Votre premier dossier apparaîtra ici.';
 const refresh=(id,ids,paused)=>{
   if(!has(document,id)) ids=[];
   actions.replaceChildren(add);
   if(ids.length) actions.append(btn(paused?'Reprendre':'Mettre en pause',()=>send('pause'),false));
   for(const g of groups(document)){
     g.querySelector('.pc-action')?.remove();
     const group=idOf(g), linked=ids.includes(group);
     const b=btn(linked?'Retirer de ce PC':'Synchroniser sur ce PC',()=>send(linked?'remove':'choose',{group}),!linked);
     b.classList.add('pc-action','mt-3');g.querySelector('details').before(b);
   }
 };
 async function post(d,values){
   const f=new FormData(),csrf=q('input[name="_csrf_token"]',d);
   if(!csrf) throw Error();
   f.set(csrf.name,csrf.value);
   for(const [key,value] of Object.entries(values)){
     if(Array.isArray(value))value.forEach(i=>f.append(key+'[]',i));else f.set(key,value);
   }
   const r=await fetch('/synchronisation',{method:'POST',body:f});
   const page=new DOMParser().parseFromString(await r.text(),'text/html');
   if(!r.ok||!q('.sync-page',page)||q('.alert-danger',page))throw Error();
   return page;
 }
 window.cdDesktop={
   refresh, message:text=>status.textContent=text,
   async connect(device,pc,group,name){
     try {
       let d=document;
       if(!has(d,device)){
         d=await post(d,{action:'device',name:pc});
         const token=q('#secret',d).value;
         device=Number(q('[name=id]',devices(d).find(e=>title(e)===pc)).value);
         send('paired',{device,token});
       }
       if(!group){
         const existing=groups(d).find(e=>title(e).toLowerCase()===name.toLowerCase());
         if(existing) {send('error',{message:'Ce groupe existe déjà. Utilisez « Synchroniser sur ce PC ».'});return;}
         d=await post(d,{action:'group',name,devices:[device]});
         group=idOf(groups(d).find(e=>title(e)===name));
       } else {
         const item=groups(d).find(e=>idOf(e)===group);
         const members=all('input[type=checkbox]:checked',item).map(e=>Number(e.value));
         if(!members.includes(device))d=await post(d,{action:'members',id:group,devices:[...members,device]});
       }
       const item=groups(d).find(e=>idOf(e)===group);
       if(!all('input[type=checkbox]:checked',item).some(e=>Number(e.value)===device))throw Error();
       send('ready',{device,group});
     }catch{send('error',{message:'Association impossible. Actualisez la page et vérifiez votre connexion.'});}
   }
 };
 send('init',{devices:devices(document).filter(e=>!e.textContent.includes('Clé expirée')).map(e=>Number(q('[name=id]',e).value))});
})();
