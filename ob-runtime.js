/* Own Beauty — connects the shop page to your own hosting (api.php). */
(function(){
  "use strict";
  var API="/api.php",meP=null,subs=[],isAdmin=false,last=0;
  function q(o){return Object.keys(o).map(function(k){return encodeURIComponent(k)+"="+encodeURIComponent(o[k])}).join("&")}
  function call(a,params,body,isForm){
    var url=API+"?"+q(Object.assign({a:a},params||{}));
    var opt={credentials:"same-origin",headers:{"X-OB":"1"}};
    if(body!==undefined){opt.method="POST";if(isForm){opt.body=body}else{opt.headers["Content-Type"]="application/json";opt.body=JSON.stringify(body)}}
    return fetch(url,opt).then(function(r){return r.json().catch(function(){return {}}).then(function(j){if(!r.ok){var e=new Error(j.error||("HTTP "+r.status));e.code=j.error||String(r.status);throw e}return j})});
  }
  function me(){if(!meP)meP=call("me").then(function(m){isAdmin=!!m.admin;return m});return meP}
  function docSnap(id,j){return {id:id,exists:!!j.exists,data:function(){return j.exists?j.data:undefined},metadata:{fromCache:false}}}
  function colSnap(rows){var docs=rows.map(function(r){return {id:r.id,exists:true,data:function(){return r.data},metadata:{fromCache:false}}});return {docs:docs,size:docs.length,empty:!docs.length,metadata:{fromCache:false}}}
  function give(s,j){s.v=j.v;if(s.kind==="col")s.fn(colSnap(j.docs||[]));else s.fn(docSnap(s.key.split("/")[1],j))}
  /* first answer: what the page brought along (index.php ob_boot), else from the server */
  function first(s){
    var b=s.kind==="col"&&s.key==="products"?window.OB_PL:(window.OB_BOOT||{})[s.key];
    if(!b)return refresh(s);
    return Promise.resolve(b).then(function(j){if(!s.live&&!s.off)give(s,j)},function(){return refresh(s)});
  }
  /* one request asks which lists changed; only those are loaded again */
  function poll(){
    last=Date.now();var L=subs.filter(function(s){if(s.v)return true;if(!s.busy)refresh(s);return false});if(!L.length)return;
    call("poll",{},{s:L.map(function(s){return [s.kind,s.key,s.v]})}).then(function(j){(j.ch||[]).forEach(function(i){if(L[i]&&!L[i].off)refresh(L[i])})}).catch(function(){});
  }
  function refresh(s){s.busy=true;
    var p=s.kind==="col"?{c:s.key,v:s.v||""}:{p:s.key,v:s.v||""};
    return me().catch(function(){meP=null}).then(function(){return call(s.kind,p)}).then(function(j){s.busy=false;s.live=true;if(j.same||s.off)return;give(s,j)}).catch(function(e){s.busy=false;if(!s.v&&s.err)s.err(e)});
  }
  function subscribe(kind,key,fn,err){var s={kind:kind,key:key,fn:fn,err:err,v:""};subs.push(s);first(s);return function(){s.off=true;subs=subs.filter(function(x){return x!==s})}}
  function touched(col){subs.forEach(function(s){var c=s.kind==="col"?s.key:s.key.split("/")[0];if(c===col){s.v="";s.live=true;refresh(s)}})}
  /* the shop's staff see new orders within 30 seconds; for visitors once a minute is enough */
  setInterval(function(){if(!document.hidden&&Date.now()-last>=(isAdmin?29000:59000))poll()},10000);
  document.addEventListener("visibilitychange",function(){if(!document.hidden&&Date.now()-last>5000)poll()});
  if(window.OB_BOOT)me().catch(function(){}).then(function(){return window.OB_PL}).catch(function(){}).then(function(){setTimeout(poll,300)});
  function doc(path){
    var col=path.split("/")[0];
    return {
      get:function(){return call("doc",{p:path}).then(function(j){return docSnap(path.split("/")[1],j)})},
      set:function(d){return call("set",{p:path},d).then(function(){touched(col)})},
      update:function(d){return call("update",{p:path},d).then(function(){touched(col)})},
      delete:function(){return call("delete",{p:path},{}).then(function(){touched(col)})},
      onSnapshot:function(fn,err){return subscribe("doc",path,fn,err)}
    };
  }
  var db={doc:doc,collection:function(name){return {doc:function(id){return doc(name+"/"+id)},onSnapshot:function(fn,err){return subscribe("col",name,fn,err)},get:function(){return call("col",{c:name}).then(function(j){return colSnap(j.docs||[])})}}}};
  var user={info:function(){return me().then(function(m){return m.user||null})},id:function(){return me().then(function(m){return m.uid})},canEdit:function(){return me().then(function(m){return !!m.admin})},can:function(){return Promise.resolve(true)}};
  var assets={upload:function(file){var f=new FormData();f.append("file",file);return call("upload",{},f,true)}};
  window.claude={use:function(name){
    if(name==="db")return window.OB_BOOT?Promise.resolve(db):me().then(function(){return db});
    if(name==="user")return window.OB_BOOT?Promise.resolve(user):me().then(function(){return user});
    if(name==="assets")return me().then(function(m){return m.admin?assets:null});
    return Promise.resolve(null);
  }};
  window.OB_HOSTED=true;
  window.obTouched=touched;   /* something was changed on the server: load that collection again now */
  window.obMe=me;
  window.obCall=function(a,body){return call(a,{},body)};
})();
