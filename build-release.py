from pathlib import Path
import hashlib, json, os, re, zipfile
releases = {'v0.5.2': ('pandawoo-basic', 'pandawoo-basic-0.5.2.zip', {'pandawoo-basic-0.5.2.zip': '566ca5b0312e466a18df3034e3154b5bb3ec1013040abc4da96bd32e88f7d37f', 'pandawoo-basic-update.json': 'f8951b9e1cc9dad7f85eb10e855ddce9a2e2a688295fd67e50f66cab6affc9e8', 'pandawoo-basic.zip': '566ca5b0312e466a18df3034e3154b5bb3ec1013040abc4da96bd32e88f7d37f'})}
slug, filename, hashes = releases[os.environ['GITHUB_REF_NAME']]
out = Path('dist')
out.mkdir(exist_ok=True)
for name, digest in hashes.items():
    path = out / name
    if name.endswith('.json'):
        path.write_text((Path('release-metadata') / name).read_text())
    else:
        with zipfile.ZipFile(path, 'w') as archive:
            for f in sorted(Path(slug).rglob('*'),key=str):
                if not f.is_file():
                    continue
                data = f.read_bytes()
                if 'wordpress-org' in name:
                    if f.suffix in ('.po','.mo') or f.name in ['class-panda-public-bootstrap.php','class-panda-public-updater.php']:
                        continue
                    if f.name == 'panda-seasons-free.php':
                        data = re.sub(rb'// Included only.*?(?=/\*\* Load the editor)',b'',data,flags=re.S)
                item = zipfile.ZipInfo(str(f),(2026,12,16,10,0,0))
                item.external_attr = 0o100644 << 16
                archive.writestr(item,data,compress_type=zipfile.ZIP_DEFLATED,compresslevel=9)
    if hashlib.sha256(path.read_bytes()).hexdigest() != digest:
        raise ValueError(name)
    print('Verified',name)
