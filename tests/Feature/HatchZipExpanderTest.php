<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\DigitalHatchFetchedFile;
use App\Models\File;
use App\Models\Image;
use App\Services\ImportFileService;
use Illuminate\Support\Facades\Storage;

/**
 * The mobile side sends the attachments of a booking packed in one zip (files.zip, holding a files/ folder of
 * SrvOnClickFiles_... entries). It is opened in the bucket inbox, and from there its files are taken exactly like
 * the ones that arrive loose: copied to the serving folder, linked to their booking and moved aside.
 *
 * The names are the ones of the real export of 2026-12-06: two images of a building fault and one pdf of an order.
 */
class HatchZipExpanderTest extends ImportJsonTestCase
{
    private const IMAGE_ONE = 'SrvOnClickFiles_6b151c8bbbdb7_o2e7N9HIFc';
    private const IMAGE_TWO = 'SrvOnClickFiles_6b151c8c27d5b_q9ad5kxKNk';
    private const DOCUMENT = 'SrvOnClickFiles_6b151cb38d70a_21rXdSSm0u';

    private const ZIP = 'files.zip';

    private function jpeg(): string
    {
        return (string) base64_decode(
            '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAx'
            . 'NDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAI'
            . 'AQEAAD8AKp//2Q==',
            true,
        );
    }

    private function png(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
    }

    private function pdf(): string
    {
        return "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";
    }

    /** A zip in the inbox, built the way the mobile side builds it: the files sit inside a folder. */
    private function putZip(array $entries, string $name = self::ZIP): void
    {
        $path = tempnam(sys_get_temp_dir(), 'test-zip-');
        $zip = new \ZipArchive();

        $this->assertTrue($zip->open((string) $path, \ZipArchive::OVERWRITE) === true, 'the test could build a zip');

        foreach ($entries as $entry => $contents) {
            $zip->addFromString($entry, $contents);
        }

        $zip->close();

        Storage::disk('minio')->put(self::FILES_INBOX . '/' . $name, (string) file_get_contents((string) $path));
        @unlink((string) $path);
    }

    /** The zip of the real export: two images and a pdf, each inside the files/ folder. */
    private function putTheRealZip(): void
    {
        $this->putZip([
            'files/' . self::IMAGE_ONE . '.jpeg' => $this->jpeg(),
            'files/' . self::IMAGE_TWO . '.jpeg' => $this->jpeg(),
            'files/' . self::DOCUMENT . '.pdf' => $this->pdf(),
        ]);
    }

    /** An image row of an imported booking, still waiting for its bytes. */
    private function imageAwaiting(string $name): Image
    {
        return Image::create(['name' => $name, 'type' => 'image', 'path' => null, 'file_name' => null, 'is_downloaded' => false]);
    }

    /** A file row of an imported booking: it holds the name it waits for, not a path it can be served from. */
    private function fileAwaiting(string $name): File
    {
        return File::create(['name' => $name, 'display_name' => 'מסמך', 'path' => $name, 'file_name' => $name, 'is_downloaded' => false]);
    }

    private function inbox(): array
    {
        return array_map('basename', Storage::disk('minio')->files(self::FILES_INBOX));
    }

    private function servingFolder(): array
    {
        return array_map('basename', Storage::disk('minio')->files(self::FILES_DIRECTORY));
    }

    private function loadedFolder(): array
    {
        return array_map('basename', Storage::disk('minio')->files(self::LOADED_FILES_DIRECTORY));
    }

    //----------------------------- The zip of attachments --------------------//

    public function test_a_zip_of_attachments_is_opened_and_its_files_reach_their_bookings(): void
    {
        $first = $this->imageAwaiting(self::IMAGE_ONE);
        $second = $this->imageAwaiting(self::IMAGE_TWO);
        $document = $this->fileAwaiting(self::DOCUMENT);

        $this->putTheRealZip();
        $this->assertSame([self::ZIP], $this->inbox(), 'only the zip is waiting');

        app(ImportFileService::class)->importFromBucket();

        $this->assertSame(self::FILES_DIRECTORY . '/' . self::IMAGE_ONE . '.jpeg', $first->fresh()->path);
        $this->assertSame(self::FILES_DIRECTORY . '/' . self::IMAGE_TWO . '.jpeg', $second->fresh()->path);
        $this->assertSame(self::FILES_DIRECTORY . '/' . self::DOCUMENT . '.pdf', $document->fresh()->path);

        // The bytes are really there to be served, and they are the bytes of the zip entry.
        $this->assertSame($this->jpeg(), Storage::disk('minio')->get(self::FILES_DIRECTORY . '/' . self::IMAGE_ONE . '.jpeg'));
        $this->assertSame($this->pdf(), Storage::disk('minio')->get(self::FILES_DIRECTORY . '/' . self::DOCUMENT . '.pdf'));

        $this->assertSame([], $this->inbox(), 'the inbox is emptied: the zip and the files it held');
    }

    public function test_the_zip_is_set_aside_and_not_opened_a_second_time(): void
    {
        $this->imageAwaiting(self::IMAGE_ONE);
        $this->putTheRealZip();

        app(ImportFileService::class)->importFromBucket();

        $this->assertContains(self::ZIP, $this->loadedFolder(), 'the zip was moved out of the inbox');
        $this->assertTrue(
            DigitalHatchFetchedFile::where('file_name', self::ZIP)->where('stream', DigitalHatchFetchedFile::STREAM_ATTACHMENTS)->exists(),
            'and noted in the ledger',
        );

        // The two files no booking is waiting for stay in the inbox, to be claimed when their booking arrives.
        $afterFirstRun = $this->inbox();
        $this->assertNotContains(self::ZIP, $afterFirstRun);

        // A second run finds no zip to open, so it lays nothing out again.
        app(ImportFileService::class)->importFromBucket();

        $this->assertSame($afterFirstRun, $this->inbox(), 'the second run changed nothing');
        $this->assertCount(1, array_filter($this->loadedFolder(), fn (string $name): bool => $name === self::ZIP));
    }

    public function test_the_files_that_came_loose_are_taken_in_the_same_run(): void
    {
        $fromZip = $this->imageAwaiting(self::IMAGE_ONE);
        $loose = $this->imageAwaiting(self::IMAGE_TWO);

        $this->putZip(['files/' . self::IMAGE_ONE . '.jpeg' => $this->jpeg()]);
        Storage::disk('minio')->put(self::FILES_INBOX . '/' . self::IMAGE_TWO . '.png', $this->png());

        app(ImportFileService::class)->importFromBucket();

        $this->assertSame(self::FILES_DIRECTORY . '/' . self::IMAGE_ONE . '.jpeg', $fromZip->fresh()->path);
        $this->assertSame(self::FILES_DIRECTORY . '/' . self::IMAGE_TWO . '.png', $loose->fresh()->path);
    }

    //----------------------------- What a zip may not do ---------------------//

    public function test_an_entry_that_tries_to_climb_out_of_the_folder_writes_nothing_outside_it(): void
    {
        $this->imageAwaiting(self::IMAGE_ONE);

        $this->putZip([
            '../../' . self::IMAGE_ONE . '.jpeg' => $this->jpeg(),
            '../evil.json' => '{"bookings":[]}',
        ]);

        app(ImportFileService::class)->importFromBucket();

        foreach (Storage::disk('minio')->allFiles() as $key) {
            $this->assertStringNotContainsString('..', $key, 'nothing was written by the path inside the zip');
            $this->assertNotSame('evil.json', basename($key));
        }

        // The image keeps only its bare name, so it is taken like any other - the path it carried is dropped.
        $this->assertSame(self::FILES_DIRECTORY . '/' . self::IMAGE_ONE . '.jpeg', Image::where('name', self::IMAGE_ONE)->value('path'));
    }

    public function test_bytes_that_are_not_what_the_name_claims_are_refused(): void
    {
        $image = $this->imageAwaiting(self::IMAGE_ONE);

        $this->putZip(['files/' . self::IMAGE_ONE . '.jpeg' => 'just words, not a picture']);

        app(ImportFileService::class)->importFromBucket();

        $this->assertNull($image->fresh()->path, 'the row is still waiting');
        $this->assertNotContains(self::IMAGE_ONE . '.jpeg', $this->servingFolder());
    }

    public function test_a_file_this_hatch_does_not_carry_is_left_out(): void
    {
        $this->putZip([
            'files/notes.txt' => 'hello',
            'files/inner.zip' => 'PK',
            '__MACOSX/._' . self::IMAGE_ONE . '.jpeg' => 'rubbish',
        ]);

        app(ImportFileService::class)->importFromBucket();

        $this->assertSame([], $this->servingFolder(), 'nothing was served');
        $this->assertNotContains('notes.txt', $this->inbox());
        $this->assertNotContains('inner.zip', $this->inbox(), 'a zip inside a zip is not opened');
    }

    //----------------------------- Json inside the zip -----------------------//

    public function test_a_booking_json_in_the_zip_is_laid_out_for_its_own_button_and_not_imported_here(): void
    {
        $json = json_encode(['bookings' => []]);

        $this->putZip([
            'files/' . self::BOOKINGS_FILE => $json,
            'files/' . self::IMAGE_ONE . '.jpeg' => $this->jpeg(),
        ]);

        $this->imageAwaiting(self::IMAGE_ONE);

        app(ImportFileService::class)->importFromBucket();

        $this->assertSame(
            [self::BOOKINGS_FILE],
            array_map('basename', Storage::disk('minio')->files(self::BOOKING_DIRECTORY)),
            'the json waits in the b2r folder of its own stream',
        );

        $this->assertSame(0, Booking::count(), 'importing the files did not import bookings');
    }

    public function test_a_zip_that_cannot_be_read_is_left_alone_and_the_rest_goes_through(): void
    {
        $loose = $this->imageAwaiting(self::IMAGE_TWO);

        Storage::disk('minio')->put(self::FILES_INBOX . '/' . self::ZIP, 'PK' . "\x03\x04" . 'not really a zip');
        Storage::disk('minio')->put(self::FILES_INBOX . '/' . self::IMAGE_TWO . '.png', $this->png());

        app(ImportFileService::class)->importFromBucket();

        $this->assertSame(self::FILES_DIRECTORY . '/' . self::IMAGE_TWO . '.png', $loose->fresh()->path, 'the loose file was still taken');
        $this->assertContains(self::ZIP, $this->inbox(), 'the broken zip stays where it is, for someone to look at');
    }
}
