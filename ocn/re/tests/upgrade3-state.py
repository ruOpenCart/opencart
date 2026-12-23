from pathlib import Path
import subprocess, json, hashlib, sys, os

if not __debug__ or os.getenv('RE_UPGRADE_TEST') != '1':
                sys.exit('Use disposable fixture only, without -O, with RE_UPGRADE_TEST=1')

base=Path(__file__).resolve().parents[1]/'build'
upload=base/'re3-up-4394/upload'
mode=sys.argv[1]
assert mode in ('seed','baseline','applied','rolled','inspect')
assert upload.is_dir() and not (base / f'upgrade3-4394-{mode}.json').exists()
program="""<?php
require 'config.php';
if (HTTP_SERVER !== 'http://localhost:4394/') exit(2);
$db=new mysqli(DB_HOSTNAME,DB_USERNAME,DB_PASSWORD,DB_DATABASE,(int)DB_PORT);
$db->set_charset('utf8mb4');
if (getenv('UPGRADE_MODE')==='seed') {
 if ($db->query('SELECT COUNT(*) FROM oc_order')->fetch_row()[0]) exit(2);
 $db->query("INSERT INTO oc_order SET total=123.45, order_status_id=1, date_added=NOW(), date_modified=NOW()");
 $id=$db->insert_id;
 $db->query("INSERT INTO oc_order_product SET order_id=$id, product_id=40, name='stage3', quantity=1, total=123.45");
 $db->query("INSERT INTO oc_order_total SET order_id=$id, code='total', value=123.45");
 $db->query("INSERT INTO oc_order_history SET order_id=$id, order_status_id=1, date_added=NOW()");
 $db->query("UPDATE oc_setting SET value='RE3 QA' WHERE code='config' AND `key`='config_owner'");
}
$out['events']=$db->query("SELECT code FROM oc_event WHERE status=1 ORDER BY code")->fetch_all(MYSQLI_NUM);
$tables=['product','product_description','product_to_category','order','order_product','order_total','order_history','module','setting','extension_install','extension_path','extension','event','modification','layout_module'];
foreach($tables as $table){
 $rows=$db->query("SELECT * FROM oc_".$table)->fetch_all(MYSQLI_ASSOC);
 $all=array_map('serialize',$rows); sort($all);
 $out['tables'][$table]=[count($rows),hash('sha256',serialize($all))];
 if($table==='setting'){
  foreach($rows as $row){
   if($row['key']==='config_icon')$out['icon']=$row['value'];
   else $out['options'][$row['setting_id']]=hash('sha256',serialize($row));
   if($row['key']==='config_maintenance')$out['maintenance']=$row['value'];
  }
 }
 if($table==='extension_install')foreach($rows as $row)$out['packages'][$row['code']]=$row['version'];
}
$out['source']=$db->query("select version()")->fetch_row()[0];
if($db->query("show tables like 'oc_ocn_updater'")->num_rows){
 $out['phase']=$db->query("SELECT phase FROM oc_ocn_updater WHERE id=1")->fetch_row()[0]??'fresh';
}
echo json_encode($out);
"""
state=json.loads(subprocess.check_output(['docker','exec','-i','-e','UPGRADE_MODE='+mode,'re3-up-4394-web-1','php'],input=program.encode()))
files={}
for sub in ('admin','catalog','extension','image/catalog','system','index.php','cron.php','.htaccess'):
    path=upload/sub
    for f in (path.rglob('*') if path.is_dir() else [path]):
        name=f.relative_to(upload).as_posix()
        if name.startswith('system/storage/') and not name.startswith('system/storage/marketplace/'):continue
        if f.is_file():files[name]=hashlib.sha256(f.read_bytes()).hexdigest()
state['files']=files
v=json.loads((upload/'extension/ocn_admin/install.json').read_bytes())['version']
print(mode,state['source'],'phase',state.get('phase'),'admin',v,'packages',len(state['packages']),'files',len(files),'maintenance',state['maintenance'],'icon',state.get('icon'))
print('counts',[(k,state['tables'][k][0]) for k in ('product','order','order_product','module','setting')])
assert state['maintenance']=='0' and state['packages']['ocn_admin']==v and state['tables']['order'][0] and state['tables']['order_product'][0]
for p in (upload/'extension').glob('ocn_*/install.json'):
    meta=json.loads(p.read_bytes())
    assert state['packages'][meta['code']]==meta['version'],meta['code']
def fn(m):return base/('upgrade3-4394-'+m+'.json')
if mode!='seed':
    prev=json.loads(fn('seed' if mode=='baseline' else 'baseline').read_text())
    def diff(k):return sorted(i for i in set(prev[k])|set(state[k]) if prev[k].get(i)!=state[k].get(i))
    for k in ('tables','packages','options','files'):
        print(k,len(diff(k)),diff(k)[:15])
    assert not set(diff('tables')).intersection(['product','product_description','product_to_category','order','order_product','order_total','order_history','module','layout_module'])
    if mode=='baseline':assert all(i in state['options'] and state['options'][i]==h for i,h in prev['options'].items())
    if mode in ('applied','rolled'):assert not diff('options')
    if mode=='applied':
        assert state['phase']=='applied'
        expected={'ocn_admin_sidebar','re_no_promotion','re_no_featured','re_footer_version','re_retention_ui','re_retention_before','re_retention_after'}
        assert sorted([x[0] for x in state['events'] if x[0] in expected])==sorted(expected)
        assert all(event in state['events'] for event in prev['events'])
        print('7 new active events, previous active events retained')
        patch=upload/'extension/ocn_updater/system/library/patch.php'
        patchdata=json.loads(subprocess.check_output(['php','-r','echo json_encode(require $argv[1]);',str(patch)]))
        assert all(files.get(i)==r['to'] for i,r in patchdata.items())
        print('patch targets',len(patchdata),'OK')
    if mode=='rolled':assert not any(diff(k) for k in ('tables','packages','files')) and state['phase']=='rolled_back'
if mode in ('seed','baseline','applied','rolled'):
    assert not fn(mode).exists()
    fn(mode).write_text(json.dumps(state))
print('OK')
