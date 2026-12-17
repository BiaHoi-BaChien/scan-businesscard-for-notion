<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PendingCardPhotos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\FileSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\Concerns\CreatesTestImage;
use Tests\TestCase;

class CardSessionSecurityTest extends TestCase
{
    use CreatesTestImage;
    use RefreshDatabase;

    private string $sessionId;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Storage::fake('local');
        config([
            'session.driver' => 'file',
            'session.files' => Storage::fake('sessions')->path(''),
            'cache.default' => 'session-tests',
            'cache.stores.session-tests' => [
                'driver' => 'file',
                'path' => Storage::fake('session-locks')->path(''),
            ],
            'services.openai.api_key' => 'test-key',
        ]);
        Session::forgetDrivers();
        $this->app->forgetInstance('session.store');
        Auth::forgetGuards();
        $this->assertInstanceOf(FileSessionHandler::class, Session::getHandler());

        User::create(['username' => 'test-user', 'password' => Hash::make('password')]);
        $this->post(route('login'), ['username' => 'test-user', 'password' => 'password'])
            ->assertRedirect(route('dashboard'));
        $this->sessionId = Session::getId();
        $this->withCookie(Session::getName(), $this->sessionId);
        Auth::forgetGuards();
    }

    public function test_logout_waits_for_the_analysis_write_and_deletes_its_photo(): void
    {
        $photos = app(PendingCardPhotos::class);
        $this->assertTrue($photos->store('other-session', ['front' => ['mime' => 'image/png', 'contents' => 'other']]));
        $lock = Cache::lock('session:'.$this->sessionId, 300);
        $this->assertTrue($lock->get());
        $analysis = new Store(Session::getName(), Session::getHandler(), $this->sessionId);
        $analysis->start();

        // Finish a separate request's session write exactly when logout starts waiting.
        Sleep::fake();
        Sleep::whenFakingSleep(function () use ($analysis, $lock, $photos) {
            $this->assertTrue($photos->store('late-card', ['front' => ['mime' => 'image/png', 'contents' => 'late']]));
            $analysis->put('analysis_submission_id', 'late-card');
            $analysis->save();
            $lock->release();
        });
        try {
            $this->post(route('logout'))->assertRedirect(route('login.form'));
            Sleep::assertSleptTimes(1);
        } finally {
            Sleep::fake(false);
            $lock->release();
        }

        $this->assertNull($photos->read('late-card'));
        $this->assertNotNull($photos->read('other-session'));
        $this->assertSame('', Session::getHandler()->read($this->sessionId));
        Auth::forgetGuards();
        $this->get(route('dashboard'))->assertRedirect(route('login.form'));
        $this->post(route('cards.analyze'), ['front' => $this->createTestImage()])
            ->assertRedirect(route('login.form'));
        Http::assertNothingSent();
    }

    public function test_analysis_holds_the_session_lock_during_the_external_call_and_releases_it_after_saving(): void
    {
        $lock = Cache::lock('session:'.$this->sessionId, 1);
        Http::fake(function () use ($lock) {
            $this->assertFalse($lock->get());

            return Http::response(['choices' => [['message' => ['content' => '{"name":"テスト"}']]]]);
        });

        $this->post(route('cards.analyze'), ['front' => $this->createTestImage()])
            ->assertSessionHasNoErrors()->assertSessionHas('analysis_submission_id');
        Http::assertSentCount(1);
        $this->assertTrue($lock->get());
        $lock->release();
        $this->post(route('logout'))->assertRedirect(route('login.form'));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_busy_session_cannot_be_changed_or_report_a_successful_logout(): void
    {
        config(['session.block_wait_seconds' => 0]);
        $lock = Cache::lock('session:'.$this->sessionId, 300);
        $this->assertTrue($lock->get());
        try {
            foreach (['cards.analyze', 'cards.notion', 'cards.notion.photos', 'cards.clear'] as $route) {
                $this->post(route($route))->assertStatus(409)->assertCookieMissing(Session::getName());
            }
            $this->post(route('logout'))->assertStatus(409)
                ->assertCookieMissing(Session::getName())->assertSee('ログアウトできませんでした');
        } finally {
            $lock->release();
        }
        Http::assertNothingSent();
        $this->get(route('dashboard'))->assertOk();
    }
}
