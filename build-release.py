from pathlib import Path
import hashlib,json,os,re,zipfile
tag=os.environ['GITHUB_REF_NAME'].split('/')[-1]
out=Path('verified-packages')
out.mkdir(exist_ok=True)
for name,(digest,files) in json.loads(Path('release-files.json').read_text())[tag].items():
    path=out/name
    if not files:
        path.write_bytes((Path('release-metadata')/name).read_bytes())
    else:
        with zipfile.ZipFile(path,'w') as archive:
            for f in files:
                src=Path(f)
                if f.startswith('pandawoo-quick/'):src=src.relative_to('pandawoo-quick')
                if not src.exists() and src.name=='class-contactpanda-github-updater.php':src=Path('tools/github')/src.name
                data=src.read_bytes()
                if 'wordpress-org' in name:
                    if src.name=='pandawoo-quick.php':data=data.split(b'// Included only')[0]
                    if src.name=='panda-seasons-free.php':data=re.sub(rb'// Included only.*?(?=/\*\* Load the editor)',b'',data,flags=re.S)
                item=zipfile.ZipInfo(f,(2026,12,17,10,0,0))
                item.external_attr=0o100644 << 16
                archive.writestr(item,data,compress_type=zipfile.ZIP_DEFLATED,compresslevel=9)
    if hashlib.sha256(path.read_bytes()).hexdigest()!=digest:raise ValueError(name)
    print('Verified',name)
