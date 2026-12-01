#!/usr/bin/env python3
"""
Fix the stage overlay hook — inject addKMLStageOverlays(map) call
directly inside initMap(), right after setInterval(fetchAndUpdate, POLL_INTERVAL);
"""

php_path = '/var/www/html/index.php'
content = open(php_path, 'rb').read()

# The exact line to inject after (inside initMap)
old = b'    setInterval(fetchAndUpdate, POLL_INTERVAL);\n}'
new = b'    setInterval(fetchAndUpdate, POLL_INTERVAL);\n    addKMLStageOverlays(map);\n}'

if old not in content:
    print("ERROR: Could not find injection point. Check the file manually.")
    exit(1)

if b'addKMLStageOverlays' in content:
    print("Already patched — removing old call first.")
    # Remove any previous injection
    content = content.replace(b'    addKMLStageOverlays(map);\n', b'')

content = content.replace(old, new, 1)

# Also fix the existing overlay script to define addKMLStageOverlays as a named function
# Replace the IIFE hook with a proper named function
old_hook = b'  function addStageOverlays(gmap) {'
new_hook = b'  window.addKMLStageOverlays = function(gmap) {'

old_end  = b'    gmap.controls[google.maps.ControlPosition.RIGHT_TOP].push(legend);\n  }\n\n  // Hook into map initialization'
new_end  = b'    gmap.controls[google.maps.ControlPosition.RIGHT_TOP].push(legend);\n  };\n\n  // (hook removed - called directly from initMap)'

if old_hook in content:
    content = content.replace(old_hook, new_hook, 1)
if old_end in content:
    content = content.replace(old_end, new_end, 1)

open(php_path, 'wb').write(content)
print("SUCCESS: addKMLStageOverlays(map) injected into initMap().")
