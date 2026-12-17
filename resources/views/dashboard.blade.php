<x-layouts.app>
    <section class="workflow-grid" x-data="Object.assign(deviceState(), cardUploader(), processor())" x-init="initDeviceState(); scrollToResultsIfNeeded(@json(!is_null(session('analysis'))))">
        <article class="panel">
            <header class="panel-header">
                <div>
                    <h2>名刺アップロード</h2>
                    <p>表面・裏面のどちらか1枚から解析できます。プレビューの向きでNotionに添付します。</p>
                </div>
            </header>
            <form method="POST" action="{{ route('cards.analyze') }}" enctype="multipart/form-data" class="stack gap-sm" @submit.prevent="submit($event)" data-message="解析中..." data-success="解析が完了しました" data-upload-form>
                @csrf
                @foreach(['front' => '表面', 'back' => '裏面'] as $side => $label)
                    <fieldset class="photo-field" aria-label="{{ $label }}"
                              @dragover.prevent @drop.prevent="selectPhoto('{{ $side }}', $event.dataTransfer.files[0])">
                        <div class="photo-heading">
                            <span class="field-label">{{ $label }}</span>
                            <span class="field-hint photo-name" aria-live="polite" x-text="photos.{{ $side }}?.name"></span>
                            <button type="button" class="button-link" x-cloak x-show="photos.{{ $side }}"
                                    :disabled="processing" @click="removePhoto('{{ $side }}')">選択を解除</button>
                        </div>
                        <input type="file" name="{{ $side }}" x-ref="{{ $side }}Input" accept="image/*" hidden
                               @change="selectPhoto('{{ $side }}', $event.target.files[0])">
                        <button type="button" class="dropzone" x-show="!isMobile" :disabled="processing"
                                @click="openPicker('{{ $side }}')">画像をドロップ、またはファイルを選択</button>
                        <div class="photo-actions mobile-actions" x-cloak x-show="isMobile">
                            <button type="button" :disabled="processing" @click="openPicker('{{ $side }}')">ギャラリーから選択</button>
                            <button type="button" :disabled="processing" @click="openPicker('{{ $side }}', true)">カメラで撮影</button>
                        </div>
                        <p class="field-hint" role="status" x-cloak x-show="photos.{{ $side }} && !photos.{{ $side }}.image"
                           :class="{ 'is-error': photos.{{ $side }}?.error }" x-text="photos.{{ $side }}?.error || '読み込み中…'"></p>
                        <div class="photo-preview" x-cloak x-show="photos.{{ $side }}?.image">
                            <canvas x-ref="{{ $side }}Preview" role="img" aria-label="{{ $label }}のプレビュー"></canvas>
                            <div class="photo-actions">
                                @foreach([-1 => '左', 1 => '右'] as $direction => $text)
                                    <button type="button" :disabled="processing" @click="rotatePhoto('{{ $side }}', {{ $direction }})">
                                        <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M3 11a9 9 0 1 1 2.2 7M3 4v7h7"/>
                                        </svg>
                                        {{ $text }}に90°回転
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    </fieldset>
                @endforeach
                <p class="field-hint">JPG・PNG形式で、1枚につき4MBまで。解析した写真は暗号化して一時保存し、登録時にNotionへ添付します。</p>
                <button type="submit" :disabled="!canAnalyze() || processing" class="primary block">解析する</button>
            </form>
        </article>
        <article class="panel" id="analysis-results">
            <header class="panel-header">
                <div>
                    <h2>解析結果</h2>
                    <p>抽出内容を確認し、必要に応じて修正してください。</p>
                </div>
            </header>
            <div class="stack gap-sm">
                @php
                    $labels = [
                        'name' => '氏名',
                        'job_title' => '役職',
                        'company' => '会社名',
                        'address' => '住所（都道府県・市区町村）',
                        'website' => '会社サイトURL',
                        'email' => 'メールアドレス',
                        'phone_number_1' => '電話番号1',
                        'phone_number_2' => '電話番号2',
                        'industry' => '業種',
                    ];
                    $analysis = session('analysis');
                    $exchangeDate = old('exchange_date', $analysis['exchange_date'] ?? null);
                    $photoLabels = array_map(fn ($side) => $side === 'front' ? '表面' : '裏面', session('analysis_photo_sides', []));
                    $notionResult = session('analysis_notion_result');
                    $pendingPhotos = ($notionResult['status'] ?? null) === 'photos_pending';
                @endphp
                @if($analysis)
                    <form method="POST" action="{{ route('cards.notion') }}" class="stack gap-sm" data-message="Notionへ登録中..." data-success="Notionへの登録が完了しました" @submit.prevent="!hasSelection() && submit($event)" x-data="{ ok: false }">
                        @csrf
                        <input type="hidden" name="submission_id" value="{{ session('analysis_submission_id') }}">
                        <div class="grid grid-2">
                            @foreach($labels as $key => $label)
                                @if(array_key_exists($key, $analysis))
                                    <label class="field-label">{{ $label }}
                                        <input
                                            type="text"
                                            name="{{ $key }}"
                                            value="{{ old($key, $analysis[$key]) }}"
                                            @readonly($notionResult)
                                            @if($key === 'address')
                                                placeholder="例: 東京都千代田区1-1-1"
                                                aria-describedby="address-hint"
                                            @endif
                                        >
                                    </label>
                                @endif
                            @endforeach
                            <label class="field-label">名刺交換日
                                <input
                                    type="date"
                                    name="exchange_date"
                                    @if(!$notionResult && !array_key_exists('exchange_date', $analysis) && $exchangeDate === null)
                                        value="{{ today()->toDateString() }}"
                                        x-init="$el.value = localToday()"
                                    @else
                                        value="{{ is_string($exchangeDate) ? $exchangeDate : '' }}"
                                    @endif
                                    @readonly($notionResult)
                                >
                            </label>
                        </div>
                        @if(array_key_exists('address', $analysis))
                            <p class="field-hint" id="address-hint">
                                住所の入力は「都道府県」などを新字体で統一してください。
                            </p>
                        @endif
                        @if($notionResult)
                            <p class="field-hint">
                                {{ ($notionResult['photos_verified'] ?? false) ? '写真付きでNotionに登録済みです。' : 'ページ作成済みです。Notionで写真を確認してください。' }}
                            </p>
                        @elseif($photoLabels)
                            <p class="field-hint" x-show="!hasSelection()">
                                添付する写真は{{ implode('・', $photoLabels) }}の{{ count($photoLabels) }}枚です。
                            </p>
                            <p class="field-hint" role="status" x-cloak x-show="hasSelection()">
                                新しい写真を選択中です。「解析する」を押すか、前の解析結果を登録する場合は新しい写真の選択を解除してください。
                            </p>
                            <label class="confirm-label"><input type="checkbox" x-model="ok"> 内容を確認しました</label>
                            <button type="submit" class="primary block" :disabled="!ok || processing || hasSelection()">写真付きでNotionに登録する</button>
                        @else
                            <p class="field-hint">写真を添付するには、もう一度名刺を解析してください。</p>
                        @endif
                        @if(!empty($notionResult['url']))
                            <div>
                                <a
                                    href="{{ $notionResult['url'] }}"
                                    class="secondary"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    登録したNotionページを開く
                                </a>
                            </div>
                        @endif
                    </form>
                    @if($pendingPhotos && $photoLabels && !empty($notionResult['page_id']))
                        <form method="POST" action="{{ route('cards.notion.photos') }}" class="stack gap-sm" data-message="写真を再送中..." @submit.prevent="!hasSelection() && submit($event)">
                            @csrf
                            <input type="hidden" name="submission_id" value="{{ session('analysis_submission_id') }}">
                            <p class="field-hint">作成済みのページを確認し、不足している写真だけを追加します。再解析・クリア・ログアウトで一時写真は削除されます。</p>
                            <p class="field-hint" role="status" x-cloak x-show="hasSelection()">再送には前回解析した写真を使います。新しい写真の選択を解除してください。</p>
                            <button type="submit" class="primary block" :disabled="processing || hasSelection()">写真だけを再送する</button>
                        </form>
                    @elseif($pendingPhotos)
                        <p class="field-hint">アプリから再送できないため、作成済みのNotionページに直接写真を追加してください。</p>
                    @endif
                @else
                    <div class="empty-state">名刺を解析すると、ここに確認項目が表示されます。</div>
                @endif
            </div>
        </article>
        <div class="workflow-actions full-span">
            <form method="POST" action="{{ route('cards.clear') }}" data-message="" @submit.prevent="clearAll($event)">
                @csrf
                @if(session('analysis_submission_id'))
                    <input type="hidden" name="submission_id" value="{{ session('analysis_submission_id') }}">
                @endif
                <button type="submit" class="button-link" :disabled="processing">入力内容をクリア</button>
            </form>
        </div>

        <template x-if="processing && showOverlay">
            <div class="processing-overlay" role="dialog" aria-modal="true" aria-label="処理状況">
                <article class="processing-dialog">
                    <p class="wave-text" aria-live="assertive">
                        <template x-for="(char, idx) in messageChars" :key="idx">
                            <span
                                class="message-char"
                                :class="{ 'wave-char': shouldAnimateMessage() }"
                                :style="`animation-delay:${idx * 60}ms`"
                                x-text="char"
                            ></span>
                        </template>
                    </p>
                    <button type="button" class="secondary" @click="cancel">キャンセル</button>
                </article>
            </div>
        </template>
    </section>

    <section class="security-section">
        @if($passkeys->isEmpty())
            <header>
                <h2>パスキー登録</h2>
                <p>この端末にパスキーを登録すると、次回から簡単にログインできます。</p>
            </header>
            <div class="stack gap-sm security-form">
                <label class="field-label">デバイス名（任意）
                    <input type="text" id="passkey-device-name" placeholder="例: 自宅PC">
                </label>
                <p class="field-hint">共有端末では登録しないでください。</p>
                <button type="button" class="secondary" data-passkey-register aria-describedby="passkey-register-message">この端末にパスキーを登録</button>
                <small class="inline-message" id="passkey-register-message" role="status" aria-live="polite"></small>
            </div>
        @else
            <header>
                <h2>登録済みパスキー</h2>
                <p>不要になった端末のパスキーを削除できます。</p>
            </header>
            <ul class="passkey-list">
                @foreach($passkeys as $passkey)
                    <li class="passkey-item">
                        <div>
                            <strong>{{ $passkey->name ?: '名称未設定の端末' }}</strong>
                            <span>登録日: {{ $passkey->created_at?->format('Y/m/d H:i') }}</span>
                        </div>
                        <form method="POST" action="{{ route('passkeys.destroy', $passkey) }}" onsubmit="return confirm('このパスキーを削除しますか？');">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="danger-button">削除</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</x-layouts.app>
<script>
    function deviceState() {
        return {
            isMobile: false,
            localToday() {
                const now = new Date();
                const month = String(now.getMonth() + 1).padStart(2, '0');
                const day = String(now.getDate()).padStart(2, '0');
                return `${now.getFullYear()}-${month}-${day}`;
            },
            initDeviceState() {
                const mediaQuery = window.matchMedia('(max-width: 768px)');
                const syncDeviceFlag = () => {
                    this.isMobile = mediaQuery.matches || navigator.maxTouchPoints > 0;
                };

                syncDeviceFlag();
                mediaQuery.addEventListener('change', syncDeviceFlag);
            },
            scrollToResultsIfNeeded(hasAnalysis) {
                if (!hasAnalysis || !this.isMobile) return;
                const target = document.getElementById('analysis-results');
                if (!target) return;
                requestAnimationFrame(() => target.scrollIntoView({ behavior: 'smooth', block: 'start' }));
            },
        };
    }

    function processor() {
        return {
            processing: false,
            controller: null,
            message: '',
            messageChars: [],
            showOverlay: true,
            successMessage: '処理が完了しました',
            setMessage(msg) {
                this.message = msg || '';
                this.messageChars = this.message.split('');
            },
            async handleSuccess() {
                this.setMessage(this.successMessage);
                await new Promise(resolve => setTimeout(resolve, 800));
            },
            shouldAnimateMessage() {
                return this.message !== this.successMessage;
            },
            httpErrorMessage(response, form) {
                switch (response.status) {
                    case 401:
                    case 419:
                        return 'ログインの有効期限が切れました。ページを再読み込みしてログインし直してください。';
                    case 409:
                        return '別の処理が進行中です。処理の完了後にもう一度お試しください。';
                    case 413:
                        return '送信するデータが大きすぎます。画像のサイズを小さくしてください。';
                    case 422:
                        return form.hasAttribute('data-upload-form')
                            ? '画像を読み込めませんでした。1枚4MB以内のJPGまたはPNGを選択してください。'
                            : '入力内容を確認してください。';
                    case 429:
                        return '操作回数の上限に達しました。しばらく待ってから再度お試しください。';
                    default:
                        return `サーバーで処理に失敗しました（HTTP ${response.status}）。`;
                }
            },
            async clearAll(event) {
                if (this.processing) return;
                this.clearForm();
                await this.submit(event, { overlay: false });
            },
            async submit(event, opts = {}) {
                const uploading = event.target.hasAttribute('data-upload-form');
                if (this.processing || (uploading && !this.canAnalyze())) return;
                this.showOverlay = opts.overlay !== false;
                this.processing = true;
                this.setMessage(this.showOverlay ? (event.target.dataset.message || '処理中...') : '');
                const controller = new AbortController();
                this.controller = controller;
                let successHandled = false;

                try {
                    const formData = new FormData(event.target);
                    if (uploading && !(await this.appendPhotos(formData, controller.signal))) return;

                    const response = await fetch(event.target.action, {
                        method: event.target.method,
                        body: formData,
                        headers: { 'X-Requested-With': 'XMLHttpRequest' },
                        signal: controller.signal,
                    });

                    if (!response.ok) {
                        alert(this.httpErrorMessage(response, event.target));
                        return;
                    }

                    const contentType = response.headers.get('content-type') || '';

                    if (contentType.includes('text/html')) {
                        const html = await response.text();
                        successHandled = true;
                        if (uploading) this.clearForm();
                        document.open();
                        document.write(html);
                        document.close();
                        return;
                    }

                    if (response.redirected) {
                        successHandled = true;
                        window.location.href = response.url;
                        return;
                    }

                    await this.handleSuccess();
                    successHandled = true;
                    window.location.reload();
                } catch (e) {
                    if (e.name === 'AbortError') return;
                    alert('通信に失敗しました。ネットワーク接続を確認してください。');
                } finally {
                    if (this.controller === controller) {
                        this.processing = false;
                        this.showOverlay = true;
                        if (!successHandled) this.setMessage('');
                    }
                }
            },
            cancel() {
                if (this.controller) {
                    this.controller.abort();
                }
                this.processing = false;
                this.showOverlay = true;
                this.setMessage('');
            }
        }
    }

    (() => {
        const base64URLToBuffer = (value) => {
            const normalized = value.replace(/-/g, '+').replace(/_/g, '/');
            const padded = normalized.padEnd(normalized.length + (4 - (normalized.length % 4)) % 4, '=');

            return Uint8Array.from(atob(padded), c => c.charCodeAt(0)).buffer;
        };
        const bufferToBase64URL = (buffer) => btoa(String.fromCharCode(...new Uint8Array(buffer))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

        const setMessage = (message, isError = false) => {
            const el = document.getElementById('passkey-register-message');
            if (!el) return;
            el.textContent = message || '';
            el.classList.toggle('is-error', isError);
        };

        const transformOptions = (options) => {
            if (!options?.challenge) return null;

            const publicKey = { ...options };
            publicKey.challenge = base64URLToBuffer(options.challenge);

            if (options.user?.id) {
                publicKey.user = {
                    ...options.user,
                    id: base64URLToBuffer(options.user.id),
                };
            }

            if (Array.isArray(options.excludeCredentials)) {
                publicKey.excludeCredentials = options.excludeCredentials.map(item => ({
                    ...item,
                    id: base64URLToBuffer(item.id),
                }));
            }

            return publicKey;
        };

        const formatAttestation = (credential) => ({
            id: credential.id,
            type: credential.type,
            rawId: bufferToBase64URL(credential.rawId),
            response: {
                attestationObject: bufferToBase64URL(credential.response.attestationObject),
                clientDataJSON: bufferToBase64URL(credential.response.clientDataJSON),
            },
            clientExtensionResults: credential.getClientExtensionResults(),
        });

        const fetchJson = async (url, payload) => {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify(payload),
            });

            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                throw new Error(data?.message || 'リクエストに失敗しました。');
            }

            return data;
        };

        const register = async () => {
            if (!('credentials' in navigator) || !('PublicKeyCredential' in window)) {
                setMessage('パスキーに対応したブラウザでお試しください。', true);
                return;
            }

            setMessage('パスキー登録の準備中です...');

            try {
                const name = document.getElementById('passkey-device-name')?.value || null;
                const optionPayload = await fetchJson('{{ route('passkeys.register.options') }}', { name });
                const publicKey = transformOptions(optionPayload?.options);

                if (!publicKey) {
                    throw new Error('登録情報の取得に失敗しました。');
                }

                const credential = await navigator.credentials.create({ publicKey });

                await fetchJson('{{ route('passkeys.register') }}', {
                    name,
                    data: formatAttestation(credential),
                    state: optionPayload?.state,
                });

                window.location.reload();
            } catch (error) {
                console.error(error);
                setMessage(error?.message || 'パスキーの登録に失敗しました。', true);
            }
        };

        document.querySelector('[data-passkey-register]')?.addEventListener('click', register);
    })();
</script>
