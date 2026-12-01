<?php /* ff_toast_ui.php — FF toast CSS + JS. Include just before </body>. */ ?>
<style>
#ff-toasts{position:fixed;bottom:16px;left:16px;z-index:9999;display:flex;flex-direction:column-reverse;gap:8px;pointer-events:none;}
.ff-toast{background:rgba(10,20,10,0.96);border-left:4px solid #22c55e;border-radius:5px;box-shadow:0 4px 16px rgba(0,0,0,.45);padding:10px 15px;min-width:230px;max-width:300px;font-family:'Barlow Condensed',system-ui,sans-serif;animation:ffIn .28s ease;pointer-events:none;}
.ff-toast.dnf{border-left-color:#ef4444;}
.ff-toast-stage{font-size:10px;font-weight:700;letter-spacing:1.5px;text-transform:uppercase;color:rgba(255,255,255,0.45);margin-bottom:2px;}
.ff-toast-car{font-size:14px;font-weight:800;color:#fff;letter-spacing:.4px;margin-bottom:3px;}
.ff-toast-time{font-size:20px;font-weight:900;color:#22c55e;font-variant-numeric:tabular-nums;letter-spacing:1px;}
.ff-toast.dnf .ff-toast-time{color:#ef4444;}
@keyframes ffIn{from{opacity:0;transform:translateX(-18px)}to{opacity:1;transform:translateX(0)}}
@keyframes ffOut{from{opacity:1;transform:translateX(0)}to{opacity:0;transform:translateX(-18px)}}
</style>
<div id="ff-toasts"></div>
<script>
(function(){
  var EID   = <?php
    // resolve active event id for JS
    global $pdo;
    $eid=0;
    try{
        $r=$pdo->query("SELECT id FROM rally_events WHERE status='active' ORDER BY event_date DESC LIMIT 1")->fetch();
        $eid=$r?intval($r['id']):0;
    }catch(Exception $e){}
    echo $eid;
  ?>;
  var STOR  = 'ff_last_id_'+EID;
  var since = parseInt(localStorage.getItem(STOR)||'0',10);
  var wrap  = document.getElementById('ff-toasts');

  function fmtElapsed(sec){
    if(sec===null||sec===undefined||sec==='') return null;
    var s=parseFloat(sec), m=Math.floor(s/60), r=s-m*60;
    return m+':'+(r<10?'0':'')+r.toFixed(3);
  }

  function showToast(d){
    var isDnf = d.is_dnf=='1'||d.is_dnf===1;
    var timeStr = isDnf ? 'DNF' : (d.elapsed_seconds!=null ? fmtElapsed(d.elapsed_seconds) : '—');
    var driver  = d.driver_name ? d.driver_name : 'Car #'+d.car_number;
    var stage   = (d.section_code||'') + (d.section_name ? ' · '+d.section_name : '');
    var el=document.createElement('div');
    el.className='ff-toast'+(isDnf?' dnf':'');
    el.innerHTML='<div class="ff-toast-stage">'+stage+'</div>'
      +'<div class="ff-toast-car">#'+d.car_number+' '+driver+'</div>'
      +'<div class="ff-toast-time">'+(isDnf?'🔴 DNF':'🏁 '+timeStr)+'</div>';
    wrap.appendChild(el);
    setTimeout(function(){
      el.style.animation='ffOut .3s ease forwards';
      setTimeout(function(){if(el.parentNode)el.parentNode.removeChild(el);},320);
    },6000);
  }

  function pollFF(){
    if(!EID) return;
    fetch('?action=new_ff&event_id='+EID+'&since='+since)
      .then(function(r){return r.json();})
      .then(function(rows){
        if(!Array.isArray(rows)||!rows.length) return;
        rows.forEach(function(d){
          showToast(d);
          var id=parseInt(d.id,10);
          if(id>since) since=id;
        });
        localStorage.setItem(STOR, since);
      })
      .catch(function(){});
  }

  setTimeout(pollFF,2000);
  setInterval(pollFF,8000);
})();
</script>
