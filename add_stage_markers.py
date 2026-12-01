#!/usr/bin/env python3
php_path = '/var/www/html/index.php'
content = open(php_path, 'rb').read()

markers_js = (
    b"\n    // Start & FF markers\n"
    b"    var stageMarkers = [\n"
    b"      {label:'S',title:'SS1/SS2/SS9 START',pos:{lat:1.33031,lng:31.31812},bg:'#1976D2'},\n"
    b"      {label:'FF',title:'SS1/SS2/SS9 FINISH',pos:{lat:1.39943,lng:31.37410},bg:'#1976D2'},\n"
    b"      {label:'S',title:'SS3/SS8 START',pos:{lat:1.51534,lng:31.35347},bg:'#E65100'},\n"
    b"      {label:'FF',title:'SS3/SS8 FINISH',pos:{lat:1.46714,lng:31.42971},bg:'#E65100'},\n"
    b"      {label:'S',title:'SS4/SS6/PS START',pos:{lat:1.56552,lng:31.31387},bg:'#2E7D32'},\n"
    b"      {label:'FF',title:'SS4/SS6/PS FINISH',pos:{lat:1.53134,lng:31.33645},bg:'#2E7D32'},\n"
    b"      {label:'S',title:'SS5/SS7 START',pos:{lat:1.53349,lng:31.35345},bg:'#C62828'},\n"
    b"      {label:'FF',title:'SS5/SS7 FINISH',pos:{lat:1.62875,lng:31.31896},bg:'#C62828'},\n"
    b"      {label:'SP',title:'Service Park - Dwoli',pos:{lat:1.50714,lng:31.35010},bg:'#555555'},\n"
    b"      {label:'SP',title:'Service Park - Kontik',pos:{lat:1.40997,lng:31.37220},bg:'#555555'}\n"
    b"    ];\n"
    b"    stageMarkers.forEach(function(m){\n"
    b"      var sz=m.label.length>1?10:14;\n"
    b"      var r=m.label==='SP'?15:18;\n"
    b"      var svg='<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"'+(r*2)+'\" height=\"'+(r*2)+'\" viewBox=\"0 0 '+(r*2)+' '+(r*2)+'\">'\n"
    b"        +'<circle cx=\"'+r+'\" cy=\"'+r+'\" r=\"'+(r-1)+'\" fill=\"'+m.bg+'\" stroke=\"#fff\" stroke-width=\"2\"/>'\n"
    b"        +'<text x=\"'+r+'\" y=\"'+(r+4)+'\" font-family=\"Arial\" font-weight=\"bold\" font-size=\"'+sz+'\" fill=\"#fff\" text-anchor=\"middle\">'+m.label+'</text>'\n"
    b"        +'</svg>';\n"
    b"      new google.maps.Marker({\n"
    b"        position:m.pos,map:gmap,title:m.title,zIndex:10,\n"
    b"        icon:{url:'data:image/svg+xml;charset=UTF-8,'+encodeURIComponent(svg),\n"
    b"          scaledSize:new google.maps.Size(r*2,r*2),\n"
    b"          anchor:new google.maps.Point(r,r)}\n"
    b"      });\n"
    b"    });\n"
)

old = b"\n    var legend = document.createElement('div');\n    legend.id = 'kml-stage-legend';"
new = markers_js + old

if old not in content:
    print("ERROR: injection point not found")
    exit(1)

content = content.replace(old, new, 1)
open(php_path, 'wb').write(content)
print("SUCCESS: Start and FF markers added.")
