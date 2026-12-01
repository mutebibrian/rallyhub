#!/usr/bin/env python3
"""
Fix: auto-fit map to show all KML stage routes (Hoima area) after drawing them.
Also sets a better default center for Hoima rally.
"""

php_path = '/var/www/html/index.php'
content = open(php_path, 'rb').read()

# After drawing all polylines, fit the map bounds to all stage coordinates
old = b'    gmap.controls[google.maps.ControlPosition.RIGHT_TOP].push(legend);\n  };'
new = b'''    gmap.controls[google.maps.ControlPosition.RIGHT_TOP].push(legend);

    // Auto-fit map to show all stage routes (Hoima rally area)
    var bounds = new google.maps.LatLngBounds();
    stageRoutes.forEach(function(stage) {
      stage.path.forEach(function(pt) { bounds.extend(pt); });
    });
    gmap.fitBounds(bounds);
  };'''

if old not in content:
    print("ERROR: Could not find legend push line. Already patched or structure changed.")
    exit(1)

content = content.replace(old, new, 1)
open(php_path, 'wb').write(content)
print("SUCCESS: Map will now auto-fit to Hoima stage routes on load.")
