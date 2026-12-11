<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Support\Activity;
use App\Support\DatabaseBackup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Backup & restore from the web app. Download: the whole database as .sql.gz (`backups:manage`).
 * Restore: super-admin only; a safety copy of the current data is saved on the server first,
 * then the backup replaces everything and migrations bring it up to this version.
 */
class BackupController extends Controller
{
    /** Backups kept on the server (safety copies made before each restore), newest first. */
    public function index(): array
    {
        $files = glob(DatabaseBackup::dir().'/*.sql.gz') ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));

        return array_map(fn ($f) => ['name' => basename($f), 'size' => filesize($f), 'created_at' => date('c', filemtime($f))], $files);
    }

    /** The whole database, now. */
    public function download(Request $request): BinaryFileResponse
    {
        $name = 'pharmacy-backup-'.now()->format('Y-m-d-His').'.sql.gz';
        $path = tempnam(sys_get_temp_dir(), 'bak');
        DatabaseBackup::dump($path);
        Activity::log('backup.downloaded', "Downloaded a database backup ({$name}, ".round(filesize($path) / 1048576, 1).' MB)');

        return response()->download($path, $name, ['Content-Type' => 'application/gzip'])->deleteFileAfterSend();
    }

    /** One of the backups kept on the server. */
    public function show(string $name): BinaryFileResponse
    {
        $path = DatabaseBackup::dir().'/'.basename($name);
        abort_unless(preg_match('/^[\w.-]+\.sql\.gz$/', $name) && is_file($path), 404);

        return response()->download($path, basename($name), ['Content-Type' => 'application/gzip']);
    }

    /** `file` (a backup from this app), `confirm` = "RESTORE". Super-admin only. */
    public function restore(Request $request): array
    {
        abort_unless($request->user()->hasRole('super-admin'), 403, 'Only a super-admin can restore a backup.');
        $request->validate([
            'file' => ['required', 'file', 'max:204800'],
            'confirm' => ['required', 'in:RESTORE'],
        ], ['confirm.in' => 'Type RESTORE to confirm.']);
        $upload = $request->file('file');
        $who = $request->user()->name;
        $from = $upload->getClientOriginalName();
        $path = $upload->getRealPath();
        DatabaseBackup::check($path);

        // A copy of what is there now, in case the wrong file was chosen.
        $safety = 'before-restore-'.now()->format('Y-m-d-His').'.sql.gz';
        DatabaseBackup::dump(DatabaseBackup::dir().'/'.$safety);
        try {
            DatabaseBackup::restore($path);
            Artisan::call('migrate', ['--force' => true]);
        } catch (\Throwable $e) {
            report($e);
            throw new BusinessRuleException("The restore stopped part-way ({$e->getMessage()}). The data before it is saved on the server as {$safety} — restore that file to go back.");
        }
        try {
            // The restored data may not have this user (any more): the note then goes in without one.
            Activity::log('backup.restored', "Database restored from {$from} by {$who}. The data before it was kept as {$safety}.");
        } catch (\Throwable $e) {
            report($e);
        }

        return ['restored' => true, 'safety_copy' => $safety];
    }
}
