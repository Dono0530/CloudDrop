# Regenerate the installer, tray and sidebar artwork from the website SVGs.
# Build tool only: python -m pip install resvg-py
Push-Location $PSScriptRoot
try {
@'
import struct
from pathlib import Path
import resvg_py
def svg(name,w):
    return resvg_py.svg_to_bytes(svg_path=str(Path('../../assets',name+'.svg').resolve()),width=w)
root=Path('.')
(root/'folder.png').write_bytes(svg('folder',512))
(root/'cloud.png').write_bytes(svg('stack',64))
sizes=[16,20,24,32,40,48,64,128,256]
imgs=[svg('stack',w) for w in sizes]
header=struct.pack('<HHH',0,1,len(sizes))
entries=b''.join(struct.pack('<BBBBHHII',w%256,w%256,0,0,1,32,len(img),6+16*len(sizes)+sum(map(len,imgs[:i]))) for i,(w,img) in enumerate(zip(sizes,imgs)))
(root/'CloudDrop.ico').write_bytes(header+entries+b''.join(imgs))
'@ | python -
if ($LASTEXITCODE) {throw 'Conversion SVG impossible'}
} finally {Pop-Location}
