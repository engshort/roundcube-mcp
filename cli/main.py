"""Roundcube MCP administrator CLI."""
import argparse
import json
import os
from pathlib import Path
import re
import shutil
import signal
import subprocess
import sys
import tempfile

TREE = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(TREE/'cli'))
import deploy
import host as h
import releases
from releases import require, Error
import storage as disk


def parser():
    root = argparse.ArgumentParser(prog='roundcube-mcp', description='Maintain Roundcube MCP')
    actions = root.add_subparsers(dest='command', required=True)
    for name, description in {
        'help':'Show this help', 'version':'Show installed CLI version', 'status':'Show service status',
        'doctor':'Check dependencies and installation (sudo for full checks)',
        'check-update':'Check for compatible releases', 'logs':'Show recent update logs',
        'backup':'Back up code, settings and MCP database tables', 'backups':'List backups',
        'restart':'Reload the web server and PHP-FPM', 'uninstall':'Remove MCP, retain data and 2FA',
        'configure':'Change rollout stage and attachment policy', 'update':'Install a signed update',
        'rollback':'Restore previous managed code or recover an interrupted operation',
        'auto-update':'Manage the systemd timer', 'install':'Install or adopt from verified release media'
    }.items():
        sub = actions.add_parser(name, help=description, description=description)
        sub.add_argument('--json', action='store_true')
        if name in ('install','configure','rollback','restart','update','uninstall','auto-update'):
            sub.add_argument('--yes', action='store_true', help='Accept planned changes')
        if name == 'install':
            sub.add_argument('--origin', help='Webmail hostname or HTTPS origin')
            sub.add_argument('--database', help='MariaDB database (default roundcube)')
            sub.add_argument('--web', choices=['nginx','apache2'])
            sub.add_argument('--mailbox', help='First allowed username (empty keeps MCP closed)')
            sub.add_argument('--enable-updates', action='store_true', help='Opt into scheduled updates after fresh installation')
            sub.add_argument('--vhost')
            sub.add_argument('--adopt', metavar='MANIFEST')
        if name == 'auto-update':
            sub.add_argument('action', choices=['status','enable','disable','configure','run'])
            sub.add_argument('--time', metavar='HH:MM')
            sub.add_argument('--delay', type=int, metavar='MINUTES')
        if name == 'update':
            sub.add_argument('--dry-run', action='store_true')
            sub.add_argument('--version', metavar='VERSION')
        if name == 'rollback':
            sub.add_argument('backup_id', nargs='?')
        if name in ('install','configure'):
            sub.add_argument('--stage', choices=list('01234'))
            sub.add_argument('--downloads', choices=['off','pilot','all'])
    return root


def unit_active(unit):
    """Keep unknown states distinct from a confirmed inactive unit."""
    denied = 'Permission denied querying systemd.'
    try:
        result = subprocess.run(['systemctl','is-active',unit], capture_output=True,
                                timeout=5, env={**os.environ,'LC_ALL':'C'})
    except PermissionError:
        return None, denied
    except (OSError, subprocess.TimeoutExpired):
        return None, 'Cannot reach systemd.'
    if result.returncode == 0:
        return True, None
    if any(s in result.stderr.lower() for s in (b'permission denied', b'access denied', b'operation not permitted')):
        return None, denied
    if result.returncode == 3 and result.stdout.strip() in (b'inactive', b'failed', b'activating', b'deactivating'):
        return False, None
    return None, 'Cannot determine unit state. Check systemctl status on the host.'


def auto_status():
    active, error = unit_active(h.TIMER)
    result = {'enabled':h.AUTO.is_file(), 'schedule':deploy.schedule(),
              'timer_active':active}
    if error:
        result['timer_error'] = error
    return result


def auto(args):
    override_dir = h.UNIT/(h.TIMER+'.d')
    override = override_dir/'schedule.conf'
    if args.action == 'disable':
        h.AUTO.unlink(missing_ok=True)
        h.system('disable','--now',h.TIMER)
        return auto_status()
    current = auto_status()
    if args.action == 'configure':
        schedule = current['schedule']
        time = args.time or deploy.prompt('Local time',schedule['time'])
        delay = args.delay if args.delay is not None else int(deploy.prompt('Random delay in minutes',str(schedule['delay'])))
        require(re.fullmatch('(?:[01][0-9]|2[0-3]):[0-5][0-9]',time) and 0 <= delay <= 1440,
                'Invalid time or delay.',2)
        override_dir.mkdir(mode=0o755, exist_ok=True)
        disk.atomic(override,f'[Timer]\nOnCalendar=\nOnCalendar=*-*-* {time}:00\nRandomizedDelaySec={delay}min\n',0o644)
        disk.save(h.ETC/'schedule.json', {'time':time,'delay':delay},0o644)
        h.system('daemon-reload')
        if current['enabled']:
            h.system('restart',h.TIMER)
    if args.action == 'enable' or current['enabled']:
        deploy.enable_updates()
    return auto_status()


def update(args, public, site=None):
    check = args.command == 'check-update'
    automatic = args.command == 'auto-update'
    dry = check or getattr(args,'dry_run',False)
    failed = disk.read(deploy.FAILED, []) if automatic else []
    runtime = h.platform()
    with tempfile.TemporaryDirectory() as work:
        candidate, skipped = releases.choose(Path(work), public['version'], runtime,
                                            getattr(args,'version',None), automatic, failed)
        result = {'current':public['version'],'skipped':skipped,'available':None}
        if not candidate:
            return result
        version, folder, prefix, sums, meta = candidate
        result.update(available=version, operations=['backup','verify schema','swap plugins and CLI',
                                                      'reload PHP-FPM','check webmail and OAuth'],
                      irreversible=meta['irreversible'])
        if check:
            return result
        tree = releases.package(folder, prefix, sums, version)
        if dry:
            h.check_source(tree)
            h.health(site)
            result['dry_run'] = True
            return result
        if not automatic:
            if meta['irreversible']:
                require(args.version and not args.yes, 'Review irreversible changes interactively.', 4)
            deploy.confirm(args, ('Irreversible migration. ' if meta['irreversible'] else '') + f"Update {public['version']} to {version}?")
            # Preserve other failures when committing a manual retry.
            failed = disk.read(deploy.FAILED, [])
        disk.save(deploy.FAILED, sorted(set(failed + [version])))
        result['backup'] = deploy.deploy(tree, site, public['version'], {})
        disk.save(deploy.FAILED,[v for v in failed if releases.semver(v) > releases.semver(version)])
        result['installed'] = version
        return result


def rollback(args, state, site):
    options = [(p,disk.read(p/'snapshot.json')) for p in disk.backups()]
    target = next(((p,d) for p,d in options
                   if d['version'] not in ('fresh',state['version'])
                   and (d['version'] != 'unmanaged' or args.backup_id)
                   and (not args.backup_id or args.backup_id == p.name)), None)
    require(target, 'No matching backup. Use an explicit ID to undo initial adoption.',4)
    path, data = target
    initial = data['version'] == 'unmanaged'
    paths = list(deploy.CODE)
    if initial:
        paths += [h.CONFIG,h.AUTO]
        local = h.CONF/'mcpcube-local.php'
        if data['files'][str(local)][1] is None and local.exists():
            require(state.get('adopted_local') == disk.digest(local),
                    'Local settings changed since adoption. Review before removal.',4)
            paths.append(local)
    deploy.confirm(args, ('Remove the CLI and restore pre-adoption code from ' if initial
                          else 'Restore code from ') + path.name + '?')
    def restore():
        if initial:
            h.AUTO.unlink(missing_ok=True)
            h.system('disable','--now',h.TIMER)
            disk.restore(path,[str(p) for p in paths if p != h.AUTO])
        else:
            disk.restore(path)
            disk.clean(disk.read(disk.INSTALLED)['files'])
    backup_id = deploy.transaction(site,state['version'],paths,restore)
    disk.save(deploy.FAILED,sorted(set(disk.read(deploy.FAILED,[]) + [state['version']])))
    return {'restored':data['version'],'backup':backup_id}


def configure(args, site, state):
    old = [p.read_text().strip() for p in deploy.FLAGS[:2]]
    stage = args.stage or (old[0] if args.downloads else deploy.prompt('Stage 0-4',old[0]))
    downloads = args.downloads or (old[1] if args.stage else deploy.prompt('Downloads off/pilot/all',old[1]))
    require(stage in list('01234') and downloads in ('off','pilot','all'), 'Invalid policy.',2)
    deploy.confirm(args, f'Apply stage {stage}, downloads {downloads} to all accounts?')
    def apply():
        for path, value in zip(deploy.FLAGS, [stage,downloads]):
            h.config_file(path,value+'\n')
    backup = deploy.transaction(site,state['version'],deploy.FLAGS[:2],apply)
    return {'stage':stage,'downloads':downloads,'backup':backup}


def uninstall(args, site, state):
    text = h.RC_CONFIG.read_text()
    require(text.splitlines().count(deploy.PLUGIN_LINE) == 1, 'Review Roundcube plugin registration first.')
    deploy.confirm(args,'Remove MCP and CLI, retaining 2FA, configuration, tables and backups?')
    paths = [p for p in deploy.CODE if p != h.FACTOR] + [h.RC_CONFIG,h.CONFIG,h.AUTO]
    def remove():
        h.AUTO.unlink(missing_ok=True)
        h.system('disable','--now',h.TIMER)
        st = h.RC_CONFIG.stat()
        h_rc = '\n'.join(line for line in text.splitlines() if line != deploy.PLUGIN_LINE)+'\n'
        disk.atomic(h.RC_CONFIG,h_rc,st.st_mode & 0o777,st.st_gid)
        h.run(['php','-l',h.RC_CONFIG])
        for path in paths:
            if path == h.RC_CONFIG:
                continue
            if path.is_dir():
                shutil.rmtree(path)
            else:
                path.unlink(missing_ok=True)
    backup = deploy.transaction(site,state['version'],paths,remove,after=False)
    return {'result':'removed MCP and CLI; retained 2FA, cleanup, web rules, policy and database','backup':backup}


def dispatch(args):
    cmd = args.command
    if cmd == 'version':
        return {'version':disk.read(TREE/'compatibility.json')['version']}
    if cmd == 'auto-update' and args.action == 'status':
        return auto_status()
    if cmd == 'logs':
        return {'log':h.run(['journalctl','--no-pager','-o','cat','-n','50','-u',h.SERVICE])}
    public = disk.read(h.PUBLIC)
    if cmd == 'status':
        require(public, 'Not installed.',4)
        states = {name:unit_active(name) for name in (public['web'],public['fpm'],'cron')}
        result = {**public,'services':{k:v for k,(v,_) in states.items()},'automatic':auto_status()}
        errors = {k:e for k,(_,e) in states.items() if e}
        if errors:
            result['service_errors'] = errors
        return result
    if cmd == 'doctor':
        runtime, fpm, web = h.dependencies()
        result = {**runtime,'fpm':fpm,'web_servers':web,'live_checks':'require sudo'}
        if os.geteuid() == 0:
            require(public, 'Not installed.',4)
            require(not disk.PENDING.exists(), 'Interrupted operation. Run rollback.',7)
            disk.clean(disk.read(disk.INSTALLED)['files'])
            h.health(disk.read(h.CONFIG))
            result.update(live_checks='passed',stage=deploy.FLAGS[0].read_text().strip(),
                          downloads=deploy.FLAGS[1].read_text().strip())
        return result
    if cmd == 'check-update':
        require(public, 'Not installed.',4)
        return update(args,public)
    require(os.geteuid() == 0, 'Run with sudo.',2)
    lock_fd = disk.lock()
    try:
        if disk.PENDING.exists():
            require(cmd == 'rollback', 'Interrupted operation. Run rollback first.',7)
            deploy.recover()
            return {'result':'recovered previous installation'}
        if cmd == 'install':
            require(TREE != h.LIB,'Use verified release media for installation.',2)
            disk.private(disk.STATE)
            return deploy.install(TREE,args)
        if cmd == 'backups':
            return {'backups':[{'id':p.name,'version':disk.read(p/'snapshot.json')['version']}
                               for p in disk.backups()]}
        public = disk.read(h.PUBLIC)
        state = disk.read(disk.INSTALLED)
        site = disk.read(h.CONFIG)
        require(state and site and public, 'Not installed.',4)
        if cmd == 'auto-update':
            if args.action == 'disable':
                return auto(args)
            if args.action == 'run' and not h.AUTO.exists():
                return {'result':'disabled'}
        if cmd == 'backup':
            folder = deploy.backup(site,state['version'])
            disk.prune()
            return {'backup':folder.name}
        disk.clean(state['files'])
        require(public['version'] == state['version'], 'Inconsistent installed version.', 4)
        if cmd == 'auto-update' and args.action != 'run':
            return auto(args)
        if cmd in ('auto-update','update'):
            return update(args,public,site)
        if cmd == 'rollback':
            return rollback(args,state,site)
        if cmd == 'configure':
            return configure(args,site,state)
        if cmd == 'restart':
            deploy.confirm(args,'Reload web server and PHP-FPM?')
            h.reload(site,True)
            h.health(site)
            return {'result':'reloaded'}
        if cmd == 'uninstall':
            return uninstall(args,site,state)
        raise Error('Unknown command.',2)
    finally:
        os.close(lock_fd)


def main():
    os.umask(0o077)
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(143))
    cli = parser()
    args = cli.parse_args()
    if args.command == 'help':
        cli.print_help()
        return 0
    try:
        result = dispatch(args)
        if args.json:
            print(json.dumps(result))
        else:
            for key, value in result.items():
                print(key, '=', json.dumps(value) if isinstance(value,(dict,list)) else
                      'unknown' if key == 'timer_active' and value is None else value)
        return 0
    except (Exception, KeyboardInterrupt) as exc:
        # Never pass subprocess output, local policy contents or tokens to journald.
        code = exc.code if isinstance(exc, Error) else 1
        message = str(exc) if isinstance(exc,Error) else type(exc).__name__ + ' during ' + args.command
        print(json.dumps({'error':message,'code':code}) if args.json else message, file=sys.stderr)
        return code


if __name__ == '__main__':
    sys.exit(main())
