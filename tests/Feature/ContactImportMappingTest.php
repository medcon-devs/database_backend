<?php

namespace Tests\Feature;

use App\Models\CSVData;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Contacts import with a column-mapping step, from CSV or Excel (runs on the local MySQL database). */
class ContactImportMappingTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'null']);
        $this->user = User::factory()->create(['access_type' => 'FULL']);
        $this->token = JWTAuth::fromUser($this->user);
    }

    private function csv(string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('contacts.csv', $content);
    }

    private function upload(string $uri, UploadedFile $file, array $extra = [])
    {
        return $this->withToken($this->token)->post($uri, ['file' => $file] + $extra, ['Accept' => 'application/json']);
    }

    public function test_the_preview_lists_every_column_with_samples_and_suggestions(): void
    {
        $csv = "Dr. Name;Surname;E-Mail;Mobile;Nation;Field;Notes\nAli;Ahmad;ali@example.test;+971111;UAE;Cardiology;vip\nSara;Omar;sara@example.test;+971222;Oman;Surgery;\n;;;;;;\n";
        $response = $this->upload('/api/upload-csv/preview', $this->csv($csv))->assertOk();

        $columns = $response->json('data.columns');
        $this->assertCount(7, $columns);
        $this->assertSame('Dr. Name', $columns[0]['name']);
        $this->assertSame(['ali@example.test', 'sara@example.test'], $columns[2]['samples']);
        $this->assertSame('email', $columns[2]['suggested']);
        $this->assertSame('phone', $columns[3]['suggested']);   // "Mobile"
        $this->assertNull($columns[4]['suggested']);              // "Nation" is not a known title
        $this->assertSame(2, $response->json('data.total_rows'));
        $this->assertSame(['firstname', 'lastname', 'email', 'phone', 'country', 'speciality'], collect($response->json('data.fields'))->pluck('key')->all());
    }

    public function test_import_uses_the_columns_the_user_chose_and_skips_the_rest(): void
    {
        $key = Str::lower(Str::random(6));
        $csv = "Dr. Name;Surname;E-Mail;Mobile;Nation;Field;Notes\nAli;Ahmad;ali-$key@example.test;+971111;UAE;Cardiology;vip\nSara;Omar;sara-$key@example.test;+971222;Oman;Surgery;\n";
        $mapping = ['firstname' => 0, 'lastname' => 1, 'email' => 2, 'phone' => 3, 'country' => 4, 'speciality' => 5];

        $this->upload('/api/upload-csv', $this->csv($csv), ['mapping' => json_encode($mapping)])->assertOk()->assertJsonPath('data.rows_added', 2);

        $ali = CSVData::where('email', "ali-$key@example.test")->firstOrFail();
        $this->assertSame(['Ali', 'Ahmad', '+971111', 'UAE', 'Cardiology'], [$ali->firstname, $ali->lastname, $ali->phone, $ali->country, $ali->speciality]);
        $this->assertSame($this->user->id, $ali->user_id);
    }

    public function test_only_the_email_is_required_and_unmapped_columns_are_never_read(): void
    {
        $key = Str::lower(Str::random(6));
        $csv = "Contact,Junk\nmail-$key@example.test,\x80\x81 not valid utf8 but ignored\n";

        $this->upload('/api/upload-csv', $this->csv($csv), ['mapping' => json_encode(['email' => 0])])->assertOk()->assertJsonPath('data.rows_added', 1);
        $contact = CSVData::where('email', "mail-$key@example.test")->firstOrFail();
        $this->assertSame(['', ''], [$contact->firstname, $contact->lastname]); // names are optional in the file
    }

    public function test_an_existing_contact_only_gets_its_non_empty_mapped_values(): void
    {
        $key = Str::lower(Str::random(6));
        $contact = CSVData::create(['firstname' => 'Old', 'lastname' => 'Name', 'email' => "keep-$key@example.test", 'phone' => '+1', 'country' => 'UAE', 'speciality' => 'Cardiology', 'user_id' => $this->user->id, 'status' => 'active']);

        $this->upload('/api/upload-csv', $this->csv("Mail,Tel,Spec\nkeep-$key@example.test,,Surgery\n"), ['mapping' => json_encode(['email' => 0, 'phone' => 1, 'speciality' => 2])])
            ->assertOk()->assertJsonPath('data.rows_updated', 1);

        $contact->refresh();
        $this->assertSame(['Old', '+1', 'UAE', 'Surgery'], [$contact->firstname, $contact->phone, $contact->country, $contact->speciality]);
    }

    public function test_an_invalid_mapping_is_rejected_and_nothing_is_imported(): void
    {
        $key = Str::lower(Str::random(6));
        $file = fn () => $this->csv("A,B\nx-$key@example.test,y\n");
        $send = fn (array $mapping) => $this->upload('/api/upload-csv', $file(), ['mapping' => json_encode($mapping)]);

        $send(['firstname' => 1])->assertStatus(422)->assertJsonPath('message', 'Choose the column that contains the email address.');
        $send(['email' => 0, 'firstname' => 0])->assertStatus(422)->assertJsonPath('message', 'One column cannot be used for two fields.');
        $send(['email' => 0, 'country' => 7])->assertStatus(422)->assertJsonPath('message', 'The column choice is not valid. Upload the file again.');
        $send(['email' => 0, 'status' => 1])->assertStatus(422);
        $this->assertFalse(CSVData::where('email', "x-$key@example.test")->exists());
    }

    public function test_excel_files_can_be_previewed_and_imported(): void
    {
        $key = Str::lower(Str::random(6));
        $export = new class(["Full name", "Email", "Phone"], [["Ali Ahmad", "xl-$key@example.test", "+971501234567"]]) extends \PhpOffice\PhpSpreadsheet\Cell\StringValueBinder implements \Maatwebsite\Excel\Concerns\FromArray, \Maatwebsite\Excel\Concerns\WithCustomValueBinder
        {
            public function __construct(private array $head, private array $rows) {}

            public function array(): array
            {
                return [$this->head, ...$this->rows];
            }
        };
        $raw = Excel::raw($export, \Maatwebsite\Excel\Excel::XLSX);
        $file = fn () => UploadedFile::fake()->createWithContent('contacts.xlsx', $raw);

        $preview = $this->upload('/api/upload-csv/preview', $file())->assertOk();
        $this->assertSame('Full name', $preview->json('data.columns.0.name'));
        $this->assertSame('+971501234567', $preview->json('data.columns.2.samples.0')); // kept as text, "+" included

        $this->upload('/api/upload-csv', $file(), ['mapping' => json_encode(['firstname' => 0, 'email' => 1, 'phone' => 2])])->assertOk()->assertJsonPath('data.rows_added', 1);
        $this->assertSame('+971501234567', CSVData::where('email', "xl-$key@example.test")->value('phone'));
    }

    public function test_the_old_strict_upload_without_a_mapping_still_works(): void
    {
        $key = Str::lower(Str::random(6));
        $csv = "FIRST NAME,LAST NAME,EMAIL,PHONE,COUNTRY,SPECIALITY\nAli,Ahmad,old-$key@example.test,+971111,United Arab Emirates,Cardiology\n";

        $this->upload('/api/upload-csv', $this->csv($csv))->assertOk()->assertJsonPath('data.rows_added', 1);
        $this->upload('/api/upload-csv', $this->csv("Name,Mail\nA,b@example.test\n"))->assertStatus(422); // unknown headers are still refused without a mapping
    }

    public function test_preview_and_import_need_the_import_permission(): void
    {
        $role = \App\Models\Role::create(['name' => 'viewer-'.Str::random(6), 'label' => 'Viewer']);
        $this->token = JWTAuth::fromUser(User::factory()->create(['access_type' => 'R', 'role_id' => $role->id]));

        $this->upload('/api/upload-csv/preview', $this->csv("A\nb\n"))->assertForbidden();
    }
    public function test_a_windows_1252_file_with_non_breaking_spaces_and_scientific_phones_imports(): void
    {
        $key = Str::lower(Str::random(6));
        // Saved by Excel on Windows: "UAE" followed by a non-breaking space (byte 0xA0) and phones turned into 9.71E+11.
        $csv = "FIRST NAME,LAST NAME,EMAIL,PHONE,COUNTRY,SPECIALITY\r\nEbin,Kuriakose,ebin-$key@example.test,,UAE,IT\r\nSohila,Sadek,sohila-$key@example.test,9.71586E+11,UAE,event\r\nShrouk,Gaffar,shrouk-$key@example.test,9.71525E+11,UAE\xA0,Medical\r\nRowan,Khalifa,rowan-$key@example.test,971 50 562 4552,UAE\xA0,Medical\r\n";
        $mapping = json_encode(['firstname' => 0, 'lastname' => 1, 'email' => 2, 'phone' => 3, 'country' => 4, 'speciality' => 5]);

        $this->upload('/api/upload-csv', $this->csv($csv), ['mapping' => $mapping])->assertOk();

        $rowan = CSVData::where('email', "rowan-$key@example.test")->first();
        $this->assertSame('UAE', $rowan->country); // the invisible space is gone
        $this->assertSame('971 50 562 4552', $rowan->phone);
        $this->assertNull(CSVData::where('email', "sohila-$key@example.test")->value('phone')); // 9.71586E+11 has lost its digits
        $this->assertSame(4, CSVData::whereIn('email', ["ebin-$key@example.test", "sohila-$key@example.test", "shrouk-$key@example.test", "rowan-$key@example.test"])->count());
    }
    public function test_a_file_with_new_and_changed_existing_contacts_is_written_in_one_go(): void
    {
        $key = Str::lower(Str::random(6));
        CSVData::create(['firstname' => 'Old', 'lastname' => 'Name', 'email' => "old-$key@example.test", 'country' => 'UAE', 'speciality' => 'IT', 'user_id' => $this->user->id, 'microsoft_tenant_id' => $this->user->microsoft_tenant_id, 'status' => 'active']);
        $csv = "First,Last,Mail,Phone,Country,Field\nNew,Person,new-$key@example.test,+971111,UAE,Medical\nChanged,Name,old-$key@example.test,+971222,UAE,Medical\n";
        $mapping = json_encode(['firstname' => 0, 'lastname' => 1, 'email' => 2, 'phone' => 3, 'country' => 4, 'speciality' => 5]);

        $this->upload('/api/upload-csv', $this->csv($csv), ['mapping' => $mapping])->assertOk()->assertJsonPath('data.rows_added', 1)->assertJsonPath('data.rows_updated', 1);

        $this->assertSame('Changed', CSVData::where('email', "old-$key@example.test")->value('firstname'));
        $this->assertSame('Medical', CSVData::where('email', "old-$key@example.test")->value('speciality'));
        $this->assertSame('New', CSVData::where('email', "new-$key@example.test")->value('firstname'));
    }
}
