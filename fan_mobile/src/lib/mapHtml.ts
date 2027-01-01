/**
 * The map page shown inside the app (Leaflet + OpenStreetMap, no API key).
 * The app talks to it with window.rh.setData / setCars / focus, and hears taps back through postMessage.
 */
import { LEAFLET_CSS, LEAFLET_JS } from './leaflet';

export const MAP_HTML = `<!DOCTYPE html><html><head>
<meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,user-scalable=no">
<style>${LEAFLET_CSS}</style>
<script>${LEAFLET_JS}</script>
<style>
html,body,#m{margin:0;height:100%;background:#eef1f5;font-family:-apple-system,Roboto,Inter,sans-serif}
.car{display:flex;align-items:center;justify-content:center;border-radius:14px;font:800 12px/1 Roboto,sans-serif;color:#fff;border:2px solid #fff;box-shadow:0 2px 6px rgba(0,0,0,.35)}
.car.stage{background:#E10600}.car.stop{background:#F59E0B}.car.road{background:#64748B}.car.fav{outline:3px solid #FACC15}
.vp{width:26px;height:26px;border-radius:13px;background:#16A34A;color:#fff;font:800 12px/26px Roboto,sans-serif;text-align:center;border:2px solid #fff;box-shadow:0 2px 6px rgba(0,0,0,.3)}
.sf{font:900 10px/1 Roboto,sans-serif;color:#fff;background:#111827;padding:3px 5px;border-radius:5px;border:1.5px solid #fff;white-space:nowrap}
.leaflet-popup-content{font-size:14px;line-height:1.4;margin:10px 12px}
.leaflet-popup-content b{font-size:15px}
.nav{display:inline-block;margin-top:6px;background:#E10600;color:#fff!important;text-decoration:none;padding:6px 10px;border-radius:8px;font-weight:700}
</style></head><body><div id="m"></div><script>
var map=L.map('m',{zoomControl:false,attributionControl:true}).setView([0.35,32.58],9);
L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'© OpenStreetMap'}).addTo(map);
var base=L.layerGroup().addTo(map),carsL=L.layerGroup().addTo(map),carM={},fitted=false;
function post(o){try{window.ReactNativeWebView.postMessage(JSON.stringify(o))}catch(e){}}
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
window.rh={
 setData:function(d){base.clearLayers();var b=[];
  (d.areas||[]).forEach(function(a){var c=a.kind==='parking'?'#2563EB':a.kind==='service'?'#7C3AED':'#16A34A';
    L.polygon(a.pts,{color:c,weight:1,fillOpacity:.18}).bindPopup('<b>'+esc(a.name)+'</b>').addTo(base)});
  (d.lines||[]).forEach(function(l){L.polyline(l.pts,{color:'#16A34A',weight:3,dashArray:'6 6'}).bindPopup('<b>'+esc(l.name)+'</b>').addTo(base)});
  (d.routes||[]).forEach(function(r){var t=r.stages.map(function(s){return s.code+(s.time?' · first car '+s.time:'')}).join('<br>');
    L.polyline(r.pts,{color:'#fff',weight:8,opacity:.9}).addTo(base);
    L.polyline(r.pts,{color:'#E10600',weight:5}).bindPopup('<b>'+esc(r.codes.join(' / ')+' '+r.name)+'</b><br>'+t).addTo(base);
    L.marker(r.pts[0],{icon:L.divIcon({className:'',html:'<div class="sf">S '+esc(r.codes[0])+'</div>',iconSize:null,iconAnchor:[10,22]})}).addTo(base);
    L.marker(r.pts[r.pts.length-1],{icon:L.divIcon({className:'',html:'<div class="sf">FF</div>',iconSize:null,iconAnchor:[10,22]})}).addTo(base);
    r.pts.forEach(function(p){b.push(p)})});
  var n=0;(d.spots||[]).forEach(function(s){if(s.kind!=='view')return;n++;
    var m=L.marker([s.lat,s.lng],{icon:L.divIcon({className:'',html:'<div class="vp">'+n+'</div>',iconSize:[26,26],iconAnchor:[13,13]})})
     .bindPopup('<b>'+esc(s.name)+'</b>'+(s.desc?'<br>'+esc(s.desc):'')+'<br><a class="nav" href="#" onclick="post({nav:['+s.lat+','+s.lng+'],name:'+JSON.stringify(s.name).replace(/"/g,'&quot;')+'});return false">Directions</a>').addTo(base);
    b.push([s.lat,s.lng])});
  if(b.length&&!fitted){map.fitBounds(L.latLngBounds(b).pad(.08));fitted=true}},
 setCars:function(list,fav){var seen={};fav=fav||[];
  (list||[]).forEach(function(c){seen[c.car]=1;var cls='car '+(c.stage?(c.moving?'stage':'stop'):'road')+(fav.indexOf(c.car)>=0?' fav':'');
    var w=Math.max(28,10+String(c.car).length*9),html='<div class="'+cls+'" style="width:'+w+'px;height:24px">'+esc(c.car)+'</div>';
    var pop='<b>#'+esc(c.car)+' '+esc(c.driver)+'</b><br>'+(c.stage?'On stage':'On the road')+' · '+c.kmh+' km/h';
    var m=carM[c.car];
    if(!m){m=carM[c.car]=L.marker([c.lat,c.lng],{icon:L.divIcon({className:'',html:html,iconSize:[w,24],iconAnchor:[w/2,12]}),zIndexOffset:1000}).bindPopup(pop).addTo(carsL);
      m.on('click',function(){post({car:c.car})})}
    else{m.setLatLng([c.lat,c.lng]);m.setIcon(L.divIcon({className:'',html:html,iconSize:[w,24],iconAnchor:[w/2,12]}));m.setPopupContent(pop)}});
  Object.keys(carM).forEach(function(k){if(!seen[k]){carsL.removeLayer(carM[k]);delete carM[k]}})},
 focus:function(lat,lng,z){map.setView([lat,lng],z||15);}
};
post({ready:true});
</script></body></html>`;
