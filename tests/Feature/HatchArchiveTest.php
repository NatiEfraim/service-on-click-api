<?php

namespace Tests\Feature;

use App\Models\DigitalHatchFetchedFile;
use App\Support\HatchArchive;
use Illuminate\Support\Facades\Artisan;

/**
 * Everything that crosses the FTP leaves a copy under one root, apart from the working folders:
 *
 *   digital-hatch/export/json    what the three r2b commands sent out
 *   digital-hatch/import/json    what the two b2r json commands took in
 *   digital-hatch/import/files   the attachments importFile took in
 *
 * import-json, import-files, loaded-json and loaded-files keep doing exactly what they did; this is the record,
 * not the workflow. The bucket channel leaves nothing here - nothing of its crosses the hatch.
 */
class HatchArchiveTest extends HatchTestCase
{
    private const BOOKINGS_ON_DISK = 'SrvOnClick_b2r_export_bookings_2026-11-02_14-47-34.json';
    private const LOGS_ON_DISK = 'SrvOnClick_b2r_application_logs_2026-11-02_14-47-51.json';
    private const PDF = 'SrvOnClickFiles_6adf010810404_j0iNc8FqHf';

    /** @return array<int, string> */
    private function archived(string $direction, string $kind): array
    {
        return array_map('basename', $this->bucket()->files(HatchArchive::directory($direction, $kind)));
    }

    private function contentsOf(string $direction, string $kind, string $fileName): string
    {
        return (string) $this->bucket()->get(HatchArchive::directory($direction, $kind) . '/' . $fileName);
    }

    //----------------------------- On the way out ---------------------------//

    public function test_each_r2b_command_leaves_what_it_sent_under_export_json(): void
    {
        $this->assertSame([], $this->archived(HatchArchive::EXPORT, HatchArchive::JSON), 'nothing kept yet');

        $this->artisan('exportUsersJson:ftp', ['--sync' => true])->assertExitCode(0);
        $this->artisan('exportBookingStatusJson:ftp', ['--sync' => true])->assertExitCode(0);
        $this->artisan('exportSysRefJson:ftp', ['--sync' => true])->assertExitCode(0);

        $kept = $this->archived(HatchArchive::EXPORT, HatchArchive::JSON);

        $this->assertContains($this->usersFileName(), $kept, 'the users file');
        $this->assertNotSame([], $kept);

        // The copy is the very thing that went to the FTP, byte for byte.
        $onFtp = (string) $this->ftp()->get(self::RED_TO_BLACK . $this->usersFileName());
        $this->assertSame($onFtp, $this->contentsOf(HatchArchive::EXPORT, HatchArchive::JSON, $this->usersFileName()));
    }

    public function test_the_bucket_channel_leaves_nothing_in_the_archive(): void
    {
        $this->artisan('exportUsersJson:bucket', ['--sync' => true])->assertExitCode(0);

        $this->assertSame([], $this->archived(HatchArchive::EXPORT, HatchArchive::JSON), 'it never crossed the hatch');
    }

    //----------------------------- On the way in ----------------------------//

    public function test_the_b2r_json_commands_leave_what_they_took_under_import_json(): void
    {
        $this->useLocalImportFolders();

        file_put_contents($this->localJsonDir . '/' . self::BOOKINGS_ON_DISK, json_encode(['bookings' => [$this->foodBooking(6301)]], JSON_UNESCAPED_UNICODE));
        file_put_contents($this->localJsonDir . '/' . self::LOGS_ON_DISK, json_encode(['application_logs' => []], JSON_UNESCAPED_UNICODE));

        $this->assertSame(0, Artisan::call('importBookingJson:ftp', ['--sync' => true]));
        $this->assertSame(0, Artisan::call('importApplicationLogJson:ftp', ['--sync' => true]));

        $this->assertSame(
            [self::LOGS_ON_DISK, self::BOOKINGS_ON_DISK],
            $this->archived(HatchArchive::IMPORT, HatchArchive::JSON),
            'both files that came in are kept',
        );

        // And the working folders behaved exactly as before: imported, then moved aside.
        $this->assertSame([], $this->bucket()->files('import-json'), 'the inbox is empty again');
        $this->assertContains('loaded-json/' . self::BOOKINGS_ON_DISK, $this->bucket()->files('loaded-json'));
    }

    public function test_the_attachments_command_leaves_the_bytes_it_took_under_import_files(): void
    {
        $this->useLocalImportFolders();
        file_put_contents($this->localFilesDir . '/' . self::PDF . '.pdf', '%PDF-1.4 a');

        $this->assertSame(0, Artisan::call('importFile:ftp', ['--sync' => true]));

        $this->assertSame([self::PDF . '.pdf'], $this->archived(HatchArchive::IMPORT, HatchArchive::FILES));
        $this->assertSame('%PDF-1.4 a', $this->contentsOf(HatchArchive::IMPORT, HatchArchive::FILES, self::PDF . '.pdf'));
    }

    public function test_the_attachments_command_takes_only_srvonclickfiles_files_from_the_ftp_and_never_a_zip(): void
    {
        // The FTP folder is shared with other systems: only our attachments come in - and no zip, not even one with our prefix.
        $this->ftp()->put(self::ATTACHMENTS . self::PDF . '.pdf', '%PDF-1.4 a');

        $leftAlone = ['OtherSystem_123.zip', 'files.zip', 'SrvOnClick_b2r_files_2026-12-08.zip', 'SrvOnClickFiles_6adf010810404_all.zip', 'Other_abc.pdf'];

        foreach ($leftAlone as $fileName) {
            $this->ftp()->put(self::ATTACHMENTS . $fileName, 'PK');
        }

        $this->assertSame(0, Artisan::call('importFile:ftp', ['--sync' => true]));

        $this->assertSame([self::PDF . '.pdf'], $this->archived(HatchArchive::IMPORT, HatchArchive::FILES), 'only our attachment is kept');
        $this->assertSame(['import-files/' . self::PDF . '.pdf'], $this->bucket()->files('import-files'), 'no zip reached the inbox');
        $this->assertSame([], $this->bucket()->files('loaded-files'), 'and none was opened');
        $this->assertSame([self::PDF . '.pdf'], DigitalHatchFetchedFile::pluck('file_name')->all(), 'nothing else is noted as taken');

        foreach ($leftAlone as $fileName) {
            $this->assertTrue($this->ftp()->exists(self::ATTACHMENTS . $fileName), "{$fileName} is still on the FTP");
        }
    }

    //----------------------------- It never costs a crossing ----------------//

    public function test_the_four_folders_are_the_ones_named_in_the_configuration(): void
    {
        $this->assertSame('digital-hatch/export/json', HatchArchive::directory(HatchArchive::EXPORT, HatchArchive::JSON));
        $this->assertSame('digital-hatch/export/files', HatchArchive::directory(HatchArchive::EXPORT, HatchArchive::FILES));
        $this->assertSame('digital-hatch/import/json', HatchArchive::directory(HatchArchive::IMPORT, HatchArchive::JSON));
        $this->assertSame('digital-hatch/import/files', HatchArchive::directory(HatchArchive::IMPORT, HatchArchive::FILES));

        config(['filesystems.folder_name.digital_hatch.base' => 'hatch-copies']);
        $this->assertSame('hatch-copies/import/files', HatchArchive::directory(HatchArchive::IMPORT, HatchArchive::FILES));
    }

    public function test_a_copy_that_cannot_be_kept_does_not_stop_the_file_going_out(): void
    {
        // A directory nothing can be written to: keeping the copy fails, quietly.
        config(['filesystems.folder_name.digital_hatch.base' => '']);

        $this->artisan('exportUsersJson:ftp', ['--sync' => true])->assertExitCode(0);

        $this->assertTrue($this->ftp()->exists(self::RED_TO_BLACK . $this->usersFileName()), 'the file still went');
    }
}
