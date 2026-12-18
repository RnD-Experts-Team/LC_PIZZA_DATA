<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\BusyDay;
use App\Models\PerfectDay\StoreCashSetting;
use App\Models\PerfectDay\TaskHelpItem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class ApiHelpBusyCashTest extends ApiTestCase
{
    // ─── help ─────────────────────────────────────────────────────────

    public function test_help_upload_stores_the_file_and_returns_an_absolute_url(): void
    {
        $template = $this->template();
        $pdf = UploadedFile::fake()->create('how-to.pdf', 120, 'application/pdf');

        $json = $this->uploadApi('task-templates/'.$template->id.'/help', ['kind' => 'file', 'label' => 'How to count', 'file' => $pdf])
            ->assertCreated()->json();

        $this->assertSame(['id', 'kind', 'label', 'url', 'step_id'], array_keys($json));
        $this->assertSame('file', $json['kind']);
        $this->assertNull($json['step_id']);
        $this->assertStringStartsWith('http', $json['url']);
        $this->assertStringContainsString('/storage/perfect-day/help/'.$template->id.'/', $json['url']);

        $item = TaskHelpItem::findOrFail($json['id']);
        $this->assertSame($template->id, $item->template_id);
        $this->assertSame('public', $item->disk);
        $this->assertSame('application/pdf', $item->mime_type);
        $this->assertSame(120 * 1024, $item->size);
        Storage::disk('public')->assertExists($item->file_path);

        $this->getApi('task-templates/'.$template->id)->assertJsonPath('help.0.id', $json['id']);
    }

    public function test_help_for_a_link_or_a_step_hangs_off_the_right_owner_and_is_ordered(): void
    {
        $template = $this->template();
        $step = $this->step($template);

        $first = $this->sendApi('POST', 'task-templates/'.$template->id.'/help', ['kind' => 'link', 'label' => 'Video', 'url' => 'https://example.test/v'])->assertCreated();
        $first->assertJsonPath('url', 'https://example.test/v');
        $second = $this->sendApi('POST', 'task-templates/'.$template->id.'/help', ['kind' => 'link', 'label' => 'Second', 'url' => 'https://example.test/2'])->assertCreated();
        $forStep = $this->sendApi('POST', 'task-templates/'.$template->id.'/help', ['kind' => 'link', 'label' => 'Step', 'url' => 'https://example.test/s', 'step_id' => $step->id])->assertCreated();
        $forStep->assertJsonPath('step_id', $step->id);

        $this->assertSame([1, 2], [TaskHelpItem::find($first->json('id'))->position, TaskHelpItem::find($second->json('id'))->position]);
        $stepItem = TaskHelpItem::find($forStep->json('id'));
        $this->assertNull($stepItem->template_id);
        $this->assertSame(1, $stepItem->position);

        $detail = $this->getApi('task-templates/'.$template->id)->json();
        $this->assertSame(['Video', 'Second'], array_column($detail['help'], 'label'));
        $this->assertSame(['Step'], array_column($detail['steps'][0]['help'], 'label'));
        $this->assertSame($step->id, $detail['steps'][0]['help'][0]['step_id']);
    }

    public function test_help_is_validated(): void
    {
        $template = $this->template();
        $foreignStep = $this->step($this->template());
        $uri = 'task-templates/'.$template->id.'/help';

        $this->sendApi('POST', $uri, ['kind' => 'link', 'label' => 'No url'])->assertStatus(422)->assertJsonValidationErrors('url');
        $this->sendApi('POST', $uri, ['kind' => 'video', 'label' => 'Nothing'])->assertStatus(422)->assertJsonValidationErrors('file');
        $this->sendApi('POST', $uri, ['kind' => 'song', 'label' => 'x', 'url' => 'https://example.test'])->assertStatus(422)->assertJsonValidationErrors('kind');
        $this->sendApi('POST', $uri, ['kind' => 'link', 'label' => 'x', 'url' => 'https://example.test', 'step_id' => $foreignStep->id])
            ->assertStatus(422)->assertJsonValidationErrors('step_id');
        $this->sendApi('POST', 'task-templates/9999/help', ['kind' => 'link', 'label' => 'x', 'url' => 'https://example.test'])->assertNotFound();

        $this->assertSame(0, TaskHelpItem::count());
    }

    public function test_deleting_help_removes_the_row_and_the_file(): void
    {
        $template = $this->template();
        $id = $this->uploadApi('task-templates/'.$template->id.'/help', [
            'kind' => 'image', 'label' => 'Photo', 'file' => UploadedFile::fake()->create('a.png', 10, 'image/png'),
        ])->assertCreated()->json('id');
        $path = TaskHelpItem::findOrFail($id)->file_path;

        $this->sendApi('DELETE', 'task-help/'.$id)->assertOk();

        $this->assertNull(TaskHelpItem::find($id));
        Storage::disk('public')->assertMissing($path);
        $this->sendApi('DELETE', 'task-help/'.$id)->assertNotFound();
    }

    // ─── busy days ────────────────────────────────────────────────────

    public function test_busy_days_can_be_added_for_a_store_or_every_store_listed_by_range_and_deleted(): void
    {
        $everyone = $this->sendApi('POST', 'busy-days', ['store_id' => null, 'date' => '2026-12-24', 'label' => 'Christmas Eve'])->assertCreated();
        $everyone->assertJsonPath('store_id', null)->assertJsonPath('date', '2026-12-24')->assertJsonPath('label', 'Christmas Eve');
        $one = $this->sendApi('POST', 'busy-days', ['store_id' => self::STORE, 'date' => '2026-11-26', 'label' => 'Thanksgiving'])->assertCreated();
        $this->sendApi('POST', 'busy-days', ['date' => '2027-02-14', 'label' => 'Valentine'])->assertCreated()->assertJsonPath('store_id', null);

        $all = $this->getApi('busy-days')->assertOk()->json();
        $this->assertSame(['2026-11-26', '2026-12-24', '2027-02-14'], array_column($all, 'date'));
        $this->assertSame(self::STORE, $all[0]['store_id']);

        $range = $this->getApi('busy-days?from=2026-12-01&to=2026-12-31')->assertOk()->json();
        $this->assertSame(['Christmas Eve'], array_column($range, 'label'));
        $this->assertSame(['Christmas Eve', 'Valentine'], array_column($this->getApi('busy-days?from=2026-12-01')->json(), 'label'));

        $this->sendApi('DELETE', 'busy-days/'.$one->json('id'))->assertOk();
        $this->assertSame(2, BusyDay::count());
        $this->sendApi('DELETE', 'busy-days/'.$one->json('id'))->assertNotFound();
    }

    public function test_busy_day_input_is_validated(): void
    {
        $this->sendApi('POST', 'busy-days', ['date' => 'tomorrow'])->assertStatus(422)->assertJsonValidationErrors(['date', 'label']);
        $this->getApi('busy-days?from=2026-12-31&to=2026-12-01')->assertStatus(422);
        $this->assertSame(0, BusyDay::count());
    }

    // ─── cash settings ────────────────────────────────────────────────

    public function test_cash_settings_list_every_store_with_defaults_and_saved_values(): void
    {
        \App\Models\Store::create(['id' => 2, 'store_number' => self::OTHER_STORE, 'name' => 'Uptown', 'timezone' => 'America/New_York', 'is_active' => true]);
        StoreCashSetting::create(['store_id' => self::OTHER_STORE, 'safe_fund_amount' => 900, 'register_float' => 75, 'deposit_weekday' => 3, 'bank_name' => 'First Bank', 'bank_account_ending' => '1234']);

        $rows = $this->getApi('cash-settings')->assertOk()->json();

        $this->assertSame([self::STORE, self::OTHER_STORE], array_column($rows, 'store_id'));
        $this->assertSame(['Downtown', 'Uptown'], array_column($rows, 'store_name'));
        $this->assertEquals(50, $rows[0]['register_float']);
        $this->assertEquals(5, $rows[0]['over_short_tolerance']);
        $this->assertNull($rows[0]['safe_fund_amount']);
        $this->assertEquals(75, $rows[1]['register_float']);
        $this->assertEquals(900, $rows[1]['safe_fund_amount']);
        $this->assertSame(3, $rows[1]['deposit_weekday']);
        $this->assertSame('1234', $rows[1]['bank_account_ending']);
    }

    public function test_cash_settings_are_saved_per_store_and_read_back_on_the_store_side(): void
    {
        $saved = $this->sendApi('PUT', 'cash-settings/'.self::STORE, [
            'safe_fund_amount' => 1200.5, 'register_float' => 60, 'over_short_tolerance' => 3.25,
            'deposit_weekday' => 4, 'bank_name' => 'First Bank', 'bank_account_ending' => '4821',
        ])->assertOk();

        $saved->assertJsonPath('store_id', self::STORE)->assertJsonPath('store_name', 'Downtown')->assertJsonPath('bank_name', 'First Bank');
        $this->assertEquals(1200.5, $saved->json('safe_fund_amount'));

        // A second save updates the same row; a field not sent keeps its value.
        $this->sendApi('PUT', 'cash-settings/'.self::STORE, ['register_float' => 70, 'bank_name' => null])->assertOk();
        $this->assertSame(1, StoreCashSetting::count());

        $read = $this->getApi('stores/'.self::STORE.'/cash-settings')->assertOk();
        $this->assertEquals(70, $read->json('register_float'));
        $this->assertEquals(1200.5, $read->json('safe_fund_amount'));
        $this->assertEquals(3.25, $read->json('over_short_tolerance'));
        $this->assertNull($read->json('bank_name'));
    }

    public function test_cash_settings_are_validated_and_need_a_known_store(): void
    {
        $this->sendApi('PUT', 'cash-settings/'.self::STORE, [
            'register_float' => -1, 'deposit_weekday' => 8, 'bank_account_ending' => '123456789', 'safe_fund_amount' => 'lots',
        ])->assertStatus(422)->assertJsonValidationErrors(['register_float', 'deposit_weekday', 'bank_account_ending', 'safe_fund_amount']);

        $this->sendApi('PUT', 'cash-settings/'.self::OTHER_STORE, ['register_float' => 60])->assertNotFound();
        $this->assertSame(0, StoreCashSetting::count());
    }

    public function test_help_files_must_be_on_the_upload_whitelist(): void
    {
        $template = $this->template();
        $uri = 'task-templates/'.$template->id.'/help';

        $svg = tempnam(sys_get_temp_dir(), 'svg');
        file_put_contents($svg, '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        $this->uploadApi($uri, ['kind' => 'image', 'label' => 'x', 'file' => new UploadedFile($svg, 'x.svg', 'image/svg+xml', null, true)])
            ->assertStatus(422)->assertJsonValidationErrors('file');
        $this->uploadApi($uri, ['kind' => 'file', 'label' => 'x', 'file' => UploadedFile::fake()->create('x.exe', 10, 'application/x-msdownload')])
            ->assertStatus(422)->assertJsonValidationErrors('file');
        $this->assertSame(0, TaskHelpItem::count());

        foreach (['photo.webp' => 'image/webp', 'clip.mp4' => 'video/mp4', 'sheet.pdf' => 'application/pdf'] as $name => $mime) {
            $this->uploadApi($uri, ['kind' => 'file', 'label' => $name, 'file' => UploadedFile::fake()->create($name, 10, $mime)])->assertCreated();
        }
    }
}
