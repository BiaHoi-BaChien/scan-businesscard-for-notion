<?php

namespace App\Http\Controllers;

use App\Services\NotionCardPhotos;
use App\Services\PendingCardPhotos;
use Closure;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BusinessCardController extends Controller
{
    private string $browserUserAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
        .'(KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';

    private array $imageExtensions = ['jpg', 'jpeg', 'png'];

    public function __construct(
        private readonly PendingCardPhotos $photos,
        private readonly NotionCardPhotos $notionPhotos,
    ) {}

    public function analyze(Request $request)
    {
        $extensionRule = function (string $attribute, $value, Closure $fail) {
            if (! $value) {
                return;
            }

            if (! $value instanceof UploadedFile) {
                return;
            }

            $extension = strtolower($value->getClientOriginalExtension());

            if (! in_array($extension, $this->imageExtensions, true)) {
                $fail('アップロードできるファイルは: '.implode(', ', $this->imageExtensions).' のみです。');
            }
        };

        $rules = ['nullable', 'image', 'mimetypes:image/jpeg,image/png', 'max:4096', $extensionRule];
        $request->validate(['front' => $rules, 'back' => $rules]);

        if (! $request->file('front') && ! $request->file('back')) {
            return back()->withErrors(['analyze' => '表面または裏面の画像を選択してください'])->withInput();
        }

        $prompt = '名刺画像から以下をJSONで回答してください（省略可の値は null を許容）。'
            .' {"name":string,"job_title":string|null,"company":string|null,"address":string|null,"website":string|null,"email":string|null,"phone_number_1":string|null,"phone_number_2":string|null,"industry":string|null}';
        $apiKey = config('services.openai.api_key');

        if (! $apiKey) {
            return back()->withErrors(['analyze' => 'OpenAI APIキーが未設定です']);
        }

        $analysis = [
            'name' => null,
            'job_title' => null,
            'company' => null,
            'address' => null,
            'website' => null,
            'email' => null,
            'phone_number_1' => null,
            'phone_number_2' => null,
            'industry' => null,
        ];

        $analysisLock = Cache::lock(
            'openai-analysis:'.(string) $request->user()->getAuthIdentifier(),
            60
        );

        if (! $analysisLock->get()) {
            return back()->withErrors(['analyze' => '解析処理中です。完了してから再実行してください']);
        }

        try {
            if (! $this->clearAnalysis()) {
                return back()->withErrors(['analyze' => '前の名刺の一時写真を削除できませんでした。入力内容をクリアしてから再度お試しください。']);
            }
            $photos = [];
            $imageInputs = [];
            foreach (['front', 'back'] as $side) {
                $file = $request->file($side);
                if (! $file) {
                    continue;
                }

                $mime = $file->getMimeType();
                $contents = $file->get();
                $photos[$side] = ['mime' => $mime, 'contents' => $contents];
                $imageInputs[] = [
                    'type' => 'image_url',
                    'image_url' => ['url' => 'data:'.$mime.';base64,'.base64_encode($contents)],
                ];
            }

            $response = Http::withHeaders([
                'User-Agent' => $this->browserUserAgent,
            ])->withToken($apiKey)->post('https://api.openai.com/v1/chat/completions', [
                'model' => config('services.openai.model'),
                'messages' => [
                    ['role' => 'system', 'content' => 'Extract business card fields and answer in JSON.'],
                    ['role' => 'user', 'content' => [
                        ['type' => 'text', 'text' => $prompt],
                        ...$imageInputs,
                    ]],
                ],
                'response_format' => ['type' => 'json_object'],
            ]);
            unset($imageInputs);
        } catch (ConnectionException) {
            return back()->withErrors([
                'analyze' => 'OpenAIと通信できませんでした。しばらく待ってから再度解析してください。',
            ]);
        } finally {
            $analysisLock->release();
        }

        if (! $response->ok()) {
            return back()->withErrors(['analyze' => $this->buildOpenAiErrorMessage($response)]);
        }

        $content = $response->json('choices.0.message.content');

        $decoded = is_string($content) ? json_decode($content, true) : $content;

        if (! is_array($decoded)) {
            return back()->withErrors(['analyze' => '解析結果の形式が不正です']);
        }

        $normalized = [];
        $aliases = [
            'name' => ['氏名', '名前', 'name'],
            'job_title' => ['役職', 'title', 'job_title'],
            'company' => ['会社名', 'company'],
            'address' => ['住所', 'address'],
            'website' => ['会社ホームページURL', '会社サイトURL', 'website'],
            'email' => ['メールアドレス', 'email'],
            'phone_number_1' => ['電話番号1', 'phone', 'mobile', 'phone_number_1'],
            'phone_number_2' => ['電話番号2', 'phone_number_2'],
            'industry' => ['業種', 'industry'],
        ];

        foreach ($aliases as $canonical => $keys) {
            foreach ($keys as $alias) {
                if (array_key_exists($alias, $decoded)) {
                    $normalized[$canonical] = $decoded[$alias];
                    break;
                }
            }
        }

        $decoded = array_merge($decoded, $normalized);
        $analysis = array_merge($analysis, $decoded);
        // The exchange date comes from the confirmation form, never from the card.
        unset($analysis['exchange_date']);

        $submissionId = (string) Str::uuid();
        if (! $this->photos->store($submissionId, $photos)) {
            return back()->withErrors(['analyze' => '名刺の写真を一時保存できませんでした。もう一度解析してください。']);
        }

        session()->put([
            'analysis' => $analysis,
            'analysis_submission_id' => $submissionId,
            'analysis_photo_sides' => array_keys($photos),
        ]);

        return redirect()->route('dashboard')
            ->with('status', '解析が完了しました')
            ->with('toast', 'analysis_complete');
    }

    private function buildOpenAiErrorMessage(Response $response): string
    {
        if ($response->status() === 401) {
            // The upstream message may contain part of the API key.
            return $response->json('error.code') === 'invalid_api_key'
                ? 'OpenAIのAPIキーが無効です（401）。サーバーのAPIキーを更新してください。'
                : 'OpenAIの認証に失敗しました（401）。サーバーの認証設定を確認してください。';
        }

        if ($response->status() !== 429) {
            return '解析に失敗しました: '.$response->status();
        }

        $retryAfter = $response->header('Retry-After');
        $retryAfterText = null;

        if (is_numeric($retryAfter)) {
            $retryAfterText = $retryAfter.'秒';
        } elseif (is_string($retryAfter) && trim($retryAfter) !== '') {
            $retryAfterText = trim($retryAfter);
        }

        $apiMessage = $response->json('error.message');
        $apiMessage = is_string($apiMessage) ? trim($apiMessage) : null;

        $message = '解析リクエストが集中しています（429）。しばらく待ってから再実行してください。';

        if ($retryAfterText) {
            $message .= ' 目安: '.$retryAfterText.' 後に再試行。';
        }

        if ($apiMessage && ! Str::contains($message, $apiMessage)) {
            $message .= ' 詳細: '.$apiMessage;
        }

        return $message;
    }

    public function pushToNotion(Request $request)
    {
        $analysis = session('analysis') ?? [];
        if (! $analysis) {
            return back()->withErrors(['notion' => '解析結果がありません']);
        }

        $dataSourceId = config('services.notion.data_source_id');
        if (blank($dataSourceId)) {
            throw ValidationException::withMessages([
                'notion' => 'Notionの設定が不足しています',
            ]);
        }
        $notion = $this->notionClient();

        $submissionId = session('analysis_submission_id');
        if (! is_string($submissionId) || $submissionId === '' || $request->input('submission_id') !== $submissionId) {
            return back()->withErrors(['notion' => '解析結果が更新されています。表示中の名刺と写真を確認してください。']);
        }

        $cacheKey = $this->submissionKey($request, $submissionId);
        $submission = $this->existingResult($cacheKey, $submissionId);
        if ($submission) {
            return $this->notionResultResponse($submission, $submissionId);
        }

        $request->validate([
            'exchange_date' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'exchange_date.date_format' => '名刺交換日には正しい日付を入力してください。',
        ]);

        if (! Cache::add($cacheKey, ['status' => 'processing'], now()->addMinutes(5))) {
            $submission = $this->existingResult($cacheKey, $submissionId);
            if ($submission) {
                return $this->notionResultResponse($submission, $submissionId);
            }

            return back()->withErrors(['notion' => 'Notionへの登録処理中です。しばらくお待ちください']);
        }

        $analysis += ['exchange_date' => today()->toDateString()];
        $fields = [
            'name',
            'job_title',
            'company',
            'address',
            'website',
            'email',
            'phone_number_1',
            'phone_number_2',
            'industry',
            'exchange_date',
        ];

        $inputOverrides = $request->only($fields);
        foreach ($inputOverrides as $key => $value) {
            if (! array_key_exists($key, $analysis)) {
                continue;
            }
            $analysis[$key] = is_string($value) ? trim($value) : $value;
        }
        session()->put('analysis', $analysis);

        $defaultMapping = [
            'name' => ['name' => '名前', 'type' => 'title'],
            'job_title' => ['name' => '役職', 'type' => 'rich_text'],
            'company' => ['name' => '会社名', 'type' => 'rich_text'],
            'address' => ['name' => '住所', 'type' => 'rich_text'],
            'website' => ['name' => '会社サイトURL', 'type' => 'url'],
            'email' => ['name' => 'メールアドレス', 'type' => 'email'],
            'phone_number_1' => ['name' => '電話番号1', 'type' => 'phone_number'],
            'phone_number_2' => ['name' => '電話番号2', 'type' => 'phone_number'],
            'industry' => ['name' => '業種', 'type' => 'rich_text'],
            'exchange_date' => ['name' => '名刺交換した日', 'type' => 'date'],
            'photo' => ['name' => '写真', 'type' => 'files'],
        ];

        $mapping = array_replace_recursive(
            $defaultMapping,
            json_decode(config('services.notion.property_mapping') ?? '{}', true) ?? []
        );

        $payloadProperties = [];
        foreach ($analysis as $key => $value) {
            if ($key === 'photo' || ! isset($mapping[$key])) {
                continue;
            }

            $config = $mapping[$key];
            $name = $config['name'] ?? $key;
            $type = $config['type'] ?? 'rich_text';

            if (is_string($value) && trim($value) === '') {
                $value = null;
            }

            $payloadProperties[$name] = $this->mapNotionProperty($type, $value);
        }

        $photos = $this->photos->read($submissionId);
        if (! $photos || array_keys($photos) !== session('analysis_photo_sides')) {
            Cache::forget($cacheKey);
            session()->forget('analysis_photo_sides');

            return back()->withErrors(['notion' => '名刺の写真が見つからないか、保存期限が切れました。もう一度解析してください。']);
        }

        $photoProperty = $mapping['photo']['name'];
        $files = [];
        foreach ($photos as $side => $photo) {
            $file = $this->notionPhotos->upload($notion, $side, $photo);
            if (! $file) {
                Cache::forget($cacheKey);
                $label = $side === 'front' ? '表面' : '裏面';

                return back()->withErrors(['notion' => $label.'の写真をNotionに送信できませんでした。ページは作成されていません。もう一度登録してください。']);
            }
            $files[] = $file;
        }
        $payloadProperties[$photoProperty] = ['files' => $files];

        try {
            $response = $notion->post('pages', [
                'parent' => [
                    'type' => 'data_source_id',
                    'data_source_id' => $dataSourceId,
                ],
                'properties' => $payloadProperties,
            ]);
        } catch (ConnectionException) {
            // Creation may have succeeded. Keep the existing duplicate-submission lock.
            return back()->withErrors(['notion' => '通信が途切れたため、登録結果を確認できません。再登録の前にNotionを確認してください。']);
        }

        if (! $response->successful()) {
            Cache::forget($cacheKey);
            $hint = match ($response->status()) {
                400 => '入力内容と「'.$photoProperty.'」を含む登録先のプロパティ設定を確認してください。',
                401, 403, 404 => 'Notionの接続設定と登録先のアクセス権限を確認してください。',
                default => 'しばらく待ってから再度お試しください。',
            };

            return back()->withErrors(['notion' => 'Notionに登録できませんでした（HTTP '.$response->status().'）。'.$hint]);
        }

        $pageUrl = $response->json('url');
        $verified = $this->notionPhotos->verified($response, $photoProperty, $files, $photos);
        $result = [
            'status' => $verified ? 'completed' : 'photos_pending',
            'url' => is_string($pageUrl) && $pageUrl !== '' ? $pageUrl : null,
            'photos_verified' => $verified,
        ];
        if (! $verified) {
            $result['page_id'] = $response->json('id');
            $result['photo_property'] = $photoProperty;
            $result['files'] = $files;
        }
        Cache::put($cacheKey, $result, now()->addDay());

        return $this->notionResultResponse($result, $submissionId);
    }

    public function retryNotionPhotos(Request $request)
    {
        $submissionId = session('analysis_submission_id');
        if (! is_string($submissionId) || $submissionId === '' || $request->input('submission_id') !== $submissionId) {
            return back()->withErrors(['notion' => '解析結果が更新されています。表示中の名刺を確認してください。']);
        }

        $cacheKey = $this->submissionKey($request, $submissionId);
        $lock = Cache::lock($cacheKey.':photos', 300);
        if (! $lock->get()) {
            return back()->withErrors(['notion' => '写真の再送中です。しばらくお待ちください。']);
        }

        try {
            // Never accept a page ID or property name from the browser.
            $result = $this->existingResult($cacheKey, $submissionId);
            if ($result['photos_verified'] ?? false) {
                return $this->notionResultResponse($result, $submissionId);
            }

            if (($result['status'] ?? null) !== 'photos_pending' || ! is_string($result['page_id'] ?? null)
                || blank($result['page_id']) || empty($result['files']) || empty($result['photo_property'])) {
                return back()->withErrors(['notion' => '写真の再送先が見つかりません。登録済みのNotionページを確認してください。']);
            }

            $photos = $this->photos->read($submissionId);
            if (! $photos || array_keys($photos) !== session('analysis_photo_sides') || count($photos) !== count($result['files'])) {
                session()->forget('analysis_photo_sides');

                return back()->withErrors(['notion' => '一時保存した写真が見つかりません。作成済みのNotionページに直接写真を追加してください。']);
            }

            $notion = $this->notionClient();
            $files = $this->notionPhotos->prepareRetry($notion, $result, $photos);
            if ($files) {
                // A timeout may hide a partial update. Keep the new upload IDs for the next check.
                $result['files'] = $files;
                Cache::put($cacheKey, $result, now()->addDay());
                session()->put('analysis_notion_result', ['submission_id' => $submissionId] + $result);

                $property = $result['photo_property'];
                $page = $notion->patch('pages/'.rawurlencode($result['page_id']), [
                    'properties' => [$property => ['files' => $files]],
                ]);
                if (! $this->notionPhotos->verified($page, $property, $files, $photos)) {
                    return back()->withErrors(['notion' => '写真の登録を確認できません。ページを確認し、必要なら写真を再送してください。']);
                }
            }

            $result = ['status' => 'completed', 'url' => $result['url'], 'photos_verified' => true];
            Cache::put($cacheKey, $result, now()->addDay());

            return $this->notionResultResponse($result, $submissionId);
        } catch (DomainException $exception) {
            return back()->withErrors(['notion' => $exception->getMessage()]);
        } catch (ConnectionException) {
            return back()->withErrors(['notion' => 'Notionとの通信が途切れました。次の再送時に添付済みの写真を確認します。']);
        } finally {
            $lock->release();
        }
    }

    private function notionClient(): PendingRequest
    {
        $apiKey = config('services.notion.api_key');
        $version = config('services.notion.version');
        if (blank($apiKey) || blank($version)) {
            throw ValidationException::withMessages(['notion' => 'Notionの設定が不足しています']);
        }

        return Http::baseUrl('https://api.notion.com/v1')->withToken($apiKey)->withHeaders([
            'Notion-Version' => $version,
            'User-Agent' => $this->browserUserAgent,
        ]);
    }

    private function submissionKey(Request $request, string $submissionId): string
    {
        return 'notion-submission:'.$request->user()->getAuthIdentifier().':'.hash('sha256', $submissionId);
    }

    private function existingResult(string $cacheKey, string $submissionId): ?array
    {
        $cached = Cache::get($cacheKey);
        if (in_array($cached['status'] ?? null, ['completed', 'photos_pending'], true)) {
            return $cached;
        }

        $result = session('analysis_notion_result');

        return ($result['submission_id'] ?? null) === $submissionId ? $result : null;
    }

    private function notionResultResponse(array $result, string $submissionId)
    {
        session()->put('analysis_notion_result', ['submission_id' => $submissionId] + $result);

        $response = back()->with('notion_url', $result['url'] ?? null);
        if (! ($result['photos_verified'] ?? false)) {
            return $response->withErrors(['notion' => 'ページは作成されましたが、写真の登録を確認できません。Notionで写真を確認してください。']);
        }

        session()->forget('analysis_photo_sides');
        if (! $this->photos->discard($submissionId)) {
            return $response->withErrors(['clear' => '写真付きで登録しましたが、一時写真を削除できませんでした。「入力内容をクリア」で削除を再試行してください。']);
        }

        return $response->with('status', 'Notionへの登録が完了しました')
            ->with('toast', 'notion_complete');
    }

    public function clear(Request $request)
    {
        if ($request->input('submission_id') !== session('analysis_submission_id')) {
            return back()->withErrors(['clear' => '別の画面で解析結果が更新されたため、クリアしませんでした。表示中の名刺を確認してください。']);
        }

        if (! $this->clearAnalysis()) {
            return back()->withErrors(['clear' => '名刺の一時写真を削除できませんでした。もう一度クリアしてください。']);
        }

        return redirect()->route('dashboard')->with('status', '選択画像と解析結果をクリアしました');
    }

    private function clearAnalysis(): bool
    {
        if (! $this->photos->discard(session('analysis_submission_id'))) {
            return false;
        }

        session()->forget(['analysis', 'analysis_submission_id', 'analysis_photo_sides', 'analysis_notion_result']);

        return true;
    }

    private function mapNotionProperty(string $type, $value): array
    {
        $valueIsEmpty = is_string($value) ? trim($value) === '' : $value === null;

        return match ($type) {
            'title' => ['title' => [[
                'text' => ['content' => $valueIsEmpty ? '名前未入力' : (string) $value],
            ]]],
            'select' => ['select' => $value ? ['name' => (string) $value] : null],
            'url' => ['url' => $value ?: null],
            'email' => ['email' => $value ?: null],
            'phone_number' => ['phone_number' => $value ?: null],
            'date' => ['date' => $valueIsEmpty ? null : ['start' => $value]],
            default => ['rich_text' => [['text' => ['content' => (string) ($value ?? '')]]]],
        };
    }
}
