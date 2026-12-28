<x-layouts.app>
    <div class="auth-shell">
        <article class="auth-panel">
            <h1>ログイン</h1>
            <p class="auth-intro">{{ config('app.display_name') }}を利用するアカウントでログインしてください。</p>
            <form method="POST" action="{{ route('login') }}" class="stack gap-sm">
                @csrf
                <label class="field-label">ユーザー名
                    <input type="text" name="username" value="{{ old('username') }}" required>
                </label>
                <label class="field-label">パスワード
                    <input type="password" name="password" placeholder="パスワードを入力" required>
                </label>
                <button type="submit" class="primary">パスワードでログイン</button>
            </form>

            <div class="auth-divider" aria-hidden="true">または</div>

            <section class="passkey-login">
                <h2>パスキーでログイン</h2>
                <p>この端末に登録済みのパスキーを使用します。</p>
                <button type="button" class="secondary block" data-passkey-login aria-describedby="passkey-login-message">パスキーを使用する</button>
                <small class="inline-message" id="passkey-login-message" role="status" aria-live="polite"></small>
            </section>
        </article>
    </div>
</x-layouts.app>
<script>
    const COOKIE_NAME = 'username';

    const getCookie = (name) => {
        const cookies = document.cookie.split('; ').map(cookie => cookie.split('='));
        const match = cookies.find(([key]) => key === encodeURIComponent(name));
        return match ? decodeURIComponent(match[1]) : '';
    };

    const setCookie = (name, value, days = 30) => {
        const expires = new Date(Date.now() + days * 864e5).toUTCString();
        document.cookie = `${encodeURIComponent(name)}=${encodeURIComponent(value)}; expires=${expires}; path=/`;
    };

    const usernameInput = document.querySelector('input[name="username"]');
    const savedUsername = getCookie(COOKIE_NAME);
    if (savedUsername && usernameInput) {
        usernameInput.value = savedUsername;
    }

    document.querySelector('form[action="{{ route('login') }}"]')?.addEventListener('submit', () => {
        const username = usernameInput?.value.trim();
        if (username) {
            setCookie(COOKIE_NAME, username);
        }
    });

    (() => {
        @include('auth.passkey-helpers', ['messageId' => 'passkey-login-message'])

        let inFlight = false;
        const reloadFlagKey = 'passkey-reloaded-after-stale';

        const formatAssertion = (assertion) => ({
            id: assertion.id,
            type: assertion.type,
            rawId: bufferToBase64URL(assertion.rawId),
            response: {
                authenticatorData: bufferToBase64URL(assertion.response.authenticatorData),
                clientDataJSON: bufferToBase64URL(assertion.response.clientDataJSON),
                signature: bufferToBase64URL(assertion.response.signature),
                userHandle: assertion.response.userHandle ? bufferToBase64URL(assertion.response.userHandle) : null,
            },
            clientExtensionResults: assertion.getClientExtensionResults(),
        });

        const fetchJson = async (url, payload) => {
            let response;
            try {
                response = await fetch(url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body: JSON.stringify(payload),
                });
            } catch {
                throw new Error('ネットワークエラーが発生しました。');
            }

            const data = await response.json().catch(() => ({}));

            if (!response.ok) {
                const err = new Error(data?.message || 'リクエストに失敗しました。');
                err.responseStatus = response.status;
                throw err;
            }

            return data;
        };

        const login = async () => {
            if (inFlight) return;

            if (!('credentials' in navigator) || !('PublicKeyCredential' in window)) {
                setMessage('このブラウザはパスキーに対応していません。', true);
                return;
            }

            const username = usernameInput.value.trim();
            if (!username) {
                setMessage('ユーザー名を入力してください。', true);
                return;
            }

            setMessage('パスキー認証を開始します...');
            inFlight = true;

            try {
                const optionPayload = await fetchJson('{{ route('passkeys.options') }}', { username });
                const publicKey = transformOptions(optionPayload?.options);

                if (!publicKey) {
                    throw new Error('認証オプションの取得に失敗しました。');
                }

                const assertion = await navigator.credentials.get({ publicKey });

                const result = await fetchJson('{{ route('passkeys.login') }}', {
                    username,
                    data: formatAssertion(assertion),
                    state: optionPayload?.state,
                });

                setMessage('認証に成功しました。リダイレクト中...');
                if (result?.redirect) {
                    window.location.href = result.redirect;
                }
            } catch (error) {
                if (error?.responseStatus === 419 && !sessionStorage.getItem(reloadFlagKey)) {
                    sessionStorage.setItem(reloadFlagKey, '1');
                    setMessage('セッションの有効期限が切れました。ページを再読み込みします。');
                    window.location.reload();
                    return;
                }
                setMessage(error?.message || '認証に失敗しました。', true);
            } finally {
                inFlight = false;
            }
        };

        document.querySelector('[data-passkey-login]')?.addEventListener('click', login);
    })();
</script>
