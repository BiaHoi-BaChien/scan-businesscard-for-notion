<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PendingCardPhotos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToRetrieveMetadata;
use Mockery;
use Tests\Concerns\CreatesTestImage;
use Tests\TestCase;

class BusinessCardControllerTest extends TestCase
{
    use CreatesTestImage;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::preventStrayRequests();
        config([
            'services.openai.api_key' => 'test-openai-key',
            'services.notion.api_key' => 'test-key',
            'services.notion.data_source_id' => 'test-data-source',
            'services.notion.version' => '2026-03-11',
            'services.notion.property_mapping' => null,
        ]);
    }

    public function test_analyze_requires_at_least_one_image(): void
    {
        $user = $this->createUser();

        $response = $this->actingAs($user)->post(route('cards.analyze'));

        $response->assertStatus(302);
        $response->assertSessionHasErrors('analyze');
        $this->assertNull(session('analysis'));
    }

    public function test_analyze_returns_error_when_openai_key_is_missing(): void
    {
        $user = $this->createUser();
        config(['services.openai.api_key' => null]);
        Http::fake();

        $response = $this->actingAs($user)->post(route('cards.analyze'), [
            'front' => $this->createTestImage('front.png'),
        ]);

        $response->assertStatus(302);
        $response->assertSessionHasErrors('analyze');
        Http::assertNothingSent();
    }

    public function test_analyze_normalizes_japanese_keys_from_openai_response(): void
    {
        $user = $this->createUser();
        config([
            'services.openai.api_key' => 'test-key',
            'services.openai.model' => 'test-vision-model',
        ]);

        Http::fake([
            'https://api.openai.com/*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'name' => 'Lower priority',
                            '名前' => '山田 太郎',
                            '役職' => 'CTO',
                            '会社名' => null,
                            'company' => 'Lower priority',
                            'email' => 'test@example.com',
                            'exchange_date' => '2000-01-01',
                        ]),
                    ],
                ]],
            ], 200),
        ]);

        $response = $this->actingAs($user)->post(route('cards.analyze'), [
            'front' => $this->createTestImage('front.png'),
        ]);

        $response->assertRedirect(route('dashboard'))->assertSessionHas('status', '解析が完了しました');

        $this->assertSame('山田 太郎', session('analysis.name'));
        $this->assertSame('CTO', session('analysis.job_title'));
        $this->assertNull(session('analysis.company'));
        $this->assertSame('test@example.com', session('analysis.email'));
        $this->assertArrayHasKey('address', session('analysis'));
        $response->assertSessionMissing('analysis.exchange_date');

        Http::assertSent(fn ($request) => $request->url() === 'https://api.openai.com/v1/chat/completions'
            && $request['model'] === 'test-vision-model');
    }

    public function test_analyze_accepts_uppercase_image_extensions(): void
    {
        $user = $this->createUser();
        config(['services.openai.api_key' => 'test-key']);

        Http::fake([
            'https://api.openai.com/*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode(['name' => '山田 太郎']),
                    ],
                ]],
            ], 200),
        ]);

        $response = $this->actingAs($user)->post(route('cards.analyze'), [
            'front' => $this->createTestImage('front.PNG'),
        ]);

        $response->assertRedirect(route('dashboard'));
        $this->assertSame('山田 太郎', session('analysis.name'));
    }

    public function test_analyze_rejects_disallowed_extensions(): void
    {
        $user = $this->createUser();
        config(['services.openai.api_key' => 'test-key']);
        Http::fake();

        $response = $this->actingAs($user)->post(route('cards.analyze'), [
            'front' => $this->createTestImage('front.gif'),
            'back' => $this->createTestImage('back'),
        ]);

        $message = 'アップロードできるファイルは: jpg, jpeg, png のみです。';
        $response->assertSessionHasErrors(['front' => $message, 'back' => $message]);
        Http::assertNothingSent();
    }

    public function test_analyze_handles_non_file_input_without_crashing(): void
    {
        $user = $this->createUser();

        $response = $this->actingAs($user)->post(route('cards.analyze'), [
            'front' => 'not-a-file',
        ]);

        $response->assertStatus(302);
        $response->assertSessionHasErrors('front');
    }

    public function test_analyze_clears_analysis_session_when_openai_returns_server_error(): void
    {
        $user = $this->createUser();
        config(['services.openai.api_key' => 'test-key']);
        Http::fake([
            'https://api.openai.com/*' => Http::response([], 500),
        ]);

        $response = $this->actingAs($user)
            ->withSession(['analysis' => ['name' => '旧データ']])
            ->post(route('cards.analyze'), [
                'front' => $this->createTestImage('front.png'),
            ]);

        $response->assertStatus(302);
        $response->assertSessionHasErrors('analyze');
        $this->assertNull(session('analysis'));
    }

    public function test_analyze_explains_an_invalid_openai_key_without_showing_the_api_response(): void
    {
        config(['services.openai.api_key' => 'test-key']);
        Http::fake([
            'https://api.openai.com/*' => Http::response([
                'error' => [
                    'code' => 'invalid_api_key',
                    'message' => 'Incorrect API key provided: secret-fragment',
                ],
            ], 401),
        ]);

        $this->actingAs($this->createUser())
            ->withSession(['analysis' => ['name' => '旧データ']])
            ->from(route('dashboard'))
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->post(route('cards.analyze'), ['front' => $this->createTestImage()])
            ->assertRedirect(route('dashboard'))
            ->assertSessionMissing('analysis')
            ->assertSessionHasErrors('analyze');

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('OpenAIのAPIキーが無効です（401）。サーバーのAPIキーを更新してください。')
            ->assertDontSee('secret-fragment');
        Http::assertSentCount(1);
    }

    public function test_analyze_does_not_report_every_openai_authentication_failure_as_an_invalid_key(): void
    {
        config(['services.openai.api_key' => 'test-key']);
        Http::fake(['https://api.openai.com/*' => Http::response([], 401)]);

        $this->actingAs($this->createUser())
            ->post(route('cards.analyze'), ['front' => $this->createTestImage()])
            ->assertSessionHasErrors([
                'analyze' => 'OpenAIの認証に失敗しました（401）。サーバーの認証設定を確認してください。',
            ]);
    }

    public function test_analyze_handles_a_connection_failure_and_releases_the_lock(): void
    {
        $user = $this->createUser();
        config(['services.openai.api_key' => 'test-key']);
        Http::fake(['https://api.openai.com/*' => Http::failedConnection()]);

        $this->actingAs($user)
            ->withSession(['analysis' => ['name' => '旧データ']])
            ->post(route('cards.analyze'), ['front' => $this->createTestImage()])
            ->assertSessionMissing('analysis')
            ->assertSessionHasErrors([
                'analyze' => 'OpenAIと通信できませんでした。しばらく待ってから再度解析してください。',
            ]);

        $lock = Cache::lock('openai-analysis:'.$user->getAuthIdentifier(), 60);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_analyze_returns_friendly_message_when_openai_rate_limited(): void
    {
        $user = $this->createUser();
        config(['services.openai.api_key' => 'test-key']);

        Http::fake([
            'https://api.openai.com/*' => Http::response([
                'error' => [
                    'message' => 'Rate limit reached for requests per min',
                ],
            ], 429, ['Retry-After' => '12']),
        ]);

        $response = $this->actingAs($user)->post(route('cards.analyze'), [
            'front' => $this->createTestImage('front.png'),
        ]);

        $response->assertStatus(302);
        $response->assertSessionHasErrors([
            'analyze' => '解析リクエストが集中しています（429）。しばらく待ってから再実行してください。 目安: 12秒 後に再試行。 詳細: Rate limit reached for requests per min',
        ]);
    }

    public function test_analyze_rate_limit_prevents_unbounded_openai_requests(): void
    {
        $user = $this->createUser();
        config(['services.openai.api_key' => 'test-key']);

        Http::fake([
            'https://api.openai.com/*' => Http::response([
                'choices' => [[
                    'message' => ['content' => json_encode(['name' => '山田 太郎'])],
                ]],
            ], 200),
        ]);

        foreach (range(1, 3) as $attempt) {
            $this->actingAs($user)->post(route('cards.analyze'), [
                'front' => $this->createTestImage("front-{$attempt}.png"),
            ])->assertRedirect(route('dashboard'));
        }

        $this->actingAs($user)->post(route('cards.analyze'), [
            'front' => $this->createTestImage('front-rate-limited.png'),
        ])->assertTooManyRequests();

        Http::assertSentCount(3);
    }

    public function test_analyze_rejects_a_concurrent_request_without_calling_openai(): void
    {
        $user = $this->createUser();
        config(['services.openai.api_key' => 'test-key']);
        Http::fake();

        $lock = Cache::lock('openai-analysis:'.$user->getAuthIdentifier(), 60);
        $this->assertTrue($lock->get());

        try {
            $this->actingAs($user)->post(route('cards.analyze'), [
                'front' => $this->createTestImage('front.png'),
            ])->assertSessionHasErrors('analyze');
        } finally {
            $lock->release();
        }

        Http::assertNothingSent();
    }

    public function test_registration_attaches_the_analyzed_front_and_back_in_order_after_confirmation(): void
    {
        $front = UploadedFile::fake()->createWithContent('personal-name.JPG', "\xff\xd8\xff\xe0front\xff\xd9");
        $back = $this->createTestImage('other-name.png');
        $frontUrl = 'https://s3.us-west-2.amazonaws.com/secure.notion-static.com/test/front.jpg?signature=front';
        $backUrl = 'https://s3.us-west-2.amazonaws.com/prod-files-secure/test/back.png?signature=back';
        $this->fakeAnalysis();
        Http::fake([
            'https://api.notion.com/v1/file_uploads' => Http::sequence()
                ->push(['id' => 'front-id'])->push(['id' => 'back-id']),
            'https://api.notion.com/v1/file_uploads/*/send' => Http::response(['status' => 'uploaded']),
            'https://api.notion.com/v1/pages' => Http::response([
                'url' => 'https://www.notion.so/page_123',
                'properties' => ['写真' => ['files' => [
                    // Verify the bytes for each side even when Notion lists them in reverse order.
                    ['type' => 'file', 'file' => ['url' => $backUrl], 'name' => 'back.png'],
                    ['type' => 'file', 'file' => ['url' => $frontUrl], 'name' => 'front.jpg'],
                ]]],
            ]),
            $frontUrl => Http::response($front->get()),
            $backUrl => Http::response($back->get()),
        ]);

        $this->actingAs($this->createUser())->from(route('dashboard'))
            ->post(route('cards.analyze'), ['front' => $front, 'back' => $back])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('analysis_photo_sides', ['front', 'back']);

        Http::assertSentCount(1);
        $id = session('analysis_submission_id');
        $this->get(route('dashboard'))->assertOk()
            ->assertSee('添付する写真は表面・裏面の2枚です。')
            ->assertSee('写真付きでNotionに登録する')
            ->assertSee('name="submission_id" value="'.$id.'"', false);
        $disk = Storage::disk('local');
        $this->assertCount(1, $disk->allFiles());
        $this->assertStringNotContainsString($front->get(), $disk->get($disk->allFiles()[0]));
        $this->assertStringNotContainsString($back->get(), serialize(session()->all()));

        $this->post(route('cards.notion'), ['submission_id' => $id, 'company' => '修正後'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('analysis_notion_result.photos_verified', true);
        $this->assertSame([], $disk->allFiles());
        $this->assertStringNotContainsString('signature=', serialize(session()->all()));
        $this->get(route('dashboard'))->assertSee('写真付きでNotionに登録済みです。')
            ->assertDontSee('写真付きでNotionに登録する');

        $api = 'https://api.notion.com/v1/';
        Http::assertSentInOrder([
            fn ($r) => $r->url() === 'https://api.openai.com/v1/chat/completions'
                && $r['messages'][1]['content'][1]['image_url']['url'] === 'data:image/jpeg;base64,'.base64_encode($front->get())
                && $r['messages'][1]['content'][2]['image_url']['url'] === 'data:image/png;base64,'.base64_encode($back->get()),
            fn ($r) => $r->url() === $api.'file_uploads'
                && $r->data() === ['mode' => 'single_part', 'filename' => 'front.jpg', 'content_type' => 'image/jpeg'],
            fn ($r) => $r->url() === $api.'file_uploads/front-id/send'
                && $r->hasFile('file', $front->get(), 'front.jpg')
                && str_contains($r->body(), 'Content-Type: image/jpeg'),
            fn ($r) => $r->url() === $api.'file_uploads'
                && $r->data() === ['mode' => 'single_part', 'filename' => 'back.png', 'content_type' => 'image/png'],
            fn ($r) => $r->url() === $api.'file_uploads/back-id/send'
                && $r->hasFile('file', $back->get(), 'back.png')
                && str_contains($r->body(), 'Content-Type: image/png'),
            fn ($r) => $r->url() === $api.'pages' && $r->isJson()
                && $r['properties']['会社名']['rich_text'][0]['text']['content'] === '修正後'
                && $r['properties']['写真']['files'] === [
                    ['type' => 'file_upload', 'file_upload' => ['id' => 'front-id'], 'name' => 'front.jpg'],
                    ['type' => 'file_upload', 'file_upload' => ['id' => 'back-id'], 'name' => 'back.png'],
                ],
            fn ($r) => $r->url() === $backUrl && ! $r->hasHeader('Authorization'),
            fn ($r) => $r->url() === $frontUrl && ! $r->hasHeader('Authorization'),
        ]);
        foreach (Http::recorded(fn ($r) => str_starts_with($r->url(), $api)) as [$request]) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer test-key'));
            $this->assertTrue($request->hasHeader('Notion-Version', '2026-03-11'));
        }
    }

    public function test_new_back_only_analysis_discards_the_old_image_and_rejects_a_stale_tab(): void
    {
        config(['services.notion.property_mapping' => '{"photo":{"name":"名刺画像","type":"files"}}']);
        $this->fakeAnalysis();
        Http::fake([
            'https://api.notion.com/v1/file_uploads' => Http::response(['id' => 'back-only']),
            'https://api.notion.com/v1/file_uploads/back-only/send' => Http::response(['status' => 'uploaded']),
            'https://api.notion.com/v1/pages' => Http::response([
                'properties' => ['名刺画像' => ['files' => [
                    ['type' => 'file_upload', 'file_upload' => ['id' => 'back-only'], 'name' => 'back.png'],
                ]]],
            ]),
        ]);

        $this->actingAs($this->createUser())->withSession($this->analysisSession())
            ->post(route('cards.analyze'), ['back' => $this->createTestImage()])
            ->assertSessionHas('analysis_photo_sides', ['back']);
        $this->assertNull(app(PendingCardPhotos::class)->read('submission-123'));

        $this->post(route('cards.notion'), ['submission_id' => 'submission-123', 'name' => '古い氏名'])
            ->assertSessionHasErrors('notion');
        Http::assertSentCount(1);
        $this->post(route('cards.notion'), ['submission_id' => session('analysis_submission_id')])
            ->assertSessionHas('analysis_notion_result.photos_verified', true);
        Http::assertSent(fn ($r) => $r->url() === 'https://api.notion.com/v1/pages'
            && ! isset($r['properties']['写真'])
            && $r['properties']['名前']['title'][0]['text']['content'] === '山田 太郎'
            && $r['properties']['名刺画像']['files'] === [
                ['type' => 'file_upload', 'file_upload' => ['id' => 'back-only'], 'name' => 'back.png'],
            ]);
    }

    public function test_failed_second_photo_prevents_page_creation_and_can_be_retried_without_reanalysis(): void
    {
        $this->fakeAnalysis();
        Http::fake([
            'https://api.notion.com/v1/file_uploads' => Http::sequence()
                ->push(['id' => 'first'])->push(['id' => 'second'])
                ->push(['id' => 'first-retry'])->push(['id' => 'second-retry']),
            'https://api.notion.com/v1/file_uploads/*/send' => Http::sequence()
                ->push(['status' => 'uploaded'])->push(['status' => 'pending'])
                ->push(['status' => 'uploaded'])->push(['status' => 'uploaded']),
            'https://api.notion.com/v1/pages' => Http::response([
                'properties' => ['写真' => ['files' => [
                    ['type' => 'file_upload', 'file_upload' => ['id' => 'first-retry'], 'name' => 'front.png'],
                    ['type' => 'file_upload', 'file_upload' => ['id' => 'second-retry'], 'name' => 'back.png'],
                ]]],
            ]),
        ]);
        $this->actingAs($this->createUser())->post(route('cards.analyze'), [
            'front' => $this->createTestImage(), 'back' => $this->createTestImage(),
        ]);
        $input = ['submission_id' => session('analysis_submission_id')];
        $this->post(route('cards.notion'), $input + ['company' => '修正済'])
            ->assertSessionHasErrors('notion')->assertSessionMissing('analysis_notion_result');
        Http::assertNotSent(fn ($r) => $r->url() === 'https://api.notion.com/v1/pages');
        $this->assertCount(1, Storage::disk('local')->allFiles());

        $this->post(route('cards.notion'), $input)->assertSessionHas('analysis_notion_result.photos_verified', true);
        Http::assertSent(fn ($r) => $r->url() === 'https://api.notion.com/v1/pages'
            && $r['properties']['会社名']['rich_text'][0]['text']['content'] === '修正済'
            && $r['properties']['写真']['files'][1]['file_upload']['id'] === 'second-retry');
        Http::assertSentCount(10);
    }

    public function test_missing_or_expired_photos_cannot_create_a_text_only_page(): void
    {
        Http::fake();
        $this->actingAs($this->createUser())->withSession($this->analysisSession());
        $this->travel(config('session.lifetime') + 1)->minutes();
        $this->post(route('cards.notion'), ['submission_id' => 'submission-123'])
            ->assertSessionHasErrors('notion')
            ->assertSessionMissing('analysis_photo_sides');
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->post(route('cards.notion'), ['submission_id' => 'submission-123'])
            ->assertSessionHasErrors('notion');
        Http::assertNothingSent();
    }

    public function test_new_analysis_collects_expired_files_but_keeps_other_pending_photos(): void
    {
        $disk = Storage::disk('local');
        $this->analysisSession(id: 'abandoned');
        touch($disk->path($disk->allFiles()[0]), now()->subMinutes(config('session.lifetime') + 1)->timestamp);
        $this->analysisSession(id: 'other');
        $this->analysisSession(id: 'new');
        $this->assertCount(2, $disk->allFiles());
        $this->assertNotNull(app(PendingCardPhotos::class)->read('other'));
        $this->assertNotNull(app(PendingCardPhotos::class)->read('new'));
    }

    public function test_file_upload_connection_failure_releases_the_lock_and_preserves_photos(): void
    {
        Http::fake([
            'https://api.notion.com/v1/file_uploads' => Http::response(['id' => 'photo']),
            'https://api.notion.com/v1/file_uploads/photo/send' => Http::failedConnection(),
        ]);
        $user = $this->createUser();
        $this->actingAs($user)->withSession($this->analysisSession())
            ->post(route('cards.notion'), ['submission_id' => 'submission-123'])
            ->assertSessionHasErrors('notion')
            ->assertSessionHas('analysis_photo_sides', ['front']);
        $this->assertFalse(Cache::has('notion-submission:'.$user->getAuthIdentifier().':'.hash('sha256', 'submission-123')));
        $this->assertNotNull(app(PendingCardPhotos::class)->read('submission-123'));
    }

    public function test_connection_loss_after_the_page_request_does_not_trigger_an_immediate_duplicate(): void
    {
        Http::fake([
            'https://api.notion.com/v1/file_uploads' => Http::response(['id' => 'photo']),
            'https://api.notion.com/v1/file_uploads/photo/send' => Http::response(['status' => 'uploaded']),
            'https://api.notion.com/v1/pages' => Http::failedConnection(),
        ]);
        $this->actingAs($this->createUser())->withSession($this->analysisSession());
        $input = ['submission_id' => 'submission-123'];
        $this->post(route('cards.notion'), $input)->assertSessionHasErrors('notion');
        $requestCount = Http::recorded()->count();
        $this->post(route('cards.notion'), $input)->assertSessionHasErrors('notion');
        Http::assertSentCount($requestCount);
    }

    public function test_clear_and_logout_remove_pending_photos(): void
    {
        $this->actingAs($this->createUser())->withSession($this->analysisSession())
            ->post(route('cards.clear'), ['submission_id' => 'submission-123'])
            ->assertSessionMissing('analysis_photo_sides')
            ->assertSessionMissing('analysis_submission_id');
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->withSession($this->analysisSession())->post(route('logout'))->assertRedirect(route('login.form'));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_stale_tab_or_an_empty_form_cannot_clear_a_newer_analysis(): void
    {
        $this->actingAs($this->createUser())->withSession($this->analysisSession(id: 'new-card'));
        $this->get(route('dashboard'))->assertSeeInOrder([
            'action="'.route('cards.clear').'"', 'name="submission_id" value="new-card"', '入力内容をクリア',
        ], false);

        foreach ([['submission_id' => 'old-card'], []] as $input) {
            $this->post(route('cards.clear'), $input)
                ->assertSessionHasErrors('clear')
                ->assertSessionHas('analysis_submission_id', 'new-card')
                ->assertSessionHas('analysis.name', '山田 太郎');
            $this->assertNotNull(app(PendingCardPhotos::class)->read('new-card'));
        }
    }

    public function test_clear_reports_failed_deletion_and_allows_the_same_file_to_be_deleted_later(): void
    {
        $this->actingAs($this->createUser())->withSession($this->analysisSession());
        $disk = Storage::disk('local');
        $failing = Mockery::mock();
        $failing->shouldReceive('delete')->once()->andReturnFalse();
        Storage::set('local', $failing);
        Log::spy();

        $this->post(route('cards.clear'), ['submission_id' => 'submission-123'])
            ->assertSessionHasErrors('clear')
            ->assertSessionMissing('status')
            ->assertSessionHas('analysis_submission_id', 'submission-123');
        Log::shouldHaveReceived('warning')->once();

        Storage::set('local', $disk);
        $this->assertCount(1, $disk->allFiles());
        $this->post(route('cards.clear'), ['submission_id' => 'submission-123'])
            ->assertSessionMissing('analysis_submission_id');
        $this->assertSame([], $disk->allFiles());
    }

    public function test_logout_invalidates_the_session_even_when_local_storage_is_unavailable(): void
    {
        $this->actingAs($this->createUser())->withSession($this->analysisSession());
        $oldId = session()->getId();
        Exceptions::fake();
        Storage::shouldReceive('disk')->with('local')->once()
            ->andThrow(UnableToCreateDirectory::atLocation('storage/app'));

        $this->post(route('logout'))->assertRedirect(route('login.form'))
            ->assertSessionMissing('analysis_submission_id');
        $this->assertGuest();
        $this->assertNotSame($oldId, session()->getId());
        Exceptions::assertReported(UnableToCreateDirectory::class);
    }

    public function test_concurrent_removal_during_cleanup_does_not_abort_the_next_analysis(): void
    {
        Exceptions::fake();
        $disk = Storage::disk('local');
        $stale = 'private/card-photos/removed.enc';
        $expired = 'private/card-photos/expired.enc';
        $mock = Mockery::mock();
        $mock->shouldReceive('files')->once()->andReturn([$stale, $expired]);
        $mock->shouldReceive('lastModified')->with($stale)->once()
            ->andThrow(UnableToRetrieveMetadata::lastModified($stale));
        $mock->shouldReceive('lastModified')->with($expired)->once()->andReturn(0);
        $mock->shouldReceive('delete')->with($expired)->once()->andReturnTrue();
        $mock->shouldReceive('put')->once()->andReturnUsing($disk->put(...));
        Storage::set('local', $mock);
        $this->fakeAnalysis();

        $this->actingAs($this->createUser())
            ->post(route('cards.analyze'), ['front' => $this->createTestImage()])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('analysis_submission_id');
        Storage::set('local', $disk);
        $this->assertNotNull(app(PendingCardPhotos::class)->read(session('analysis_submission_id')));
    }

    public function test_deletion_failure_after_registration_warns_without_repeating_the_page_creation(): void
    {
        $this->fakeNotion();
        $this->actingAs($this->createUser())->withSession($this->analysisSession());
        $disk = Storage::disk('local');
        $failing = Mockery::mock($disk);
        $failing->shouldReceive('delete')->once()->andReturnFalse();
        Storage::set('local', $failing);
        Log::spy();

        $input = ['submission_id' => 'submission-123'];
        $this->post(route('cards.notion'), $input)
            ->assertSessionHasErrors('clear')
            ->assertSessionHas('analysis_notion_result.photos_verified', true)
            ->assertSessionHas('notion_url', 'https://www.notion.so/page_123');
        $this->assertCount(1, $disk->allFiles());
        Log::shouldHaveReceived('warning')->once();
        Storage::set('local', $disk);
        $this->post(route('cards.notion'), $input)->assertSessionHasNoErrors();
        Http::assertSentCount(3);
        $this->assertSame([], $disk->allFiles());
    }

    public function test_unconfirmed_photo_count_warns_without_creating_a_second_page(): void
    {
        Http::fake([
            'https://api.notion.com/v1/file_uploads' => Http::response(['id' => 'photo']),
            'https://api.notion.com/v1/file_uploads/photo/send' => Http::response(['status' => 'uploaded']),
            'https://api.notion.com/v1/pages' => Http::response([
                'url' => 'https://www.notion.so/page_123', 'properties' => ['写真' => ['files' => []]],
            ]),
        ]);
        $this->actingAs($this->createUser())->withSession($this->analysisSession());
        foreach (range(1, 2) as $attempt) {
            $this->post(route('cards.notion'), ['submission_id' => 'submission-123'])
                ->assertSessionHasErrors('notion')->assertSessionMissing('status')
                ->assertSessionHas('notion_url', 'https://www.notion.so/page_123');
        }
        Http::assertSentCount(3);
    }

    public function test_exchange_date_defaults_to_today_even_when_the_form_omits_it(): void
    {
        $this->freezeTime();
        $this->fakeNotion();
        $today = today()->toDateString();

        $this->actingAs($this->createUser())->withSession($this->analysisSession())
            ->get(route('dashboard'))->assertOk()->assertSeeInOrder([
                '名刺交換日', 'type="date"', 'name="exchange_date"', 'value="'.$today.'"',
            ], false);

        $this->post(route('cards.notion'), ['submission_id' => 'submission-123'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('analysis.exchange_date', $today);
        Http::assertSent(fn ($r) => $r->url() === 'https://api.notion.com/v1/pages'
            && $r['properties']['名刺交換した日'] === ['date' => ['start' => $today]]);
    }

    public function test_invalid_exchange_date_can_be_corrected_before_uploading_photos(): void
    {
        $this->fakeNotion();
        $this->actingAs($this->createUser())->withSession($this->analysisSession())->from(route('dashboard'));
        $input = ['submission_id' => 'submission-123'];

        foreach (['2025-02-29', '2024-02-29T12:00:00Z'] as $invalid) {
            $this->post(route('cards.notion'), $input + ['exchange_date' => $invalid])
                ->assertSessionHasErrors('exchange_date');
        }
        Http::assertNothingSent();

        $this->post(route('cards.notion'), $input + ['exchange_date' => '2024-02-29'])
            ->assertSessionHasNoErrors();
        Http::assertSent(fn ($r) => $r->url() === 'https://api.notion.com/v1/pages'
            && $r['properties']['名刺交換した日'] === ['date' => ['start' => '2024-02-29']]);
        $this->get(route('dashboard'))->assertSeeInOrder([
            'name="exchange_date"', 'value="2024-02-29"', 'readonly',
        ], false);
    }

    public function test_clearing_the_exchange_date_leaves_it_empty_in_notion_and_on_screen(): void
    {
        $this->fakeNotion();
        $this->actingAs($this->createUser())->withSession($this->analysisSession())
            ->post(route('cards.notion'), ['submission_id' => 'submission-123', 'exchange_date' => ''])
            ->assertSessionHasNoErrors();

        Http::assertSent(fn ($r) => $r->url() === 'https://api.notion.com/v1/pages'
            && $r['properties']['名刺交換した日'] === ['date' => null]);
        $this->get(route('dashboard'))->assertSeeInOrder([
            'name="exchange_date"', 'value=""', 'readonly',
        ], false);
    }

    public function test_push_to_notion_builds_properties_from_analysis_and_skips_unmapped_fields(): void
    {
        $user = $this->createUser();

        $analysis = [
            'name' => '山田 太郎',
            'company' => 'ACME Inc.',
            'job_title' => null,
            'email' => 'test@example.com',
            'website' => '   ',
            'phone_number_1' => '03-1234-5678',
            'custom_field' => 'should be ignored',
        ];

        $this->fakeNotion();

        $response = $this->actingAs($user)
            ->withSession($this->analysisSession($analysis))
            ->post(route('cards.notion'), [
                'submission_id' => 'submission-123',
                'job_title' => ' CTO ',
            ]);

        $response->assertStatus(302);
        $response->assertSessionHas('status', 'Notionへの登録が完了しました');
        $response->assertSessionHas('notion_url', 'https://www.notion.so/page_123');

        Http::assertSent(function ($request) {
            $data = $request->data();
            $properties = $data['properties'] ?? [];

            return $request->url() === 'https://api.notion.com/v1/pages'
                && $request->hasHeader('Notion-Version', '2026-03-11')
                && ($data['parent']['type'] ?? null) === 'data_source_id'
                && ($data['parent']['data_source_id'] ?? null) === 'test-data-source'
                && ($properties['名前']['title'][0]['text']['content'] ?? null) === '山田 太郎'
                && ($properties['会社名']['rich_text'][0]['text']['content'] ?? null) === 'ACME Inc.'
                && ($properties['役職']['rich_text'][0]['text']['content'] ?? null) === 'CTO'
                && $properties['メールアドレス'] === ['email' => 'test@example.com']
                && $properties['会社サイトURL'] === ['url' => null]
                && $properties['電話番号1'] === ['phone_number' => '03-1234-5678']
                && ! array_key_exists('custom_field', $properties);
        });
    }

    public function test_push_to_notion_trims_input_overrides_before_sending_request(): void
    {
        $user = $this->createUser();

        $this->fakeNotion();

        $response = $this->actingAs($user)
            ->withSession($this->analysisSession(['name' => '山田 太郎', 'job_title' => 'Developer']))
            ->post(route('cards.notion'), [
                'submission_id' => 'submission-123',
                'job_title' => ' CTO ',
            ]);

        $response->assertStatus(302);
        $this->assertSame('CTO', session('analysis.job_title'));

        Http::assertSent(function ($request) {
            $properties = $request->data()['properties'] ?? [];

            return $request->url() === 'https://api.notion.com/v1/pages'
                && ($properties['役職']['rich_text'][0]['text']['content'] ?? null) === 'CTO';
        });
    }

    public function test_push_to_notion_creates_only_one_page_for_the_same_analysis(): void
    {
        $user = $this->createUser();

        $this->fakeNotion();

        $session = $this->analysisSession();

        $this->actingAs($user)
            ->withSession($session)
            ->post(route('cards.notion'), ['submission_id' => 'submission-123'])
            ->assertSessionHas('notion_url', 'https://www.notion.so/page_123');

        Cache::flush();

        $this->actingAs($user)
            ->post(route('cards.notion'), ['submission_id' => 'submission-123'])
            ->assertSessionHas('notion_url', 'https://www.notion.so/page_123');

        Http::assertSentCount(3);
    }

    public function test_push_to_notion_can_retry_after_an_explicit_api_failure(): void
    {
        $user = $this->createUser();
        config(['services.notion.property_mapping' => '{"exchange_date":{"name":"交換日"}}']);

        $this->fakeNotion(failFirstPage: true);

        $session = $this->analysisSession();

        $this->actingAs($user)
            ->withSession($session)
            ->post(route('cards.notion'), ['submission_id' => 'submission-123', 'exchange_date' => '2025-12-31'])
            ->assertSessionHasErrors('notion');
        $this->get(route('dashboard'))->assertSeeInOrder(['name="exchange_date"', 'value="2025-12-31"'], false)
            ->assertDontSee('x-init="$el.value = localToday()"', false);

        $this->actingAs($user)
            ->post(route('cards.notion'), ['submission_id' => 'submission-123'])
            ->assertSessionHas('notion_url', 'https://www.notion.so/page_123');

        Http::assertSentCount(6);
        $pages = Http::recorded(fn ($r) => $r->url() === 'https://api.notion.com/v1/pages');
        $this->assertCount(2, $pages);
        foreach ($pages as [$request]) {
            $this->assertSame(['date' => ['start' => '2025-12-31']], $request['properties']['交換日']);
            $this->assertArrayNotHasKey('名刺交換した日', $request['properties']);
        }
    }

    public function test_push_to_notion_rate_limit_prevents_unbounded_page_creation(): void
    {
        $user = $this->createUser();

        $this->fakeNotion();

        foreach (range(1, 5) as $attempt) {
            $this->actingAs($user)
                ->withSession($this->analysisSession(id: "submission-{$attempt}"))
                ->post(route('cards.notion'), ['submission_id' => "submission-{$attempt}"])
                ->assertSessionHasNoErrors();
        }

        $this->actingAs($user)
            ->withSession([
                'analysis' => ['name' => '山田 太郎'],
                'analysis_submission_id' => 'submission-rate-limited',
            ])
            ->post(route('cards.notion'), ['submission_id' => 'submission-rate-limited'])
            ->assertTooManyRequests();

        Http::assertSentCount(15);
    }

    public function test_push_to_notion_requires_configuration(): void
    {
        $user = $this->createUser();

        $this->withoutExceptionHandling();

        config([
            'services.notion.api_key' => null,
            'services.notion.data_source_id' => null,
        ]);

        Http::fake();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Notionの設定が不足しています');

        try {
            $this->actingAs($user)
                ->withSession(['analysis' => ['name' => '山田 太郎']])
                ->post(route('cards.notion'));
        } finally {
            Http::assertNothingSent();
        }
    }

    private function fakeAnalysis(): void
    {
        Http::fake(['https://api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => json_encode(['name' => '山田 太郎'])]]],
        ])]);
    }

    private function analysisSession(array $analysis = ['name' => '山田 太郎'], string $id = 'submission-123'): array
    {
        app(PendingCardPhotos::class)->store($id, [
            'front' => ['mime' => 'image/png', 'contents' => $this->createTestImage()->get()],
        ]);

        return [
            'analysis' => $analysis,
            'analysis_submission_id' => $id,
            'analysis_photo_sides' => ['front'],
        ];
    }

    private function fakeNotion(bool $failFirstPage = false): void
    {
        $page = [
            'id' => 'page_123',
            'url' => 'https://www.notion.so/page_123',
            'properties' => ['写真' => ['files' => [
                ['type' => 'file_upload', 'file_upload' => ['id' => 'upload-front'], 'name' => 'front.png'],
            ]]],
        ];

        Http::fake([
            'https://api.notion.com/v1/file_uploads' => Http::response(['id' => 'upload-front']),
            'https://api.notion.com/v1/file_uploads/upload-front/send' => Http::response(['status' => 'uploaded']),
            'https://api.notion.com/v1/pages' => $failFirstPage
                ? Http::sequence()->push([], 500)->push($page)
                : Http::response($page),
        ]);
    }

    private function createUser(): User
    {
        return User::create([
            'username' => 'user_'.Str::random(8),
            'password' => Hash::make('password'),
        ]);
    }
}
