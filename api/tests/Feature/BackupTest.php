<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\DatabaseBackup;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class BackupTest extends TestCase
{
    public function test_admins_download_a_complete_backup_others_cannot(): void
    {
        $res = $this->get('/api/v1/backups/download', $this->admin())->assertOk();
        $file = $res->baseResponse->getFile()->getPathname();
        $sql = gzdecode(file_get_contents($file));
        $this->assertStringStartsWith(DatabaseBackup::HEADER, $sql);
        $this->assertStringContainsString('CREATE TABLE `products`', $sql);
        $this->assertStringContainsString('INSERT INTO `users`', $sql);
        $this->assertStringEndsWith("-- end of backup\n", $sql);
        DatabaseBackup::check($file); // a file the app accepts back

        $cashier = $this->makeUser(['cashier']);
        $this->get('/api/v1/backups/download', $this->bearer($cashier['token']))->assertForbidden();
    }

    public function test_restore_is_super_admin_only_and_refuses_strange_files(): void
    {
        $admin = $this->makeUser(['admin']);
        $fake = UploadedFile::fake()->createWithContent('x.sql.gz', gzencode("DROP TABLE users;\n"));
        $this->post('/api/v1/backups/restore', ['file' => $fake, 'confirm' => 'RESTORE'], $this->bearer($admin['token']) + ['Accept' => 'application/json'])->assertForbidden();

        $this->post('/api/v1/backups/restore', ['file' => $fake, 'confirm' => 'RESTORE'], $this->admin() + ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', 'This is not a backup made by this app (download one from Backup & restore).');
        $cut = UploadedFile::fake()->createWithContent('y.sql.gz', gzencode(DatabaseBackup::HEADER." · x\nSET NAMES utf8mb4;\n"));
        $this->post('/api/v1/backups/restore', ['file' => $cut, 'confirm' => 'RESTORE'], $this->admin() + ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', 'The backup file is incomplete (cut off while downloading or copying).');
        $this->post('/api/v1/backups/restore', ['file' => $cut, 'confirm' => 'yes'], $this->admin() + ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame(1, User::where('email', $admin['email'])->count());
    }
}
