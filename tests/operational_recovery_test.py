import hashlib
import importlib.util
import io
import json
import os
from pathlib import Path
import subprocess
import tarfile
import tempfile
import unittest
from unittest.mock import patch
from types import SimpleNamespace

ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location('recovery', ROOT / 'resources/operations/recovery.py')
recovery = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(recovery)


class OperationalRecoveryTest(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix='kardorost-recovery-test-')
        self.directory = Path(self.temporary.name)
        self.key = self.directory / 'passphrase'
        self.key.write_text('independent-synthetic-backup-key-1234567890\n')
        self.key.chmod(0o600)

    def tearDown(self):
        self.temporary.cleanup()

    def tar(self, members, name='storage.tar'):
        path = self.directory / name
        with tarfile.open(path, 'w:') as archive:
            for filename, content, kind in members:
                member = tarfile.TarInfo(filename)
                member.mode = 0o640
                member.type = kind
                member.size = len(content) if kind == tarfile.REGTYPE else 0
                if kind in (tarfile.SYMTYPE, tarfile.LNKTYPE):
                    member.linkname = '/outside/private'
                archive.addfile(member, io.BytesIO(content) if member.isfile() else None)
        return path

    def test_generated_key_is_private_independent_and_never_printed_or_overwritten(self):
        target = self.directory / 'fresh.key'
        command = ['python3', str(ROOT / 'resources/operations/recovery.py'), 'generate-key', '--output', str(target)]
        result = subprocess.run(command, capture_output=True, text=True)
        self.assertEqual(result.returncode, 0)
        secret = target.read_text().strip()
        self.assertGreaterEqual(len(secret), 48)
        self.assertEqual(target.stat().st_mode & 0o777, 0o600)
        self.assertNotIn(secret, result.stdout + result.stderr)
        self.assertNotEqual(subprocess.run(command, capture_output=True).returncode, 0)
        self.assertEqual(target.read_text().strip(), secret)

    def test_private_inputs_reject_other_readable_file_and_symlink(self):
        self.key.chmod(0o644)
        with self.assertRaises(recovery.RecoveryError):
            recovery.private_file(self.key)
        self.key.chmod(0o600)
        link = self.directory / 'link'
        link.symlink_to(self.key)
        with self.assertRaises(OSError):
            recovery.private_file(link)

    def test_bounded_stream_rejects_oversized_plaintext(self):
        with self.assertRaises(recovery.RecoveryError):
            recovery.bounded_copy(io.BytesIO(b'x' * 33), io.BytesIO(), 32)

    def test_storage_hashes_include_unicode_paths_and_file_contents(self):
        path = self.tar([('.', b'', tarfile.DIRTYPE), ('./support-private/فایل.txt', b'private-content', tarfile.REGTYPE)])
        self.assertEqual(recovery.storage_index(path, 1024), {'support-private/فایل.txt': {'size': 15, 'sha256': hashlib.sha256(b'private-content').hexdigest()}})

    def test_storage_rejects_traversal_absolute_control_and_windows_paths(self):
        for index, name in enumerate(('../outside', '/absolute', './a/../../out', 'a\\b', 'bad\nname')):
            with self.subTest(name=repr(name)):
                path = self.tar([(name, b'private', tarfile.REGTYPE)], f'bad-{index}.tar')
                with self.assertRaises(recovery.RecoveryError):
                    recovery.storage_index(path, 1024)

    def test_storage_rejects_symlinks_hardlinks_devices_and_fifos(self):
        for index, kind in enumerate((tarfile.SYMTYPE, tarfile.LNKTYPE, tarfile.CHRTYPE, tarfile.FIFOTYPE)):
            with self.subTest(kind=kind):
                path = self.tar([('private', b'', kind)], f'link-{index}.tar')
                with self.assertRaises(recovery.RecoveryError):
                    recovery.storage_index(path, 1024)

    def test_storage_rejects_duplicate_normalized_paths_and_file_parent(self):
        for index, members in enumerate(([('./private', b'a', tarfile.REGTYPE), ('private', b'b', tarfile.REGTYPE)],
                                         [('private', b'a', tarfile.REGTYPE), ('private/file', b'b', tarfile.REGTYPE)])):
            path = self.tar(members, f'duplicate-{index}.tar')
            with self.assertRaises(recovery.RecoveryError):
                recovery.storage_index(path, 1024)

    def test_storage_rejects_excessive_payload_and_special_permissions(self):
        path = self.tar([('private', b'12345', tarfile.REGTYPE)])
        with self.assertRaises(recovery.RecoveryError):
            recovery.storage_index(path, 4)
        with tarfile.open(self.directory / 'special.tar', 'w:') as archive:
            member = tarfile.TarInfo('suid');member.mode = 0o4755;member.size = 1
            archive.addfile(member, io.BytesIO(b'a'))
        with self.assertRaises(recovery.RecoveryError):
            recovery.storage_index(self.directory / 'special.tar', 1024)

    def test_gpg_roundtrip_is_private_and_wrong_key_tampering_and_limit_fail(self):
        source = self.directory / 'plain';source.write_bytes(b'synthetic private Persian data ' * 5000)
        encrypted = self.directory / 'snapshot.gpg'
        recovery.gpg(source, encrypted, self.key)
        self.assertEqual(encrypted.stat().st_mode & 0o777, 0o600)
        self.assertNotIn(b'synthetic private', encrypted.read_bytes())
        restored = self.directory / 'restored'
        recovery.gpg(encrypted, restored, self.key, decrypt=True)
        self.assertEqual(restored.read_bytes(), source.read_bytes())
        wrong = self.directory / 'wrong';wrong.write_text('another-independent-backup-passphrase-1234567890');wrong.chmod(0o600)
        with self.assertRaises(recovery.RecoveryError):
            recovery.gpg(encrypted, self.directory / 'wrong-output', wrong, decrypt=True)
        damaged = bytearray(encrypted.read_bytes());damaged[-10] ^= 32
        corrupt = self.directory / 'corrupt';corrupt.write_bytes(damaged)
        with self.assertRaises(recovery.RecoveryError):
            recovery.gpg(corrupt, self.directory / 'corrupt-output', self.key, decrypt=True)
        with self.assertRaises(recovery.RecoveryError):
            recovery.gpg(encrypted, self.directory / 'limited-output', self.key, decrypt=True, limit=100)

    def test_nested_archive_roundtrip_checks_manifest_and_hashes_before_restore(self):
        storage = self.tar([('private/file', b'private', tarfile.REGTYPE)])
        dump = self.directory / 'database.dump';dump.write_bytes(b'PGDMP-synthetic-not-a-real-dump')
        manifest = {'format': 1, 'postgres_major': 17, 'sha256': {p.name: recovery.digest(p) for p in (storage, dump)},
                    'files': recovery.storage_index(storage, 1024)}
        (self.directory / 'manifest.json').write_text(json.dumps(manifest))
        outer = self.directory / 'snapshot.tar'
        with tarfile.open(outer, 'w:') as archive:
            for name in ('manifest.json', 'database.dump', 'storage.tar'):
                archive.add(self.directory / name, arcname=name)
        extracted = self.directory / 'unpacked';extracted.mkdir()
        self.assertEqual(recovery.read_archive(outer, extracted, 1024 * 1024), manifest)
        manifest['sha256']['storage.tar'] = '0' * 64
        (self.directory / 'manifest.json').write_text(json.dumps(manifest))
        with tarfile.open(outer, 'w:') as archive:
            for name in ('manifest.json', 'database.dump', 'storage.tar'):
                archive.add(self.directory / name, arcname=name)
        rejected = self.directory / 'rejected';rejected.mkdir()
        with self.assertRaises(recovery.RecoveryError):
            recovery.read_archive(outer, rejected, 1024 * 1024)

    def test_outer_archive_never_extracts_unexpected_paths_or_links(self):
        for index, member in enumerate([('../outside', b'x', tarfile.REGTYPE), ('manifest.json', b'', tarfile.SYMTYPE)]):
            path = self.tar([member], f'outer-{index}.tar')
            target = self.directory / f'out-{index}';target.mkdir()
            with self.assertRaises(recovery.RecoveryError):
                recovery.read_archive(path, target, 1024)
            self.assertEqual(list(target.iterdir()), [])

    def timing_manifest(self):
        return {'format': 2, 'quiesced_at': '2026-11-16T01:00:00+00:00',
                'external_reconciliation_from': '2026-11-16T01:00:00+00:00',
                'snapshot_completed_at': '2026-11-16T01:00:05+00:00',
                'source_restart_acknowledged_at': '2026-11-16T01:00:10+00:00',
                'created_at': '2026-11-16T01:00:20+00:00'}

    def test_reconciliation_begins_at_quiescence_instead_of_later_archive_creation(self):
        manifest = self.timing_manifest()
        window = recovery.reconciliation_window(manifest)
        self.assertEqual(window['external_reconciliation_from_utc'], manifest['quiesced_at'])
        self.assertNotEqual(window['external_reconciliation_from_utc'], manifest['created_at'])
        manifest['snapshot_completed_at'] = '2026-11-16T04:30:05+03:30'
        self.assertEqual(recovery.reconciliation_window(manifest)['snapshot_completed_at_utc'], '2026-11-16T01:00:05+00:00')

    def test_recovery_rejects_missing_naive_reversed_or_shifted_snapshot_boundaries(self):
        for field, value in [('format', 3), ('format', True), ('quiesced_at', None), ('snapshot_completed_at', '2026-11-16T01:00:05'),
                             ('source_restart_acknowledged_at', '2026-11-16T00:00:00+00:00'),
                             ('external_reconciliation_from', '2026-11-16T01:00:20+00:00'),
                             ('created_at', 'not-a-date')]:
            with self.subTest(field=field):
                manifest = self.timing_manifest();manifest[field] = value
                with self.assertRaises(recovery.RecoveryError):
                    recovery.reconciliation_window(manifest)

    def test_legacy_archive_has_no_invented_safe_reconciliation_cutoff(self):
        window = recovery.reconciliation_window({'format': 1, 'created_at': '2026-11-16T01:00:20+00:00'})
        self.assertIsNone(window['external_reconciliation_from_utc'])
        self.assertIsNone(window['snapshot_completed_at_utc'])

    def test_failed_database_snapshot_restarts_exact_previously_running_source_services(self):
        class BrokenSource:
            settings = {'DB_DATABASE': 'synthetic'}
            key_hash = 'safe-test-fingerprint'
            image_id = 'sha256:synthetic'
            stopped = False
            restarted = None

            def running(self):
                return {'postgres'} if self.stopped else {'postgres', 'app', 'web'}

            def require_capacity(self, services, one_off=False):
                pass

            def pg_version(self):
                pass

            def run(self, command):
                if command[0] == 'exec':
                    return self.key_hash
                if command[0] == 'stop':
                    self.stopped = True
                if command[0] == 'start':
                    self.restarted = command[1:]
                    self.stopped = False
                return ''

            def pg(self, command, output=None):
                raise recovery.RecoveryError('Synthetic database stream interruption.')

        source = BrokenSource()
        args = SimpleNamespace(env_file=self.directory / 'unused.env', passphrase_file=self.key,
                               output=self.directory / 'never-published.gpg', max_bytes=1024 * 1024)
        with patch.object(recovery, 'Composition', return_value=source), patch.object(recovery, 'independent_key'):
            with self.assertRaises(recovery.RecoveryError):
                recovery.backup(args)
        self.assertEqual(set(source.restarted), {'app', 'web'})
        self.assertFalse(source.stopped)
        self.assertFalse(args.output.exists())

    def test_local_operation_lock_refuses_overlapping_operation(self):
        lock = self.directory / 'root';lock.mkdir()
        previous = recovery.ROOT
        recovery.ROOT = lock
        try:
            with recovery.operation_lock():
                with self.assertRaises(recovery.RecoveryError):
                    with recovery.operation_lock():
                        pass
            with recovery.operation_lock():
                pass
        finally:
            recovery.ROOT = previous


class ContainerCapacityTest(unittest.TestCase):
    MIB = 1024 ** 2

    def composition(self, existing=None, driver='vfs', sizes=None):
        composition = object.__new__(recovery.Composition)
        composition.base = ['docker', 'compose', '--env-file', 'PRIVATE_ENV_NOT_FOR_LOGS']
        composition.environment = {'DOCKER_HOST': 'unix:///var/run/docker.sock'}
        composition.config = {'services': {service: {'image': service + ':new'} for service in ('app', 'web', 'postgres')}}
        composition.commands = []
        composition.metadata = {'app': 100 * self.MIB, 'web': 10 * self.MIB, 'postgres': 50 * self.MIB, **(sizes or {})}
        composition.existing = existing or {}
        composition.container_labels = {}

        def docker(command, **options):
            composition.commands.append(command)
            if command[0] == 'info':
                return json.dumps({'driver': driver, 'root': '/var/lib/docker'})
            if command[:2] == ['image', 'inspect']:
                service = command[-1].split(':')[0]
                return json.dumps({'id': 'sha256:' + service, 'bytes': composition.metadata[service]})
            if command[:2] == ['container', 'inspect']:
                service = command[-1].removesuffix('-container')
                return json.dumps({'image': composition.existing[service], 'hash': hashlib.sha256(service.encode()).hexdigest(),
                                   'oneoff': 'False', **composition.container_labels})
            if command[:2] == ['context', 'inspect']:
                return json.dumps('unix:///var/run/docker.sock')
            raise AssertionError('Unexpected diagnostic command')

        def execute(command, **options):
            composition.commands.append(command)
            if command[len(composition.base):len(composition.base) + 3] == ['ps', '--all', '-q']:
                service = command[-1]
                return service + '-container' if service in composition.existing else ''
            if command[len(composition.base):len(composition.base) + 2] == ['config', '--hash']:
                return command[-1] + ' ' + hashlib.sha256(command[-1].encode()).hexdigest()
            return 'EXECUTED'

        composition.docker = docker
        composition.execute = execute
        return composition

    def test_readonly_capacity_context_does_not_require_unrelated_application_image(self):
        configuration = {'services': {'app': {'image': 'app:not-built', 'environment': {
            'DB_HOST': 'postgres', 'DB_CONNECTION': 'pgsql', 'DB_DATABASE': 'synthetic', 'APP_KEY': 'software-only'}}}}
        with patch.object(recovery, 'private_file', return_value=io.BytesIO(b'SOFTWARE_ONLY_ENV')), \
                patch.object(recovery.Composition, 'run', return_value=json.dumps(configuration)), \
                patch.object(recovery.Composition, 'docker', side_effect=AssertionError('Unrelated image must not be inspected')):
            context = recovery.Composition(Path('/tmp/synthetic-unused.env'), inspect_application_image=False)
        self.assertIsNone(context.image_id)

    def test_exact_combined_budget_includes_two_vfs_copies_allocation_margin_and_reserve(self):
        composition = self.composition()
        required = 400 * self.MIB + recovery.VFS_RESERVE_BYTES
        with patch.object(recovery.shutil, 'disk_usage', return_value=SimpleNamespace(free=required)):
            result = composition.require_capacity(['postgres', 'app', 'web'])
        self.assertEqual(result['required_free_bytes'], required)
        self.assertEqual(result['new_container_services'], ['postgres', 'app', 'web'])

    def test_insufficient_disk_stops_before_compose_up_and_does_not_log_private_configuration(self):
        composition = self.composition()
        with patch.object(recovery.shutil, 'disk_usage', return_value=SimpleNamespace(free=1)):
            with self.assertRaises(recovery.RecoveryError) as error:
                composition.run(['up', '-d', '--no-build', 'app', 'web'])
        self.assertIn('No container creation was attempted', str(error.exception))
        self.assertNotIn('PRIVATE_ENV_NOT_FOR_LOGS', str(error.exception))
        self.assertFalse(any(command[len(composition.base):len(composition.base) + 1] == ['up']
                             for command in composition.commands))

    def test_retained_same_image_container_including_stopped_container_needs_no_new_copies(self):
        composition = self.composition(existing={'app': 'sha256:app'})
        with patch.object(recovery.shutil, 'disk_usage', side_effect=AssertionError('No copies to measure')):
            result = composition.require_capacity(['app'])
        self.assertEqual(result['required_free_bytes'], 0)
        self.assertEqual(result['new_container_services'], [])

    def test_same_image_with_changed_configuration_or_oneoff_label_still_needs_fresh_copies(self):
        for labels in [{'hash': 'changed'}, {'oneoff': 'True'}, {'hash': None}, {'oneoff': None}]:
            with self.subTest(labels=labels):
                composition = self.composition(existing={'app': 'sha256:app'})
                composition.container_labels = labels
                with patch.object(recovery.shutil, 'disk_usage', return_value=SimpleNamespace(free=1)):
                    with self.assertRaises(recovery.RecoveryError):
                        composition.run(['up', '-d', 'app'])
                self.assertFalse(any('up' in command for command in composition.commands))

    def test_image_replacement_and_one_off_commands_budget_new_copies(self):
        for existing, one_off in [({'app': 'sha256:old'}, False), ({'app': 'sha256:app'}, True)]:
            with self.subTest(existing=existing, one_off=one_off):
                composition = self.composition(existing=existing)
                with patch.object(recovery.shutil, 'disk_usage', return_value=SimpleNamespace(free=10 ** 10)):
                    result = composition.require_capacity(['app'], one_off=one_off)
                self.assertEqual(result['required_free_bytes'], 250 * self.MIB + recovery.VFS_RESERVE_BYTES)
                self.assertEqual(result['new_container_services'], ['app'])

    def test_force_recreate_is_not_mistaken_for_reuse(self):
        composition = self.composition(existing={'app': 'sha256:app'})
        with patch.object(recovery.shutil, 'disk_usage', return_value=SimpleNamespace(free=1)):
            with self.assertRaises(recovery.RecoveryError):
                composition.run(['up', '-d', '--force-recreate', 'app'])
        self.assertFalse(any('--force-recreate' in command for command in composition.commands))

    def test_force_recreate_boolean_flag_and_restore_scratch_app_are_counted(self):
        composition = self.composition(existing={'app': 'sha256:app', 'postgres': 'sha256:postgres'})
        with patch.object(recovery.shutil, 'disk_usage', return_value=SimpleNamespace(free=10 ** 10)):
            report = composition.require_capacity(['postgres', 'app'], fresh_services=('app',))
        self.assertEqual(report['new_container_services'], ['app'])
        with patch.object(recovery.shutil, 'disk_usage', return_value=SimpleNamespace(free=1)):
            with self.assertRaises(recovery.RecoveryError):
                composition.run(['up', '--force-recreate=true', 'app'])

    def test_run_service_is_not_confused_with_option_value_or_command_payload(self):
        composition = self.composition()
        command = ['run', '--no-deps', '--rm', '--name', 'web', '--entrypoint', 'app', 'postgres', 'app', 'web']
        with patch.object(composition, 'require_capacity') as capacity:
            self.assertEqual(composition.run(command), 'EXECUTED')
        capacity.assert_called_once_with(['postgres'], one_off=True)

    def test_dependencies_are_included_before_any_creation_and_no_deps_is_honored(self):
        composition = self.composition()
        composition.config['services']['web']['depends_on'] = {'app': {'condition': 'service_healthy'}}
        composition.config['services']['app']['depends_on'] = {'postgres': {'condition': 'service_healthy'}}
        with patch.object(composition, 'require_capacity') as capacity:
            composition.run(['up', '-d', '--no-build', 'web'])
        self.assertEqual(set(capacity.call_args.args[0]), {'web', 'app', 'postgres'})
        with patch.object(composition, 'require_capacity') as capacity:
            composition.run(['up', '-d', '--no-build', '--no-deps', 'web'])
        capacity.assert_called_once_with(['web'], one_off=False)

    def test_ambiguous_unbounded_or_unnamed_creation_options_are_refused(self):
        for command in [['up', '-d'], ['up', '--build', 'app'], ['up', '--scale', 'app=2', 'app'],
                        ['run', '--unknown', 'app'], ['up', 'missing'], ['run', '--entrypoint']]:
            with self.subTest(command=command):
                composition = self.composition()
                with self.assertRaises(recovery.RecoveryError):
                    composition.run(command)
                self.assertEqual(composition.commands, [])

    def test_missing_or_invalid_image_size_is_refused_without_creation(self):
        for value in [None, True, 0, -1, '100', 1024 ** 4 + 1]:
            with self.subTest(value=value):
                composition = self.composition(sizes={'app': value})
                with self.assertRaises(recovery.RecoveryError):
                    composition.run(['up', '-d', 'app'])
                self.assertFalse(any('up' in command for command in composition.commands))
        composition = self.composition()
        with patch.object(composition, 'docker', side_effect=recovery.RecoveryError('Image not built')):
            with self.assertRaises(recovery.RecoveryError):
                composition.run(['up', '-d', 'app'])
        self.assertEqual(composition.commands, [])

    def test_remote_vfs_daemon_never_uses_local_free_disk_as_evidence(self):
        composition = self.composition()
        composition.environment = {'DOCKER_HOST': 'ssh://private-host'}
        with patch.object(recovery.shutil, 'disk_usage', side_effect=AssertionError('Remote disk is unknown')):
            with self.assertRaises(recovery.RecoveryError) as error:
                composition.require_capacity(['app'])
        self.assertNotIn('private-host', str(error.exception))

    def test_explicit_context_takes_priority_over_docker_host(self):
        composition = self.composition()
        composition.environment = {'DOCKER_HOST': 'ssh://ignored', 'DOCKER_CONTEXT': 'local-context'}
        with patch.object(recovery.shutil, 'disk_usage', return_value=SimpleNamespace(free=10 ** 10)):
            result = composition.require_capacity(['app'])
        self.assertTrue(result['vfs_copy_check_applied'])
        self.assertTrue(any(command[:2] == ['context', 'inspect'] for command in composition.commands))

    def test_other_storage_drivers_do_not_claim_a_vfs_capacity_estimate(self):
        composition = self.composition(driver='overlay2')
        with patch.object(recovery.shutil, 'disk_usage', side_effect=AssertionError('Not a VFS estimate')):
            result = composition.require_capacity(['app'])
        self.assertEqual(result, {'driver': 'overlay2', 'vfs_copy_check_applied': False})
        self.assertEqual(len(composition.commands), 1)

    def test_mount_lookup_uses_longest_actual_mount_and_unescapes_spaces(self):
        mountinfo = '1 0 0:1 / / rw - overlay overlay rw\n2 1 0:2 / /var/lib rw - ext4 /dev/fake rw\n3 1 0:3 / /var/lib/docker\\040data rw - ext4 /dev/other rw\n'
        self.assertEqual(recovery.docker_storage_mount('/var/lib/docker data/vfs', mountinfo), Path('/var/lib/docker data'))
        self.assertEqual(recovery.docker_storage_mount('/var/library/docker', mountinfo), Path('/'))

    def test_missing_unsafe_or_malformed_mount_metadata_fails_closed(self):
        for root, mountinfo in [('relative', ''), ('/../docker', ''), ('/bad\0path', ''), (None, ''),
                                ('/var/lib/docker', ''), ('/var/lib/docker', 'malformed')]:
            with self.subTest(root=root):
                with self.assertRaises(recovery.RecoveryError):
                    recovery.docker_storage_mount(root, mountinfo)

    def test_unknown_duplicate_or_empty_service_plan_is_refused(self):
        for services in [[], ['app', 'app'], ['missing']]:
            with self.subTest(services=services):
                composition = self.composition()
                with self.assertRaises(recovery.RecoveryError):
                    composition.require_capacity(services)
                self.assertEqual(composition.commands, [])

    def test_multi_replica_plans_and_unrelated_fresh_services_are_refused(self):
        composition = self.composition()
        composition.config['services']['app']['deploy'] = {'replicas': 2}
        with self.assertRaises(recovery.RecoveryError):
            composition.require_capacity(['app'])
        composition.config['services']['app'].pop('deploy')
        composition.config['services']['app']['scale'] = 2
        with self.assertRaises(recovery.RecoveryError):
            composition.require_capacity(['app'])
        with self.assertRaises(recovery.RecoveryError):
            composition.require_capacity(['postgres'], fresh_services=('app',))
        self.assertEqual(composition.commands, [])

    def test_low_capacity_backup_preserves_running_source_and_does_not_begin_snapshot(self):
        with tempfile.TemporaryDirectory() as directory:
            parent = Path(directory);parent.chmod(0o700)
            source = SimpleNamespace(settings={'DB_DATABASE': 'synthetic'}, key_hash='fingerprint',
                                     running=lambda: {'app', 'web', 'postgres'}, pg_version=lambda: None)
            commands = []
            def execute(command):
                commands.append(command)
                return source.key_hash
            source.run = execute
            source.require_capacity = lambda *args, **kwargs: recovery.require(False, 'Insufficient Docker VFS disk space')
            args = SimpleNamespace(env_file=parent/'unused.env', passphrase_file=parent/'key', output=parent/'backup.gpg',
                                   max_bytes=1024 ** 2)
            with patch.object(recovery, 'Composition', return_value=source), patch.object(recovery, 'independent_key'), \
                    patch.object(recovery.tempfile, 'TemporaryDirectory', side_effect=AssertionError('Snapshot must not begin')):
                with self.assertRaises(recovery.RecoveryError):
                    recovery.backup(args)
            self.assertFalse(args.output.exists())
            self.assertEqual([command[0] for command in commands], ['exec'])


if __name__ == '__main__':
    unittest.main()
