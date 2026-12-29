"""Isolated filesystem + service doubles. No live services or accounts."""
import io
import sqlite3
import subprocess
from pathlib import Path
import shutil
import sys
import tarfile
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0,str(ROOT/'cli'))
import main
import host as h
import deploy as d
import storage as disk
import releases as r


class Maintenance(unittest.TestCase):
    def setUp(self):
        work = tempfile.TemporaryDirectory()
        self.addCleanup(work.cleanup)
        self.root = Path(work.name)
        self.site = dict(origin='https://webmail.example.test',web='nginx',fpm='php8.4-fpm',database='roundcube')
        self.platform = {'php':'8.4','roundcube':'1.6'}
        def local(p):
            return self.root/p.relative_to('/')
        for module in (disk,h,d,r):
            for name, value in vars(module).items():
                if isinstance(value,Path):
                    dest = local(value)
                    dest.parent.mkdir(parents=True,exist_ok=True)
                    self.mock(module,name,dest)
                if isinstance(value,list) and value and isinstance(value[0],Path):
                    self.mock(module,name,list(map(local,value)))
        disk.STATE.chmod(0o700)
        h.RC_CONFIG.write_text('<?php\n')
        h.ETC.mkdir(exist_ok=True)
        h.UNIT.mkdir(exist_ok=True)
        r.KEY.write_text('fixture')
        self.tree = self.root/'src'
        for part in ('plugins','config','cli'):
            shutil.copytree(ROOT/part,self.tree/part)
        self.version('2.1.0')
        self.mock(main,'TREE',self.tree)
        self.mock(h,'dependencies',lambda:(self.platform,self.site['fpm'],['nginx','apache2']))
        self.mock(h,'platform',lambda:self.platform)
        self.mock(h,'health',lambda *a:None)
        self.mock(h,'reload',lambda *a:None)
        self.mock(h,'system',lambda *a:None)
        self.mock(h,'run',lambda *a,**kw:None)
        self.mock(h,'schema',lambda s:[])
        self.mock(h,'migrate',lambda *a:None)
        self.mock(h,'check_source',lambda t:None)
        self.mock(h,'dump',lambda s,p:p.write_text('synthetic'))
        self.mock(h,'runtime_files',lambda *a:{})
        self.mock(h,'web_files',lambda *a:{self.root/'site.conf':'include'})
        self.mock(d,'web_config',lambda *a:{})
        self.mock(r,'versions',lambda _:['3.0.0','2.3.0','2.2.0','2.1.1'])
        self.mock(r,'metadata',lambda folder,v:('',{},self.meta(v)))
        self.mock(r,'package',lambda *args:self.version(args[-1]))
        self.mock(main.os,'geteuid',lambda:0)
        self.mock(h,'config_file',lambda path,content:disk.atomic(path,content,0o640))
        self.addCleanup(patch.stopall)

    def mock(self,obj,name,value):
        patch.object(obj,name,value).start()

    def meta(self,version):
        data = disk.read(ROOT/'compatibility.json')
        data['version'] = version
        if version == '2.3.0':
            data['php'] = ['9.0']
        if version == '2.2.0':
            data['irreversible'] = True
        return data

    def version(self,version):
        disk.save(self.tree/'compatibility.json',self.meta(version))
        (self.tree/'plugins/mcpcube/VERSION').write_text(version+'\n')
        return self.tree

    def cli(self,line):
        return main.dispatch(main.parser().parse_args(line.split()))

    def fresh(self,web='nginx'):
        return self.cli('install --yes --web '+web+' --origin https://webmail.example.test '
                        '--database roundcube --mailbox pilot@example.test')

    def wizard(self, answers):
        output = io.StringIO()
        with patch('builtins.input', side_effect=answers), patch('sys.stderr',output):
            self.cli('install')
        return output.getvalue()

    def test_wizard(self):
        transcript = self.wizard(['http://bad.test','Webmail.Example.Test/', 'bad', 'apache2',
                                  'bad-name','', "a'b", 'pilot@example.test', '9','2','pilot','yes','y'])
        self.assertIn('Review installation', transcript)
        self.assertNotIn('pilot@example.test',transcript)
        self.assertEqual(disk.read(h.CONFIG), {**self.site,'web':'apache2'})
        self.assertEqual(d.FLAGS[0].read_text(), '2\n')
        self.assertEqual(d.FLAGS[1].read_text(), 'pilot\n')
        self.assertIn("'download_pilot' => ['pilot@example.test']", h.POLICY.read_text())
        self.assertEqual(disk.read(h.AUTO), {'time':'03:00','delay':30})
        key = h.KEY.read_bytes()
        self.assertEqual(self.wizard([]), '')
        self.assertEqual(h.KEY.read_bytes(), key)
        self.assertTrue(h.AUTO.is_file())

    def test_wizard_cancel_and_defaults(self):
        values = ['webmail.example.test','','','','','','']
        with self.assertRaisesRegex(r.Error,'Cancelled'):
            self.wizard(values+[''])
        self.assertFalse(any(p.exists() for p in (h.KEY,h.MCP,h.POLICY,h.AUTO,disk.PENDING)))
        self.wizard(values+['y'])
        self.assertEqual(disk.read(h.CONFIG),self.site)
        self.assertIn("'mailboxes' => []",h.POLICY.read_text())
        self.assertEqual([p.read_text().strip() for p in d.FLAGS], ['0','off',''])
        self.assertFalse(h.AUTO.exists())

    def test_unattended_and_timer_failure(self):
        with patch('builtins.input',side_effect=AssertionError):
            with self.assertRaisesRegex(r.Error,'--origin'):
                self.cli('install --yes')
            with patch.object(h,'system',side_effect=r.Error('systemd unavailable')):
                with self.assertRaisesRegex(r.Error,'Installation completed'):
                    self.cli('install --yes --origin webmail.example.test --web nginx --stage 3 --enable-updates')
        self.assertTrue(h.MCP.exists())
        self.assertEqual(d.FLAGS[0].read_text(),'3\n')
        self.assertFalse(h.AUTO.exists())

    def test_unit_status(self):
        self.fresh()
        h.AUTO.touch()
        for code,out,err,expected in [(0,b'active',b'',True),(3,b'inactive',b'',False),
                                      (3,b'failed',b'',False),(1,b'',b'no bus',None),
                                      (3,b'',b'private: Operation not permitted',None)]:
            response = subprocess.CompletedProcess([],code,out,err)
            with patch('subprocess.run',return_value=response):
                result = self.cli('status')
                self.assertIs(result['services']['nginx'],expected)
                self.assertEqual('service_errors' in result,expected is None)
                timer = result['automatic']
                self.assertTrue(timer['enabled'])
                self.assertIs(timer['timer_active'],expected)
                self.assertEqual('timer_error' in timer,expected is None)
                self.assertNotIn('private',str(result))
        for exc in (PermissionError(),FileNotFoundError(),subprocess.TimeoutExpired('systemctl',5)):
            with patch('subprocess.run',side_effect=exc):
                timer = self.cli('auto-update status --json')
                self.assertIsNone(timer['timer_active'])
                self.assertEqual('Permission denied' in timer['timer_error'],isinstance(exc, PermissionError))

    def test_lifecycle(self):
        self.fresh()
        key = h.KEY.read_bytes()
        self.assertEqual(self.fresh()['result'],'already installed')
        self.cli('configure --stage 4 --downloads all --yes')
        disk.save(d.FAILED,['2.1.1','2.1.2'])
        state = disk.digest(disk.STATE)
        self.assertTrue(self.cli('update --dry-run')['dry_run'])
        self.assertEqual(disk.digest(disk.STATE),state)
        self.assertEqual(self.cli('update --version 2.1.1 --yes')['installed'],'2.1.1')
        self.assertEqual(disk.read(d.FAILED),['2.1.2'])
        self.assertEqual(self.cli('rollback --yes')['restored'],'2.1.0')
        self.assertEqual(h.KEY.read_bytes(),key)
        self.assertEqual(d.FLAGS[0].read_text(),'4\n')
        self.assertEqual(d.FLAGS[1].read_text(),'all\n')
        for _ in range(6):
            self.cli('backup')
        self.assertEqual(len(disk.backups()),5)
        self.cli('uninstall --yes')
        self.assertFalse(h.MCP.exists())
        self.assertTrue(h.FACTOR.exists() and h.KEY.read_bytes()==key)
        self.assertIn(d.FACTOR_LINE,h.RC_CONFIG.read_text())

    def test_adoption(self):
        for plugin in (h.MCP,h.FACTOR):
            shutil.copytree(self.tree/'plugins'/plugin.name,plugin)
        (h.MCP/'VERSION').write_text('2.0.0')
        h.KEY.write_bytes(d.base64.b64encode(b'a'*32))
        h.POLICY.write_text('configured')
        for path, value in zip(d.FLAGS,['4','all','pilot@example.test']):
            path.write_text(value)
        profile = self.root/'adoption.json'
        local = self.root/'mcpcube-local.php'
        local.write_text('<?php return [];')
        disk.save(profile, {'plugins':{p.name:disk.digest(p) for p in (h.MCP,h.FACTOR)},
                            'policy':disk.digest(h.POLICY),'local':disk.digest(local)})
        with self.assertRaisesRegex(r.Error,'Unknown local changes'):
            self.fresh()
        result = self.cli('install --web nginx --yes --origin https://webmail.example.test '
                          '--database roundcube --adopt '+str(profile))
        self.assertEqual(d.FLAGS[0].read_text(),'4')
        self.assertTrue((h.CONF/local.name).exists())
        self.cli('rollback --yes '+result['backup'])
        self.assertFalse(h.BIN.exists() or (h.CONF/local.name).exists())
        self.assertEqual((h.MCP/'VERSION').read_text(),'2.0.0')
        self.assertEqual(d.FLAGS[1].read_text(),'all')

    def test_failure_recovery(self):
        self.fresh('apache2')
        state = disk.read(disk.INSTALLED)
        with patch.object(h,'health',side_effect=[None, r.Error('failed probe'),None]):
            with self.assertRaisesRegex(r.Error,'failed probe'):
                self.cli('update --yes')
        disk.clean(state['files'])
        self.assertFalse(disk.PENDING.exists())
        with patch.object(h,'migrate',side_effect=r.Error('failed SQL')):
            with self.assertRaisesRegex(r.Error,'failed SQL'):
                self.cli('update --yes')
        disk.clean(state['files'])
        self.assertFalse(disk.PENDING.exists())
        folder = d.backup(self.site,'2.1.0')
        disk.save(disk.PENDING,dict(site=self.site, id=folder.name,paths=[str(h.MCP)],web=False,enabled=True))
        (h.MCP/'VERSION').write_text('interrupted')
        with self.assertRaisesRegex(r.Error,'Interrupted'):
            self.cli('update --yes')
        self.cli('rollback --yes')
        disk.clean(state['files'])

    def test_unprivileged_check_update(self):
        disk.save(h.PUBLIC, {'version':'2.1.0'}, 0o644)
        with patch.object(main.os, 'geteuid', return_value=1000), \
                patch.object(disk, 'read', wraps=disk.read) as read:
            self.assertEqual(self.cli('check-update')['available'], '2.1.1')
            for call in read.call_args_list:
                self.assertNotIn(disk.STATE, call.args[0].parents)
            with self.assertRaisesRegex(r.Error, 'Run with sudo'):
                self.cli('update --yes')

    def test_timer(self):
        self.mock(main,'unit_active',lambda name:(h.AUTO.exists(),None))
        self.fresh()
        self.assertEqual(self.cli('auto-update run')['result'],'disabled')
        self.cli('auto-update enable')
        self.cli('auto-update configure --time 02:15 --delay 8')
        self.assertEqual(disk.read(h.AUTO)['time'],'02:15')
        disk.save(d.FAILED,['2.1.1'])
        check = self.cli('auto-update run')
        self.assertIsNone(check['available'])
        self.assertEqual(len(check['skipped']),4)
        d.FAILED.unlink()
        self.assertEqual(self.cli('auto-update run')['installed'],'2.1.1')
        self.cli('auto-update disable')
        self.assertFalse(h.AUTO.exists())

    def test_lock_and_local_changes(self):
        self.fresh()
        fd = disk.lock()
        try:
            with self.assertRaisesRegex(r.Error,'Another installation'):
                self.cli('backup')
        finally:
            main.os.close(fd)
        (h.MCP/'change.php').touch()
        with self.assertRaisesRegex(r.Error,'Locally changed'):
            self.cli('update --yes')

    def test_signature_and_archive(self):
        folder = self.root/'download'
        folder.mkdir()
        (folder/'SHA256SUMS').write_text('untrusted')
        with patch('subprocess.run') as cmd:
            cmd.return_value.returncode = 1
            with self.assertRaisesRegex(r.Error,'signature'):
                r.checksums(folder,'2.1.0')
        archive = folder/'a.tar.gz'
        for name,kind in [('../out',tarfile.REGTYPE),('/tmp/out',tarfile.REGTYPE),
                          ('link',tarfile.SYMTYPE),('hard',tarfile.LNKTYPE),('fifo',tarfile.FIFOTYPE)]:
            with tarfile.open(archive,'w:gz') as pkg:
                item = tarfile.TarInfo(name)
                item.type = kind
                pkg.addfile(item,io.BytesIO(b''))
            with self.assertRaisesRegex(r.Error,'Unsafe release archive'):
                r.extract(archive,folder/'dest')
            shutil.rmtree(folder/'dest')
        with self.assertRaisesRegex(r.Error,'Checksum mismatch'):
            r.verify(archive,{archive.name:'0'*64})

    def test_schema(self):
        db = sqlite3.connect(':memory:')
        db.executescript((ROOT/'tests/fixture.sql').read_text())
        db.executescript((ROOT/'migration-002.sql').read_text())
        rows = ['users\tuser_id']
        for suffix in h.TABLES:
            rows.extend(f'mcpcube_{suffix}\t{col[1]}' for col in db.execute(f'PRAGMA table_info(mcpcube_{suffix})'))
        db.close()
        with patch.object(h,'sql',return_value='\n'.join(rows)):
            self.assertEqual(len(schema_impl(self.site)),7)
        for name in ('passkeys', 'challenges'):
            rows.extend(f'mcpcube_{name}\t{col}' for col in h.TABLES[name].split())
        with patch.object(h,'sql',return_value='\n'.join(rows)):
            self.assertEqual(len(schema_impl(self.site)),9)
        with patch.object(h,'sql',return_value='\n'.join(rows[:-1])):
            with self.assertRaisesRegex(r.Error,'Unexpected schema'):
                schema_impl(self.site)


schema_impl = h.schema
if __name__ == '__main__':
    unittest.main(verbosity=2)
