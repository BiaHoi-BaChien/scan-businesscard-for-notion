<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesTestImage;
use Tests\TestCase;

class NotionPhotoRecoveryTest extends TestCase
{
    use CreatesTestImage;
    use RefreshDatabase;

    private const API = 'https://api.notion.com/v1/';

    private const PAGE = self::API.'pages/card-123';

    private const FILES = 'https://prod-files-secure.s3.us-west-2.amazonaws.com/test/';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        config([
            'services.openai.api_key' => 'test-openai-key',
            'services.notion.api_key' => 'test-notion-key',
            'services.notion.data_source_id' => 'test-source',
            'services.notion.version' => '2026-03-11',
            'services.notion.property_mapping' => '{"photo":{"name":"名刺画像","type":"files"}}',
        ]);
        $this->actingAs(User::create(['username' => 'test-user', 'password' => Hash::make('password')]))
            ->from(route('dashboard'));
    }

    public function test_an_empty_photo_property_can_be_repaired_without_recreating_the_page(): void
    {
        $input = $this->createPendingPage(Http::sequence()
            ->push($this->page([]))->push($this->page([]))->push($this->page(['front.png'])));

        $this->get(route('dashboard'))->assertSee('写真だけを再送する')
            ->assertSee(route('cards.notion.photos'))->assertDontSee('写真付きでNotionに登録する');
        Cache::flush();
        $this->post(route('cards.notion'), $input)->assertSessionHasErrors('notion');
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->post(route('cards.notion.photos'), $input + ['page_id' => 'different', 'name' => '変更禁止'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('analysis_notion_result.photos_verified', true)
            ->assertSessionHas('notion_url', 'https://www.notion.so/card-123')
            ->assertSessionMissing('analysis_photo_sides');
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->get(route('dashboard'))->assertSee('写真付きでNotionに登録済みです。')
            ->assertDontSee('写真だけを再送する');
        $this->post(route('cards.notion.photos'), $input)->assertSessionHasNoErrors();

        Http::assertSentInOrder([
            'https://api.openai.com/v1/chat/completions',
            self::API.'file_uploads',
            self::API.'file_uploads/upload-1/send',
            self::API.'pages',
            fn ($r) => $r->method() === 'GET' && $r->url() === self::PAGE,
            self::API.'file_uploads',
            self::API.'file_uploads/upload-2/send',
            fn ($r) => $r->method() === 'GET' && $r->url() === self::PAGE,
            fn ($r) => $r->method() === 'PATCH' && $r->url() === self::PAGE
                && $r->hasHeader('Authorization', 'Bearer test-notion-key')
                && $r->data() === ['properties' => ['名刺画像' => ['files' => [
                    ['type' => 'file_upload', 'file_upload' => ['id' => 'upload-2'], 'name' => 'front.png'],
                ]]]],
            fn ($r) => $r->method() === 'GET' && $r->url() === self::FILES.'front.png?signature=test'
                && ! $r->hasHeader('Authorization') && ! $r->hasHeader('Notion-Version'),
        ]);
    }

    public function test_only_the_missing_side_is_uploaded_and_the_retained_side_stays_in_order(): void
    {
        $input = $this->createPendingPage(Http::sequence()
            ->push($this->page(['back.png']))->push($this->page(['back.png']))
            ->push($this->page(['front.png', 'back.png'])),
            ['back.png'], true);
        $this->post(route('cards.notion.photos'), $input)
            ->assertSessionHas('analysis_notion_result.photos_verified', true);

        $uploads = Http::recorded(fn ($r) => $r->url() === self::API.'file_uploads');
        $this->assertSame(['front.png', 'back.png', 'front.png'],
            $uploads->map(fn ($pair) => $pair[0]['filename'])->values()->all());
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && $r->url() === self::PAGE
            && $r['properties']['名刺画像']['files'] === [
                ['type' => 'file_upload', 'file_upload' => ['id' => 'upload-3'], 'name' => 'front.png'],
                ['type' => 'file_upload', 'file_upload' => ['id' => 'upload-2'], 'name' => 'back.png'],
            ]);
    }

    public function test_a_lost_patch_response_is_resolved_by_reading_the_page_before_uploading_again(): void
    {
        $input = $this->createPendingPage(Http::sequence()
            ->push($this->page([]))->push($this->page([]))->pushFailedConnection()->push($this->page(['front.png'])));
        $this->post(route('cards.notion.photos'), $input)->assertSessionHasErrors('notion')
            ->assertSessionHas('analysis_notion_result.status', 'photos_pending');
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->post(route('cards.notion.photos'), $input)
            ->assertSessionHas('analysis_notion_result.photos_verified', true);
        $this->assertCount(3, Http::recorded(fn ($r) => $r->method() === 'GET' && $r->url() === self::PAGE));
        $this->assertCount(2, Http::recorded(fn ($r) => $r->url() === self::API.'file_uploads'));
        $this->assertCount(1, Http::recorded(fn ($r) => $r->url() === self::API.'pages'));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_failed_patch_preserves_the_originals_and_the_next_attempt_targets_the_same_page(): void
    {
        $input = $this->createPendingPage(Http::sequence()
            ->push($this->page([]))->push($this->page([]))->pushStatus(503)
            ->push($this->page([]))->push($this->page([]))->push($this->page(['front.png'])));
        $this->post(route('cards.notion.photos'), $input)
            ->assertSessionHasErrors('notion')
            ->assertSessionHas('analysis_notion_result.page_id', 'card-123');
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->post(route('cards.notion.photos'), $input)->assertSessionHasNoErrors();
        $this->assertCount(2, Http::recorded(fn ($r) => $r->method() === 'PATCH' && $r->url() === self::PAGE));
        $this->assertCount(1, Http::recorded(fn ($r) => $r->url() === self::API.'pages'));
    }

    public function test_a_new_attachment_on_the_page_is_not_overwritten(): void
    {
        $input = $this->createPendingPage(Http::sequence()->push($this->page(['manual.png'])));
        $this->post(route('cards.notion.photos'), $input)->assertSessionHasErrors('notion')
            ->assertSessionHas('analysis_notion_result.photos_verified', false);
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
        Http::assertSentCount(5);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_an_attachment_added_during_the_upload_is_not_overwritten(): void
    {
        $input = $this->createPendingPage(Http::sequence()
            ->push($this->page([]))->push($this->page(['manual.png'])));
        $this->post(route('cards.notion.photos'), $input)->assertSessionHasErrors('notion')
            ->assertSessionHas('analysis_notion_result.status', 'photos_pending');
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
        $this->assertCount(2, Http::recorded(fn ($r) => $r->method() === 'GET'));
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_a_stale_or_expired_retry_cannot_write_to_notion(): void
    {
        $input = $this->createPendingPage(Http::sequence());
        $this->post(route('cards.notion.photos'), ['submission_id' => 'stale'])->assertSessionHasErrors('notion');
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->travel(config('session.lifetime') + 1)->minutes();
        $this->post(route('cards.notion.photos'), $input)->assertSessionHasErrors('notion')
            ->assertSessionMissing('analysis_photo_sides');
        $this->get(route('dashboard'))->assertDontSee('写真だけを再送する')
            ->assertSee('作成済みのNotionページに直接写真を追加してください。');
        $this->post(route('cards.notion'), $input)->assertSessionHasErrors('notion');
        Http::assertSentCount(4);
    }

    public function test_same_name_with_different_content_never_confirms_creation_or_retry(): void
    {
        $original = $this->createTestImage()->get();
        $input = $this->createPendingPage(
            Http::sequence()->push($this->page(['front.png']))->push($this->page(['front.png'])),
            ['front.png'],
            downloads: Http::sequence()->push(strrev($original))->push($original.'extra')->push($original)
        );

        $this->assertRetryStopsSafely($input);
        $this->post(route('cards.notion.photos'), $input)->assertSessionHasNoErrors()
            ->assertSessionHas('analysis_notion_result.photos_verified', true);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertCount(1, Http::recorded(fn ($r) => $r->url() === self::API.'file_uploads'));
    }

    public function test_a_same_named_replacement_is_not_overwritten_when_the_other_side_is_missing(): void
    {
        $input = $this->createPendingPage(
            Http::sequence()->push($this->page(['back.png'])),
            twoSides: true,
            downloads: Http::sequence()->push('different back')
        );

        $this->assertRetryStopsSafely($input);
        $this->assertCount(2, Http::recorded(fn ($r) => $r->url() === self::API.'file_uploads'));
    }

    public function test_same_name_replacement_during_upload_is_caught_by_the_second_check(): void
    {
        $input = $this->createPendingPage(
            Http::sequence()->push($this->page(['back.png']))->push($this->page(['back.png'])),
            twoSides: true,
            downloads: Http::sequence()->push($this->createTestImage()->get())->push('different back')
        );

        $this->assertRetryStopsSafely($input);
        $this->assertCount(3, Http::recorded(fn ($r) => $r->url() === self::API.'file_uploads'));
    }

    public function test_patch_response_must_also_match_the_original_photo(): void
    {
        $input = $this->createPendingPage(
            Http::sequence()->push($this->page([]))->push($this->page([]))->push($this->page(['front.png'])),
            downloads: Http::sequence()->push('other photo')
        );
        $this->post(route('cards.notion.photos'), $input)->assertSessionHasErrors('notion')
            ->assertSessionHas('analysis_notion_result.photos_verified', false);
        Http::assertSent(fn ($r) => $r->method() === 'PATCH');
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    #[DataProvider('unverifiableAttachments')]
    public function test_an_unverifiable_attachment_never_authorizes_an_update_or_deletion(array $files): void
    {
        $input = $this->createPendingPage(Http::sequence()->push($this->page($files)));
        $this->assertRetryStopsSafely($input);
        Http::assertSentCount(5);
    }

    public static function unverifiableAttachments(): array
    {
        $upload = ['type' => 'file_upload', 'name' => 'front.png', 'file_upload' => ['id' => 'upload-1']];

        return [
            'name alone' => [[['name' => 'front.png']]],
            'different upload ID' => [[['file_upload' => ['id' => 'another']] + $upload]],
            'duplicate' => [[$upload, $upload]],
            'external' => [[['type' => 'external', 'name' => 'front.png', 'external' => ['url' => self::FILES.'front.png']]]],
            'missing URL' => [[['type' => 'file', 'name' => 'front.png']]],
            'untrusted host' => [[['type' => 'file', 'name' => 'front.png', 'file' => [
                'url' => 'https://prod-files-secure.s3.us-west-2.amazonaws.com.example.org/front.png',
            ]]]],
        ];
    }

    public function test_a_failed_download_keeps_the_photo_and_does_not_follow_redirects(): void
    {
        $page = $this->page(['front.png']);
        $input = $this->createPendingPage(
            Http::sequence()->push($page)->push($page)->push($page),
            downloads: Http::sequence()->pushStatus(403)->pushFailedConnection()
                ->push('', 302, ['Location' => 'https://example.org/other'])
        );
        for ($i = 0; $i < 3; $i++) {
            $this->assertRetryStopsSafely($input);
        }
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'example.org'));
    }

    private function assertRetryStopsSafely(array $input): void
    {
        $this->post(route('cards.notion.photos'), $input)->assertSessionHasErrors('notion')
            ->assertSessionHas('analysis_notion_result.status', 'photos_pending')
            ->assertSessionHas('analysis_notion_result.photos_verified', false);
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    private function createPendingPage(
        ResponseSequence $responses, array $attached = [], bool $twoSides = false, ?ResponseSequence $downloads = null
    ): array {
        $images = ['front' => $this->createTestImage()];
        if ($twoSides) {
            $images['back'] = $this->createTestImage();
        }
        Http::fake([
            'https://api.openai.com/*' => Http::response([
                'choices' => [['message' => ['content' => '{"name":"テスト"}']]],
            ]),
            self::API.'file_uploads' => Http::sequence()->push(['id' => 'upload-1'])
                ->push(['id' => 'upload-2'])->push(['id' => 'upload-3']),
            self::API.'file_uploads/*/send' => Http::response(['status' => 'uploaded']),
            self::API.'pages' => Http::response($this->page($attached)),
            self::PAGE => $responses,
            self::FILES.'*' => function ($request, $options) use ($images, $downloads) {
                $this->assertFalse($options['allow_redirects']);
                $this->assertTrue($options['stream']);
                $this->assertFalse($request->hasHeader('Authorization'));

                return $downloads ? $downloads($request) : Http::response($images['front']->get());
            },
        ]);

        $this->post(route('cards.analyze'), $images)->assertSessionHasNoErrors();
        $input = ['submission_id' => session('analysis_submission_id')];
        $this->post(route('cards.notion'), $input)->assertSessionHasErrors('notion')
            ->assertSessionHas('analysis_notion_result.status', 'photos_pending')
            ->assertSessionHas('analysis_notion_result.page_id', 'card-123');
        $this->assertCount(1, Storage::disk('local')->allFiles());

        return $input;
    }

    private function page(array $files): array
    {
        return [
            'id' => 'card-123',
            'url' => 'https://www.notion.so/card-123',
            'properties' => ['名刺画像' => ['files' => array_map(
                fn ($file) => is_array($file) ? $file : [
                    'type' => 'file', 'name' => $file, 'file' => ['url' => self::FILES.$file.'?signature=test'],
                ], $files,
            )]],
        ];
    }
}
