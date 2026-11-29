"""Mutates ONLY synthetic validation-prefixed Compose projects and preserves source volumes."""
from contextlib import nullcontext
import importlib.util
import json
import os
from pathlib import Path
import secrets
import subprocess
import tempfile

from container_runtime_probes import DISCUSSION_ATTACHMENT_FIXTURE_STATE, RICH_CONTENT_FIXTURE_STATE, CONTENT_MEDIA_FIXTURE_STATE, COACH_PHOTO_FIXTURE_STATE, COACH_LINK_FIXTURE_STATE, JOURNAL_RSS_FIXTURE_STATE, ARTICLE_TAGS_FIXTURE_STATE, CMS_REDIRECT_FIXTURE_STATE, LATEST_PRIVATE_FIXTURE_STATE, ARTICLE_CATEGORY_FIXTURE_STATE, ARTICLE_BYLINE_FIXTURE_STATE, AUTHOR_CATALOG_FIXTURE_STATE, ARTICLE_SERIES_FIXTURE_STATE

ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location('recovery', ROOT / 'resources/operations/recovery.py')
recovery = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(recovery)
os.umask(0o077)


def heartbeat():
    owner = os.environ.get('KARDOROST_LEASE_OWNER')
    if owner:
        result = subprocess.run(['python3', os.environ.get('KARDOROST_LEASE_HELPER', '/workspace/work/kardorost-autonomy-lease.py'), 'touch', owner], stdout=subprocess.DEVNULL)
        assert result.returncode == 0, 'Delivery ownership changed; stop the integration check.'


class GuardedComposition(recovery.Composition):
    def execute(self, *args, **kwargs):
        heartbeat()
        return super().execute(*args, **kwargs)

source_file = Path(os.environ['CONTAINER_ENV_FILE']).resolve()
assert source_file.is_relative_to('/tmp')
source = GuardedComposition(source_file)
assert source.config['name'].startswith('kardorost-validation-')
assert source.settings['APP_URL'].startswith('http://127.0.0.1:')
source_services = source.running()
assert source_services.issuperset({'app', 'web', 'postgres'})
probe = r"""require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$lead=\App\Models\ContactLead::sole();$file=\Illuminate\Support\Facades\Storage::disk('support')->get('container-acceptance.txt');echo json_encode(['users'=>\App\Models\User::count(),'synthetic'=>\App\Models\User::where('name','like','بررسی کانتینر %')->count(),'lead_id'=>$lead->id,'lead_ok'=>$lead->name==='درخواست آزمایشی کانتینر','encrypted'=>$lead->getRawOriginal('name')!==$lead->name,'file_hash'=>hash('sha256',$file),'queue_probes'=>array_map(fn($s)=>app(\App\Services\OperationalHeartbeats::class)->status($s)['fresh'],['scheduler','queue.default','queue.sms'])]);"""
original = json.loads(source.run(['exec', '-T', 'app', 'php', '-r', probe]))
assert original['users'] == original['synthetic'] == 4 and original['lead_ok'] and original['encrypted']

discussion_original = None
if os.environ.get('CONTAINER_EXPECT_DISCUSSION_ATTACHMENTS') == '1':
    discussion_original = json.loads(source.run(['exec', '-T', 'app', 'php', '-r', DISCUSSION_ATTACHMENT_FIXTURE_STATE]))
    assert discussion_original['fixture_complete'], 'Only the completed owned software-only discussion fixture.'

rich_content_original = None
if os.environ.get('CONTAINER_EXPECT_RICH_CONTENT') == '1':
    rich_content_original = json.loads(source.run(['exec', '-T', 'app', 'php', '-r', RICH_CONTENT_FIXTURE_STATE]))
    assert rich_content_original['fixture_complete'], 'Only the completed owned software-only rich CMS fixture.'

content_media_original = None
if os.environ.get('CONTAINER_EXPECT_CONTENT_MEDIA') == '1':
    content_media_original = json.loads(source.run(['exec', '-T', 'app', 'php', '-r', CONTENT_MEDIA_FIXTURE_STATE]))
    assert content_media_original['fixture_complete'], 'Only the completed owned active/private/withdrawn media fixture.'

coach_photo_original = None
if os.environ.get('CONTAINER_EXPECT_COACH_PHOTOS') == '1':
    coach_photo_original = json.loads(source.run(['exec', '-T', 'app', 'php', '-r', COACH_PHOTO_FIXTURE_STATE]))
    assert coach_photo_original['fixture_complete'], 'Only the completed owner-consented active/private/withdrawn coach photo fixture.'


coach_links_original = None
if os.environ.get('CONTAINER_EXPECT_COACH_LINKS') == '1':
    coach_links_original = json.loads(source.run(['exec', '-T', 'app', 'php', '-r', COACH_LINK_FIXTURE_STATE]))
    assert coach_links_original['fixture_complete'], 'Only the completed reviewed links fixture with retained photos and history.'


journal_rss_original = None
if os.environ.get('CONTAINER_EXPECT_JOURNAL_RSS') == '1':
    journal_rss_original = json.loads(source.run(['exec', '-T', 'app', 'php', '-r', JOURNAL_RSS_FIXTURE_STATE]))
    assert journal_rss_original['fixture_complete'], 'Only the completed public journal RSS derived from the two preserved articles.'


article_tags_original = None
if os.environ.get('CONTAINER_EXPECT_ARTICLE_TAGS') == '1':
    article_tags_original = json.loads(source.run(['exec', '-T', 'app', 'php', '-r', ARTICLE_TAGS_FIXTURE_STATE]))
    assert article_tags_original['fixture_complete'], 'Only completed versioned tags with the original private image draft retained.'


cms_redirect_original = None
if os.environ.get('CONTAINER_EXPECT_CMS_REDIRECTS') == '1':
    cms_redirect_original = json.loads(source.run(['exec', '-T', 'app', 'php', '-r', CMS_REDIRECT_FIXTURE_STATE]))
    assert cms_redirect_original['fixture_complete'], 'Only the completed single preserved-article redirect fixture.'


article_category_original = None
if os.environ.get('CONTAINER_EXPECT_ARTICLE_CATEGORY') == '1':
    article_category_original = json.loads(source.run(['exec', '-T', 'app', 'php', '-r', ARTICLE_CATEGORY_FIXTURE_STATE]))
    assert article_category_original['fixture_complete'], 'Only the completed category publication and preserved private draft fixture.'


latest_probe = LATEST_PRIVATE_FIXTURE_STATE
article_byline_original = None
if os.environ.get('CONTAINER_EXPECT_ARTICLE_BYLINE') == '1':
    article_byline_original = json.loads(source.run(['exec', '-T', 'app', 'php', '-r', ARTICLE_BYLINE_FIXTURE_STATE]))
    assert article_byline_original['fixture_complete'], 'Only the completed retained article credit fixture.'


latest_original = None
author_catalog_original = None
if os.environ.get('CONTAINER_EXPECT_AUTHOR_CATALOG') == '1':
    author_catalog_original = json.loads(source.run(['exec', '-T', 'app', 'php', '-r', AUTHOR_CATALOG_FIXTURE_STATE]))
    assert author_catalog_original['fixture_complete'], 'Only the explicitly published author and exact fifth article reference fixture.'


article_series_original = None
if os.environ.get('CONTAINER_EXPECT_ARTICLE_SERIES') == '1':
    article_series_original = json.loads(source.run(['exec', '-T', 'app', 'php', '-r', ARTICLE_SERIES_FIXTURE_STATE]))
    assert article_series_original['fixture_complete'], 'Only the exact ordered public series and private draft/cancelled schedule fixture.'


if os.environ.get('CONTAINER_EXPECT_LATEST_FIXTURES') == '1':
    latest_original = json.loads(source.run(['exec', '-T', 'app', 'php', '-r', latest_probe]))
    assert latest_original['credential_hash'] == latest_original['original_file_hash']
    for name in ['credential_source_valid', 'credential_cipher_private', 'share_source_valid', 'frozen_source_name', 'frozen_contacts_omitted', 'original_consent_and_expiry_bound_to_source', 'current_public_availability_verified', 'token_encrypted']:
        assert latest_original[name]


def invoke(command, *args, expected=0):
    heartbeat()
    result = subprocess.run(['python3', 'resources/operations/recovery.py', command, *map(str, args)],
                            cwd=ROOT, capture_output=True, text=True)
    # Do not print raw subprocess output or values from either environment.
    if result.returncode != expected:
        heartbeat()
        diagnostic = Path('/tmp') / ('kardorost-recovery-failure-' + command + '-' + secrets.token_hex(4) + '.log')
        descriptor = os.open(diagnostic, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(descriptor, 'w') as output:
            output.write(result.stdout + '\n' + result.stderr)
        raise AssertionError(f'Recovery {command} returned unexpected status; private diagnostic: {diagnostic.name}')
    return result


snapshot_directory = os.environ.get('RECOVERY_RETAIN_SNAPSHOT_DIRECTORY')
if snapshot_directory:
    retained = Path(snapshot_directory).resolve()
    assert retained.parent == Path('/tmp') and retained.name.startswith('kardorost-retained-recovery-')
    assert not retained.exists(), 'Preserve an existing retained recovery snapshot.'
    heartbeat()
    retained.mkdir(mode=0o700)
    snapshot_context = nullcontext(str(retained))
else:
    snapshot_context = tempfile.TemporaryDirectory(prefix='kardorost-recovery-acceptance-')

with snapshot_context as temporary:
    private = Path(temporary)
    key = private / 'backup.key';backup = private / 'snapshot.gpg'
    invoke('generate-key', '--output', key)
    invoke('backup', '--env-file', source_file, '--passphrase-file', key, '--output', backup)
    with tempfile.TemporaryDirectory(prefix='kardorost-snapshot-window-') as inspection:
        inspected = Path(inspection)
        recovery.gpg(backup, inspected / 'snapshot.tar', key, decrypt=True)
        manifest = recovery.read_archive(inspected / 'snapshot.tar', inspected, recovery.DEFAULT_LIMIT)
        assert manifest['format'] == 2
        window = recovery.reconciliation_window(manifest)
        assert window['external_reconciliation_from_utc'] is not None
        assert manifest['quiesced_at'] <= manifest['snapshot_completed_at'] <= manifest['source_restart_acknowledged_at'] <= manifest['created_at']
    assert source.running() == source_services
    before = recovery.digest(backup)
    invoke('backup', '--env-file', source_file, '--passphrase-file', key, '--output', backup, expected=1)
    assert before == recovery.digest(backup)
    # Remove source containers, retaining its database/storage volumes, to fit the local VFS driver.
    source.run(['down', '--timeout', '70'])
    source_revision = source.docker(['image', 'inspect', '--format', '{{index .Config.Labels \"org.opencontainers.image.revision\"}}', source.image]).strip()
    target_file = private / 'target.env'
    project = 'kardorost-validation-restore-' + secrets.token_hex(4)
    subprocess.run(['python3', 'resources/operations/initialize-environment.py', '--url', 'http://127.0.0.1:18089',
                    '--output', str(target_file), '--project', project, '--image-tag', source.image.split(':')[-1],
                    '--revision', source_revision, '--local'], cwd=ROOT, check=True, stdout=subprocess.DEVNULL)
    target = GuardedComposition(target_file)
    common = ['--env-file', target_file, '--passphrase-file', key, '--backup', backup]
    # Wrong application key is rejected before even creating the target database container.
    invoke('restore', *common, expected=1)
    assert not target.running()
    contents = target_file.read_text()
    old_key = target.settings['APP_KEY']
    contents = contents.replace('APP_KEY=' + old_key, 'APP_KEY=' + source.settings['APP_KEY'])
    target_file.write_text(contents)
    target = GuardedComposition(target_file)
    assert target.settings['DB_PASSWORD'] != source.settings['DB_PASSWORD']
    assert target.config['services']['postgres']['environment']['POSTGRES_PASSWORD'] != source.config['services']['postgres']['environment']['POSTGRES_PASSWORD']
    # Enabled external effects must fail closed before database startup.
    target_file.write_text(contents.replace('SMS_DRIVER=disabled', 'SMS_DRIVER=melipayamak'))
    invoke('restore', *common, expected=1)
    assert not target.running()
    target_file.write_text(contents)
    wrong = private / 'wrong.key';wrong.write_text(secrets.token_urlsafe(48))
    invoke('restore', '--env-file', target_file, '--passphrase-file', wrong, '--backup', backup, expected=1)
    assert not target.running()
    target.run(['up', '-d', '--no-build', '--wait', '--wait-timeout', '120', 'postgres'])
    target.php("file_put_contents('/var/www/html/storage/app/restore-refusal-fixture','keep-this-synthetic-file');")
    invoke('restore', *common, expected=1)
    assert target.sql("SELECT count(*) FROM pg_tables WHERE schemaname='public'") == '0'
    assert target.php("echo file_get_contents('/var/www/html/storage/app/restore-refusal-fixture');") == 'keep-this-synthetic-file'
    target.php("unlink('/var/www/html/storage/app/restore-refusal-fixture');")
    invoke('restore', *common)
    assert target.running() == {'postgres'}
    restored = json.loads(target.php(probe))
    assert {key: value for key, value in restored.items() if key != 'queue_probes'} == {key: value for key, value in original.items() if key != 'queue_probes'}
    assert restored['queue_probes'] == [False, False, False]
    if latest_original is not None:
        assert json.loads(target.php(latest_probe)) == latest_original
    invoke('restore', *common, expected=1)
    assert target.running() == {'postgres'}
    after_refusal = json.loads(target.php(probe))
    assert after_refusal == restored
    target.run(['up', '-d', '--no-build', '--wait', '--wait-timeout', '120', 'app', 'web'])
    if discussion_original is not None:
        discussion_restored = json.loads(target.run(['exec', '-T', 'app', 'php', '-r', DISCUSSION_ATTACHMENT_FIXTURE_STATE]))
        assert discussion_restored == discussion_original, 'Private attachment ciphertexts, bytes, consent, withdrawal or revision history changed.'
    if rich_content_original is not None:
        rich_content_restored = json.loads(target.run(['exec', '-T', 'app', 'php', '-r', RICH_CONTENT_FIXTURE_STATE]))
        assert rich_content_restored == rich_content_original, 'Rich content, public versions, private draft or cancelled schedule snapshot changed.'
    if content_media_original is not None:
        content_media_restored = json.loads(target.run(['exec', '-T', 'app', 'php', '-r', CONTENT_MEDIA_FIXTURE_STATE]))
        assert content_media_restored == content_media_original, 'Media bytes, ciphertexts, publication/withdrawal, private draft, frozen image references or audit history changed.'
    if coach_photo_original is not None:
        coach_photo_restored = json.loads(target.run(['exec', '-T', 'app', 'php', '-r', COACH_PHOTO_FIXTURE_STATE]))
        assert coach_photo_restored == coach_photo_original, 'Prepared photos, bound consent/ciphertexts, withdrawal, profile versions, private draft or audit history changed.'
    if coach_links_original is not None:
        coach_links_restored = json.loads(target.run(['exec', '-T', 'app', 'php', '-r', COACH_LINK_FIXTURE_STATE]))
        assert coach_links_restored == coach_links_original, 'Reviewed links, private draft, source-bound publications, photos or history changed.'
    if journal_rss_original is not None:
        journal_rss_restored = json.loads(target.run(['exec', '-T', 'app', 'php', '-r', JOURNAL_RSS_FIXTURE_STATE]))
        assert journal_rss_restored == journal_rss_original, 'Derived public RSS entries, canonical URLs, dates or exact XML body changed.'
    if article_tags_original is not None:
        article_tags_restored = json.loads(target.run(['exec', '-T', 'app', 'php', '-r', ARTICLE_TAGS_FIXTURE_STATE]))
        assert article_tags_restored == article_tags_original, 'Public tags, facets, private draft, immutable versions or content audit changed.'
    if cms_redirect_original is not None:
        cms_redirect_restored = json.loads(target.run(['exec', '-T', 'app', 'php', '-r', CMS_REDIRECT_FIXTURE_STATE]))
        assert cms_redirect_restored == cms_redirect_original, 'Redirect state, revision, target or retained audit changed.'
    if article_category_original is not None:
        article_category_restored = json.loads(target.run(['exec', '-T', 'app', 'php', '-r', ARTICLE_CATEGORY_FIXTURE_STATE]))
        assert article_category_restored == article_category_original, 'Category, facets, publication history, private draft or audit changed.'
    if article_byline_original is not None:
        article_byline_restored = json.loads(target.run(['exec', '-T', 'app', 'php', '-r', ARTICLE_BYLINE_FIXTURE_STATE]))
        assert article_byline_restored == article_byline_original, 'Author credit, private name, retained publications or audit changed.'
    if author_catalog_original is not None:
        author_catalog_restored = json.loads(target.run(['exec', '-T', 'app', 'php', '-r', AUTHOR_CATALOG_FIXTURE_STATE]))
        assert author_catalog_restored == author_catalog_original, 'Author introduction, private draft, exact article reference or frozen history changed.'

    if article_series_original is not None:
        article_series_restored = json.loads(target.run(['exec', '-T', 'app', 'php', '-r', ARTICLE_SERIES_FIXTURE_STATE]))
        assert article_series_restored == article_series_original, 'Series order, immutable publication, private draft, cancelled schedule, audit or non-CMS rows changed.'

    # Save only the synthetic private destination environment for separate browser acceptance.
    destination = Path(os.environ.get('RECOVERY_DESTINATION_ENV_FILE', '/tmp/kardorost-compose-restored.env')).resolve()
    assert destination.is_relative_to('/tmp') and destination.name.startswith('kardorost-compose-restored')
    assert not destination.exists(), 'Preserve any prior destination environment instead of overwriting it.'
    descriptor = os.open(destination, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(descriptor, 'w') as output:
        output.write(contents)
    report = {'result': 'passed', 'local_storage_mode': 'vfs_flattened_filesystem_and_verified_runtime_config',
              'source_running_services_restored': sorted(source_services),
              'encrypted_snapshot_retained_locally': bool(snapshot_directory),
              'checks': ['real-quiesced-encrypted-postgresql-and-private-storage-snapshot', 'authenticated-quiesced-reconciliation-boundary-and-snapshot-restart-times', 'source-running-state-restored',
                         'existing-backup-preserved', 'wrong-app-key-wrong-backup-key-live-effects-refused-before-db-start',
                         'nonempty-private-storage-refused-with-empty-db-preserved', 'separate-target-project-volumes-db-passwords',
                         'real-postgresql-transactional-restore', 'encrypted-pii-decryption-and-private-file-hash',
                         'stale-source-heartbeats-cleared', 'nonempty-db-refused-with-data-preserved', 'restored-workers-remain-stopped']}
    if latest_original is not None:
        report['checks'].append('latest_private_credential_original_bytes_encrypted_source_and_consented_resume_share_restored')
    if discussion_original is not None:
        report['checks'].append('private_discussion_original_file_hashes_encrypted_bound_metadata_consent_withdrawal_and_revision_history_restored_without_republishing')
    if rich_content_original is not None:
        report['checks'].append('exact_rich_CMS_publications_private_draft_cancelled_schedule_snapshot_and_financial_rows_restored_without_republication')
    if content_media_original is not None:
        report['checks'].append('active_private_and_withdrawn_raster_bytes_source_bound_ciphertexts_rights_review_publication_draft_cancelled_image_schedule_and_audit_history_restored_without_republication')
    if coach_photo_original is not None:
        report['checks'].append('exact_owner_consented_prepared_coach_photo_bytes_ciphertexts_active_private_withdrawn_statuses_profile_publications_private_draft_and_audit_restored_without_reconsent')
    if coach_links_original is not None:
        report['checks'].append('exact_reviewed_public_links_private_links_frozen_versions_consents_photos_and_financial_rows_restored_without_reconsent')
    if journal_rss_original is not None:
        report['checks'].append('exact_current_public_journal_RSS_entries_and_XML_body_restored_from_frozen_article_snapshots_without_republication')
    if article_tags_original is not None:
        report['checks'].append('exact_published_article_tags_facets_private_tags_and_image_draft_source_versions_and_content_audit_restored_without_republication')
    if cms_redirect_original is not None:
        report['checks'].append('exact_single_internal_redirect_state_revision_current_public_target_and_audit_restored_without_republishing_article')
    if article_category_original is not None:
        report['checks'].append('exact_article_category_facets_private_fields_retained_publication_history_and_audit_restored_without_republication')
    if article_series_original is not None:
        report['checks'].append('exact_ordered_article_series_publication_private_introduction_order_cancelled_schedule_audit_and_learning_financial_credential_rows_restored_without_republication')
    if author_catalog_original is not None:
        report['checks'].append('exact_author_catalogue_public_profile_private_draft_article_reference_five_frozen_publications_and_audit_restored_without_republication')
    if article_byline_original is not None:
        report['checks'].append('exact_article_byline_private_name_retained_publications_original_category_tags_images_and_audit_restored_without_republication')
    heartbeat()
    Path('/tmp/kardorost-recovery-acceptance.json').write_text(json.dumps(report))
    print(json.dumps(report))
