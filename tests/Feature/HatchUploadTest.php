<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\DigitalHatchFetchedFile;
use App\Models\Image;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The super admin hands a file over from the browser instead of waiting for the hatch to fetch it. The file is laid
 * in the very bucket folder the hatch reads and the import that already exists is run over it, so the result is the
 * same as if it had arrived by itself - including the one place that opens zips.
 */
class HatchUploadTest extends ImportJsonTestCase
{
    private const URL = '/api/bookings-super-admin-management/digital-hatch/upload';

    private const IMAGE_ONE = 'SrvOnClickFiles_6b151c8bbbdb7_o2e7N9HIFc';
    private const IMAGE_TWO = 'SrvOnClickFiles_6b151c8c27d5b_q9ad5kxKNk';

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function jpeg(): string
    {
        return (string) base64_decode(
            '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAx'
            . 'NDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAI'
            . 'AQEAAD8AKp//2Q==',
            true,
        );
    }

    private function upload(string $kind, array $files, string $as = self::SUPER_ADMIN)
    {
        return $this->as($as)->post(self::URL, ['kind' => $kind, 'files' => $files]);
    }

    private function file(string $name, string $contents): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $contents);
    }

    /** A zip built the way the mobile side builds one: the files sit inside a folder. */
    private function zip(array $entries, string $name = 'files.zip'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upload-zip-');
        $zip = new \ZipArchive();
        $zip->open((string) $path, \ZipArchive::OVERWRITE);

        foreach ($entries as $entry => $contents) {
            $zip->addFromString($entry, $contents);
        }

        $zip->close();

        $file = $this->file($name, (string) file_get_contents((string) $path));
        @unlink((string) $path);

        return $file;
    }

    private function bookingsJson(int $serial = 7001): string
    {
        return (string) json_encode(['bookings' => [$this->foodBooking($serial)]], JSON_UNESCAPED_UNICODE);
    }

    private function imageAwaiting(string $name): Image
    {
        return Image::create(['name' => $name, 'type' => 'image', 'path' => null, 'file_name' => null, 'is_downloaded' => false]);
    }

    /** @return array<int, string> */
    private function names(array $rows): array
    {
        return array_map(fn (array $row): string => (string) $row['name'], $rows);
    }

    //----------------------------- A json of bookings -----------------------//

    public function test_a_booking_file_chosen_in_the_browser_is_imported_like_one_from_the_hatch(): void
    {
        $response = $this->upload('bookings', [$this->file(self::BOOKINGS_FILE, $this->bookingsJson())])->assertOk();

        $response->assertJsonPath('data.ok', true)
            ->assertJsonPath('data.ran', true)
            ->assertJsonPath('data.channel', 'upload')
            ->assertJsonPath('data.kind', 'bookings')
            ->assertJsonPath('data.accepted.0.name', self::BOOKINGS_FILE)
            ->assertJsonPath('data.rejected', []);

        $this->assertSame(1, Booking::where('serial_number', 7001)->count(), 'the booking of the file is here');
        $this->assertSame(
            DigitalHatchFetchedFile::SOURCE_UPLOAD,
            DigitalHatchFetchedFile::where('file_name', self::BOOKINGS_FILE)->value('source'),
            'the ledger says it was handed over, not fetched',
        );
    }

    public function test_the_same_file_a_second_time_is_turned_away_and_makes_no_duplicate(): void
    {
        $this->upload('bookings', [$this->file(self::BOOKINGS_FILE, $this->bookingsJson())])->assertOk();

        $this->upload('bookings', [$this->file(self::BOOKINGS_FILE, $this->bookingsJson())])
            ->assertOk()
            ->assertJsonPath('data.ran', false)
            ->assertJsonPath('data.accepted', [])
            ->assertJsonPath('data.rejected.0.reason', 'הקובץ כבר יובא בעבר');

        $this->assertSame(1, Booking::where('serial_number', 7001)->count(), 'still the one booking');
    }

    public function test_a_json_that_does_not_carry_the_name_of_its_stream_is_turned_away(): void
    {
        $this->upload('bookings', [$this->file('whatever.json', $this->bookingsJson())])
            ->assertOk()
            ->assertJsonPath('data.ran', false)
            ->assertJsonPath('data.rejected.0.reason', 'שם הקובץ אינו בתבנית של הצוהר');
    }

    public function test_a_json_that_is_not_json_is_turned_away(): void
    {
        $this->upload('bookings', [$this->file(self::BOOKINGS_FILE, 'not json at all')])
            ->assertOk()
            ->assertJsonPath('data.rejected.0.reason', 'תוכן הקובץ אינו תואם לסיומת שלו');

        $this->assertSame(0, Booking::count());
    }

    //----------------------------- Attachments ------------------------------//

    public function test_loose_images_reach_the_booking_that_waits_for_them(): void
    {
        $first = $this->imageAwaiting(self::IMAGE_ONE);
        $second = $this->imageAwaiting(self::IMAGE_TWO);

        $this->upload('files', [
            $this->file(self::IMAGE_ONE . '.jpeg', $this->jpeg()),
            $this->file(self::IMAGE_TWO . '.jpeg', $this->jpeg()),
        ])->assertOk()->assertJsonPath('data.ran', true);

        $this->assertSame(self::FILES_DIRECTORY . '/' . self::IMAGE_ONE . '.jpeg', $first->fresh()->path);
        $this->assertSame(self::FILES_DIRECTORY . '/' . self::IMAGE_TWO . '.jpeg', $second->fresh()->path);
    }

    public function test_a_zip_is_opened_and_each_file_inside_is_reported_on_its_own(): void
    {
        $image = $this->imageAwaiting(self::IMAGE_ONE);

        $response = $this->upload('files', [$this->zip([
            'files/' . self::IMAGE_ONE . '.jpeg' => $this->jpeg(),
            'files/notes.txt' => 'hello',
        ])])->assertOk();

        $accepted = $response->json('data.accepted');
        $rejected = $response->json('data.rejected');

        $this->assertContains('files.zip', $this->names($accepted), 'the zip itself was taken');
        $this->assertContains(self::IMAGE_ONE . '.jpeg', $this->names($accepted), 'and so was the image inside it');
        $this->assertSame('files.zip', collect($accepted)->firstWhere('name', self::IMAGE_ONE . '.jpeg')['from_zip']);

        $this->assertSame('notes.txt', $rejected[0]['name']);
        $this->assertSame('files.zip', $rejected[0]['from_zip']);
        $this->assertSame('סוג קובץ לא נתמך', $rejected[0]['reason']);

        $this->assertSame(self::FILES_DIRECTORY . '/' . self::IMAGE_ONE . '.jpeg', $image->fresh()->path);
    }

    public function test_an_entry_that_tries_to_climb_out_of_the_folder_writes_nothing_outside_it(): void
    {
        $this->upload('files', [$this->zip(['../../evil.php' => '<?php echo 1;'])])->assertOk();

        foreach (Storage::disk('minio')->allFiles() as $key) {
            $this->assertStringNotContainsString('..', $key);
            $this->assertNotSame('evil.php', basename($key));
        }
    }

    public function test_an_image_whose_bytes_are_not_an_image_is_turned_away(): void
    {
        $this->upload('files', [$this->file(self::IMAGE_ONE . '.jpeg', 'just words')])
            ->assertOk()
            ->assertJsonPath('data.ran', false)
            ->assertJsonPath('data.rejected.0.reason', 'תוכן הקובץ אינו תואם לסיומת שלו');
    }

    public function test_one_bad_file_does_not_turn_away_the_good_ones_sent_with_it(): void
    {
        $image = $this->imageAwaiting(self::IMAGE_ONE);

        $response = $this->upload('files', [
            $this->file(self::IMAGE_ONE . '.jpeg', $this->jpeg()),
            $this->file('notes.txt', 'hello'),
        ])->assertOk();

        $this->assertSame([self::IMAGE_ONE . '.jpeg'], $this->names($response->json('data.accepted')));
        $this->assertSame(['notes.txt'], $this->names($response->json('data.rejected')));
        $this->assertSame(self::FILES_DIRECTORY . '/' . self::IMAGE_ONE . '.jpeg', $image->fresh()->path);
    }

    //----------------------------- The request itself -----------------------//

    public function test_an_unknown_kind_and_an_empty_request_are_refused(): void
    {
        $this->upload('nonsense', [$this->file('a.json', '{}')])->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->postJson(self::URL, ['kind' => 'files'])->assertUnprocessable();
    }

    public function test_only_the_super_admin_may_hand_files_over(): void
    {
        foreach ([self::ADMIN, self::APPROVER, self::PLAIN_USER] as $personalNumber) {
            $this->upload('files', [$this->file(self::IMAGE_ONE . '.jpeg', $this->jpeg())], $personalNumber)
                ->assertForbidden();
        }

        $this->assertSame(0, Image::whereNotNull('path')->count(), 'nothing was imported by them');
    }
}
