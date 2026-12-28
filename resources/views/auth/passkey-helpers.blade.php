        const base64URLToBuffer = (value) => {
            const normalized = value.replace(/-/g, '+').replace(/_/g, '/');
            const padded = normalized.padEnd(normalized.length + (4 - (normalized.length % 4)) % 4, '=');

            return Uint8Array.from(atob(padded), c => c.charCodeAt(0)).buffer;
        };
        const bufferToBase64URL = (buffer) => btoa(String.fromCharCode(...new Uint8Array(buffer))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

        const setMessage = (message, isError = false) => {
            const el = document.getElementById('{{ $messageId }}');
            if (!el) return;
            el.textContent = message || '';
            el.classList.toggle('is-error', isError);
        };

        const transformOptions = (options) => {
            if (!options?.challenge) return null;

            const publicKey = { ...options, challenge: base64URLToBuffer(options.challenge) };
            if (options.user?.id) {
                publicKey.user = { ...options.user, id: base64URLToBuffer(options.user.id) };
            }
            for (const key of ['allowCredentials', 'excludeCredentials']) {
                if (Array.isArray(options[key])) {
                    publicKey[key] = options[key].map(item => ({
                        ...item,
                        id: base64URLToBuffer(item.id),
                    }));
                }
            }

            return publicKey;
        };
